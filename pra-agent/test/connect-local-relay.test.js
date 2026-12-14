'use strict';

const { createServer, request } = require('node:http');
const { randomBytes } = require('node:crypto');
const assert = require('node:assert/strict');
const test = require('node:test');
const { startConnectLocalCapabilities } = require('../src/connect-local-capabilities');
const { makeSandboxIntakeRelay } = require('../src/connect-local-relay');

const localToken = 'tn_local_' + randomBytes(32).toString('hex');
const qaToken = 'tn_sandbox_' + randomBytes(32).toString('hex');
const endpoint = '/connect/local/v1/invoices';
const fixture = { external_invoice_id: 'QA-001', schema_version: 'connect-ims-v1', invoice_total: '100.00' };
const receipt = {
    reference: '29b611b1-4056-44d0-8ca6-00eddb3011cc', environment: 'sandbox', service: 'fbr_pos',
    status: 'received', reported: false, fiscal_number: null, qr_payload: null,
};

function listen(server) {
    return new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
}

async function fixtureServer(t, handle, readState = () => ({ paired: true, running: true }), ims = {}) {
    const upstream = createServer(handle);
    await listen(upstream);
    t.after(() => new Promise(resolve => upstream.close(resolve)));
    const server = await startConnectLocalCapabilities({
        enabled: true,
        token: localToken,
        readState,
        intake: { agentUrl: 'http://127.0.0.1:' + upstream.address().port + '/api/agent', sandboxToken: qaToken, ...ims },
    });
    t.after(() => new Promise(resolve => server.close(resolve)));
    return server;
}

function call(server, { method = 'POST', path = endpoint, headers = {}, body = fixture } = {}) {
    const wire = method === 'GET' ? undefined : typeof body === 'string' ? body : JSON.stringify(body);
    return new Promise((resolve, reject) => {
        const req = request({
            hostname: '127.0.0.1', port: server.address().port, method, path,
            headers: {
                authorization: 'Bearer ' + localToken,
                ...(wire === undefined ? {} : { 'content-length': Buffer.byteLength(wire), 'content-type': 'application/json' }),
                ...headers,
            },
        }, res => {
            const chunks = [];
            res.on('data', c => chunks.push(c));
            res.on('end', () => resolve({ status: res.statusCode, body: JSON.parse(Buffer.concat(chunks)), headers: res.headers }));
        });
        req.on('error', reject);
        req.end(wire);
    });
}

function recovery(server) {
    return call(server, { method: 'GET', path: endpoint + '/recovery',
        headers: { 'x-connect-external-invoice-id': fixture.external_invoice_id } });
}

test('rejects non-loopback, proxy aliases and non-sandbox credentials', () => {
    for (const agentUrl of ['https://taxnest.pk/api/agent', 'http://localhost:1234/api/agent',
        'http://127.1:1234/api/agent', 'http://127.0.0.1:1234/api/agent?redirect=yes',
        'http://127.0.0.1:1234@elsewhere.test/api/agent', 'http://127.0.0.1:65536/api/agent']) {
        assert.throws(() => makeSandboxIntakeRelay({ agentUrl, sandboxToken: qaToken }), TypeError);
    }
    assert.throws(() => makeSandboxIntakeRelay({ agentUrl: 'http://127.0.0.1:1234/api/agent', sandboxToken: localToken }), TypeError);
});

test('relays the same identity to cloud intake-only and recovers without a second POST on lost response', async t => {
    const seen = [];
    let saved = null;
    const server = await fixtureServer(t, async (req, res) => {
        const chunks = [];
        for await (const chunk of req) chunks.push(chunk);
        const payload = chunks.length ? JSON.parse(Buffer.concat(chunks)) : null;
        seen.push([req.method, req.url, req.headers['x-connect-mode'], req.headers['x-connect-external-invoice-id'], payload]);
        assert.equal(req.headers.authorization, 'Bearer ' + qaToken);
        const body = JSON.stringify({ ...receipt, confidential: qaToken });
        if (req.method === 'GET') return res.writeHead(200).end(body);
        if (!saved) {
            saved = payload;
            return req.socket.destroy(); // Persisted upstream, response lost before the Agent received it.
        }
        if (payload.invoice_total !== saved.invoice_total) return res.writeHead(409).end(qaToken);
        return res.writeHead(202).end(body);
    });
    const lost = await call(server);
    assert.deepEqual(lost.body, { error: 'submission_outcome_unknown' });
    assert.equal(lost.status, 502);
    assert.equal(seen.length, 1);
    assert.deepEqual((await recovery(server)).body, receipt);
    assert.deepEqual((await call(server)).body, receipt);
    const conflict = await call(server, { body: { ...fixture, invoice_total: '200.00' } });
    assert.deepEqual(conflict.body, { error: 'intake_conflict_or_dispatch_enabled' });
    assert.equal(conflict.status, 409);
    assert.deepEqual(seen, [
        ['POST', '/api/connect/v1/invoices', 'intake-only', undefined, fixture],
        ['GET', '/api/connect/v1/invoices/recovery', undefined, fixture.external_invoice_id, null],
        ['POST', '/api/connect/v1/invoices', 'intake-only', undefined, fixture],
        ['POST', '/api/connect/v1/invoices', 'intake-only', undefined, { ...fixture, invoice_total: '200.00' }],
    ]);
});

