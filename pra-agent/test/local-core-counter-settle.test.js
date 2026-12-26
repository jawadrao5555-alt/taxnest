'use strict';

/*
 * Pure Node test: node test/local-core-counter-settle.test.js
 *
 * Offline waiter/counter lane, counter side: a waiter tablet holds an order
 * on the shop PC while the net is down (waiter-local-core.js fallback with a
 * recipe-backed product), the counter maps the Local Core `orders` projection
 * into its held-orders list, recalls it and settles cash locally through the
 * SAME client normalizer the sale screen uses. The domain must accept the
 * settlement and the outbox must carry a durable `order.settled` whose sale
 * lines are the frozen held lines VERBATIM (the cloud's held-snapshot match).
 */
const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const vm = require('vm');
const { LocalCoreDomain } = require('../src/local-core/domain');
// Values cross vm realms (Array/Object prototypes differ) — compare by JSON.
const same = (a, b, msg) => assert.strictEqual(JSON.stringify(a), JSON.stringify(b), msg);

const root = path.join(__dirname, '..', '..');
const KEY = crypto.createHash('sha256').update('local-core-counter-settle').digest();
const scope = { company_id: 'co-1', branch_id: 'br-1', device_id: 'dev-1', user_id: 'user-1' };
const authority = { lease_id: 17, token: 'opaque-owner-token', signing_secret: 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    next_sequence: 1, prev_hash: '0'.repeat(64), scope, owner: true, allowed_actions: ['*'] };

// ── Shop PC domain with a recipe-backed product and a plain one ──────────
const products = [
    { id: 5, revision: 3, name: 'Tea', is_tax_exempt: false },
    { id: 6, revision: 1, name: 'Water', is_tax_exempt: true },
];
const tables = [{ id: 4, revision: 6, table_number: 'T4' }];
const recipes = { '5': [{ stock_id: 'ingredient-9', ingredient_revision: 2, quantity: 1 }] };
const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-counter-settle-'));
const engine = new LocalCoreDomain({ dataDir, encryptionKey: KEY, authorityScope: scope, authority });
engine.importSnapshot({
    schema: 'local-core.snapshot.v1', revision: 1, scope,
    hash: crypto.createHash('sha256').update('counter-settle-baseline').digest('hex'),
    payload: { catalog: { revision: 1, products, ingredients: [{ id: 'ingredient-9', revision: 2, name: 'Tea leaves' }], tables },
        orders: {}, sales: {}, tables: {}, stock: { 'ingredient-9': 40 }, recipes, customers: {}, cash_days: {}, staff_sessions: {}, settings: {} },
});
let serial = 0;
function run(wire) {
    serial += 1;
    return engine.execute(Object.assign({ v: 1, at_ms: 1757145600000 + serial, scope }, wire, {
        id: wire.id || ('command-' + serial), expected_revision: Number(wire.expected_revision || 0),
    }));
}

// ── 1. Waiter tablet holds offline (production fallback asset) ───────────
const waiterCommands = [];
const waiterState = { catalog: { revision: 1, products, tables }, recipes };
const waiterCtx = { window: { TaxNestLocalCore: {
    query: () => JSON.stringify({ ok: true, result: waiterState }),
    command: (json) => {
        const wire = JSON.parse(json);
        waiterCommands.push(wire);
        const result = run(wire);
        return JSON.stringify({ ok: true, result });
    },
} }, console, Date, JSON, Object, Number, String, Array, Math };
vm.createContext(waiterCtx);
vm.runInContext(fs.readFileSync(path.join(root, 'public/js/waiter-local-core.js'), 'utf8'), waiterCtx);
const held = waiterCtx.window.TaxNestWaiterLocalCore.fallbackOrder({
    hold_uuid: 'waiter-hold-1', order_type: 'dine_in', table_id: 4, tax_rate_basis_points: 1600,
    tax_inclusive: false, tax_menu_rate_basis_points: null, kitchen_notes: 'rush',
    items: [
        { item_id: 5, name: 'Tea', quantity: 2, unit_price: 100, special_notes: 'less sugar' },
        { item_id: 6, name: 'Water', quantity: 1, unit_price: 50, is_tax_exempt: true },
    ],
}, null, { kot: true, waiterName: 'Ali', tableLabel: 'T4' });
assert.strictEqual(held.ok, true, 'offline waiter hold accepted by the shop PC');
assert.strictEqual(waiterCommands.length, 1);
const heldLines = waiterCommands[0].payload.order_snapshot.lines;
same(heldLines[0].tax_snapshot,
    { rate_basis_points: 1600, exempt: false, inclusive: false, menu_rate_basis_points: null },
    'waiter-held lines freeze the canonical tax_snapshot shape');
