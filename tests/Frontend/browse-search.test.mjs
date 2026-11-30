import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/nextgn-browse-search.js', import.meta.url), 'utf8');

function startBrowse(compact = false, initialSubtitles = null) {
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
    let now = 100000;
    const responses = [];
    class TestDate extends Date { static now() { return now; } }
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
            assert.ok(delay >= 400);
            const id = nextTimer++;
            timers.set(id, { handler, due: now + delay });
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
    const makeElement = (properties = {}) => ({
        handlers: {},
        addEventListener(type, handler) { this.handlers[type] = handler; },
        ...properties,
    });
    const event = { stopPropagation() {}, preventDefault() {} };
    const choices = [
        ['da', 'Danish', 'da,dk,dan,dansk,danish'],
        ['sv', 'Swedish', 'sv,se,swe,swedish,svensk'],
        ['en', 'English', 'en,eng,english'],
        ['japanese', 'Japanese', 'japanese'],
    ].map(([value, label, aliases]) => {
        const row = { hidden: false };
        return makeElement({ value, checked: false, dataset: { label, aliases }, closest() { return row; } });
    });
    const subtitleSummary = { textContent: '', focus() {} };
    const subtitlePanel = { hidden: true, open: true, querySelectorAll() { return choices; } };
    const subtitleSearch = makeElement({ value: '' });
    const subtitleClear = makeElement();
    const subtitleDone = makeElement();
    const subtitleStatus = { textContent: '' };
    const subtitleValue = makeElement({
        value: initialSubtitles ?? '', maxLength: 255,
        dispatchEvent() {
            this.handlers.change?.(event);
            subtitleLanguage = this.value;
            formEvents.change({ target: this });
        },
    });
    if (initialSubtitles !== null) subtitleLanguage = initialSubtitles;
    const subtitleElements = initialSubtitles === null ? {} : {
        'browse-subtitle-value': subtitleValue,
        'browse-subtitle-choices': subtitlePanel,
        'browse-subtitle-summary': subtitleSummary,
        'browse-subtitle-search': subtitleSearch,
        'browse-subtitle-status': subtitleStatus,
        'browse-subtitle-clear': subtitleClear,
        'browse-subtitle-done': subtitleDone,
        'browse-subtitle-manual': { append() {} },
    };
    const document = {
        getElementById(id) {
            return { 'browse-query': input, 'browse-search-status': status, 'browse-filter-panel': filterPanel, ...subtitleElements }[id] ?? null;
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
        return responses.shift() ?? { ok: true, redirected: false, text: async () => 'updated server results and RSS link' };
    };
    runInNewContext(source, {
        document, window, FormData: TestFormData, DOMParser: TestDomParser,
        fetch, AbortController, URL, Event: class {}, Date: TestDate,
    }, { filename: 'nextgn-browse-search.js' });
    return {
        filterPanel, media, mediaEvents,
        choices, subtitleValue, subtitleSummary, subtitlePanel, subtitleSearch, subtitleClear, subtitleDone,
        choose(code, checked) {
            const choice = choices.find(item => item.value === code);
            choice.checked = checked;
            choice.handlers.change(event);
        },
        input,
        inputEvents,
        formEvents,
        timers,
        fetches,
        replaced,
        status,
        window,
        setSubtitleLanguage(value) { subtitleLanguage = value; },
        responses,
        advance(ms) { now += ms; },
        async flush(ms = 400) {
            now += ms;
            for (const [id, { handler, due }] of [...timers]) {
                if (due <= now) { timers.delete(id); handler(); }
            }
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

test('subtitle multiselect preserves aliases and custom values, updates RSS and clears selections', async () => {
    const browser = startBrowse(true, 'dansk,se,pt-br');
    assert.equal(browser.subtitlePanel.hidden, false);
    assert.equal(browser.subtitleSummary.textContent, 'Danish, Swedish, pt-br');
    browser.choose('en', true);
    await browser.flush();
    assert.equal(new URL(browser.fetches[0].url).searchParams.get('subtitle_language'), 'da,sv,en,pt-br');
    assert.equal(browser.replaced.at(-1).selector, '[data-browse-saved-filters]');
    browser.choose('sv', false);
    await browser.flush();
    assert.equal(new URL(browser.fetches[1].url).searchParams.get('subtitle_language'), 'da,en,pt-br');
    browser.subtitleSearch.value = 'dansk';
    browser.subtitleSearch.handlers.input();
    assert.equal(browser.choices[0].closest().hidden, false);
    assert.equal(browser.choices[1].closest().hidden, true);
    browser.subtitleValue.value = 'Japanese, da';
    browser.subtitleValue.dispatchEvent();
    await browser.flush();
    assert.equal(browser.subtitleSummary.textContent, 'Danish, Japanese');
    browser.subtitleDone.handlers.click();
    assert.equal(browser.subtitlePanel.open, false);
    browser.subtitleClear.handlers.click();
    await browser.flush();
    assert.equal(new URL(browser.fetches.at(-1).url).searchParams.has('subtitle_language'), false);
    assert.equal(browser.subtitleSummary.textContent, 'All subtitle languages');
});

test('429 preserves previous results and waits for Retry-After before applying the latest search', async () => {
    const browser = startBrowse();
    browser.input.value = 'first';
    browser.inputEvents.input({ isComposing: false });
    await browser.flush();
    assert.equal(browser.replaced.length, 2);

    browser.responses.push({ status: 429, ok: false, headers: { get: () => '5' } });
    browser.input.value = 'second';
    browser.inputEvents.input({ isComposing: false });
    await browser.flush();
    assert.equal(browser.status.visible, true);
    assert.match(browser.status.textContent, /5 seconds/);
    assert.equal(browser.replaced.length, 2);
    assert.match(browser.window.location.search, /q=first/);

    browser.input.value = 'latest';
    browser.inputEvents.input({ isComposing: false });
    let prevented = false;
    browser.formEvents.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    await browser.flush(4999);
    assert.equal(browser.fetches.length, 2);
    await browser.flush(1);
    assert.equal(browser.fetches.length, 3);
    assert.equal(new URL(browser.fetches[2].url).searchParams.get('q'), 'latest');
    assert.equal(browser.replaced.length, 4);
    assert.equal(browser.status.visible, false);
});
