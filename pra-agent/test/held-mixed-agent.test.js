'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const crypto=require('node:crypto');
const {LocalCoreDomain}=require('../src/local-core/domain');
const {createSaleAcceptance}=require('../src/local-core/sale-acceptance');

for (const config of [{office:true,reduce:true},{reverse:true,exclusive:true},{office:true},{cashier:true},{legacy:true}]) {
    test('Mixed held lot '+JSON.stringify(config), t=>{
        const scope={company_id:'1',branch_id:config.office?'0':'7',user_id:'3',device_id:'counter'};
        const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'mixed-agent-'));
        const allowed_actions=['order.hold','order.line.correct','order.line.add','order.settle','print.complete'];
        let now=Date.now();
        const authority={scope,head_office:!!config.office,lease_id:17,owner:true,allowed_actions,
            token:'opaque-owner-token',next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:'A'.repeat(43)};
        const opts={authorityScope:scope,authority,dataDir,encryptionKey:crypto.randomBytes(32),now:()=>now};
        let domain=new LocalCoreDomain(opts);
        t.after(()=>{domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
        const restart=()=>{domain.close();domain=new LocalCoreDomain({...opts,printProcessId:crypto.randomUUID()});};
        const day='2026-11-01', id=crypto.randomUUID();
        const journal=domain.counterJournalRequest(scope,17).counter_journal;
        const mode=config.exclusive?'exclusive':'inclusive';
        const quotes=[1,2,3,4,5].map(n=>({
            product_id:n,product_name:'Item '+n,id:n===1?10:0,percent:n===1?10:0,version:n===1?'v1':'regular-v1',
            partial_allowed:true,journal,day,cash_lease:'17',lot:n,units:2,head_office:!!config.office,
            valid_from_ms:now-10000,valid_before_ms:now+(n===1?10000:50000),stock_mode:mode,
            unit_price:[0,100,config.exclusive?1:2,50,10,20][n],cash_proof:'c'.repeat(64),
            ...(n!==3?{cash_tax:{mode,basis:1600}}:{}),
            ...(n===1?{held_rule:'allocated-v1',held_proof:'a'.repeat(64)}:{}),
            ...(n===4?{recipe:[{stock_id:'ingredient-9',quantity:0.5,version:3}]}:{}),
            ...(!config.legacy?{basket_rule:'allocated-mix-v1',basket_proof:'b'.repeat(64)}:{})
        }));
        const snapshot={schema:'local-core.snapshot.v1',revision:1,hash:'a'.repeat(64),scope,payload:{
            catalog:{products:quotes.map(q=>({id:q.product_id,name:q.product_name,price:q.unit_price})),counter_offers:quotes},
            orders:{},sales:{},tables:{},recipes:{},customers:{},cash_days:{},staff_sessions:{},stock:{'ingredient-9':4},
            settings:{allowed_actions,session_identity:{user_id:scope.user_id,role:config.cashier?'pos_cashier':'pos_admin'},
                counter_fence:{journal,day,closed:false,restaurant:true,requests:{}}}}};
        domain.importSnapshot(snapshot);
        const line=(q,quantity)=>({line_id:'dish-'+q.product_id,type:'product',item_type:'product',
            product_id:String(q.product_id),item_id:q.product_id,name:q.product_name,quantity,held_offer:q,
            unit_price_cents:q.unit_price*100,has_recipe:!!q.recipe,recipe_snapshot:q.recipe || [],
            deal_snapshot:[],direct_consumption_snapshot:[],special_notes:'No nuts',
            tax_snapshot:{exempt:!q.cash_tax,inclusive:!config.exclusive,rate_basis_points:q.cash_tax?1600:0,menu_rate_basis_points:null}});
        const lines=[line(quotes[0],1),line(quotes[1],2),line(quotes[2],2)];
        const totals={subtotal_cents:config.exclusive?20200:20400,discount_cents:1000,tax_inclusive:!config.exclusive,
            tax_cents:config.exclusive?1500:1297,total_cents:config.exclusive?20700:19400};
        const command=(type,payload,expected_revision=0,aggregate_id=id)=>({v:1,type,scope,id:crypto.randomUUID(),at_ms:now,
            payload,expected_revision,aggregate_id});
        const send=c=>domain.execute(structuredClone(c));
        const hold=command('order.hold',{order_snapshot:{order_id:id,business_date:day,lines,totals,order_type:'takeaway'},
            kot_document:{kind:'kot',order_id:id,lines:lines.map(({line_id,name,quantity,special_notes})=>({line_id,name,quantity,special_notes}))}});
        const deny=c=>assert.throws(()=>send(c),e=>e.code==='held_offer_conflict');
        if (config.legacy || config.cashier) return deny(hold);
        for (const change of [o=>o.lines[1].held_offer.basket_proof='0'.repeat(64),
            o=>o.lines[2].held_offer=null,o=>o.lines[0].padding='x'.repeat(4000),
            o=>o.customer_ref={name:'x'.repeat(1000)},o=>o.totals.tax_cents--]) {
            const bad=structuredClone(hold);
            change(bad.payload.order_snapshot);
            deny(bad);
        }
        send(hold);
        const print=ticket=>{
            const key='kot:'+ticket;
            const claim=domain.claimLocalPrint(key,scope.device_id,0);
            domain.markLocalPrintTransport(key,claim.claim_token);
            send(command('print.complete',{kind:'kot',order_id:ticket,claim_token:claim.claim_token,printed_at_ms:now},0,key));
        };
        const order=()=>domain.snapshot().orders[id];
        assert.equal(domain.canEditOffer(id,scope),false);
        print(id);
        restart();
        assert.deepEqual(domain.eventStore.counterFence.heldUnits,{1:1,2:2,3:2});
        const immediate=createSaleAcceptance({isAuthorized:()=>true,storeProvider:()=>domain.eventStore,scopeProvider:()=>scope,
            leaseProvider:()=>({...authority,expires_at:new Date(now+60000).toISOString()})});
        assert.equal(immediate({}, {scope,offline_uuid:crypto.randomUUID(),business_date:day,payment_method:'cash',
            inventory_enabled:true,pra_reporting_enabled:false,cash_offer:[quotes[0]],cash_received:209,
            items:[{name:'Item 1',item_id:1,quantity:2,type:'product',unit_price:100,line_total:180,is_tax_exempt:false}],
            totals:{subtotal:180,tax_amount:config.exclusive?29:24.83,total_amount:config.exclusive?209:180,
                tax_inclusive:!config.exclusive,discount_amount:0}},true).error,'offer_refresh_required');
        assert.equal(domain.canEditOffer(id,scope),true);
        assert.equal(domain.canRepeatLine(id,scope),false);
        assert.deepEqual(domain.offerReplacements(id,scope,'dish-1'),[],'cannot remove final discounted product');
        assert.deepEqual(domain.offerReplacements(id,scope,'dish-2').map(q=>q.product_id),[4,5]);
        const old=order();
        const edit=command('order.line.correct',{business_date:day,confirmed_unprepared:true,repeat_line_id:'dish-2',
            ...(config.reduce?{reduce_by:1}:{replacement_line:line(quotes[3],2)})},1);
        now+=11000;
        assert.equal(domain.canEditOffer(id,scope),false);
        deny(edit); // expiry on an untouched product
        now-=11000;
        for (const patch of [{replacement_line:line(quotes[0],2)},{replacement_line:line(quotes[3],1)},
            {replacement_line:{...line(quotes[3],2),padding:'x'.repeat(4000)}},{reduce_by:2}]) {
            deny({...edit,payload:{business_date:day,confirmed_unprepared:true,repeat_line_id:'dish-2',...patch}});
        }
        const refreshed=structuredClone(snapshot);
        refreshed.revision=2;
        refreshed.hash='b'.repeat(64);
        refreshed.payload.catalog.counter_offers[2].units=1;
        domain.importSnapshot(refreshed);
        deny(edit);
        domain.importSnapshot({...snapshot,revision:3,hash:'c'.repeat(64)});
        send(edit);
        restart();
        assert.equal(send(edit).duplicate,true);
        const current=order();
        assert.deepEqual(current.lines[0],old.lines[0]);
        assert.deepEqual(current.lines[2],old.lines[2]);
        assert.equal(domain.canRepeatLine(id,scope),false);
        const tickets=[current.stop_ticket,current.replacement_ticket].filter(Boolean);
        if (config.reverse) tickets.reverse();
        const confirm=command('order.line.correct',{business_date:day,kitchen_received:true,stop_ticket:current.stop_ticket,
            ...(current.replacement_ticket?{replacement_ticket:current.replacement_ticket}:{})},2);
        for (const ticket of tickets) {
            deny(confirm);
            assert.equal(domain.eventStore.counterFence.heldUnits[2],2);
            print(ticket);
            restart();
        }
        assert.equal(domain.eventStore.counterFence.heldUnits[2],2);
        assert.equal(domain.canConfirmOffer(id,scope),true);
        send(confirm);
        restart();
        assert.equal(send(confirm).duplicate,true);
        assert.deepEqual(domain.eventStore.counterFence.heldUnits,config.reduce?{1:1,2:1,3:2}:{1:1,3:2,4:2});
        const o=order(), money=o.totals;
        assert.equal(money.discount_cents,1000);
        assert.equal(money.tax_cents,config.reduce?1269:config.exclusive?1800:1517);
        const sale={business_date:day,order_type:'takeaway',order_id:id,offline_uuid:crypto.randomUUID(),
            counter_reporting:false,payment_method:'cash',payment:{method:'cash',cash_received_cents:money.total_cents},
            discount_type:'amount',discount_value:10,cash_received:money.total_cents/100,
            totals:{...money,subtotal:money.subtotal_cents/100,tax_amount:money.tax_cents/100,discount_amount:10,total_amount:money.total_cents/100},
            items:o.lines.map(l=>({...l,unit_price:l.unit_price_cents/100,line_total:l.unit_price_cents*l.quantity/100,is_tax_exempt:l.tax_snapshot.exempt}))};
        now+=61000;
        const pay=command('order.settle',{business_date:day,sale_snapshot:sale},3);
        const forged=structuredClone(pay);
        forged.payload.sale_snapshot.items[2].held_offer.basket_proof='d'.repeat(64);
        deny(forged);
        send(pay);
        restart();
        assert.equal(send(pay).duplicate,true);
        assert.equal(domain.snapshot().stock['ingredient-9'],4);
        assert.equal(Object.keys(domain.snapshot().sales).length,1);
    });
}
