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

test('mobile pay labels name the action in each language and leave the processing state visible', () => {
    const styles = read('public/css/premium-pos.css');
    assert.match(styles, /\.tn-tender:enabled > \.tn-tender-standard\s*\{\s*display:\s*none/);
    assert.match(styles, /\.tn-tender:enabled > \.tn-tender-action\s*\{\s*display:\s*block/);
    for (const locale of ['en', 'rur', 'ur']) {
        const language = read('lang/' + locale + '/pos.php');
        for (const key of ['pay_by_cash_action', 'pay_by_card_action']) {
            const definitions = language.match(new RegExp("'" + key + "'\\s*=>\\s*'[^']+'", 'g'));
            assert.equal(definitions?.length, 1, locale + ' translation of ' + key);
        }
    }
});

for (const folder of ['pos', 'fbr-pos']) {
    test(folder + ' keeps each immediate payment bound to its own total and keeps print optional', () => {
        const view = read('resources/views/' + folder + '/universal.blade.php');
        const checkout = view.split('<div x-show="showPayModal"')[1].split('\n    </div>')[0];
        assert.ok(checkout.includes('aria-labelledby="tn-payment-title"'));
        assert.ok(checkout.includes('x-model="payPrintReceipt"'));
        assert.ok(checkout.includes('billPrintDefault('));
        assert.ok(checkout.includes('x-model="cashReceived" data-cash-input'));
        for (const [index, method] of ['cash', 'card'].entries()) {
            const buttons = [...checkout.matchAll(/<button\b[\s\S]*?<\/button>/g)].map(match => match[0])
                .filter(button => button.includes("processPayment('" + method + "')"));
            assert.equal(buttons.length, 1, method);
            const button = buttons[0];
            assert.ok(button.includes('@click="payMethodIndex = ' + index + '; processPayment(\'' + method + '\')"'));
            assert.ok(button.includes(':disabled="submitting"'));
            assert.ok(button.includes('window.TXT.processing_ellipsis'));
            assert.ok(button.includes("__('pos.pay_by_" + method + "_action')"));
            assert.ok(button.includes(folder === 'pos' ? "paymentAmountFor('" + method + "')" : 'Number(roundedTotal)'));
        }
        if (folder === 'pos') {
            assert.ok(checkout.includes('x-show="!payingOrderAwaitingOnline()"'));
            assert.ok(checkout.includes(':disabled="submitting || checkoutOnlineAmount === null"'));
            assert.ok(checkout.includes('x-model="kitchenNotes" data-pay-note'));
        } else {
            assert.match(checkout, /for="tn-buyer-ntn"[\s\S]*?x-model="customerNtn"[^>]*id="tn-buyer-ntn"[^>]*@keydown\.stop/);
            assert.ok(checkout.includes("'khata_enabled'"));
            assert.ok(checkout.includes('@click="payUdhaar()"'));
        }
        const receipt = view.split('<div x-show="showReceipt"')[1].split('\n    </div>')[0];
        assert.ok(receipt.includes('aria-labelledby="tn-receipt-title"'));
        assert.ok(receipt.includes(folder === 'pos' ? 'lastPraStatus' : 'lastFbrStatus'));
        assert.ok(receipt.includes('x-show="lastIsOffline"'));
        assert.ok(receipt.includes('x-show="!lastIsOffline" x-ref="receiptIframe"'));
        assert.ok(receipt.includes('printOfflineReceipt() : printReceipt()'));
    });
}
