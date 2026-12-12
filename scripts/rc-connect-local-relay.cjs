'use strict';

const assert = require('node:assert/strict');
const { randomBytes } = require('node:crypto');
const { startConnectLocalCapabilities } = require('../pra-agent/src/connect-local-capabilities');
const { request } = require('node:http');
function socketFetch(url, options) {
    return new Promise((resolve, reject) => {
        const req = request(url, { ...options, headers: { ...options.headers,
            ...(options.body ? { 'content-length': Buffer.byteLength(options.body) } : {}) } }, res => {
            const chunks = [];
            res.on('data', chunk => chunks.push(chunk));
            res.on('end', () => resolve({ status: res.statusCode, json: async () => JSON.parse(Buffer.concat(chunks)) }));
        });
        req.on('error', reject);
        req.end(options.body);
    });
}
(async () => {
    assert.equal(process.env.RC_SAFE_RUN, '1');
    assert.equal(process.env.APP_ENV, 'testing');
    assert.ok(process.env.LD_PRELOAD);
    const origin = process.argv[2];
    assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/);
    const sandboxToken = process.env.CONNECT_LOCAL_QA_TOKEN;
    delete process.env.CONNECT_LOCAL_QA_TOKEN;
    const token = 'tn_local_' + randomBytes(32).toString('hex');
    const listener = await startConnectLocalCapabilities({
        enabled: true, token, readState: () => ({ paired: true, running: true }),
        intake: { agentUrl: origin + '/api/agent', sandboxToken },
    });
    try {
        const local = 'http://127.0.0.1:' + listener.address().port + '/connect/local/v1';
        const api = local + '/invoices';
        const headers = { authorization: 'Bearer ' + token, 'content-type': 'application/json' };
        const readiness = await socketFetch(local + '/capabilities', { headers });
        assert.equal(readiness.status, 200);
        assert.deepEqual(await readiness.json(), {
            version: 1, agent_paired: true, agent_running: true, fiscal_dispatch_supported: false,
            sandbox_intake_supported: true, sandbox_recovery_supported: true, sandbox_intake_ready: true,
        });
        const invoice = {
            external_invoice_id: 'LOCAL-AGENT-SOCKET-QA', issued_at: '2026-12-01T09:00:00+05:00', currency: 'PKR',
            lines: [{ service_code: 'SYNTHETIC-QA', quantity: '1.000', unit_price: '100.00',
                discount_amount: '0.00', tax_amount: '0.00', line_total: '100.00' }],
            subtotal: '100.00', discount_amount: '0.00', tax_amount: '0.00',
            invoice_total: '100.00', received_amount: '100.00', payment_method: 'cash',
        };
        const submit = input => socketFetch(api, { method: 'POST', headers, body: JSON.stringify(input) });
        const first = await submit(invoice);
        assert.equal(first.status, 202);
        const original = await first.json();
        assert.equal(original.status, 'received');
        assert.equal(original.fiscal_number, null);
        assert.equal(original.qr_payload, null);
        assert.equal(original.reported, false);
        const replay = await submit(invoice);
        assert.equal(replay.status, 202);
        assert.deepEqual(await replay.json(), original);
        assert.equal((await submit({ ...invoice, payment_method: 'card' })).status, 409);
        const recovered = await socketFetch(api + '/recovery', {
            headers: { ...headers, 'x-connect-external-invoice-id': invoice.external_invoice_id },
        });
        assert.equal(recovered.status, 200);
        assert.deepEqual(await recovered.json(), original);
        console.log('LOCAL RELAY PASS');
    } finally { listener.close(); }
})().catch(() => { console.error('Connect Local API socket smoke failed.'); process.exitCode = 1; });
