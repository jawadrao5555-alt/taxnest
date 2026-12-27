import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

// Exercise the two real keyboard handlers with inert payment spies. Keep the
// KOT feature block enabled and remove Blade comments and unrelated edit URLs.
function keyboard(view, contactOpen = false) {
    const source = view.match(/^([ \t]*)handleKey\(e\)\s*\{[\s\S]*?^\1\},/m)?.[0];
    assert.ok(source, 'sale keyboard handler must be present');
    const js = source.replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/\{\{[^\n]*?\}\}/g, '')
        .replace(/^\s*@(if\(\$features->kot.*|endif)\s*$/gm, '');
    const document = {
        getElementById: id => id === 'tn-order-contact' ? {open: contactOpen} : null,
    };
    return runInNewContext('({' + js + '})', {document}).handleKey;
}

function control(tag, attrs = {}, inside = true) {
    return {
        ...attrs, tagName: tag.toUpperCase(), blur() {},
        hasAttribute: name => Object.hasOwn(attrs, name),
        matches(selector) {
            return selector.split(',').some(part => part.trim() === tag);
        },
        closest(selector) {
            if (this.matches(selector)) return this;
            if (inside && /showPayModal|tn-checkout-panel|role=.dialog/.test(selector)) return this;
            return null;
        },
    };
}

function sale(handleKey, state = {}) {
    const calls = [];
    const pos = {
        handleKey, cart: [{}], submitting: false, showPayModal: true, payMethodIndex: 0,
        reprintPreviewOwnsKey: () => false, payingOrderAwaitingOnline: () => false,
        processPayment: method => calls.push(method), payUdhaar: () => calls.push('credit'),
        ...state,
    };
    function press(key, target = control('body', {}, false), repeat = false, extra = {}) {
        const event = {
            key, target, repeat, defaultPrevented: false, ...extra,
            preventDefault() { this.defaultPrevented = true; }, stopPropagation() {},
        };
        pos.handleKey(event);
        return event.defaultPrevented;
    }
    return {pos, calls, press};
}

for (const folder of ['pos', 'fbr-pos']) {
    const view = readFileSync(new URL('../../resources/views/' + folder + '/universal.blade.php', import.meta.url), 'utf8');
    const handler = keyboard(view);

    test(folder + ': editing order contact keeps Enter and tender shortcuts out of checkout', () => {
        const {calls, press} = sale(keyboard(view, true));
        for (const key of ['Enter', '1', '2', '3']) assert.equal(press(key), false);
        assert.deepEqual(calls, []);
    });

    test(folder + ': Enter activates only the focused checkout button, never the default tender', () => {
        const {calls, press} = sale(handler);
        for (const textContent of ['Cancel', 'Pay by card']) {
            const button = control('button', {textContent});
            assert.equal(press('Enter', button), false, 'allow native activation of ' + textContent);
            assert.equal(press('Enter', button, true), true, 'block repeated native activation');
        }
        const focused = [];
        const button = control('button', {querySelector: selector => ({focus: () => focused.push(selector)})});
        press('ArrowRight', button);
        press('ArrowLeft', button);
        assert.deepEqual(focused, ['.tn-tender-card', '.tn-tender-cash']);
        assert.deepEqual(calls, []);
    });

    test(folder + ': modal fields accept digits without triggering a sale', () => {
        const {calls, press} = sale(handler);
        const input = folder === 'pos' ? control('input', {type: 'number'}) : control('input', {id: 'tn-buyer-ntn'});
        if (folder === 'fbr-pos') assert.match(view, /id="tn-buyer-ntn"[^>]*@keydown\.stop/);
        for (const field of [input, control('select'), control('input', {'data-cash-input': ''}), control('div', {isContentEditable: true})]) {
            for (const key of ['1', '2', '3']) assert.equal(press(key, field), false, field.tagName + ' ' + key);
        }
        if (folder === 'pos') {
            const note = control('textarea', {'data-pay-note': ''});
            for (const key of ['1', '2', 'Enter']) assert.equal(press(key, note), false);
        }
        assert.deepEqual(calls, []);
    });

    test(folder + ': background search focus does not swallow checkout shortcuts', () => {
        const {calls, press} = sale(handler);
        const search = control('input', {type: 'search'}, false);
        press('Enter', search, false, {isComposing: true});
        press('2', search, false, {keyCode: 229});
        press('1', search, false, {defaultPrevented: true});
        press('2', search, true);
        assert.deepEqual(calls, []);
        press('1', search);
        press('2', search);
        if (folder === 'fbr-pos') press('3', search);
        assert.deepEqual(calls, folder === 'fbr-pos' ? ['cash', 'card', 'credit'] : ['cash', 'card']);
    });

    test(folder + ': cash Enter is preserved, holding Enter never confirms twice', () => {
        const {calls, press} = sale(handler, {payMethodIndex: 1});
        const cash = control('input', {'data-cash-input': ''});
        assert.equal(press('Enter', cash), true);
        press('Enter', cash, true);
        press('Enter', undefined, true);
        assert.deepEqual(calls, ['cash']);
    });

    test(folder + ': F8 cannot clear the busy flag or reopen checkout during a payment', () => {
        for (const showPayModal of [false, true]) {
            const {pos, calls, press} = sale(handler, {submitting: true, showPayModal});
            press('F8');
            assert.equal(pos.submitting, true);
            assert.equal(pos.showPayModal, showPayModal);
            assert.deepEqual(calls, []);
        }
    });

    test(folder + ': normal F8, tender shortcuts and keyboard selection remain available', () => {
        const {pos, calls, press} = sale(handler, {showPayModal: false});
        press('F8');
        assert.equal(pos.showPayModal, true);
        press('1');
        press('2');
        press('ArrowLeft');
        press('Enter');
        press('ArrowRight');
        press('Enter');
        assert.deepEqual(calls, ['cash', 'card', 'cash', 'card']);
        if (folder === 'fbr-pos') {
            pos.payMethodIndex = 2;
            press('Enter');
            assert.deepEqual(calls.slice(4), ['credit']);
        }
    });
}
