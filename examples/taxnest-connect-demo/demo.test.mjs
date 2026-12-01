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
