import test from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {launchLocalBrowser} from '../lib/local-browser.mjs';
import {capturePost} from '../lib/mixed-fulfillment-browser.mjs';

test('ending a checkout capture leaves in-flight requests with the context guard', {timeout:30000}, async t => {
  const hits = [];
  const server = createServer((req, res) => {
    hits.push(req.method + ' ' + req.url);
    res.setHeader('Content-Type', req.url === '/' ? 'text/html' : 'application/json');
    res.end(req.url === '/' ? '<title>Fixture</title>' : '{"success":true}');
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const origin = 'http://127.0.0.1:' + server.address().port;
  const {browser} = await launchLocalBrowser();
  t.after(() => browser.close());
  const context = await browser.newContext();
  let release, started, visits = 0;
  const gate = new Promise(resolve => { release = resolve; });
  const pending = new Promise(resolve => { started = resolve; });
  await context.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort('blockedbyclient');
    if (url.pathname === '/blocked') return route.abort('blockedbyclient');
    if (url.pathname === '/background') {
      visits++;
      started();
      await gate;
    }
    await route.continue();
  });
  const page = await context.newPage();
  await page.goto(origin);
  const match = url => url.href === origin + '/hold';
  try {
    const result = await capturePost(page, match, async () => {
      await page.evaluate(() => { window.background = fetch('/background').then(r => r.json()); });
      await pending;
      await page.evaluate(() => fetch('/hold', {method:'POST'}).then(r => r.json()));
    });
    assert.deepEqual(result, {ok:true, body:{success:true}});
  } finally {
    release();
  }
  assert.deepEqual(await page.evaluate(() => window.background), {success:true});
  assert.equal(visits, 1);
  await assert.rejects(capturePost(page, match, async () => { throw Error('cancelled click'); }), /cancelled click/);
  const again = await capturePost(page, match, async () => {
    assert.equal(await page.evaluate(() => fetch('/blocked').then(() => false, () => true)), true);
    await page.evaluate(() => fetch('/hold', {method:'POST'}).then(r => r.json()));
  });
  assert.equal(again.body.success, true);
  assert.equal(hits.includes('GET /blocked'), false);
  assert.equal(hits.filter(x => x === 'POST /hold').length, 2);
  assert.equal(hits.filter(x => x === 'GET /background').length, 1);
});
