import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const read = path => fs.readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const phoneScript = read('public/js/pos-phone-identity.js');
const first = { id: 11, name: 'Test customer', phone: '03000000059', address: 'First lane' };
const other = { id: 12, name: first.name, phone: '03000000058', address: 'Other lane' };
const stats = { total_orders: 25, total_spent: 500, is_frequent: true };
const match = { found: true, customer: other, stats: { total_orders: 3, total_spent: 80, is_frequent: false } };
const response = data => ({ ok: true, json: async () => data });

function pickerMethods(panel) {
    const source = read('resources/views/' + panel + '/universal.blade.php');
    const methods = [
        'phoneDigits', 'isPhoneLike', 'filteredCustomers', 'onCustomerPhoneSearch',
        'lookupCustomerByPhone', 'pickerServerSearch', 'selectLookedUpCustomer',
        'selectCustomerWithStats', 'selectCustomerFromPhone', 'loadCustomerAddresses',
        'addQuickCustomer', 'cancelQuickAdd',
    ];
    if (panel === 'pos') methods.push('_selectQuickCustomer', 'callerBillFrom', 'callerNumberOf');
    return methods.map(name => {
        const start = source.search(new RegExp('^        (?:async |get )?' + name + '\\(', 'm'));
        assert.ok(start >= 0, name);
        const body = source.slice(start).match(/^[^\n]+?},\s*$|^[\s\S]*?\n        },/m);
        return body[0].replace(/\{\{[^\n]*?\}\}/g, '/fixture');
    }).join('\n');
}

function fixture(code, { approve = true, fetch = async () => response(match), deliveryPanel } = {}) {
    const prompts = [];
    const confirm = text => { prompts.push(text); return typeof approve === 'function' ? approve(text) : approve; };
    // Hold the debounce until the cashier has had a chance to select an old result.
    const timers = new Set();
    const document = { getElementById: () => null };
    const context = vm.createContext({
        window: { TXT: { replace_order_customer: 'Replace customer?' }, confirm, document }, confirm, fetch, document,
        setTimeout(fn) { timers.add(fn); return fn; },
        clearTimeout(fn) { timers.delete(fn); },
    });
    vm.runInContext(phoneScript, context);
    const ui = vm.runInContext('({' + code + '})', context);
    Object.assign(ui, {
        orderType: 'delivery', cart: [{ item_id: 3, quantity: 1 }], selectedCustomer: first,
        customerStats: stats, selectedDeliveryAddress: 'Original gate', customerAddresses: [],
        customerPhoneQuery: first.phone, customerSearch: '', showCustomerPicker: true,
        customersBakedPartial: true, allCustomers: [first], customerLookupResult: null, pickerRevision: 0,
        pickerServerResults: null, showQuickAdd: false, quickCustomerName: '',
        quickCustomerPhone: '', quickCustomerAddress: '', fetchWithTimeout: fetch,
        showToast() {}, hasDeliveryPortion: () => true, _fetchWithTimeout: fetch, $refs: {}, $nextTick() {},
    });
    // Other tests control their own fetch sequence. Address cases use the actual
    // loader and FBR's deferred watcher so they include a late address-book reply.
    if (!deliveryPanel) ui.loadCustomerAddresses = () => {};
    if (deliveryPanel === 'fbr-pos') {
        const html = read('resources/views/fbr-pos/universal.blade.php');
        const start = html.indexOf("this.$watch('selectedCustomer',");
        assert.ok(start >= 0);
        const watch = html.slice(start, html.indexOf('\n            });', start) + 16);
        ui._addressOwner = ui.selectedCustomer;
        ui.$watch = (key, callback) => {
            let value = ui[key];
            Object.defineProperty(ui, key, {
                get: () => value,
                set(next) {
                    const previous = value;
                    value = next;
                    if (previous !== next) queueMicrotask(() => callback(next, previous));
                },
            });
        };
        vm.runInContext('(function () { ' + watch + ' })', context).call(ui);
    }
    function quickAdd(name = 'New entry') {
        Object.assign(ui, { showQuickAdd: true, quickCustomerName: name,
            quickCustomerPhone: other.phone, quickCustomerAddress: 'Order gate' });
        return ui.addQuickCustomer();
    }
    const flushSearch = () => Promise.all(Array.from(timers, callback => callback()));
    return { ui, prompts, quickAdd, flushSearch };
}

function unchanged(ui) {
    assert.equal(ui.selectedCustomer, first);
    assert.equal(ui.selectedDeliveryAddress, 'Original gate');
    assert.equal(ui.customerStats, stats);
    assert.deepEqual(ui.cart, [{ item_id: 3, quantity: 1 }]);
}

