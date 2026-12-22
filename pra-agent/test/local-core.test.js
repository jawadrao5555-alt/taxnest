'use strict';
/* Plain Node tests: node test/local-core.test.js */
const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { EventStore } = require('../src/local-core/event-store');
const { loadOrCreateCoreKey } = require('../src/local-core/key-store');
const { validateEvent, PROTOCOL_VERSION } = require('../src/local-core/protocol');
const { CloudSyncClient } = require('../src/local-core/cloud-sync');
const { createBackup, restoreBackup, recoverInterruptedRestore } = require('../src/local-core/backup');
const { LocalCoreLifecycle, heartbeatAllowsCore } = require('../src/local-core/lifecycle');
const { createEventIngress } = require('../src/local-core/ingress');
const { createSaleAcceptance } = require('../src/local-core/sale-acceptance');
const { isCurrentHeartbeatRequest } = require('../src/heartbeat-guard');

const KEY = Buffer.from('0123456789abcdef0123456789abcdef');
function storeOptions(dataDir, extra) {
    return Object.assign({ dataDir, encryptionKey: KEY, minFreeBytes: 0 }, extra || {});
}

let passed = 0;
async function it(name, fn) {
    try { await fn(); passed++; console.log('  ok  ' + name); }
    catch (e) { process.exitCode = 1; console.error('  FAIL  ' + name + ': ' + e.message); }
}
function event(id) {
    return {
        v: PROTOCOL_VERSION, id: id, idempotency_key: 'idem-' + id,
        scope: { company_id: 'company-1', branch_id: 'branch-1', device_id: 'device-1', user_id: 'user-1' },
        type: 'sale.created', at_ms: 1700000000000, payload: { sale_id: 12 },
    };
}

function fakeSafeStorage() {
    return {
        isEncryptionAvailable: function () { return true; },
        encryptString: function (value) { return Buffer.from('wrapped:' + Buffer.from(value).toString('base64')); },
        decryptString: function (value) {
            const raw = Buffer.from(value).toString();
            if (!raw.startsWith('wrapped:')) throw new Error('not wrapped');
            return Buffer.from(raw.slice(8), 'base64').toString();
        },
    };
}

