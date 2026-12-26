'use strict';
const fs=require('node:fs'), crypto=require('node:crypto'), assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../src/local-core/domain');
const {CloudSyncClient}=require('../src/local-core/cloud-sync');
const {totals}=require('../src/local-core/held-offers');
const wire=process.argv.includes('--wire');
const input=wire?require('node:readline').createInterface({input:process.stdin}):null;
const iter=input?.[Symbol.asyncIterator]();
const read=async()=>JSON.parse((await iter.next()).value);

async function run({lease,day='2026-11-01',now=Date.now(),quantity=2,mixed=false,unchanged=false,advanceMs,reduceBy,reverse,evidence,immediateFirst=false,rotate=false,drain=false,office=false,officeLot=office,branch='7'}) {
    const scope=lease?.scope || {company_id:'1',branch_id:branch,user_id:'3',device_id:'counter'};
    const allowed_actions=['order.hold','order.line.correct','order.settle','print.complete'];
    const authority=lease?{...lease.chain,scope,head_office:lease.head_office,expires_at:lease.expires_at,owner:true,allowed_actions:lease.allowed_actions,lease_id:lease.lease_id,token:lease.token}:
        {scope,head_office:office,lease_id:17,owner:true,allowed_actions,token:'opaque-owner-token',next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:'A'.repeat(43)};
    const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'held-stock-'));
    let clock=typeof now==='string'?Date.parse(now):now;
    const opts={authorityScope:scope,authority,dataDir,encryptionKey:crypto.randomBytes(32),now:()=>clock};
    let domain=new LocalCoreDomain(opts);
    try {
        const restart=()=>{domain.close();domain=new LocalCoreDomain({...opts,printProcessId:crypto.randomUUID()});};
        const request=domain.counterJournalRequest(scope,authority.lease_id);
        const journal=request.counter_journal;
        let snapshot,pair,drawer;
        if (wire) {
            console.log(JSON.stringify(request));
            snapshot=await read();
            ({pair,drawer}=snapshot);
            snapshot=snapshot.snapshot || snapshot;
        } else {
            const quotes=[5,6].map(id=>({product_id:id,product_name:'Dish '+id,id,version:'v1',partial_allowed:true,
                head_office:officeLot,held_rule:'allocated-v1',lot:id,units:3,percent:10,unit_price:100,journal,day,cash_lease:'17',
                valid_from_ms:clock-1000,valid_before_ms:clock+60000,held_proof:'b'.repeat(64),cash_proof:'c'.repeat(64),
                stock_mode:'inclusive',cash_tax:{basis:1600,mode:'inclusive'},...(id===6?{recipe:[{stock_id:'ingredient-9',quantity:0.5,version:3}]}:{})}));
            snapshot={schema:'local-core.snapshot.v1',revision:1,hash:'a'.repeat(64),scope,payload:{
                catalog:{products:quotes.map(q=>({id:q.id,name:q.product_name,price:q.unit_price})),counter_offers:quotes},
                orders:{},sales:{},tables:{},recipes:{},customers:{},cash_days:{},staff_sessions:{},stock:{'ingredient-9':4},
                settings:{allowed_actions,print:{kot_printer:'Synthetic'},session_identity:{user_id:scope.user_id,role:'pos_admin'},
                    counter_fence:{journal,day,closed:false,restaurant:true,requests:{}}}}};
        }
        domain.importSnapshot(snapshot);
        const peer=pair?.lease.scope;
        if (pair) Date.now=()=>clock; // Dedicated wire fixture process and synthetic lease clock.
        const shared=()=>pair ? require('../src/shared-restaurant-counter').sharedRestaurantCounter(
            {domain,store:domain.eventStore,companyId:scope.company_id,deviceUid:scope.device_id},
            scope,pair.lease,{...pair.shared_counter,clientUid:pair.client_uid,clientDrawer:drawer},()=>true) : null;
        const catalog=pair?shared().query('catalog'):snapshot.payload.catalog;
        const [a,b]=catalog.counter_offers.filter(q=>q.held_proof);
        const id=crypto.randomUUID();
        const cmd=(type,payload,expected_revision=0,aggregate_id=id)=>({v:1,id:crypto.randomUUID(),scope,at_ms:clock,type,aggregate_id,expected_revision,payload});
        const send=c=>domain.execute(structuredClone(c));
        const order=()=>domain.snapshot().orders[id];
        const deniedElsewhere=command=>{
            for (const patch of [{user_id:'999'},{device_id:'counter-b'},{company_id:'999'},{branch_id:scope.branch_id==='0'?'7':'0'}]) {
                assert.throws(()=>send({...command,id:crypto.randomUUID(),scope:{...scope,...patch}}));
            }
        };
        const sent=[];
        const {ui}=require('./held-cashier-driver.cjs')(()=>domain,sent,peer||scope,()=>clock,shared);
        const initial=totals(a,quantity);
        Object.assign(ui,{_localCoreInventoryEnabled:true,silentKotPrint:true,counterReady:true,orderType:'takeaway',
            bizToday:day,taxRules:{cash:16},subtotal:initial.subtotal_cents/100,itemDiscountsTotal:initial.discount_cents/100,
            totalAmount:initial.total_cents/100,taxAmount:initial.tax_cents/100,taxInclusive:initial.tax_inclusive,
            cart:[{item_id:a.product_id,item_type:'product',item_name:a.product_name,promotion_quote:a,
                quantity,unit_price:a.unit_price,special_notes:'no chilli'}],hasMixedService:()=>false,
            getItemDiscount:()=>initial.discount_cents/100,_newOfflineUuid:()=>id,_counterTime:()=>clock,
            loadKotAttention(){},showToast(){},_onlineOkByOrder:{},_counterClock:{},_payUuidByOrder:{},heldOrders:[],
            _clampHeldCursor(){},setWaBill(){},scheduleReceiptAutoClose(){},
            praEnabled:!!snapshot.payload.settings.pra_reporting_enabled,_counterAdmission:async()=>true});
        if (mixed) {
            const side=catalog.counter_offers.find(q=>q.version==='regular-v1');
            ui.cart.unshift({item_id:side.product_id,item_type:'product',item_name:side.product_name,
                quantity:1,unit_price:side.unit_price,is_tax_exempt:true,special_notes:'cold'});
            ui.getItemDiscount=item=>item.item_id===a.product_id?initial.discount_cents/100:0;
            ui.subtotal+=50;
            ui.totalAmount+=50;
        }
        if (pair) Object.assign(ui,{terminalId:drawer,_offlineCompanyId:peer.company_id,
            _localCoreBranchId:peer.branch_id,_localCoreUserId:peer.user_id});
        async function refresh(){
            await ui._mergeLocalCoreHeldOrders();
            return ui.heldOrders.find(row=>row.id===id);
        }
        const take=()=>({...sent.pop(),scope,at_ms:clock});
        assert.ok((await ui._counterHold(true)).success);
        const hold=take();
        const first=hold.payload.order_snapshot.lines[mixed?1:0];
        if (!wire && branch==='0' && (!office || !officeLot)) return assert.throws(()=>send(hold),e=>e.code==='held_offer_conflict');
        deniedElsewhere(hold);
        const forged=structuredClone(hold);
        forged.payload.order_snapshot.lines[0].held_offer[mixed?'basket_proof':'held_proof']='0'.repeat(64);
        if (mixed) {
            for (const row of hold.payload.order_snapshot.lines) {
                const legacy=structuredClone(hold);
                delete legacy.payload.order_snapshot.lines.find(l=>l.line_id===row.line_id).held_offer.basket_proof;
                assert.throws(()=>send(legacy));
            }
        }
        assert.throws(()=>send(forged));
        const immediate=()=>require('../src/local-core/sale-acceptance').createSaleAcceptance({
            isAuthorized:()=>true,storeProvider:()=>domain.eventStore,scopeProvider:()=>scope,
            leaseProvider:()=>({...authority,allowed_actions:[...allowed_actions,'order.line.add'],expires_at:new Date(Date.now()+60000).toISOString()})
        })({}, {scope,offline_uuid:crypto.randomUUID(),business_date:day,payment_method:'cash',
            inventory_enabled:true,pra_reporting_enabled:false,cash_offer:[a],cash_received:180,
            items:[{name:a.product_name,item_id:a.product_id,quantity:2,type:'product',unit_price:100,line_total:180,is_tax_exempt:false}],
            totals:{subtotal:180,tax_amount:24.83,total_amount:180,tax_inclusive:true,discount_amount:0}},true);
        if (immediateFirst) {
            assert.equal(immediate().ok,true);
            restart();
            return assert.throws(()=>send(hold),e=>e.code==='held_offer_conflict');
        }
        if (pair) {
            assert.throws(()=>send(hold));
            const wrong=structuredClone(hold);
            wrong.payload.order_snapshot.terminal_id='wrong';
            assert.throws(()=>shared().execute(wrong));
            shared().execute(hold);
            restart();
            assert.equal(shared().execute(hold).duplicate,true);
            assert.throws(()=>shared().execute(cmd('order.line.correct',{},1)));
        } else send(hold);
        if (!wire) assert.equal(immediate().error,'offer_refresh_required');
        const print=(ticket,lost=false)=>{
            const key='kot:'+ticket;
            const claim=domain.claimLocalPrint(key,scope.device_id,0);
            assert.throws(()=>send(cmd('print.complete',{kind:'kot',order_id:ticket,claim_token:claim.claim_token},0,key)));
            domain.markLocalPrintTransport(key,claim.claim_token);
            if (lost) {
                restart();
                assert.ok(domain.missingOfferTickets(id,scope).includes(ticket));
                assert.ok(!domain.localPrintJobs().some(job=>job.id===key));
                const proof=cmd('print.complete',{kind:'kot',order_id:ticket,kitchen_received:true,receipt_reference:'KITCHEN-001'},0,key);
                assert.throws(()=>send({...proof,payload:{...proof.payload,receipt_reference:''}}));
                assert.throws(()=>send({...proof,scope:{...scope,user_id:'other'}}));
                send(proof);
                assert.equal(send(proof).duplicate,true);
            } else send(cmd('print.complete',{kind:'kot',order_id:ticket,claim_token:claim.claim_token,printed_at_ms:clock},0,key));
        };
        print(id);
        assert.equal(domain.canEditOffer(id,scope),!pair);
        if (unchanged) {
            clock+=advanceMs ?? (a.valid_before_ms-clock+1);
            restart();
            assert.equal(domain.canEditOffer(id,scope),false);
        } else {
            if (mixed) {
                const row=await refresh();
                const item=row.items[1];
                if (reduceBy) {
                    item.reduceBy=reduceBy;
                    await ui.reduceCounterPair(row,item.id);
                } else await ui.counterOfferAction(row,'swap',b.lot,item.id);
            } else if (reduceBy) await ui.reduceCounterPair({...await refresh(),reduceBy});
            else await ui.counterOfferAction(await refresh(),'swap',b.lot);
            const edit=take();
            deniedElsewhere(edit);
            if (!reduceBy) {
                for (const field of ['unit_price','stock_mode','held_proof','recipe','cash_tax','lot']) {
                    const bad=structuredClone(edit);
                    bad.payload.replacement_line.held_offer[field]=null;
                    assert.throws(()=>send(bad));
                }
            }
            assert.throws(()=>send({...edit,payload:{...edit.payload,confirmed_unprepared:false}}));
            if (!wire) {
                for (const n of [0,quantity,-1,1.5]) {
                    assert.throws(()=>send({...edit,payload:{business_date:day,repeat_line_id:first.line_id,confirmed_unprepared:true,reduce_by:n}}));
                }
                clock+=61000;
                assert.throws(()=>send(edit));
                clock-=61000;
                const second=structuredClone(hold);
                second.id=second.aggregate_id=second.payload.order_snapshot.order_id=second.payload.kot_document.order_id=crypto.randomUUID();
                assert.throws(()=>send(second));
            }
            send(edit);
            assert.throws(()=>send({...edit,id:crypto.randomUUID()}));
            restart();
            assert.equal(send(edit).duplicate,true);
            const {stop_ticket,replacement_ticket}=order();
            const confirm=cmd('order.line.correct',{business_date:day,kitchen_received:true,stop_ticket,
                ...(replacement_ticket?{replacement_ticket}:{})},2);
            const tickets=[stop_ticket,replacement_ticket].filter(Boolean);
            if (reverse) tickets.reverse();
            if (drain) {
                const slips=[];
                const runQueue=()=>require('../src/local-kot').drainLocalKotQueue(domain,{
                    scope,deviceId:scope.device_id,now:()=>clock,printHtml:async html=>{
                        slips.push(html);
                        return html.includes('REPLACEMENT') ? {uncertain:true} : {success:true};
                    }
                });
                const outcome=await runQueue();
                assert.equal(outcome.acked,1);
                assert.equal(outcome.failed,1);
                assert.equal(slips.filter(html=>html.includes('STOP - CANCEL')).length,1);
                assert.equal(slips.filter(html=>html.includes('REPLACEMENT')).length,1);
                assert.ok(slips.every(html=>html.includes('no chilli')));
                restart();
                assert.equal(domain.interruptedLocalPrints().length,1);
                await runQueue();
                assert.equal(slips.length,2);
                assert.deepEqual(domain.missingOfferTickets(id,scope),[replacement_ticket]);
                assert.throws(()=>send(confirm));
                await ui.counterOfferAction(await refresh(),'evidence',replacement_ticket);
                const proof=take();
                send(proof);
                restart();
                assert.equal(send(proof).duplicate,true);
                await runQueue();
                assert.equal(slips.length,2);
            } else for (const ticket of tickets) {
                assert.equal(domain.canConfirmOffer(id,scope),false);
                assert.throws(()=>send(confirm));
                assert.throws(()=>send(cmd('order.settle',{business_date:day},2)));
                print(ticket,evidence && ticket===(reverse?stop_ticket:replacement_ticket));
            }
            assert.ok(domain.canConfirmOffer(id,scope),JSON.stringify([domain.state.revisions,[...domain._kitchenReceipts(domain.state)],order().kitchen_pending]));
            assert.equal(domain.eventStore.counterFence.heldUnits[a.lot],quantity);
            await ui.counterOfferAction(await refresh(),'confirm');
            Object.assign(confirm,take());
            send(confirm);
            restart();
            assert.equal(send(confirm).duplicate,true);
            assert.equal(domain.eventStore.counterFence.heldUnits[a.lot]||0,reduceBy?quantity-reduceBy:0);
            if (!wire) clock+=61000;
        }
        const t=order().totals;
        await refresh();
        ui.cashReceived=300;
        assert.equal(await ui.payHeldOrderDirect(id,'cash',t.total_cents/100,false,'takeaway',true,crypto.randomUUID()),true);
        const pay=take();
        const sale=pay.payload.sale_snapshot;
        if (mixed) {
            assert.equal(sale.items.length,2);
            const wrong=structuredClone(pay);
            wrong.payload.sale_snapshot.items[0].quantity=2;
            assert.throws(()=>send(wrong));
        }
        for (const patch of [{cash_received:0},{payment_method:'card'},{discount_value:0},
            {payment:{method:'cash',cash_received_cents:1}},{totals:{...sale.totals,total_amount:1}}]) {
            assert.throws(()=>send({...pay,payload:{...pay.payload,sale_snapshot:{...sale,...patch}}}));
        }
        if (rotate) {
            domain.close();
            domain=new LocalCoreDomain({...opts,authority:{...authority,lease_id:18},allowAuthorityRotation:true});
            domain.importSnapshot({...snapshot,revision:2,hash:'b'.repeat(64)});
            return assert.throws(()=>send(pay),e=>e.code==='held_offer_conflict');
        }
        if (pair) {
            assert.throws(()=>send(pay));
            const wrong=structuredClone(pay);
            wrong.payload.sale_snapshot.payment.terminal_id='wrong';
            assert.throws(()=>shared().execute(wrong));
            shared().execute(pay);
            restart();
            assert.equal(shared().execute(pay).duplicate,true);
        } else {
            send(pay);
            restart();
            assert.equal(send(pay).duplicate,true);
        }
        assert.throws(()=>send({...pay,id:crypto.randomUUID()}));
        if (!wire) assert.equal(domain.snapshot().stock['ingredient-9'],4);
        let events;
        const sync=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
            request:async body=>{events=body.events;throw Error('lost acknowledgment');}});
        await sync.sync().catch(()=>{});
        assert.equal(events.length,unchanged?3:reduceBy?6:7);
        if (wire) console.log(JSON.stringify({events}));
    } finally {domain.close();fs.rmSync(dataDir,{recursive:true,force:true});}
}
if (wire) read().then(run).catch(error=>{console.error(error);process.exitCode=1;}).finally(()=>input.close());
else for (const config of [{branch:'0'},{branch:'0',officeLot:true},{branch:'0',office:true,officeLot:false},
    {branch:'0',office:true,drain:true},{branch:'0',office:true,immediateFirst:true},{branch:'0',office:true,rotate:true},{immediateFirst:true},{rotate:true},{unchanged:true},{reduceBy:1},{quantity:3,reduceBy:2},{reverse:true,evidence:true},{evidence:true},{drain:true},{}])
    require('node:test')('Held lot '+JSON.stringify(config),()=>run(config));
