import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/nextgn-browse-search.js', import.meta.url), 'utf8');

function startBrowse(compact = false) {
    const filterPanel = { open: true };
    const mediaEvents = {};
    const media = { matches: compact, addEventListener(type, handler) { mediaEvents[type] = handler; } };
    const inputEvents = {};
    const formEvents = {};
    const timers = new Map();
    const fetches = [];
    let subtitleLanguage = '';
    const replaced = [];
    let nextTimer = 1;
    const input = {
        value: '',
        addEventListener(type, handler) { inputEvents[type] = handler; },
    };
    const form = {
        action: 'https://tracker.example/torrents',
        addEventListener(type, handler) { formEvents[type] = handler; },
    };
    input.form = form;
    const status = {
        textContent: '',
        visible: false,
        classList: {
            add(name) { if (name === 'sr-only') status.visible = false; },
            remove(name) { if (name === 'sr-only') status.visible = true; },
        },
    };
    const window = {
        matchMedia(query) { assert.equal(query, '(max-width: 1023px)'); return media; },
        location: {
            href: 'https://tracker.example/torrents?page=3&resolution=1080p',
            search: '?page=3&resolution=1080p',
        },
        clearTimeout(id) { timers.delete(id); },
        setTimeout(handler, delay) {
            assert.equal(delay, 400);
            const id = nextTimer++;
            timers.set(id, handler);
            return id;
        },
        history: {
            state: {},
            replaceState(_state, _title, url) {
                window.location.href = url.toString();
                window.location.search = url.search;
            },
        },
    };
    const document = {
        getElementById(id) {
            return { 'browse-query': input, 'browse-search-status': status, 'browse-filter-panel': filterPanel }[id] ?? null;
        },
        querySelector(selector) {
            if (!['#browse-results', '[data-browse-saved-filters]'].includes(selector)) return null;
            return { replaceWith(node) { replaced.push({ selector, node }); } };
        },
    };
    class TestFormData {
        constructor(requested) { assert.equal(requested, form); }
        *[Symbol.iterator]() {
            yield ['q', input.value];
            yield ['resolution', '1080p'];
            yield ['grouped', '0'];
            yield ['subtitle_language', subtitleLanguage];
        }
    }
    class TestDomParser {
        parseFromString(body, type) {
            assert.equal(type, 'text/html');
            const node = { body, querySelector() { return { textContent: '4 results' }; } };
            return {
                getElementById(id) { return id === 'browse-results' ? node : null; },
                querySelector(selector) { return { selector, body, refreshedRssUrl: true }; },
            };
        }
    }
    const fetch = async (url, options) => {
        fetches.push({ url: url.toString(), signal: options.signal, accept: options.headers.Accept });
        return { ok: true, redirected: false, text: async () => 'updated server results and RSS link' };
    };
    runInNewContext(source, {
        document, window, FormData: TestFormData, DOMParser: TestDomParser,
        fetch, AbortController, URL,
    }, { filename: 'nextgn-browse-search.js' });
    return {
        filterPanel, media, mediaEvents,
        input,
        inputEvents,
        formEvents,
        timers,
        fetches,
        replaced,
        status,
        window,
        setSubtitleLanguage(value) { subtitleLanguage = value; },
        async flush() {
            const active = [...timers.values()];
            timers.clear();
            for (const handler of active) handler();
            await new Promise(resolve => setImmediate(resolve));
        },
    };
}

test('live Browse waits for two characters, then preserves filters and replaces RSS result markup', async () => {
    const browser = startBrowse();
    browser.input.value = '2';
    browser.inputEvents.input({ isComposing: false });
    assert.equal(browser.timers.size, 0);
    assert.equal(browser.fetches.length, 0);

    browser.input.value = '22';
    browser.inputEvents.input({ isComposing: false });
    assert.equal(browser.timers.size, 1);
    await browser.flush();

    assert.equal(browser.fetches.length, 1);
    const url = new URL(browser.fetches[0].url);
    assert.equal(url.searchParams.get('q'), '22');
    assert.equal(url.searchParams.get('resolution'), '1080p');
    assert.equal(url.searchParams.get('grouped'), '0');
    assert.equal(url.searchParams.has('page'), false);
    assert.equal(browser.fetches[0].accept, 'text/html');
    assert.deepEqual(browser.replaced.map(value => value.selector), [
        '#browse-results',
        '[data-browse-saved-filters]',
    ]);
    assert.equal(browser.replaced[0].node.refreshedRssUrl, true);
    assert.equal(browser.window.location.search.includes('q=22'), true);

    browser.input.value = '22 jump';
    browser.inputEvents.input({ isComposing: false });
    await browser.flush();
    assert.equal(new URL(browser.fetches[1].url).searchParams.get('q'), '22 jump');
});

test('composition input does not start a request and submitting cancels scheduled live fetches', async () => {
    const browser = startBrowse();
    browser.input.value = '22 jump';
    browser.inputEvents.input({ isComposing: true });
    assert.equal(browser.timers.size, 0);

    browser.inputEvents.compositionend({ isComposing: false });
    assert.equal(browser.timers.size, 1);

    browser.formEvents.submit();
    await browser.flush();
    assert.equal(browser.fetches.length, 0);
});

test('changing subtitle language refreshes Browse and RSS criteria instead of leaving stale results', async () => {
    const browser = startBrowse();
    browser.input.value = '22';
    browser.inputEvents.input({ isComposing: false });
    await browser.flush();

    browser.setSubtitleLanguage('Danish');
    browser.formEvents.change({ target: { name: 'subtitle_language' } });
    assert.equal(browser.timers.size, 1);
    await browser.flush();

    assert.equal(browser.fetches.length, 2);
    const url = new URL(browser.fetches[1].url);
    assert.equal(url.searchParams.get('q'), '22');
    assert.equal(url.searchParams.get('subtitle_language'), 'Danish');
    assert.equal(browser.replaced.at(-1).selector, '[data-browse-saved-filters]');
    assert.equal(browser.status.visible, false);
});

test('filters start collapsed on mobile, stay open on desktop and remain usable after search', async () => {
    const mobile = startBrowse(true);
    assert.equal(mobile.filterPanel.open, false);
    mobile.filterPanel.open = true;
    mobile.input.value = '22';
    mobile.inputEvents.input({ isComposing: false });
    await mobile.flush();
    assert.equal(mobile.filterPanel.open, true);
    const desktop = startBrowse(false);
    assert.equal(desktop.filterPanel.open, true);
    desktop.media.matches = true;
    desktop.mediaEvents.change();
    assert.equal(desktop.filterPanel.open, false);
});
