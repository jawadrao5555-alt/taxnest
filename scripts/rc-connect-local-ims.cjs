'use strict';

// Invoked only by rc-connect-cli-laravel.php in the disposable, egress-blocked fixture.
const assert = require('node:assert/strict');
const { randomBytes } = require('node:crypto');
const { request } = require('node:http');
const { startConnectLocalCapabilities } = require('../pra-agent/src/connect-local-capabilities');
const { printSandboxAcknowledgement } = require('../pra-agent/src/connect-receipt-print');
const qr = require(require.resolve('qrcode', { paths: [require('node:path').resolve(__dirname, '../pra-agent')] }));
const [origin, phase, company, device] = process.argv.slice(2);
const sandboxToken = process.env.CONNECT_LOCAL_QA_TOKEN;
delete process.env.CONNECT_LOCAL_QA_TOKEN;
const id = 'CONNECT-SOCKET-IMS-001';
function call(url, method, headers, json) {
    const body = json && JSON.stringify(json);
    return new Promise((resolve, reject) => {
        const req = request(url, { method, agent: false, signal: AbortSignal.timeout(5000), headers: { ...headers,
            ...(body ? { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) } : {}) } }, res => {
            const chunks = [];
            res.on('data', part => chunks.push(part)); res.on('error', reject);
            res.on('end', () => { try { resolve({ status: res.statusCode, body: JSON.parse(Buffer.concat(chunks)) }); } catch (e) { reject(e); } });
        });
        req.on('error', reject); req.end(body);
    });
}
(async () => {
    assert.equal(process.env.RC_SAFE_RUN, '1'); assert.equal(process.env.APP_ENV, 'testing');
    assert.ok(process.env.LD_PRELOAD); assert.match(origin, /^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/);
    assert.ok(['submit', 'uncertain', 'accepted'].includes(phase));
    const local = 'tn_local_' + randomBytes(32).toString('hex');
    const server = await startConnectLocalCapabilities({ enabled: true, token: local,
        readState: () => ({ paired: true, running: true }), intake: { agentUrl: origin + '/api/agent', sandboxToken,
            imsDeviceUid: device, imsCompanyId: company, imsSubmit: phase === 'submit' } });
    try {
        const api = 'http://127.0.0.1:' + server.address().port + '/connect/local/v1/invoices/ims';
        const headers = { authorization: 'Bearer ' + local };
        const recover = invoice => call(api + '/recovery', 'GET', { ...headers, 'x-connect-external-invoice-id': invoice });
        if (phase === 'submit') {
            const result = await call(api, 'POST', headers, {
                schema_version: 'connect-ims-v1', external_invoice_id: id, issued_at: new Date().toISOString().replace(/\.\d{3}Z$/, '+00:00'),
                currency: 'PKR', lines: [{ item_code: 'QA-SVC', item_type: 'service', item_name: 'Synthetic service',
                    tax_rate: '16.00', quantity: '1.000', unit_price: '110.00', discount_amount: '10.00',
                    tax_amount: '16.00', line_total: '116.00' }],
                subtotal: '110.00', discount_amount: '10.00', tax_amount: '16.00', invoice_total: '116.00',
                received_amount: '116.00', payment_method: 'cash',
            });
            assert.equal(result.status, 202); assert.equal(result.body.status, 'pending');
            assert.equal(result.body.fiscal_number, null); assert.equal(result.body.reported, false);
        } else {
            const receipt = await recover(id);
            assert.equal(receipt.status, 200); assert.equal(receipt.body.status, phase === 'uncertain' ? 'verification_pending' : 'ims_local_accepted');
            assert.equal(receipt.body.reported, false); assert.equal(receipt.body.central_verification, 'unknown');
            let spools = 0;
            const render = () => printSandboxAcknowledgement({ id, recover, scopeActive: () => true, printer: 'Fixture printer',
                printers: async () => [{ name: 'Fixture printer' }], confirm: async () => true, qr: v => qr.toDataURL(v),
                print: async (html, name) => {
                    assert.match(html, /src="data:image\/png;base64,/); assert.ok(html.includes(receipt.body.fiscal_number));
                    assert.equal(name, 'Fixture printer'); spools++; return { success: true };
                } });
            if (phase === 'uncertain') {
                assert.equal(await render(), 'no_acknowledgement'); assert.equal(spools, 0);
            } else {
                assert.equal(receipt.body.qr_payload, receipt.body.fiscal_number);
                assert.equal(await render(), 'sent_to_printer'); assert.equal(spools, 1);
                assert.deepEqual(await recover(id), receipt); assert.equal(spools, 1);
                assert.equal(await render(), 'sent_to_printer'); assert.equal(spools, 2);
            }
        }
        process.stdout.write('IMS ' + phase + ' PASS\n');
    } finally { await new Promise(resolve => server.close(resolve)); }
})().catch(error => { console.error('IMS socket fixture failed at ' + phase + ' (' + error.name + ')'); process.exitCode = 1; });