test('rejects unpaired state and bad local credentials, methods and bodies before cloud access', async t => {
    let requests = 0, paired = true;
    const server = await fixtureServer(t, (_req, res) => { requests++; res.writeHead(500).end(); },
        () => ({ paired, running: true }));
    assert.equal((await call(server, { headers: { authorization: 'Bearer ' + qaToken } })).status, 401);
    assert.equal((await call(server, { headers: { origin: 'http://127.0.0.1' } })).status, 403);
    assert.equal((await call(server, { path: endpoint + '?env=production' })).status, 404);
    assert.equal((await call(server, { body: 'not-json' })).status, 400);
    assert.equal((await call(server, { body: { external_invoice_id: 'two,ids' } })).status, 422);
    assert.equal((await call(server, { headers: { 'content-type': 'text/plain' } })).status, 415);
    assert.equal((await call(server, { body: 'x'.repeat(64 * 1024 + 1) })).status, 413);
    assert.equal((await call(server, { method: 'GET', path: endpoint + '/recovery' })).status, 422);
    paired = false;
    assert.equal((await call(server)).status, 503);
    assert.equal(requests, 0);
});

test('does not follow redirects or return fiscal data and credentials from upstream', async t => {
    let requests = 0;
    const server = await fixtureServer(t, (_req, res) => {
        requests++;
        if (requests === 1) return res.writeHead(307, { location: 'http://127.0.0.1:1/unsafe' }).end(qaToken);
        return res.writeHead(202).end(JSON.stringify({ ...receipt, fiscal_number: qaToken }));
    });
    for (let i = 0; i < 2; i++) {
        const result = await call(server);
        assert.equal(result.status, 502);
        assert.deepEqual(result.body, { error: 'submission_outcome_unknown' });
        assert.equal(result.headers['cache-control'], 'no-store');
    }
    assert.equal(requests, 2);
});

const localCapabilities = '/connect/local/v1/capabilities';
const cloudCapabilities = {
    api_version: 'v1',
    environment: 'sandbox',
    service: 'fbr_pos',
    sandbox_authorized: true,
    fiscal_dispatch: 'off',
    intake_only_supported: true,
    intake_only_ready: true,
    external_invoice_recovery_supported: true,
    production_supported: false,
};

