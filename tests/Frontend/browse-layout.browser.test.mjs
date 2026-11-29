import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const css = readFileSync(new URL('../../public/css/nextgn-browse.css', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/torrents/index.blade.php', import.meta.url), 'utf8');
const headers = [...blade.matchAll(/<thead\b[\s\S]*?<\/thead>/g)].map(match => match[0]);
const rows = ['22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL', 'Captain.America.The.Winter.Soldier.2014.Custom.DKsubs.NTSC.DVDR-UNITY'].map(name =>
    '<tr><td class="nextgn-release-name"><a>' + name + '</a><p>Movie · 720p · Subs: DA, FI, NO, SV</p></td>' +
    '<td data-label="Size">5.86 GiB</td><td data-label="Seed">0</td><td data-label="Leech">0</td>' +
    '<td data-label="Snatches">0</td><td data-label="Added">2026-11-19</td><td data-label="Download"><a>Download</a></td></tr>'
);

test('render shared Browse header and aligned release statistics in Chromium', () => {
    const chrome = process.env.CHROME_BIN || 'google-chrome';
    assert.equal(headers.length, 2);
    const fixtures = headers.map((header, index) => '<!doctype html><style>' +
        '*{box-sizing:border-box}body{margin:0;font:14px Arial}table{width:100%;border-collapse:collapse}p{margin:0}' +
        css + '</style><main class="nextgn-browse-page"><div class="nextgn-results-viewport">' +
        '<table class="nextgn-results-table">' + header +
        (index === 0 ? rows.map(row => '<tbody class="nextgn-release-family">' + row + '</tbody>').join('') : '<tbody>' + rows.join('') + '</tbody>') +
        '</table></div></main>');
    const html = '<!doctype html><output id="result">pending</output><script>' +
        'const fixtures = ' + JSON.stringify(fixtures) + ';' +
        '(' + (async function () {
            const widths = [320, 390, 768, 1024, 1199, 1200, 1366, 1920];
            let checks = 0;
            try {
                for (const fixture of fixtures) {
                    for (const width of widths) {
                        const iframe = document.createElement('iframe');
                        iframe.style.cssText = 'border:0;width:' + width + 'px;height:800px';
                        const loaded = new Promise(resolve => { iframe.onload = resolve; });
                        iframe.srcdoc = fixture;
                        document.body.append(iframe);
                        await loaded;
                        const doc = iframe.contentDocument;
                        const view = iframe.contentWindow;
                        const header = doc.querySelector('thead');
                        const table = doc.querySelector('table');
                        const fail = message => { throw new Error(width + 'px: ' + message); };
                        if (header.getBoundingClientRect().height < 12 || view.getComputedStyle(header).position === 'absolute' ||
                            view.getComputedStyle(header).clipPath !== 'none' || view.getComputedStyle(header).visibility !== 'visible') fail('header hidden');
                        if (doc.documentElement.scrollWidth > width + 1 || table.scrollWidth > table.clientWidth + 1) fail('horizontal overflow');
                        const cells = [...header.querySelectorAll('th')];
                        if (cells.length !== 7) fail('missing column headers');
                        for (const row of doc.querySelectorAll('tbody tr')) {
                            for (const [i, cell] of [...row.cells].entries()) {
                                const box = cell.getBoundingClientRect();
                                const expected = cells[i].getBoundingClientRect();
                                if (Math.abs(box.left - expected.left) > 2 || Math.abs(box.width - expected.width) > 2) fail('column misalignment ' + i);
                            }
                        }
                        if ((width < 1200) !== (view.getComputedStyle(header.querySelector('tr')).display === 'grid')) fail('wrong responsive breakpoint');
                        iframe.remove();
                        checks++;
                    }
                }
                document.getElementById('result').textContent = 'PASS ' + checks;
            } catch (error) {
                document.getElementById('result').textContent = 'FAIL ' + error.message;
            }
        }).toString() + ')();</script>';
    const dir = mkdtempSync(join(tmpdir(), 'browse-layout-'));
    try {
        const file = join(dir, 'fixture.html');
        writeFileSync(file, html);
        const output = execFileSync(chrome, [
            '--headless', '--no-sandbox', '--disable-dev-shm-usage',
            '--disable-gpu', '--virtual-time-budget=5000', '--dump-dom', pathToFileURL(file).href,
        ], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        assert.match(output, /<output id="result">PASS 16<\/output>/, output.match(/<output[^>]*>[^<]*<\/output>/)?.[0]);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
