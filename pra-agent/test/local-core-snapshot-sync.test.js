'use strict';

/* Pure Node tests: node test/local-core-snapshot-sync.test.js */
const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { LocalCoreDomain } = require('../src/local-core/domain');
const { SnapshotSyncClient, canonicalJson } = require('../src/local-core/snapshot-sync');

const KEY = crypto.createHash('sha256').update('snapshot-sync-tests').digest();
const scope = { company_id: '1', branch_id: '2', device_id: 'DEV-1', user_id: '3' };
const authority = { lease_id: 9, token: 'lease-token',
    signing_secret: 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', next_sequence: 1,
    prev_hash: '0'.repeat(64), scope, owner: true, allowed_actions: ['*'] };
const temp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'core-snapshot-'));
function envelope(revision, payload, overrideScope) {
    const signed = { schema: 'local-core.snapshot.v1', revision,
        scope: overrideScope || scope, payload: Object.assign({
            catalog: null, stock: {}, recipes: {}, customers: {}, tables: {}, orders: {},
            cash_days: {}, staff_sessions: {}, settings: {},
        }, payload || {}) };
    return Object.assign({}, signed, { hash_algorithm: 'sha256',
        hash: crypto.createHash('sha256').update(canonicalJson(signed)).digest('hex') });
}
function domain(dir, extra) {
    return new LocalCoreDomain(Object.assign({ dataDir: dir, encryptionKey: KEY,
        authorityScope: scope, authority }, extra || {}));
}
async function refused(client, code) {
    try { await client.sync(); assert.fail('expected refusal'); } catch (e) { assert.strictEqual(e.code, code); }
}

