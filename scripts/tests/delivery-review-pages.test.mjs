import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const view = fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php', import.meta.url), 'utf8');
const methods = view.slice(view.indexOf('        canBulkAssign(bill) {'), view.indexOf('        async assignSelectedDeliveries() {'))
    .replace("@json(route('pos.api.provisional-bills'))", "'/bills'");
function fixture(count) {
    const rows = Array.from({length:count}, (_,i)=>({id:count-i}));
    const state = vm.runInNewContext('({' + methods + '})', {URL, window:{location:{href:'https://example.invalid/'}}});
    return Object.assign(state, {
        finalDeliveryBills:rows.slice(0,50), deliveryBefore:String(rows[49].id),
        localBillsRequestId:0, showPendingDeliveries:true, bulkDeliveryIds:[],
        pendingDeliveryBills(){return this.finalDeliveryBills;}, pdFiltered(rows){return rows;},
        showToast(message){this.warning=message;},
        async fetchWithTimeout(url){
            const before = Number(new URL(url).searchParams.get('delivery_before'));
            const page = rows.filter(b=>b.id<before).slice(0,50);
            return {ok:true,json:async()=>({success:true,final_deliveries:page,
                next_delivery_before:page.at(-1).id===1?null:String(page.at(-1).id)})};
        },
    });
}
for (const count of [97,150,1001,2001]) test('review and select across pages '+count, async()=>{
    const s=fixture(count);
    await s.reviewDeliveryPages();
    assert.equal(s.finalDeliveryBills.length, Math.min(count,2000));
    assert.equal(Boolean(s.deliveryBefore), count>2000);
    s.finalDeliveryBills[0].rider_settlement_id=1;
    s.finalDeliveryBills[1].rider_partial_paid=10;
    s.finalDeliveryBills[2].delivery_status='returned';
    s.pdFiltered=rows=>rows.slice(1);
    s.toggleAllDeliveryBills();
    assert.equal(s.bulkSelectedBills().length,Math.min(count,2000)-3);
    s.toggleAllDeliveryBills();
    assert.equal(s.bulkSelectedBills().length,0);
});
test('failed second fetch never publishes a partial review',async()=>{
    const s=fixture(150), fetch=s.fetchWithTimeout;
    let calls=0;
    s.fetchWithTimeout=url=>++calls===2?{ok:false}:fetch(url);
    await s.reviewDeliveryPages();
    assert.equal(s.finalDeliveryBills.length,50);
    assert.ok(s.warning);
    assert.equal(s.localBillsLoading,false);
});

test('cash reasons partition only matching rows and sum remaining cents once', () => {
    const s = fixture(97);
    const cash = {is_final:true, payment_method:'cash', delivery_due_cents:12550};
    s.pendingDeliveryBills = () => [
        {...cash, dashboard_unassigned:true}, {...cash, dashboard_unassigned:true, rider_partial_paid:50},
        {...cash, rider_id:3}, {...cash, dashboard_unassigned:false}, {...cash, dashboard_unassigned:null},
        {...cash, delivery_due_cents:0}, {is_final:true, payment_method:'card'}, {}, {...cash, hidden:true},
    ];
    s.pdFiltered = rows => rows.filter(b => !b.hidden);
    const groups = s.deliveryCashGroups();
    assert.equal(groups.length,7);
    assert.equal(groups.reduce((n,g)=>n+g.count,0),8);
    assert.equal(groups[0].count,2);
    assert.equal(groups[0].cents,25100);
    assert.equal(groups.reduce((n,g)=>n+g.cents,0),62750);
});