assert.strictEqual(heldLines[0].has_recipe, true);
assert.strictEqual(heldLines[0].recipe_snapshot[0].stock_id, 'ingredient-9');
assert.strictEqual(heldLines[1].has_recipe, false);
assert.strictEqual(heldLines[1].tax_snapshot.exempt, true);

// ── 2. Counter maps the `orders` projection into its held list ───────────
const desktopCalls = [];
const counterWindow = {
    nestposDesktop: { localCore: {
        version: 1,
        // Electron IPC structured-clones the wire; the vm realm boundary here
        // needs the same round-trip or plain-object checks see a foreign realm.
        command(wire) { wire = JSON.parse(JSON.stringify(wire)); desktopCalls.push(wire); try { return Promise.resolve(Object.assign({ ok: true, success: true, state: 'pending' }, run(wire))); }
            catch (e) { return Promise.resolve({ ok: false, success: false, state: 'rejected', error: e.code || e.message }); } },
        query(q) {
            const snap = engine.snapshot();
            if (q.projection === 'revisions') return Promise.resolve({ ok: true, state: 'local', data: engine.revision ? engine.revision(q.id) : (snap.revisions || {})[q.id] });
            return Promise.resolve({ ok: true, state: 'local', data: snap[q.projection] });
        },
    } },
    addEventListener() {}, dispatchEvent() {},
};
const counterCtx = {
    window: counterWindow,
    document: { documentElement: { setAttribute() {} }, body: { appendChild() {} }, createElement() { return { style: {}, setAttribute() {} }; }, addEventListener() {} },
    CustomEvent: function (name, init) { this.type = name; this.detail = init.detail; },
    AbortController, setTimeout, clearTimeout,
    fetch() { return Promise.reject(new TypeError('network down')); },
};
vm.runInNewContext(fs.readFileSync(path.join(root, 'public/js/nestpos-local-core.js'), 'utf8'), counterCtx);
const NestPosLocal = counterWindow.NestPosLocal;
assert.ok(NestPosLocal && NestPosLocal.offlineHeld, 'counter client exposes the offline held-order mappers');

const projection = engine.snapshot().orders['waiter-hold-1'];
assert.ok(projection && projection.status === 'open');
assert.ok(projection.kot_job_id, 'offline KOT job recorded on the order');
const row = NestPosLocal.offlineHeld.rowFromProjection(projection, {
    revision: 1, table_number: (id) => 'T' + id, staff_fallback: 'Shop PC',
});
assert.strictEqual(row.local, true);
assert.strictEqual(row.id, 'waiter-hold-1');
assert.strictEqual(row.business_date, projection.business_date,
    'counter carries the immutable held-order business date across midnight');
assert.strictEqual(row.table.table_number, 'T4');
assert.strictEqual(row.total_amount, 282, '2×100 @16% + 50 exempt = 282');
assert.strictEqual(row.items.length, 2);
assert.strictEqual(row.items[0].has_recipe, true, 'recipe applicability survives the counter mapping');
same(row.items[0].recipe_snapshot, [{ stock_id: 'ingredient-9', ingredient_revision: 2, quantity: 1 }]);
assert.strictEqual(row.items[0].deal_snapshot, null, 'non-deal lines carry no deal snapshot');
assert.strictEqual(row.items[1].is_tax_exempt, true);
assert.ok(row.items[0].kot_printed_at, 'counter sees the slip as already queued on the shop PC');
same(row.items[0].local_line, projection.lines[0], 'the complete immutable held line rides on the item');

