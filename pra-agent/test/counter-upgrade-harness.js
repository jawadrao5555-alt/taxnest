'use strict';
// Disposable user data. Never run an installer, transport or production main.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const {execFileSync} = require('node:child_process');
const base = '58db4fcec5be02d22b1e8086d04526009518c12f';
// On Windows the child process may retain module and journal handles until exit.
// The Node launcher owns both Chromium's profile and all child test files.
const temp = fs.mkdtempSync(path.join(process.versions.electron ? process.argv[3] : require('node:os').tmpdir(), 'pra-rollover-'));
const candidate = path.resolve(process.argv[2]);
const packaged = !!process.versions.electron;
const app = packaged ? require('electron').app : null;
if (app) app.setPath('userData', process.argv[3]);
async function check() {
    if (packaged) assert.ok(candidate.endsWith('.asar'));
    const version = require(path.join(candidate, 'package.json')).version;
    assert.equal(version,require('../package.json').version);
    assert.notEqual(version,'1.13.64');
    // Only read the immutable prior implementation from the checked-out history.
    const original = file => execFileSync('git', ['show',base+':pra-agent/'+file],
        {cwd:__dirname,encoding:'utf8',windowsHide:true});
    assert.equal(JSON.parse(original('package.json')).version,'1.13.64');
    for (const file of ['domain-engine','schemas','event-store','protocol','lease-chain']) {
        fs.writeFileSync(path.join(temp,file+'.js'),original('src/local-core/'+file+'.js'));
    }
    const prior = require(path.join(temp,'domain-engine.js'));
    const scope = {company_id:'1',branch_id:'0',user_id:'3',device_id:'test-counter'};
    const opts = {dataDir:path.join(temp,'journal'),encryptionKey:crypto.randomBytes(32),authorityScope:scope,
        authority:{scope,owner:true,lease_id:55,token:'test-only',signing_secret:crypto.randomBytes(32).toString('base64url'),
            next_sequence:1,prev_hash:'0'.repeat(64),allowed_actions:['order.hold','order.settle','print.complete','print.fail']}};
    const old = new prior.LocalCoreDomain(opts);
    const payload = {catalog:{products:[{id:1,price:2}],tables:[]},stock:{},recipes:{},orders:{},tables:{},
        customers:{},cash_days:{},staff_sessions:{},settings:{print:{kot_printer:'Test',silent_print_enabled:true}}};
    old.importSnapshot({schema:'local-core.snapshot.v1',revision:1,hash:'a'.repeat(64),scope,payload});
    const line = {line_id:'one',product_id:1,name:'Test',quantity:1,unit_price_cents:200,
        recipe_snapshot:[],deal_snapshot:[],direct_consumption_snapshot:[],tax_snapshot:{rate_basis_points:0}};
    const order = {order_id:'saved',business_date:'2026-12-23',order_type:'takeaway',lines:[line],
        totals:{total_cents:200,subtotal_cents:200,tax_cents:0,discount_cents:0}};
    const hold = {v:1,id:'hold-original',aggregate_id:'saved',type:'order.hold',scope,at_ms:Date.now(),expected_revision:0,
        payload:{order_snapshot:order,kot_document:{kind:'kot',order_id:'saved',lines:[line]}}};
    old.execute(hold);
    const settle = {...hold,type:'order.settle',id:'pay-original',expected_revision:1,
        payload:{sale_snapshot:{...order,items:[line],offline_uuid:'payment-original',payment:{method:'cash'},counter_reporting:true}}};
    old.execute(settle);
    const claim = old.claimLocalPrint('kot:saved',scope.device_id);
    old.markLocalPrintTransport('kot:saved',claim.claim_token);
    const originals = old.eventStore.pending(10);
    assert.equal(originals[0].payload.data.handoff_policy,undefined);
    assert.deepEqual(originals.map(e=>e.type),['order.held','order.settled']);
    const server = new Map();
    const request = async ({events}) => {
        assert.deepEqual(events.map(e=>e.event_id),originals.map(e=>e.id));
        const previous = server.size;
        for (const event of events) {
            if (server.has(event.event_id)) assert.deepEqual(server.get(event.event_id),event);
            else server.set(event.event_id,event);
        }
        if (!previous) throw new Error('response lost');
        return {ok:true,received_count:2,stored_count:0,duplicate_count:2,rejected:[],
            acknowledged_ids:[...server.keys()],results:events.map(e=>({event_id:e.event_id,status:'projected'}))};
    };
    // The renderer-only cart has no durable commit. No restart may invent one.
    let unsavedCart = {order_id:'draft-only'};
    assert.equal(old.snapshot().orders[unsavedCart.order_id],undefined);
    old.close();
    unsavedCart = null;
    const load = file => require(path.join(candidate,'src',file));
    const {LocalCoreDomain} = load('local-core/domain-engine');
    const {CloudSyncClient} = load('local-core/cloud-sync');
    const {drainLocalKotQueue} = load('local-kot');
    for (const pass of [0,1]) {
        const domain = new LocalCoreDomain(opts);
        assert.deepEqual(domain.eventStore.pending(10),originals);
        assert.equal(domain.execute(settle).duplicate,true);
        assert.deepEqual(Object.keys(domain.snapshot().sales),['saved']);
        assert.equal(domain.snapshot().orders['draft-only'],undefined);
        assert.deepEqual(domain.interruptedLocalPrints(),[{id:'kot:saved',order_id:'saved'}]);
        let dispatched = 0;
        const drain = () => drainLocalKotQueue(domain,{deviceId:scope.device_id,scope,
            now:()=>Date.now()+600000,printHtml:async()=>{dispatched++;return {success:true};}});
        await drain();
        const client = new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,request});
        assert.equal((await client.sync()).ok,pass===1);
        await drain();
        assert.equal(dispatched,0);
        assert.equal(domain.eventStore.pending(10).length,pass ? 0 : 2);
        assert.deepEqual(domain.interruptedLocalPrints(),[{id:'kot:saved',order_id:'saved'}]);
        domain.close();
    }
    assert.equal(server.size,2);
    console.log('PASS 1.13.64 encrypted journal to '+(packaged?'packaged':'source')+' '+version+', original cash and KOT, lost ACK, no second dispatch. Unsaved cart unavailable.');
}
check().then(()=>finish(0),e=>{console.error(e);finish(1);});
function finish(code) {
    if (app) return app.exit(code);
    try { fs.rmSync(temp,{recursive:true,force:true,maxRetries:8,retryDelay:150}); }
    catch (e) { console.error(e); code=1; }
    process.exitCode=code;
}
