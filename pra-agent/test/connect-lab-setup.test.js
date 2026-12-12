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
const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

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
    // Old relays can return consistent central flags without producing any original authority proof.
    // Only the locally verified fiscal marks survive that legacy response.
    assert.deepEqual(imsReceipt({ ...receipt, reported: true, central_verification: 'verified' }), receipt);
});

test('manual print recovers evidence for one ID and targets only its configured printer with QR from that evidence', async () => {
    const calls = [], printer = 'Counter A';
    const deps = { id: 'EXT-1', scopeActive: () => true, printer,
        recover: async id => { calls.push(['get', id]); return { status: 200, body: receipt }; },
        printers: async () => [{ name: printer }], confirm: async (p, id) => { calls.push(['confirm', p, id]); return true; },
        qr: async value => { calls.push(['qr', value]); return 'data:image/png;base64,' + png; },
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
    for (const image of ['data:image/png;base64,YQ==', 'data:image/png;base64,' + 'A'.repeat(65536),
        'data:image/svg+xml;base64,' + png, 'data:image/png;base64,' + png + 'A']) {
        assert.equal(await printSandboxAcknowledgement({ ...noPrint, qr: async () => image }), 'unavailable');
    }
    let active = true;
    assert.equal(await printSandboxAcknowledgement({ ...noPrint, scopeActive: () => active,
        confirm: async () => { active = false; return true; } }), 'unavailable');
});

test('private staging is opt-in, pins its actual RFC1918 address and rejects public, alternate or ambiguous origins', () => {
    const { setupTarget } = require('../src/connect-lab-setup');
    const origin = 'https://lab.qa.internal:8443';
    const ip = '192.168.22.10';
    const options = { enabled: true, origin, ip };
    assert.equal(setupTarget(origin + '/api/agent', { ...options, enabled: false }), null);
    for (const bad of ['https://taxnest.pk', 'https://qa.taxnest.pk', 'https://foo.taxnest.com.pk', 'https://taxnest.com.pk', 'http://lab.qa.internal:8443', 'https://lab.qa.internal?',
        'https://qa.internal@taxnest.pk', 'https://lab.qa.internal:443', 'https://-qa.internal', 'https://LAB.qa.internal',
        'https://lab.qa.internal/path', 'https://127.0.0.1', 'https://10.4.2.3', 'https://8.8.8.8', 'https://[::1]']) {
        assert.equal(setupTarget(bad + '/api/agent', { ...options, origin: bad }), null, bad);
    }
    for (const bad of ['127.0.0.1', '169.254.169.254', '198.51.100.8', '172.32.0.1', '192.0168.1.2', 'bogus']) {
        assert.equal(setupTarget(origin + '/api/agent', { ...options, ip: bad }), null, bad);
    }
    for (const url of ['http://127.0.0.1:8080/api/agent', 'https://other.internal:8443/api/agent', origin + '/api/agent?redirect=x']) {
        assert.equal(setupTarget(url, options), null);
    }
    assert.equal(setupTarget('https://qa.branch.example.com/api/agent', { ...options, origin: 'https://qa.branch.example.com' }).secure, true);
    const target = setupTarget(origin + '/api/agent', options);
    assert.equal(target.secure, true); assert.equal(target.options.rejectUnauthorized, true);
    assert.equal(target.options.hostname, 'lab.qa.internal'); assert.equal(target.options.minVersion, 'TLSv1.2');
    target.options.lookup('lab.qa.internal', { all: true }, (err, records) => { assert.equal(err, null); assert.deepEqual(records, [{ address: ip, family: 4 }]); });
    target.options.lookup('other.internal', {}, err => assert.ok(err));
    assert.equal(setupTarget('https://' + ip + '/api/agent', { ...options, origin: 'https://' + ip }).secure, true);
});

test('private staging verifies TLS identity before sending only the one-use setup bearer and never follows redirects', async t => {
    const tls = require('node:tls'), https = require('node:https'), fs = require('node:fs'), os = require('node:os');
    const path = require('node:path'), { execFileSync } = require('node:child_process');
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'tn-setup-tls-')); t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    execFileSync('openssl', ['req', '-new', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=lab.qa.internal',
        '-addext', 'subjectAltName=DNS:lab.qa.internal', '-keyout', path.join(dir, 'key'), '-out', path.join(dir, 'cert')], { stdio: 'ignore' });
    const cert = fs.readFileSync(path.join(dir, 'cert'));
    let calls = 0;
    const srv = https.createServer({ key: fs.readFileSync(path.join(dir, 'key')), cert }, async (req, res) => {
        calls++; assert.equal(req.method, 'POST'); assert.equal(req.url, '/api/connect/v1/lab-setup/heartbeat');
        assert.equal(req.headers.authorization, 'Bearer ' + setup); assert.equal(req.headers.cookie, undefined);
        assert.equal(req.headers.host, 'lab.qa.internal:' + srv.address().port);
        let body = ''; for await (const chunk of req) body += chunk;
        assert.deepEqual(JSON.parse(body), { device_uid: setupDeviceId(device) });
        if (calls === 2) return res.writeHead(302, { location: 'https://no-redirect.invalid' }).end();
        return res.end(JSON.stringify({ environment: 'sandbox', status: 'setup_seen', fiscal_dispatch: 'off' }));
    });
    await new Promise(resolve => srv.listen(0, '127.0.0.1', resolve)); t.after(() => srv.close());
    const port = srv.address().port, staging = { enabled: true, origin: 'https://lab.qa.internal:' + port, ip: '10.7.8.9' };
    const original = tls.connect.bind(tls); let trust = true;
    // Only the test redirects the provisioned private transport to its isolated loopback listener.
    // TLS's actual handshake and hostname verification still run against the private origin.
    t.mock.method(tls, 'connect', (options, ...args) => {
        assert.equal(options.rejectUnauthorized, true);
        return original({ ...options, host: '127.0.0.1', hostname: '127.0.0.1', lookup: undefined, ...(trust ? { ca: cert } : {}) }, ...args);
    });
    const beat = (s, key = setup) => sendSetupHeartbeat(s.origin + '/api/agent', device, key, s);
    assert.equal(await beat(staging, 'tn_sandbox_' + 'ef'.repeat(32)), false);
    assert.equal(await beat({ ...staging, origin: 'https://other.internal:' + port }), false);
    assert.equal(calls, 0);
    trust = false; assert.equal(await beat(staging), false); assert.equal(calls, 0);
    trust = true; assert.equal(await beat(staging), true); assert.equal(await beat(staging), false);
    assert.equal(calls, 2);
});