test('probes current scoped intake readiness, never uses a revoked or unsafe response, and forwards no credentials', async t => {
    let calls = 0;
    let cloud = cloudCapabilities;
    let upstreamStatus = 200;
    let paired = true;
    const server = await fixtureServer(t, (req, res) => {
        calls++;
        assert.equal(req.method, 'GET');
        assert.equal(req.url, '/api/connect/v1/capabilities');
        assert.equal(req.headers.authorization, 'Bearer ' + qaToken);
        assert.equal(req.headers['x-connect-mode'], undefined);
        assert.equal(req.headers['content-length'], undefined);
        return res.writeHead(upstreamStatus, { location: 'http://127.0.0.1:1/' })
            .end(JSON.stringify({ ...cloud, extra_secret: qaToken }));
    }, () => ({ paired, running: true, deviceUid: localToken }));

    const probe = headers => call(server, { method: 'GET', path: localCapabilities, headers });
    assert.equal((await probe({ authorization: 'Bearer ' + qaToken })).status, 401);
    assert.equal((await probe({ origin: 'http://127.0.0.1' })).status, 403);
    assert.equal(calls, 0);
    const ready = await probe();
    assert.equal(ready.status, 200);
    assert.equal(ready.headers['cache-control'], 'no-store');
    assert.deepEqual(ready.body, { version: 1, agent_paired: true, agent_running: true,
        fiscal_dispatch_supported: false, sandbox_intake_supported: true,
        sandbox_recovery_supported: true, sandbox_intake_ready: true });

    for (const invalid of [{ fiscal_dispatch: 'potentially_enabled' }, { environment: 'production' },
        { sandbox_authorized: false }, { external_invoice_recovery_supported: false }, { api_version: 'v2' }]) {
        cloud = { ...cloudCapabilities, ...invalid };
        const notReady = await probe();
        assert.equal(notReady.status, 200);
        assert.deepEqual(notReady.body, { ...ready.body, sandbox_intake_ready: false });
    }
    cloud = cloudCapabilities;
    for (const status of [401, 404, 307]) {
        upstreamStatus = status;
        assert.deepEqual((await probe()).body, { ...ready.body, sandbox_intake_ready: false });
    }

    paired = false;
    assert.deepEqual((await probe()).body, { ...ready.body, agent_paired: false, sandbox_intake_ready: false });
    assert.equal(calls, 9);
});

test('rechecks device scope after a cloud readiness response and does not cache it', async t => {
    let paired = true, reads = 0;
    const server = await fixtureServer(t, (_req, res) => {
        paired = false;
        return res.writeHead(200).end(JSON.stringify(cloudCapabilities));
    }, () => { reads++; return { paired, running: true }; });
    const result = await call(server, { method: 'GET', path: localCapabilities });
    assert.equal(result.status, 200);
    assert.equal(result.body.agent_paired, false);
    assert.equal(result.body.sandbox_intake_ready, false);
    assert.equal(reads, 2);
});

test('treats a definite intake size rejection as 413 and independently keeps transport failure uncertain', async t => {
    let calls = 0;
    const maximum = 32 * 1024;
    const padded = extra => {
        const body = { ...fixture, padding: '' };
        body.padding = 'x'.repeat(maximum - Buffer.byteLength(JSON.stringify(body)) + extra);
        return body;
    };
    const server = await fixtureServer(t, (req, res) => {
        calls++;
        assert.equal(req.headers['content-length'], String(maximum));
        if (calls === 1) return res.writeHead(413).end(qaToken);
        return req.socket.destroy();
    });
    const rejected = { error: 'invalid_body_size' };
    const oversized = await call(server, { body: padded(1) });
    assert.equal(oversized.status, 413);
    assert.deepEqual(oversized.body, rejected);
    assert.equal(calls, 0);

    // Canonical serialization can increase the submitted byte count; guard both forms.
    const withExponent = { ...fixture, factor: 0, padding: '' };
    withExponent.padding = 'x'.repeat(maximum - Buffer.byteLength(JSON.stringify(withExponent)) - 3);
    const expanded = JSON.stringify(withExponent).replace('"factor":0', '"factor":1e20');
    assert.equal(Buffer.byteLength(expanded), maximum);
    const rejectedExpansion = await call(server, { body: expanded });
    assert.equal(rejectedExpansion.status, 413);
    assert.deepEqual(rejectedExpansion.body, rejected);
    assert.equal(calls, 0);

    const explicit = await call(server, { body: padded(0) });
    assert.equal(explicit.status, 413);
    assert.deepEqual(explicit.body, rejected);
    const unknown = await call(server, { body: padded(0) });
    assert.equal(unknown.status, 502);
    assert.deepEqual(unknown.body, { error: 'submission_outcome_unknown' });
    assert.equal(calls, 2);
});

const device = 'dev-' + 'ab'.repeat(12);
const ims = { imsDeviceUid: device, imsCompanyId: '17', imsSubmit: true };
const fiscalEndpoint = endpoint + '/ims';
const accepted = { ...receipt, status: 'ims_local_accepted', central_verification: 'unknown', fiscal_number: 'QA-123456',
    qr_payload: 'QA-123456', reported: false };

