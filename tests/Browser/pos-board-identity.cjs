// Run from repository root with node --test tests/Browser/pos-board-identity.cjs
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const { readFileSync } = require('node:fs');
const source = readFileSync('resources/views/pos/universal.blade.php', 'utf8');
const names = ['boardReadOrder', 'boardMenuCurrent', 'openBoardMenu', 'boardViewEdit',
  'boardCancelReady', 'loadBoardCancelItems', 'boardFree', 'boardCancelConfirm',
  'panelTableInfo', 'panelCancelAsk'];
const methods = names.map(name => {
  const start = source.search(new RegExp('^        (?:async )?' + name + '\\(', 'm'));
  if (start < 0) return ''; // Older source can lack helpers.
  const end = source.indexOf('\n        },', start);
  assert.ok(end > start, name);
  return source.slice(start, end + 11);
}).join('\n');
const tile = (id = 10, table = 7) => ({ id: table, order: { id, source: 'cashier' } });
const row = (id = '10', item = 'fresh', table_id = '7') =>
  ({ id, table_id, items: [{ id: 41, item_name: item, quantity: 2, special_notes: 'plain' }] });
const flush = () => new Promise(resolve => setImmediate(resolve));
function fixture() {
  const requests = [], recalls = [], notices = [], writes = [];
  const fetch = (url, opts) => {
    if (opts.method || !/^\/pos\/restaurant\/orders\/by-table\/\d+$/.test(url)) {
      writes.push(url);
      throw Error('unexpected write or request');
    }
    return new Promise((resolve, reject) => requests.push({
      done: list => resolve({ ok: true, json: async () => list }),
      fail: () => reject(Error('offline')),
    }));
  };
  const ui = vm.runInNewContext('({' + methods + '})', { fetch, window: { TXT: {} } });
  Object.assign(ui, { boardMenuSeq: 0, boardBusy: false, cart: [], kitchenNotes: 'keep',
    loadBoardOnlineQuote() {}, loadTableStatus() {}, showToast(...args) { notices.push(args); },
    recallOrder(order) { recalls.push(order); } });
  return { ui, requests, recalls, notices, writes };
}

test('B14 missing ID never falls back to a sibling', async () => {
  const { ui, requests } = fixture();
  ui.openBoardMenu(tile());
  requests[0].done([row('11')]); await flush();
  assert.equal(ui.boardMenuItems.length, 0);
});
for (const late of ['done', 'fail']) {
  test('B14 same popup reopened before late ' + late, async () => {
    const { ui, requests } = fixture();
    const t = tile();
    ui.openBoardMenu(t); ui.boardMenuTable = null; ui.openBoardMenu(t);
    requests[1].done([row()]); await flush();
    requests[0][late]([row('10', 'old')]); await flush();
    assert.equal(ui.boardMenuItems[0]?.item_name, 'fresh');
  });
  for (const panel of [false, true]) {
    test('B15 reopened cancellation ignores late ' + late + ', panel=' + panel, async () => {
      const { ui, requests, writes, notices } = fixture();
      ui.boardMenuTable = tile(); ui.selectedTable = { id: 7 }; ui.recalledOrderId = 10;
      const open = () => panel ? ui.panelCancelAsk() : ui.boardFree();
      const old = open(); ui.boardCancelAsk = null; const fresh = open();
      requests[1].done([row()]); await fresh;
      ui.boardCancelAsk.reason = 'keep'; ui.boardCancelMade[41] = 1;
      requests[0][late]([row(10, 'old')]); await old;
      assert.equal(ui.boardCancelAsk.items[0]?.item_name, 'fresh');
      assert.equal(ui.boardCancelAsk.reason, 'keep');
      assert.equal(ui.boardCancelMade[41], 1);
      assert.equal(notices.length, 0);
      assert.equal(writes.length, 0);
      assert.ok(ui.boardCancelReady(ui.boardCancelAsk));
      if (panel) ui.recalledOrderId = 11;
      else ui.boardMenuTable = null;
      await ui.boardCancelConfirm();
      assert.equal(writes.length, 0);
    });
  }
}
test('B14 same table replaced order and mismatched table response', async () => {
  const { ui, requests } = fixture();
  ui.openBoardMenu(tile()); ui.openBoardMenu(tile(11));
  requests[1].done([row('11')]); await flush();
  requests[0].done([row('10', 'old')]); await flush();
  assert.equal(ui.boardMenuItems[0].item_name, 'fresh');
  ui.openBoardMenu(tile()); requests[2].done([row(10, 'foreign', 8)]); await flush();
  assert.equal(ui.boardMenuItems.length, 0);
});
test('B15 no cancellation while loading or after unavailable items', async () => {
  for (const list of [[], [row(11)], [row(10, 'wrong', 8)], [{ id: 10, items: [] }], null]) {
    const { ui, requests, writes } = fixture();
    ui.boardMenuTable = tile();
    const pending = ui.boardFree();
    ui.boardCancelAsk.reason = 'review';
    await ui.boardCancelConfirm();
    if (list) requests[0].done(list); else requests[0].fail();
    await pending;
    await ui.boardCancelConfirm();
    assert.equal(writes.length, 0);
  }
});
for (const change of ['close', 'table', 'order', 'note', 'cart', 'late failure']) {
  test('B16 ignore stale Open/Edit after ' + change, async () => {
    const { ui, requests, recalls, notices } = fixture();
    ui.boardMenuTable = tile();
    const pending = ui.boardViewEdit();
    if (change === 'close') ui.boardMenuTable = null;
    if (change === 'table') ui.boardMenuTable.id = 8;
    if (change === 'order') ui.boardMenuTable.order.id = 11;
    if (change === 'note') ui.kitchenNotes = 'new';
    if (change === 'cart') ui.cart.push({ quantity: 2 });
    if (change === 'late failure') ui.boardMenuTable = tile(11);
    const active = ui.boardMenuTable;
    if (change === 'late failure') requests[0].fail();
    else requests[0].done([row(), row(11)]);
    await pending;
    assert.equal(recalls.length, 0);
    assert.equal(ui.boardMenuTable, active);
    assert.equal(ui.boardBusy, false);
    assert.equal(notices.length, 0);
  });
}
test('B16 valid string ID keeps two portions and typed note, no other operation', async () => {
  const { ui, requests, recalls, writes } = fixture();
  ui.boardMenuTable = tile();
  const pending = ui.boardViewEdit();
  requests[0].done([row(11), row()]); await pending;
  assert.equal(recalls.length, 1);
  assert.equal(recalls[0].id, '10');
  assert.equal(recalls[0].items[0].quantity, 2);
  assert.equal(recalls[0].items[0].special_notes, 'plain');
  assert.equal(writes.length, 0);
});

