'use strict';
const assert = require('node:assert/strict');
const test = require('node:test');
for (const swap of [false,true]) test('mixed cashier poll, '+(swap?'swap':'reduce')+' second line and frozen cash',async()=>{
    const id='mixed-held-0001', day='2026-11-01', sent=[];
    const mode=swap?'inclusive':'exclusive';
    const q={day,lot:1,id:41,product_name:'Rice',product_id:6,unit_price:50,percent:10,version:'price-a',
        valid_from_ms:Date.now()-5000,valid_before_ms:Date.now()+60000,stock_mode:mode,units:4,
        basket_rule:'allocated-mix-v1',basket_proof:'d'.repeat(64),partial_allowed:true,cash_proof:'a'.repeat(64)};
    const regular={...q,id:0,product_id:7,lot:2,product_name:'Tea',percent:0,version:'regular-v1',cash_tax:{basis:1600,mode}};
    const other={...regular,id:43,product_id:8,lot:3,product_name:'Soup',percent:20,version:'price-b'};
    const state={catalog:{counter_offers:[q,regular,other]},orders:{},settings:{},sequence:1,revisions:{[id]:1}};
    const domain={snapshot:()=>structuredClone(state),canEditOffer:()=>state.sequence===1,
        offerReplacements:(_,scope,line)=>line==='tea'?[other]:[],canConfirmOffer:()=>state.sequence===2};
    const {api,ui}=require('./held-cashier-driver.cjs')(()=>domain,sent);
    Object.assign(ui,{_localCoreInventoryEnabled:true,silentKotPrint:true,counterReady:true,orderType:'takeaway',
        bizToday:day,taxRules:{cash:16},subtotal:200,itemDiscountsTotal:10,totalAmount:swap?190:206,taxAmount:16,
        cart:[{item_id:6,line_id:'rice',item_type:'product',item_name:'Rice',promotion_quote:{id:41,percent:10,version:q.version},
            quantity:2,unit_price:50,is_tax_exempt:true},
            {item_id:7,line_id:'tea',item_type:'product',item_name:'Tea',quantity:2,unit_price:50,special_notes:'No sugar'}],
        hasMixedService:()=>false,getItemDiscount:item=>item.promotion_quote?10:0,_newOfflineUuid:()=>id,
        _counterTime:()=>Date.now(),loadKotAttention(){},showToast(){},_onlineOkByOrder:{},_counterAdmission:async()=>true,
        _counterClock:{},_clampHeldCursor(){},_reviewedCloudKeys:{},_payUuidByOrder:{},heldOrders:[],
        setWaBill(){},scheduleReceiptAutoClose(){},cashReceived:300});
    for (const invalid of [{partial_allowed:false},{basket_proof:null},{valid_before_ms:1},{units:1},{recipe:['x'.repeat(6144)]}]) {
        state.catalog.counter_offers=[q,{...regular,...invalid}];
        assert.equal((await ui._localCoreHold()).success,false);
    }
    assert.equal(sent.length,0);
    state.catalog.counter_offers=[q,regular,other];
    assert.equal((await ui._localCoreHold()).success,true);
    const snapshot=state.orders[id]=sent[0].payload.order_snapshot;
    snapshot.status='open';
    const poll=async()=>{await ui._mergeLocalCoreHeldOrders();return ui.heldOrders[0];};
    const row=await poll(),item=row.items[1];
    assert.equal(item.offer_replacements[0].lot,3);
    assert.equal(row.items[0].offer_replacements.length,0);
    if (swap) await ui.counterOfferAction(row,'swap',3,item.id);
    else { item.reduceBy=1; await ui.reduceCounterPair(row,item.id); }
    const edit=sent[1].payload;
    assert.equal(edit.repeat_line_id,'tea');
    if (swap) {
        assert.equal(edit.replacement_line.special_notes,'No sugar');
        snapshot.lines[1]=edit.replacement_line;
    } else {
        assert.equal(edit.reduce_by,1);
        snapshot.lines[1].quantity=1;
    }
    snapshot.totals=api.offlineHeld.basketTotals(snapshot.lines,day);
    state.sequence=state.revisions[id]=2;
    Object.assign(snapshot,{stop_ticket:'stop',kitchen_pending:true,...(swap?{replacement_ticket:'swap'}:{})});
    const corrected=await poll();
    const pay=()=>ui.payHeldOrderDirect(id,'cash',corrected.total_amount,false,'takeaway',true,'pay-held-mix');
    assert.equal(await pay(),false);
    assert.equal(sent.length,2);
    await ui.counterOfferAction(corrected,'confirm');
    assert.equal(sent[2].payload.stop_ticket,'stop');
    state.sequence=state.revisions[id]=3;
    Object.assign(snapshot,{kitchen_pending:false,offer_received:true});
    state.catalog.counter_offers=[];
    await poll();
    assert.equal(await pay(),true);
    const sale=sent[3].payload.sale_snapshot;
    assert.equal(sale.items.length,2);
    assert.equal(sale.items[1].held_offer.lot,swap?3:2);
    assert.equal(sale.totals.tax_cents,swap?1103:800);
    assert.equal(sale.totals.total_cents,swap?17000:14800);
    assert.equal(sale.tax_pricing.rate_basis_points,1600);
    assert.equal(ui.heldOrders.length,0);
});

test('table board routes restricted holds to the original row without a second kitchen print path',()=>{
    const blade=require('node:fs').readFileSync(require.resolve('../../resources/views/pos/universal.blade.php'),'utf8');
    assert.ok(blade.includes('@click="openBoardHold(o)"'));
    const start=blade.indexOf('        openBoardHold(order) {');
    const end=blade.indexOf('        heldNoTable()',start);
    assert.ok(start>=0 && end>start);
    const render=require('node:vm').runInNewContext('({'+blade.slice(start,end)+'})');
    for (const field of ['held_promo','kitchen_pending','delegated_elsewhere','void_ticket']) {
        const row={id:2,[field]:true};
        const ui={tableBoardOpen:true,heldMenu:{},heldSearch:'old',heldWindowList:()=>[{id:1},row]};
        render.openBoardHold.call(ui,row);
        assert.equal(ui.heldMenu,null);
        assert.equal(ui.tableBoardOpen,false);
        assert.equal(ui.showHeldOrders,true);
        assert.equal(ui.activeHeldIndex,1);
        assert.equal(ui.heldSearch,'');
    }
    const ordinary={id:1};
    render.openBoardHold(ordinary);
    assert.equal(render.heldMenu,ordinary);
    assert.match(blade,/<template x-if="!order\.held_promo">\s*<a x-show="canKotReprint \|\| !order\.kot_sent_at"/);
});