test('explicit reviewed IMS submission posts once after preflight; timeout recovers by original ID with no POST', async t => {
    const seen = [];
    const server = await fixtureServer(t, (req, res) => {
        seen.push([req.method, req.url]);
        assert.equal(req.headers.authorization, 'Bearer ' + qaToken);
        assert.equal(req.headers['x-connect-device-uid'], device);
        assert.equal(req.headers['x-connect-company-id'], '17');
        if (req.url.endsWith('/capabilities')) return res.end(JSON.stringify({ ...cloudCapabilities, ims_submission_supported: true }));
        if (req.method === 'POST') {
            assert.equal(req.headers['x-connect-mode'], 'ims-submit');
            return req.socket.destroy();
        }
        assert.equal(req.headers['x-connect-external-invoice-id'], fixture.external_invoice_id);
        res.end(JSON.stringify({ ...accepted, private_token: qaToken }));
    }, undefined, ims);
    const lost = await call(server, { path: fiscalEndpoint, headers: { 'x-connect-device-uid': 'attacker-input' } });
    assert.deepEqual(lost.body, { error: 'submission_outcome_unknown' });
    const found = await call(server, { path: fiscalEndpoint + '/recovery', method: 'GET',
        headers: { 'x-connect-external-invoice-id': fixture.external_invoice_id } });
    assert.deepEqual(found.body, accepted);
    assert.deepEqual(seen, [['GET', '/api/connect/v1/capabilities'], ['POST', '/api/connect/v1/invoices'],
        ['GET', '/api/connect/v1/invoices/recovery']]);
});

test('forbids silent intake downgrade, stale pairing after preflight and cross-scope receipts after submission', async t => {
    let supported = false, paired = true, invalidate = '', writes = 0;
    const server = await fixtureServer(t, (req, res) => {
        if (req.method === 'GET') {
            if (invalidate === 'probe') paired = false;
            return res.end(JSON.stringify({ ...cloudCapabilities, ims_submission_supported: supported }));
        }
        writes++;
        if (invalidate === 'write') paired = false;
        res.writeHead(202).end(JSON.stringify(accepted));
    }, () => ({ paired, running: true }), ims);
    assert.equal((await call(server, { path: fiscalEndpoint })).status, 409);
    supported = true;
    invalidate = 'probe';
    assert.equal((await call(server, { path: fiscalEndpoint })).status, 503);
    assert.equal(writes, 0);
    invalidate = 'write'; paired = true;
    assert.deepEqual((await call(server, { path: fiscalEndpoint })).body, { error: 'submission_outcome_unknown' });
    assert.equal(writes, 1);
});

test('recovery-only installer can fetch persisted results with submission disabled', async t => {
    const server = await fixtureServer(t, (req, res) => {
        assert.equal(req.method, 'GET');
        assert.equal(req.url, '/api/connect/v1/invoices/recovery');
        res.end(JSON.stringify({ ...accepted, status: 'ims_rejected', fiscal_number: null, qr_payload: null,
            response_code: '104', message: qaToken }));
    }, undefined, { imsDeviceUid: device, imsCompanyId: '17' });
    assert.equal((await call(server, { path: fiscalEndpoint })).status, 404);
    const response = await call(server, { method: 'GET', path: fiscalEndpoint + '/recovery',
        headers: { 'x-connect-external-invoice-id': fixture.external_invoice_id } });
    assert.equal(response.status, 200);
    assert.equal(response.body.response_code, '104');
    assert.equal(response.body.message, undefined);
    assert.equal(response.body.fiscal_number, null);
});

test('withholds intake receipts when local scope is lost during submission or recovery', async t => {
    let state, loseScope;
    const methods = [];
    const server = await fixtureServer(t, (req, res) => {
        methods.push(req.method);
        state = loseScope;
        res.writeHead(req.method === 'POST' ? 202 : 200).end(JSON.stringify(receipt));
    }, () => {
        if (!state) throw new Error('state unavailable');
        return state;
    });
    const paired = { paired: true, running: true };
    state = paired;
    loseScope = { paired: false, running: true };
    const submitted = await call(server);
    assert.equal(submitted.status, 502);
    assert.deepEqual(submitted.body, { error: 'submission_outcome_unknown' });

    for (const lost of [{ paired: true, running: false }, null]) {
        state = paired;
        loseScope = lost;
        const hidden = await recovery(server);
        assert.equal(hidden.status, 502);
        assert.deepEqual(hidden.body, { error: 'recovery_unavailable' });
    }

    state = loseScope = paired;
    const restored = await recovery(server);
    assert.equal(restored.status, 200);
    assert.deepEqual(restored.body, receipt);
    assert.deepEqual(methods, ['POST', 'GET', 'GET', 'GET']);
});
