import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const view = readFileSync(new URL('../../resources/views/pos/universal.blade.php', import.meta.url), 'utf8');
const names = ['reviewedCounterKey', 'rememberReviewedAttempt', 'forgetReviewedAttempt',
    'stopForReviewedAttempt', 'reconcileReviewedAttempt', 'processPaymentManual',
    '_counterAdmission', 'acceptLocalCoreSale', 'queueOfflineBill'];
const methods = names.map(name => {
    const source = view.match(new RegExp('^        (?:async )?' + name + '\\([\\s\\S]*?^        \\},', 'm'))?.[0];
    assert.ok(source, name);
    return source.replace(/\{\{[^\n]*?\}\}/g, '0');
}).join('\n');

test('lost reviewed counter response survives reload and requires receipt reconciliation', async () => {
    const storage = new Map();
    const localStorage = {getItem: k => storage.get(k), setItem: (k,v) => storage.set(k,v), removeItem: k => storage.delete(k)};
    let online = true, committed = 0, posts = 0, queued = 0, receipt, recovery, confirmed = false;
    const navigator = {get onLine() { return online; }};
    function boot() {
        const window = {TXT:{}, confirm: () => confirmed};
        const api = runInNewContext('({' + methods + '})', {localStorage, navigator, window, console:{warn(){},error(){}}});
        return {
            ...api, _offlineCompanyId: 1, reviewedOutlet: 0, terminalId: 2, _reviewedCloudKeys: {},
            cart: [{item_name:'Item', quantity:1, unit_price:100}], totalAmount:116, imsFee:0,
            onlineFeeReview: {revision:'review', fee:0}, offlineAllowed:true, _newOfflineUuid:()=> 'key-'+posts,
            hasDeliveryPortion:()=>false, confirmRecalledAdditions:()=>true, showToast(){},
            clearCart(){ this.cart = []; }, openReprintPreview(bill){ receipt = bill; },
            async fetchWithTimeout(url, opts) {
                if (opts.method === 'POST') {
                    posts++;
                    const payload = JSON.parse(opts.body);
                    assert.equal(payload.fbr_service_charge, 0);
                    assert.equal(storage.get(this.reviewedCounterKey()), payload.offline_uuid);
                    committed++;
                    throw Error('committed but response lost');
                }
                if (!online) throw Error('offline');
                assert.equal(url, '/pos/api/todays-bills');
                assert.equal(opts.headers['X-Reviewed-Attempt'], 'key-0');
                assert.equal(opts.headers['X-Reviewed-Counter'], '2');
                return {ok:true,json:async()=>({id:23,invoice_number:'original',total_amount:116})};
            },
            reconcileReviewedAttempt(...args) { return recovery = api.reconcileReviewedAttempt.apply(this,args); },
            async idbPut(){ queued++; },
        };
    }
    const first = boot();
    await first.processPaymentManual('cash');
    assert.equal(posts, 1);
    assert.equal(committed, 1);
    assert.deepEqual([...storage.values()], ['key-0']);
    const fresh = boot();
    for (const field of ['terminalId','reviewedOutlet','_offlineCompanyId']) {
        const other = boot();
        other[field] = 9;
        assert.equal(other.stopForReviewedAttempt(), false);
    }
    online = false;
    await fresh.processPaymentManual('cash');
    await recovery;
    assert.equal(storage.size, 1);
    online = true;
    await fresh.processPaymentManual('cash');
    await recovery;
    assert.equal(receipt.invoice_number, 'original');
    assert.equal(storage.size, 1);
    confirmed = true;
    await fresh.processPaymentManual('cash');
    await recovery;
    assert.equal(storage.size, 0);
    assert.equal(posts, 1);
    assert.equal(queued, 0);
    assert.deepEqual(fresh.cart, []);
});
