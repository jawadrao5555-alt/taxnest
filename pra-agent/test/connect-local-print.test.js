'use strict';

const assert = require('node:assert/strict');
const { randomBytes } = require('node:crypto');
const { createServer, request } = require('node:http');
const test = require('node:test');
const { startConnectLocalCapabilities } = require('../src/connect-local-capabilities');

const token = 'tn_local_' + randomBytes(32).toString('hex');
const sandboxToken = 'tn_sandbox_' + randomBytes(32).toString('hex');
const device = 'dev-' + 'ba'.repeat(12);
const base = '/connect/local/v1/invoices/ims';
const original = 'QA-PRINT-001';
const idHeader = { 'x-connect-external-invoice-id': original };
const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

function begin(server, { method = 'POST', path = base + '/print', headers = idHeader, body } = {}) {
    let req;
    const response = new Promise((resolve, reject) => {
        req = request({ hostname: '127.0.0.1', port: server.address().port, method, path,
            headers: { authorization: 'Bearer ' + token, ...(body ? { 'content-length': Buffer.byteLength(body) } : {}), ...headers } }, res => {
            const chunks = []; res.on('data', part => chunks.push(part));
            res.on('end', () => resolve({ status: res.statusCode, body: JSON.parse(Buffer.concat(chunks)) }));
        });
        req.on('error', reject); req.end(body);
    });
    return { req, response };
}
const call = (s, options) => begin(s, options).response;
async function setup(t, { printReceipt, recovery = true, readState = () => ({ paired: true, running: true }), upstream } = {}) {
    const api = createServer(upstream || ((req, res) => {
        assert.equal(req.method, 'GET');
        assert.equal(req.url, '/api/connect/v1/capabilities');
        res.end('{}');
    }));
    await new Promise(resolve => api.listen(0, '127.0.0.1', resolve));
    const agentUrl = 'http://127.0.0.1:' + api.address().port + '/api/agent';
    const intake = { agentUrl, sandboxToken, ...(recovery ? { imsDeviceUid: device, imsCompanyId: '29' } : {}) };
    const s = await startConnectLocalCapabilities({ enabled: true, token, readState, intake, printReceipt });
    t.after(async () => { await Promise.all([s, api].map(server => new Promise(resolve => server.close(resolve)))); });
    return { server: s, intake };
}

test('a third-party print request requires explicit print enablement and a scoped IMS recovery installation', async t => {
    for (const config of [{}, { recovery: false, printReceipt: () => assert.fail('unpaired print') }]) {
        const { server } = await setup(t, config);
        assert.equal((await call(server)).status, 404);
        assert.equal((await call(server, { method: 'GET', path: '/connect/local/v1/capabilities' })).body.sandbox_ims_print_supported, undefined);
    }
});

test('bodyless sandbox print is authenticated, address-bound and accepts only the original external ID', async t => {
    let ready = true; const calls = [];
    const { server } = await setup(t, { printReceipt: async (id, signal) => {
        calls.push(id); assert.equal(signal.aborted, false);
        return 'sent_to_printer';
    }, readState: () => ({ paired: ready, running: true }) });
    assert.equal((await call(server, { method: 'GET', path: '/connect/local/v1/capabilities' })).body.sandbox_ims_print_supported, true);
    for (const [options, code] of [
        [{ method: 'GET' }, 404], [{ path: base + '/print?invoice=QA-123' }, 404],
        [{ headers: { ...idHeader, authorization: 'Bearer ' + sandboxToken } }, 401],
        [{ headers: { ...idHeader, authorization: 'Bearer native-agent' } }, 401],
        [{ headers: { ...idHeader, origin: 'http://example.invalid' } }, 403],
        [{ headers: { ...idHeader, 'x-forwarded-for': '127.0.0.1' } }, 403],
        [{ headers: {} }, 422], [{ headers: { 'x-connect-external-invoice-id': [original, 'SECOND'] } }, 422],
        [{ headers: { 'x-connect-external-invoice-id': ' ' } }, 422],
        [{ body: '{"printer":"other","fiscal_number":"caller"}' }, 400],
    ]) assert.equal((await call(server, options)).status, code);
    ready = false; assert.equal((await call(server)).status, 503);
    assert.equal(calls.length, 0);
    ready = true; assert.deepEqual(await call(server), { status: 200, body: { print_status: 'sent_to_printer' } });
    assert.deepEqual(calls, [original]);
});

