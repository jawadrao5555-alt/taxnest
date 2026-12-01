import assert from 'node:assert/strict';
import { test } from 'node:test';
import { exchange, invoice, mockServer, runMock } from './demo.mjs';

test('mock accepts initial request and preserves the reference on retry and lookup', async () => {
    const result = await runMock();
    assert.equal(result.status, 'received');
    assert.equal(result.reported, false);
    assert.equal(result.central_verification, 'unknown');
    assert.equal(result.has_fiscal_number, false);
    assert.equal(result.has_qr_payload, false);
});

test('client refuses non-loopback origins before sending a token', async () => {
    for (const base of ['https://example.invalid', 'http://localhost', 'http://127.0.0.1@192.0.2.1',
        'http://127.0.0.1/api', 'http://127.0.0.1?secret=1']) {
        await assert.rejects(exchange(base, 'demo-only', 'DEMO-1'), /numeric loopback/);
    }
});

test('mock returns conflict for changed invoice and requires its local demo token', async () => {
    const server = mockServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        const url = 'http://127.0.0.1:' + server.address().port + '/api/connect/v1/invoices';
        const req = (body, token = 'demo-only') => fetch(url, {
            method: 'POST',
            headers: {authorization: 'Bearer ' + token, 'content-type': 'application/json'},
            body: JSON.stringify(body),
        });
        assert.equal((await req(invoice('DEMO-1'), 'bad')).status, 401);
        assert.equal((await req(invoice('DEMO-1'))).status, 202);
        assert.equal((await req({...invoice('DEMO-1'), payment_method: 'card'})).status, 409);
        assert.equal((await req(invoice('DEMO-2'))).status, 202);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('client stops without retry after a response outside intake-only mode', async () => {
    const {createServer} = await import('node:http');
    let hits = 0;
    const server = createServer((req, res) => {
        hits++;
        res.writeHead(202, {'content-type': 'application/json'});
        res.end(JSON.stringify({
            status: 'verification_pending', reference: '0b63c5d4-fa4c-4a89-93f5-120ecf315f02',
            environment: 'sandbox', service: 'fbr_pos', reported: false,
            fiscal_number: null, qr_payload: null, central_verification: 'unknown',
        }));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        await assert.rejects(exchange('http://127.0.0.1:' + server.address().port, 'demo-only', 'DEMO-1'),
            /outside intake-only/);
        assert.equal(hits, 1);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('known synthetic reference is read before any POST, and a mismatch blocks POST', async () => {
    const {createServer} = await import('node:http');
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const mismatch = 'e2d1cbbe-d358-4594-810f-9b70e058eda4';
    let expected = reference;
    const seen = [];
    const server = createServer((req, res) => {
        seen.push([req.method, req.url]);
        res.writeHead(req.method === 'GET' ? 200 : 202, {'content-type': 'application/json'});
        res.end(JSON.stringify({
            status: 'received', reference: expected,
            environment: 'sandbox', service: 'fbr_pos', reported: false,
            fiscal_number: null, qr_payload: null, central_verification: 'unknown',
        }));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    try {
        await exchange(origin, 'demo-only', 'DEMO-1', {preflightReference: reference});
        assert.deepEqual(seen.map(([method]) => method), ['GET', 'POST', 'POST', 'GET']);
        assert.equal(seen[0][1], '/api/connect/v1/invoices/' + reference);
        seen.length = 0;
        expected = mismatch;
        await assert.rejects(exchange(origin, 'demo-only', 'DEMO-1', {preflightReference: reference}), /did not match/);
        assert.deepEqual(seen.map(([method]) => method), ['GET']);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('redirect is refused before the redirected server receives a request', async () => {
    const {createServer} = await import('node:http');
    let hits = 0;
    const target = createServer((req, res) => { hits++; res.end(); });
    await new Promise(resolve => target.listen(0, '127.0.0.1', resolve));
    const source = createServer((req, res) => {
        res.writeHead(307, {location: 'http://127.0.0.1:' + target.address().port});
        res.end();
    });
    await new Promise(resolve => source.listen(0, '127.0.0.1', resolve));
    try {
        await assert.rejects(exchange('http://127.0.0.1:' + source.address().port, 'demo-only', 'DEMO-1'));
        assert.equal(hits, 0);
    } finally {
        await Promise.all([source, target].map(server => new Promise(resolve => server.close(resolve))));
    }
});
