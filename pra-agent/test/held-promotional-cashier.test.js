'use strict';
const assert = require('node:assert/strict');
const test = require('node:test');
// Exercise the cashier methods and real query IPC. The domain's independent
// allocation, transport and receipt tests own the underlying state transitions.
for (const swap of [false,true]) test('cashier held offer '+(swap?'swap':'reduction')+' and kitchen receipts',async()=>{
    const day='2026-10-10', id='held-ui-100', sent=[];
    const q={day,lot:1,id:41,product_name:'Rice',product_id:6,unit_price:50,percent:10,version:'price-a',
        valid_from_ms:Date.now()-5000,valid_before_ms:Date.now()+60000,stock_mode:'exclusive',
        cash_tax:{basis:1600,mode:'exclusive'},units:4,held_rule:'allocated-v1',
        partial_allowed:true,held_proof:'b'.repeat(64),cash_proof:'a'.repeat(64)};
    const other={...q,id:42,product_id:7,lot:2,product_name:'Soup',unit_price:100,version:'price-b'};
    const state={catalog:{counter_offers:[q,other]},orders:{},settings:{},sequence:1};
    const domain={snapshot:()=>structuredClone(state),canEditOffer:()=>state.sequence===1,
        offerReplacements:()=>[other],canConfirmOffer:()=>state.sequence===2 && !missing.length,
        missingOfferTickets:()=>missing};
    let missing=[];
    const {api,ui}=require('./held-cashier-driver.cjs')(()=>domain,sent);
    Object.assign(ui,{_localCoreInventoryEnabled:true,silentKotPrint:true,counterReady:true,orderType:'takeaway',
        bizToday:day,taxRules:{cash:16},subtotal:100,itemDiscountsTotal:10,totalAmount:104.4,taxAmount:14.4,
        cart:[{item_id:6,item_type:'product',item_name:'Rice',promotion_quote:{id:41,percent:10,version:q.version},
            quantity:2,unit_price:50,special_notes:'no chilli'}],hasMixedService:()=>false,getItemDiscount:()=>10,
        _newOfflineUuid:()=>id,_counterTime:()=>Date.now(),loadKotAttention(){},showToast(){},_onlineOkByOrder:{},
        _mergeLocalCoreHeldOrders(){},_counterAdmission:async()=>true});
    for (const invalid of [{partial_allowed:false},{held_proof:null},{valid_before_ms:1},{units:1}]) {
        state.catalog.counter_offers=[{...q,...invalid}];
        assert.equal((await ui._localCoreHold()).success,false);
    }
    assert.equal(sent.length,0);
    state.catalog.counter_offers=[q,other];
    const first=await ui._localCoreHold();
    assert.equal(first.order.kitchen_pending,true);
    const snapshot=sent[0].payload.order_snapshot;
    assert.equal(snapshot.lines[0].held_offer.lot,1);
    assert.equal(snapshot.totals.total_cents,10400);
    state.orders[id]=snapshot;
    async function refresh(){
        const projection=await api.query('orders',id);
        return api.offlineHeld.rowFromProjection(projection.data,{revision:state.sequence});
    }
    let row=await refresh();
    assert.equal(row.can_edit_offer,true);
    if (swap) await ui.counterOfferAction(row,'swap',2);
    else await ui.reduceCounterPair(row);
    const edit=sent[1].payload;
    assert.equal(edit.confirmed_unprepared,true);
    assert.equal(edit.repeat_line_id,snapshot.lines[0].line_id);
    if (swap) {
        assert.equal(edit.replacement_line.quantity,2);
        assert.equal(edit.replacement_line.special_notes,'no chilli');
        assert.equal(edit.replacement_line.held_offer.lot,2);
    } else assert.equal(edit.reduce_by,1);
    const priced=api.offlineHeld.offerLine(swap?other:q,swap?2:1,'next','no chilli',day);
    state.sequence=2;
    Object.assign(snapshot,{lines:[priced.line],totals:priced.totals,stop_ticket:'stop1',kitchen_pending:true,
        ...(swap?{replacement_ticket:'swap1'}:{})});
    missing=swap?['stop1','swap1']:['stop1'];
    while(missing.length) {
        row=await refresh();
        assert.equal(ui.localHeldSaleSnapshot(id,row,'cash',0,'pay'),null);
        const before=sent.length;
        await ui.counterOfferAction(row,'confirm');
        assert.equal(sent.length,before);
        await ui.counterOfferAction(row,'evidence',missing[0]);
        assert.equal(sent.at(-1).aggregate_id,'kot:'+missing.shift());
        assert.equal(sent.at(-1).payload.receipt_reference,'KOT-100');
    }
    row=await refresh();
    await ui.counterOfferAction(row,'confirm');
    assert.equal(sent.at(-1).expected_revision,2);
    assert.equal(sent.at(-1).payload.stop_ticket,'stop1');
    assert.equal(sent.at(-1).payload.replacement_ticket,swap?'swap1':undefined);
    state.sequence=3;
    Object.assign(snapshot,{kitchen_pending:false,offer_received:true});
    state.catalog.counter_offers=[];
    row=await refresh();
    assert.equal(row.discount_value,swap?20:5);
    const sale=ui.localHeldSaleSnapshot(id,row,'cash',row.total_amount,'pay','takeaway',300);
    assert.equal(sale.items[0].held_offer.lot,swap?2:1);
    assert.equal(sale.totals.total_amount,swap?209:52);
    const normalized=api.normalizeSettlementSnapshot(id,sale);
    assert.equal(normalized.totals.total_cents,swap?20900:5200);
    assert.equal(normalized.payment.cash_received_cents,30000);
    assert.equal(normalized.items[0].line_total,swap?200:50);
    assert.equal(normalized.discount_type,'amount');
    assert.equal(normalized.discount_value,swap?20:5);
    assert.equal(ui.localHeldSaleSnapshot(id,row,'card',row.total_amount,'pay'),null);
});
