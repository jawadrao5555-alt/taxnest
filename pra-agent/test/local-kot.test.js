'use strict';

/* Pure Node tests: node test/local-kot.test.js
 * Offline KOT: order.hold(kot_document) → local print_queue → agent silent print. */
const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const test = require('node:test');
const { LocalCoreDomain } = require('../src/local-core/domain');
const { renderKotHtml, planKotPrints, drainLocalKotQueue, shouldHandBackToCloud } = require('../src/local-kot');

test('a local KOT never uses the same queue name on another assigned computer', () => {
    const order = { document: { order_type: 'dine_in' } };
    const settings = { kot_printer: 'Thermal', kot_printer_device: 'kitchen' };
    assert.deepEqual(planKotPrints(order, settings, 'counter'), []);
    assert.deepEqual(planKotPrints(order, settings, 'kitchen'), [{ printer: 'Thermal', copyLabel: null }]);
    const splitCopy = { ...settings, counter_kot_enabled: true, counter_kot_printer: 'Thermal', counter_kot_printer_device: 'counter' };
    assert.deepEqual(planKotPrints(order, splitCopy, 'kitchen'), []);
    assert.deepEqual(planKotPrints(order, splitCopy, 'counter'), []);
});

test('KOT driver callback cannot race timeout or spool twice', async () => {
  const src = fs.readFileSync(path.join(__dirname, '../src/printer.js'), 'utf8');
  const fn = src.match(/^function printHtmlUnlocked\([\s\S]*?^\}/m)[0];
  for (const order of ['timeout-first', 'driver-first', 'before-spool']) {
    let load, timeout, callback, calls = 0;
    const ticks = [];
    const webContents = {
      once(name, cb) { load = cb; }, removeAllListeners() {},
      executeJavaScript: async () => true,
      getPrintersAsync: async () => order === 'before-spool' ? [] : [{name:'Kitchen'}],
      print(opts, cb) { calls++; callback = cb; },
    };
    const win = {webContents, once(){}, removeListener(){}, isDestroyed:()=>false,
      destroy(){}, loadFile: async () => {}};
    const print = require('node:vm').runInNewContext('(' + fn + ')', {
      getPrintWindow:()=>win, receiptPaperWidth:async()=>null, os, path,
      stagePrint:()=>({file:"synthetic.html", release(){}}), clearTimeout(){},
      setTimeout(cb,ms){ if (ms===30000) timeout=cb; else ticks.push(cb); },
    });
    const pending = print('synthetic', 'Kitchen', 'kot', 'lane');
    load(); load();
    await new Promise(resolve=>setImmediate(resolve));
    await Promise.all(ticks.map(cb=>cb()));
    if (order === 'before-spool') {
      assert.equal(calls, 0);
      assert.equal((await pending).preSpool, true);
      continue;
    }
    assert.equal(calls, 1);
    if (order === 'timeout-first') timeout();
    callback(true);
    callback(false);
    timeout();
    const result = await pending;
    assert.equal(result.success, order === 'driver-first');
    assert.equal(!!result.uncertain, order === 'timeout-first');
  }
});