(async function () {
    console.log('Local Core tests');
    await it('strictly validates the versioned event contract', function () {
        assert.throws(() => validateEvent({}), /version/);
        assert.throws(() => validateEvent({ ...event('event-0001'), v: 2 }), /version/);
        assert.throws(() => validateEvent({ ...event('event-0001'), type: 'anything' }), /type/);
        assert.deepStrictEqual(validateEvent(event('event-0001')), event('event-0001'));
        const id64 = 'e' + 'a'.repeat(63);
        assert.strictEqual(validateEvent(event(id64)).id, id64, '64-character event id must be accepted');
        assert.throws(() => validateEvent(event('e' + 'a'.repeat(64))), (e) => e.code === 'invalid_event_id',
            '65-character event id must be rejected');
    });

    await it('requires an explicit 32-byte encryption key', function () {
        const keyDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-key-'));
        assert.throws(() => new EventStore({ dataDir: keyDir }), /32-byte/);
        assert.throws(() => new EventStore({ dataDir: keyDir, encryptionKey: Buffer.alloc(31) }), /32-byte/);
        fs.rmSync(keyDir, { recursive: true, force: true });
    });

    await it('wraps the journal key and refuses silent replacement', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-key-'));
        const secure = fakeSafeStorage();
        const created = loadOrCreateCoreKey({ dataDir: root, safeStorage: secure });
        assert.strictEqual(created.created, true);
        assert.strictEqual(created.key.length, 32);
        const keyFile = path.join(root, 'core-key.dpapi');
        const disk = fs.readFileSync(keyFile);
        assert.strictEqual(disk.includes(created.key), false, 'usable key bytes must not be stored directly');
        const reopened = loadOrCreateCoreKey({ dataDir: root, safeStorage: secure });
        assert.deepStrictEqual(reopened.key, created.key);
        assert.strictEqual(reopened.keyId, created.keyId);

        fs.writeFileSync(keyFile, 'damaged');
        assert.throws(
            () => loadOrCreateCoreKey({ dataDir: root, safeStorage: secure }),
            /refusing to replace/
        );
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('does not mint a new key over an existing journal', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-keyless-'));
        const partition = path.join(root, 'a'.repeat(64));
        fs.mkdirSync(partition);
        fs.writeFileSync(path.join(partition, 'events.ndjson'), 'existing');
        assert.throws(
            () => loadOrCreateCoreKey({ dataDir: root, safeStorage: fakeSafeStorage() }),
            /key is missing/
        );
        assert.throws(
            () => loadOrCreateCoreKey({
                dataDir: fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-no-safe-')),
                safeStorage: { isEncryptionAvailable: function () { return false; } },
            }),
            /secure storage is unavailable/
        );
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('does no Core work while Offline Mode is off and closes cleanly', function () {
        let opens = 0;
        let closes = 0;
        const lifecycle = new LocalCoreLifecycle({
            open: function () { opens++; return { enabled: true, pending_count: 0 }; },
            close: function () { closes++; },
        });
        assert.deepStrictEqual(lifecycle.apply(false), { enabled: false });
        assert.strictEqual(opens, 0, 'disabled compatibility path must not open storage');
        assert.strictEqual(closes, 0, 'disabled compatibility path must not manufacture a close');
        assert.strictEqual(lifecycle.apply(true).enabled, true);
        assert.strictEqual(opens, 1);
        lifecycle.close();
        assert.strictEqual(closes, 1);
        assert.deepStrictEqual(lifecycle.status(), { enabled: false, active: false });
    });

    await it('requires a positive authenticated heartbeat gate and honors kill switch/scope', function () {
        const config = { companyId: 'company-1', deviceUid: 'device-1' };
        assert.strictEqual(heartbeatAllowsCore(config, null), false);
        assert.strictEqual(heartbeatAllowsCore(config, {}), false);
        assert.strictEqual(heartbeatAllowsCore(config, { local_core: true }), false,
            'bare capability is not device registration');
        assert.strictEqual(heartbeatAllowsCore(config, { local_core: true, local_core_kill_switch: true }), false);
        assert.strictEqual(heartbeatAllowsCore(config, { local_core_enabled: false, local_core: true }), false);
        assert.strictEqual(heartbeatAllowsCore(config, {
            local_core: { enabled: true, device_registered: true, company_id: 'company-1', device_uid: 'device-1' },
        }), true);
        assert.strictEqual(heartbeatAllowsCore(config, {
            local_core: { enabled: true, device_registered: true, company_id: 'company-2', device_uid: 'device-1' },
        }), false);
        assert.strictEqual(heartbeatAllowsCore(config, {
            local_core: { enabled: true, device_registered: false, company_id: 'company-1', device_uid: 'device-1' },
        }), false);
    });

    await it('closes on gate loss, agent stop, and company/device switch', function () {
        let opens = 0;
        let closes = 0;
        const lifecycle = new LocalCoreLifecycle({
            open: function () { opens++; return { enabled: true }; },
            close: function () { closes++; },
        });
        const a = { companyId: 'company-a', deviceUid: 'device-a' };
        lifecycle.apply(heartbeatAllowsCore(a, { local_core: { enabled: true, device_registered: true, company_id: 'company-a', device_uid: 'device-a' } }));
        assert.strictEqual(opens, 1);
        lifecycle.apply(heartbeatAllowsCore(a, { local_core: false })); // rollout gate loss
        assert.strictEqual(closes, 1);
        lifecycle.apply(heartbeatAllowsCore(a, { local_core: { enabled: true, device_registered: true, company_id: 'company-a', device_uid: 'device-a' } }));
        lifecycle.apply(heartbeatAllowsCore(
            { companyId: 'company-b', deviceUid: 'device-b' },
            { local_core: { enabled: true, company_id: 'company-a', device_uid: 'device-a' } }
        )); // stale heartbeat after company/device switch
        assert.strictEqual(closes, 2);
        lifecycle.apply(heartbeatAllowsCore(a, { local_core: { enabled: true, device_registered: true, company_id: 'company-a', device_uid: 'device-a' } }));
        lifecycle.close(); // agent stop
        assert.strictEqual(closes, 3);
    });

    await it('discards delayed stopped/switched heartbeat responses before Core can open', function () {
        let opens = 0;
        let drains = 0;
        const lifecycle = new LocalCoreLifecycle({
            open: () => { opens++; drains++; return { enabled: true }; },
            close: () => {},
        });
        const companyA = { companyId: 'company-a', deviceUid: 'device-a' };
        const responseA = { local_core: { enabled: true, device_registered: true, company_id: 'company-a', device_uid: 'device-a' } };
        // Stop while A's HTTP request is outstanding: its eventual response is ignored.
        let state = { runGen: 2, currentConfig: companyA, running: false };
        if (isCurrentHeartbeatRequest(1, companyA, state) && heartbeatAllowsCore(companyA, responseA)) lifecycle.apply(true);
        assert.strictEqual(opens, 0);
        // A -> B switch before A resolves: A may not authorize B's runtime.
        const companyB = { companyId: 'company-b', deviceUid: 'device-b' };
        state = { runGen: 2, currentConfig: companyB, running: true };
        if (isCurrentHeartbeatRequest(1, companyA, state) && heartbeatAllowsCore(companyA, responseA)) lifecycle.apply(true);
        assert.strictEqual(opens, 0);
        // Only the current B request with exact B registration can open/drain.
        const responseB = { local_core: { enabled: true, device_registered: true, company_id: 'company-b', device_uid: 'device-b' } };
        if (isCurrentHeartbeatRequest(2, companyB, state) && heartbeatAllowsCore(companyB, responseB)) lifecycle.apply(true);
        assert.strictEqual(opens, 1);
        assert.strictEqual(drains, 1);
    });

    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-'));
    await it('is durable, append-only, and idempotent across restart', function () {
        const store = new EventStore(storeOptions(dir));
        assert.strictEqual(store.append(event('event-0001')).duplicate, false);
        assert.strictEqual(store.append(event('event-0001')).duplicate, true);
        assert.strictEqual(store.pending().length, 1);
        assert.strictEqual(store.markSent(['event-0001']), 1);
        assert.strictEqual(store.pending().length, 0);
        const restarted = new EventStore(storeOptions(dir));
        assert.strictEqual(restarted.status().event_count, 1);
        assert.strictEqual(restarted.pending().length, 0);
        assert.strictEqual(restarted.append(event('event-0001')).duplicate, true);
        assert.strictEqual(restarted.status().encryption.algorithm, 'aes-256-gcm');
        const bytes = fs.readFileSync(path.join(dir, 'events.ndjson'));
        assert.strictEqual(bytes.subarray(0, 4).toString(), 'PRAE');
        assert.strictEqual(bytes.includes(Buffer.from('sale.created')), false, 'event must not be plaintext at rest');
    });

    await it('rejects idempotency conflicts and isolates pending/ack by scope', function () {
        const scopedDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-scoped-'));
        const store = new EventStore(storeOptions(scopedDir, {
            authorityScope: { company_id: 'company-1', device_id: 'device-1' },
        }));
        const first = event('event-scope-1');
        const second = { ...event('event-scope-2'), scope: { ...event('event-scope-2').scope, branch_id: 'branch-2', user_id: 'user-2' } };
        store.append(first);
        store.append(second);
        assert.throws(() => store.append({ ...event('event-scope-3'), idempotency_key: first.idempotency_key }),
            (e) => e.code === 'idempotency_conflict');
        assert.throws(() => store.append({ ...event('event-scope-4'), scope: { ...first.scope, company_id: 'company-2' } }),
            (e) => e.code === 'scope_mismatch');
        assert.deepStrictEqual(store.pending(100, { branch_id: 'branch-2' }).map((e) => e.id), ['event-scope-2']);
        assert.strictEqual(store.acknowledge(['event-scope-1', 'event-scope-2'], { branch_id: 'branch-1' }), 1);
        assert.deepStrictEqual(store.pending().map((e) => e.id), ['event-scope-2']);
        fs.rmSync(scopedDir, { recursive: true, force: true });
    });

    await it('accepts IPC ingress only from its authenticated owner while Core is gated on', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-ingress-'));
        const store = new EventStore(storeOptions(root, {
            authorityScope: { company_id: 'company-1', device_id: 'device-1' },
        }));
        const owner = {};
        let gatedStore = null;
        let wakes = 0;
        const ingress = createEventIngress({
            isAuthorized: (context) => context === owner,
            storeProvider: () => gatedStore,
            onAccepted: () => { wakes++; },
        });
        assert.strictEqual(ingress({}, event('event-ingress-1')).error, 'unauthorized');
        assert.strictEqual(ingress(owner, event('event-ingress-1')).error, 'core_disabled');
        gatedStore = store;
        assert.deepStrictEqual(ingress(owner, event('event-ingress-1')),
            { ok: true, id: 'event-ingress-1', duplicate: false });
        assert.strictEqual(ingress(owner, event('event-ingress-1')).duplicate, true);
        assert.strictEqual(wakes, 2);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('durably accepts immediate PRA sales with stable identity and monotonic sequence', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-sales-'));
        const options = storeOptions(root, { authorityScope: { company_id: '1', device_id: 'device-1' } });
        let store = new EventStore(options);
        const owner = {};
        const scope = { company_id: '1', branch_id: '2', device_id: 'device-1', user_id: '3' };
        const accept = (sessionScope = scope) => createSaleAcceptance({
            isAuthorized: (context) => context === owner, storeProvider: () => store, scopeProvider: () => sessionScope,
        });
        const sale = (uuid) => ({
            scope, offline_uuid: uuid, occurred_at_ms: 1700000000000, payment_method: 'cash',
            provisional: false, pra_reporting_enabled: true, inventory_enabled: false, order_type: null, customer_credit: false,
            items: [{ name: 'Tea', quantity: 2, unit_price: 100, line_total: 200 }],
            totals: { subtotal: 200, discount_amount: 0, tax_amount: 32, total_amount: 232 },
            discount_type: 'percentage', discount_value: 0,
            customer_id: 71, customer_name: 'Synthetic customer', customer_phone: '03340000111',
        });
        const first = accept()(owner, sale('offline-uuid-00000001'));
        assert.strictEqual(first.status, 'accepted_local');
        assert.match(first.receipt.local_bill_number, /^DL-[A-F0-9]{8}-000001$/);
        assert.strictEqual(accept()(owner, sale('offline-uuid-00000001')).status, 'duplicate');
        store.close();
        store = new EventStore(options);
        const persisted = store.pending()[0].payload.sale;
        assert.strictEqual(persisted.customer_id, 71);
        assert.strictEqual(persisted.customer_phone, '03340000111');
        for (const sessionScope of [{ ...scope, user_id: '4' }, { ...scope, branch_id: '5' }]) {
            assert.deepStrictEqual(accept(sessionScope)(owner, {
                ...sale('offline-uuid-00000001'), scope: sessionScope,
            }), { ok: false, error: 'idempotency_conflict' });
        }
        assert.deepStrictEqual(accept()(owner, sale('offline-uuid-00000001')).receipt, first.receipt);
        assert.match(accept()(owner, sale('offline-uuid-00000002')).receipt.local_bill_number, /^DL-[A-F0-9]{8}-000002$/);
        assert.strictEqual(fs.readFileSync(path.join(root, 'events.ndjson')).includes(Buffer.from('Tea')), false);
        assert.strictEqual(accept()({}, sale('offline-uuid-00000003')).error, 'unauthorized');
        assert.strictEqual(accept()(owner, { ...sale('offline-uuid-00000004'), inventory_enabled: true }).error, 'unsupported_sale');
        const local = {...sale('offline-uuid-00000005'),pra_reporting_enabled:false};
        assert.strictEqual(accept()(owner,local).error,'unsupported_sale');
        assert.strictEqual(accept()(owner,{...local,payment_method:'card'},true).error,'unsupported_sale');
        assert.strictEqual(accept()(owner,local,true).receipt.label,'LOCAL / SYNC PENDING');
        assert.strictEqual(accept()(owner,local,true).status,'duplicate');
        assert.strictEqual(accept()(owner,{...local,customer_id:99},true).error,'idempotency_conflict');
        assert.strictEqual(store.pending().at(-1).payload.sale.counter_reporting,false);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('leaves authenticated corruption in place and refuses new writes', function () {
        const bad = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-bad-'));
        const initial = new EventStore(storeOptions(bad));
        initial.append(event('event-0002'));
        const file = path.join(bad, 'events.ndjson');
        const damaged = fs.readFileSync(file);
        damaged[damaged.length - 17] ^= 1;
        fs.writeFileSync(file, damaged);
        const store = new EventStore(storeOptions(bad));
        assert.strictEqual(store.status().read_only, true);
        assert.ok(store.status().corruption);
        assert.throws(() => store.append(event('event-0002')), (e) => e.code === 'store_read_only');
        assert.deepStrictEqual(fs.readFileSync(file), damaged, 'corrupt source must remain untouched');
        assert.strictEqual(fs.readdirSync(bad).some((n) => n.indexOf('.corrupt-') !== -1), false);
        fs.rmSync(bad, { recursive: true, force: true });
    });

    await it('recovers only an incomplete final frame by durable truncation', function () {
        const tornDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-torn-'));
        const first = new EventStore(storeOptions(tornDir));
        first.append(event('event-torn-1'));
        const file = path.join(tornDir, 'events.ndjson');
        const goodSize = fs.statSync(file).size;
        fs.appendFileSync(file, Buffer.from('PRAE\x02'));
        const recovered = new EventStore(storeOptions(tornDir));
        assert.strictEqual(recovered.status().read_only, false);
        assert.strictEqual(recovered.status().journal.recovered_tail_frames, 1);
        assert.strictEqual(fs.statSync(file).size, goodSize);
        assert.strictEqual(recovered.pending().length, 1);
        fs.rmSync(tornDir, { recursive: true, force: true });
    });

    await it('recovers a torn first encrypted-frame magic prefix', function () {
        for (let length = 1; length <= 3; length++) {
            const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-first-torn-'));
            const file = path.join(root, 'events.ndjson');
            fs.writeFileSync(file, Buffer.from('PRAE').subarray(0, length));
            const recovered = new EventStore(storeOptions(root, { allowPlaintextMigration: true }));
            assert.strictEqual(recovered.status().read_only, false, 'prefix length ' + length);
            assert.strictEqual(recovered.status().journal.recovered_tail_frames, 1);
            assert.strictEqual(fs.statSync(file).size, 0);
            fs.rmSync(root, { recursive: true, force: true });
        }
    });

    await it('imports valid v1 plaintext only with opt-in and atomically encrypts it', function () {
        const migrationDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-migrate-'));
        const data = { seq: 1, event: event('event-migrate-1') };
        const checksum = require('crypto').createHash('sha256').update(JSON.stringify(data)).digest('hex');
        const file = path.join(migrationDir, 'events.ndjson');
        fs.writeFileSync(file, JSON.stringify({ v: 1, data, checksum }) + '\n');
        const denied = new EventStore(storeOptions(migrationDir));
        assert.strictEqual(denied.status().read_only, true);
        assert.ok(fs.readFileSync(file, 'utf8').startsWith('{'), 'denied migration must not alter source');
        const migrated = new EventStore(storeOptions(migrationDir, { allowPlaintextMigration: true }));
        assert.strictEqual(migrated.status().read_only, false);
        assert.strictEqual(migrated.pending().length, 1);
        assert.strictEqual(fs.readFileSync(file).subarray(0, 4).toString(), 'PRAE');
        assert.strictEqual(migrated.status().journal.plaintext_migrations, 1);
        fs.rmSync(migrationDir, { recursive: true, force: true });
    });

    await it('enforces event, byte, and free-space caps with storage telemetry', function () {
        const capDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-cap-'));
        const capped = new EventStore(storeOptions(capDir, { maxEvents: 1 }));
        capped.append(event('event-cap-01'));
        assert.throws(() => capped.append(event('event-cap-02')), (e) => e.code === 'storage_full');
        assert.strictEqual(capped.status().storage_full, true);
        assert.strictEqual(capped.status().event_count, 1);

        const byteDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-byte-'));
        const byteCapped = new EventStore(storeOptions(byteDir, { maxBytes: 1 }));
        assert.throws(() => byteCapped.append(event('event-byte-1')), (e) => e.code === 'storage_full');

        const freeDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-free-'));
        const freeCapped = new EventStore(storeOptions(freeDir, {
            minFreeBytes: 1000,
            diskFreeBytes: () => 1000,
        }));
        assert.throws(() => freeCapped.append(event('event-free-1')), (e) => e.code === 'storage_full');
        assert.strictEqual(freeCapped.status().storage.free_bytes, 1000);
        fs.rmSync(capDir, { recursive: true, force: true });
        fs.rmSync(byteDir, { recursive: true, force: true });
        fs.rmSync(freeDir, { recursive: true, force: true });
    });

    await it('maps compaction disk exhaustion to a retriable storage-full error', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-compact-full-'));
        const store = new EventStore(storeOptions(root, { maxEvents: 1 }));
        store.append(event('event-cap-full-1'));
        store._compactInternal = function () {
            const error = new Error('disk quota');
            error.code = 'ENOSPC';
            throw error;
        };
        assert.throws(() => store.append(event('event-cap-full-2')), (e) => e.code === 'storage_full');
        assert.strictEqual(store.status().storage_full, true);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('compacts only expired sent events and preserves queued idempotency across restart', function () {
        const compactDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-compact-'));
        let clock = 10000;
        const options = storeOptions(compactDir, { now: () => clock, sentRetentionMs: 100 });
        const compacted = new EventStore(options);
        compacted.append(event('event-oldsent'));
        compacted.append(event('event-queued1'));
        compacted.markSent(['event-oldsent']);
        clock += 101;
        assert.strictEqual(compacted.compact(), 1);
        assert.strictEqual(compacted.status().event_count, 1);
        assert.strictEqual(compacted.append(event('event-queued1')).duplicate, true);
        const restarted = new EventStore(options);
        assert.deepStrictEqual(restarted.pending().map((item) => item.id), ['event-queued1']);
        assert.strictEqual(restarted.append(event('event-queued1')).duplicate, true);
        fs.rmSync(compactDir, { recursive: true, force: true });
    });

    await it('turns uncertain append faults read-only and recovers the torn tail on restart', function () {
        const faultDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-fault-'));
        const faulty = new EventStore(storeOptions(faultDir));
        const originalWrite = fs.writeSync;
        let failed = false;
        fs.writeSync = function (fd, buffer, offset, length) {
            if (!failed && Buffer.isBuffer(buffer) && buffer.subarray(0, 4).toString() === 'PRAE') {
                failed = true;
                originalWrite.call(fs, fd, buffer, offset, Math.max(1, Math.floor(length / 2)));
                throw new Error('injected disk fault');
            }
            return originalWrite.apply(fs, arguments);
        };
        try {
            assert.throws(() => faulty.append(event('event-fault-1')), (e) => e.code === 'store_read_only');
        } finally {
            fs.writeSync = originalWrite;
        }
        assert.strictEqual(faulty.status().read_only, true);
        const restarted = new EventStore(storeOptions(faultDir));
        assert.strictEqual(restarted.status().read_only, false);
        assert.strictEqual(restarted.status().event_count, 0);
        assert.strictEqual(restarted.status().journal.recovered_tail_frames, 1);
        fs.rmSync(faultDir, { recursive: true, force: true });
    });

    await it('creates authenticated encrypted same-install backups and restores through staging', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-backup-'));
        const source = path.join(root, 'source');
        const backupDir = path.join(root, 'backups');
        const store = new EventStore(storeOptions(source));
        store.append(event('event-backup-1'));
        const backup = createBackup({ store, encryptionKey: KEY, partition: 'partition-a', backupDir,
            now: () => 1700000000123, automatic: true, maxRetained: 2 });
        const wire = fs.readFileSync(backup.path);
        assert.strictEqual(wire.includes(KEY), false, 'backup must not contain raw encryption key');
        assert.strictEqual(wire.includes(Buffer.from('sale.created')), false, 'backup must not contain plaintext event');
        const target = path.join(root, 'restored');
        restoreBackup({ backupPath: backup.path, targetDir: target, encryptionKey: KEY, partition: 'partition-a' });
        const restored = new EventStore(storeOptions(target));
        assert.deepStrictEqual(restored.pending().map((item) => item.id), ['event-backup-1']);
        const existing = path.join(root, 'existing');
        fs.mkdirSync(existing); fs.writeFileSync(path.join(existing, 'keep'), 'unchanged');
        assert.throws(() => restoreBackup({ backupPath: backup.path, targetDir: existing, encryptionKey: KEY, partition: 'partition-a' }), /replace=true/);
        assert.strictEqual(fs.readFileSync(path.join(existing, 'keep'), 'utf8'), 'unchanged');
        assert.throws(() => restoreBackup({ backupPath: backup.path, targetDir: existing, encryptionKey: Buffer.alloc(32, 7), partition: 'partition-a', replace: true }), /validation|authentication/);
        assert.strictEqual(fs.readFileSync(path.join(existing, 'keep'), 'utf8'), 'unchanged');
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('recovers an interrupted restore without ever creating an empty target', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-restore-crash-'));
        const source = new EventStore(storeOptions(path.join(root, 'source')));
        source.append(event('event-restore-source'));
        const backup = createBackup({ store: source, encryptionKey: KEY, partition: 'restore-p', backupDir: path.join(root, 'backups'),
            now: () => 1700000000999, minFreeBytes: 0 });
        const target = path.join(root, 'target');
        const active = new EventStore(storeOptions(target));
        active.append(event('event-active'));
        assert.throws(() => restoreBackup({ backupPath: backup.path, targetDir: target, encryptionKey: KEY, partition: 'restore-p', replace: true,
            fault: (stage) => { if (stage === 'after_active_rename') { const e = new Error('simulated power loss'); e.code = 'restore_interrupted_for_test'; throw e; } } }));
        assert.strictEqual(fs.existsSync(target), false);
        assert.deepStrictEqual(recoverInterruptedRestore(target), { recovered: true, action: 'rollback_restored' });
        assert.deepStrictEqual(new EventStore(storeOptions(target)).pending().map((e) => e.id), ['event-active']);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('preflights backup reserve, retains active health, and avoids destination collisions', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-backup-space-'));
        const store = new EventStore(storeOptions(path.join(root, 'source')));
        store.append(event('event-space'));
        const options = { store, encryptionKey: KEY, partition: 'space-p', backupDir: path.join(root, 'backups'), now: () => 7,
            diskFreeBytes: () => 0, minFreeBytes: 1 };
        assert.throws(() => createBackup(options), /free space/);
        assert.strictEqual(store.readOnly, false);
        const good = createBackup(Object.assign({}, options, { diskFreeBytes: () => Number.MAX_SAFE_INTEGER, minFreeBytes: 0 }));
        assert.throws(() => createBackup(Object.assign({}, options, { backupPath: good.path, diskFreeBytes: () => Number.MAX_SAFE_INTEGER, minFreeBytes: 0 })), /already exists/);
        assert.strictEqual(good.backup_count, 1);
        assert.ok(good.backup_bytes > 0);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('preserves the last known-good automatic backup when replacement write fails', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-backup-fail-'));
        const store = new EventStore(storeOptions(path.join(root, 'source')));
        store.append(event('event-backup-safe'));
        const backupDir = path.join(root, 'backups');
        const first = createBackup({ store, encryptionKey: KEY, partition: 'safe-p', backupDir,
            automatic: true, maxRetained: 1, now: () => 1, minFreeBytes: 0 });
        const oldBytes = fs.readFileSync(first.path);
        const originalWrite = fs.writeSync;
        fs.writeSync = function (fd, buffer) {
            if (Buffer.isBuffer(buffer) && buffer.subarray(0, 8).toString() === 'PRABACK1') {
                const error = new Error('injected full disk');
                error.code = 'ENOSPC';
                throw error;
            }
            return originalWrite.apply(fs, arguments);
        };
        try {
            assert.throws(() => createBackup({ store, encryptionKey: KEY, partition: 'safe-p', backupDir,
                automatic: true, maxRetained: 1, now: () => 2, minFreeBytes: 0 }), (e) => e.code === 'ENOSPC');
        } finally {
            fs.writeSync = originalWrite;
        }
        assert.deepStrictEqual(fs.readFileSync(first.path), oldBytes);
        assert.deepStrictEqual(fs.readdirSync(backupDir).filter((name) => name.endsWith('.prab')),
            [path.basename(first.path)]);
        fs.rmSync(root, { recursive: true, force: true });
    });

    await it('leaves the active store reserve plus room for the next offline write', function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-backup-headroom-'));
        let free = 16 * 1024 * 1024;
        const sourceDir = path.join(root, 'source');
        const store = new EventStore(storeOptions(sourceDir, {
            minFreeBytes: 4096,
            diskFreeBytes: function () { return free; },
        }));
        store.append(event('event-headroom-1'));
        const backup = createBackup({
            store,
            encryptionKey: KEY,
            partition: 'headroom-p',
            backupDir: path.join(root, 'backups'),
            diskFreeBytes: function () { return free; },
            minFreeBytes: 4096,
            operationalMarginBytes: 1024 * 1024,
        });
        free -= backup.backup_bytes;
        assert.doesNotThrow(() => store.append(event('event-headroom-2')));

        fs.rmSync(path.join(root, 'backups'), { recursive: true, force: true });
        fs.mkdirSync(path.join(root, 'backups'));
        free = backup.backup_bytes + store.minFreeBytes + 1024 * 1024;
        assert.throws(() => createBackup({
            store,
            encryptionKey: KEY,
            partition: 'headroom-p',
            backupDir: path.join(root, 'backups'),
            diskFreeBytes: function () { return free; },
            minFreeBytes: store.minFreeBytes,
            operationalMarginBytes: 1024 * 1024,
        }), /free space/);
        fs.rmSync(root, { recursive: true, force: true });
    });

    function confirmation(wire, reject = () => false) {
        const ids = wire.events.map(e => e.event_id);
        return {
            ok: true, received_count: ids.length, stored_count: ids.length, duplicate_count: 0,
            acknowledged_ids: ids.filter(id => !reject(id)),
            results: ids.map(event_id => ({ event_id, status: reject(event_id) ? 'rejected' : 'accepted' })),
            rejected: ids.filter(reject).map(event_id => ({ event_id, error: 'projection_rejected' })),
        };
    }

    await it('invalid confirmations never partially consume or rotate a flight', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-invalid-'));
        try {
            const store = new EventStore(storeOptions(root));
            const ids = ['event-1111', 'event-2222', 'event-3333'];
            ids.forEach(id => store.append(event(id)));
            for (const corrupt of [
                r => { r.ok = false; }, r => { delete r.ok; }, r => { r.results.pop(); },
                r => { r.received_count++; }, r => { r.duplicate_count++; },
                r => { r.acknowledged_ids.push('event-3333'); },
                r => { r.acknowledged_ids.push(ids[0]); },
                r => { r.acknowledged_ids.push(ids[1]); },
                r => { r.results[0].status = 'retryable'; },
                r => { r.results[0].event_id = [ids[0]]; },
                r => { r.results.push(r.results[0]); },
                r => { r.rejected[0].error = 'unknown'; },
                r => { r.rejected[0].event_id = ids[2]; },
                r => { r.rejected = []; }, r => { r.acknowledged_ids = []; },
            ]) {
                const client = new CloudSyncClient({ store, deviceUid: 'device-1', batchSize: 2,
                    request: async wire => {
                        const reply = confirmation(wire, id => id === ids[1]);
                        corrupt(reply);
                        return reply;
                    } });
                assert.strictEqual((await client.sync()).ok, false, String(corrupt));
                assert.deepStrictEqual(store.pending(10).map(e => e.id), ids);
                assert.strictEqual(store.status().rejected_count, 0);
                assert.strictEqual(client.afterId, null);
            }
        } finally { fs.rmSync(root, { recursive: true, force: true }); }
    });

    await it('partial confirmation settles only proven sale and rejection, replaying the same KOT after restart', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-partial-'));
        try {
            let store = new EventStore(storeOptions(root));
            const sale = event('sale-0001'), rejected = event('sale-0002');
            const kot = { ...event('print-001'), type: 'print.completed', payload: { job_id: 'kot:order-1' } };
            [sale, rejected, kot].forEach(e => store.append(e));
            const flights = [], projected = new Map();
            const request = async wire => {
                flights.push(wire);
                const reply = confirmation(wire, id => id === rejected.id);
                for (const e of wire.events) {
                    if (e.event_id !== rejected.id && !projected.has(e.idempotency_key)) {
                        projected.set(e.idempotency_key, e.event_id);
                    }
                }
                if (flights.length === 1) {
                    reply.acknowledged_ids.pop();
                    reply.results.pop();
                } else if (flights.length === 2) {
                    reply.duplicate_count = 1;
                    reply.stored_count = 0;
                }
                return reply;
            };
            const client = () => new CloudSyncClient({ store, deviceUid: 'device-1', request });
            const partial = await client().sync();
            assert.strictEqual(partial.sent, 1);
            assert.strictEqual(partial.ok, false);
            assert.strictEqual(store.outboxState(sale.id).state, 'sent');
            assert.strictEqual(store.outboxState(rejected.id).state, 'rejected');
            store.append(event('sale-0003'));
            store = new EventStore(storeOptions(root));
            assert.strictEqual((await client().sync()).sent, 1);
            assert.deepStrictEqual(flights[1].events, [flights[0].events[2]]);
            assert.strictEqual((await client().sync()).sent, 1);
            assert.deepStrictEqual([...projected.values()], [sale.id, kot.id, 'sale-0003']);
            assert.strictEqual(store.status().pending_count, 0);
            assert.strictEqual(store.status().rejected_count, 1);
        } finally { fs.rmSync(root, { recursive: true, force: true }); }
    });

    await it('two counters with overlapping event IDs independently recover an unconfirmed sale', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-counters-'));
        try {
            const devices = ['device-1', 'device-2'];
            const open = id => new EventStore(storeOptions(path.join(root, id)));
            const stores = devices.map(open);
            const saved = new Set();
            const clients = devices.map((deviceUid, i) => {
                const row = event('sale-0001');
                row.scope.device_id = deviceUid;
                stores[i].append(row);
                return new CloudSyncClient({ store: stores[i], deviceUid, request: async wire => {
                    const e = wire.events[0];
                    assert.strictEqual(e.scope.device_id, wire.device_uid);
                    saved.add(wire.device_uid + '/' + e.idempotency_key);
                    if (i === 0) throw new Error('timeout');
                    return confirmation(wire);
                } });
            });
            const results = await Promise.all(clients.map(client => client.sync()));
            assert.deepStrictEqual(results.map(r => r.ok), [false, true]);
            assert.deepStrictEqual(devices.map(id => open(id).status().pending_count), [1, 0]);
            const retry = new CloudSyncClient({ store: open(devices[0]), deviceUid: devices[0],
                request: async wire => {
                    saved.add(wire.device_uid + '/' + wire.events[0].idempotency_key);
                    return { ...confirmation(wire), stored_count: 0, duplicate_count: 1 };
                } });
            assert.strictEqual((await retry.sync()).sent, 1);
            assert.strictEqual(saved.size, 2);
            assert.deepStrictEqual(devices.map(id => open(id).status().pending_count), [0, 0]);
        } finally { fs.rmSync(root, { recursive: true, force: true }); }
    });

    await it('reopens the exact lost batch before later sales and reuses the original projection', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-replay-'));
        try {
            let store = new EventStore(storeOptions(root));
            const sales = new Map(), flights = [];
            const request = async wire => {
                flights.push(wire);
                const reply = confirmation(wire);
                for (const e of wire.events) {
                    if (!sales.has(e.idempotency_key)) sales.set(e.idempotency_key, sales.size + 1);
                }
                if (flights.length === 1) throw new Error('timeout');
                if (flights.length === 2) return null;
                reply.results = wire.events.map(e => ({ event_id: e.event_id, status: 'projected',
                    transaction_id: sales.get(e.idempotency_key) }));
                return reply;
            };
            const client = () => new CloudSyncClient({ store, deviceUid: 'device-1', request });
            store.append(event('event-1111'));
            assert.strictEqual((await client().sync()).ok, false);
            store.append(event('event-2222'));
            store.allocateLocalSaleSequence();
            store.setGeneration(2);
            store = new EventStore(storeOptions(root));
            assert.strictEqual((await client().sync()).ok, false);
            store = new EventStore(storeOptions(root));
            assert.strictEqual((await client().sync()).sent, 1);
            assert.deepStrictEqual(flights[1], flights[0]);
            assert.deepStrictEqual(flights[2], flights[0]);
            assert.strictEqual(store.syncResult('event-1111').transaction_id, 1);
            assert.strictEqual((await client().sync()).sent, 1);
            assert.strictEqual(sales.size, 2);
            assert.strictEqual(store.status().pending_count, 0);
        } finally { fs.rmSync(root, { recursive: true, force: true }); }
    });

    await it('coalesces concurrent cloud drains into one request', async function () {
        const syncDir = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-sync-'));
        const store = new EventStore(storeOptions(syncDir));
        store.append(event('event-0003'));
        store.append(event('event-0004'));
        let calls = 0;
        let wire = null;
        const client = new CloudSyncClient({
            store,
            deviceUid: 'dev-test-1',
            request: async (body) => {
                calls++;
                await new Promise((resolve) => setTimeout(resolve, 15));
                wire = body;
                const reply = confirmation(body, id => id === body.events[1].event_id);
                Object.assign(reply.results[0], { status: 'projected',
                    transaction_id: 91, invoice_number: 'P-091', pra_status: 'pending' });
                return reply;
            },
        });
        const [a, b] = await Promise.all([client.sync(), client.sync()]);
        assert.strictEqual(calls, 1);
        assert.strictEqual(a.sent, 1);
        assert.strictEqual(b.sent, 1);
        assert.deepStrictEqual(wire, {
            version: 1,
            device_uid: 'dev-test-1',
            events: [
                { event_id: 'event-0003', event_type: 'sale.created', occurred_at: '2023-11-14T22:13:20.000Z', idempotency_key: 'idem-event-0003',
                    scope: { company_id: 'company-1', branch_id: 'branch-1', device_id: 'device-1', user_id: 'user-1' }, payload: { sale_id: 12 } },
                { event_id: 'event-0004', event_type: 'sale.created', occurred_at: '2023-11-14T22:13:20.000Z', idempotency_key: 'idem-event-0004',
                    scope: { company_id: 'company-1', branch_id: 'branch-1', device_id: 'device-1', user_id: 'user-1' }, payload: { sale_id: 12 } },
            ],
        });
        assert.strictEqual(store.status().pending_count, 0, 'terminal rejection must not poison later queue progress');
        assert.strictEqual(store.status().rejected_count, 1);
        assert.deepStrictEqual(store.syncResult('event-0003'), {
            event_id: 'event-0003', status: 'projected', transaction_id: 91,
            invoice_number: 'P-091', pra_status: 'pending',
        });
        assert.deepStrictEqual(store.syncResult('event-0004'), {
            event_id: 'event-0004', error: 'projection_rejected',
        }, 'a terminal rejection must be durably visible without retrying');
        const restarted = new EventStore(storeOptions(syncDir));
        assert.strictEqual(restarted.syncResult('event-0003').transaction_id, 91,
            'cloud mapping must survive restart without changing local identity');
        fs.rmSync(syncDir, { recursive: true, force: true });
    });
    await it('never drains until the heartbeat gate registers this company/device', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-gated-sync-'));
        const store = new EventStore(storeOptions(root));
        store.append(event('event-gated-sync'));
        let calls = 0;
        const client = new CloudSyncClient({
            store, deviceUid: 'device-1',
            request: async function (wire) {
                calls++;
                return confirmation(wire);
            },
        });
        const config = { companyId: 'company-1', deviceUid: 'device-1' };
        if (heartbeatAllowsCore(config, { local_core: false })) await client.sync();
        assert.strictEqual(calls, 0);
        if (heartbeatAllowsCore(config, {
            local_core: { enabled: true, device_registered: true, company_id: 'company-1', device_uid: 'device-1' },
        })) await client.sync();
        assert.strictEqual(calls, 1);
        assert.strictEqual(store.pending().length, 0);
        fs.rmSync(root, { recursive: true, force: true });
    });
    await it('terminal poison events do not block later projected events and survive restart', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-poison-'));
        const store = new EventStore(storeOptions(root));
        for (let i = 0; i < 101; i++) store.append(event('poison-' + String(i).padStart(4, '0')));
        const client = new CloudSyncClient({
            store, deviceUid: 'device-1',
            request: async wire => confirmation(wire, id => !id.endsWith('0100')),
        });
        await client.sync();
        assert.strictEqual(store.status().rejected_count, 100);
        assert.strictEqual(store.status().pending_count, 1);
        await client.sync();
        assert.strictEqual(store.status().pending_count, 0);
        assert.strictEqual(new EventStore(storeOptions(root)).status().rejected_count, 100);
        fs.rmSync(root, { recursive: true, force: true });
    });
    await it('a full durable review batch cannot starve later signed events', async function () {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'local-core-review-rotation-'));
        try {
            const store = new EventStore(storeOptions(root));
            const { signWireEvent } = require('../src/local-core/lease-chain');
            const secret = Buffer.alloc(32, 7).toString('base64url');
            const hashes = ['0'.repeat(64)];
            for (let sequence = 1; sequence <= 101; sequence++) {
                const e = event('signed-review-' + sequence);
                e.type = 'order.updated';
                e.payload = { schema: 'local-core.order.v1', command_type: 'order.line.add',
                    aggregate_id: 'aggregate-' + sequence, aggregate_revision: 1, data: {} };
                const signed = signWireEvent({
                    event_id: e.id, event_type: e.type, occurred_at: new Date(e.at_ms).toISOString(),
                    idempotency_key: e.idempotency_key, scope: e.scope, payload: e.payload,
                }, { signing_secret: secret, lease_id: 1, next_sequence: sequence, prev_hash: hashes[sequence - 1] });
                e.scope_lease_id = 1;
                e.scope_lease = 'synthetic-test-lease';
                e.lease_chain = { lease_id: 1, sequence, prev_hash: signed.prev_hash, signature: signed.signature };
                hashes[sequence] = signed.chain_hash;
                store.append(e);
            }
            const sequencesSeen = [];
            let persistedThrough = 0;
            let resolved = false;
            const client = new CloudSyncClient({
                store, batchSize: 100, deviceUid: 'device-1',
                request: async (wire) => {
                    const sequences = wire.events.map((e) => e.lease_chain.sequence);
                    sequencesSeen.push(sequences);
                    sequences.forEach((sequence, i) => {
                        if (i) assert.ok(sequence > sequences[i - 1], 'must not reorder signed event sequences');
                        assert.ok(sequence <= persistedThrough + 1, 'must not skip an unpersisted lease sequence');
                        const e = wire.events[i];
                        assert.strictEqual(e.lease_chain.prev_hash, hashes[sequence - 1]);
                        const verified = signWireEvent(e, { signing_secret: secret, lease_id: 1,
                            next_sequence: sequence, prev_hash: hashes[sequence - 1] });
                        assert.strictEqual(e.lease_chain.signature, verified.signature);
                        persistedThrough = Math.max(persistedThrough, sequence);
                    });
                    if (sequencesSeen.length === 1) throw new Error('synthetic response lost after inbox persistence');
                    const projected = (e) => resolved || e.lease_chain.sequence === 101;
                    const results = wire.events.map((e) => ({ event_id: e.event_id,
                        status: projected(e) ? 'projected' :
                            (['pending-domain', 'reconciliation-required', 'blocked-dependency'][e.lease_chain.sequence % 3]) }));
                    if (sequencesSeen.length === 2) results.pop(); // 100th is not proven to the client.
                    return { ...confirmation(wire), acknowledged_ids: wire.events.filter(projected).map((e) => e.event_id), results };
                },
            });
            assert.strictEqual((await client.sync()).ok, false);
            assert.strictEqual((await client.sync()).error, 'partial_cloud_confirmation');
            assert.strictEqual((await client.sync()).sent, 0);
            const head = Array.from({ length: 100 }, (_, i) => i + 1);
            assert.deepStrictEqual(sequencesSeen, [head, head, head],
                'lost or incomplete results must not advance the cursor');
            assert.strictEqual((await client.sync()).sent, 1);
            assert.deepStrictEqual(sequencesSeen[3], [101]);
            assert.strictEqual(store.status().pending_count, 100);
            assert.strictEqual(store.status().rejected_count, 0);
            assert.strictEqual(store.syncResult('signed-review-101').status, 'projected');
            resolved = true;
            assert.strictEqual((await client.sync()).sent, 100);
            assert.deepStrictEqual(sequencesSeen[4], head, 'retry the head in a separate ascending batch');
            assert.strictEqual(store.status().pending_count, 0);
        } finally {
            fs.rmSync(root, { recursive: true, force: true });
        }
    });
    fs.rmSync(dir, { recursive: true, force: true });
    console.log(passed + ' passed' + (process.exitCode ? ' — WITH FAILURES' : ''));
    process.exit(process.exitCode || 0);
})();