// ── 3. Counter settles cash from the frozen lines ────────────────────────
const settlement = NestPosLocal.offlineHeld.settlementFromRow(row, { discount_cents: 0 });
assert.ok(settlement, 'settlement facts derive from the frozen lines');
assert.strictEqual(settlement.totals.subtotal, 250);
assert.strictEqual(settlement.totals.tax_amount, 32);
assert.strictEqual(settlement.totals.total_amount, 282);
assert.strictEqual(settlement.items[0].has_recipe, true);
assert.strictEqual(settlement.items[1].has_recipe, false);
same(settlement.items[1].recipe_snapshot, []);
for (const key of ['line_id', 'product_id', 'quantity', 'unit_price_cents']) {
    assert.strictEqual(String(settlement.items[0][key]), String(heldLines[0][key]), key + ' matches the held line');
}
for (const key of ['tax_snapshot', 'recipe_snapshot', 'direct_consumption_snapshot']) {
    same(settlement.items[0][key], heldLines[0][key], key + ' is carried verbatim');
}
// A card settlement keeps the hold-time rate: the cloud compares tax_snapshot
// with the frozen hold, so re-rating would strand the sale.
const asCard = NestPosLocal.offlineHeld.settlementFromRow(row, {});
assert.strictEqual(asCard.tax_pricing.rate_basis_points, 1600);

const sale = {
    offline_uuid: 'pay-1', business_date: row.business_date, payment_method: 'cash',
    incoming_order_id: null, recalled_order_id: null, table_id: 4, online_payment_confirmed: false,
    order_ref: { id: 'waiter-hold-1', order_number: row.order_number, order_type: 'dine_in', table_id: 4 },
    customer_ref: { id: null, name: null, phone: null }, customer_id: null, delivery_address: null,
    discount_type: 'amount', discount_value: 0, cash_received: 300, terminal_id: null,
    items: settlement.items, totals: settlement.totals, tax_pricing: settlement.tax_pricing,
};
const normalized = NestPosLocal.normalizeHeldSaleSnapshot('waiter-hold-1', sale);
assert.strictEqual(normalized.totals.total_cents, 28200);
assert.strictEqual(normalized.items[0].has_recipe, true);

