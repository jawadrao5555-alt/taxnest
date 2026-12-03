'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { createServer } = require('node:http');
const { setupDeviceId, setupPort, sendSetupHeartbeat } = require('../src/connect-lab-setup');
const { imsReceipt } = require('../src/connect-ims-receipt');
const { printSandboxAcknowledgement } = require('../src/connect-receipt-print');

const device = 'dev-' + 'ab'.repeat(12);
const setup = 'tn_lab_setup_' + 'ae'.repeat(32);
const receipt = { reference: '28bd21e0-bee3-43c4-b03e-fdb936b75e08', service: 'fbr_pos', environment: 'sandbox',
    status: 'ims_local_accepted', central_verification: 'unknown', reported: false, fiscal_number: 'QA-123456', qr_payload: 'QA-123456' };

test('setup validates the native install identity and sends only a bounded OFF heartbeat', async t => {
    assert.equal(setupDeviceId(device), '895ef34b-6fc8-544d-b220-902023cc3ae7');
    assert.equal(setupDeviceId('foreign-id'), null);
    for (const url of ['https://taxnest.pk/api/agent', 'http://localhost:8080/api/agent', 'http://127.0.0.1:1234/api/agent?x']) {
        assert.equal(setupPort(url), null);
    }
    let calls = 0;
    const http = createServer(async (req, res) => {
        calls++;
        assert.equal(req.url, '/api/connect/v1/lab-setup/heartbeat');
        assert.equal(req.headers.authorization, 'Bearer ' + setup);
        let body = ''; for await (const part of req) body += part;
        assert.deepEqual(JSON.parse(body), { device_uid: setupDeviceId(device) });
        if (calls === 1) return res.end(JSON.stringify({ status: 'setup_seen', environment: 'sandbox', fiscal_dispatch: 'off' }));
        if (calls === 2) return res.writeHead(307, { location: '/never-follow' }).end();
        res.end('x'.repeat(1100));
    });
    await new Promise(resolve => http.listen(0, '127.0.0.1', resolve)); t.after(() => http.close());
    const url = 'http://127.0.0.1:' + http.address().port + '/api/agent';
    assert.equal(await sendSetupHeartbeat(url, device, setup.replace('lab_setup', 'sandbox')), false);
    assert.equal(await sendSetupHeartbeat(url, device, setup), true);
    assert.equal(await sendSetupHeartbeat(url, device, setup), false);
    assert.equal(await sendSetupHeartbeat(url, device, setup), false);
    assert.equal(calls, 3);
});

test('inconsistent fiscal evidence cannot produce a printable receipt', () => {
    for (const changes of [{ status: 'verification_pending' }, { central_verification: 'verified' }, { reported: true },
        { qr_payload: '<img>' }, { environment: 'production' }, { service: 'pra' }, { fiscal_number: ' TEST' }]) {
        assert.equal(imsReceipt({ ...receipt, ...changes }), null);
    }
    assert.equal(imsReceipt({ ...receipt, reported: true, central_verification: 'verified' }).reported, true);
});

test('manual print recovers evidence for one ID and targets only its configured printer with QR from that evidence', async () => {
    const calls = [], printer = 'Counter A';
    const deps = { id: 'EXT-1', scopeActive: () => true, printer,
        recover: async id => { calls.push(['get', id]); return { status: 200, body: receipt }; },
        printers: async () => [{ name: printer }], confirm: async (p, id) => { calls.push(['confirm', p, id]); return true; },
        qr: async value => { calls.push(['qr', value]); return 'data:image/png;base64,YQ=='; },
        print: async (html, name, kind) => {
            assert.match(html, /Sandbox IMS acknowledgement/); assert.match(html, /QA-123456/);
            assert.match(html, /Central verification: unknown/); calls.push(['print', name, kind]); return { success: true };
        } };
    assert.equal(await printSandboxAcknowledgement(deps), 'sent_to_printer');
    assert.deepEqual(calls, [['get', 'EXT-1'], ['confirm', printer, 'EXT-1'], ['qr', 'QA-123456'], ['print', printer, 'bill']]);
    const noPrint = { ...deps, print: () => assert.fail('No printer call permitted') };
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, id: '<script>' }), 'unavailable');
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, printers: async () => [] }), 'printer_unavailable');
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, confirm: async () => false }), 'cancelled');
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, recover: async () => ({ status: 200, body: { ...receipt, qr_payload: '' } }) }), 'no_acknowledgement');
    let active = true;
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, scopeActive: () => active,
        confirm: async () => { active = false; return true; } }), 'unavailable');
});
