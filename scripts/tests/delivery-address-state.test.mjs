import {test} from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php',import.meta.url),'utf8');
const phoneScript=fs.readFileSync(new URL('../../public/js/pos-phone-identity.js',import.meta.url),'utf8');
const approveCustomerSwitch=()=>true;
function method(name){const start=source.search(new RegExp('^        (?:async )?'+name+'\\(', 'm'));assert(start>=0);return source.slice(start,source.indexOf('\n        },',start)+11).trim();}
function fixture(){
 const requests=[];const fetch=(url)=>new Promise((resolve,reject)=>requests.push({url,resolve,reject}));
 const context=vm.createContext({fetch,console:{error(){}},confirm:approveCustomerSwitch,window:{TXT:{},confirm:approveCustomerSwitch},setTimeout,clearTimeout});
 vm.runInContext(phoneScript,context);
 const names=['hasDeliveryPortion','loadCustomerAddresses','saveNewAddress','selectLookedUpCustomer','selectCustomerWithStats','selectCustomerFromPhone','_selectQuickCustomer'];
 for(const name of ['waitForDeliveryAddress'])if(source.includes('        async '+name+'('))names.push(name);
 const ui=vm.runInContext('({'+names.map(method).join('\n')+'})',context);
 Object.assign(ui,{selectedCustomer:{id:1,name:'A',address:'A default'},orderType:'delivery',customerAddresses:[],selectedDeliveryAddress:'',showCustomerPicker:true,customerSearch:'',showToast(){},$nextTick(){},_fetchWithTimeout:fetch});
 return {ui,requests,reply(n,addresses){requests[n].resolve({ok:true,json:async()=>({addresses})});}};
}
test('customer default is available immediately, before address-book response',async()=>{
 const f=fixture();const pending=f.ui.loadCustomerAddresses();assert.equal(f.ui.selectedDeliveryAddress,'A default');
 f.reply(0,[{id:0,address:'A default'}]);await pending;
});
test('a slower previous customer response never replaces the newer delivery address',async()=>{
 const f=fixture();const a=f.ui.loadCustomerAddresses();f.ui.selectedCustomer={id:2,name:'B',address:'B default'};const b=f.ui.loadCustomerAddresses();
 f.reply(1,[{id:0,address:'B default'}]);await b;f.reply(0,[{id:0,address:'A default'}]);await a;
 assert.equal(f.ui.selectedDeliveryAddress,'B default');assert.equal(f.ui.customerAddresses[0].address,'B default');
});
test('existing held/provisional snapshot stays selected while mutable address book loads',async()=>{
 const f=fixture();const pending=f.ui.loadCustomerAddresses('Original alternate address');
 assert.equal(f.ui.selectedDeliveryAddress,'Original alternate address');f.reply(0,[{id:0,address:'Changed customer default'}]);await pending;
 assert.equal(f.ui.selectedDeliveryAddress,'Original alternate address');
});
test('picker customer path initializes delivery selection without waiting for stats',async()=>{
 const f=fixture();const pending=f.ui.selectCustomerWithStats({id:2,name:'B',address:'B address'});
 assert.equal(f.ui.selectedDeliveryAddress,'B address');f.reply(0,[{id:0,address:'B address'}]);await pending;
});
test('phone lookup customer path initializes delivery selection',async()=>{
 const f=fixture();f.ui.customerSearch='03000000003';
 f.ui.customerLookupResult={found:true,stats:{},customer:{id:3,name:'C',address:'C address',phone:f.ui.customerSearch}};
 f.ui.selectLookedUpCustomer();assert.equal(f.ui.selectedDeliveryAddress,'C address');f.reply(0,[{id:0,address:'C address'}]);
});
test('network failure preserves known default and does not invent another address',async()=>{
 const f=fixture();const pending=f.ui.loadCustomerAddresses();f.requests[0].reject(Error('offline'));await pending;
 assert.equal(f.ui.selectedDeliveryAddress,'A default');
});