(async () => {
    const result = await NestPosLocal.heldOrder.settleWithSale('waiter-hold-1', sale, { payment_method: 'cash' });
    assert.strictEqual(result.ok, true, 'local cash settlement accepted: ' + JSON.stringify(result));
    const after = engine.snapshot().orders['waiter-hold-1'];
    assert.strictEqual(after.status, 'settled');
    assert.equal(engine.snapshot().tables['4'], undefined, 'settlement releases only the matching local table');
    assert.strictEqual(engine.snapshot().stock['ingredient-9'], 38, 'recipe consumption applied on the shop PC (2 teas)');
    const pending = engine.eventStore.pending(50).map((e) => Object.assign({ type: e.type }, e.payload));
    const types = pending.filter((p) => p.aggregate_id === 'waiter-hold-1').map((p) => p.type);
    same(types, ['order.held', 'order.settled'],
        'outbox carries the hold and exactly one durable settlement for the cloud');
    const settled = pending.find((p) => p.type === 'order.settled');
    const saleItems = (settled.data.sale_snapshot || settled.data.sale).items;
    assert.strictEqual(saleItems.length, heldLines.length);
    saleItems.forEach((item, i) => {
        assert.strictEqual(String(item.line_id), String(heldLines[i].line_id));
        same(item.tax_snapshot, heldLines[i].tax_snapshot);
        same(item.recipe_snapshot, heldLines[i].recipe_snapshot);
        assert.strictEqual(item.has_recipe, heldLines[i].has_recipe);
    });
    assert.strictEqual(pending.some((p) => p.aggregate_id === 'kot:waiter-hold-1'), false,
        'the local KOT slip never enters the cloud outbox');
    // Settling twice is a no-op on the domain (already closed) — no second event.
    const again = await NestPosLocal.heldOrder.settleWithSale('waiter-hold-1', sale, { payment_method: 'cash' });
    assert.strictEqual(again.ok, false);
    assert.strictEqual(engine.eventStore.pending(50).filter((e) => e.type === 'order.settled').length, 1);
    fs.rmSync(dataDir, { recursive: true, force: true });

    // ── 4. Shared cloud fixture: the exact settlement the counter client emits
    // for the shared held-order fixture (deal with a recipe-backed component).
    // The PHP projector test replays this file against the cloud's
    // held-snapshot match + immutable-sale validation, so a change here MUST
    // be regenerated (WRITE_FIXTURE=1) and re-proven on the PHP side.
    const holdFixture = JSON.parse(fs.readFileSync(path.join(root, 'tests/Fixtures/local-core-held-order.json'), 'utf8'));
    const fixtureRow = NestPosLocal.offlineHeld.rowFromProjection(Object.assign({}, holdFixture.snapshot, {
        status: 'open', held_at_ms: 1788474600000, kot_job_id: 'kot:' + holdFixture.aggregate_id,
    }), { revision: 1, table_number: (id) => 'T' + id, staff_fallback: 'Shop PC' });
    const fixtureFacts = NestPosLocal.offlineHeld.settlementFromRow(fixtureRow, { discount_cents: 0 });
    assert.strictEqual(fixtureFacts.totals.total_amount, 18.56);
    const fixtureSale = NestPosLocal.normalizeHeldSaleSnapshot(holdFixture.aggregate_id, {
        offline_uuid: 'counter-pay-fixture-0001', business_date: holdFixture.snapshot.business_date,
        payment_method: 'cash', incoming_order_id: null, recalled_order_id: null,
        table_id: fixtureRow.table_id, online_payment_confirmed: false,
        order_ref: { id: fixtureRow.id, order_number: fixtureRow.order_number, order_type: fixtureRow.order_type, table_id: fixtureRow.table_id },
        customer_ref: { id: fixtureRow.customer_id, name: fixtureRow.customer_name, phone: fixtureRow.customer_phone },
        customer_id: fixtureRow.customer_id, delivery_address: null, discount_type: 'amount', discount_value: 0,
        cash_received: 20, terminal_id: 7,
        items: fixtureFacts.items, totals: fixtureFacts.totals, tax_pricing: fixtureFacts.tax_pricing,
    });
    const fixturePath = path.join(root, 'tests/Fixtures/local-core-counter-settlement.json');
    const generated = JSON.stringify({ aggregate_id: holdFixture.aggregate_id, sale_snapshot: JSON.parse(JSON.stringify(fixtureSale)) }, null, 2) + '\n';
    if (process.env.WRITE_FIXTURE === '1' || !fs.existsSync(fixturePath)) fs.writeFileSync(fixturePath, generated);
    assert.strictEqual(fs.readFileSync(fixturePath, 'utf8'), generated,
        'tests/Fixtures/local-core-counter-settlement.json is stale — regenerate with WRITE_FIXTURE=1 and re-run the PHP projector test');
    console.log('local-core-counter-settle: ok');
})().catch((e) => { console.error(e); process.exit(1); });

