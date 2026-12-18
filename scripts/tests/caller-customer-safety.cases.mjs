import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const read = path => fs.readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const phoneScript = read('public/js/pos-phone-identity.js');
const saved = { id: 12, name: 'Test One', phone: '03000000001', address: 'Old lane' };
const incoming = { id: 16, name: 'Test Two', phone: '+92 300 0000002', address: 'New lane' };
const ring = { phone: '03000000002', name: 'Test Two' };
const success = customer => ({ ok: true, json: async () => ({ success: true, customer }) });

function fixture(html, accept = true, reply = () => success(incoming)) {
    const prompts = [], posts = [];
    const window = { TXT: {
        replace_order_customer: 'Replace?', customer_phone_ambiguous: 'Choose in search',
        receipt_customer: 'Customer', inactive_word: 'Inactive', customer_contact_changed: 'Changed',
    } };
    const context = vm.createContext({
        window,
        confirm(msg) { prompts.push(msg); return accept; },
        async fetch(url, options) { posts.push(JSON.parse(options.body)); return reply(); },
    });
    vm.runInContext(phoneScript, context);
    const code = [
        'callerCanAttach', 'callerCustomerNotice', 'callerBillFrom', 'callerVerifiedMatch', 'callerNumberOf',
        'callerSaveCustomer', 'saveNewCustomer', 'cancelInlineNewCustomer', 'callerDialBack', 'callerRepeatOrder',
    ].map(name => {
        const start = html.search(new RegExp('^ {8}(?:async )?' + name + '\\(', 'm'));
        assert.notEqual(start, -1, name);
        return html.slice(start, html.indexOf('\n        },', start) + 11).replace(/\{\{[^\n]*?\}\}/g, '/test');
    });
    const ui = vm.runInContext('({' + code.join('') + '})', context);
    Object.assign(ui, {
        selectedCustomer: { ...saved }, cart: [{ id: 3, quantity: 1 }], selectedDeliveryAddress: saved.address,
        showNewCustomerInline: false, callerLog: [], hasDeliveryPortion: () => true, guidedOrderTypes: () => [],
        loadCustomerAddresses() { this.selectedDeliveryAddress = this.selectedCustomer.address; },
        selectCustomerWithStats(row) { this.selectedCustomer = row; },
        showToast() {}, dismissCallerPopup() {}, $nextTick() {}, applyCallerPending() {},
    });
    return { ui, prompts, posts };
}

for (const panel of ['pos', 'fbr-pos']) {
    const html = read('resources/views/' + panel + '/universal.blade.php');

    test(panel + ' gates the new-customer label, save and bill in both call views', () => {
        for (const key of ['caller_new_customer', 'caller_save_customer', 'caller_make_bill']) {
            const row = html.split('\n').find(line => line.includes("__('pos." + key + "')") && line.includes('callerPopup'));
            assert.match(row, /callerCanAttach\(callerPopup\)/);
        }
        assert.match(html, /x-show="callerCanAttach\(ev\)"[^>]*callerBillFrom\(ev\)/);
        assert.match(html, /x-text="callerCustomerNotice\(ev\)"/);
        assert.match(html, /x-text="callerCustomerNotice\(callerPopup\)"/);
    });

    for (const flag of ['ambiguous', 'inactive']) {
        test(panel + ' ' + flag + ' caller can be called back without attaching an identity or repeating an order', async () => {
            const { ui, posts, prompts } = fixture(html, true, () => ({ json: async () => ({ ok: true, sent: true }) }));
            const ev = { ...ring, [flag]: true, match: { ...incoming, customer_id: incoming.id } };
            assert.equal(ui.callerCustomerNotice(ev), flag === 'ambiguous' ? 'Choose in search' : 'Customer · Inactive');
            assert.equal(ui.callerCanAttach(ev), false);
            assert.equal(ui.callerVerifiedMatch(ev), null);
            assert.equal(ui.callerBillFrom(ev), false);
            ui.callerSaveCustomer(ev);
            ui.callerRepeatOrder(ev);
            assert.equal(ui.showNewCustomerInline, false);
            ui.callerDialBack(ev, { attach: true });
            await new Promise(setImmediate);
            assert.deepEqual(posts.map(p => p.phone), [ring.phone]);
            assert.equal(ui.callerDialBusy, false);
            assert.deepEqual(prompts, []);
            assert.deepEqual(ui.selectedCustomer, saved);
            assert.equal(ui.selectedDeliveryAddress, saved.address);
        });
    }

    test(panel + ' declined Save & Select leaves the cart, contact and address intact without posting', async () => {
        const { ui, prompts, posts } = fixture(html, false);
        const cart = ui.cart;
        ui.callerSaveCustomer(ring);
        assert.deepEqual(prompts, []);
        await ui.saveNewCustomer();
        assert.deepEqual(prompts, ['Replace?']);
        assert.equal(posts.length, 0);
        assert.equal(ui.cart, cart);
        assert.deepEqual(ui.selectedCustomer, saved);
        assert.equal(ui.selectedDeliveryAddress, saved.address);
    });

    test(panel + ' accepted caller replacement prompts once and saving the same number needs no prompt', async () => {
        for (const initial of [saved, null, { phone: '00923000000002', id: null }]) {
            const { ui, prompts, posts } = fixture(html);
            ui.selectedCustomer = initial;
            ui.callerSaveCustomer(ring);
            await ui.saveNewCustomer();
            assert.equal(posts.length, 1);
            assert.deepEqual(prompts, initial === saved ? ['Replace?'] : []);
            assert.equal(ui.selectedCustomer.id, incoming.id);
            assert.equal(ui.showNewCustomerInline, false);
        }
    });

    test(panel + ' never applies a caller save after switching carts, editing the contact, or closing the form', async () => {
        for (const change of [ui => { ui.cart = []; }, ui => { ui.selectedCustomer.phone = '03000000003'; },
            ui => { ui.cancelInlineNewCustomer(); }]) {
            let finish;
            const { ui } = fixture(html, true, () => new Promise(resolve => { finish = resolve; }));
            const selected = ui.selectedCustomer;
            ui.callerSaveCustomer(ring);
            const pending = ui.saveNewCustomer();
            change(ui);
            finish(success(incoming));
            await pending;
            assert.equal(ui.selectedCustomer, selected);
            assert.equal(ui.savingCustomer, false);
        }
    });

    test(panel + ' refuses a stale form before POST and a mismatched or inactive save result', async () => {
        const { ui, posts } = fixture(html);
        ui.callerSaveCustomer(ring);
        ui.cart = [];
        await ui.saveNewCustomer();
        assert.equal(posts.length, 0);
        for (const row of [{ ...incoming, phone: '03000000005' }, { ...incoming, is_active: false }]) {
            const { ui } = fixture(html, true, () => success(row));
            ui.callerSaveCustomer(ring);
            await ui.saveNewCustomer();
            assert.deepEqual(ui.selectedCustomer, saved);
        }
    });

    test(panel + ' refuses another saved identity on the same phone', () => {
        const { ui } = fixture(html);
        const ev = { phone: saved.phone, match: { ...saved, customer_id: 999 } };
        assert.equal(ui.callerBillFrom(ev), false);
        assert.deepEqual(ui.selectedCustomer, saved);
    });
}
