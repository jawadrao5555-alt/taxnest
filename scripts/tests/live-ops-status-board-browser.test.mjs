import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import path from 'node:path';
import {ROOT, launchLocalBrowser, saveEvidenceScreenshot} from '../lib/local-browser.mjs';

const php = process.env.PHP_BIN || 'php';
const phpArgs = process.env.PHP_INI ? ['-c', process.env.PHP_INI] : [];
const fixture = path.join(ROOT, 'scripts/tests/fixtures/live-ops-status-board.php');
const rendered = spawnSync(php, [...phpArgs, fixture], {
    cwd: ROOT,
    encoding: 'utf8',
    env: {...process.env, APP_ENV:'testing', APP_KEY:'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='},
});
assert.equal(rendered.status, 0, rendered.stderr);
assert.match(rendered.stdout, /Daily Ops at a glance/);

const manifest = JSON.parse(readFileSync(path.join(ROOT, 'public/build/manifest.json'), 'utf8'));
const css = readFileSync(path.join(ROOT, 'public/build', manifest['resources/css/app.css'].file), 'utf8');

for (const width of [390, 1280]) {
    test('Daily Ops status board remains readable at ' + width, async t => {
        const {browser} = await launchLocalBrowser();
        t.after(() => browser.close());
        const page = await browser.newPage({viewport:{width, height:900}});
        await page.setContent('<style>' + css + '</style><main class="min-h-screen bg-gray-950 p-3 text-gray-100">' + rendered.stdout + '</main>');

        assert.equal(await page.getByRole('heading', {name:'Daily Ops at a glance'}).count(), 1);
        assert.equal(await page.getByRole('heading', {name:'What is working'}).count(), 1);
        assert.equal(await page.getByRole('heading', {name:'What needs attention'}).count(), 1);
        assert.equal(await page.getByRole('heading', {name:'What to do next'}).count(), 1);
        assert.match(await page.locator('body').innerText(), /1\/1 completed post-start slots/);
        assert.match(await page.locator('body').innerText(), /unchecked does not mean fiscal failure/i);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);

        await saveEvidenceScreenshot(page, 'live-ops-status-board-' + width);
    });
}