test('print responses expose only allowlisted outcomes and disconnect cancels an unconfirmed local request', async t => {
    let value; let started, cancelled;
    const start = new Promise(resolve => { started = resolve; });
    const cancel = new Promise(resolve => { cancelled = resolve; });
    const { server } = await setup(t, { printReceipt: async (_id, signal) => {
        if (value === 'wait') {
            started();
            await new Promise(resolve => signal.addEventListener('abort', resolve, { once: true }));
            cancelled(); return 'cancelled';
        }
        if (value === 'throws') throw new Error('private');
        return value;
    } });
    for (const [result, code, status] of [['cancelled', 409, 'cancelled'], ['no_acknowledgement', 409, 'no_acknowledgement'],
        ['unavailable', 503, 'unavailable'], ['printer_unavailable', 503, 'printer_unavailable'],
        ['print_outcome_unknown', 502, 'print_outcome_unknown'], ['private-raw-job', 502, 'print_outcome_unknown'],
        ['throws', 502, 'print_outcome_unknown']]) {
        value = result;
        assert.deepEqual(await call(server), { status: code, body: { print_status: status } });
    }
    value = 'wait';
    const pending = begin(server);
    const disconnected = assert.rejects(pending.response);
    await start;
    pending.req.destroy();
    await Promise.all([disconnected, cancel]);
});

test('third-party original and reprint each need a separate operator confirmation, matching final scoped recovery and exact queue', async t => {
    const { createConnectReceiptPrinter } = require('../src/connect-print-controller');
    const { makeSandboxIntakeRelay } = require('../src/connect-local-relay');
    const receipt = { reference: '28bd21e0-bee3-43c4-b03e-fdb936b75e08', service: 'fbr_pos', environment: 'sandbox',
        status: 'ims_local_accepted', central_verification: 'unknown', reported: false, fiscal_number: 'IMS-123456', qr_payload: 'IMS-123456' };
    const paired = {}; let accepted = receipt, hook, relay, dialogs = 0, blocked = false, reads = 0;
    const copies = [];
    const handle = createConnectReceiptPrinter({
        getScope: () => paired, scopeActive: value => value === paired, getPrinter: () => 'Assigned Counter',
        recover: (value, id) => { assert.equal(value, paired); return relay.send('GET', { recoveryId: id, ims: true }); },
        printers: async () => [{ name: 'Assigned Counter' }, { name: 'Other Counter' }],
        qr: async value => { assert.equal(value, receipt.qr_payload); return 'data:image/png;base64,' + png; },
        confirm: async (name, id, signal, fromLocal) => {
            assert.equal(name, 'Assigned Counter'); assert.equal(id, original);
            assert.equal(fromLocal, true); assert.equal(signal.aborted, false); dialogs++; return true;
        },
        print: async (html, name, kind, recheck) => {
            assert.equal(kind, 'bill'); assert.equal(name, 'Assigned Counter');
            await hook?.();
            if (!await recheck(name)) return { success: false, preSpool: true };
            copies.push(html); return { success: true };
        },
    });
    const { server, intake } = await setup(t, { printReceipt: (id, signal) => handle(id, signal, true), upstream: (req, res) => {
        reads++; assert.equal(req.method, 'GET'); assert.equal(req.url, '/api/connect/v1/invoices/recovery');
        assert.equal(req.headers['x-connect-external-invoice-id'], original);
        assert.equal(req.headers['x-connect-company-id'], '29'); assert.equal(req.headers['x-connect-device-uid'], device);
        assert.equal(req.headers.authorization, 'Bearer ' + sandboxToken);
        if (blocked) return res.writeHead(401).end('{}');
        res.end(JSON.stringify(accepted));
    } });
    relay = makeSandboxIntakeRelay(intake);
    for (let i = 0; i < 2; i++) assert.equal((await call(server)).body.print_status, 'sent_to_printer');
    assert.equal(copies.length, 2); assert.equal(copies[0], copies[1]);
    assert.match(copies[0], /IMS-123456/); assert.match(copies[0], /Central verification: unknown/);
    assert.equal(dialogs, 2); assert.equal(reads, 4);
    hook = async () => { blocked = true; }; // Rotation/revocation between operator approval and driver call.
    assert.equal((await call(server)).body.print_status, 'no_acknowledgement');
    assert.equal(copies.length, 2); assert.equal(dialogs, 3);
    blocked = false; hook = async () => { accepted = { ...receipt, reference: 'b06c4eb0-e625-40a0-8918-b0352a2b20a4' }; };
    assert.equal((await call(server)).body.print_status, 'no_acknowledgement');
    assert.equal(copies.length, 2); assert.equal(dialogs, 4);
    // An existing request owns the dialog/queue; another request cannot piggyback its confirmation.
    let release, entered;
    const waiting = new Promise(r => { entered = r; });
    hook = () => { entered(); return new Promise(r => { release = r; }); };
    const first = call(server); await waiting;
    assert.equal((await call(server)).body.print_status, 'unavailable');
    release(); assert.equal((await first).body.print_status, 'sent_to_printer'); assert.equal(copies.length, 3);
    accepted = { ...receipt, status: 'verification_pending', fiscal_number: null, qr_payload: null };
    assert.equal((await call(server)).body.print_status, 'no_acknowledgement');
    assert.equal(copies.length, 3); assert.equal(dialogs, 5);
});
