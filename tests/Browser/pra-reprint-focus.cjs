const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const src = require('node:fs').readFileSync('resources/views/pos/universal.blade.php', 'utf8');

function method(name) {
    const start = src.indexOf('        ' + name + '(e) {');
    const end = src.indexOf('\n        },', start);
    assert.ok(start >= 0 && end > start);
    // Include the KOT shortcut branch. No shortcuts or links are invoked.
    return src.slice(start, end + 11).replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/^\s*@(if\(\$features->kot \?\? false\)|endif)\s*$/gm, '')
        .replace(/\{\{ (?:route|url)\('[^']+'\) \}\}/g, '/stub');
}
const handlers = vm.runInNewContext('({' + method('handleKey') + method('reprintPreviewOwnsKey') + '})');
const modal = src.slice(src.indexOf('x-show="showReprint"'), src.indexOf('x-show="reprintPreviewBill"'));
function press(key, button) {
    const rows = [{ id: 101 }, { id: 202 }];
    const previews = [];
    const state = { ...handlers, showReprint: true, activeReprintIndex: 0, cart: [], $refs: {},
        filteredReprintBills: () => rows, openReprintPreview: row => previews.push(row.id) };
    const event = { key, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; },
        target: { dataset: {}, closest: selector => button && selector === '[data-reprint-list] button'
            && src.includes('data-reprint-list x-show="showReprint"') ? {} : null } };
    state.handleKey(event);
    return { state, previews, prevented: event.defaultPrevented };
}

for (const action of ['loadReprintBills()', 'showReprint = false', 'openReprintPreview(bill)']) {
    test('Enter leaves native activation intact for ' + action, () => {
        assert.ok(modal.split('<button ').slice(1).some(s => s.split('>')[0].includes('@click="' + action + '"')));
        const result = press('Enter', true);
        assert.deepEqual(result.previews, []);
        assert.equal(result.prevented, false);
    });
}
test('unfocused list Enter still previews the highlighted receipt', () => {
    const result = press('Enter', false);
    assert.deepEqual(result.previews, [101]);
    assert.equal(result.prevented, true);
});
test('arrow selection and Escape remain list shortcuts', () => {
    assert.equal(press('ArrowDown', true).state.activeReprintIndex, 1);
    assert.equal(press('Escape', true).state.showReprint, false);
});
