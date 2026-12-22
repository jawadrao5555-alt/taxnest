'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..', '..');
const asset = fs.readFileSync(path.join(root, 'public/js/waiter-local-core.js'), 'utf8');
const layout = fs.readFileSync(path.join(root, 'resources/views/pos/waiter.blade.php'), 'utf8');
assert.ok(asset.includes('TAXNEST_LOCAL_CORE_WAITER_FALLBACK_V2_ATOMIC_HOLD'));
assert.ok(!/type:\s*['"]order\.(open|line\.add|line\.consume)['"]/.test(asset),
    'production waiter fallback must not retain sequential order mutations');
assert.ok(layout.includes("window.TaxNestWaiterLocalCore.fallbackOrder(attempt.body, attempt.append, {"));
assert.ok(layout.includes("this._fetchWithTimeout(attempt.url"));
assert.ok(layout.indexOf("this._fetchWithTimeout(attempt.url") <
    layout.indexOf("window.TaxNestWaiterLocalCore.fallbackOrder(attempt.body, attempt.append, {"),
    'legacy unpaired flow retains cloud before fallback');
const fallbackAt = layout.indexOf('window.TaxNestWaiterLocalCore.fallbackOrder(attempt.body, attempt.append, {');
const acceptedAt = layout.indexOf('if (!local?.ok) throw networkError;', fallbackAt);
assert.ok(acceptedAt > fallbackAt && acceptedAt < layout.indexOf('this._afterOrderSent();', fallbackAt),
    'cart clears only after durable acceptance');

let commands = [];
const state = { catalog: {
    revision: 8,
    products: [{ id: 5, revision: 3, name: 'Tea', tax_snapshot: { rate_basis_points: 1600 },
        recipe_snapshot: [{ stock_id: 9, ingredient_revision: 2, quantity: 1 }],
        deal_snapshot: [], direct_consumption_snapshot: [] }],
    tables: [{ id: 4, revision: 6, table_number: 'T4' }],
} };
const context = { window: { TaxNestLocalCore: {
    query: () => JSON.stringify({ ok: true, result: state }),
    command: (json) => { commands.push(JSON.parse(json)); return JSON.stringify({ ok: true, result: { event: { id: 'e1' } } }); },
} }, console, Date, JSON, Object, Number, String, Array, Math };
vm.createContext(context); vm.runInContext(asset, context);
const body = { hold_uuid: 'hold-1', order_type: 'dine_in', table_id: 4, tax_rate_basis_points: 1600,
    items: [{ item_id: 5, name: 'Tea', quantity: 2, unit_price: 100, special_notes: 'less sugar' }] };
const accepted = context.window.TaxNestWaiterLocalCore.fallbackOrder(body, null);
assert.strictEqual(accepted.ok, true);
assert.strictEqual(commands.length, 1, 'one cart produces exactly one durable command');
assert.strictEqual(commands[0].type, 'order.hold');
const snapshot = commands[0].payload.order_snapshot;
assert.strictEqual(snapshot.order_id, 'hold-1');
assert.strictEqual(snapshot.catalog_revision, 8);
assert.strictEqual(snapshot.table_revision, 6);
assert.strictEqual(snapshot.table_snapshot.table_number, 'T4');
assert.strictEqual(snapshot.lines[0].tax_snapshot.rate_basis_points, 1600);
assert.strictEqual(snapshot.lines[0].recipe_snapshot[0].stock_id, '9');
assert.deepStrictEqual(snapshot.lines[0].deal_snapshot, []);
assert.deepStrictEqual(snapshot.lines[0].direct_consumption_snapshot, []);
assert.strictEqual(snapshot.lines[0].special_notes, 'less sugar');
assert.strictEqual(commands[0].payload.kot_document, undefined, 'no silent KOT configured → no local slip');
const beforeAppend = commands.length;
assert.strictEqual(context.window.TaxNestWaiterLocalCore.fallbackOrder(body, 'existing').ok, false);
assert.strictEqual(commands.length, beforeAppend, 'offline append cannot partially mutate an order');

// ── Offline KOT rides inside the hold (Sep 2026) ─────────────────────────
commands = [];
const withKot = context.window.TaxNestWaiterLocalCore.fallbackOrder(
    Object.assign({}, body, { hold_uuid: 'hold-2', kitchen_notes: 'rush' }), null,
    { kot: true, waiterName: 'Ali', tableLabel: 'T4' });
assert.strictEqual(withKot.ok, true);
assert.strictEqual(withKot.kot_queued, true);
assert.strictEqual(commands.length, 1, 'KOT never becomes a second command (no print.enqueue)');
const kot = commands[0].payload.kot_document;
assert.strictEqual(kot.kind, 'kot');
assert.strictEqual(kot.order_id, 'hold-2');
assert.strictEqual(kot.table_label, 'T4');
assert.strictEqual(kot.waiter_name, 'Ali');
assert.strictEqual(kot.kitchen_notes, 'rush');
assert.deepStrictEqual(kot.lines.map(l => [l.line_id, l.name, l.quantity, l.special_notes]),
    [[commands[0].payload.order_snapshot.lines[0].line_id, 'Tea', 2, 'less sugar']]);

// ── Recipe parts come from the Local Core `recipes` projection when the
// cloud-baked catalog row carries none (the domain compares against it). ──
state.catalog.products.push({ id: 6, updated_at: '2026-09-06 10:00:00', name: 'Karahi' });
state.recipes = { '6': [{ stock_id: 'ingredient-4', quantity: 0.25, version: 1 }] };
commands = [];
const recipeHold = context.window.TaxNestWaiterLocalCore.fallbackOrder(
    { hold_uuid: 'hold-3', order_type: 'takeaway', tax_rate_basis_points: 1600,
        items: [{ item_id: 6, name: 'Karahi', quantity: 1, unit_price: 900 }] }, null);
assert.strictEqual(recipeHold.ok, true);
const recipeLine = commands[0].payload.order_snapshot.lines[0];
assert.deepStrictEqual(JSON.parse(JSON.stringify(recipeLine.recipe_snapshot)), [{ stock_id: 'ingredient-4', quantity: 0.25 }]);
assert.strictEqual(recipeLine.recipe_revision, undefined, 'no recipe revision claimed → domain skips the revision check');
assert.strictEqual(recipeLine.product_revision, '2026-09-06 10:00:00');

// ── Offline readers: tables + "meray orders" in the cloud API shapes ─────
state.catalog.floors = [{ id: 1, name: 'Hall' }];
state.catalog.tables = [
    { id: 4, revision: 6, table_number: 'T4', floor_id: 1, seats: 4, status: 'available' },
    { id: 5, revision: 1, table_number: 'T5', floor_id: 1, seats: 2, status: 'available' },
    { id: 7, revision: 1, table_number: 'T7', floor_id: 1, seats: 2, status: 'occupied' },
];
state.tables = { '7': { order_id: null, claimed_by: null, claimed_at_ms: 1000 } };
state.orders = {
    // local offline hold by waiter 10 on T4
    'hold-9': { id: 'hold-9', order_id: 'hold-9', status: 'open', held_at_ms: 1788691000000, held_by_user_id: '10',
        order_type: 'dine_in', table_id: '4', table_snapshot: { id: 4, table_number: 'T4' }, kot_job_id: 'kot:hold-9',
        customer_name: null, kitchen_notes: 'rush',
        lines: [{ line_id: 'l1', product_id: '5', name: 'Tea', quantity: 2, unit_price_cents: 10000, special_notes: null }],
        totals: { subtotal_cents: 20000, tax_cents: 3200, discount_cents: 0, total_cents: 23200 } },
    // cloud-projected held order by another waiter (11), no table (parcel)
    '300': { id: 300, order_number: 'W-300', status: 'held', created_by: 11, order_type: 'takeaway', table_id: null,
        total_amount: 50, subtotal: 50, created_at: '2026-09-06 09:00:00',
        lines: [{ id: 1, item_name: 'Roti', quantity: 5, unit_price: 10, subtotal: 50, kot_printed_at: '2026-09-06 09:00:05' }] },
    // cloud-projected held order by waiter 10 on T5
    '301': { id: 301, order_number: 'W-301', status: 'held', created_by: 10, order_type: 'dine_in', table_id: 5,
        total_amount: 120, subtotal: 120, created_at: '2026-09-06 09:30:00',
        lines: [{ id: 2, item_name: 'Chai', quantity: 1, unit_price: 120, subtotal: 120, kot_printed_at: null }] },
    // settled cloud order must never show
    '302': { id: 302, order_number: 'W-302', status: 'completed', created_by: 10, order_type: 'dine_in', table_id: 5, total_amount: 1, lines: [] },
    'held:12': { id: 12, cart: [] },
};
const tables = JSON.parse(JSON.stringify(context.window.TaxNestWaiterLocalCore.listTables()));
assert.deepStrictEqual(tables.map(t => [t.id, t.status, t.active_orders, t.floor, t.local_source]),
    [[4, 'occupied', 1, 'Hall', 'shop_pc'], [5, 'occupied', 1, 'Hall', 'shop_pc'], [7, 'occupied', 0, 'Hall', 'shop_pc']]);
assert.strictEqual(tables[0].order_id, 'hold-9');
assert.strictEqual(tables[0].held_orders[0].items_count, 1);
assert.strictEqual(tables[0].held_orders[0].total_amount, 232);
assert.deepStrictEqual(tables[0].held_orders[0].items, [{ name: 'Tea', quantity: 2 }]);
assert.strictEqual(tables[1].order_number, 'W-301');
assert.strictEqual(tables[2].occupied_since, new Date(1000).toISOString());
const mine = JSON.parse(JSON.stringify(context.window.TaxNestWaiterLocalCore.myOrders(10)));
assert.deepStrictEqual(mine.map(o => [o.id, o.order_number, o.table, o.total_amount, o.local]),
    [['hold-9', 'L-OLD9', 'T4', 232, true], [301, 'W-301', 'T5', 120, false]],
    'own local + own cloud-projected open orders, newest first, other waiters and settled orders excluded');
assert.strictEqual(mine[0].kitchen_notes, 'rush');
assert.ok(mine[0].kot_sent_at, 'a local order with a queued KOT job reports the slip as sent');
assert.deepStrictEqual(mine[0].items.map(i => [i.name, i.quantity, i.unit_price, i.subtotal]), [['Tea', 2, 100, 200]]);
assert.strictEqual(mine[1].unprinted_count, 1);
assert.strictEqual(mine[1].items[0].printed, false);
assert.strictEqual(context.window.TaxNestWaiterLocalCore.myOrders(11).length, 1);
// ── Consecutive offline orders never inherit the previous order's fields ──
// Both acceptance paths (cloud + shop-PC fallback) must run the ONE reset.
const sendAt = layout.indexOf('async send() {');
const sendEnd = layout.indexOf('_afterOrderSent() {', sendAt);
const sendSrc = layout.slice(sendAt, sendEnd);
assert.strictEqual((sendSrc.match(/this\._afterOrderSent\(\)/g) || []).length, 2,
    'cloud success and Local Core fallback success both call the shared reset');
assert.ok(!/this\.customerName\s*=/.test(sendSrc) && !/this\.cart\s*=\s*\[\]/.test(sendSrc),
    'no branch-specific partial resets remain inside sendOrder');
// Execute the blade's own reset + body construction on a simulated tablet.
function bladeMethod(name) {
    const at = layout.indexOf(name + '() {');
    assert.ok(at > 0, name + ' must exist');
    let depth = 0, i = layout.indexOf('{', at);
    for (; i < layout.length; i++) {
        if (layout[i] === '{') depth++;
        else if (layout[i] === '}' && --depth === 0) break;
    }
    return new Function(layout.slice(layout.indexOf('{', at) + 1, i));
}
const bodyStart = sendSrc.indexOf('const items = this.cart.map(');
const bodyEnd = sendSrc.indexOf('};', sendSrc.indexOf('hold_uuid: this.holdAttemptUuid')) + 2;
// Blade-baked literals ({{ ... }}) become null for this runtime check.
const buildBody = new Function(sendSrc.slice(bodyStart, bodyEnd).replace(/\{\{[\s\S]*?\}\}/g, 'null') + ' return body;');
const tablet = {
    cart: [{ name: 'Tea', quantity: 1, unit_price: 100, item_id: 5 }], cashierId: 3, orderType: 'takeaway',
    selectedTable: null, customerName: 'Ahmed', customerPhone: '03001234567', kitchenNotes: 'no onion',
    priority: true, cashTaxRate: 16, holdAttemptUuid: 'hold-first', appendOrderId: null, appendAttemptUuid: null,
    appendOrderNumber: '', appendTableLabel: '', appendCustomerLabel: '', moreOpen: true, _buttonsMode: false,
    loadMyOrders() { this.reloaded = (this.reloaded || 0) + 1; },
    loadKotAttention() { this.kotRefreshes = (this.kotRefreshes || 0) + 1; },
    reloadTablesQuiet() {},
};
commands = [];
const firstBody = buildBody.call(tablet);
assert.strictEqual(firstBody.customer_name, 'Ahmed');
assert.strictEqual(context.window.TaxNestWaiterLocalCore.fallbackOrder(firstBody, null).ok, true);
assert.strictEqual(commands[0].payload.order_snapshot.customer_name, 'Ahmed');
assert.strictEqual(commands[0].payload.order_snapshot.kitchen_notes, 'no onion');
assert.strictEqual(commands[0].payload.order_snapshot.priority, true);
bladeMethod('_afterOrderSent').call(tablet);            // what the fallback-success branch runs
assert.deepStrictEqual([tablet.cart, tablet.customerName, tablet.customerPhone, tablet.kitchenNotes, tablet.priority,
    tablet.selectedTable, tablet.holdAttemptUuid, tablet.appendAttemptUuid, tablet.appendOrderId, tablet.orderType, tablet.moreOpen],
    [[], '', '', '', false, null, null, null, null, 'dine_in', false], 'every order-scoped field is cleared after a shop-PC order');
assert.strictEqual(tablet.reloaded, 1);
assert.strictEqual(tablet.kotRefreshes, 1, 'successful send refreshes the KOT status banner');
tablet.cart = [{ name: 'Water', quantity: 1, unit_price: 50, item_id: 5 }];
tablet.holdAttemptUuid = 'hold-second';
const secondBody = buildBody.call(tablet);
assert.strictEqual(secondBody.customer_name, null);
assert.strictEqual(secondBody.customer_phone, null);
assert.strictEqual(secondBody.kitchen_notes, null);
assert.strictEqual(secondBody.priority, false);
assert.strictEqual(secondBody.order_type, 'dine_in');
assert.strictEqual(context.window.TaxNestWaiterLocalCore.fallbackOrder(secondBody, null).ok, true);
const second = commands[1].payload.order_snapshot;
assert.strictEqual(second.order_id, 'hold-second');
assert.strictEqual(second.customer_name, null, 'second offline order carries no previous customer');
assert.strictEqual(second.customer_phone, null);
assert.strictEqual(second.kitchen_notes, null, 'second offline order carries no previous kitchen note');
assert.strictEqual(second.priority, false, 'urgent flag does not leak into the next order');
console.log('waiter atomic Local Core production hook tests passed');
const test = require('node:test');
test('restoring cloud connectivity reloads the table list after a LAN fallback', async () => {
    const at = layout.indexOf('async reloadTablesQuiet() {');
    const end = layout.indexOf('        // Buttons-view', at);
    const reload = new Function('return ({' + layout.slice(at, end) + '}).reloadTablesQuiet;')();
    const requests = [];
    const cloudTables = [{ id: 4, status: 'available' }];
    const responses = [
        { status: 503, ok: false },
        { status: 200, ok: true, headers: new Map([['ETag', 'cloud-v1']]), json: async () => cloudTables },
        { status: 304, ok: false },
    ];
    const tablet = {
        _tableRequestSerial: 0,
        _tableEtag: 'cloud-v1',
        async _fetchWithTimeout(url, options) {
            requests.push(options.headers);
            return responses.shift();
        },
    };
    const localMethodAt = layout.indexOf('        _tablesFromLocalCore() {');
    const localMethodEnd = layout.indexOf('        _myOrdersFromLocalCore()', localMethodAt);
    tablet._tablesFromLocalCore = new Function('window', 'return ({' +
        layout.slice(localMethodAt, localMethodEnd) + '})._tablesFromLocalCore;')(context.window);
    await reload.call(tablet);
    assert.strictEqual(tablet.tablesLocal, true);
    assert.strictEqual(tablet._tableEtag, null);
    await reload.call(tablet);
    assert.strictEqual(requests[1]['If-None-Match'], undefined);
    assert.deepStrictEqual(tablet.tables, cloudTables);
    assert.strictEqual(tablet.tablesLocal, false);
    await reload.call(tablet);
    assert.strictEqual(requests[2]['If-None-Match'], 'cloud-v1');
    assert.deepStrictEqual(tablet.tables, cloudTables);
});

test('a late pre-reconnect table poll cannot overwrite the recovered cloud list', async () => {
    const at = layout.indexOf('async reloadTablesQuiet() {');
    const end = layout.indexOf('        // Buttons-view', at);
    const reload = new Function('return ({' + layout.slice(at, end) + '}).reloadTablesQuiet;')();
    const deferred = () => {
        let resolve, reject;
        const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
        return { promise, resolve, reject };
    };
    const recovered = [{ id: 4, status: 'occupied', order_id: 843 }];
    const stale = [{ id: 4, status: 'available' }];
    const jsonResponse = (rows, etag) => ({
        status: 200, ok: true, headers: new Map([['ETag', etag]]), json: async () => rows,
    });

    for (const scenario of ['offline-status', 'offline-throw', 'old-headers', 'old-body']) {
        const late = deferred();
        const parsing = deferred();
        let requests = 0;
        let lanReads = 0;
        const tablet = {
            _tableRequestSerial: 0,
            _tableEtag: null,
            tablesLocal: true,
            tablesError: true,
            tables: stale,
            _tablesFromLocalCore() {
                lanReads++;
                this.tables = stale;
                this.tablesLocal = true;
                this._tableEtag = null;
                return true;
            },
            _fetchWithTimeout() {
                if (++requests === 1) {
                    if (scenario === 'old-body') return Promise.resolve({
                        ...jsonResponse(stale, 'stale'),
                        json() { parsing.resolve(); return late.promise; },
                    });
                    return late.promise;
                }
                return Promise.resolve(jsonResponse(recovered, 'recovered'));
            },
        };

        const offlinePoll = reload.call(tablet);
        if (scenario === 'old-body') await parsing.promise;
        await reload.call(tablet);
        if (scenario === 'offline-throw') late.reject(new Error('network_timeout'));
        if (scenario === 'offline-status') late.resolve({ status: 503, ok: false });
        if (scenario === 'old-headers') late.resolve(jsonResponse(stale, 'stale'));
        if (scenario === 'old-body') late.resolve(stale);
        await offlinePoll;

        assert.equal(lanReads, 0, scenario);
        assert.deepStrictEqual(tablet.tables, recovered, scenario);
        assert.equal(tablet.tablesLocal, false, scenario);
        assert.equal(tablet.tablesError, false, scenario);
        assert.equal(tablet._tableEtag, 'recovered', scenario);
    }
});

test('paired shop PC owns the attempt through lost acknowledgement and scope changes', async () => {
    const code = layout.slice(sendAt, layout.indexOf('// Task 1010: crypto', sendAt))
        .replace(/\{\{.*?\}\}/g, 'false').replace(/@js\(__\('[^']+'\)\)/g,"'message'");
    const ids = [];
    let route = 'local', network = 0;
    const window = {confirm:()=>true, TaxNestWaiterLocalCore:{
        authority:()=>route,
        fallbackOrder:async body=>{
            ids.push(body.hold_uuid);
            if (ids.length===1) throw Error('ack lost');
            return {ok:true};
        },
    }};
    const pos=vm.runInNewContext('({'+code+'})',{window});
    Object.assign(pos,{cart:[{item_id:5,name:'Tea',quantity:1,unit_price:80}],
        selectedTable:{id:4,table_number:'T4'},orderType:'dine_in',_newHoldUuid:()=> 'paired-fixture',
        _fetchWithTimeout:async()=>{network++;throw Error('unexpected cloud send');},
        showToast(){},loadMyOrders(){},loadKotAttention(){},reloadTablesQuiet(){}});
    await pos.send();
    assert.equal(pos.cart.length,1);
    assert.equal(pos.sending,false);
    for(route of ['blocked','cloud']){
        await pos.send();
        assert.ok(pos.pendingSend);
        assert.equal(ids.length,1);
    }
    route='local';
    await pos.send();
    assert.equal(network,0);
    assert.deepStrictEqual(ids,['paired-fixture','paired-fixture']);
    assert.equal(pos.cart.length,0);
    assert.equal(pos.pendingSend,null);
});