test('submission barrier waits for the current address lookup before snapshotting',async()=>{
 const f=fixture();f.ui.selectedCustomer={id:4,name:'D'};f.ui.loadCustomerAddresses();
 let serialized=false;const payment=(async()=>{await f.ui.waitForDeliveryAddress();serialized=true;return f.ui.selectedDeliveryAddress;})();
 await Promise.resolve();assert.equal(serialized,false);f.reply(0,[{id:0,address:'D loaded address'}]);
 assert.equal(await payment,'D loaded address');
});
test('manual alternate choice is not overwritten by a delayed default response',async()=>{
 const f=fixture();const pending=f.ui.loadCustomerAddresses();f.ui.selectedDeliveryAddress='Manually selected alternate';
 f.ui._deliveryAddressChoiceVersion=1;f.reply(0,[{id:0,address:'A default'}]);await pending;
 assert.equal(f.ui.selectedDeliveryAddress,'Manually selected alternate');
});
test('cleared/new cart cannot receive previous customer address',async()=>{
 const f=fixture();const pending=f.ui.loadCustomerAddresses();f.ui.selectedCustomer=null;f.ui.selectedDeliveryAddress='';f.ui.customerAddresses=[];
 f.reply(0,[{id:0,address:'A default'}]);await pending;assert.equal(f.ui.selectedDeliveryAddress,'');
});
test('explicitly clearing the picker remains empty after a delayed response',async()=>{
 const f=fixture();f.ui.selectedCustomer={id:5,name:'E'};const pending=f.ui.loadCustomerAddresses();
 f.ui._deliveryAddressChoiceVersion=1;f.reply(0,[{id:0,address:'E default'}]);await pending;assert.equal(f.ui.selectedDeliveryAddress,'');
});

test('failed lookup without a known address blocks saving rather than silently omitting it',async()=>{
 const f=fixture();f.ui.selectedCustomer={id:4,name:'D'};f.ui.loadCustomerAddresses();
 const result=f.ui.waitForDeliveryAddress();f.requests[0].reject(Error('offline'));
 assert.equal(await result,false);assert.equal(f.ui.selectedDeliveryAddress,'');
});
test('a confirmed empty address book keeps delivery-without-address optional',async()=>{
 const f=fixture();f.ui.selectedCustomer={id:4,name:'D'};f.ui.loadCustomerAddresses();
 const result=f.ui.waitForDeliveryAddress();f.reply(0,[]);assert.equal(await result,true);
});

test('typed one-off address remains billable if saving the address book fails offline',async()=>{
 const f=fixture();f.ui.newAddrText='Cashier entered offline address';f.ui.newAddrLabel='Office';
 const pending=f.ui.saveNewAddress();assert.equal(f.ui.selectedDeliveryAddress,'Cashier entered offline address');
 f.requests[0].reject(Error('offline'));await pending;
 assert.equal(f.ui.selectedDeliveryAddress,'Cashier entered offline address');
 assert.equal(await f.ui.waitForDeliveryAddress(),true);
});
test('confirmed address-book save replaces its temporary one-off without duplicate options',async()=>{
 const f=fixture();f.ui.newAddrText='Saved office';f.ui.newAddrLabel='Office';
 const pending=f.ui.saveNewAddress();f.requests[0].resolve({ok:true,json:async()=>({success:true,address:{id:7,address:'Saved office'}})});await pending;
 assert.equal(f.ui.customerAddresses.filter(a=>a.address==='Saved office').length,1);
 assert.equal(f.ui.customerAddresses.find(a=>a.address==='Saved office').id,7);
});

