'use strict';

// #554 restart boundary against the current Agent. All networking and printing use in-memory adapters.
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { LocalCoreDomain } = require('../../pra-agent/src/local-core/domain');
const { CloudSyncClient } = require('../../pra-agent/src/local-core/cloud-sync');
const { drainLocalKotQueue } = require('../../pra-agent/src/local-kot');
const order = require('../../tests/Fixtures/local-core-held-order.json');

test('Waiter hold committed before lost ACK survives counter restart with one kitchen job', async t => {
  const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'waiter-ack-'));
  const scope = { company_id: '41', branch_id: '7', device_id: 'counter-01', user_id: '19' };
  const authority = {
    lease_id: 7001, token: 'L'.repeat(80), expires_at: '2099-01-01T00:00:00.000Z',
    signing_secret: Buffer.alloc(32, 65).toString('base64url'), next_sequence: 1, prev_hash: '0'.repeat(64),
    allowed_actions: ['order.hold', 'print.enqueue', 'print.claim', 'print.complete', 'print.fail'],
    scope, owner: true,
  };
  const encryptionKey = crypto.randomBytes(32);
  const now = () => 1700000000000;
  const waiter = { ...scope, user_id: '20', device_id: 'tablet-01' };
  const open = () => {
    const domain = new LocalCoreDomain({ dataDir, encryptionKey, authorityScope: scope, authority, now });
    domain.registerActorSession({
      ...authority, scope: waiter, role: 'waiter', owner: false, lease_id: 7002, token: 'W'.repeat(80),
      allowed_actions: ['order.hold'], permissions: ['order.hold'], expires_at_ms: now() + 60000,
    });
    return domain;
  };
  let engine = open();
  t.after(() => { engine.close(); fs.rmSync(dataDir, { recursive: true, force: true }); });
  for (const foreign of [{ branch_id: '8' }, { company_id: '42' }]) {
    assert.throws(() => engine.registerActorSession({
      ...authority, scope: { ...waiter, ...foreign }, lease_id: 7003, owner: false, role: 'waiter',
      allowed_actions: ['order.hold'], permissions: ['order.hold'], expires_at_ms: now() + 60000,
    }), { code: 'scope_mismatch' });
  }
  const payload = {
    catalog: { revision: 1, products: [{id:'51',revision:4},{id:'77',revision:5},{id:'50',revision:3}],
      ingredients: [{id:'51',revision:1},{id:'ingredient-4',revision:8}], tables: [{id:'70',revision:2,table_number:'T70'}] },
    stock: { '51': 5, 'ingredient-4': 5 }, recipes: { '50': [{ stock_id: 'ingredient-4', quantity: 1 }] },
    customers: {}, tables: {}, orders: {}, sales: {}, cash_days: {}, staff_sessions: {},
    settings: { print: { kot_printer: 'Kitchen-80', silent_print_enabled: true } },
  };
  engine.importSnapshot({ schema: 'local-core.snapshot.v1', revision: 1, scope, payload,
    hash: crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex') });
  const hold = () => engine.execute({
    v: 1, id: 'order-hold:' + order.snapshot.idempotency_key, type: 'order.hold',
    aggregate_id: order.aggregate_id, expected_revision: 0, at_ms: now(), scope: waiter,
    payload: { order_snapshot: { catalog_revision: 1, ...order.snapshot },
      kot_document: { kind: 'kot', order_id: order.aggregate_id, order_type: 'dine_in', table_label: 'T-70',
        lines: order.snapshot.lines.map(({line_id, name, quantity}) => ({line_id, name, quantity})) } },
  });
  const received = new Map();
  const attempts = [];
  const client = () => new CloudSyncClient({
    store: engine.eventStore, deviceUid: scope.device_id,
    request: async ({ events }) => {
      attempts.push(events.map(e => e.event_id));
      if (attempts.length === 1) throw new Error('WAN unavailable');
      const before = received.size;
      for (const e of events) received.set(e.event_id, e.event_type);
      if (attempts.length === 2) throw new Error('response lost after commit');
      const stored = received.size - before;
      return { ok: true, received_count: events.length, stored_count: stored, duplicate_count: events.length - stored,
        rejected: [], acknowledged_ids: events.map(e => e.event_id),
        results: events.map(e => ({event_id: e.event_id, status: 'projected', event_type: e.event_type})) };
    },
  });
  let prints = 0;
  const drain = () => drainLocalKotQueue(engine, {
    printHtml: async () => { prints++; return {success:true}; }, deviceId: scope.device_id, now, log: () => {}, scope,
  });
  assert.equal(hold().duplicate, false);
  const first = client();
  assert.equal((await first.sync()).ok, false);
  assert.equal((await drain()).acked, 1);
  assert.equal((await first.sync()).ok, false);
  assert.deepEqual([...received.values()], ['order.held']);
  const pending = () => engine.eventStore.pending(20).map(e => e.id);
  const ids = pending();
  assert.equal(ids.length, 2);
  engine.close();
  engine = open();
  assert.equal(hold().duplicate, true);
  assert.equal((await drain()).printed, 0);
  assert.deepEqual(pending(), ids);
  const second = client();
  assert.equal((await second.sync()).sent, 1);
  assert.equal((await second.sync()).sent, 1);
  assert.deepEqual(attempts, [[ids[0]], [ids[0]], [ids[0]], [ids[1]]]);
  assert.deepEqual([...received.values()], ['order.held', 'print.completed']);
  assert.deepEqual(pending(), []);
  assert.equal(prints, 1);
});
