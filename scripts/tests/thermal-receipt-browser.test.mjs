import test from 'node:test';
import assert from 'node:assert/strict';
import {fileURLToPath} from 'node:url';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

const sizingScript = fileURLToPath(new URL('../../public/js/thermal-print-page.js', import.meta.url));
const pageCount = pdf => (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length;

test('long thermal receipts use one page in desktop and mobile Chromium print rendering', async () => {
    const {browser} = await launchLocalBrowser();
    try {
        const context = await browser.newContext();
        for (const [paper, viewport] of [[58, 390], [80, 1366]]) {
            const page = await context.newPage();
            try {
                await page.setViewportSize({width: viewport, height: 844});
                await page.setContent(`<meta name="taxnest-print-paper" content="${paper}mm">
                    <style>
                        @page { margin: 0; }
                        * { box-sizing: border-box; margin: 0; }
                        body { font: 13px Arial; overflow-wrap: anywhere; }
                        table { width: 100%; table-layout: fixed; }
                        td { padding: 3px; }
                        @media screen { .tools { height: 600px; } }
                        @media print { .tools { display: none; } body { padding: 3mm; } }
                    </style>
                    <div class="tools">Print</div>
                    <table>${Array.from({length: 40}, (_, i) =>
                        `<tr><td>Fictional product ${i + 1}, with a long wrapped description</td><td>2</td></tr>`).join('')}</table>
                    <p>TOTAL PKR 1,300</p><svg width="70" height="70"><rect width="70" height="70"/></svg>
                    <p>END OF RECEIPT</p>`);
                const options = {width: `${paper}mm`, height: '140mm', preferCSSPageSize: true};
                assert.ok(pageCount(await page.pdf(options)) > 1, 'the fixed form reproduces the split');

                await page.addScriptTag({path: sizingScript});
                for (let copy = 0; copy < 2; copy++) {
                    const pdf = await page.pdf(options);
                    assert.equal(pageCount(pdf), 1, 'one page with all items, totals, image and footer');
                    const mediaBox = pdf.toString('latin1').match(/\/MediaBox\s*\[0 0 ([\d.]+) ([\d.]+)\]/);
                    assert.ok(mediaBox);
                    assert.ok(Math.abs(Number(mediaBox[1]) * 25.4 / 72 - paper) < 1);
                    assert.ok(Number(mediaBox[2]) * 25.4 / 72 > 140);
                }
                assert.equal(await page.locator('.tools').evaluate(element => element.offsetHeight), 600);
            } finally {
                await page.close();
            }
        }
    } finally {
        await browser.close();
    }
});