test('delivery portion on a Dine In bill accepts and awaits the same customer address response',async()=>{
 const f=fixture();f.ui.orderType='dine_in';f.ui.cart=[{fulfillment:'delivery'}];f.ui.selectedCustomer={id:22,name:'Mixed guest'};
 f.ui.loadCustomerAddresses();const wait=f.ui.waitForDeliveryAddress();f.reply(0,[{id:0,address:'Mixed destination'}]);
 assert.equal(await wait,true);assert.equal(f.ui.selectedDeliveryAddress,'Mixed destination');
});

test('confirmed save survives the older address-book load and a double click sends one POST', async () => {
 const f = fixture();
 const lookup = f.ui.loadCustomerAddresses();
 f.ui.newAddrText = 'Saved office';
 const save = f.ui.saveNewAddress();
 await f.ui.saveNewAddress();
 assert.equal(f.requests.length, 2);
 f.requests[1].resolve({ok: true, json: async () => ({success: true, address: {id: 7, address: 'Saved office'}})});
 f.reply(0, [{id: 0, address: 'A default'}]);
 await Promise.all([lookup, save]);
 assert.equal(f.ui.selectedDeliveryAddress, 'Saved office');
 assert.equal(f.ui.customerAddresses.find(row => row.address === 'Saved office').id, 7);
});

test('failed address-book save can be retried without duplicating the bill address', async () => {
 const f = fixture();
 f.ui.newAddrText = 'Office';
 const first = f.ui.saveNewAddress();
 f.requests[0].resolve({ok: false, json: async () => ({message: 'Try again'})});
 await first;
 assert.equal(f.ui.addressSaveError, 'Try again');
 const retry = f.ui.saveNewAddress();
 f.requests[1].resolve({ok: true, json: async () => ({success: true, address: {id: 7, address: 'Office'}})});
 await retry;
 assert.equal(f.ui.customerAddresses.filter(row => row.address === 'Office').length, 1);
 assert.equal(f.ui.addressSaveError, '');
});

// A phone match reuses the profile. A typed destination belongs to this sale.
function checkoutAddressFixture(panel, action, typed, existing) {
    const read = path => fs.readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
    const html = read('resources/views/' + panel + '/universal.blade.php');
    const phone = '03000000001';
    const profile = { id: 42, name: 'Guest', phone, address: existing ? 'Saved lane' : typed.trim() };
    const posts = [];
    const fetch = async (_url, options = {}) => {
        if (options.method === 'POST') {
            const body = JSON.parse(options.body);
            posts.push(body);
            // Stop the simulated hold after capturing its real outgoing payload.
            if (body.items || body.cart_data) return { ok: false, json: async () => ({ success: false }) };
            return { ok: true, json: async () => ({ success: true, existing, customer: { ...profile } }) };
        }
        // Deliberately let the saved address book arrive after customer selection.
        await new Promise(resolve => setImmediate(resolve));
        return { ok: true, json: async () => ({ addresses: [{ id: 0, address: profile.address }] }) };
    };
    const context = vm.createContext({ fetch, confirm: approveCustomerSwitch, window: { TXT: {}, confirm: approveCustomerSwitch }, console, AbortController, setTimeout, clearTimeout,
        document: {getElementById: () => ({dataset: {confirmOrder: 'Use this address?'}})} });
    vm.runInContext(phoneScript, context);
    const ui = {
        cart: [{ quantity: 1 }], orderType: 'delivery', selectedCustomer: null,
        selectedDeliveryAddress: '', customerAddresses: [], pendingAddrRestore: null,
        allCustomers: existing ? [{ ...profile }] : [], customerPhoneQuery: phone,
        showNewCustomerInline: action === 'saveNewCustomer', showQuickAdd: action === 'addQuickCustomer',
        showCustomerPicker: action === 'addQuickCustomer', newCustomerPhone: phone, quickCustomerPhone: phone,
        newCustomerName: 'Guest', quickCustomerName: 'Guest', newCustomerAddress: typed, quickCustomerAddress: typed,
        fetchWithTimeout: fetch, _fetchWithTimeout: fetch, showToast() {}, $nextTick() {},
        holdBlockedByManual: () => false, hasManualItems: () => false, hasDealItems: () => false,
        // Let holdOrder allocate its key after customer selection, as in a fresh sale.
        holdAttemptUuid: null, _newOfflineUuid: () => 'synthetic', hasMixedService: () => false,
    };
    // Exercise the actual FBR customer watcher, including its address reset.
    let watch = '';
    if (panel === 'fbr-pos') {
        const start = html.indexOf("this.$watch('selectedCustomer',");
        assert.ok(start >= 0);
        watch = html.slice(start, html.indexOf('\n            });', start) + 16);
        ui.$watch = (key, callback) => {
            let value = ui[key];
            Object.defineProperty(ui, key, {
                get: () => value,
                set(next) { const old = value; value = next; queueMicrotask(() => callback(next, old)); },
            });
        };
    }
    // Include the real helper methods called by each panel's checkout code.
    const names = [action, 'loadCustomerAddresses', 'confirmTypedDeliveryAddress', 'holdOrder', 'saveNewAddress'];
    if (panel === 'pos') names.push('_counterAdmission', 'hasDeliveryPortion', 'waitForDeliveryAddress', '_selectQuickCustomer');
    for (const name of names) {
        const start = html.search(new RegExp('^        (?:async )?' + name + '\\(', 'm'));
        assert.ok(start >= 0, name);
        const code = html.slice(start, html.indexOf('\n        },', start) + 11).replace(/\{\{[^\n]*?\}\}/g, '/fixture');
        Object.assign(ui, vm.runInContext('({' + code + '})', context));
    }
    if (watch) vm.runInContext('(function () { ' + watch + ' })', context).call(ui);
    return { ui, profile, posts, context };
}

