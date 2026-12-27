const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const src = require('node:fs').readFileSync('resources/views/pos/universal.blade.php', 'utf8');

function setup() {
    const start = src.indexOf('        scheduleReprintLoad() {');
    const end = src.indexOf('        // Print the ORIGINAL receipt', start);
    assert.ok(start >= 0 && end > start);
    const methods = src.slice(start, end).replace("{{ url('/pos/api/todays-bills') }}", '/pos/api/todays-bills');
    const requests = [];
    const timers = new Map();
    let id = 0;
    const state = vm.runInNewContext('({' + methods + '})', {
        setTimeout(fn, delay) { assert.equal(delay, 250); timers.set(++id, fn); return id; },
        clearTimeout(key) { timers.delete(key); },
        fetch(url) {
            return new Promise((resolve, reject) => requests.push({
                url, fail: () => reject(Error('offline')),
                send: bills => resolve({ ok: true, json: async () => ({ success: true, bills }) }),
            }));
        },
    });
    Object.assign(state, { _reprintLoadVersion: 0, reprintSearch: '', reprintDate: '2026-01-01',
        reprintOrderType: 'delivery', reprintPayment: 'cash', reprintBills: [] });
    const empty = src.match(/<template x-if="(!reprintLoading[^"]*filteredReprintBills[^"]*)">/)[1];
    return { state, requests, timers, showsEmpty: () => vm.runInNewContext(empty, {
        reprintLoading: state.reprintLoading, reprintLoadError: state.reprintLoadError,
        filteredReprintBills: () => state.filteredReprintBills(),
    }) };
}

for (const late of ['success', 'failure']) {
    test('ignore stale ' + late + ' during search debounce', async () => {
        const { state, requests, timers } = setup();
        const old = state.loadReprintBills();
        state.reprintSearch = '0';
        state.scheduleReprintLoad();
        if (late === 'success') requests[0].send([{ id: 10 }]);
        else requests[0].fail();
        await old;
        assert.equal(state.reprintBills.length, 0);
        assert.equal(state.reprintLoadError, false);
        assert.equal(state.reprintLoading, true);
        const fresh = [...timers.values()][0]();
        assert.equal(requests[1].url, '/pos/api/todays-bills?date=2026-01-01&search=0&order_type=delivery&payment_method=cash');
        requests[1].send([{ id: 20, invoice_number: '20', order_type: 'delivery', payment_method: 'cash' }]);
        await fresh;
        assert.equal(state.filteredReprintBills()[0].id, 20);
        assert.equal(state.reprintLoading, false);
    });
}

test('explicit refresh supersedes pending search and clears previous rows', async () => {
    const { state, requests, timers } = setup();
    state.reprintBills = [{ id: 1 }];
    state.scheduleReprintLoad();
    assert.equal(state.filteredReprintBills().length, 0);
    state.scheduleReprintLoad();
    assert.equal(timers.size, 1);
    const fresh = state.loadReprintBills();
    assert.equal(timers.size, 0);
    requests[0].send([]);
    await fresh;
    assert.equal(requests.length, 1);
});

test('failed lookup is distinct from a successful empty retry', async () => {
    const { state, requests, showsEmpty } = setup();
    const old = state.loadReprintBills();
    requests[0].fail();
    await old;
    assert.equal(state.reprintLoadError, true);
    assert.equal(showsEmpty(), false);
    const retry = state.loadReprintBills();
    assert.equal(showsEmpty(), false);
    requests[1].send([]);
    await retry;
    assert.equal(state.reprintLoadError, false);
    assert.equal(showsEmpty(), true);
});
