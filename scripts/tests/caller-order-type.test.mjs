import "./caller-history-live.cases.mjs";
import "./caller-customer-safety.cases.mjs";
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const html=fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php',import.meta.url),'utf8');
function callerMethod(name) {
 const start=html.indexOf('        '+name+'(ev) {');
 return html.slice(start,html.indexOf('\n        },',start)+11);
}
function fixture(types=['takeaway','delivery'],orderType='takeaway', fetch){
 const calls=[];
 const window={TXT:{customer_prefix:'Customer: '}};
 const context=vm.createContext({window, fetch});
 vm.runInContext(fs.readFileSync(new URL('../../public/js/pos-phone-identity.js',import.meta.url),'utf8'),context);
 const methods=['callerBillFrom','callerNumberOf','callerVerifiedMatch'].map(callerMethod).join('');
 const ui=vm.runInContext('({'+methods+'})',context);
 Object.assign(ui,{orderType,cart:[{id:1,quantity:3}],guidedOrderTypes:()=>types,selectCustomerWithStats(customer){this.selectedCustomer=customer;},setOrderType(type){calls.push(type);this.orderType=type;},hasDeliveryPortion(){return this.orderType==='delivery';},loadCustomerAddresses(){this.selectedDeliveryAddress='';},showToast(){}});
 return {ui,calls};
}
test('explicit Bill for an unsaved caller preserves Takeaway and the existing cart',()=>{
 const {ui,calls}=fixture();const cart=ui.cart;ui.callerBillFrom({phone:'03000000000'});assert.equal(ui.orderType,'takeaway');assert.deepEqual(calls,[]);assert.equal(ui.selectedCustomer.phone,'03000000000');assert.equal(ui.selectedCustomer.id,null);assert.equal(ui.cart,cart);
});
test('existing matched caller preserves Takeaway and attaches the saved identity',()=>{
 const {ui,calls}=fixture();ui.callerBillFrom({phone:'+92 300 0000001',match:{customer_id:12,name:'Fixture',phone:'03000000001',address:'Fixture lane'}});assert.deepEqual(calls,[]);assert.equal(ui.orderType,'takeaway');assert.equal(ui.selectedCustomer.id,12);assert.equal(ui.selectedCustomer.address,'Fixture lane');
});
test('a different incoming number never selects the saved customer or their delivery address',()=>{
 const {ui}=fixture(undefined,'delivery');
 ui.selectedDeliveryAddress='Previous customer address';
 const event={phone:'0300-0000067',name:'Caller',match:{customer_id:12,name:'Old match',phone:'03000000089',address:'Wrong lane'}};
 ui.callerBillFrom(event);
 assert.equal(ui.callerNumberOf(event),'0300-0000067');
 assert.equal(ui.selectedCustomer.phone,'0300-0000067');
 assert.equal(ui.selectedCustomer.id,null);
 assert.equal(ui.selectedDeliveryAddress,'');
});
test('a name-only ring cannot replace the current customer or supply a callback number',()=>{
 const {ui}=fixture();
 const selected=ui.selectedCustomer={id:1,name:'Current customer',phone:'03000000000'};
 const event={name:'Caller',match:{customer_id:12,matched_by:'name',phone:'03000000089',address:'Wrong lane'}};
 ui.callerBillFrom(event);
 assert.equal(ui.selectedCustomer,selected);
 assert.equal(ui.callerNumberOf(event),'');
});
test('a shop without Delivery retains its supported order type',()=>{
 const {ui,calls}=fixture(['takeaway']);ui.callerBillFrom({phone:'03000000000'});assert.equal(ui.orderType,'takeaway');assert.equal(calls.length,0);
});
test('already Delivery and empty caller never cause a redundant transition',()=>{
 const {ui,calls}=fixture(undefined,'delivery');ui.callerBillFrom(null);ui.callerBillFrom({phone:'03000000000'});assert.equal(calls.length,0);
});

test('a number-only call is visible immediately and attaches an exact saved customer when the lookup returns', async () => {
    let resolveLookup;
    const {ui} = fixture(undefined, 'takeaway', url => {
        assert.equal(url, '/pos/restaurant/api/customer-lookup?phone=%2B923000000001');
        return new Promise(resolve => { resolveLookup = resolve; });
    });
    ui.callerBillFrom({phone: '+923000000001'});
    assert.equal(ui.selectedCustomer.phone, '+923000000001');
    assert.equal(ui.selectedCustomer.id, null);
    resolveLookup({ok: true, json: async () => ({
        found: true, customer: {id: 12, name: 'Saved customer', phone: '03000000001'},
    })});
    await new Promise(setImmediate);
    assert.equal(ui.selectedCustomer.id, 12);
    assert.equal(ui.selectedCustomer.phone, '+923000000001');
    assert.equal(ui.orderType, 'takeaway');
});

test('a late number lookup cannot replace a newly selected customer', async () => {
    let resolveLookup;
    const {ui} = fixture(undefined, 'takeaway', () => new Promise(resolve => { resolveLookup = resolve; }));
    ui.callerBillFrom({phone: '03000000001'});
    const current = ui.selectedCustomer = {id: 15, phone: '03000000015'};
    resolveLookup({ok: true, json: async () => ({
        found: true, customer: {id: 12, phone: '03000000001'},
    })});
    await new Promise(setImmediate);
    assert.equal(ui.selectedCustomer, current);
});
