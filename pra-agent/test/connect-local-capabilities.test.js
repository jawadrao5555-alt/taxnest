'use strict';

const { randomBytes } = require('node:crypto');
const { request } = require('node:http');
const assert = require('node:assert/strict');
const test = require('node:test');
const { startConnectLocalCapabilities } = require('../src/connect-local-capabilities');

const endpoint = '/connect/local/v1/capabilities';
const token = 'tn_local_' + randomBytes(32).toString('hex');

function query(server, options = {}) {
    return new Promise((resolve, reject) => {
        const req = request({
            hostname: '127.0.0.1',
            port: server.address().port,
            path: endpoint,
            headers: { authorization: 'Bearer ' + token },
            ...options,
        }, res => {
            let body = '';
            res.setEncoding('utf8');
            res.on('data', chunk => { body += chunk; });
            res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, payload: body ? JSON.parse(body) : null }));
        });
        req.on('error', reject);
        req.end();
    });
}

async function start(t, readState = () => ({ paired: true, running: true })) {
    const server = await startConnectLocalCapabilities({ enabled: true, token, readState });
    t.after(() => new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve())));
    return server;
}

test('does not bind by default; refuses incomplete enablement', async () => {
    assert.equal(await startConnectLocalCapabilities(), null);
    await assert.rejects(startConnectLocalCapabilities({ enabled: true }), TypeError);
    await assert.rejects(startConnectLocalCapabilities({ enabled: true, token: 'fake', readState: () => ({}) }), TypeError);
});

test('authenticates only a Connect local credential and returns a minimal ephemeral state', async t => {
    let running = true;
    const server = await start(t, () => ({ paired: true, running, deviceUid: 'private', queue: ['private'] }));
    assert.equal(server.address().address, '127.0.0.1');
    assert.equal((await query(server, { headers: {} })).status, 401);
    assert.equal((await query(server, { headers: { authorization: 'Bearer ' + token.replace(/.$/, x => x === 'a' ? 'b' : 'a') } })).status, 401);
    const good = await query(server);
    assert.equal(good.status, 200);
    assert.equal(good.headers['cache-control'], 'no-store');
    assert.deepEqual(good.payload, { version: 1, agent_paired: true, agent_running: true, fiscal_dispatch_supported: false });
    running = false;
    assert.equal((await query(server)).payload.agent_running, false);
});

test('rejects browser origin, forwarding, alternate Host, writes and query parameters', async t => {
    const server = await start(t);
    for (const headers of [
        { 'sec-fetch-site': 'same-origin' },
        { origin: 'http://127.0.0.1:8000' },
        { forwarded: 'for=127.0.0.1' },
        { 'x-forwarded-for': '127.0.0.1' },
        { host: 'localhost:' + server.address().port },
    ]) {
        assert.equal((await query(server, { headers: { authorization: 'Bearer ' + token, ...headers } })).status, 403);
    }
    assert.equal((await query(server, { method: 'POST' })).status, 404);
    assert.equal((await query(server, { path: endpoint + '?probe=1' })).status, 404);
});

test('fails closed when the existing Agent state provider is unavailable', async t => {
    const server = await start(t, () => { throw new Error('sensitive detail'); });
    assert.deepEqual((await query(server)).payload, { error: 'agent_state_unavailable' });
});

test('rejects browser metadata and ambiguous credentials without reading state', async t => {
    let reads = 0;
    const server = await start(t, () => { reads++; return {}; });
    assert.equal((await query(server, {
        headers: { authorization: ['Bearer ' + token, 'Bearer invalid'] },
    })).status, 401);
    assert.equal((await query(server, {
        headers: { authorization: 'Bearer ' + token, 'content-length': '1' },
    })).status, 400);
    assert.equal((await query(server, {
        headers: { authorization: 'Bearer ' + token, 'transfer-encoding': 'chunked' },
    })).status, 400);
    assert.equal((await query(server, {
        headers: { authorization: 'Bearer ' + token, 'sec-fetch-mode': 'navigate' },
    })).status, 403);
    assert.equal((await query(server, {
        headers: { authorization: 'Bearer ' + token, expect: '100-continue' },
    })).status, 417);
    assert.equal(reads, 0);
    assert.equal((await query(server, {
        headers: { authorization: 'Bearer ' + token, 'content-length': '0' },
    })).status, 200);
    assert.equal(reads, 1);
});
