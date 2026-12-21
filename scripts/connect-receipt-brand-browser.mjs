// Real owner/reviewer HTTP response bodies and original PRA receipt from the scoped PHP feature fixture.
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { launchLocalBrowser } from './lib/local-browser.mjs';

const dir = mkdtempSync('/tmp/tn-connect-brand-');
let browser, server;
try {
    const result = spawnSync('php', ['vendor/bin/phpunit', 'tests/Feature/ConnectReceiptBrandTest.php', 'tests/Feature/TaxNestConnectSettledSaleTest.php', 'tests/Feature/TaxNestConnectDiSandboxDispatchTest.php', '--filter', 'upload_review_and_replacement|reviewed_external_sale|reviewed_di_logo|production_artwork_review'],
        { env: { ...process.env, CONNECT_BRAND_BROWSER_FIXTURES: dir }, stdio: 'inherit' });
    assert.equal(result.status, 0, 'HTTP fixtures must pass');
    server = createServer((req, res) => {
        if (req.method !== 'GET' || !['/owner', '/review', '/receipt', '/ims', '/di', '/production-owner', '/production-review'].includes(req.url)) return res.writeHead(404).end();
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'none'" });
        res.end(readFileSync(dir + req.url + '.html'));
    });
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    const base = 'http://127.0.0.1:' + server.address().port;
    ({ browser } = await launchLocalBrowser());
    for (const width of [360, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 800 } });
        const unexpected = [];
        page.on('request', req => { if (!req.url().startsWith(base + '/') && !req.url().startsWith('data:')) unexpected.push(req.url()); });
        const fits = async () => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        await page.goto(base + '/owner');
        await page.getByLabel('Display name').fill('Synthetic owner');
        assert.ok(await page.getByLabel('Logo image').isVisible());
        assert.ok(await page.getByRole('button', { name: 'Submit for review' }).isVisible());
        await fits();
        await page.goto(base + '/review');
        assert.ok(await page.getByRole('button', { name: 'Approve artwork' }).isVisible());
        assert.equal(await page.locator('img').evaluate(e => e.complete && e.naturalWidth > 0), true);
        await fits();
        await page.goto(base + '/production-owner');
        const title = page.locator('h1');
        assert.ok(await title.isVisible());
        assert.equal(await title.textContent(), 'Production receipt artwork');
        assert.ok(await page.getByRole('button', { name: 'Submit for review' }).isVisible());
        assert.equal(await page.getByText('Sandbox artwork', { exact: true }).count(), 0);
        await fits();
        await page.goto(base + '/production-review');
        assert.ok(await page.getByText('Production artwork', { exact: true }).isVisible());
        assert.ok(await page.getByRole('button', { name: 'Approve artwork' }).isVisible());
        assert.equal(await page.locator('img').evaluate(e => e.complete && e.naturalWidth > 0), true);
        await fits();
        await page.goto(base + '/receipt');
        await page.emulateMedia({ media: 'print' });
        assert.ok(await page.getByText('QA-151-12345', { exact: true }).isVisible());
        const logo = await page.getByRole('img', { name: 'Business logo' }).boundingBox();
        const qr = await page.getByRole('img', { name: 'Sandbox fiscal number QR code' }).boundingBox();
        assert.ok(logo.width > 0 && logo.height <= 46 && qr.width >= 120 && qr.height >= 120 && qr.y > logo.y + logo.height);
        assert.equal(await page.locator('img').evaluateAll(images => images.every(i => i.complete && i.naturalWidth > 0)), true);
        await fits();
        await page.goto(base + '/ims');
        assert.ok(await page.getByText('Unconfirmed', { exact: true }).isVisible());
        assert.ok(await page.getByText('TEST-525-A', { exact: true }).isVisible());
        assert.ok(await page.getByText('7654322612021234567890', { exact: true }).isVisible());
        const imsLogo = await page.getByAltText('Business logo').boundingBox();
        const imsQr = await page.getByAltText('Sandbox fiscal number QR code').boundingBox();
        assert.ok(imsQr.width >= 120 && imsQr.height >= 120 && imsQr.y > imsLogo.y + imsLogo.height);
        await fits();
        await page.goto(base + '/di');
        assert.ok(await page.getByText('Frozen DI receipt', { exact: true }).isVisible());
        assert.ok(await page.getByText('9990017DI947005371', { exact: true }).first().isVisible());
        const diLogo = await page.locator('img.logo').boundingBox();
        const diQr = await page.getByAltText('FBR sandbox number QR').boundingBox();
        assert.ok(diQr.width >= 120 && diQr.height >= 120 && diQr.y > diLogo.y + diLogo.height);
        await fits();
        assert.deepEqual(unexpected, []);
        await page.close();
        console.log('PASS private owner, review and accepted PRA/IMS/DI prints at '+width+'px; fiscal QR unobscured; zero external requests.');
    }
} finally {
    if (browser) await browser.close();
    if (server) await new Promise(r => server.close(r));
    rmSync(dir, { recursive: true, force: true });
}
