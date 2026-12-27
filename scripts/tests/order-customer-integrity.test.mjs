import './pos-counter-contact.cases.mjs';
import './pos-customer-picker-guard.test.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const read = path => fs.readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const phone = '03340000111';
const otherPhone = '03340000222';
const customer = { id: 7, name: 'Synthetic Customer', phone };
const other = { id: 8, name: 'Synthetic Caller', phone: otherPhone };

function fixture(panel, names, extra = {}) {
    const html = read('resources/views/' + panel + '/universal.blade.php');
    const methods = names.map(name => {
        const pattern = new RegExp('^ {8}(?:async |get )?' + name + '\\(', 'm');
        const start = html.search(pattern);
        assert.ok(start >= 0, name);
        return html.slice(start, html.indexOf('\n        },', start) + 11)
            .replace(/\{\{[^\n]*?\}\}/g, '/test');
    });
    const window = { TXT: {} };
    const context = vm.createContext({ window, ...extra });
    vm.runInContext(read('public/js/pos-phone-identity.js'), context);
    return vm.runInContext('({' + methods.join('') + '})', context);
}

for (const panel of ['pos', 'fbr-pos']) {
    test(panel + ' keeps the active customer when attaching another call is declined', () => {
        const ui = fixture(panel, ['callerBillFrom', 'callerNumberOf', ...(panel === 'pos' ? ['callerVerifiedMatch'] : [])], { confirm: () => false });
        Object.assign(ui, {
            selectedCustomer: customer, orderType: 'delivery',
            guidedOrderTypes: () => ['delivery'], hasDeliveryPortion: () => true,
            selectCustomerWithStats(c) { this.selectedCustomer = c; },
            loadCustomerAddresses() {}, showToast() {},
        });
        ui.callerBillFrom({ phone: otherPhone, match: { customer_id: other.id, ...other } });
        assert.equal(ui.selectedCustomer, customer);
    });

    test(panel + ' blank search preserves identity and the explicit clear removes stale delivery data', () => {
        const ui = fixture(panel, ['onCustomerPhoneInput', 'clearCustomerInput'], {
            clearTimeout() {}, setTimeout() { assert.fail('Empty search cannot look up a customer'); },
        });
        const address = 'Synthetic home';
        Object.assign(ui, {
            selectedCustomer: customer, customerPhoneQuery: '', customerPhoneResults: [other],
            customerPhoneDropdown: true, customerAddresses: [{ address }], selectedDeliveryAddress: address,
            $refs: {}, showAddrNew: true, newAddrText: address, newAddrLabel: 'Home',
            ...(panel === 'fbr-pos' ? { pendingAddrRestore: address } : {}),
        });
        ui.onCustomerPhoneInput();
        assert.equal(ui.selectedCustomer, customer);
        assert.equal(ui.selectedDeliveryAddress, address);
        assert.equal(ui.customerPhoneDropdown, false);
        ui.clearCustomerInput();
        assert.equal(ui.selectedCustomer, null);
        assert.equal(ui.selectedDeliveryAddress, '');
        assert.equal(ui.customerAddresses.length, 0);
        assert.equal(ui.showAddrNew, false);
        assert.equal(ui.newAddrText, '');
        if (panel === 'fbr-pos') assert.equal(ui.pendingAddrRestore, null);
    });

    test(panel + ' search resolves on reactive state and rejects a late search response', async () => {
        const requests = new Map();
        const ui = fixture(panel, ['searchCustomerByPhone', 'isPhoneLike', 'phoneDigits'], {
            fetch: url => new Promise(resolve => requests.set(new URL(url, 'http://synthetic.invalid').searchParams.get('q'), resolve)),
        });
        let latestSearch;
        Object.defineProperty(ui, '_customerSearch', {
            get: () => latestSearch && new Proxy(latestSearch, {}),
            set: value => { latestSearch = value; },
        });
        ui.customerPhoneQuery = otherPhone;
        const previous = ui.searchCustomerByPhone(otherPhone);
        ui.customerPhoneQuery = phone;
        const current = ui.searchCustomerByPhone(phone);
        requests.get(phone)({ ok: true, json: async () => ({ customers: [other, customer] }) });
        await current;
        requests.get(otherPhone)({ ok: true, json: async () => ({ customers: [other] }) });
        await previous;
        assert.equal(ui.customerPhoneResults.length, 1);
        assert.equal(ui.customerPhoneResults[0], customer);
        assert.equal(ui.customerPhoneDropdown, true);
        assert.equal(ui.customerSearching, false);
    });

    test(panel + ' requires an explicit row choice for duplicate names and shared phones', async () => {
        const ui = fixture(panel, ['onCustomerPhoneEnter', 'isPhoneLike', 'phoneDigits']);
        const a = { ...customer, name: 'XYZ' };
        const b = { ...other, name: 'XYZ' };
        Object.assign(ui, {
            customerPhoneQuery: 'XYZ', customerPhoneDropdown: true,
            customerPhoneResults: [a, b], custHiIndex: 0,
            selectCustomerFromPhone(c) { this.selectedCustomer = c; },
        });
        await ui.onCustomerPhoneEnter();
        assert.equal(ui.selectedCustomer, undefined);
        ui.customerPhoneQuery = phone;
        ui.customerPhoneResults = [a, { ...b, phone }];
        await ui.onCustomerPhoneEnter();
        assert.equal(ui.selectedCustomer, undefined);
        ui.customerChoiceConfirmed = true;
        ui.custHiIndex = 1;
        await ui.onCustomerPhoneEnter();
        assert.equal(ui.selectedCustomer.id, b.id);
    });

    test(panel + ' Enter never attaches stale partial results for a full phone', async () => {
        const ui = fixture(panel, ['onCustomerPhoneEnter', 'isPhoneLike', 'phoneDigits']);
        Object.assign(ui, {
            guidedFlow: true, customerPhoneQuery: phone, customerPhoneResults: [other],
            custHiIndex: 0, $nextTick() {}, showToast() {},
            selectCustomerFromPhone(c) { this.selectedCustomer = c; },
            searchCustomerByPhone() { this.customerPhoneResults = []; },
            openInlineNewCustomer() { this.opened = true; },
        });
        await ui.onCustomerPhoneEnter();
        assert.equal(ui.selectedCustomer, undefined);
        assert.equal(ui.opened, true);
    });
}

