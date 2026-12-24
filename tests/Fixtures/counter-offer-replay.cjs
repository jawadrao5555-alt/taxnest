// Synthetic stdin only, no network or provider.
const fs=require('node:fs'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../../pra-agent/src/local-core/domain');
const {CloudSyncClient}=require('../../pra-agent/src/local-core/cloud-sync');
const {createSaleAcceptance}=require('../../pra-agent/src/local-core/sale-acceptance');
const {counterAdmission}=require('../../pra-agent/src/local-core/counter-admission');
async function run(){
    const input=require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]();
    const {lease,now,exempt,mode,tax,amount}=JSON.parse((await input.next()).value);
    const {scope}=lease;
    Date.now=()=>now;
    const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'offer-replay-'));
    const options={dataDir,encryptionKey:crypto.randomBytes(32),authorityScope:scope,
        authority:{...lease.chain,scope,owner:true,allowed_actions:lease.allowed_actions,lease_id:lease.lease_id,token:lease.token}};
    let domain=new LocalCoreDomain(options);
    try {
        console.log(JSON.stringify(domain.counterJournalRequest(scope,lease.lease_id)));
        const snapshot=JSON.parse((await input.next()).value);
        domain.importSnapshot(snapshot);
        const quote=snapshot.payload.catalog.counter_offers[0];
        const day=snapshot.payload.settings.counter_fence.day;
        const admitted=counterAdmission(scope,lease,domain.snapshot(),{...scope,action:'order.settle',
            business_date:day,pra_reporting_enabled:false});
        assert.equal(admitted.ready,true);
        const accept=createSaleAcceptance({storeProvider:()=>domain.eventStore,leaseProvider:()=>lease,
            scopeProvider:()=>scope,isAuthorized:context=>context===lease});
        const command={scope,offline_uuid:crypto.randomUUID(),payment_method:'cash',pra_reporting_enabled:false,
            local_first:true,business_date:day,discount_value:0,discount_type:'amount',cash_received:amount,
            cash_offer:{id:quote.id,version:quote.version,percent:10},
            items:[{type:'product',item_id:quote.product_id,quantity:2,unit_price:50,is_tax_exempt:exempt,name:'Water',line_total:90}],
            totals:{total_amount:amount,subtotal:90,tax_amount:tax,tax_inclusive:mode!=="exclusive",discount_amount:0}};
        assert.equal(accept(lease,{...command,items:[{...command.items[0],is_tax_exempt:!exempt}]},true).ok,false);
        assert.equal(accept(lease,{...command,totals:{...command.totals,tax_amount:99}},true).ok,false);
        for (const key of ['rider_id','delivery_credit_amount','rider_collection_amount','assignment_ticket']) {
            assert.equal(accept(lease,{...command,[key]:1},true).error,'unsupported_sale');
        }
        assert.equal(domain.eventStore.pending(100).length,0);
        const first=accept(lease,command,true);
        assert.equal(first.status,'accepted_local',first.error);
        domain.close();
        domain=new LocalCoreDomain(options);
        assert.deepEqual(accept(lease,command,true).receipt,first.receipt);
        let events;
        const sync=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
            request:async wire=>{events=wire.events;throw Error('Simulated ACK loss');}});
        await sync.sync().catch(()=>{});
        assert.equal(events.length,1);
        console.log(JSON.stringify(events[0]));
    } finally {
        domain.close();
        fs.rmSync(dataDir,{recursive:true,force:true});
    }
}
run().catch(error=>{console.error(error);process.exitCode=1;});
