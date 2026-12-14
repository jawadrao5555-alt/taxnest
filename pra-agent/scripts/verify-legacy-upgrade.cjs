'use strict';
// Run against the installed package on the Windows PR runner. No network or printer.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const [phase, archive, profile, version] = process.argv.slice(2);
const dest = path.join(process.env.RUNNER_TEMP, 'installed-legacy-' + phase);
require('@electron/asar').extractAll(archive, dest);
const manifest = require(path.join(dest, 'package.json'));
assert.equal(manifest.version, version);
assert.equal(manifest.productName, path.basename(profile));
assert.equal(manifest.name, 'taxnest-pra-agent-win7-pilot');
const core = path.join(dest, 'src', 'local-core');
const { EventStore } = require(path.join(core, 'event-store'));
const { CloudSyncClient } = require(path.join(core, 'cloud-sync'));
const deviceUid = 'dev-' + '4'.repeat(24);
const config = { companyId: 'company-1', apiKey: 'fixture-only', serverUrl: 'https://example.invalid', receiptPrinter: 'Fixture' };
const file = path.join(profile, 'config.json');
const pairing = { deviceUid, config };
if (phase === 'seed') {
    assert.deepEqual(JSON.parse(fs.readFileSync(file, 'utf8')), { deviceUid });
    fs.writeFileSync(file, JSON.stringify(pairing));
}
assert.deepEqual(JSON.parse(fs.readFileSync(file, 'utf8')), pairing);
const partition = crypto.createHash('sha256').update(config.companyId + '\n' + deviceUid).digest('hex');
const root = path.join(profile, 'local-core');
const keyFile = path.join(root, 'fixture.key');
if (phase === 'seed') {
    fs.mkdirSync(root, { recursive: true });
    fs.writeFileSync(keyFile, crypto.randomBytes(32), { flag: 'wx' });
}
const authorityScope = { company_id: config.companyId, device_id: deviceUid };
const open = () => new EventStore({ dataDir: path.join(root, partition),
    encryptionKey: fs.readFileSync(keyFile), authorityScope });
const events = ['sale.created', 'kot.created', 'print.completed'].map((type, i) => ({
    v: 1, id: 'legacy-000' + i, idempotency_key: 'idem-legacy-000' + i,
    scope: { ...authorityScope, user_id: 'user-1', branch_id: 'branch-1' },
    type, at_ms: 1700000000000 + i,
    payload: [{ sale_id: 12 }, { kot_id: 'order-1' }, { job_id: 'kot:order-1' }][i],
}));
async function verify() {
    const store = open();
    assert.ok(!store.readOnly);
    for (const event of events) assert.equal(store.append(event).duplicate, phase !== 'seed');
    if (phase === 'reinstall') return assert.deepEqual(store.pending(10), []);
    assert.deepEqual(store.pending(10), events);
    if (phase === 'seed') return;
    const projected = new Set();
    let original;
    const request = async wire => {
        const ids = wire.events.map(e => e.event_id);
        assert.deepEqual(ids, events.map(e => e.id));
        const before = projected.size;
        wire.events.forEach(e => projected.add(e.idempotency_key));
        if (!original) {
            original = wire.events;
            throw new Error('lost response after acceptance');
        }
        assert.deepEqual(wire.events, original);
        const stored = projected.size - before;
        return { ok: true, received_count: ids.length, stored_count: stored,
            duplicate_count: ids.length - stored, acknowledged_ids: ids, rejected: [],
            results: ids.map(event_id => ({ event_id, status: 'accepted' })) };
    };
    const sync = s => new CloudSyncClient({ store: s, deviceUid, request }).sync();
    assert.equal((await sync(store)).ok, false);
    assert.deepEqual(open().pending(10), events);
    assert.equal((await sync(open())).sent, events.length);
    assert.equal(projected.size, events.length);
    assert.deepEqual(open().pending(10), []);
}
verify().then(() => console.log('Legacy installed package passed', version, phase))
    .catch(err => { console.error(err); process.exitCode = 1; });
