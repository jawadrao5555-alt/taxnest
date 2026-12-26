'use strict';
// Synthetic stdin fixture only. Use actual cashier Hold and settlement builders,
// a fresh encrypted journal and the production sync serializer. No network.
const fs=require('node:fs'), vm=require('node:vm'), crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../../pra-agent/src/local-core/domain');
const {CloudSyncClient}=require('../../pra-agent/src/local-core/cloud-sync');
const exchange=process.argv.includes('--close');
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
async function replay(){
    const slips=[];
    const drain=()=>require('../../pra-agent/src/local-kot').drainLocalKotQueue(domain,{scope,deviceId:scope.device_id,
        printHtml:async html=>{slips.push(html);return {success:true};}});
    const fence=repeat ? {counter_fence:{journal:domain.counterJournalRequest(scope,lease.lease_id).counter_journal,
        day,closed:false,restaurant:true,requests:{}},allowed_actions:lease.allowed_actions,
        session_identity:{user_id:scope.user_id,role:'pos_cashier'},print:{kot_printer:'Kitchen',silent_print_enabled:true}} : {};
    domain.importSnapshot({schema:'local-core.snapshot.v1',scope,revision:1,hash:'a'.repeat(64),payload:{
        catalog:{products,ingredients:products,tables:[]},orders:{},sales:{},tables:{},recipes:{},customers:customer?{[customer.id]:customer}:{},
        stock:Object.fromEntries(products.map(p=>[p.id,20])),cash_days:{},staff_sessions:{},settings:{pra_reporting_enabled:false,...fence},
    }});
    vm.runInNewContext(fs.readFileSync('public/js/nestpos-local-core.js','utf8'),ctx);
    const pos=vm.runInNewContext('({'+['_counterDeliveryHold','_counterTime','_localCoreHold','_localKotDocument','localHeldSaleSnapshot'].map(method).join('\n')+'})',ctx);
    Object.assign(pos,{_offlineCompanyId:scope.company_id,_localCoreBranchId:scope.branch_id,_localCoreUserId:scope.user_id,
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
    domain.close();
    domain=new LocalCoreDomain(options);
    const id=held.order.id;
    if (!customer) {
        const api=ctx.window.NestPosLocal;
        const read=()=>api.offlineHeld.rowFromProjection({...domain.snapshot().orders[id],can_repeat_line:domain.canRepeatLine(id,scope),can_repeat_pair:domain.canRepeatLine(id,scope,2)},
            {revision:domain.snapshot().revisions[id]});
        if (repeat) {
            await drain();
            assert.equal(domain.canRepeatLine(id,scope),true);
            const beforeAddition=domain.snapshot();
            const handler=vm.runInNewContext('({'+method('repeatCounterLine')+'})',ctx);
            await handler.repeatCounterLine.call({_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}},read(),extra);
            assert.equal(domain.snapshot().revisions[id],2);
            assert.equal(domain.snapshot().orders[id].lines[1].quantity,extra);
            domain.close();
            domain=new LocalCoreDomain(options);
            await drain();
            // Return the original lines and the post-restart revision on separate
            // IPC reads, just as a background poll spanning the add can observe.
            const board=vm.runInNewContext('({'+method('loadHeldOrders')+method('_mergeLocalCoreHeldOrders')+'})',ctx);
            const bridge=ctx.window.nestposDesktop.localCore;
            const originalQuery=bridge.query;
            ctx.window.TXT={held_local_shop_pc:'Shop PC'};
            board.heldOrders=[{id:'cloud'}];
            board._clampHeldCursor=()=>{};
            const answer=(state,key)=>({success:true,data:state[key],sequence:state.sequence});
            let reads=0;
            bridge.query=async q=>answer(++reads===1 ? beforeAddition : domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            const current=()=>board.heldOrders.find(row=>row.id===id);
            assert.equal(current()?.items.length,2,'never attach revision two to the original ticket');
            assert.equal(current().local_revision,2);
            assert.equal(reads,4,'retry the pair once');
            let release;
            bridge.query=async q=>q.projection==='orders' ? answer(beforeAddition,'orders') :
                new Promise(resolve=>{release=()=>resolve(answer(beforeAddition,'revisions'));});
            const slow=board._mergeLocalCoreHeldOrders();
            await new Promise(resolve=>setImmediate(resolve));
            bridge.query=async q=>answer(domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            release();
            await slow;
            assert.equal(current().local_revision,2,'late poll must not replace a newer revision');
            bridge.query=async q=>q.projection==='orders' ? answer(domain.snapshot(),'orders') :
                {success:false,error:'trusted_scope_unavailable'};
            await board._mergeLocalCoreHeldOrders();
            assert.equal(current(),undefined,'denied revision read must leave no selectable local hold');
            assert.equal(board.heldOrders[0].id,'cloud');
            bridge.query=async q=>answer(domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            assert.equal(current().local_revision,2);
            board._counterAdmission=async()=>false;
            bridge.query=async()=>{throw Error('denied operator must never read');};
            await board.loadHeldOrders();
            assert.equal(current(),undefined);
            board._counterAdmission=async()=>true;
            reads=0;
            bridge.query=async q=>answer(++reads%2 ? beforeAddition : domain.snapshot(),q.projection);
            await board.loadHeldOrders();
            assert.equal(reads,4);
            assert.equal(current(),undefined,'persistent journal churn cannot publish mixed records');
            bridge.query=async q=>({success:true,data:domain.snapshot()[q.projection]});
            await board.loadHeldOrders();
            assert.equal(current()?.local_revision,2,'legacy sequence-free pair remains readable');
            bridge.query=originalQuery;
            assert.equal(slips.length,2);
            assert.ok(slips[1].includes('ADD +'+extra));
            await handler.repeatCounterLine.call({_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}},read());
            assert.equal(domain.snapshot().revisions[id],3);
            await drain();
            assert.equal(slips.length,3);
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
    assert.equal(events.length,repeat?7:customer?1:2);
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
await replay().finally(()=>{domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
}
start().catch(e=>{console.error(e);process.exitCode=1;});
