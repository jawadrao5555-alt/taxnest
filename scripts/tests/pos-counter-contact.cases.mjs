import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const read = path => fs.readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const sale = read('resources/views/pos/universal.blade.php');
const identity = read('public/js/pos-phone-identity.js');
const original = { id: 7, name: 'Synthetic customer', phone: '03000000059' };
const corrected = { ...original, id: 8, phone: '03000000058' };
const rejected = status => ({
    ok: false, status,
    json: async () => ({ success: false, message: 'Check the selected customer.',
        errors: { customer_phone: ['The selected customer changed.'] } }),
});

function extractMethods(template, methods) {
    return methods.map(name => {
        const start = template.search(new RegExp('^        (?:async |get )?' + name + '\\(', 'm'));
        const end = template.indexOf('\n        },', start);
        assert.ok(start >= 0 && end > start, name);
        return template.slice(start, end + 11).replace(/\{\{[^\n]*?\}\}/g, '/fixture');
    }).join('\n');
}

// Execute the real draft, hold and phone-selection methods. Only the desktop
// bridge, network, clock-independent UI events and confirmation are simulated.
function counter(fetch) {
    const methods = ['_saveCounterDraft', '_retireCounterDraft', 'recoverCounterDraft',
        'orderCustomerName', 'orderCustomerPhone', 'holdOrder', 'selectCustomerFromPhone',
        'cartEditFingerprint', 'recalledCartDirty', 'incomingBillContact', 'incomingContactDirty', 'canSaveRecalledEdits'];
    const source = extractMethods(sale, methods);
    const window = { TXT: {}, confirm: () => true, nestposDesktop: { localCore: { draft() {} } } };
    const requests = [];
    const context = vm.createContext({ window, fetch: (url, options) => {
        requests.push(JSON.parse(options.body));
        return fetch();
    } });
    vm.runInContext(identity, context);
    const ui = vm.runInContext('({' + source + '})', context);
    let draft, serial = 0;
    Object.assign(ui, {
        counterReady: true, isRestaurantMode: true, offlineAllowed: true, praEnabled: true,
        bizToday: '2026-01-01', orderType: 'delivery', submitting: false,
        selectedCustomer: { ...original }, selectedDeliveryAddress: 'First gate',
        cart: [{ item_type: 'product', item_id: 42, quantity: 2, unit_price: 75 }],
        allProducts: [{ id: 42, name: 'Test item', price: 75 }],
        _newOfflineUuid: () => 'fixture-' + (++serial),
        async _draftRequest(op, id, data) {
            if (op === 'save') draft = { ...data, id, day: this.bizToday, reporting: true };
            if (op === 'clear') draft = null;
            return { ok: true, data: draft };
        },
        hasDeliveryPortion() { return this.orderType === 'delivery'; },
        hasMixedService: () => false, holdBlockedByManual: () => false, hasDealItems: () => false,
        waitForDeliveryAddress: async () => true, _counterDeliveryHold: () => true,
        _counterAdmission: async () => null, _localCoreHold: async () => null,
        loadCustomerAddresses() {}, showToast() {}, $nextTick() {},
    });
    const locked = () => !!window.TNPosPhone.contactLocked(ui);
    const select = () => { ui.customerPhoneQuery = corrected.phone; ui.selectCustomerFromPhone(corrected); };
    return { ui, locked, select, requests };
}

test('PRA an unsent delivery draft and its retirement do not lock customer correction', async () => {
    const { ui, locked, select } = counter();
    await ui._saveCounterDraft();
    const reserved = ui.holdAttemptUuid;
    assert.ok(reserved);
    assert.equal(ui._draftId, reserved);
    assert.equal(locked(), false);
    select();
    assert.equal(ui.orderCustomerPhone, corrected.phone);
    const saved = await ui._saveCounterDraft();
    assert.equal(saved.data.contact.id, corrected.id);
    assert.equal(saved.data.id, reserved);
    assert.equal(await ui._retireCounterDraft(), true);
    assert.equal(ui._draftId, null);
    assert.equal(ui.holdAttemptUuid, reserved);
    assert.equal(locked(), false);
});