for (const panel of ['pos', 'fbr-pos']) {
    const code = pickerMethods(panel);

    test(panel + ' changing one digit clears both old matches before the next search', async () => {
        const { ui, flushSearch } = fixture(code, {
            fetch: async url => {
                const customer = url.endsWith(first.phone) ? first : other;
                return response(url.includes('customer-search') ? { customers: [customer] }
                    : { found: true, customer, stats: customer === first ? stats : match.stats });
            },
        });
        ui.customerSearch = first.phone;
        ui.onCustomerPhoneSearch();
        await flushSearch();
        assert.equal(ui.customerLookupResult.customer.id, first.id);
        assert.equal(ui.filteredCustomers[0].id, first.id);
        ui.customerSearch = other.phone;
        ui.onCustomerPhoneSearch();
        assert.equal(ui.customerLookupResult?.found ?? false, false);
        assert.equal(ui.filteredCustomers.length, 0);
        await flushSearch();
        assert.equal(ui.customerLookupResult.customer.id, other.id);
        assert.equal(ui.filteredCustomers[0].id, other.id);
        unchanged(ui);
    });

    test(panel + ' stale exact result cannot be selected after a one-digit correction', async () => {
        const { ui, prompts } = fixture(code);
        ui.customerSearch = other.phone;
        await ui.lookupCustomerByPhone(other.phone);
        assert.equal(ui.customerLookupResult.customer.id, other.id);
        ui.customerSearch = first.phone;
        await ui.selectLookedUpCustomer();
        assert.equal(prompts.length, 0);
        unchanged(ui);
    });

    test(panel + ' an old list row cannot attach after the full phone changes', async () => {
        const { ui, prompts } = fixture(code);
        ui.customerSearch = first.phone;
        await ui.selectCustomerWithStats(other);
        assert.equal(prompts.length, 0);
        unchanged(ui);
    });

    test(panel + ' approving an equivalent international phone match attaches that profile', async () => {
        const { ui, prompts } = fixture(code);
        ui.customerSearch = '+92 300 0000058';
        await ui.lookupCustomerByPhone(ui.customerSearch);
        await ui.selectLookedUpCustomer();
        assert.equal(prompts.length, 1);
        assert.equal(ui.selectedCustomer.id, other.id);
        assert.equal(ui.customerStats.total_orders, match.stats.total_orders);
        assert.equal(ui.showCustomerPicker, false);
    });

    for (const path of ['exact match', 'list row', 'inline phone']) {
        test(panel + ' reselecting the active profile via ' + path + ' preserves the confirmed order address', async () => {
            const { ui, prompts } = fixture(code, {
                deliveryPanel: panel, approve: false,
                fetch: async url => url.includes('customer-addresses')
                    ? response({ addresses: [{ id: 0, address: first.address }] })
                    : response({ found: true, customer: { ...first }, stats }),
            });
            ui.customerSearch = first.phone;
            if (path === 'exact match') {
                await ui.lookupCustomerByPhone(first.phone);
                await ui.selectLookedUpCustomer();
            } else if (path === 'list row') {
                await ui.selectCustomerWithStats({ ...first });
            } else {
                ui.showCustomerPicker = false;
                ui.customerPhoneDropdown = true;
                ui.selectCustomerFromPhone({ ...first });
                assert.equal(ui.customerPhoneDropdown, false);
            }
            await new Promise(setImmediate);
            assert.equal(prompts.length, 0);
            assert.equal(ui.selectedCustomer.id, first.id);
            assert.equal(ui.selectedCustomer.address, 'First lane');
            assert.equal(ui.selectedDeliveryAddress, 'Original gate');
            assert.equal(ui.showCustomerPicker, false);
        });
    }

    test(panel + ' an unresolved hold or payment keeps the original contact without creating a customer', async () => {
        for (const key of ['holdAttemptUuid', 'payAttemptUuid']) {
            let requests = 0;
            const { ui, prompts, quickAdd } = fixture(code, {
                fetch: async () => { requests++; return response({ success: true, customer: other }); },
            });
            ui[key] = 'pending-attempt';
            await quickAdd();
            assert.equal(requests, 0);
            assert.equal(prompts.length, 0);
            unchanged(ui);
        }
    });

    for (const action of ['exact match', 'list row', 'existing Quick Add']) {
        test(panel + ' declining a different ' + action + ' preserves the order and address', async () => {
            const { ui, prompts, quickAdd } = fixture(code, {
                approve: false,
                fetch: async (url, options) => response(options?.method === 'POST'
                    ? { success: true, existing: true, customer: other } : match),
            });
            ui.customerSearch = other.phone;
            ui.pickerServerResults = [other];
            if (action === 'exact match') {
                await ui.lookupCustomerByPhone(other.phone);
                await ui.selectLookedUpCustomer();
            } else if (action === 'list row') {
                await ui.selectCustomerWithStats(other);
            } else {
                await quickAdd();
            }
            assert.equal(prompts.length, 1);
            unchanged(ui);
        });
    }

    test(panel + ' closing the picker while Quick Add is pending keeps the original order', async () => {
        let reply;
        const { ui, quickAdd } = fixture(code, {
            fetch: () => new Promise(resolve => { reply = resolve; }),
        });
        const saving = quickAdd();
        ui.showCustomerPicker = false;
        reply(response({ success: true, customer: other }));
        await saving;
        unchanged(ui);
    });

    test(panel + ' cancelling then reopening Quick Add with identical values rejects the old response', async () => {
        let reply;
        const { ui, quickAdd } = fixture(code, {
            fetch: () => new Promise(resolve => { reply = resolve; }),
        });
        const saving = quickAdd();
        ui.cancelQuickAdd();
        assert.equal(ui.showQuickAdd, false);
        Object.assign(ui, { showQuickAdd: true, quickCustomerName: 'New entry',
            quickCustomerPhone: other.phone, quickCustomerAddress: 'Order gate' });
        reply(response({ success: true, customer: other }));
        await saving;
        unchanged(ui);
    });

    test(panel + ' declining the different saved name after agreeing to switch keeps the original order', async () => {
        const { ui, prompts, quickAdd } = fixture(code, {
            approve: () => prompts.length === 1,
            fetch: async () => response({ success: true, existing: true, customer: other }),
        });
        await quickAdd('A different typed name');
        assert.equal(prompts.length, 2);
        unchanged(ui);
    });

    test(panel + ' delayed Quick Add stats cannot overwrite a subsequent selection', async () => {
        let reply;
        const { ui, quickAdd } = fixture(code, {
            fetch: (url, options) => options?.method === 'POST'
                ? Promise.resolve(response({ success: true, existing: true, customer: other }))
                : new Promise(resolve => { reply = resolve; }),
        });
        await quickAdd(other.name);
        assert.equal(ui.selectedCustomer.id, other.id);
        assert.equal(ui.customerStats, null);
        ui.selectedCustomer = first;
        ui.customerStats = stats;
        reply(response(match));
        await new Promise(setImmediate);
        assert.equal(ui.customerStats, stats);
    });

    for (const existing of [true, false]) {
        test(panel + ' Quick Add clears previous VIP stats for ' + (existing ? 'an existing' : 'a new') + ' profile', async () => {
            const expectedStats = existing ? match.stats : { total_orders: 0, total_spent: 0, is_frequent: false };
            const { ui, quickAdd } = fixture(code, {
                fetch: async (url, options) => response(options?.method === 'POST'
                    ? { success: true, existing, customer: other } : { ...match, stats: expectedStats }),
            });
            if (existing) ui.allCustomers.push(other);
            await quickAdd(existing ? 'A different typed name' : other.name);
            assert.equal(ui.selectedCustomer.id, other.id);
            assert.equal(ui.selectedCustomer.name, other.name);
            assert.equal(ui.selectedDeliveryAddress, 'Order gate');
            assert.equal(ui.allCustomers.length, 2);
            await new Promise(setImmediate);
            assert.deepEqual(ui.customerStats, expectedStats);
        });
    }

    test(panel + ' preserves the panel-specific Quick Add name requirement', async () => {
        const posts = [];
        const { ui, quickAdd } = fixture(code, {
            fetch: async (url, options) => {
                if (options?.method === 'POST') posts.push(JSON.parse(options.body));
                return response({ success: true, customer: { ...other, name: other.phone } });
            },
        });
        await quickAdd('');
        if (panel === 'pos') {
            assert.equal(posts.length, 1);
            assert.equal(posts[0].phone, other.phone);
            assert.equal(ui.selectedCustomer.id, other.id);
        } else {
            assert.equal(posts.length, 0);
            unchanged(ui);
        }
    });
}

test('PRA delayed Caller ID lookup cannot change the contact or address during Hold', async () => {
    let reply;
    const { ui } = fixture(pickerMethods('pos'), {
        deliveryPanel: 'pos',
        fetch: url => url.includes('customer-lookup')
            ? new Promise(resolve => { reply = resolve; })
            : response({ addresses: [{ id: 0, address: other.address }] }),
    });
    Object.assign(ui, { selectedCustomer: null, selectedDeliveryAddress: '', showCustomerPicker: false });
    assert.equal(ui.callerBillFrom({ phone: other.phone }), true);
    const contact = ui.selectedCustomer;
    assert.equal(contact.id, null);
    ui.submitting = true;
    ui.holdAttemptUuid = 'hold-in-flight';
    reply(response(match));
    await new Promise(setImmediate);
    assert.equal(ui.selectedCustomer, contact);
    assert.equal(ui.selectedDeliveryAddress, '');
    assert.equal(ui.customerStats, null);
});
