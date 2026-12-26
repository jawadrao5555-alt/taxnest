'use strict';

const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const crypto=require('node:crypto');
const {LocalCoreDomain}=require('../src/local-core/domain');
const {sharedRestaurantCounter}=require('../src/shared-restaurant-counter');

for (const branch of ['7','0']) for (const mode of ['cash','invite during check','pair retry']) {
test('Paired held offer, scoped drawer, restart and '+mode+' on '+branch,async t=>{
    const primary={company_id:'1',branch_id:branch,user_id:'3',device_id:'counter'};
    const scope={...primary,user_id:'4'};
    const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'paired-agent-'));
    const allowed_actions=['order.hold','order.line.correct','order.line.add','order.settle','print.complete'];
    const now=Date.now(), day='2026-11-01', office=branch==='0';
    const chain={next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:'A'.repeat(43)};
    const token='opaque-owner-token', expires_at=new Date(now+3600000).toISOString();
    const authority={scope:primary,head_office:office,lease_id:17,owner:true,allowed_actions,token,expires_at,...chain};
    const lease={scope,lease_id:18,token,head_office:office,permission_version:'v1',expires_at,chain:{...chain,signing_secret:'B'.repeat(43)},
        allowed_actions:['order.hold','order.settle']};
    const opts={authorityScope:primary,authority,dataDir:dir,encryptionKey:crypto.randomBytes(32)};
    let domain=new LocalCoreDomain(opts);
    t.after(()=>{domain.close();fs.rmSync(dir,{recursive:true,force:true});});
    const restart=()=>{domain.close();domain=new LocalCoreDomain({...opts,printProcessId:crypto.randomUUID()});};
    const journal=domain.counterJournalRequest(primary,17).counter_journal;
    const grant={role:'pos_cashier',clientUid:'pc2',clientDrawer:'8',billing_scope:'both',pra_reporting_enabled:false,journal};
    const view=(g=grant,l=lease)=>sharedRestaurantCounter({domain,store:domain.eventStore,companyId:'1',deviceUid:'counter'},primary,l,g,()=>true);
    const q={product_id:5,product_name:'Tea',id:10,percent:10,version:'v1',partial_allowed:true,journal,day,cash_lease:'17',
        held_rule:'allocated-v1',held_proof:'a'.repeat(64),cash_proof:'b'.repeat(64),stock_mode:'exclusive',unit_price:100,
        lot:5,units:2,head_office:office,valid_from_ms:now-10000,valid_before_ms:now+60000};
    const offer={...q,delegate:{primary_user:'3',user_id:'4',drawer:'8',client:'pc2',lease_id:'18'}};
    const other={...q,delegate:{...offer.delegate,client:'pc3',drawer:'9',user_id:'6',lease_id:'19'}};
    domain.importSnapshot({schema:'local-core.snapshot.v1',revision:1,hash:'a'.repeat(64),scope:primary,payload:{
        catalog:{products:[{id:5,name:'Tea',price:100}],counter_offers:[],delegated_offers:[offer,other]},
        settings:{allowed_actions,session_identity:{user_id:'3',role:'pos_admin'},billing_scope:'both',pra_reporting_enabled:false,
            counter_fence:{journal,day,closed:false,restaurant:true,requests:{},open_terminals:['8','9']}}}});
    assert.deepEqual(view().query('catalog').counter_offers,[offer]);
    assert.equal(view({...grant,journal:'other'}),null);
    assert.equal(view(grant,{...lease,expires_at:new Date(now-1000).toISOString()}),null);
    if (office) assert.equal(view(grant,{...lease,head_office:false}),null);
    const id=crypto.randomUUID();
    const make=(type,payload,expected_revision=0,aggregate_id=id)=>({v:1,type,scope,id:crypto.randomUUID(),at_ms:now,
        payload,expected_revision,aggregate_id});
    const line={line_id:'dish-1',type:'product',item_type:'product',product_id:'5',item_id:5,name:'Tea',quantity:2,held_offer:offer,
        unit_price_cents:10000,has_recipe:false,recipe_snapshot:[],direct_consumption_snapshot:[],deal_snapshot:[],
        tax_snapshot:{exempt:true,inclusive:false,rate_basis_points:0,menu_rate_basis_points:null}};
    const totals={subtotal_cents:20000,discount_cents:2000,tax_inclusive:false,tax_cents:0,total_cents:18000};
    const hold=make('order.hold',{order_snapshot:{order_id:id,business_date:day,lines:[line],totals,order_type:'takeaway',terminal_id:'8'},
        kot_document:{kind:'kot',order_id:id,lines:[{line_id:'dish-1',name:'Tea',quantity:2}]}});
    const execute=(cmd,patch)=>view({...grant,...patch}).execute(structuredClone(cmd));
    for (const bad of [other,q,{...offer,delegate:{...offer.delegate,user_id:'3'}},{...offer,cash_proof:'0'.repeat(64)}]) {
        const c=structuredClone(hold);
        c.payload.order_snapshot.lines[0].held_offer=bad;
        assert.throws(()=>execute(c));
    }
    assert.throws(()=>execute(hold,{clientUid:'pc3'}));
    assert.throws(()=>execute(hold,{clientDrawer:'9'}));
    const unsigned=structuredClone(hold);
    delete unsigned.payload.order_snapshot.lines[0].held_offer;
    assert.throws(()=>execute(unsigned),e=>e.code==='offer_refresh_required');
    execute(hold);
    restart();
    assert.equal(execute(hold).duplicate,true);
    assert.deepEqual(domain.eventStore.counterFence.heldUnits,{5:2});
    assert.equal(domain.canEditOffer(id,primary),false);
    assert.equal(domain.canEditOffer(id,scope),false);
    assert.equal(view({...grant,clientUid:'pc3'}).query('orders')[id],undefined);
    const pay=make('order.settle',{business_date:day,sale_snapshot:{
        business_date:day,order_type:'takeaway',order_id:id,offline_uuid:crypto.randomUUID(),scope,
        counter_reporting:false,pra_reporting_enabled:false,payment_method:'cash',terminal_id:'8',
        payment:{method:'cash',cash_received_cents:18000,terminal_id:'8'},discount_type:'amount',discount_value:20,cash_received:180,
        totals:{...totals,subtotal:200,tax_amount:0,discount_amount:20,total_amount:180},
        items:[{...line,unit_price:100,line_total:200,is_tax_exempt:true}]}},1);
    assert.throws(()=>execute(pay));
    const key='kot:'+id;
    const claim=domain.claimLocalPrint(key,primary.device_id,0);
    domain.markLocalPrintTransport(key,claim.claim_token);
    const ack=make('print.complete',{kind:'kot',order_id:id,claim_token:claim.claim_token,printed_at_ms:now},0,key);
    assert.throws(()=>execute(ack));
    if (office) {
        restart();
        assert.equal(domain.localPrintJobs().length,0);
        assert.deepEqual(domain.missingOfferTickets(id,scope),[]);
        assert.deepEqual(domain.missingOfferTickets(id,primary),[id]);
        const evidence=make('print.complete',{kind:'kot',order_id:id,kitchen_received:true,receipt_reference:'Kitchen receipt 7'},0,key);
        assert.throws(()=>execute(evidence));
        domain.execute({...evidence,scope:primary});
    } else domain.execute({...ack,scope:primary});
    assert.throws(()=>domain.execute({...pay,scope:primary}));
    assert.throws(()=>domain.execute({...make('order.line.correct',{business_date:day,confirmed_unprepared:true,repeat_line_id:'dish-1',reduce_by:1},1),scope:primary}));
    assert.throws(()=>execute(pay,{clientUid:'pc3'}));
    assert.throws(()=>execute(pay,{clientDrawer:'9'}));
    if (mode!=='cash') {
        // The original ticket has been received. Losing permission now must
        // leave the encrypted hold intact, even during a second invitation.
        const lan=require('../src/cashier-lan');
        const {loadOrCreateTlsIdentity}=require('../src/local-core/lan-tls-identity');
        const {cert}=loadOrCreateTlsIdentity({dataDir:dir,protector:{protect:b=>b,unprotect:b=>b}});
        const key=crypto.randomBytes(32).toString('hex');
        const nonce=crypto.randomBytes(32).toString('hex');
        let saved=[{owner:'3',company:'1',ticket:'original',client:'pc2',descriptor:grant,lease,
            link:{journal,host:'counter',terminal:'8',nonce,until:now+180000},expires:Date.parse(expires_at),
            credential:crypto.createHash('sha256').update(key).digest('hex')}];
        let online=false, checks=0;
        const session={fetch:async(_,opts)=>{
            ++checks;
            assert.equal(opts.headers['X-NestPOS-Previous'],'18');
            if (!online) throw Error('offline');
            return {ok:false,status:403};
        }};
        const context=()=>({primary,lease:{...authority,chain},origin:'https://synthetic.invalid',session,
            runtime:{domain,store:domain.eventStore,companyId:'1',deviceUid:'counter'}});
        const open=()=>lan.host({storage:{read:()=>saved,save:(_,records)=>{saved=records;}},context,wake:()=>{}});
        const query={action:'query',input:{v:1,projection:'orders'}};
        const offline=open();
        await offline.check();
        assert.ok((await offline.route(key,query)).data[id]);
        online=true;
        const host=open();
        if (mode==='invite during check') {
            const checking=host.check();
            host.invite({running:true,urls:['https://127.0.0.1:8443'],port:8443},cert,'9');
            await checking;
        } else {
            await assert.rejects(host.route(key,{action:'pair',input:{nonce,ticket:'original'}}));
        }
        assert.equal(checks,2);
        assert.equal(host.paired(),false);
        restart();
        await assert.rejects(open().route(key,{action:'command',input:pay}));
        assert.deepEqual(domain.eventStore.counterFence.heldUnits,{5:2});
        assert.equal(Object.keys(domain.snapshot().sales).length,0);
        assert.deepEqual(domain.eventStore.pending(10).map(e=>e.type),['order.held','print.completed']);
        return;
    }
    execute(pay);
    restart();
    assert.equal(execute(pay).duplicate,true);
    assert.deepEqual(domain.eventStore.pending(10).map(e=>[e.type,e.scope.user_id]),
        [['order.held','4'],['print.completed','3'],['order.settled','4']]);
});
}