test('PRA recovered unsent draft keeps the reserved key and can switch customer', async () => {
    const { ui, locked, select } = counter();
    await ui._saveCounterDraft();
    const id = ui._draftId;
    Object.assign(ui, { counterDraftInfo: { id }, cart: [], selectedCustomer: null,
        selectedDeliveryAddress: '', _draftId: null, holdAttemptUuid: null, _editableHoldKey: null });
    await ui.recoverCounterDraft();
    assert.equal(ui.holdAttemptUuid, id);
    assert.equal(ui.selectedDeliveryAddress, 'First gate');
    assert.equal(ui.orderCustomerPhone, original.phone);
    assert.equal(locked(), false);
    select();
    assert.equal(ui.selectedCustomer.id, corrected.id);
    assert.equal(ui.cart[0].quantity, 2);
});

test('PRA Hold locks during submission and permits correction after the first validation rejection', async () => {
    let send;
    const response = new Promise(resolve => { send = resolve; });
    const { ui, locked, select, requests } = counter(() => response);
    await ui._saveCounterDraft();
    const reserved = ui.holdAttemptUuid;
    const pending = ui.holdOrder();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests.length, 1);
    assert.equal(requests[0].hold_uuid, reserved);
    assert.equal(requests[0].customer_phone, original.phone);
    assert.equal(ui.submitting, true);
    assert.equal(locked(), true);
    select();
    assert.equal(ui.orderCustomerPhone, original.phone);
    send(rejected(422));
    await pending;
    assert.equal(ui.submitting, false);
    assert.equal(locked(), false);
    select();
    assert.equal(ui.orderCustomerPhone, corrected.phone);
    assert.equal(ui.cart.length, 1);
});

test('PRA online Hold without a draft also permits a corrected retry after a 422', async () => {
    const { ui, locked, select, requests } = counter(() => rejected(422));
    ui.counterReady = false;
    await ui.holdOrder();
    assert.equal(locked(), false);
    select();
    ui.lastHoldTime = 0;
    await ui.holdOrder();
    assert.deepEqual(requests.map(row => [row.customer_id, row.customer_phone]), [
        [original.id, original.phone], [corrected.id, corrected.phone],
    ]);
});

for (const issue of ['timeout', 'HTTP 500']) {
    test('PRA ' + issue + ' keeps Hold contact locked through autosave and rejected retry', async () => {
        let attempt = 0;
        const { ui, locked, select, requests } = counter(async () => {
            if (++attempt > 1) return rejected(422);
            if (issue === 'timeout') throw new Error('Response lost');
            return rejected(500);
        });
        await ui._saveCounterDraft();
        const key = ui.holdAttemptUuid;
        await ui.holdOrder();
        assert.equal(ui.submitting, false);
        assert.equal(locked(), true);
        await ui._saveCounterDraft();
        assert.equal(locked(), true, 'autosave must not turn an attempted Hold into an unsent draft');
        ui.lastHoldTime = 0;
        await ui.holdOrder();
        assert.deepEqual(requests.map(row => row.hold_uuid), [key, key]);
        assert.equal(locked(), true, 'a later validation error cannot resolve an earlier lost response');
        select();
        assert.equal(ui.orderCustomerPhone, original.phone);
        assert.equal(ui.selectedDeliveryAddress, 'First gate');
    });
}

test('PRA permission to edit is scoped to each attempt and never overrides in-flight work', () => {
    const { ui, locked } = counter();
    Object.assign(ui, { holdAttemptUuid: 'h1', _editableHoldKey: 'h1', payAttemptUuid: 'p1', _editablePayKey: 'p1' });
    assert.equal(locked(), false);
    ui.submitting = true;
    assert.equal(locked(), true);
    ui.submitting = false;
    ui.payAttemptUuid = 'p2';
    assert.equal(locked(), true);
    ui.payAttemptUuid = 'p1';
    ui.holdAttemptUuid = 'h2';
    assert.equal(locked(), true);
});