const KEY = crypto.createHash('sha256').update('local-kot-tests').digest();
const scope = { company_id: 'co-1', branch_id: 'br-1', device_id: 'dev-1', user_id: 'waiter-7' };
let serial = 0;
function command(type, aggregate, revision, payload) {
    serial++;
    return { v: 1, id: 'command-' + String(serial).padStart(6, '0'), type, aggregate_id: aggregate,
        expected_revision: revision, at_ms: 1700000000000 + serial, scope, payload: payload || {} };
}
function ownerAuthority() {
    return { lease_id: 17, token: 'opaque-owner-token', signing_secret: 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
        next_sequence: 1, prev_hash: '0'.repeat(64), scope, owner: true, allowed_actions: ['*'] };
}
let clock = 1700000100000;
function engineWith(settings) {
    const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-kot-'));
    const engine = new LocalCoreDomain({ dataDir, encryptionKey: KEY, authorityScope: scope, authority: ownerAuthority(), now: () => clock });
    const payload = { catalog: { revision: 1, products: [{ id: 'tea', revision: 4 }], ingredients: [], tables: [{ id: '4', revision: 1, table_number: 'T4' }] },
        orders: {}, sales: {}, tables: {}, stock: {}, recipes: {}, customers: {}, cash_days: {}, staff_sessions: {},
        settings: settings || {} };
    engine.importSnapshot({ schema: 'local-core.snapshot.v1', revision: 1, scope,
        hash: crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex'), payload });
    return engine;
}
function hold(engine, orderId, orderType, withKot, extra = {}) {
    const line = { line_id: orderId + '-l1', product_id: 'tea', product_revision: 4, name: 'Tea', quantity: 2,
        unit_price_cents: 100, tax_snapshot: { rate_basis_points: 1600 }, recipe_snapshot: [], deal_snapshot: [],
        direct_consumption_snapshot: [] };
    const payload = { order_snapshot: { order_id: orderId, business_date: '2026-09-06', order_type: orderType,
        table_id: orderType === 'dine_in' ? '4' : null, table_revision: orderType === 'dine_in' ? 1 : null,
        lines: [line], totals: { subtotal_cents: 200, tax_cents: 0, discount_cents: 0, total_cents: 200 }, catalog_revision: 1 } };
    Object.assign(payload.order_snapshot,extra); if (extra.delivery_handoff) line.type='product';
    if (withKot) payload.kot_document = { kind: 'kot', order_id: orderId, order_type: orderType,
        table_label: orderType === 'dine_in' ? 'T4' : null, order_label: 'L-' + orderId, waiter_name: 'Ali',
        kitchen_notes: 'jaldi', lines: [{ line_id: orderId + '-l1', name: 'Tea <hot>', quantity: 2, special_notes: 'kam cheeni' }] };
    return engine.execute(command('order.hold', orderId, 0, payload));
}

(async function run() {
    // Renderer: escapes, shows the offline marker, table, notes, qty column.
    const html = renderKotHtml({ kind: 'kot', order_type: 'dine_in', table_label: 'T4', order_label: 'L-9',
        kitchen_notes: 'jaldi', lines: [{ line_id: 'a', name: 'Tea <hot>', quantity: 2, special_notes: 'kam cheeni' }] },
        { settings: { kot_left_margin_mm: 4 }, printedAtMs: 1700000000000 });
    assert.ok(html.includes('Tea &lt;hot&gt;'), 'item names are HTML-escaped');
    assert.ok(html.includes('TABLE T4') && html.includes('DINE-IN') && html.includes('kam cheeni') && html.includes('NOTE: jaldi'));
    assert.ok(html.includes('Offline slip'), 'kitchen sees it was printed by the shop PC');
    assert.ok(html.includes('margin-left: 4mm'), 'left-margin setting honoured');

    // Routing plan: no printer → nothing; counter copy only for dine-in when enabled.
    assert.deepStrictEqual(planKotPrints({ document: { order_type: 'dine_in' } }, {}), []);
    assert.deepStrictEqual(planKotPrints({ document: { order_type: 'dine_in' } }, { kot_printer: 'K1', silent_print_enabled: false }), []);
    assert.deepStrictEqual(planKotPrints({ document: { order_type: 'dine_in' } },
        { counter_kot_enabled: true, counter_kot_printer: 'Counter-80' }), [],
    'a counter copy cannot substitute for an unconfigured kitchen printer');
    assert.strictEqual(shouldHandBackToCloud({ hold_synced_at_ms: 1 }, [], false), true, 'synced + no plan → instant cloud failover');
    assert.strictEqual(shouldHandBackToCloud({ hold_synced_at_ms: 1 }, [{ printer: 'K1' }], true), true, 'synced + local print failed → instant cloud failover');
    assert.strictEqual(shouldHandBackToCloud({}, [], false), false, 'unsynced + no plan stays local');
    assert.strictEqual(shouldHandBackToCloud({ hold_synced_at_ms: 1 }, [{ printer: 'K1' }], false), false, 'synced + healthy plan stays local');
    assert.deepStrictEqual(planKotPrints({ document: { order_type: 'takeaway' } },
        { kot_printer: 'K1', counter_kot_enabled: true, counter_kot_printer: 'C1' }).map((p) => p.printer), ['K1']);
    assert.deepStrictEqual(planKotPrints({ document: { order_type: 'dine_in' } },
        { kot_printer: 'K1', counter_kot_enabled: true, counter_kot_printer: 'C1' }).map((p) => p.printer), ['K1', 'C1']);

    // Drain: one kitchen slip per offline hold, counter copy for dine-in, never twice.
    const engine = engineWith({ print: { kot_printer: 'Kitchen-80', counter_kot_enabled: true, counter_kot_printer: 'Counter-80', silent_print_enabled: true } });
    hold(engine, 'o-dine', 'dine_in', true);
    hold(engine, 'o-take', 'takeaway', true);
    hold(engine, 'o-nokot', 'takeaway', false);
    const prints = [];
    let failNext = 1;
    const printHtml = async (h, printer, type) => {
        prints.push({ printer, type, offline: h.includes('Offline slip'), copy: h.includes('COUNTER COPY') });
        if (failNext > 0) { failNext--; return { success: false, error: 'Printer offline' }; }
        return { success: true };
    };
    const deps = { printHtml, deviceId: 'dev-1', now: () => clock, log: () => {} };
    let result = await drainLocalKotQueue(engine, deps);
    assert.strictEqual(prints.filter((p) => p.type === 'kot').length, prints.length, 'every slip prints as jobType kot');
    // First job failed once (printer offline) → requeued; second printed.
    assert.strictEqual(result.printed + result.failed, 2, 'only the two holds WITH a kot document are print jobs');
    assert.strictEqual(result.failed, 1);
    assert.strictEqual(result.printed, 1);
    const q = engine.snapshot().print_queue;
    const failedId = Object.keys(q).find((id) => q[id].status === 'queued');
    assert.ok(failedId, 'failed slip stays queued');
    assert.strictEqual(q[failedId].last_error, 'Printer offline');
    assert.ok(!q['kot:o-nokot'], 'a hold without a kot document never creates a slip');
    // Same tick again: the failed one is inside its backoff → nothing happens.
    result = await drainLocalKotQueue(engine, deps);
    assert.deepStrictEqual([result.printed, result.failed], [0, 0]);
    // Backoff over: it prints, and the completed one is NOT printed again.
    clock += 10 * 60 * 1000;
    const before = prints.length;
    result = await drainLocalKotQueue(engine, deps);
    assert.strictEqual(result.printed, 1);
    assert.strictEqual(Object.values(engine.snapshot().print_queue).filter((j) => j.status === 'completed').length, 2);
    const dineCopies = prints.slice(before).filter((p) => p.copy);
    const kitchenSlips = prints.filter((p) => p.printer === 'Kitchen-80');
    assert.strictEqual(prints.filter((p) => p.printer === 'Counter-80').length, 1, 'dine-in gets exactly one counter copy');
    assert.strictEqual(dineCopies.length <= 1, true);
    assert.strictEqual(kitchenSlips.length, 3, 'kitchen: dine (fail+retry) + takeaway = 3 attempts');
    assert.strictEqual(prints.length, 4, 'a failed kitchen slip never prints its counter copy early');
    result = await drainLocalKotQueue(engine, deps);
    assert.deepStrictEqual([result.printed, result.failed, prints.length], [0, 0, 4], 'completed slips never re-print');
    assert.strictEqual(engine.eventStore.pending(100).filter((e) => String(e.payload.aggregate_id).startsWith('kot:')).length, 0,
        'local slips never enter the cloud outbox');

    // No printer settings yet (snapshot not fetched): slip is kept, not dropped.
    const bare = engineWith({});
    hold(bare, 'o-bare', 'takeaway', true);
    const bareDeps = { printHtml: async () => ({ success: true }), deviceId: 'dev-1', now: () => clock, log: () => {} };
    result = await drainLocalKotQueue(bare, bareDeps);
    assert.deepStrictEqual([result.printed, result.failed], [0, 1]);
    assert.strictEqual(bare.snapshot().print_queue['kot:o-bare'].last_error, 'kot_printer_not_configured');
    assert.strictEqual(bare.snapshot().print_queue['kot:o-bare'].status, 'queued');
    engine.close(); bare.close();

    // ── Durable ack + bounded handoff (cloud stamps only after a REAL print) ──
    const kotEvents = (eng) => eng.eventStore.pending(100).filter((e) => String(e.payload.aggregate_id).startsWith('kot:'));
    const heldEvent = (eng, orderId) => eng.eventStore.pending(100).find((e) => e.type === 'order.held' && String(e.payload.aggregate_id) === orderId);
    const printSettings = { print: { kot_printer: 'Kitchen-80', silent_print_enabled: true } };

    // This batch saw both holds offline. While the first slip was blocked,
    // the second hold reached the cloud and its local handoff window ended.
    const wake = engineWith(printSettings);
    wake.eventStore.now = () => clock;
    hold(wake, 'blocked-slip', 'takeaway', true);
    hold(wake, 'synced-later', 'takeaway', true);
    let releaseFirst;
    const printed = [];
    const wakeDrain = drainLocalKotQueue(wake, { scope, deviceId: 'dev-1', now: () => clock,
        printHtml: async html => {
            printed.push(html.includes('L-blocked-slip') ? 'first' : 'second');
            if (printed.length === 1) await new Promise(resolve => { releaseFirst = resolve; });
            return { success: true };
        },
    });
    wake.eventStore.markSent([heldEvent(wake, 'synced-later').id], {});
    clock += 6 * 60 * 1000;
    releaseFirst();
    const finished = await wakeDrain;
    assert.deepStrictEqual(printed, ['first'], 'a stale batch cannot print after cloud handoff');
    assert.deepStrictEqual([finished.printed, finished.handed_back], [1, 1]);
    const handoff = kotEvents(wake).filter(e => e.payload.data.order_id === 'synced-later');
    assert.strictEqual(handoff.length, 1);
    assert.strictEqual(handoff[0].payload.command_type, 'print.fail');
    assert.strictEqual(handoff[0].payload.data.error, 'local_kot_handoff_timeout');
    assert.strictEqual(handoff[0].payload.data.terminal, true);
    wake.close();

    // An overlapping drain failed the second slip and scheduled a retry.
    // The original batch must not immediately bypass that new backoff.
    const retries = engineWith(printSettings);
    hold(retries, 'slow', 'takeaway', true);
    hold(retries, 'retry', 'takeaway', true);
    let releaseSlow;
    let retryCount = 0;
    const retryDeps = { scope, deviceId: 'dev-1', now: () => clock,
        printHtml: async html => {
            if (html.includes('L-slow')) {
                await new Promise(resolve => { releaseSlow = resolve; });
                return { success: true };
            }
            retryCount++;
            return { success: retryCount > 1, error: 'offline' };
        },
    };
    const slowDrain = drainLocalKotQueue(retries, retryDeps);
    const secondDrain = await drainLocalKotQueue(retries, retryDeps);
    assert.strictEqual(secondDrain.failed, 1);
    releaseSlow();
    await slowDrain;
    assert.strictEqual(retryCount, 1, 'a stale batch cannot skip a newer retry timer');
    assert.strictEqual(retries.snapshot().print_queue['kot:retry'].attempts, 1);
    clock += 5000;
    assert.strictEqual((await drainLocalKotQueue(retries, retryDeps)).printed, 1);
    assert.strictEqual(retryCount, 2);
    assert.strictEqual(kotEvents(retries).length, 2);
    retries.close();

    // A fresh settings snapshot can reassign a queue while a previous print
    // is in progress. The next slip must respect the new machine assignment.
    const routed = engineWith(printSettings);
    hold(routed, 'pause-routing', 'takeaway', true);
    hold(routed, 'changed-routing', 'takeaway', true);
    const destinations = [];
    const routeDeps = { scope, deviceId: 'dev-1', now: () => clock,
        printHtml: async (_, printer) => {
            destinations.push(printer);
            if (destinations.length === 1) {
                const payload = { settings: { print: { kot_printer: 'Kitchen-80', kot_printer_device: 'dev-2' } } };
                routed.importSnapshot({ schema: 'local-core.snapshot.v1', revision: 2, scope,
                    hash: crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex'), payload });
            }
            return { success: true };
        },
    };
    const rerouted = await drainLocalKotQueue(routed, routeDeps);
    assert.deepStrictEqual(destinations, ['Kitchen-80'], 'do not print another machine’s slip');
    assert.deepStrictEqual([rerouted.printed, rerouted.failed], [1, 1]);
    assert.strictEqual(routed.snapshot().print_queue['kot:changed-routing'].status, 'queued');
    routed.eventStore.markSent([heldEvent(routed, 'changed-routing').id], {});
    clock += 5000;
    assert.strictEqual((await drainLocalKotQueue(routed, routeDeps)).handed_back, 1);
    assert.deepStrictEqual(destinations, ['Kitchen-80']);
    routed.close();

    // 1) Successful print → ONE print.complete (kind kot, order_id, printed_at_ms) rides the outbox; never twice.
    const ackEng = engineWith(printSettings);
    hold(ackEng, 'o-ack', 'takeaway', true);
    let ackPrints = 0;
    const ackDeps = { printHtml: async () => { ackPrints++; return { success: true }; }, deviceId: 'dev-1', now: () => clock, log: () => {}, scope };
    result = await drainLocalKotQueue(ackEng, ackDeps);
    assert.deepStrictEqual([result.printed, result.acked, result.handed_back, ackPrints], [1, 1, 0, 1]);
    let acks = kotEvents(ackEng);
    assert.strictEqual(acks.length, 1, 'exactly one durable ack for one printed slip');
    assert.strictEqual(acks[0].type, 'print.completed');
    assert.strictEqual(acks[0].payload.command_type, 'print.complete');
    assert.strictEqual(acks[0].payload.aggregate_id, 'kot:o-ack');
    assert.deepStrictEqual([acks[0].payload.data.kind, acks[0].payload.data.order_id], ['kot', 'o-ack']);
    assert.strictEqual(acks[0].payload.data.printed_at_ms, clock);
    assert.strictEqual(ackEng.snapshot().print_queue['kot:o-ack'].status, 'completed');
    result = await drainLocalKotQueue(ackEng, ackDeps);
    assert.deepStrictEqual([result.printed, result.acked, ackPrints, kotEvents(ackEng).length], [0, 0, 1, 1], 'completed slip: no reprint, no second ack');
    ackEng.close();

    // 2) Hold already ACCEPTED by the cloud and local print fails → instant
    //    hand-back (no 3–5 minute wait). Unsynced holds still retry locally.
    const backEng = engineWith(printSettings);
    hold(backEng, 'o-back', 'takeaway', true);
    let backPrints = 0;
    const backDeps = { printHtml: async () => { backPrints++; return { success: false, error: 'Printer offline' }; }, deviceId: 'dev-1', now: () => clock, log: () => {}, scope };
    result = await drainLocalKotQueue(backEng, backDeps);
    assert.deepStrictEqual([result.failed, result.handed_back, backPrints], [1, 0, 1], 'unsynced hold: keeps trying the local printer');
    backEng.eventStore.now = () => clock; // outbox stamps use the same wall clock as the drain
    backEng.eventStore.markSent([heldEvent(backEng, 'o-back').id], {});
    clock += 6 * 1000; // past the first 5s retry backoff, still inside the 3 min window
    result = await drainLocalKotQueue(backEng, backDeps);
    assert.deepStrictEqual([result.failed, result.handed_back, backPrints], [0, 1, 2], 'synced + local fail: instant cloud failover');
    const backJob = backEng.snapshot().print_queue['kot:o-back'];
    assert.strictEqual(backJob.status, 'failed');
    assert.strictEqual(backJob.last_error, 'Printer offline');
    acks = kotEvents(backEng);
    assert.strictEqual(acks.length, 1);
    assert.strictEqual(acks[0].payload.command_type, 'print.fail');
    assert.strictEqual(acks[0].payload.data.terminal, true);
    assert.deepStrictEqual([acks[0].payload.data.kind, acks[0].payload.data.order_id], ['kot', 'o-back']);
    result = await drainLocalKotQueue(backEng, backDeps);
    assert.deepStrictEqual([result.failed, result.handed_back, backPrints, kotEvents(backEng).length], [0, 0, 2, 1], 'a handed-back slip is never retried locally');
    backEng.close();

    // 2b) Silent print off / missing kot_printer after cloud accept: hand back
    //     WITHOUT trying a local printer (nothing to print to).
    const silentEng = engineWith({ print: { silent_print_enabled: false, kot_printer: 'Kitchen-80' } });
    hold(silentEng, 'o-silent', 'takeaway', true);
    silentEng.eventStore.now = () => clock;
    silentEng.eventStore.markSent([heldEvent(silentEng, 'o-silent').id], {});
    let silentPrints = 0;
    result = await drainLocalKotQueue(silentEng, {
        printHtml: async () => { silentPrints++; return { success: true }; },
        deviceId: 'dev-1', now: () => clock, log: () => {}, scope,
    });
    assert.deepStrictEqual([result.handed_back, result.failed, silentPrints], [1, 0, 0]);
    assert.strictEqual(silentEng.snapshot().print_queue['kot:o-silent'].last_error, 'local_kot_printer_unavailable');
    silentEng.close();

    // 2c) The counter-copy queue is configured but the kitchen queue is not.
    // Never print the counter copy as the primary kitchen slip or acknowledge
    // kitchen delivery. A synced hold hands back to the cloud immediately.
    const counterOnly = engineWith({ print: { counter_kot_enabled: true, counter_kot_printer: 'Counter-80' } });
    hold(counterOnly, 'o-counter-only', 'dine_in', true);
    counterOnly.eventStore.now = () => clock;
    counterOnly.eventStore.markSent([heldEvent(counterOnly, 'o-counter-only').id], {});
    let counterOnlyPrints = 0;
    result = await drainLocalKotQueue(counterOnly, {
        printHtml: async () => { counterOnlyPrints++; return { success: true }; },
        deviceId: 'dev-1', now: () => clock, log: () => {}, scope,
    });
    assert.deepStrictEqual([counterOnlyPrints, result.printed, result.handed_back], [0, 0, 1]);
    assert.strictEqual(counterOnly.snapshot().print_queue['kot:o-counter-only'].status, 'failed');
    assert.strictEqual(kotEvents(counterOnly).filter((e) => e.payload.command_type === 'print.fail').length, 1);
    counterOnly.close();

    // With no internet there is no cloud hand-back. Keep the same kitchen
    // intent queued for recovery, and do not emit a misleading counter copy.
    const offlineCounterOnly = engineWith({ print: { counter_kot_enabled: true, counter_kot_printer: 'Counter-80' } });
    hold(offlineCounterOnly, 'o-counter-offline', 'dine_in', true);
    result = await drainLocalKotQueue(offlineCounterOnly, {
        printHtml: async () => { counterOnlyPrints++; return { success: true }; },
        deviceId: 'dev-1', now: () => clock, log: () => {}, scope,
    });
    assert.deepStrictEqual([result.printed, result.failed, counterOnlyPrints], [0, 1, 0]);
    assert.strictEqual(offlineCounterOnly.snapshot().print_queue['kot:o-counter-offline'].status, 'queued');
    offlineCounterOnly.close();

    // 3) Internet still down (hold never accepted): no handoff clock runs —
    //    the shop PC is the only printer there is, so it keeps retrying.
    const downEng = engineWith(printSettings);
    hold(downEng, 'o-down', 'takeaway', true);
    let downPrints = 0;
    const downDeps = { printHtml: async () => { downPrints++; return { success: downPrints >= 3, error: 'Printer offline' }; }, deviceId: 'dev-1', now: () => clock, log: () => {}, scope };
    for (let i = 0; i < 3; i++) { clock += 60 * 60 * 1000; result = await drainLocalKotQueue(downEng, downDeps); }
    assert.strictEqual(downPrints, 3, 'hours after an unsynced hold it still tries locally');
    assert.strictEqual(result.printed, 1);
    assert.strictEqual(downEng.snapshot().print_queue['kot:o-down'].status, 'completed');
    assert.strictEqual(kotEvents(downEng).filter((e) => e.payload.command_type === 'print.complete').length, 1);
    downEng.close();

    // 4) Agent restart between hold and drain: the slip survives in the
    //    journal and prints exactly once after the restart (one ack).
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-kot-restart-'));
    const mk = () => {
        const eng = new LocalCoreDomain({ dataDir: dir, encryptionKey: KEY, authorityScope: scope, authority: ownerAuthority(), now: () => clock });
        return eng;
    };
    let first = mk();
    const payload = { catalog: { revision: 1, products: [{ id: 'tea', revision: 4 }], ingredients: [], tables: [] },
        orders: {}, sales: {}, tables: {}, stock: {}, recipes: {}, customers: {}, cash_days: {}, staff_sessions: {}, settings: printSettings };
    first.importSnapshot({ schema: 'local-core.snapshot.v1', revision: 1, scope,
        hash: crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex'), payload });
    hold(first, 'o-restart', 'takeaway', true);
    first.close();
    const second = mk();
    assert.strictEqual(second.snapshot().print_queue['kot:o-restart'].status, 'queued', 'slip survives the restart');
    let restartPrints = 0;
    const restartDeps = { printHtml: async () => { restartPrints++; return { success: true }; }, deviceId: 'dev-1', now: () => clock, log: () => {}, scope };
    result = await drainLocalKotQueue(second, restartDeps);
    assert.deepStrictEqual([result.printed, result.acked, restartPrints], [1, 1, 1]);
    assert.strictEqual(kotEvents(second).length, 1);
    second.close();

    // A restart before printer transport may retry. A restart after the
    // transport marker must not print again: paper may already be in the tray.
    const recoveryDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-kot-interrupted-'));
    const reopen = (processId) => new LocalCoreDomain({ dataDir: recoveryDir, encryptionKey: KEY,
        authorityScope: scope, authority: ownerAuthority(), now: () => clock, printProcessId: processId });
    first = reopen('before-restart');
    first.importSnapshot({ schema: 'local-core.snapshot.v1', revision: 1, scope,
        hash: crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex'), payload });
    hold(first, 'o-before-transport', 'takeaway', true);
    first.claimLocalPrint('kot:o-before-transport', 'dev-1');
    first.close();
    let recovered = reopen('after-restart');
    assert.deepStrictEqual(recovered.interruptedLocalPrints(), []);
    assert.strictEqual(recovered.snapshot().print_queue['kot:o-before-transport'].status, 'queued');
    result = await drainLocalKotQueue(recovered, restartDeps);
    assert.strictEqual(result.printed, 1);
    hold(recovered, 'o-after-transport', 'takeaway', true);
    const uncertainClaim = recovered.claimLocalPrint('kot:o-after-transport', 'dev-1');
    recovered.markLocalPrintTransport('kot:o-after-transport', uncertainClaim.claim_token);
    recovered.close();
    recovered = reopen('second-restart');
    assert.deepStrictEqual(recovered.interruptedLocalPrints(), [{ id: 'kot:o-after-transport', order_id: 'o-after-transport' }]);
    assert.strictEqual(recovered.localPrintJobs().length, 0, 'unknown physical outcome is never automatically reprinted');
    assert.deepStrictEqual(recovered.interruptedLocalPrints(), [{ id: 'kot:o-after-transport', order_id: 'o-after-transport' }],
        'interrupted claim remains visible on repeated heartbeat inspection');
    recovered.close();

    const late = engineWith(printSettings);
  hold(late, 'o-late', 'takeaway', true);
  let settle, dispatches = 0;
  const uncertainOrders = [];
  const delayed = { ...restartDeps, onUncertain: id => uncertainOrders.push(id),
    printHtml: () => new Promise(resolve => { dispatches++; settle = resolve; }) };
  const waiting = drainLocalKotQueue(late, delayed);
  await drainLocalKotQueue(late, delayed);
  late.eventStore.now = () => clock;
  late.eventStore.markSent([heldEvent(late, 'o-late').id], {});
  settle({ success: false, error: 'driver timeout', uncertain: true });
  settle({ success: true });
  await waiting;
  clock += 60000;
  await drainLocalKotQueue(late, delayed);
  assert.deepStrictEqual(uncertainOrders, ['o-late']);
  assert.strictEqual(dispatches, 1);
  assert.strictEqual(kotEvents(late).length, 0, 'neither a false completion nor a hand-back');
  assert.strictEqual(late.snapshot().print_queue['kot:o-late'].print_phase, 'transport_started');
  late.close();
  for (const reply of [{}, {success:true, uncertain:true}]) {
    const ambiguous = engineWith(printSettings);
    hold(ambiguous, 'o-unknown', 'takeaway', true);
    assert.strictEqual(heldEvent(ambiguous, 'o-unknown').payload.data.handoff_policy, 'confirm_before_retry');
    let sends = 0;
    const unsafe = {...restartDeps, printHtml: async () => { sends++; return reply; }};
    await drainLocalKotQueue(ambiguous, unsafe);
    clock += 60000;
    await drainLocalKotQueue(ambiguous, unsafe);
    assert.strictEqual(sends, 1);
    assert.strictEqual(kotEvents(ambiguous).length, 0);
    assert.strictEqual(ambiguous.snapshot().print_queue['kot:o-unknown'].print_phase, 'transport_started');
    ambiguous.close();
  }

  // Two overlapping timer/wake drains share the durable queue. A burst larger
    // than the cloud claim batch must still print every kitchen intent once.
    const burst = engineWith({ print: { kot_printer: 'Kitchen-80', silent_print_enabled: true } });
    for (let n = 0; n < 16; n++) hold(burst, 'overlap-' + n, 'takeaway', true);
    const seen = new Map();
    const overlapDeps = {
        deviceId: 'dev-1', now: () => clock, log: () => {}, scope,
        printHtml: async (html, printer) => {
            const label = html.match(/L-overlap-\d+/)?.[0];
            assert.ok(label, 'the real rendered slip identifies the queued order');
            assert.strictEqual(printer, 'Kitchen-80');
            seen.set(label, (seen.get(label) || 0) + 1);
            await new Promise(resolve => setTimeout(resolve, 2));
            return { success: true };
        },
    };
    const overlapping = await Promise.all([
        drainLocalKotQueue(burst, overlapDeps), drainLocalKotQueue(burst, overlapDeps),
    ]);
    assert.strictEqual(overlapping.reduce((n, x) => n + x.printed, 0), 16);
    assert.strictEqual(seen.size, 16);
    assert.ok([...seen.values()].every(n => n === 1), 'overlapping drains never duplicate an intent');
    assert.strictEqual(burst.localPrintJobs(clock).length, 0);
    assert.strictEqual(kotEvents(burst).length, 16, 'each physical success has one durable acknowledgement');
    await drainLocalKotQueue(burst, overlapDeps);
    assert.strictEqual([...seen.values()].reduce((a, b) => a + b, 0), 16);
    burst.close();

    // A failed optional counter copy must not make a successfully printed
    // kitchen ticket retry. This is the previously-working two-printer layout.
    const copyFailure = engineWith({ print: {
        kot_printer: 'Kitchen-80', counter_kot_enabled: true,
        counter_kot_printer: 'Counter-80', silent_print_enabled: true,
    } });
    hold(copyFailure, 'counter-copy-failed', 'dine_in', true);
    const copyCalls = [];
    const copyDeps = { deviceId: 'dev-1', now: () => clock, log: () => {}, scope,
        printHtml: async (_, printer) => {
            copyCalls.push(printer);
            return printer === 'Kitchen-80' ? { success: true } : { success: false, error: 'Counter offline' };
        },
    };
    const copyResult = await drainLocalKotQueue(copyFailure, copyDeps);
    assert.deepStrictEqual([copyResult.printed, copyResult.acked, copyResult.handed_back], [1, 1, 0]);
    clock += 10 * 60 * 1000;
    await drainLocalKotQueue(copyFailure, copyDeps);
    assert.deepStrictEqual(copyCalls, ['Kitchen-80', 'Counter-80']);
    assert.strictEqual(kotEvents(copyFailure).length, 1);
    assert.strictEqual(copyFailure.snapshot().print_queue['kot:counter-copy-failed'].status, 'completed');
    copyFailure.close();

    console.log('local-kot tests passed');
})().catch((e) => { console.error(e); process.exit(1); });

test('each held KOT retains only its snapshot roll and uses the current assigned queue', async () => {
    const engine = engineWith({ print: { kot_printer:'First', kot_paper:'58mm', silent_print_enabled:true } });
    hold(engine, 'before-refresh', 'takeaway', true);
    const payload = {catalog:engine.snapshot().catalog,settings:{print:{kot_printer:'Kitchen', kot_paper:'80mm', silent_print_enabled:true}}};
    engine.importSnapshot({ schema:'local-core.snapshot.v1', revision:2, scope, payload,
        hash:crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex') });
    hold(engine, 'after-refresh', 'takeaway', true);
    const calls = [];
    const deps = { scope, deviceId:'dev-1', now:()=>clock, printHtml:async (html,printer) => {
        calls.push({html,printer}); return {success:true};
    }};
    await drainLocalKotQueue(engine,deps);
    await drainLocalKotQueue(engine,deps);
    assert.strictEqual(calls.length,2);
    for (const [id,roll,width] of [['before-refresh',58,48],['after-refresh',80,72]]) {
        const slip = calls.find(c=>c.html.includes('L-'+id));
        assert.strictEqual(slip.printer,'Kitchen');
        assert.ok(slip.html.includes('name="taxnest-print-paper" content="'+roll+'mm"'));
        assert.ok(slip.html.includes('width: '+width+'mm'));
    }
    for (const kot_paper of [null,undefined,'70mm','"><script>']) {
        const slip=renderKotHtml({lines:[]},{settings:{kot_paper}});
        assert.ok(!slip.includes('taxnest-print-paper') && slip.includes('width: 72mm'));
    }
    engine.eventStore.close();
});

for (const race of ['paper out','listed','claimed','unknown','printed','WAN pending']) {
    test('delivery Hold rejection and persistent kitchen drain: '+race,async t=>{
        const dir=fs.mkdtempSync(path.join(os.tmpdir(),'rejected-delivery-'));
        let now=1700000100000, n=0;
        const open=()=>new LocalCoreDomain({dataDir:dir,encryptionKey:KEY,authorityScope:scope,authority:ownerAuthority(),
            now:()=>now,printProcessId:String(++n)});
        let engine=open();
        t.after(()=>{engine.close();fs.rmSync(dir,{recursive:true,force:true});});
        const payload={catalog:{revision:1,products:[{id:'tea',revision:4}],ingredients:[],tables:[]},
            orders:{},sales:{},tables:{},stock:{},recipes:{},cash_days:{},staff_sessions:{},
            customers:{7:{company_id:scope.company_id,id:7,name:'Sample',phone:'100',address:'First street',is_active:true}},
            settings:{print:{kot_printer:'Kitchen',silent_print_enabled:true}}};
        function refresh(revision){
            engine.importSnapshot({schema:'local-core.snapshot.v1',revision,scope,payload,
                hash:crypto.createHash('sha256').update(JSON.stringify(payload)).digest('hex')});
        }
        refresh(1);
        const id='original-delivery', key='kot:'+id;
        hold(engine,id,'delivery',true,{delivery_handoff:'cloud_collection_v1',delivery_address:'First street',
            delivery_collection_mode:'rider',customer_ref:{id:7,name:'Sample',phone:'100'}});
        const parent=engine.eventStore.pending(1)[0].id;
        const listed=engine.localPrintJobs(now)[0];
        let available=false, calls=0;
        const deps={scope,deviceId:scope.device_id,now:()=>now,printHtml:async()=>{
            calls++;
            return available?{success:true}:{success:false,error:'paper_out'};
        }};
        let claim;
        if (race==='claimed'||race==='unknown') claim=engine.claimLocalPrint(key,scope.device_id);
        if (race==='unknown') engine.markLocalPrintTransport(key,claim.claim_token);
        if (race==='printed') available=true;
        if (['paper out','WAN pending','printed'].includes(race)) {
            await drainLocalKotQueue(engine,deps);
            assert.equal(calls,1);
        }
        if (race!=='WAN pending') {
            const client=new (require('../src/local-core/cloud-sync').CloudSyncClient)({
                store:engine.eventStore,deviceUid:scope.device_id,request:async()=>({
                    ok:true,received_count:1,stored_count:1,duplicate_count:0,acknowledged_ids:[],
                    results:[{event_id:parent,status:'rejected',code:'delivery_conflict'}],
                    rejected:[{event_id:parent,error:'projection_rejected',message:'delivery_conflict'}]
                })});
            await client.sync();
            assert.equal(engine.eventStore.outboxState(parent).state,'rejected');
        }
        available=true;
        now+=60000;
        const count=calls;
        if (race==='listed') assert.throws(()=>engine.claimLocalPrint(listed.id,scope.device_id,listed.attempts||0),
            e=>e.code==='parent_hold_rejected');
        if (race==='claimed') assert.throws(()=>engine.markLocalPrintTransport(key,claim.claim_token),
            e=>e.code==='parent_hold_rejected');
        engine.close();
        engine=open();
        engine.interruptedLocalPrints();
        await drainLocalKotQueue(engine,deps);
        assert.equal(calls,count+(race==='WAN pending'?1:0),'must not dispatch after parent rejection');
        if (race==='WAN pending') return;
        assert.equal(engine.eventStore.markSent([parent]),0);
        payload.customers[7].address='Second street';
        refresh(2);
        engine.close();
        engine=open();
        await drainLocalKotQueue(engine,deps);
        assert.equal(calls,count);
        const state=engine.snapshot(), job=state.print_queue[key];
        assert.equal(state.orders[id].delivery_address,'First street');
        assert.equal(state.orders[id].customer_ref.id,7);
        assert.equal(state.orders[id].reconciliation_required,'hold_rejected');
        assert.equal(job.parent_rejected,true);
        const allowed_actions=['order.hold','order.settle'];
        const settings={...state.settings,session_identity:{role:'pos_cashier',user_id:scope.user_id},
            allowed_actions,billing_scope:'both',pra_reporting_enabled:false,permission_version:'1'};
        const summary=require('../src/local-core/counter-admission').counterSummary(scope,
            {scope,allowed_actions,expires_at:new Date(now+60000).toISOString()},{...state,settings},
            {...scope,action:'order.hold',pra_reporting_enabled:false},engine.eventStore,now).summary;
        assert.equal(summary.rejectedKitchen,1);
        assert.equal(summary.queued,0);
        assert.equal(summary.uncertain,race==='unknown'?1:0);
        assert.ok(!JSON.stringify(summary).includes('First street'));
        assert.throws(()=>engine.execute(command('order.cancel',id,1,{})),e=>e.code==='reconciliation_required');
        assert.equal(engine.localPrintJobs(now).length,0);
        if (race==='printed') assert.equal(job.status,'completed');
        if (race==='unknown') assert.equal(job.print_phase,'transport_started');
        assert.equal(engine.eventStore.outboxState(parent).state,'rejected');
    });
}


test('rejection while kitchen driver is busy preserves success and suppresses the next copy',async t=>{
    const engine=engineWith({print:{kot_printer:'Kitchen',counter_kot_enabled:true,counter_kot_printer:'Counter'}});
    t.after(()=>engine.close());
    hold(engine,'late-rejection','dine_in',true);
    const parent=engine.eventStore.pending(1)[0];
    let release;
    const printers=[];
    const deps={scope,deviceId:scope.device_id,now:()=>clock,printHtml:async(_html,printer)=>{
        printers.push(printer);
        if(printer==='Kitchen') return new Promise(resolve=>{release=resolve;});
        return {success:true};
    }};
    const drain=drainLocalKotQueue(engine,deps);
    assert.deepEqual(printers,['Kitchen']);
    engine.eventStore.markRejected([parent.id]);
    release({success:true});
    await drain;
    await drainLocalKotQueue(engine,deps);
    assert.deepEqual(printers,['Kitchen']);
    const job=engine.snapshot().print_queue['kot:late-rejection'];
    assert.equal(job.status,'completed');
    assert.equal(job.parent_rejected,true);
});
