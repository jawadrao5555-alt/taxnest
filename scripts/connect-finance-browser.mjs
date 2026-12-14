// Render the same authenticated HTTP responses asserted by the PHP fixture.
// The financial writes are exercised by PHPUnit. This browser step checks display and form controls only.
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { launchLocalBrowser } from './lib/local-browser.mjs';

const dir = mkdtempSync('/tmp/tn-connect-finance-');
let browser, server;
try {
    const php = spawnSync('bash', ['scripts/rc-safe-run', '--', 'env', 'CONNECT_FINANCE_BROWSER_VIEWS=' + dir,
        'php', 'vendor/bin/phpunit', 'tests/Feature/TaxNestConnectPurchaseTest.php',
        '--filter', 'test_panel_owner_can_download_reviewed_purchase_and_receipt_without_opening_erp_billing.*"DI"'], { stdio: 'inherit' });
    assert.equal(php.status, 0, 'synthetic purchase and document checks must pass');
    const pages = new Map(['purchase', 'review', 'paid'].map(name => ['/' + name, readFileSync(dir + '/' + name + '.html')]));
    server = createServer((req, res) => {
        if (req.method !== 'GET' || !pages.has(req.url)) return res.writeHead(404).end();
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'private, no-store',
            'Content-Security-Policy': "default-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'" });
        res.end(pages.get(req.url));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const base = 'http://127.0.0.1:' + server.address().port;
    ({ browser } = await launchLocalBrowser());
    for (const width of [360, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 800 } });
        const unexpected = [];
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin === base && pages.has(url.pathname)) return route.continue();
            unexpected.push(url.origin);
            return route.abort();
        });
        for (const name of ['purchase', 'review', 'paid']) {
            await page.goto(base + '/' + name);
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), name + ' overflows viewport');
            if (name === 'purchase') {
                assert.ok(await page.getByLabel('Bank payment proof').isVisible());
                assert.ok(await page.getByRole('button', { name: 'Submit proof for review' }).isVisible());
            } else if (name === 'review') {
                await page.getByLabel('Verified bank reference').fill('SYNTHETIC');
                assert.ok(await page.getByRole('button', { name: 'Approve verified payment and activate term' }).isVisible());
            } else {
                assert.ok(await page.getByRole('link', { name: 'Download invoice PDF' }).isVisible());
                assert.ok(await page.getByRole('link', { name: 'Download receipt PDF' }).isVisible());
                assert.equal(await page.getByRole('button', { name: /Record settlement/ }).count(), 0);
            }
        }
        assert.deepEqual(unexpected, []);
        await page.close();
        console.log('PASS private purchase, admin payment review and owner document links at ' + width + 'px; no external browser requests.');
    }
} finally {
    if (browser) await browser.close();
    if (server) await new Promise(resolve => server.close(resolve));
    rmSync(dir, { recursive: true, force: true });
}