test('B14 popup close discards a pending response', async () => {
  const { ui, requests } = fixture();
  ui.openBoardMenu(tile());
  ui.boardMenuTable = null;
  requests[0].done([row()]); await flush();
  assert.equal(ui.boardMenuItems, null);
});
test('B15 late failed dialog cannot alter synchronous held/claimed cancellation', async () => {
  const { ui, requests, writes } = fixture();
  ui.boardMenuTable = tile();
  const pending = ui.boardFree();
  const held = { order: { id: 10 }, items: [row()], noTicks: true };
  ui.boardCancelAsk = held;
  requests[0].fail(); await pending;
  assert.equal(held.items.length, 1);
  assert.equal(ui.boardCancelReady(held), true);
  assert.equal(writes.length, 0);
});
test('B16 rejects ambiguous, wrong-table, missing items and waiter responses', async () => {
  for (const rows of [[row(), row()], [row(10, 'other', 8)], [{ ...row(), table: { id: 8 } }],
    [row(11)], [{ id: 10, items: [] }], [{ ...row(), source: 'waiter' }]]) {
    const { ui, requests, recalls, writes } = fixture();
    ui.boardMenuTable = tile();
    const pending = ui.boardViewEdit();
    requests[0].done(rows); await pending;
    assert.equal(recalls.length, 0);
    assert.equal(writes.length, 0);
  }
});
test('B16 waiter selection still delegates exclusively to the claim handler', async () => {
  const { ui, requests, recalls, writes } = fixture();
  ui.boardMenuTable = tile();
  ui.boardMenuTable.order.source = 'waiter';
  const claims = [];
  ui.claimAndLoadIncoming = async order => claims.push(order.id);
  await ui.boardViewEdit();
  assert.deepEqual(claims, [10]);
  assert.equal(recalls.length + requests.length + writes.length, 0);
});

test('B15 tableless recalled order keeps manual confirmation only for that selection', async () => {
  const { ui, requests, writes } = fixture();
  ui.recalledOrderId = 10;
  await ui.panelCancelAsk();
  const ask = ui.boardCancelAsk;
  assert.equal(ask.items.length, 0);
  assert.equal(ui.boardCancelReady(ask), true);
  assert.equal(requests.length, 0);
  ui.selectedTable = { id: 7 };
  assert.equal(ui.boardCancelReady(ask), false);
  ui.selectedTable = null;
  ui.recalledOrderId = 11;
  ask.reason = 'changed';
  await ui.boardCancelConfirm();
  assert.equal(writes.length, 0);
});

test('B16 string tile matches numeric row and adjacent large string IDs remain distinct', async () => {
  for (const [id, sibling, expected] of [
    ['10', 11, 10],
    ['9007199254740993', '9007199254740992', '9007199254740993'],
  ]) {
    const { ui, requests, recalls, writes } = fixture();
    ui.boardMenuTable = tile(id, '7');
    const pending = ui.boardViewEdit();
    requests[0].done([row(sibling), row(expected, 'selected', 7)]);
    await pending;
    assert.equal(recalls.length, 1);
    assert.equal(recalls[0].id, expected);
    assert.equal(writes.length, 0);
  }
});
