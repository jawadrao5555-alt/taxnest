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

async function fixtureServer(t, handle, readState = () => ({ paired: true, running: true })) {
    const upstream = createServer(handle);
    await listen(upstream);
    t.after(() => new Promise(resolve => upstream.close(resolve)));
    const server = await startConnectLocalCapabilities({
        enabled: true,
        token: localToken,
        readState,
        intake: { agentUrl: 'http://127.0.0.1:' + upstream.address().port + '/api/agent', sandboxToken: qaToken },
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
