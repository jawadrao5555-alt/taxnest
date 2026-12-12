'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const html = fs.readFileSync(path.join(__dirname, '../index.html'), 'utf8');
const start = html.indexOf('  let currentImsMode = null;');
const end = html.indexOf("  $('imsInstallBtn').addEventListener", start);
assert.ok(start !== -1 && end > start);
const renderer = html.slice(start, end);
const flush = () => new Promise(resolve => setImmediate(resolve));

test('FBR IMS status recovers after restart without a fiscal call or a mode change', async () => {
  const elements = new Map();
  let tick, check, calls = 0;
  const context = vm.createContext({
    $: id => {
      if (!elements.has(id)) elements.set(id, { style: {}, addEventListener(event, callback) { this[event] = callback; } });
      return elements.get(id);
    },
    window: { agentAPI: { checkImsService() { calls++; return check(); } } },
    setInterval(callback, interval) { assert.equal(interval, 30_000); tick = callback; },
  });
  vm.runInContext(renderer + '\nfunction setImsMode(next) { currentImsMode = next; imsGeneration++; }', context);

  tick();
  await flush();
  assert.equal(calls, 0, 'inactive modes do not probe');

  context.setImsMode('both');
  check = async () => ({ running: false, pra_reachable: true, services: [] });
  tick();
  await flush();
  assert.match(elements.get('imsBadge').textContent, /FBR IMS endpoint not detected/);

  let resolve;
  check = () => new Promise(done => { resolve = done; });
  tick();
  elements.get('imsCheckBtn').click();
  tick();
  await flush();
  assert.equal(calls, 2, 'manual and background checks never overlap for the same scope');
  resolve({ running: true, pra_reachable: true, services: [{ url: 'http://127.0.0.1:8525/TcpService/IMSHttp' }] });
  await flush();
  assert.match(elements.get('imsBadge').textContent, /FBR registration unverified/);
  assert.match(elements.get('imsOkNote').textContent, /8525/);

  tick();
  await flush();
  context.setImsMode(null);
  resolve({ running: true, services: [{ url: 'stale' }] });
  await flush();
  assert.doesNotMatch(elements.get('imsOkNote').textContent, /stale/);

  context.setImsMode('both');
  check = async () => { throw new Error('IPC unavailable'); };
  tick();
  await flush();
  assert.match(elements.get('imsBadge').textContent, /check unavailable/);
  assert.equal(elements.get('imsOkNote').style.display, 'none');

  check = async () => ({ running: true, services: [{ url: 'http://127.0.0.1:8525/TcpService/IMSHttp' }] });
  tick();
  await flush();
  assert.match(elements.get('imsBadge').textContent, /FBR registration unverified/);
});
