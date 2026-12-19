import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const script = read('public/js/native-app-presentation.js');

function page(userAgent) {
    const classes = new Set();
    const root = { dataset: {}, classList: { add: value => classes.add(value) } };
    const document = { title: 'Original', documentElement: root };
    runInNewContext(script, { document, navigator: { userAgent } });
    return { title: document.title, product: root.dataset.tnNativeProduct, native: classes.has('tn-native-app') };
}

for (const [shell, product, label] of [
    ['POS', 'pra', 'TaxNest PRA POS'], ['FBRPos', 'fbr', 'TaxNest FBR POS'],
    ['DI', 'di', 'TaxNest Digital Invoices'], ['Waiter', 'waiter', 'TaxNest Waiter'],
]) {
    test(shell + ' uses the matching product label without calling any device or account API', () => {
        assert.deepEqual(page('Mozilla/5.0 (Linux; Android) TaxNest' + shell + 'App/1.7.3'),
            { title: label, product, native: true });
    });
}

test('ordinary mobile browsers, unknown shells and partial product names are unaffected', () => {
    for (const agent of ['Mozilla/5.0 (Android)', 'TaxNestCallerApp/1', 'FakeTaxNestDIApp/1', 'TaxNestPOSAppLike/1']) {
        assert.deepEqual(page(agent), { title: 'Original', product: undefined, native: false });
    }
});

test('both checkout panels keep the payment and offline receipt controls used by the narrow-screen styles', () => {
    const styles = read('public/css/premium-pos.css');
    for (const folder of ['pos', 'fbr-pos']) {
        const view = read('resources/views/' + folder + '/universal.blade.php');
        for (const hook of ['tn-premium-sale', 'x-show="showPayModal"', 'x-show="showReceipt"', 'receipt-modal-enter',
            'x-ref="receiptIframe"', 'printOfflineReceipt() : printReceipt()', 'pay-btn-premium']) {
            assert.ok(view.includes(hook), folder + ' missing ' + hook);
        }
    }
    assert.match(styles, /\[x-show="showReceipt"\]\s*>\s*\.receipt-modal-enter/);
    assert.match(styles, /\[x-show="showPayModal"\]\s*>\s*div\s*\{[^}]*overflow:\s*auto/);
});

test('both invoice forms opt into mobile layout without changing form data or actions', () => {
    const layout = read('resources/views/layouts/app.blade.php');
    const styles = read('public/css/invoice-waiter-mobile.css');
    assert.ok(layout.includes("routeIs('invoice.create')") && layout.includes("is('invoice/*/edit')"));
    assert.ok(layout.includes('data-tn-invoice-editor'));
    for (const [name, model] of [['create', 'invoiceForm()'], ['edit', 'invoiceEditForm()']]) {
        const view = read('resources/views/invoice/' + name + '.blade.php');
        assert.ok(view.includes('x-data="' + model + '"'));
        assert.ok(view.includes('fixed bottom-0 left-0 right-0'));
        assert.ok(styles.includes('[x-data="' + model + '"]'));
    }
    assert.match(styles, /\[data-tn-invoice-editor\][^{]*\.fixed\.bottom-0[^{]*\{[^}]*overflow-y:\s*auto/);
});

test('the waiter surface still exposes order, quantity, table and reconnect actions', () => {
    const view = read('resources/views/pos/waiter.blade.php');
    for (const hook of ['data-tn-waiter-document', 'waiter-local-core.js', 'waiter-send-order',
        'tn-waiter-mobile-quantity', 'tn-waiter-mobile-dialog', 'selectButtonTable(t)', 'tablesLocal || myOrdersLocal']) {
        assert.ok(view.includes(hook), hook);
    }
});