for (const panel of ['pos', 'fbr-pos']) {
    test(panel + ' direct customer clear leaves contact, destination and charges intact while locked', () => {
        const names = ['clearCustomerInput'];
        if (panel === 'pos') names.push('clearAttachedCustomer');
        const methods = extractMethods(read('resources/views/' + panel + '/universal.blade.php'), names);
        const context = vm.createContext({ window: { TXT: {} } });
        vm.runInContext(identity, context);
        const ui = vm.runInContext('({' + methods + '})', context);
        const locks = [{ submitting: true }];
        if (panel === 'pos') locks.push({ holdAttemptUuid: 'pending-hold' }, { payAttemptUuid: 'pending-sale' });
        for (const lock of locks) {
            Object.assign(ui, {
                submitting: false, holdAttemptUuid: null, payAttemptUuid: null, ...lock,
                selectedCustomer: original, customerPhoneQuery: original.phone, customerNtn: 'Test NTN',
                selectedDeliveryAddress: 'Order destination', $refs: {}, showToast() {},
                removeDeliveryCharge() { assert.fail('direct clear must not remove the delivery fee'); },
            });
            for (const method of names) {
                ui[method]();
                assert.equal(ui.selectedCustomer, original);
                assert.equal(ui.customerPhoneQuery, original.phone);
                assert.equal(ui.customerNtn, 'Test NTN');
                assert.equal(ui.selectedDeliveryAddress, 'Order destination');
            }
        }
        Object.assign(ui, { submitting: false, holdAttemptUuid: null, payAttemptUuid: null });
        ui.clearCustomerInput();
        assert.equal(ui.selectedCustomer, null);
        assert.equal(ui.selectedDeliveryAddress, '');
    });
}

test('PRA switching tables detects a contact-only change on a recalled cashier Hold', () => {
    const { ui } = counter();
    ui.recalledOrderId = 21;
    ui._recallCartBaseline = ui.cartEditFingerprint();
    assert.equal(ui.recalledCartDirty(), false);
    ui.customerStats = { total_orders: 6 };
    ui.customerAddresses = [{ address: 'Another saved address' }];
    assert.equal(ui.recalledCartDirty(), false, 'background enrichment is not an edit');
    for (const [key, value] of [['id', 8], ['phone', corrected.phone], ['name', 'Changed name']]) {
        ui.selectedCustomer = { ...original, [key]: value };
        assert.equal(ui.recalledCartDirty(), true, 'dirty on changed ' + key);
    }
    ui.selectedCustomer = { ...original };
    assert.equal(ui.recalledCartDirty(), false);
    ui.selectedDeliveryAddress = 'Second gate';
    assert.equal(ui.recalledCartDirty(), true);
    ui.selectedDeliveryAddress = 'First gate';
    assert.equal(ui.recalledCartDirty(), false);
    ui.selectedCustomer = null;
    assert.equal(ui.recalledCartDirty(), true);
});

test('PRA an incoming waiter item edit does not treat a billing contact as an item change', () => {
    const { ui } = counter();
    ui.incomingOrderId = 32;
    ui._incomingContactBaseline = ui.incomingBillContact;
    assert.equal(ui.incomingContactDirty, false);
    assert.equal(ui.canSaveRecalledEdits(), true);
    ui._recallCartBaseline = ui.cartEditFingerprint();
    ui.selectedCustomer = corrected;
    ui.selectedDeliveryAddress = 'Billing destination';
    assert.equal(ui.incomingContactDirty, true);
    assert.equal(ui.canSaveRecalledEdits(), false, 'saving items alone would discard the contact');
    assert.equal(ui.recalledCartDirty(), false);
    ui.cart[0].quantity++;
    assert.equal(ui.recalledCartDirty(), true);
});
