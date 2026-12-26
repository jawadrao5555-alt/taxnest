'use strict';
const test = require('node:test');
const { counterAdmission, counterSummary } = require('../src/local-core/counter-admission');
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
const scope = { company_id:'12', branch_id:'31', device_id:'desktop-a', user_id:'42' };
const allowed_actions = ['order.hold','order.settle'];
const lease = { scope, allowed_actions, expires_at:new Date(Date.now()+3600000).toISOString() };
const settings = { session_identity:{user_id:scope.user_id,role:'pos_cashier'}, billing_scope:'both',permission_version:'1',
    allowed_actions, pra_reporting_enabled:true };
test('No second writer on mismatched scope, missing enrollment, revoked action, closed day or stale snapshot', () => {
    const request = {...scope, action:'order.settle', pra_reporting_enabled:true, business_date:'2026-09-01'};
    const initial = {scope,bootstrap:{revision:1},catalog:{},settings};
    assert.ok(counterAdmission(scope,lease,initial,request).ready);
    for (const [credential,state,req] of [
        [null], [{...lease,expires_at:new Date(0).toISOString()}], [{...lease,allowed_actions:[]}],
        [{...lease,scope:{...scope,device_id:'other'}}], [lease,{...initial,bootstrap:null}],
        [lease,{...initial,settings:{...settings,billing_scope:'local'}}],
        [lease,{...initial,settings:{...settings,permission_version:null}}],
        [lease,{...initial,cash_days:{[request.business_date]:{closed:true}}}],
        ...['branch_id','user_id','company_id','pra_reporting_enabled','action'].map(k=>[lease,initial,{...request,[k]:'wrong'}]),
    ]) assert.deepStrictEqual(counterAdmission(scope,credential,state||initial,req||request),{selected:true,ready:false});
});

test('an unexpired lease cannot authorize another trading day or an owner-frozen journal', () => {
    const now = Date.now();
    const day = '2026-09-01';
    const request = {...scope, action:'order.hold', pra_reporting_enabled:true, business_date:day};
    const fence = {day, requests:{}, closed:false, opens_ms:now-1000, cutoff_ms:now+1000};
    const read = (change={},at=now) => counterAdmission(scope,lease,{scope,bootstrap:{revision:1},catalog:{},
        settings:{...settings,counter_fence:{...fence,...change}}},request,at);
    assert.equal(read({},now+999).ready,true);
    for (const result of [read({},now+1000),read({},now-1001),read({cutoff_ms:null}),read({closed:true}),
        read({day:'2026-09-02'}),read({requests:{[day]:{sealed:false}}}),read({requests:{[day]:{sealed:true}}})]) {
        assert.deepEqual(result,{selected:true,ready:false});
    }
});