test('FBR Caller ID uses the incoming number when lookup supplies a different number', () => {
    const ui = fixture('fbr-pos', ['callerNumberOf']);
    assert.equal(ui.callerNumberOf({ phone, match: { customer_id: other.id, phone: otherPhone } }), phone);
});

test('PRA order type never substitutes an alternate delivery number for the selected identity', () => {
    const ui = fixture('pos', ['orderCustomerPhone']);
    Object.assign(ui, {
        selectedCustomer: { ...customer, deliveryOrderPhone: otherPhone },
        hasDeliveryPortion: () => true,
    });
    assert.equal(ui.orderCustomerPhone, phone);
});


test('PRA offline customer sync promotes only its own placeholder and preserves saved IDs', () => {
    const ui = fixture('pos', ['_adoptSyncedCustomer']);
    const first = { ...customer, id: 7 };
    const shared = { ...customer, id: 9 };
    const pending = { ...customer, id: null, _offlineCustomerUuid: 'queued-1' };
    const anotherPending = { ...pending, _offlineCustomerUuid: 'queued-2' };
    Object.assign(ui, {
        allCustomers: [first, shared, pending, anotherPending],
        selectedCustomer: { ...pending },
    });
    ui._adoptSyncedCustomer('queued-1', { id: 11, name: 'Server profile' });
    assert.deepEqual([first.id, shared.id, pending.id, anotherPending.id], [7, 9, 11, null]);
    assert.equal(ui.selectedCustomer.id, 11);
    assert.equal(ui.selectedCustomer.name, customer.name);
    assert.equal(ui.selectedCustomer.phone, phone);
});
