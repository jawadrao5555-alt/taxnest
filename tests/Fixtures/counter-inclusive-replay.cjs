'use strict';
// Synthetic stdin fixture only. Use actual cashier Hold and settlement builders,
// a fresh encrypted journal and the production sync serializer. No network.
const fs=require('node:fs'), vm=require('node:vm'), crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../../pra-agent/src/local-core/domain');
const {CloudSyncClient}=require('../../pra-agent/src/local-core/cloud-sync');
const {lease,products,day,customer}=JSON.parse(fs.readFileSync(0,'utf8'));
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
const ctx={document:{createElement:()=>({style:{},setAttribute(){}}),body:{appendChild(){}},documentElement:{setAttribute(){}},addEventListener(){}},window:{nestposDesktop:{localCore:{version:1,command(wire){
    const result=domain.execute({...JSON.parse(JSON.stringify(wire)),v:1,scope,at_ms:Date.now()});
    return Promise.resolve({...result,ok:true,success:true});
}}},addEventListener(){},dispatchEvent(){}},CustomEvent:function(){},console};
async function replay(){
    domain.importSnapshot({schema:'local-core.snapshot.v1',scope,revision:1,hash:'a'.repeat(64),payload:{
        catalog:{products,ingredients:products,tables:[]},orders:{},sales:{},tables:{},recipes:{},customers:customer?{[customer.id]:customer}:{},
        stock:Object.fromEntries(products.map(p=>[p.id,20])),cash_days:{},staff_sessions:{},settings:{pra_reporting_enabled:false},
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
    if (customer) Object.assign(pos,{orderType:'delivery',isRestaurantMode:true,offlineAllowed:true,selectedCustomer:customer,
        selectedDeliveryAddress:customer.address,orderCustomerName:customer.name,orderCustomerPhone:customer.phone});
    const held=await pos._localCoreHold();
    assert.ok(held?.success);
    domain.close();
    domain=new LocalCoreDomain(options);
    const id=held.order.id;
    if (!customer) {
        const api=ctx.window.NestPosLocal;
        const row=api.offlineHeld.rowFromProjection(domain.snapshot().orders[id],{revision:1});
        const sale=pos.localHeldSaleSnapshot(id,row,'cash',270,crypto.randomUUID(),'takeaway',270);
        sale.counter_reporting=false;
        assert.equal(sale.totals.tax_amount,18.62);
        const paid=await api.heldOrder.settleWithSale(id,sale,{business_date:day,total_cents:27000,tax_cents:1862,
            discount_cents:3000,payment:{method:'cash',cash_received:270,terminal_id:null}},1);
        assert.ok(paid.success);
    } else assert.equal(domain.snapshot().orders[id].delivery_handoff,"cloud_collection_v1");
    for(const p of products) assert.equal(domain.snapshot().stock[p.id],19);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    let events;
    const sync=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
        request:async wire=>{events=wire.events;throw Error('lost acknowledgement');}});
    await sync.sync().catch(()=>{});
    assert.equal(events.length,customer?1:2);
    assert.equal(domain.eventStore.pending(10).length,events.length);
    process.stdout.write(JSON.stringify(events));
}
replay().finally(()=>{domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