const blade = fs.readFileSync(path.join(root,'resources/views/pos/universal.blade.php'),'utf8');
function method(name, roll) {
    const start = blade.search(new RegExp('^        (?:async )?'+name+'\\(','m'));
    assert.ok(start>=0,name);
    const end = blade.indexOf('\n        },', start);
    assert.ok(end>start);
    return blade.slice(start,end+11).replace(/\{\{.*?\}\}/g,'fixture').replace(/\{!!.*?!!\}/g,"''")
        .replace('@json($company->receipt_printer_size ?? null)', JSON.stringify(roll+'mm'))
        .replace(/@json\(\$company->name.*?\)/g,"'Fixture'");
}
const leaseTemplate = lease;
for (const inclusive of [false,true]) for (const office of [false,true]) for (const roll of [58,80]) for (const reporting of [false,true]) test((inclusive?'inclusive ':'')+'WAN blackhole, restart, edit, hold, cash and print '+(reporting?'PRA':'Local')+' '+roll+'mm'+(office?' head office':''),{timeout:4000},async t=>{
const scope = {...leaseTemplate.scope,branch_id:office?'0':'31'};
const lease = {...leaseTemplate,scope,head_office:office,lease_id:17,token:"opaque-owner-token"};
if (office) assert.equal(counterAdmission(scope,{...lease,head_office:false},{bootstrap:{}},{}).ready,false);
const authority = { lease_id: 17, token: 'opaque-owner-token', signing_secret: 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    next_sequence: 1, prev_hash: '0'.repeat(64), scope, owner: true, allowed_actions };

// ── Shop PC domain with a recipe-backed product and a plain one ──────────
const products = [
    { id: 5, revision: 3, name: 'Tea', is_tax_exempt: false },
    { id: 6, revision: 1, price: 50, name: 'Water', is_tax_exempt: !inclusive },
];
const tables = [{ id: 4, revision: 6, table_number: 'T4' }];
const recipes = { '5': [{ stock_id: 'ingredient-9', ingredient_revision: 2, quantity: 1 }] };
const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-counter-settle-'));
let engine = new LocalCoreDomain({ dataDir, encryptionKey: KEY, authorityScope: scope, authority });
    t.after(()=>{engine.close();fs.rmSync(dataDir,{recursive:true,force:true});});
engine.importSnapshot({
    schema: 'local-core.snapshot.v1', revision: 1, scope,
    hash: crypto.createHash('sha256').update('counter-settle-baseline').digest('hex'),
    payload: { catalog: { revision: 1, products, ingredients: [{ id: 'ingredient-9', revision: 2, name: 'Tea leaves' }], tables },
        orders: {}, sales: {}, tables: {}, stock: { 'ingredient-9': 40 }, recipes, customers: {'7':{id:7,name:'Sample',phone:'100',company_id:scope.company_id,is_active:1,address:'Test street'}}, cash_days: {}, staff_sessions: {}, settings: {...settings,pra_reporting_enabled:reporting} },
});
let serial = 0;
function run(wire) {
    serial += 1;
    return engine.execute(Object.assign({ v: 1, at_ms: 1757145600000 + serial, scope }, wire, {
        id: wire.id || ('command-' + serial), expected_revision: Number(wire.expected_revision || 0),
    }));
}
    function restart(){engine.close();engine = new LocalCoreDomain({ dataDir,encryptionKey:KEY,authorityScope:scope,authority });}
    restart();
    let attempts=0;
    const blackhole=()=>{attempts++;return new Promise(()=>{});};
const desktopCalls = [];
let lost = reporting;
const counterWindow = {
    nestposDesktop: { localCore: {
        version: 1,
        admission:async request=>counterAdmission(scope,lease,engine.snapshot(),request),
        // Electron IPC structured-clones the wire; the vm realm boundary here
        // needs the same round-trip or plain-object checks see a foreign realm.
        command(wire) { wire = JSON.parse(JSON.stringify(wire)); desktopCalls.push(wire); try {
                if (wire.type==='order.settle' && !engine.snapshot().sales[wire.aggregate_id]) {
                    const before=engine.eventStore.pending(10).length;
                    for (const change of [s=>s.items[0].quantity++,s=>s.items[0].direct_consumption_snapshot=[{stock_id:'6',quantity:9}],
                        s=>s.totals.tax_cents++,s=>s.totals.total_cents--]) {
                        const stale=JSON.parse(JSON.stringify(wire));
                        change(stale.payload.sale_snapshot);
                        assert.throws(()=>run(stale),e=>e.code==='sale_snapshot_conflict');
                        assert.ok(!engine.snapshot().sales[wire.aggregate_id]);
                        assert.equal(engine.eventStore.pending(10).length,before);
                    }
                }
                const result=run(wire);
                if (lost) { lost=false; throw Error('lost local IPC response'); }
                return Promise.resolve(Object.assign({ ok:true,success:true,state:'pending' }, result));
            }
            catch (e) { return Promise.resolve({ ok: false, success: false, state: 'rejected', error:e.code,message:e.message }); } },
        query(q) {
            const snap = engine.snapshot();
            if (q.id != null) return Promise.resolve({ok:true,success:true,state:'local',data:snap[q.projection][q.id]});
            return Promise.resolve({ ok: true, success:true, state: 'local', data: snap[q.projection] });
        },
    } },
    addEventListener() {}, dispatchEvent() {},
};
const counterCtx = {
    window: counterWindow,
    document: { documentElement: { setAttribute() {} }, body: { appendChild() {} }, createElement() { return { style: {}, setAttribute() {} }; }, addEventListener() {} },
    CustomEvent: function (name, init) { this.type = name; this.detail = init.detail; },
    AbortController, setTimeout, clearTimeout,
    fetch:blackhole,
};
vm.runInNewContext(fs.readFileSync(path.join(root, 'public/js/nestpos-local-core.js'), 'utf8'), counterCtx);
    const frames=[];
    counterCtx.document.body.appendChild=frame=>frames.push(frame);
    counterWindow.TXT={offline_local_pending:'SYNC PENDING',payment_saved_pending:'Payment pending'};
    counterCtx.console=console;
    counterCtx.navigator={onLine:true};
    const names=['_refreshSyncedHolds','_counterDeliveryHold','_parkCounterDraft','hasMixedService','hasDeliveryPortion','setDeliveryCharge','_saveCounterDraft','_retireCounterDraft','_draftRequest','recoverCounterDraft','_counterTime','_counterAdmission','_counterHold','_localCoreHold','_localKotDocument','holdOrder',
        'localHeldSaleSnapshot','payHeldOrderDirect','printOfflineReceipt','loadHeldOrders','_mergeLocalCoreHeldOrders','processPaymentManual','reserveOfferUnits','acceptLocalCoreSale','loadTableStatus','selectTable','processPayment','setOrderType','openTablePicker','_autoSyncTick','loadFailedBills','tableStatusErrorMessage'];
    const indicators=blade.match(/        get syncStatus\(\) \{[\s\S]*?get connectionLabel\(\) \{[\s\S]*?\n        \},/)[0];
    const pos=vm.runInNewContext('({'+indicators+names.map(name => method(name, roll)).join('\n')+'})',counterCtx);
    const notes=[];
    const no=()=>false, noop=()=>{};
    let seq=0;
    Object.assign(pos,{_offlineCompanyId:scope.company_id,_localCoreBranchId:scope.branch_id,
        _localCoreUserId:scope.user_id,praEnabled:reporting,offlineAllowed:true,bizToday:'2026-09-01',
        taxRules:{cash:16},cart:[],orderType:'takeaway',heldOrders:[],silentKotPrint:true,
        hasMixedService:no,hasDeliveryPortion:no,holdBlockedByManual:no,hasDealItems:no,
        showToast:m=>notes.push(m),_newOfflineUuid:()=> 'offline-test-attempt-'+(++seq),
        getItemDiscount:()=>0,loadKotAttention:()=>new Promise(()=>{}),clearCart(){this.cart=[];this.holdAttemptUuid=null;},
        _counterClock:{},_onlineOkByOrder:{},_payUuidByOrder:{},_reviewedCloudKeys:{},setWaBill:noop,scheduleReceiptAutoClose:noop,
        _clampHeldCursor:noop,autoPrintEnabled:true,r2:x=>Math.round(x*100)/100,fetchWithTimeout:blackhole,queueOfflineBill:blackhole});
    Object.assign(pos,{_tableRequestSerial:0,tableFloors:[],kitchenSettings:{dine_in_auto_kot:false},
        tablePickerFlat(){return this.tableFloors.flatMap(f=>f.tables);}});
    Object.assign(pos,{removeDeliveryCharge:noop,loadIncoming:blackhole,cloudGeneration:0,queueStatus:'idle',_reportOfflineQueue:noop,_markConnectivity:noop,offlineQueueCount:0,
        failedBills:[],counterReady:null});
    Object.assign(counterWindow.TXT,{offline:'Offline',online:'Online',syncing_word:'Syncing'});
    const cloudOk=async()=>({ok:true,json:async()=>({success:true,bills:[]})});
    counterCtx.fetch=cloudOk;
    await pos.loadFailedBills();
    assert.equal(pos.connectionLabel,'Online');
    let finish;
    counterCtx.fetch=()=>new Promise(resolve=>{finish=resolve;});
    const stale=pos.loadFailedBills();
    counterCtx.fetch=async()=>{throw new TypeError('EAI_AGAIN');};
    counterCtx.console={warn:noop};
    await pos._autoSyncTick();
    assert.equal(pos.failedBills.length,0);
    assert.equal(pos.syncStatus,'offline');
    assert.equal(pos._autoSyncBusy,false);
    finish(await cloudOk());
    await stale;
    assert.equal(counterCtx.navigator.onLine,true);
    assert.equal(pos.connectionLabel,'Offline');
    counterCtx.fetch=async()=>({ok:false,status:419});
    await pos._autoSyncTick();
    assert.equal(pos.connectionLabel,'Cloud sign-in required');
    counterCtx.fetch=async()=>({ok:false,status:503});
    await pos._autoSyncTick();
    assert.equal(pos.connectionLabel,'Offline');
    let failedReads=0;
    pos.failedBills=[{id:999}];
    counterCtx.fetch=async()=>{failedReads++;throw new TypeError('EAI_AGAIN');};
    await pos._autoSyncTick();
    assert.equal(failedReads,1,'no retry POST based on a stale queue');
    assert.equal(pos.failedBills[0].id,999);
    counterCtx.fetch=blackhole;
    // Invoke the Dine In action and wait for its actual picker refresh.
    const open=pos.openTablePicker.bind(pos);
    let opened;
    pos.openTablePicker=()=>opened=open();
    const admit=counterWindow.nestposDesktop.localCore.admission;
    counterWindow.nestposDesktop.localCore.admission=async()=>({selected:true,ready:false});
    pos.tableFloors=[{tables:[{id:4,status:'available'}]}];
    pos.setOrderType('dine_in');
    await opened;
    assert.equal(pos.showTablePicker,true);
    assert.match(pos.tableStatusErrorMessage(),/POS 1 not ready/);
    assert.equal(pos.connectionLabel,'Action Required · POS 1 not ready');
    await pos.selectTable(pos.tablePickerFlat()[0]);
    assert.ok(!pos.selectedTable);
    assert.equal(engine.eventStore.pending(10).length,0);
    counterWindow.nestposDesktop.localCore.admission=admit;
    pos.setOrderType('dine_in');
    await opened;
    assert.equal(pos.connectionLabel,'Offline Ready');
    assert.equal(pos.tablePickerFlat()[0].status,'available');
    const available=pos.tablePickerFlat()[0];
    // Save through the cashier component and reopen the encrypted shop journal.
    // There is no order, payment, table reservation or kitchen action yet.
    const bridge=counterWindow.nestposDesktop.localCore;
    bridge.draft=async req=>{
        try { return {ok:true,data:engine.counterDraft(scope,JSON.parse(JSON.stringify(req)))}; }
        catch(e) { return {ok:false,error:e.code}; }
    };
    Object.assign(pos,{allProducts:products,isRestaurantMode:true,terminalId:1,kitchenNotes:'No ice',
        cart:[{item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,is_tax_exempt:true}]});
    assert.ok((await pos._saveCounterDraft())?.ok);
    const draftId=pos._draftId;
    const originalAdmission=bridge.admission;
    bridge.admission=async()=>({selected:false});
    assert.equal(await pos._counterAdmission('order.hold',null,true),false);
    assert.equal(pos._draftId,draftId);
    assert.equal(pos.cart.length,1);
    bridge.admission=originalAdmission;
    assert.equal(await pos._counterAdmission('order.hold',null,true),true);
    assert.equal(engine.snapshot().counterDrafts,undefined);
    assert.equal(engine.eventStore.pending(10).length,0);
    assert.ok(!engine.snapshot().tables['4']);
    restart();
    const check={op:'read',id:draftId,day:pos.bizToday,terminal:'1'};
    assert.throws(()=>engine.counterDraft(scope,{...check,terminal:'2'}),e=>e.code==='draft_conflict');
    assert.throws(()=>engine.counterDraft(scope,{...check,day:'2026-09-02'}),e=>e.code==='draft_conflict');
    assert.throws(()=>engine.counterDraft({...scope,company_id:'other'},check),e=>e.code==='scope_mismatch');
    assert.throws(()=>engine.counterDraft({...scope,user_id:'other'},check));
    Object.assign(pos,{cart:[],_draftId:null,holdAttemptUuid:null,counterDraftInfo:null,kitchenNotes:''});
    await pos._draftRequest('status',null);
    assert.equal(pos.cart.length,0);
    assert.equal(pos.counterDraftInfo.id,draftId);
    await pos.recoverCounterDraft();
    assert.equal(pos.cart.length,1);
    assert.equal(pos.cart[0].quantity,2);
    assert.equal(pos.kitchenNotes,'No ice');
    assert.equal(pos.holdAttemptUuid,draftId);
    assert.ok(!pos.selectedTable);
    assert.equal(engine.eventStore.pending(10).length,0);
    await Promise.all([pos.selectTable(available),pos.selectTable(available)]);
    assert.equal(engine.eventStore.pending(10).length,0);
    assert.equal(pos.selectedTable.id,4);
    pos.cart[0].quantity=1;
    pos.cart[0].quantity=2;
    pos.subtotal=100;
    pos.discountAmount=reporting?10:0;
    pos.discountValue=pos.discountAmount;
    pos.discountType='amount';
    pos.totalAmount=100-pos.discountAmount;
    pos.taxInclusive=inclusive;
    pos.taxAmount=inclusive?Math.round(pos.totalAmount*1600/116)/100:0;
    // Authority expires after selection while the LAN is still up. A background
    // probe cannot erase the cart or override a newer admission decision.
    let resolveProbe;
    counterWindow.nestposDesktop.localCore.admission=()=>new Promise(r=>{ resolveProbe=r; });
    const staleProbe=pos._counterAdmission('order.settle',null,true);
    counterWindow.nestposDesktop.localCore.admission=req=>counterSummary(scope,{...lease,expires_at:new Date(0).toISOString()},engine.snapshot(),req,engine.eventStore);
    await pos.holdOrder();
    resolveProbe({selected:true,ready:true,summary:{pending:9}});
    await staleProbe;
    assert.equal(pos.counterReady,false);
    assert.equal(pos.counterSummary,null);
    assert.equal(pos.cart[0].quantity,2);
    assert.equal(pos.selectedTable.id,4);
    assert.equal(engine.eventStore.pending(10).length,0);
    assert.ok(!pos.submitting);
    pos.lastHoldTime=0;
    counterWindow.nestposDesktop.localCore.admission=req=>counterSummary(scope,lease,engine.snapshot(),req,engine.eventStore);
    await pos._counterAdmission('order.settle',null,true);
    assert.equal(pos.counterSummary.pending,0);
    assert.equal(pos.connectionLabel,'Offline Ready');
    counterWindow.nestposDesktop.localCore.admission=admit;
    if(reporting){
        assert.equal(await pos.holdOrder(),null);
        assert.equal(pos.cart.length,1);
        assert.equal(pos.submitting,false);
        restart();
        pos.lastHoldTime=0;
    }
    const held=await pos.holdOrder();
    assert.ok(held?.success,JSON.stringify(notes));
    assert.equal(pos.submitting,false);
    assert.equal(held.order.total_amount,pos.totalAmount);
    await pos.loadTableStatus();
    assert.equal(pos.tablePickerFlat()[0].status,'occupied');
    // The old available tile cannot reserve an already-claimed table.
    pos.selectedTable=null;
    await pos.selectTable(available);
    assert.equal(pos.selectedTable,null);
    assert.equal(engine.eventStore.pending(10).length,1);
    const id=held.order.id;
    assert.equal(id,draftId);
    assert.equal(engine.counterDraft(scope,{op:'status',terminal:'1'}),null);
    assert.throws(()=>engine.counterDraft(scope,check),e=>e.code==='draft_conflict');
    assert.equal(Object.keys(engine.snapshot().print_queue).length,1);
    restart();
    // The real outbox has already handed a batch to a cloud transport that
    // never resolves during checkout. It must not own the local writer lock.
    let cut, transmitted;
    const sync=new (require('../src/local-core/cloud-sync').CloudSyncClient)({
        store:engine.eventStore,deviceUid:scope.device_id,
        request:wire=>new Promise((resolve,reject)=>{transmitted=wire;cut=reject;}),
    });
    const pending=sync.sync();
    assert.equal(transmitted.events.length,1);
    assert.equal(sync.status().in_flight,true);
    pos.heldOrders=[];
    pos.bizToday='2026-09-02';
    await pos.loadHeldOrders();
    assert.equal(pos.heldOrders[0].id,id);
    assert.equal(pos.heldOrders[0].discount_amount,pos.discountAmount);
    assert.equal(await pos.payHeldOrderDirect(id,'card',100),false);
    assert.equal(await pos.payHeldOrderDirect(id,'cash',pos.totalAmount),true,JSON.stringify(notes));
    await pos.loadTableStatus();
    assert.equal(pos.tablePickerFlat()[0].status,'available');
    assert.equal(pos.lastPraNumber,'');
    assert.equal(pos.lastOfflineRec.total,reporting?90:100);
    assert.equal(desktopCalls.at(-1).payload.sale_snapshot.totals.tax_cents,inclusive?(reporting?1241:1379):0);
    pos.taxInclusive=false;
    pos.taxAmount=0;
    assert.equal(desktopCalls.at(-1).payload.sale_snapshot.discount_value,reporting?10:0);
    assert.equal(pos.lastPraStatus,'local_core_pending');
    assert.equal(frames.length,1);
    assert.match(frames[0].srcdoc,/SYNC PENDING/);
    assert.match(frames[0].srcdoc,/Water/);
    assert.ok(frames[0].srcdoc.includes('max-width:'+(roll === 58 ? '48mm' : '72mm')+';'));
    assert.equal(attempts,0);
    assert.equal(sync.status().in_flight,true);
    assert.equal(engine.eventStore.pending(10).length,2);
    const accept = require('../src/local-core/sale-acceptance').createSaleAcceptance({
        isAuthorized:session=>session===counterWindow, storeProvider:()=>engine.eventStore,scopeProvider:()=>scope,leaseProvider:()=>lease,
    });
    let lastImmediate;
    counterWindow.nestposDesktop.acceptImmediateSale=async input=>{
        lastImmediate=input;
        const wire=JSON.parse(JSON.stringify(input));
        wire.scope.device_id=scope.device_id;
        assert.equal(wire.local_first,true);
        assert.equal(wire.pra_reporting_enabled,reporting);
        return accept(counterWindow,wire,true);
    };
    Object.assign(pos,{orderType:"takeaway",totalAmount:100,cart:[{item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,is_tax_exempt:true}],
        confirmRecalledAdditions:()=>true,effectiveSubtotal:100,discountAmount:0,taxAmount:0,
        _safeQty:q=>q,$nextTick:noop,showPayModal:true,imsFee:0,hasDeliveryPortion:no});
    await Promise.all([pos.processPaymentManual('cash',false,true),pos.processPaymentManual('cash',false,true)]);
    assert.equal(pos.submitting,false);
    assert.equal(pos.cart.length,0,JSON.stringify(notes));
    assert.equal(pos.showPayModal,false);
    assert.equal(sync.status().in_flight,true);
    assert.equal(attempts,0);
    assert.equal(engine.eventStore.pending(10).length,3);
    assert.equal(engine.eventStore.pending(10)[2].payload.sale.counter_reporting,reporting);
    const direct = engine.eventStore.pending(10)[2];
    assert.equal(direct.scope.branch_id,scope.branch_id);
    assert.equal(direct.scope_lease_id,office ? lease.lease_id : undefined);
    assert.equal(direct.scope_lease,office ? lease.token : undefined);
    assert.ok(!JSON.stringify(direct.payload).includes(lease.token));
    cut(Error('original acknowledgement lost'));
    assert.equal((await pending).ok,false);
    restart();
    const recoveryReq = {...scope,action:'order.settle',pra_reporting_enabled:reporting};
    const recovered = counterSummary(scope,lease,engine.snapshot(),recoveryReq,engine.eventStore);
    assert.equal(recovered.summary.pending,3);
    assert.equal(recovered.summary.closeReview,undefined);
    if (!office) {
        const manager=engine.snapshot();
        manager.settings.allowed_actions=[...allowed_actions,'cash.close'];
        manager.orders.other={status:'held',reconciliation_required:'table'};
        const review=counterSummary(scope,{...lease,allowed_actions:manager.settings.allowed_actions},manager,recoveryReq,engine.eventStore);
        assert.deepEqual(review.summary.closeReview,{open:1,conflicts:1,unresolved:3});
    }
    assert.equal(recovered.summary.recent.length,2);
    assert.equal(recovered.summary.recent[0].ref,direct.payload.receipt.local_bill_number);
    assert.equal(recovered.summary.recent[1].amount,reporting?90:100);
    assert.deepEqual(Object.keys(recovered.summary.recent[1]).sort(),['amount','at','ref','sync']);
    assert.ok(!JSON.stringify(recovered).includes(lease.token));
    assert.equal(counterSummary(scope,lease,engine.snapshot(),{...recoveryReq,user_id:'different'},engine.eventStore).summary,undefined);
    const priorEvents=engine.eventStore.pending(10);
    const replay=await counterWindow.nestposDesktop.acceptImmediateSale(lastImmediate);
    assert.ok(replay.ok && replay.duplicate);
    assert.equal(replay.receipt.local_bill_number,direct.payload.receipt.local_bill_number);
    assert.deepEqual(engine.eventStore.pending(10),priorEvents);
    counterCtx.fetch=cloudOk;
    await pos._autoSyncTick();
    assert.equal(pos.connectionLabel,'Online');
    assert.equal(engine.eventStore.pending(10)[0].id,transmitted.events[0].event_id);
    assert.equal(engine.snapshot().orders[id].business_date,'2026-09-01');
    assert.equal(Object.keys(engine.snapshot().sales).length,1);
    assert.equal(Object.keys(engine.snapshot().print_queue).length,1);
    if(reporting) assert.deepEqual(desktopCalls.shift().payload,desktopCalls[0].payload);
    assert.deepEqual(desktopCalls.map(x=>x.type),['order.hold','order.settle']);
    assert.strictEqual(desktopCalls[1].payload.sale_snapshot.counter_reporting,reporting);

    // New Dine In sale from the payment button (implicit hold + one local KOT).
    counterCtx.fetch=blackhole;
    Object.assign(pos,{tableBoardEnabled:true,isRestaurantMode:true,hasManualItems:no,
        confirmDeliveryWithoutContact:()=>true,confirmRecalledAdditions:()=>true,
        payingOrderAwaitingOnline:no,reserveWaWindow:noop,selectedTable:null,
        payAttemptUuid:null,lastPayTime:0,holdAttemptUuid:null,showPayModal:true,payPrintReceipt:true,
        bizToday:'2026-09-02',cashReceived:100,orderType:'takeaway'});
    pos.setOrderType('dine_in');
    await opened;
    await pos.selectTable(pos.tablePickerFlat()[0]);
    assert.equal(pos.selectedTable.id,4);
    pos.cart=[{item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,is_tax_exempt:true}];
    await Promise.all([pos.processPayment('cash'),pos.processPayment('cash')]);
    assert.equal(pos.cart.length,0,JSON.stringify(notes));
    assert.equal(pos.selectedTable,null);
    assert.equal(Object.keys(engine.snapshot().sales).length,2);
    assert.equal(Object.keys(engine.snapshot().print_queue).length,2);
    assert.deepEqual(desktopCalls.slice(2).map(x=>x.type),['order.hold','order.settle']);
    if (!office && reporting) {
        // POS 2 has its own positive-branch cashier grant. Exercise only the
        // existing immediate cash contract, sharing the same outbox as POS 1.
        const {EventEmitter}=require('node:events');
        const second=new EventEmitter();
        second.isDestroyed=()=>false;
        second.webContents=new EventEmitter();
        second.webContents.getURL=()=> 'https://fixture.invalid/pos/invoice/create';
        const other={...scope,user_id:'99'};
        const runtime={companyId:scope.company_id,deviceUid:scope.device_id};
        second.webContents.session={fetch:async()=>({ok:true,json:async()=>({...other,success:true,
            immediate_sale_allowed:true,lease:{...lease,scope:other,lease_id:74}})})};
        const session=require('../src/secondary-sale-session').secondarySaleSession(second,'https://fixture.invalid',()=>runtime);
        await session.refresh();
        const receive=require('../src/local-core/sale-acceptance').createSaleAcceptance({
            isAuthorized:w=>w===second,storeProvider:()=>engine.eventStore,scopeProvider:session.scope});
        const input={...JSON.parse(JSON.stringify(lastImmediate)),scope:other,local_first:false,offline_uuid:'counter-two-cash-001'};
        const shared=engine.eventStore.pending(20).length;
        const accepted=receive(second,input);
        assert.ok(accepted.ok,JSON.stringify(accepted));
        assert.notEqual(accepted.receipt.local_bill_number,direct.payload.receipt.local_bill_number);
        assert.equal(receive(second,input).duplicate,true);
        assert.equal(receive(second,{...input,scope}).ok,false);
        assert.equal(receive(counterWindow,input).ok,false);
        second.emit('closed');
        assert.equal(receive(second,input).ok,false);
        assert.equal(engine.eventStore.pending(20).length,shared+1);
        assert.equal(engine.eventStore.pending(20).at(-1).scope.user_id,'99');
        assert.ok(!counterSummary(scope,lease,engine.snapshot(),recoveryReq,engine.eventStore).summary.recent.some(row=>row.ref===accepted.receipt.local_bill_number));
    }
    // Incomplete delivery / mixed service is parked without awaiting an
    // address lookup. Neither Hold nor Pay may dispatch or collect anything.
    const before=engine.eventStore.pending(50).length;
    const own=vm.runInNewContext('({'+['hasMixedService','hasDeliveryPortion'].map(n=>method(n,roll)).join('\n')+'})',counterCtx);
    Object.assign(pos,own,{orderType:office?'takeaway':'delivery',counterReady:true,cloudReachable:false,
        terminalId:1,payAttemptUuid:null,holdAttemptUuid:null,_draftId:null,selectedTable:null,payingHeldOrderId:null,
        selectedCustomer:{id:7,name:'Sample',phone:'100'},orderCustomerName:'Sample',orderCustomerPhone:'100',
        deliveryCollectionMode:reporting?'rider':'counter',selectedDeliveryAddress:'Test street',
        deliveryChargeInput:45,discountAmount:0,discountValue:0,submitting:false,
        waitForDeliveryAddress:blackhole,
        cart:[{item_id:6,item_type:'product',item_name:'Water',quantity:1,unit_price:50,fulfillment:'delivery'}]});
    if (office) pos.cart.push({...pos.cart[0],fulfillment:'takeaway'});
    pos.setDeliveryCharge();
    await pos.holdOrder();
    const parked=pos._draftId;
    assert.ok(parked);
    await pos.processPayment('cash');
    assert.equal(pos._draftId,parked);
    assert.ok(notes.at(-1).includes(office?'Draft saved. Use one order type':'Unsent draft saved'),JSON.stringify(notes));
    restart();
    assert.equal(engine.snapshot().counterDrafts,undefined);
    assert.equal(engine.eventStore.pending(50).length,before);
    assert.equal(Object.keys(engine.snapshot().print_queue).length,2);
    Object.assign(pos,{cart:[],selectedCustomer:null,orderCustomerName:'',orderCustomerPhone:'',
        selectedDeliveryAddress:'',deliveryCollectionMode:null,deliveryChargeInput:'',_draftId:null,holdAttemptUuid:null});
    await pos._draftRequest('status',null);
    await pos.recoverCounterDraft();
    assert.equal(pos._draftId,parked);
    assert.equal(pos.cart[0].fulfillment,'delivery');
    assert.equal(pos.hasMixedService(),office);
    assert.equal(pos.cart.at(-1).unit_price,45);
    assert.ok(pos.cart.at(-1).skip_kitchen);
    assert.equal(pos.selectedCustomer.id,7);
    assert.equal(pos.selectedCustomer.address,'Test street');
    assert.equal(pos.selectedDeliveryAddress,'Test street');
    assert.equal(pos.deliveryCollectionMode,reporting?'rider':'counter');
    assert.equal(engine.eventStore.pending(50).length,before);
    // Explicit Hold is permitted only for one matched delivery destination.
    // It owns a kitchen ticket, never a local collection.
    pos.cart=pos.cart.slice(0,1);
    Object.assign(pos,{orderType:'delivery',lastHoldTime:0,selectedCustomer:{id:7,name:'Sample',phone:'100',address:'Test street'},
        orderCustomerName:'Sample',orderCustomerPhone:'100',deliveryCollectionMode:'rider',deliveryChargeInput:'',
        subtotal:50,totalAmount:50,taxAmount:0,discountAmount:0,
        waitForDeliveryAddress:vm.runInNewContext('({'+method('waitForDeliveryAddress',roll)+'})',counterCtx).waitForDeliveryAddress});
    pos.selectedCustomer.address=pos.selectedDeliveryAddress='Stale street';
    assert.ok(!await pos.holdOrder());
    assert.equal(engine.eventStore.pending(50).length,before);
    pos.lastHoldTime=0;
    pos.selectedCustomer.address=pos.selectedDeliveryAddress='Test street';
    const delivery=await pos.holdOrder();
    assert.ok(delivery?.success,JSON.stringify(notes));
    assert.equal(delivery.order.delivery_address,'Test street');
    restart();
    assert.equal(engine.snapshot().orders[parked].delivery_handoff,'cloud_collection_v1');
    assert.equal(await pos.payHeldOrderDirect(parked,'cash',50),false);
    assert.equal(engine.eventStore.pending(50).length,before+1);
    assert.equal(Object.keys(engine.snapshot().print_queue).length,3);
    assert.equal(Object.keys(engine.snapshot().sales).length,2);
    const event=engine.eventStore.pending(50).find(e=>e.payload.aggregate_id===parked);
    const ack={event_id:event.id,status:'projected',order_id:74,order_aggregate_id:parked};
    const remote={id:74,source:'agent_core',status:'held',company_id:scope.company_id,created_by:scope.user_id,
        local_order_id:parked,order_type:'delivery'};
    const imported=engine.snapshot();
    delete imported.orders[parked];
    imported.orders['74']=remote;
    const summary=snap=>counterSummary(scope,lease,snap,recoveryReq,engine.eventStore).summary;
    assert.equal(summary(imported).transferred,undefined);
    engine.eventStore.markSent([event.id],{[event.id]:ack});
    assert.equal(summary(engine.snapshot()).transferred,undefined);
    assert.equal(summary({...imported,sales:{[parked]:{}}}).transferred,undefined);
    assert.equal(summary({...imported,orders:{74:{...remote,created_by:'other'}}}).transferred,undefined);
    pos.counterSummary=summary(imported);
    assert.deepEqual(pos.counterSummary.transferred,[{id:74,local:parked}]);
    const originalQuery=bridge.query;
    bridge.query=async req=>req.projection==='orders'?{success:true,data:imported.orders}:originalQuery(req);
    let release;
    pos.cloudReachable=true;
    pos.queueStatus='idle';
    pos.fetchWithTimeout=()=>new Promise(resolve=>{release=resolve;});
    await pos.loadHeldOrders(); // must not await the hanging cloud read
    const response={ok:true,json:async()=>[remote,{...remote,id:75},{...remote,id:76,local_order_id:'wrong'}]};
    pos.cloudReachable=false;
    release(response);
    await new Promise(resolve=>setImmediate(resolve));
    assert.ok(!pos.heldOrders.some(o=>o.id===74));
    pos.cloudReachable=true;
    pos.fetchWithTimeout=async()=>response;
    await pos.loadHeldOrders();
    await new Promise(resolve=>setImmediate(resolve));
    assert.deepEqual(Array.from(pos.heldOrders.filter(o=>o._counterMapped),o=>o.id),[74]);
    assert.ok(!pos.heldOrders.some(o=>o.id===parked));
    pos.cloudReachable=false;
    assert.equal(await pos.payHeldOrderDirect(74,'cash',50),false);
    assert.equal(Object.keys(engine.snapshot().sales).length,2);
    assert.equal(attempts,0);

    // A refreshed authenticated catalog can contain a new offer while the
    // original renderer still has the full-price product in its cart.
    const journal=engine.counterJournalRequest(scope,authority.lease_id).counter_journal;
    const day=lastImmediate.business_date;
    const refresh=(revision,offers,bounds={},starts=[])=>engine.importSnapshot({schema:'local-core.snapshot.v1',revision,scope,
        hash:crypto.createHash('sha256').update(String(revision)).digest('hex'),payload:{
            catalog:{products,ingredients:[{id:'ingredient-9',revision:2}],tables,counter_offers:offers,offer_starts:starts},
            recipes,stock:{'ingredient-9':40},settings:{...settings,pra_reporting_enabled:reporting,
                counter_fence:{journal,day,closed:false,restaurant:true,requests:{},...bounds}}}});
    refresh(2,[{product_id:6,percent:10,valid_before_ms:Date.now()+60000}]);
    restart();
    const previous=engine.eventStore.pending(100);
    Object.assign(pos,{orderType:'takeaway',cart:[{item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,is_tax_exempt:true}],
        promotionOnlineMessage:'Refresh offer',selectedTable:null,selectedCustomer:null,_localCoreInventoryEnabled:false,
        lastPayTime:0,payAttemptUuid:null,showPayModal:true,bizToday:day,submitting:false,
        confirmRecalledAdditions:()=>true,totalAmount:100,effectiveSubtotal:100,discountAmount:0,taxAmount:0,
        cashReceived:100,hasDeliveryPortion:no,queueOfflineBill:()=>assert.fail('no fallback')});
    const initial=JSON.parse(JSON.stringify(lastImmediate));
    await pos.processPaymentManual('cash',false,true);
    assert.equal(pos.cart.length,1);
    assert.equal(pos.submitting,false);
    assert.equal(pos.showPayModal,true);
    assert.equal(notes.at(-1),'Refresh offer');
    lastImmediate=initial;
    const nextSale={...JSON.parse(JSON.stringify(lastImmediate)),scope,offline_uuid:'counter-offer-0001'};
    assert.equal(accept(counterWindow,nextSale,true).error,'offer_refresh_required');
    assert.equal(accept(counterWindow,{...nextSale,offline_uuid:direct.payload.sale.offline_uuid},true).receipt.local_bill_number,
        direct.payload.receipt.local_bill_number);
    const staleOffer=JSON.parse(JSON.stringify(desktopCalls[0]));
    staleOffer.id='stale-offer-hold-01';
    staleOffer.aggregate_id=staleOffer.payload.order_snapshot.order_id='stale-offer-order';
    staleOffer.payload.order_snapshot.business_date=day;
    if (staleOffer.payload.kot_document) staleOffer.payload.kot_document.order_id=staleOffer.aggregate_id;
    assert.throws(()=>run(staleOffer),e=>e.code==='offer_refresh_required');
    assert.deepEqual(engine.eventStore.pending(100),previous);
    // No active offer at snapshot time. Cross its start offline and
    // backdate the renderer request. Admission uses the counter clock.
    const boundary=Date.now()-1;
    refresh(3,[],{},[{product_id:6,at_ms:boundary}]);
    restart();
    assert.equal(accept(counterWindow,{...nextSale,occurred_at_ms:boundary-1},true).error,'offer_refresh_required');
    assert.throws(()=>run(staleOffer),e=>e.code==='offer_refresh_required');
    assert.deepEqual(engine.eventStore.pending(100),previous);
    refresh(4,[],{},[{product_id:6,at_ms:boundary+3600000},{product_id:99,at_ms:boundary}]);
    const accepted=accept(counterWindow,nextSale,true);
    assert.equal(accepted.status,'accepted_local');
    if (!inclusive) {
        const q={id:42,product_id:6,percent:10,version:'offer-a',unit_price:50,
            valid_from_ms:Date.now()-60000,valid_before_ms:Date.now()+60000,
            cash_proof:'b'.repeat(64),cash_lease:String(lease.lease_id)};
        refresh(5,[q]);
        restart();
        Object.assign(pos,{cart:[{item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,
                is_tax_exempt:true,promotion_quote:{id:42,percent:10,version:q.version}}],
            lastPayTime:0,payAttemptUuid:null,showPayModal:true,submitting:false,
            totalAmount:90,effectiveSubtotal:90,discountAmount:0,taxAmount:0,cashReceived:90});
        await pos.processPaymentManual('cash',false,true);
        assert.equal(pos.cart.length,0,JSON.stringify(notes.slice(-2)));
        const original=JSON.parse(JSON.stringify(lastImmediate));
        const saved=engine.eventStore.pending(100).find(e=>e.payload.sale?.counter_offer);
        assert.equal(saved.payload.sale.items[0].line_total,90);
        assert.equal(saved.payload.sale.counter_offer.cash_proof,q.cash_proof);
        assert.equal(saved.scope_lease_id,lease.lease_id);
        assert.equal(saved.payload.receipt.total_amount,90);
        const count=engine.eventStore.pending(100).length;
        const fresh={...original,scope,offline_uuid:'test-offer-alternate'};
        for(const change of [{cash_offer:{...original.cash_offer,percent:20}},{discount_value:1},
            {items:[{...original.items[0],quantity:3}]},{items:[{...original.items[0],is_tax_exempt:false}]}]) {
            assert.equal(accept(counterWindow,{...fresh,...change},true).ok,false);
        }
        refresh(6,[{...q,valid_before_ms:Date.now()-1}]);
        restart();
        assert.equal(accept(counterWindow,fresh,true).error,'offer_refresh_required');
        assert.equal((await counterWindow.nestposDesktop.acceptImmediateSale(original)).receipt.local_bill_number,
            saved.payload.receipt.local_bill_number);
        assert.equal(engine.eventStore.pending(100).length,count);
        if (!office) {
            lease.allowed_actions=[...allowed_actions,'order.line.add'];
            const lots=[6,7].map(id=>({...q,product_id:id,lot:id,journal,day,units:2}));
            refresh(7,lots);
            restart();
            Object.assign(pos,{_localCoreInventoryEnabled:true,
                cart:lots.map(l=>({item_id:l.product_id,item_type:'product',item_name:'Water',unit_price:50,quantity:2,
                    is_tax_exempt:true,promotion_quote:{id:42,percent:10,version:q.version}})),
                lastPayTime:0,payAttemptUuid:null,showPayModal:true,submitting:false,
                totalAmount:180,effectiveSubtotal:180,discountAmount:0,taxAmount:0,cashReceived:180});
            await pos.processPaymentManual('cash',false,true);
            assert.equal(pos.cart.length,0,JSON.stringify(notes.slice(-2)));
            const pair=JSON.parse(JSON.stringify(lastImmediate));
            assert.equal(engine.eventStore.pending(100).length,count+1);
            restart();
            assert.equal(accept(counterWindow,{...pair,scope,offline_uuid:'alternate-mixed-sale'},true).error,'offer_refresh_required');
            assert.equal(engine.eventStore.pending(100).length,count+1);
            pos._localCoreInventoryEnabled=false;
        }
    }
    if (inclusive) {
        const q={id:43,product_id:6,percent:10,version:'offer-tax',unit_price:50,
            valid_from_ms:Date.now()-60000,valid_before_ms:Date.now()+60000,
            cash_proof:'a'.repeat(64),cash_lease:String(lease.lease_id),cash_tax:{basis:1600,mode:'inclusive'}};
        refresh(5,[q]);
        restart();
        const row={item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,
            is_tax_exempt:false,promotion_quote:{id:q.id,percent:10,version:q.version}};
        const before=engine.eventStore.pending(100).length;
        const pay=async taxAmount=>{
            Object.assign(pos,{cart:[{...row}],lastPayTime:0,payAttemptUuid:null,showPayModal:true,submitting:false,
                totalAmount:90,effectiveSubtotal:90,discountAmount:0,taxInclusive:true,taxAmount,cashReceived:90});
            await pos.processPaymentManual('cash',false,true);
        };
        await pay(0);
        assert.equal(pos.cart.length,1);
        assert.equal(engine.eventStore.pending(100).length,before);
        await pay(12.41);
        assert.equal(pos.cart.length,0,JSON.stringify(notes.slice(-2)));
        restart();
        const events=engine.eventStore.pending(100).filter(e=>e.payload.sale?.counter_offer?.id===43);
        assert.equal(events.length,1);
        assert.equal(events[0].payload.sale.totals.tax_amount,12.41);
        assert.equal(events[0].payload.receipt.total_amount,90);
    }
    if (!office) {
        lease.allowed_actions=[...allowed_actions,'order.line.add'];
        const mode=inclusive?'inclusive':'exclusive';
        const common={journal,day,units:2,unit_price:50,stock_mode:mode,
            valid_from_ms:Date.now()-60000,valid_before_ms:Date.now()+60000,
            cash_proof:'c'.repeat(64),cash_lease:String(lease.lease_id)};
        const promo={...common,id:44,version:'offer-mixed',percent:10,lot:18,product_id:6,cash_tax:{basis:1600,mode}};
        const plain={...common,id:0,version:'regular-v1',percent:0,lot:19,product_id:7};
        refresh(8,[promo,plain]);
        restart();
        const before=engine.eventStore.pending(100).length;
        const pay=async taxAmount=>{
            const totalAmount=inclusive?190:190+taxAmount;
            Object.assign(pos,{_localCoreInventoryEnabled:true,
                cart:[{item_id:7,item_type:'product',item_name:'Tea',unit_price:50,quantity:2,is_tax_exempt:true},
                    {item_id:6,item_type:'product',item_name:'Water',unit_price:50,quantity:2,
                        is_tax_exempt:false,promotion_quote:{id:44,percent:10,version:promo.version}}],
                lastPayTime:0,payAttemptUuid:null,showPayModal:true,submitting:false,
                totalAmount,effectiveSubtotal:190,discountAmount:0,taxInclusive:inclusive,taxAmount,cashReceived:Math.round(totalAmount)});
            await pos.processPaymentManual('cash',false,true);
        };
        await pay(0);
        assert.equal(pos.cart.length,2);
        const reserve=[];
        counterCtx.confirm=()=>true;
        counterCtx.document.querySelector=()=>({content:'synthetic-token'});
        counterWindow.nestposDesktop.localCore.reserveOfferStock=async row=>{reserve.push(row);return true;};
        await pos.reserveOfferUnits(pos.cart[0]);
        await pos.reserveOfferUnits(pos.cart[1]);
        assert.deepEqual(reserve.map(r=>[r.product_id,r.units,r.price,r.version,r.percent]),
            [[7,2,50,'regular-v1',0],[6,2,50,'offer-mixed',10]]);
        const math=vm.runInNewContext('({'+blade.slice(blade.indexOf('        getItemDiscount(item) {'),
            blade.indexOf('        imsFeeConfigured:'))+'})',counterCtx);
        Object.assign(math,{cart:pos.cart,taxRate:16,discountAmount:0,taxInclusive:inclusive,
            cardSaveMode:()=>false,_safeQty:Number,r2:pos.r2});
        assert.equal(math.effectiveSubtotal,190);
        assert.equal(math.taxableSubtotal,90);
        assert.equal(math.taxAmount,inclusive?12.41:14.4);
        assert.equal(engine.eventStore.pending(100).length,before);
        await pay(math.taxAmount);
        assert.equal(pos.cart.length,0,JSON.stringify(notes.slice(-3)));
        restart();
        const saved=engine.eventStore.pending(100).at(-1);
        assert.equal(saved.payload.sale.totals.tax_amount,inclusive?12.41:14);
        assert.equal(saved.payload.sale.items[0].line_total,100);
        assert.equal(saved.payload.sale.items[1].line_total,90);
        assert.equal(saved.payload.receipt.total_amount,inclusive?190:204);
        assert.equal(engine.eventStore.pending(100).length,before+1);
        // A fresh five-unit grant can fund two two-unit bills. The previous
        // exact grant and a partial grant must never substitute for each other.
        const parts=[{stock_id:'ingredient-9',version:3,quantity:0.25}];
        const batch=[{...promo,lot:28,units:5},{...plain,lot:29,units:5,recipe:parts}];
        refresh(9,batch);
        await pay(math.taxAmount);
        assert.equal(pos.cart.length,2);
        assert.equal(engine.eventStore.pending(100).length,before+1);
        refresh(10,batch.map(q=>({...q,partial_allowed:true})));
        for (let i=0;i<2;i++) {
            restart();
            await pay(math.taxAmount);
            assert.equal(pos.cart.length,0,JSON.stringify(notes.slice(-3)));
            const paid=engine.eventStore.pending(100).at(-1).payload.sale;
            assert.deepEqual(paid.items[0].recipe_snapshot,parts);
            assert.equal(paid.items[0].has_recipe,true);
        }
        restart();
        await pay(math.taxAmount);
        assert.equal(pos.cart.length,2);
        assert.equal(engine.eventStore.pending(100).length,before+3);
        pos._localCoreInventoryEnabled=false;
    }
    const frozen=engine.eventStore.pending(100);
    const cutoff=Date.now()-1;
    refresh(11,[],{opens_ms:cutoff-86400000,cutoff_ms:cutoff});
    restart();
    assert.equal(accept(counterWindow,nextSale,true).receipt.local_bill_number,accepted.receipt.local_bill_number);
    assert.equal(accept(counterWindow,{...nextSale,offline_uuid:'after-cutoff-0001',occurred_at_ms:cutoff-1},true).error,'counter_frozen');
    assert.throws(()=>run(staleOffer),e=>e.code==='counter_frozen');
    assert.deepEqual(engine.eventStore.pending(100),frozen);
});
