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

test('Public probe status requires complete observed evidence', async t => {
    const {browser} = await launchLocalBrowser();
    t.after(() => browser.close());
    const page = await browser.newPage();
    for (const [history, status] of [
        [{days: []}, 'No Data'],
        [{days: [{ok: 0, failed: 0, missing: 0}]}, 'No Data'],
        [{days: [{ok: 2}, {missing: 1}]}, 'No Data'],
        [{partial: true, days: [{ok: 1}]}, 'No Data'],
        [{partial: true, days: [{failed: 1, missing: 1}]}, 'Attention'],
        [{days: [{ok: 1}, {ok: 2}]}, 'Healthy'],
    ]) {
        const result = spawnSync(php, [...phpArgs, fixture, JSON.stringify(history)], {
            cwd: ROOT, encoding: 'utf8',
            env: {...process.env, APP_ENV:'testing', APP_KEY:'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='},
        });
        assert.equal(result.status, 0, result.stderr);
        await page.setContent(result.stdout);
        const card = page.locator('article').filter({hasText:'Public website/API probe history'});
        assert.equal(await card.count(), 1);
        assert.equal(await card.locator('span').innerText(), status);
        assert.equal(await card.locator('..').locator('h3').innerText(),
            status === 'Healthy' ? 'What is working' : 'What needs attention');
        if (!history.days.some(day => day.ok || day.failed)) {
            assert.match(await card.innerText(), /Not verified/);
        }
    }
});

test('Five-minute coverage includes the full selected range', async t => {
    const {browser} = await launchLocalBrowser();
    t.after(() => browser.close());
    const page = await browser.newPage();
    const verified = '2026-12-08 23:55:00 Asia/Karachi';
    const complete = {coverage_status:'Healthy', observed:2, expected:2, missing:0, last_verified_at:verified};
    const gap = {coverage_status:'Attention', observed:0, expected:1, missing:1};
    const expired = {coverage_status:'No Data', observed:0, expected:0, missing:0};
    const beforeStart = {...expired, coverage_status:'Not Applicable'};
    for (const [samples, status, detail, time] of [
        [[gap, complete], 'Attention', '2/3 completed post-start slots, 1 missing', verified],
        [[complete, gap], 'Attention', '2/3 completed post-start slots, 1 missing', verified],
        [[expired, complete], 'No Data', '1 day without coverage data', verified],
        [[beforeStart, complete], 'Healthy', '2/2 completed post-start slots, 0 missing', verified],
        [[beforeStart], 'Not Applicable', '0/0 completed post-start slots', 'Not verified'],
        [[], 'No Data', 'No retained collector coverage', 'Not verified'],
    ]) {
        const result = spawnSync(php, [...phpArgs, fixture, '{}', JSON.stringify(samples)], {
            cwd: ROOT, encoding: 'utf8',
            env: {...process.env, APP_ENV:'testing', APP_KEY:'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='},
        });
        assert.equal(result.status, 0, result.stderr);
        await page.setContent(result.stdout);
        const card = page.locator('article').filter({hasText:'Five-minute coverage'});
        assert.equal(await card.locator('span').innerText(), status);
        assert.ok((await card.innerText()).includes(detail));
        assert.ok((await card.innerText()).includes(time));
        assert.equal(await card.locator('..').locator('h3').innerText(),
            status === 'Healthy' ? 'What is working' : 'What needs attention');
    }
});

test('Worker and scheduler show the observed heartbeat time and never verify absent evidence', async t => {
    const {browser} = await launchLocalBrowser();
    t.after(() => browser.close());
    const page = await browser.newPage();
    const current = {heartbeat_at:'2026-12-09T03:22:00Z', heartbeat_stale:false, heartbeat_availability:'measured'};
    for (const [heartbeat, status, time] of [
        [current, 'Healthy', '08:22 PKT'],
        [{...current, heartbeat_at:'2026-12-09T07:00:00+05:00', heartbeat_stale:true}, 'Stale', '07:00 PKT'],
        [{}, 'No Data', 'Not verified'],
        [{...current, heartbeat_availability:'unknown'}, 'No Data', 'Not verified'],
        [{...current, heartbeat_stale:'0'}, 'No Data', 'Not verified'],
        [{...current, heartbeat_at:'2026-12-09T03:24:00Z'}, 'No Data', 'Not verified'],
        [{...current, heartbeat_at:'invalid'}, 'No Data', 'Not verified'],
    ]) {
        const result = spawnSync(php, [...phpArgs, fixture, '{}', '[]', JSON.stringify(heartbeat)], {
            cwd: ROOT, encoding:'utf8',
            env:{...process.env, APP_ENV:'testing', APP_KEY:'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='},
        });
        assert.equal(result.status, 0, result.stderr);
        await page.setContent(result.stdout);
        for (const name of ['Queue worker', 'Scheduler']) {
            const card = page.locator('article').filter({has:page.getByText(name, {exact:true})});
            assert.equal(await card.locator('span').innerText(), status);
            assert.ok((await card.innerText()).includes(time));
        }
    }
});