(async () => {
    // Cross-tenant response is refused before import.
    let dir = temp();
    try {
        const d = domain(dir);
        const cross = envelope(1, {}, Object.assign({}, scope, { company_id: 'other' }));
        const client = new SnapshotSyncClient({ domain: d, request: async () => cross,
            scopeProvider: () => scope, leaseProvider: () => authority,
            heartbeatProvider: () => ({ positive: true, at_ms: Date.now() }) });
        await refused(client, 'scope_mismatch');
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // Hash tampering is detected using the canonical envelope.
    dir = temp();
    try {
        const d = domain(dir);
        const tampered = envelope(1, { stock: { flour: 4 } });
        tampered.payload.stock.flour = 900;
        const client = new SnapshotSyncClient({ domain: d, request: async () => tampered,
            scopeProvider: () => scope, leaseProvider: () => authority,
            heartbeatProvider: () => ({ positive: true, at_ms: Date.now() }) });
        await refused(client, 'snapshot_hash_mismatch');
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // The configured heartbeat UID is propagated to POST even though the
    // established domain authority field is still named device_id.
    dir = temp();
    try {
        const d = domain(dir);
        let posted;
        const response = envelope(2, { stock: { flour: 2 } });
        const client = new SnapshotSyncClient({ domain: d, deviceUid: 'DEV-1',
            request: async (body) => { posted = body; return response; },
            scopeProvider: () => scope, leaseProvider: () => authority,
            heartbeatProvider: () => ({ positive: true, at_ms: Date.now() }) });
        await client.sync();
        assert.strictEqual(posted.device_uid, 'DEV-1');
        assert.ok(posted.device_uid, 'snapshot POST must never lose the configured device UID');
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // Conflicting modern/legacy names are not normalized by guessing.
    dir = temp();
    try {
        const d = domain(dir);
        const client = new SnapshotSyncClient({ domain: d, deviceUid: 'DEV-1',
            request: async () => envelope(3), scopeProvider: () => Object.assign({}, scope, { device_uid: 'OTHER' }),
            leaseProvider: () => authority,
            heartbeatProvider: () => ({ positive: true, at_ms: Date.now() }) });
        await refused(client, 'scope_mismatch');
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // Older baselines never replace a newer installed revision.
    dir = temp();
    try {
        const d = domain(dir);
        d.importSnapshot(envelope(20, { stock: { flour: 20 } }));
        assert.throws(() => d.importSnapshot(envelope(19, { stock: { flour: 19 } })),
            (e) => e.code === 'stale_snapshot');
        assert.strictEqual(d.snapshot().stock.flour, 20);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // A queued local aggregate wins a safe full-refresh merge.
    dir = temp();
    try {
        const d = domain(dir);
        d.execute({ v: 1, id: 'local-stock-1', type: 'stock.set', aggregate_id: 'flour',
            expected_revision: 0, at_ms: 1700000000000, scope, payload: { quantity: 7 } });
        const result = d.importSnapshot(envelope(30, { stock: { flour: 2, sugar: 3 } }));
        assert.strictEqual(result.pending_preserved, 1);
        assert.deepStrictEqual(d.snapshot().stock, { flour: 7, sugar: 3 });
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // Encrypted transaction marker completes an interrupted snapshot commit.
    dir = temp();
    try {
        const broken = domain(dir, { fault: (stage) => {
            if (stage === 'after_snapshot_marker') throw new Error('simulated crash');
        } });
        assert.throws(() => broken.importSnapshot(envelope(40, { stock: { flour: 11 } })));
        const recovered = domain(dir);
        assert.strictEqual(recovered.snapshot().bootstrap.revision, 40);
        assert.strictEqual(recovered.snapshot().stock.flour, 11);
        assert.ok(!fs.existsSync(path.join(dir, 'domain-transaction.bin')));
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    // A retained POS 2 refusal blocks tomorrow until an exact, scoped
    // owner review arrives. Even then, never un-reject or reprint the Hold.
    for (const attempted of [false, true]) {
        dir = temp();
        try {
            let d = domain(dir);
            const journal = d.counterJournalRequest(scope, 9).counter_journal;
            const old = '2026-12-22', today = '2026-12-23';
            const freeze = (revision, reviews) => d.importSnapshot(envelope(revision, {
                catalog: {products:[{id:'1',price:1}]},
                settings:{counter_fence:{day:revision===1 ? old : today, journal, closed:false,
                    requests:revision===1 ? {} : {[today]:{challenge:'close-today',sealed:false,reviews}}}},
            }));
            freeze(1, []);
            const other = {...scope,user_id:'22'};
            d.registerActorSession({...authority,scope:other,lease_id:22,owner:false,
                role:'pos_cashier',allowed_actions:['order.hold'],permissions:['order.hold']});
            const lines = [{line_id:'tea',item_type:'product',product_id:'1',name:'Tea',quantity:1,
                unit_price_cents:100,tax_snapshot:{rate_basis_points:0},recipe_snapshot:[],deal_snapshot:[],direct_consumption_snapshot:[]}];
            const hold = {v:1,id:'prior-hold',type:'order.hold',scope:other,at_ms:Date.now(),aggregate_id:'tea-1',expected_revision:0,
                payload:{order_snapshot:{order_id:'tea-1',business_date:old,order_type:'takeaway',lines,
                    totals:{subtotal_cents:100,total_cents:100,tax_cents:0,discount_cents:0}},
                    kot_document:{kind:'kot',order_id:'tea-1',lines:[{line_id:'tea',name:'Tea',quantity:1}]}}};
            d.execute(hold);
            const event = d.eventStore.pending(1)[0].id;
            const job = Object.keys(d.snapshot().print_queue)[0];
            if (attempted) {
                const claimed = d.claimLocalPrint(job,scope.device_id,0);
                d.markLocalPrintTransport(job,claimed.claim_token);
            }
            d.eventStore.markRejected([event]);
            const review = {journal,denial:'totals_mismatch',event,order:'tea-1',day:old,actor:'22',outlet:2,lease:22,sequence:1};
            freeze(2, []);
            const proof = () => d.counterJournalRequest(scope, 9).counter_proof;
            assert.equal(proof(), undefined);
            freeze(3, [{...review,actor:'3'}, {...review,outlet:4}, {...review,event:'different'}, {...review,journal:'different'}, {...review,denial:'unknown'}]);
            assert.equal(proof(), undefined);
            freeze(4, [review]);
            d.close();
            d = domain(dir);
            assert.equal(!!proof(), !attempted);
            const oldProof = proof();
            const next = '2026-12-24';
            const renew = (rev,requests) => d.importSnapshot(envelope(rev,{
                catalog:{products:[{id:'1',price:1}]},
                settings:{counter_fence:{day:next,journal,closed:false,requests}},
            }));
            renew(5, {});
            assert.equal(proof(), undefined);
            renew(6, {[next]:{challenge:'reissued',sealed:false,reviews:[review]}});
            d.close();
            d = domain(dir);
            assert.equal(!!proof(), !attempted);
            if (!attempted) {
                assert.notEqual(oldProof.signature,proof().signature);
                assert.equal(proof().challenge,'reissued');
                d.state.sales['tea-1'] = {payment_method:'cash'};
                d._commitStateOnly(d.state, 'synthetic-cash');
                assert.equal(proof(), undefined);
                delete d.state.sales['tea-1'];
                d.state.orders['tea-1'].reserved_consumptions = [{stock_id:'1',quantity:1}];
                d._commitStateOnly(d.state, 'synthetic-stock');
                assert.equal(proof(), undefined);
                d.state.orders['tea-1'].reserved_consumptions = [];
                d._commitStateOnly(d.state, 'synthetic-reset');
                assert.ok(proof());
            }
            assert.equal(d.eventStore.outboxState(event).state,'rejected');
            assert.deepStrictEqual(Object.keys(d.snapshot().print_queue),[job]);
            assert.equal(d.execute(hold).duplicate,true);
            assert.throws(()=>d.execute({...hold,id:'copy-hold',expected_revision:1}),e=>e.code==='reconciliation_required');
            d.close();
        } finally { fs.rmSync(dir,{recursive:true,force:true}); }
    }

    // Simulate two authenticated polls and a restart between them. The
    // frozen state must already be on disk before any proof is sent.
    dir = temp();
    try {
        let d = domain(dir);
        let posted;
        const day = '2026-12-23';
        const challenge = 'e15fa651-c92d-4beb-8dd6-2b1f0c7c37fd';
        const poll = async (revision, requests) => new SnapshotSyncClient({
            domain: d, scopeProvider: () => scope, leaseProvider: () => authority,
            heartbeatProvider: () => ({ positive: true, at_ms: Date.now() }),
            request: async (body) => {
                posted = body;
                return envelope(revision, { settings: { counter_fence: {
                    day, journal: body.counter_journal, requests, closed: false,
                } } });
            },
        }).sync();
        await poll(1, {});
        const journal = posted.counter_journal;
        assert.match(journal, /^[a-f0-9-]{36}$/);
        const open = { v: 1, id: 'one-opening', type: 'cash.open', aggregate_id: 'opening',
            expected_revision: 0, at_ms: Date.now(), scope, payload: { business_date: day, opening_cents: 50025 } };
        const original = d.execute(open);
        const second = { ...scope, user_id: '22' };
        const direct = (actor, key) => require('../src/local-core/sale-acceptance').createSaleAcceptance({
            isAuthorized: () => true, storeProvider: () => d.eventStore, scopeProvider: () => actor,
        })({}, { scope: actor, offline_uuid: 'synthetic-direct-' + key, business_date: day, payment_method: 'cash',
            pra_reporting_enabled: true, items: [{ name: 'Tea', quantity: 1, unit_price: 100, line_total: 100 }],
            totals: { subtotal: 100, discount_amount: 0, tax_amount: 0, total_amount: 100 } });
        const sale = direct(second, 'original');
        assert.strictEqual(sale.status, 'accepted_local');
        d.eventStore.markSent([sale.event_id]);
        const requests = { [day]: { challenge, sealed: false } };
        d.close();
        d = domain(dir, { fault: stage => {
            if (stage === 'after_snapshot_marker') throw new Error('simulated loss during freeze');
        } });
        await assert.rejects(poll(2, requests), /simulated loss during freeze/);
        d = domain(dir);
        assert.strictEqual(d.execute(open).duplicate, true);
        assert.strictEqual(direct(second, 'original').event_id, sale.event_id);
        assert.strictEqual(direct(second, 'new').error, 'counter_frozen');
        assert.strictEqual(direct(scope, 'primary').error, 'counter_frozen');
        const expense = { ...open, id: 'one-expense', type: 'cash.expense', aggregate_id: 'expense',
            payload: { business_date: day, amount_cents: 100 } };
        assert.throws(() => d.execute(expense), e => e.code === 'counter_frozen');
        await poll(2, requests);
        assert.strictEqual(posted.counter_journal, journal);
        assert.strictEqual(posted.counter_proof, undefined);
        const wire = d.eventStore.pending(1)[0];
        assert.strictEqual(wire.id, original.event.id);
        d.eventStore.markSent([wire.id]);
        d = domain(dir);
        await poll(3, requests);
        const chain = d.state.actors['DEV-1:3'].chain;
        const message = ['counter.freeze.v1', '1', '2', 'DEV-1', journal, day, challenge,
            9, 3, 1, chain.prev_hash].join('|');
        assert.deepStrictEqual(posted.counter_proof, { challenge, signature:
            crypto.createHmac('sha256', authority.signing_secret).update(message).digest('hex') });
        assert.throws(() => d.importSnapshot(envelope(4)), e => e.code === 'snapshot_invalid');
        await poll(5, { [day]: { challenge, sealed: true } });
        assert.throws(() => d.execute(expense), e => e.code === 'counter_frozen');
        await poll(6, {});
        assert.strictEqual(posted.counter_proof, undefined);
        assert.strictEqual(direct(second, 'new').status, 'accepted_local');
        assert.strictEqual(d.execute({ ...expense, type: 'stock.set', payload: { quantity: 4 } }).duplicate, false);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }

    console.log('local-core snapshot sync tests passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });