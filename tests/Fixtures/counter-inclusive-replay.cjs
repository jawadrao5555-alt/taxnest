'use strict';
// Synthetic stdin fixture only. Use actual cashier Hold and settlement builders,
// a fresh encrypted journal and the production sync serializer. No network.
const fs=require('node:fs'), vm=require('node:vm'), crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../../pra-agent/src/local-core/domain');
const {CloudSyncClient}=require('../../pra-agent/src/local-core/cloud-sync');
const remote=process.argv.includes('--lan');
const exchange=remote||process.argv.includes('--close');
const input=exchange ? require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]() : null;
async function start(){
const {initial=1,extra=1,lease,products,day,customer,repeat,inclusiveRepeat}=JSON.parse(
    exchange ? (await input.next()).value : fs.readFileSync(0,'utf8'));
const {scope}=lease;
const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'pos-replay-'));
const options={dataDir,encryptionKey:crypto.randomBytes(32),authorityScope:scope,
    authority:{...lease.chain,scope,owner:true,allowed_actions:lease.allowed_actions,lease_id:lease.lease_id,token:lease.token}};
let domain=new LocalCoreDomain(options);
const blade=fs.readFileSync('resources/views/pos/universal.blade.php','utf8');
function method(name){
    const start=blade.search(new RegExp('^        (?:async )?'+name+'\\(','m'));
    assert.ok(start>=0);
    return blade.slice(start,blade.indexOf('\n        },',start)+11);
}
const ctx={document:{createElement:()=>({style:{},setAttribute(){}}),body:{appendChild(){}},documentElement:{setAttribute(){}},addEventListener(){}},window:{nestposDesktop:{localCore:{version:1,query:async q=>({ok:true,data:domain.snapshot()[q.projection][q.id]}),command(wire){
    const result=domain.execute({...JSON.parse(JSON.stringify(wire)),v:1,scope,at_ms:Date.now()});
    return Promise.resolve({...result,ok:true,success:true});
}}},addEventListener(){},dispatchEvent(){}},CustomEvent:function(){},console};
let server,clientScope=scope;
async function attachSatellite(){
    const {host,pair,decode,request}=require('../../pra-agent/src/cashier-lan');
    const {createLocalCoreLanTls}=require('../../pra-agent/src/local-core/lan-tls');
    const {makeCertificate}=require('../../pra-agent/src/local-core/lan-tls-certificate');
    const exchangeMessage=async data=>{
        process.stdout.write(JSON.stringify(data)+'\n');
        return JSON.parse((await input.next()).value);
    };
    const original=domain.counterJournalRequest(scope,lease.lease_id);
    const initial=await exchangeMessage(original);
    domain.importSnapshot(initial);
    const origin='https://fixture.invalid';
    let online=true;
    const session={fetch:async (url,{headers})=>{
        assert.equal(online,true);
        assert.equal(url,origin+'/pos/desktop/local-core-scope');
        const data=await exchangeMessage({headers});
        return {ok:true,json:async()=>data};
    }};
    let saved;
    const runtime={get domain(){return domain;},get store(){return domain.eventStore;},
        companyId:scope.company_id,deviceUid:scope.device_id};
    const cashier=host({context:()=>({runtime,primary:scope,lease,session,origin}),
        storage:{read:()=>saved,save:(_,r)=>{saved=r;}},wake(){}});
    const identity=makeCertificate();
    server=createLocalCoreLanTls({identity,port:0,dataDir,listenHost:'127.0.0.1',cashier,
        domainProvider:()=>domain,waiterAuthorityProvider:()=>null});
    const status=await server.start();
    const code=cashier.invite({...status,urls:['https://127.0.0.1:'+status.port]},identity.cert);
    const record=await pair(decode(code),session,origin,{deviceUid:'visitor',companyId:scope.company_id});
    online=false;
    clientScope=record.scope;
    const bridge=ctx.window.nestposDesktop.localCore;
    bridge.command=wire=>request(record,'command',wire);
    bridge.query=query=>request(record,'query',query);
}
async function replay(){
    const slips=[];
    const drain=()=>require('../../pra-agent/src/local-kot').drainLocalKotQueue(domain,{scope,deviceId:scope.device_id,
        printHtml:async html=>{slips.push(html);return {success:true};}});
    const fence=repeat ? {counter_fence:{journal:domain.counterJournalRequest(scope,lease.lease_id).counter_journal,
        day,closed:false,restaurant:true,requests:{}},allowed_actions:lease.allowed_actions,
        session_identity:{user_id:scope.user_id,role:'pos_cashier'},print:{kot_printer:'Kitchen',silent_print_enabled:true}} : {};
    if(remote) await attachSatellite();
    else domain.importSnapshot({schema:'local-core.snapshot.v1',scope,revision:1,hash:'a'.repeat(64),payload:{
        catalog:{products,ingredients:products,tables:[]},orders:{},sales:{},tables:{},recipes:{},customers:customer?{[customer.id]:customer}:{},
        stock:Object.fromEntries(products.map(p=>[p.id,20])),cash_days:{},staff_sessions:{},settings:{pra_reporting_enabled:false,...fence},
    }});
    vm.runInNewContext(fs.readFileSync('public/js/nestpos-local-core.js','utf8'),ctx);
    const pos=vm.runInNewContext('({'+['_counterDeliveryHold','_counterTime','_localCoreHold','_localKotDocument','localHeldSaleSnapshot'].map(method).join('\n')+'})',ctx);
    Object.assign(pos,{_offlineCompanyId:scope.company_id,_localCoreBranchId:scope.branch_id,_localCoreUserId:clientScope.user_id,
        _counterClock:{},_onlineOkByOrder:{},bizToday:day,holdAttemptUuid:crypto.randomUUID(),orderType:'takeaway',
        cart:products.map(p=>({item_id:p.id,item_type:'product',item_name:p.name,unit_price:p.price,quantity:1,
            cart_uid:crypto.randomUUID(),is_tax_exempt:p.is_tax_exempt})),
        taxRules:{cash:16},taxInclusive:true,taxAmount:18.62,subtotal:300,discountAmount:30,discountValue:30,
        discountType:'amount',totalAmount:270,silentKotPrint:true,_localCoreInventoryEnabled:true,
        hasMixedService:()=>false,getItemDiscount:()=>0,loadKotAttention:()=>{},r2:v=>Math.round(v*100)/100});
    if (repeat) Object.assign(pos,{cart:inclusiveRepeat?pos.cart.slice(0,1):pos.cart.slice(1),
        taxRules:{cash:inclusiveRepeat?16:0},taxInclusive:inclusiveRepeat,taxAmount:inclusiveRepeat?20.83:0,
        subtotal:inclusiveRepeat?151:150,discountAmount:0,discountValue:0,totalAmount:inclusiveRepeat?151:150});
    if (initial===2) {
        pos.cart[0].quantity=2;
        pos.subtotal=pos.totalAmount=inclusiveRepeat?302:300;
        pos.taxAmount=inclusiveRepeat?41.66:0;
    }
    if (customer) Object.assign(pos,{orderType:'delivery',isRestaurantMode:true,offlineAllowed:true,selectedCustomer:customer,
        selectedDeliveryAddress:customer.address,orderCustomerName:customer.name,orderCustomerPhone:customer.phone});
    const held=await pos._localCoreHold();
    assert.ok(held?.success);
    if(remote) {await drain();assert.equal(slips.length,1);}
    domain.close();
    domain=new LocalCoreDomain(options);
    const id=held.order.id;
    if (!customer) {
        const api=ctx.window.NestPosLocal;
        const read=()=>api.offlineHeld.rowFromProjection({...domain.snapshot().orders[id],can_repeat_line:domain.canRepeatLine(id,scope),can_repeat_note:true,can_repeat_pair:domain.canRepeatLine(id,scope,2)},
            {revision:domain.snapshot().revisions[id]});
        if (repeat) {
            await drain();
            assert.equal(domain.canRepeatLine(id,scope),true);
            const handler=vm.runInNewContext('({'+method('repeatCounterLine')+'})',ctx);
            const card=read();
            card.extraNote='Less salt';
            const ui={_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}};
            await handler.repeatCounterLine.call(ui,card,extra);
            assert.equal(domain.snapshot().revisions[id],1,'plain add cannot drop typed kitchen instructions');
            assert.equal(card.extraNote,'Less salt');
            if (extra===2) assert.equal(card.can_repeat_pair,true);
            const click='repeatCounterLine(order, '+extra+', order.extraNote)';
            assert.ok(blade.includes('@click.stop="'+click+'"'));
            await vm.runInNewContext(click,{order:card,repeatCounterLine:handler.repeatCounterLine.bind(ui)});
            assert.equal(domain.snapshot().revisions[id],2);
            assert.equal(domain.snapshot().orders[id].lines[1].quantity,extra);
            domain.close();
            domain=new LocalCoreDomain(options);
            await drain();
            assert.equal(slips.length,2);
            assert.ok(slips[1].includes('ADD +'+extra));
            assert.ok(slips[1].includes('Less salt'));
            assert.ok(!slips[0].includes('Less salt'));
            await handler.repeatCounterLine.call({_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}},read());
            assert.equal(domain.snapshot().revisions[id],3);
            await drain();
            assert.equal(slips.length,3);
            assert.ok(!slips[2].includes('Less salt'));
        }
        const amount=repeat?(initial+extra+1)*(inclusiveRepeat?151:150):270;
        if (repeat) {
            assert.deepEqual(read().items.map(row=>Number(row.quantity)),[initial,extra,1]);
            assert.deepEqual(Object.values(domain.snapshot().print_queue).map(job=>job.document.lines[0].quantity),[initial,extra,1]);
        }
        const sale=pos.localHeldSaleSnapshot(id,read(),'cash',amount,crypto.randomUUID(),'takeaway',amount);
        sale.counter_reporting=false;
        assert.equal(sale.totals.tax_amount,inclusiveRepeat?(initial+extra===3?83.31:62.48):repeat?0:18.62);
        const paid=await api.heldOrder.settleWithSale(id,sale,{business_date:day,total_cents:amount*100,tax_cents:inclusiveRepeat?(initial+extra===3?8331:6248):repeat?0:1862,
            discount_cents:repeat?0:3000,payment:{method:'cash',cash_received:amount,terminal_id:null}},repeat?3:1);
        assert.ok(paid.success);
    } else assert.equal(domain.snapshot().orders[id].delivery_handoff,"cloud_collection_v1");
    for(const p of products) assert.equal(domain.snapshot().stock[p.id],repeat?(p.is_tax_exempt!==inclusiveRepeat?19-initial-extra:20):19);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,repeat?3:1);
    let events;
    const sync=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
        request:async wire=>{events=wire.events;throw Error('lost acknowledgement');}});
    await sync.sync().catch(()=>{});
    assert.equal(events.length,remote?3:repeat?7:customer?1:2);
    assert.equal(domain.eventStore.pending(10).length,events.length);
    if (!exchange) return process.stdout.write(JSON.stringify(events));
    const request=()=>domain.counterJournalRequest(scope,lease.lease_id);
    process.stdout.write(JSON.stringify({events,journal:request().counter_journal})+'\n');
    const {snapshot,reply}=JSON.parse((await input.next()).value);
    domain.close();
    domain=new LocalCoreDomain(options);
    domain.importSnapshot(snapshot);
    assert.equal(request().counter_proof,undefined,'unacknowledged cash cannot seal');
    const reconnect=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
        request:async wire=>{assert.deepEqual(wire.events,events);return reply;}});
    const ack=await reconnect.sync();
    assert.equal(ack.ok,true,ack.error);
    assert.equal(ack.pending,0);
    domain.close();
    domain=new LocalCoreDomain(options);
    const proof=request().counter_proof;
    assert.ok(proof);
    process.stdout.write(JSON.stringify(proof)+'\n');
}
await replay().finally(async()=>{await server?.stop();domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
}
start().catch(e=>{console.error(e);process.exitCode=1;});