for (const panel of ['pos', 'fbr-pos']) {
    for (const action of ['saveNewCustomer', 'addQuickCustomer']) {
        for (const [scenario, typed, existing] of [
            ['existing phone with a different destination', '  School gate  ', true],
            ['blank entry keeps the saved default', '  ', true],
            ['new customer gets the typed destination', 'New lane', false],
        ]) {
            test(panel + ' ' + action + ' — ' + scenario, async () => {
                const { ui, profile, posts } = checkoutAddressFixture(panel, action, typed, existing);
                await ui[action]();
                await new Promise(resolve => setImmediate(resolve));
                assert.equal(posts.length, 1);
                assert.equal(posts[0].address, typed.trim() || null);
                assert.equal(ui.selectedCustomer?.id, profile.id);
                assert.equal(ui.selectedDeliveryAddress, typed.trim() || profile.address);
                assert.equal(ui.selectedCustomer.address, profile.address);
                assert.ok(ui.allCustomers.every(row => row.address === profile.address));
                await ui.holdOrder();
                assert.equal(posts.length, 2);
                assert.equal((posts[1].cart_data ?? posts[1]).delivery_address, typed.trim() || profile.address);
            });
        }
        test(panel + ' ' + action + ' ignores a response for a discarded cart', async () => {
            const {ui} = checkoutAddressFixture(panel, action, 'One order only', true);
            const saving = ui[action]();
            ui.cart = [];
            await saving;
            assert.equal(ui.selectedCustomer, null);
            assert.equal(ui.selectedDeliveryAddress, '');
        });
    }
    test(panel + ' typed address needs confirmation before hold, without a profile write', async () => {
        const {ui, posts, context} = checkoutAddressFixture(panel, 'saveNewCustomer', '', true);
        await ui.saveNewCustomer();
        ui.showAddrNew = true;
        ui.newAddrText = 'New gate';
        context.window.confirm = () => false;
        await ui.holdOrder();
        assert.equal(posts.length, 1);
        assert.equal(ui.newAddrText, 'New gate');
        context.window.confirm = text => text.includes('New gate');
        await ui.holdOrder();
        assert.equal(posts.length, 2);
        assert.equal((posts[1].cart_data ?? posts[1]).delivery_address, 'New gate');
        assert.equal(ui.selectedCustomer.address, 'Saved lane');
    });
}