for (const scenario of ['normal','rejected','lost-ack','transport-started']) require('node:test')(
    scenario==='lost-ack' || scenario==='transport-started' ? 'No duplicate or cash on uncertain second KOT '+scenario : scenario==='rejected'
    ? 'Rejected addition survives restart without another print or cash action'
    : 'Held Orders +1 with WAN hanging, three kitchen slips and a single cash journal across restart', async () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(),'counter-repeat-'));
    let processNumber=0;
    const open = () => new LocalCoreDomain({ dataDir:dir, encryptionKey:KEY, authorityScope:scope,printProcessId:String(++processNumber),
        authority:{...authority,next_sequence:1,prev_hash:'0'.repeat(64)} });
    let d = open();
    try {
        const day = '2026-12-23', id = 'repeat-original';
        const journal = d.counterJournalRequest(scope,17).counter_journal;
        d.importSnapshot({schema:'local-core.snapshot.v1',scope,revision:1,hash:'a'.repeat(64),payload:{
            catalog:{products:[{id:5,price:100}],ingredients:[{id:'ingredient-9',revision:2}]},
            settings:{counter_fence:{journal,day,closed:false,restaurant:true,requests:{}},
                allowed_actions:['order.hold','order.line.add','order.settle'],session_identity:{user_id:scope.user_id,role:'pos_cashier'},
                print:{kot_printer:'Kitchen',silent_print_enabled:true}},stock:{'ingredient-9':3},recipes,
        }});
        const line = {line_id:'original-line',item_type:'product',product_id:'5',name:'Tea',quantity:1,
            unit_price_cents:10000,tax_snapshot:{rate_basis_points:0,exempt:true},
            recipe_snapshot:recipes['5'],has_recipe:true,deal_snapshot:[],direct_consumption_snapshot:[]};
        const snapshot = { order_id:id,order_type:'takeaway',business_date:day,lines:[line],
            totals:{gross_subtotal_cents:10000,subtotal_cents:10000,total_cents:10000,tax_cents:0,discount_cents:0,item_discount_cents:0} };
        const original = {v:1,id:'original-command',type:'order.hold',scope,aggregate_id:id,expected_revision:0,at_ms:Date.now(),
            payload:{order_snapshot:snapshot,kot_document:{kind:'kot',order_id:id,order_type:'takeaway',order_label:'L-100',
                lines:[{line_id:line.line_id,name:'Tea',quantity:1}]}}};
        // No signed held policy exists, even for an apparently current cash grant.
        for (const offset of [-1,0,1]) {
            const grant={cash_proof:'immediate-only',valid_before_ms:Date.now()+offset};
            for (const field of ['promotion_quote','counter_offer','held_offer_policy','promotion_snapshot']) {
                const order_snapshot={...snapshot,lines:[{...line,[field]:grant}]};
                assert.throws(()=>d.execute({...original,payload:{...original.payload,order_snapshot}}),
                    e=>e.code==='held_terms_unavailable');
            }
        }
        assert.equal(d.snapshot().stock['ingredient-9'],3);
        assert.equal(d.localPrintJobs().length,0);
        d.execute(original);
        const slips = [];
        const drain = () => require('../src/local-kot').drainLocalKotQueue(d,{scope,deviceId:scope.device_id,
            printHtml:async html=>{slips.push(html);return {success:true};}});
        assert.equal(d.canRepeatLine(id,scope),false);
        await drain();
        assert.equal(d.canRepeatLine(id,scope),true);
        assert.equal(d.snapshot().stock['ingredient-9'],2);
        const commands = [];
        const window = {dispatchEvent(){},addEventListener(){},nestposDesktop:{localCore:{version:1,
            query:async q=>({ok:true,data:d.snapshot()[q.projection][q.id]}),
            command:async c=>{const cmd=JSON.parse(JSON.stringify({...c,scope,at_ms:Date.now()}));commands.push(cmd);
                return {ok:true,success:true,result:d.execute(cmd)};}}}};
        const ctx = {...counterCtx,window,fetch:()=>new Promise(()=>{})};
        vm.runInNewContext(fs.readFileSync(path.join(root,'public/js/nestpos-local-core.js'),'utf8'),ctx);
        const api = window.NestPosLocal;
        const read = () => api.offlineHeld.rowFromProjection({...d.snapshot().orders[id],can_repeat_line:d.canRepeatLine(id,scope)},
            {revision:d.snapshot().revisions[id]});
        const blade = fs.readFileSync(path.join(root,'resources/views/pos/universal.blade.php'),'utf8');
        const handler = vm.runInNewContext('({' + blade.slice(blade.indexOf('async repeatCounterLine('),
            blade.indexOf('async _counterAdmission(')) + '})',ctx);
        // Exercise the 25-second Held Orders refresh through the real POS methods.
        window.TXT = {};
        const desktop = window.nestposDesktop.localCore;
        const query = desktop.query;
        desktop.query = async q => {
            if (q.id != null) return query(q);
            const data = d.snapshot()[q.projection];
            if (q.projection === 'orders') Object.assign(data[id], {
                can_repeat_line:d.canRepeatLine(id,scope),
                can_repeat_note:d.canRepeatLine(id,scope) && !line.notes && !line.special_notes,
            });
            return {success:true, data};
        };
        const list = vm.runInNewContext('({' + blade.slice(blade.indexOf('async loadHeldOrders() {'),
            blade.indexOf('async loadKotAttention(')) + '})',ctx);
        const notices = [];
        Object.assign(list, handler, {heldOrders:[], _counterAdmission:async()=>true,
            _clampHeldCursor(){}, _refreshSyncedHolds(){}, showToast:text=>notices.push(text)});
        await list.loadHeldOrders();
        list.heldOrders[0].extraNote = 'No salt';
        await list.loadHeldOrders();
        assert.equal(list.heldOrders[0].extraNote,'No salt','Refresh erased unsent instructions');
        await list.repeatCounterLine(list.heldOrders[0]);
        assert.equal(commands.length,0,'Plain repeat must not silently omit an unsent note');
        assert.match(notices.at(-1),/kitchen note/);
        assert.equal(d.snapshot().revisions[id],1);
        assert.equal(slips.length,1);
        const stable = desktop.query;
        const churn = async () => {
            let sequence = 0;
            desktop.query = async q => ({...await stable(q),sequence:++sequence});
            await list.loadHeldOrders();
            assert.equal(sequence,4);
            assert.equal(list.heldOrders.length,0,'mixed rows must not remain actionable');
            desktop.query = stable;
        };
        Object.assign(list,{_offlineCompanyId:1,_localCoreBranchId:0,_localCoreUserId:2});
        await churn();
        await churn();
        await list.loadHeldOrders();
        assert.equal(list.heldOrders[0].extraNote,'No salt','Journal churn erased unsent instructions');
        await churn();
        list._localCoreUserId=3;
        await list.loadHeldOrders();
        assert.equal(list.heldOrders[0].extraNote,undefined,'Note crossed cashier scope');
        list._localCoreUserId=2;
        list.heldOrders[0].extraNote='No salt';
        await churn();
        await list._mergeLocalCoreHeldOrders(false);
        await list.loadHeldOrders();
        assert.equal(list.heldOrders[0].extraNote,undefined,'Denied access retained an editor');
        for (const change of [{local_revision:2}, {business_date:'2026-12-22'},
            {items:[{id:'other-line'}]}, {id:'different-hold'}]) {
            Object.assign(list.heldOrders[0], {extraNote:'No salt'}, change);
            await list.loadHeldOrders();
            assert.equal(list.heldOrders[0].extraNote,undefined,'Note crossed order, day, revision or line');
        }
        desktop.query = query;
        const card = read();
        const ui={_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}};
        assert.equal(d.canRepeatLine(id,scope,2),true);
        // A card from an older Agent cannot authorize a pair.
        await handler.repeatCounterLine.call(ui,card,2);
        assert.equal(commands.length,0);
        assert.equal(d.snapshot().revisions[id],1);
        await handler.repeatCounterLine.call(ui,card,1,'No salt');
        assert.equal(commands.length,0); // old client cannot silently lose instructions
        await handler.repeatCounterLine.call(ui,card);
        assert.equal(d.snapshot().revisions[id],2);
        assert.equal(d.snapshot().stock['ingredient-9'],1);
        assert.throws(()=>d.execute({...commands[0],id:'another-cashier'}),e=>e.code==='revision_conflict');
        d.close(); d=open();
        assert.equal(d.execute(commands[0]).duplicate,true);
        const extraJob=d.localPrintJobs()[0];
        const blockedPayment=()=>assert.throws(()=>d.execute({...commands[0],id:'early-cash',type:'order.settle',
            expected_revision:2,payload:{business_date:day}}),e=>e.code==='addition_pending');
        blockedPayment();
        assert.equal(read().kitchen_pending,true);
        if (scenario==='lost-ack' || scenario==='transport-started') {
            if (scenario==='lost-ack') {
                // Printer returned success but no print.complete could be persisted.
                const failed=await require('../src/local-kot').drainLocalKotQueue(d,{deviceId:scope.device_id,
                    printHtml:async html=>{slips.push(html);return {success:true};}});
                assert.equal(failed.printed,1);
                assert.equal(failed.acked,0);
                assert.equal(d.snapshot().print_queue[extraJob.id].status,'completed');
            } else {
                const claim=d.claimLocalPrint(extraJob.id,scope.device_id);
                d.markLocalPrintTransport(extraJob.id,claim.claim_token);
            }
            d.close();d=open();
            assert.equal(d.interruptedLocalPrints().length,scenario==='transport-started'?1:0);
            d.eventStore.markSent(d.eventStore.pending(20).map(e=>e.id));
            for (const revision of [2,3]) {
                d.importSnapshot({schema:'local-core.snapshot.v1',scope,revision,hash:String(revision).repeat(64),
                    payload:{catalog:d.snapshot().catalog,settings:d.snapshot().settings,recipes,stock:{'ingredient-9':3}}});
                d.close();d=open();
                assert.equal(d.snapshot().stock['ingredient-9'],1);
                assert.equal(read().kitchen_pending,true);
            }
            assert.equal(d.canRepeatLine(id,scope),false);
            blockedPayment();
            assert.equal(read().kitchen_pending,true);
            assert.equal(d.execute(commands[0]).duplicate,true);
            await drain();await drain();
            assert.equal(slips.length,scenario==='lost-ack'?2:1);
            assert.equal(d.snapshot().stock['ingredient-9'],1);
            assert.equal(Object.keys(d.snapshot().sales).length,0);
            assert.equal(d.snapshot().orders[id].status,'open');
            return;
        }
        if (scenario==='rejected') {
            const job = d.localPrintJobs()[0];
            const event = d.eventStore.pending(20).find(e => e.payload.command_type === 'order.line.add');
            d.eventStore.markRejected([event.id]);
            d.close(); d = open();
            assert.equal(d.snapshot().orders[id].reconciliation_required, 'hold_rejected');
            assert.equal(d.snapshot().print_queue[job.id].parent_rejected, true);
            assert.equal(d.localPrintJobs().length, 0);
            await drain();
            assert.equal(slips.length, 1);
            assert.equal(d.snapshot().stock['ingredient-9'], 1);
            assert.equal(Object.keys(d.snapshot().sales).length, 0);
            return;
        }
        // Claim persisted before transport. Only this unstarted addition can resume.
        d.claimLocalPrint(extraJob.id,scope.device_id);
        d.close();d=open();
        assert.deepEqual(d.interruptedLocalPrints(),[]);
        assert.deepEqual(d.localPrintJobs().map(job=>job.id),[extraJob.id]);
        await drain(); await drain();
        assert.equal(slips.length,2);
        assert.ok(slips[1].includes('ADD +1'));
        const secondCard=read();
        assert.equal(secondCard.total_amount,200);
        assert.equal(secondCard.kitchen_pending,false);
        assert.equal(secondCard.can_repeat_line,true);
        assert.equal(d.canRepeatLine(id,scope,2),false); // just one ingredient left
        for (const quantity of [2,3,null,'2',0,-1,1.5]) {
            assert.throws(()=>d.execute({...commands[0],id:'invalid-'+quantity,expected_revision:2,
                payload:{...commands[0].payload,repeat_quantity:quantity}}));
        }
        assert.equal(d.snapshot().stock['ingredient-9'],1);
        assert.equal(d.snapshot().revisions[id],2);
        assert.equal(d.localPrintJobs().length,0);
        for (const change of [{replacement_product_id:7},{unit_price_cents:1},{tax_snapshot:{}},
            {substitution:{original:5,replacement:7}},{held_offer_policy:{signed:true}},{repeat_quantity:1,counter_offer:{}}]) {
            assert.throws(()=>d.execute({...commands[0],id:'replace-ignored',expected_revision:2,
                payload:{...commands[0].payload,...change}}),e=>e.code==='repeat_unavailable');
        }
        for (const note of ['<svg>', 'No\nsalt', ' ', 'x'.repeat(81), false]) {
            assert.throws(()=>d.execute({...commands[0],id:'bad-note-'+String(note).length,expected_revision:2,
                payload:{...commands[0].payload,addition_note:note}}), e=>e.code==='repeat_unavailable');
        }
        assert.equal(d.snapshot().stock['ingredient-9'],1);
        assert.equal(d.localPrintJobs().length,0);
        const firstEdit=d.eventStore.pending(20).find(e=>e.payload.command_type==='order.line.add');
        d.eventStore.markSent([firstEdit.id]);
        await handler.repeatCounterLine.call(ui,secondCard);
        assert.equal(d.snapshot().revisions[id],3);
        assert.equal(d.localPrintJobs().length,1);
        assert.equal(d.localPrintJobs()[0].hold_synced_at_ms,null);
        assert.equal(d.canRepeatLine(id,scope),false);
        d.close(); d=open();
        assert.equal(d.execute(commands[1]).duplicate,true);
        await drain(); await drain();
        assert.equal(slips.length,3);
        assert.equal(d.canRepeatLine(id,scope),false); // no fourth ingredient
        const row=read();
        assert.equal(row.total_amount,300);
        assert.equal(new Set(row.items.map(item=>item.id)).size,3);
        assert.equal(row.items[0].id,line.line_id);
        assert.notEqual(row.items[1].id,line.line_id);
        const frozen=api.offlineHeld.settlementFromRow(row,{});
        const payment={...sale,...frozen,offline_uuid:'pay-repeat-original',business_date:day,
            order_ref:{id,order_type:'takeaway'},table_id:null,cash_received:300};
        const refresh=(revision, changes={})=>d.importSnapshot({schema:'local-core.snapshot.v1',scope,revision,
            hash:crypto.createHash('sha256').update(String(revision)).digest('hex'),payload:{
                catalog:{products:[{id:5,price:100}],ingredients:[{id:'ingredient-9',revision:2}],...changes.catalog},
                stock:{'ingredient-9':3},recipes:changes.recipes || recipes,settings:d.snapshot().settings}});
        const pending=d.eventStore.pending(20);
        const pay=()=>api.heldOrder.settleWithSale(id,payment,{payment_method:'cash'},3);
        for (const [revision, changes, reason] of [
            [2,{catalog:{offer_starts:[{product_id:5,at_ms:Date.now()-1}]}},'offer_refresh_required'],
            [3,{catalog:{counter_offers:[{product_id:5,percent:10}]}},'offer_refresh_required'],
            [4,{catalog:{products:[{id:5,price:110}]}},'product_price_changed'],
            [5,{recipes:{'5':[{...recipes['5'][0],quantity:2}]}},'recipe_conflict'],
            [6,{catalog:{ingredients:[{id:'ingredient-9',revision:3}]}},'revision_conflict'],
            [7,{recipes:{}},'recipe_conflict'],
            [8,{recipes:{'5':[{...recipes['5'][0],version:3}]}},'recipe_conflict'],
        ]) {
            refresh(revision,changes);
            d.close(); d=open();
            await assert.rejects(pay,e=>e.code===reason);
            assert.deepEqual(d.eventStore.pending(20),pending);
            assert.equal(d.snapshot().orders[id].status,'open');
            assert.equal(Object.keys(d.snapshot().sales).length,0);
            assert.equal(d.snapshot().stock['ingredient-9'],0);
            assert.equal(d.localPrintJobs().length,0);
        }
        refresh(9,{catalog:{counter_offers:[{product_id:8,percent:10}]}});
        const result=await pay();
        assert.equal(result.ok,true,JSON.stringify(result));
        const paid=commands[commands.length-1];
        refresh(10,{catalog:{counter_offers:[{product_id:5,percent:10}]}});
        assert.equal(d.execute(paid).duplicate,true);
        assert.equal(Object.keys(d.snapshot().sales).length,1);
        assert.equal(d.snapshot().stock['ingredient-9'],0);
        same(d.eventStore.pending(20).map(e=>e.payload.command_type),
            ['order.hold','print.complete','print.complete','order.line.add','print.complete','order.settle']);
    } finally { d.close(); fs.rmSync(dir,{recursive:true,force:true}); }
});
