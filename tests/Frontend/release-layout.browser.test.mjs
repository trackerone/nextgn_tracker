import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const css = readFileSync(new URL('../../public/css/nextgn-release.css', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/torrents/show.blade.php', import.meta.url), 'utf8');
const nfo = '\n\n' + ' '.repeat(43) + ('  ███   ' + 'X'.repeat(100) + '\n').repeat(160) + 'END OF NFO  \n';

test('film hero precedes the facts and long NFO expands without vertical clipping in Chromium', () => {
    assert.ok(blade.includes('<section class="nextgn-film-panel nextgn-film-body"'));
    assert.ok(blade.indexOf('<section class="nextgn-film-panel nextgn-film-body"') < blade.indexOf('aria-label="Torrent facts"'));
    assert.ok(blade.includes('<span>{{ $nfoText }}</span></pre>'));
    const fixture = '<!doctype html><style>*{box-sizing:border-box}body{margin:0;font:14px Arial}img{display:block}h2,p{margin:0}' + css +
        '</style><main class="nextgn-release-page"><div class="nextgn-release-card">' +
        '<section class="nextgn-film-panel nextgn-film-body"><div class="nextgn-film-grid nextgn-film-grid-with-trailer">' +
        '<div style="min-width:0"><div class="nextgn-film-intro nextgn-film-intro-with-poster">' +
        '<img class="nextgn-release-poster" width="144" height="216" alt=""><div style="min-width:0"><h2>Film title</h2><p>Film synopsis.</p></div></div><p>Cast</p></div>' +
        '<div style="min-width:0"><div class="nextgn-release-trailer">Play trailer</div></div></div></section>' +
        '<section id="facts">Torrent facts</section><details class="nextgn-release-document" id="release-nfo">' +
        '<summary>NFO</summary><pre class="nextgn-nfo-text"><span>' + nfo + '</span></pre></details></div></main>';
    const html = '<!doctype html><output id="result">pending</output><script>' +
        'const fixture = ' + JSON.stringify(fixture) + ';const originalNfo = ' + JSON.stringify(nfo) + ';' +
        '(' + (async function () {
            let checks = 0;
            try {
                for (const width of [320, 390, 699, 700, 1024, 1366, 1920]) {
                    const iframe = document.createElement('iframe');
                    iframe.style.cssText = 'border:0;width:' + width + 'px;height:800px';
                    const loaded = new Promise(resolve => { iframe.onload = resolve; });
                    iframe.srcdoc = fixture;
                    document.body.append(iframe);
                    await loaded;
                    const doc = iframe.contentDocument;
                    const view = iframe.contentWindow;
                    const fail = message => { throw new Error(width + 'px: ' + message); };
                    const hero = doc.querySelector('.nextgn-film-panel');
                    const facts = doc.getElementById('facts');
                    const grid = doc.querySelector('.nextgn-film-grid');
                    const panel = doc.getElementById('release-nfo');
                    const pre = panel.querySelector('pre');
                    if (hero.getBoundingClientRect().height < 50 || hero.getBoundingClientRect().bottom > facts.getBoundingClientRect().top + 1) fail('hero hidden or misplaced');
                    const columns = view.getComputedStyle(grid).gridTemplateColumns.split(' ').length;
                    if (columns !== (width < 700 ? 1 : 2)) fail('wrong trailer layout');
                    if (panel.open) fail('NFO should start closed');
                    panel.open = true;
                    if (pre.clientHeight < 1500 || pre.scrollHeight > pre.clientHeight + 1) fail('NFO clipped vertically');
                    if (view.getComputedStyle(pre).whiteSpace !== 'pre') fail('NFO whitespace changed');
                    if (pre.textContent !== originalNfo) fail('NFO content or edge whitespace changed');
                    if (doc.documentElement.scrollWidth > width + 1) fail('page overflow');
                    iframe.remove();
                    checks++;
                }
                document.getElementById('result').textContent = 'PASS ' + checks;
            } catch (error) {
                document.getElementById('result').textContent = 'FAIL ' + error.message;
            }
        }).toString() + ')();</script>';
    const dir = mkdtempSync(join(tmpdir(), 'release-layout-'));
    try {
        const file = join(dir, 'fixture.html');
        writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN || 'google-chrome', [
            '--headless', '--no-sandbox', '--disable-dev-shm-usage',
            '--disable-gpu', '--virtual-time-budget=5000', '--dump-dom', pathToFileURL(file).href,
        ], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        assert.match(output, /<output id="result">PASS 7<\/output>/, output.match(/<output[^>]*>[^<]*<\/output>/)?.[0]);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