test('FBR address save takes effect on the bill immediately and ignores a late reply for another customer', async () => {
    const { ui, context } = checkoutAddressFixture('fbr-pos', 'saveNewCustomer', '', true);
    await ui.saveNewCustomer();
    let reply;
    context.fetch = (_url, opts) => opts.method === 'POST' ? new Promise(resolve => { reply = resolve; })
        : Promise.resolve({ ok: true, json: async () => ({addresses: []}) });
    ui.newAddrText = 'Office gate';
    const saving = ui.saveNewAddress();
    assert.equal(ui.selectedDeliveryAddress, 'Office gate');
    ui.selectedCustomer = { id: 73, address: 'Another street' };
    const saved = { id: 2, address: 'Office gate' };
    reply({ ok: true, json: async () => ({ success: true, address: saved }) });
    await saving;
    assert.equal(ui.selectedDeliveryAddress, 'Another street');
    assert.equal(ui.customerAddresses.some(row => row.address === saved.address), false);
});

test('PRA late phone lookup keeps the address confirmed for this sale', async () => {
    const { ui, profile, context } = checkoutAddressFixture('pos', 'saveNewCustomer', '', true);
    for (const name of ['callerBillFrom', 'callerNumberOf', 'selectCustomerWithStats', 'saveDeliveryContact']) {
        Object.assign(ui, vm.runInContext('({' + method(name) + '})', context));
    }
    ui.$refs = { deliveryContactEditor: { close() {} } };
    context.window.TNPosPhone.lookupCaller = async () => ({ customer: profile });
    ui.callerBillFrom({ phone: profile.phone });
    ui.deliveryContactDraft = { customer: ui.selectedCustomer, address: 'New gate' };
    ui.saveDeliveryContact();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.selectedCustomer.id, profile.id);
    assert.equal(ui.selectedDeliveryAddress, 'New gate');
    assert.equal(ui.selectedCustomer.address, 'Saved lane');
});

test('PRA paying another held order never sends the open cart destination', async () => {
    const posted = [];
    const ui = vm.runInNewContext('({' + method('_counterAdmission') + method('payHeldOrderDirect').replace(/\{\{[^\n]*?\}\}/g, '/test') + '})', {window:{}});
    Object.assign(ui, {
        heldOrders: [{id: 8, order_type: 'delivery', delivery_address: null}],
        _payUuidByOrder: {}, _onlineOkByOrder: {}, selectedDeliveryAddress: 'Unrelated customer',
        async fetchWithTimeout(url, options) {
            posted.push([url, JSON.parse(options.body)]);
            return { ok: true, json: async () => ({ success: true }) };
        },
        applyPaySuccess() { return true; },
    });
    assert.equal(await ui.payHeldOrderDirect(8, 'cash', 50, false, null, true, 'sale-key'), true);
    assert.equal(posted.length, 1);
    assert.equal(posted[0][0], '/pos/restaurant/orders/8/pay');
    assert.equal(posted[0][1].delivery_address, undefined);
    assert.equal(posted[0][1].pay_uuid, 'sale-key');
});

test('FBR failing address-book save preserves the destination as a one-off, even after a late lookup', async () => {
    const { ui, context } = checkoutAddressFixture('fbr-pos', 'saveNewCustomer', '', true);
    await ui.saveNewCustomer();
    context.fetch = async () => { throw Error('offline'); };
    ui.newAddrText = 'Guest house';
    await ui.saveNewAddress();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.selectedDeliveryAddress, 'Guest house');
    assert.equal(ui.customerAddresses.filter(row => row.address === 'Guest house').length, 1);
    assert.equal(ui.selectedCustomer.address, 'Saved lane');
    assert.equal(ui.addressSaving, false);
});
