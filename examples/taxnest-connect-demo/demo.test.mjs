import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import {createServer} from 'node:http';
import { exchange, invoice, lookupOnly, mockServer, recoverOnly, runMock } from './demo.mjs';

const capabilitiesPath = '/api/connect/v1/capabilities';
const capabilities = {
    api_version: 'v1', environment: 'sandbox', service: 'fbr_pos', sandbox_authorized: true,
    fiscal_dispatch: 'off', intake_only_supported: true, intake_only_ready: true,
    production_supported: false, invoice_schemas: ['legacy-service-v1'],
};
function reply(res, status, value) {
    res.writeHead(status, {'content-type': 'application/json'});
    res.end(JSON.stringify(value));
}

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
            headers: {authorization: 'Bearer ' + token, 'content-type': 'application/json', 'X-Connect-Mode': 'intake-only'},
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
    let hits = 0;
    const server = createServer((req, res) => {
        if (req.url === capabilitiesPath) return reply(res, 200, capabilities);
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
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const mismatch = 'e2d1cbbe-d358-4594-810f-9b70e058eda4';
    let expected = reference;
    const seen = [];
    const server = createServer((req, res) => {
        seen.push([req.method, req.url, req.headers['x-connect-mode']]);
        if (req.url === capabilitiesPath) return reply(res, 200, capabilities);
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
        assert.deepEqual(seen.map(([method]) => method), ['GET', 'GET', 'POST', 'POST', 'GET']);
        assert.equal(seen[0][1], capabilitiesPath);
        assert.equal(seen[1][1], '/api/connect/v1/invoices/' + reference);
        assert.deepEqual(seen.filter(([method]) => method === 'POST').map(([, , mode]) => mode),
            ['intake-only', 'intake-only']);
        seen.length = 0;
        expected = mismatch;
        await assert.rejects(exchange(origin, 'demo-only', 'DEMO-1', {preflightReference: reference}), /did not match/);
        assert.deepEqual(seen.map(([method]) => method), ['GET', 'GET']);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('redirect is refused before the redirected server receives a request', async () => {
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

test('missing or unsafe capabilities block lookup and submission', async () => {
    let response = capabilities;
    let status = 200;
    const seen = [];
    const server = createServer((req, res) => {
        seen.push([req.method, req.url]);
        reply(res, status, response);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = 'http://127.0.0.1:' + server.address().port;
    const options = {preflightReference: '0b63c5d4-fa4c-4a89-93f5-120ecf315f02'};
    try {
        for (const invalid of [{ fiscal_dispatch: 'potentially_enabled' }, { intake_only_ready: false },
            { intake_only_supported: false }, { production_supported: true }, { sandbox_authorized: false },
            { environment: 'production' }, { invoice_schemas: [] }]) {
            response = {...capabilities, ...invalid};
            seen.length = 0;
            await assert.rejects(exchange(origin, 'demo-only', 'DEMO-1', options), /safe intake-only mode/);
            assert.deepEqual(seen, [['GET', capabilitiesPath]]);
        }
        status = 404;
        seen.length = 0;
        await assert.rejects(exchange(origin, 'demo-only', 'DEMO-1', options), /HTTP status: 404/);
        assert.deepEqual(seen, [['GET', capabilitiesPath]]);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('a sandbox credential cannot write without a known reference', async () => {
    await assert.rejects(exchange('http://127.0.0.1:1', 'tn_sandbox_' + 'a'.repeat(64), 'DEMO-1'),
        /credential and known synthetic reference/);
});

test('server rejecting intake-only at write time stops all retries', async () => {
    const seen = [];
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const server = createServer((req, res) => {
        seen.push([req.method, req.url]);
        if (req.url === capabilitiesPath) return reply(res, 200, capabilities);
        if (req.method === 'GET') return reply(res, 200, {
            reference, status: 'received', environment: 'sandbox', service: 'fbr_pos',
            reported: false, fiscal_number: null, qr_payload: null, central_verification: 'unknown',
        });
        assert.equal(req.headers['x-connect-mode'], 'intake-only');
        reply(res, 409, {error: 'Intake-only mode requires fiscal dispatch OFF.'});
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        const origin = 'http://127.0.0.1:' + server.address().port;
        await assert.rejects(exchange(origin, 'demo-only', 'DEMO-1', {preflightReference: reference}),
            /HTTP status: 409/);
        assert.deepEqual(seen.map(([method]) => method), ['GET', 'GET', 'POST']);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('status-only uses exactly two authenticated reads and no submission', async () => {
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const token = 'tn_sandbox_' + 'a'.repeat(64);
    const seen = [];
    let result = {reference, status: 'received', environment: 'sandbox', service: 'fbr_pos',
        reported: false, fiscal_number: null, qr_payload: null, central_verification: 'unknown'};
    const server = createServer((req, res) => {
        seen.push([req.method, req.url, req.headers.authorization]);
        if (req.url === capabilitiesPath) return reply(res, 200, capabilities);
        reply(res, 200, result);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        const origin = 'http://127.0.0.1:' + server.address().port;
        const expected = [['GET', capabilitiesPath, 'Bearer ' + token],
            ['GET', '/api/connect/v1/invoices/' + reference, 'Bearer ' + token]];
        assert.deepEqual(await lookupOnly(origin, token, reference), {
            reference, status: 'received', reported: false, central_verification: 'unknown',
            has_fiscal_number: false, has_qr_payload: false,
        });
        assert.deepEqual(seen.splice(0), expected);
        const safeResult = result;
        result = {...safeResult, fiscal_number: 'synthetic-for-denial'};
        await assert.rejects(lookupOnly(origin, token, reference), /outside intake-only/);
        assert.deepEqual(seen.splice(0), expected);
        result = {...safeResult, reference: 'e2d1cbbe-d358-4594-810f-9b70e058eda4'};
        await assert.rejects(lookupOnly(origin, token, reference), /did not match/);
        assert.deepEqual(seen.splice(0), expected);
        await assert.rejects(lookupOnly(origin, 'demo-only', reference), /scoped sandbox credential/);
        assert.deepEqual(seen, []);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('recovery is two authenticated reads with the original ID in the recovery header', async () => {
    const id = 'DEMO-original-001';
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const token = 'tn_sandbox_' + 'a'.repeat(64);
    const recovery = '/api/connect/v1/invoices/recovery';
    const safe = {reference, status: 'received', environment: 'sandbox', service: 'fbr_pos',
        reported: false, fiscal_number: null, qr_payload: null, central_verification: 'unknown'};
    const receiptContract = {
        local_acknowledgement: {
            status: 'ims_local_accepted', may_expose_saved_fiscal_number_and_qr: true,
            implies_central_reporting: false,
        },
        uncertain_result: {
            status: 'verification_pending', recovery_method: 'GET',
            recovery_path: recovery, external_id_header: 'X-Connect-External-Invoice-Id',
            automatic_resubmission: false,
        },
        sandbox_commercial_metering_eligible: false,
    };
    let flags = {...capabilities, external_invoice_recovery_supported: true, receipt_status_contract: receiptContract};
    let result = safe;
    let status = 200;
    const seen = [];
    const server = createServer((req, res) => {
        seen.push([req.method, req.url, req.headers.authorization, req.headers['x-connect-external-invoice-id']]);
        if (req.url === capabilitiesPath) return reply(res, 200, flags);
        reply(res, status, result);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        const origin = 'http://127.0.0.1:' + server.address().port;
        const preflight = ['GET', capabilitiesPath, 'Bearer ' + token, undefined];
        const expected = [preflight, ['GET', recovery, 'Bearer ' + token, id]];
        assert.deepEqual(await recoverOnly(origin, token, id, reference), {
            reference, status: 'received', reported: false, central_verification: 'unknown',
            has_fiscal_number: false, has_qr_payload: false,
        });
        assert.deepEqual(seen.splice(0), expected);
        for (const [code, body, error] of [
            [404, {}, /HTTP status: 404/],
            [200, {...safe, reference: 'e2d1cbbe-d358-4594-810f-9b70e058eda4'}, /did not match/],
            [200, {...safe, fiscal_number: 'must-not-surface'}, /outside intake-only/],
        ]) {
            status = code;
            result = body;
            await assert.rejects(recoverOnly(origin, token, id, reference), error);
            assert.deepEqual(seen.splice(0), expected);
        }
        for (const contract of [
            undefined, null,
            {...receiptContract, sandbox_commercial_metering_eligible: true},
            {...receiptContract, local_acknowledgement: {...receiptContract.local_acknowledgement,
                implies_central_reporting: true}},
            ...[
                {recovery_method: 'POST'}, {recovery_path: '/wrong-path'},
                {external_id_header: 'Authorization'}, {automatic_resubmission: true},
            ].map(override => ({...receiptContract,
                uncertain_result: {...receiptContract.uncertain_result, ...override}})),
        ]) {
            flags = {...capabilities, external_invoice_recovery_supported: true, receipt_status_contract: contract};
            await assert.rejects(recoverOnly(origin, token, id, reference), /receipt contract/);
            assert.deepEqual(seen.splice(0), [preflight]);
        }
        flags = capabilities;
        await assert.rejects(recoverOnly(origin, token, id, reference), /confirm read-only invoice recovery/);
        assert.deepEqual(seen.splice(0), [preflight]);
        flags = {...capabilities, external_invoice_recovery_supported: true, fiscal_dispatch: 'potentially_enabled'};
        await assert.rejects(recoverOnly(origin, token, id, reference), /safe intake-only mode/);
        assert.deepEqual(seen.splice(0), [preflight]);
        await assert.rejects(recoverOnly(origin, token, 'REAL-1', reference), /original DEMO-/);
        await assert.rejects(recoverOnly(origin, 'demo-only', id, reference), /scoped sandbox credential/);
        await assert.rejects(recoverOnly('https://example.invalid', token, id, reference), /numeric loopback/);
        assert.deepEqual(seen, []);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('mock recovers only a fixture that already exists; a miss does not create one', async () => {
    const server = mockServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        const origin = 'http://127.0.0.1:' + server.address().port;
        const headers = {authorization: 'Bearer demo-only', 'x-connect-external-invoice-id': 'DEMO-original-001'};
        const url = origin + '/api/connect/v1/invoices/recovery';
        assert.equal((await fetch(url, {headers})).status, 404);
        assert.equal((await fetch(url, {headers})).status, 404);
        const created = await exchange(origin, 'demo-only', 'DEMO-original-001');
        const found = await fetch(url, {headers});
        assert.equal(found.status, 200);
        assert.equal((await found.json()).reference, created.reference);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('standalone CLI recovers only the original fixture and never falls back to POST', async (t) => {
    const reference = '0b63c5d4-fa4c-4a89-93f5-120ecf315f02';
    const id = 'DEMO-cli-original';
    const token = 'tn_sandbox_' + 'a'.repeat(64);
    const recovery = '/api/connect/v1/invoices/recovery';
    const safe = {reference, status: 'received', environment: 'sandbox', service: 'fbr_pos',
        reported: false, fiscal_number: null, qr_payload: null, central_verification: 'unknown'};
    const receiptContract = {
        local_acknowledgement: {
            status: 'ims_local_accepted', may_expose_saved_fiscal_number_and_qr: true,
            implies_central_reporting: false,
        },
        uncertain_result: {
            status: 'verification_pending', recovery_method: 'GET', recovery_path: recovery,
            external_id_header: 'X-Connect-External-Invoice-Id', automatic_resubmission: false,
        },
        sandbox_commercial_metering_eligible: false,
    };
    const seen = [];
    let phase = 'present';
    const server = createServer((req, res) => {
        seen.push([req.method, req.url, req.headers.authorization, req.headers['x-connect-external-invoice-id']]);
        if (req.method === 'GET' && req.url === capabilitiesPath) {
            return reply(res, 200, {...capabilities, external_invoice_recovery_supported: true,
                receipt_status_contract: receiptContract});
        }
        if (req.method !== 'GET' || req.url !== recovery) return reply(res, 405, {error: 'reads only'});
        if (phase === 'missing') return reply(res, 404, {error: 'not found'});
        if (phase === 'uncertain') return reply(res, 200, {...safe, status: 'verification_pending'});
        return reply(res, 200, safe);
    });
    await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
    t.after(() => new Promise(resolve => server.close(resolve)));
    const origin = 'http://127.0.0.1:' + server.address().port;
    const run = () => new Promise((resolve, reject) => {
        execFile(process.execPath, [fileURLToPath(new URL('./demo.mjs', import.meta.url)),
            '--local-recover', origin, id, reference],
        {env: {...process.env, CONNECT_DEMO_SANDBOX_TOKEN: token}, timeout: 10000},
        (error, stdout, stderr) => {
            if (error && !Number.isInteger(error.code)) return reject(error);
            resolve({code: error?.code ?? 0, stdout, stderr});
        });
    });
    const requests = [['GET', capabilitiesPath, 'Bearer ' + token, undefined],
        ['GET', recovery, 'Bearer ' + token, id]];
    const ok = await run();
    assert.equal(ok.code, 0);
    assert.equal(ok.stderr, '');
    assert.deepEqual(JSON.parse(ok.stdout), {
        reference, status: 'received', reported: false, central_verification: 'unknown',
        has_fiscal_number: false, has_qr_payload: false,
    });
    assert.deepEqual(seen.splice(0), requests);
    for (const [state, error] of [['missing', /HTTP status: 404/], ['uncertain', /outside intake-only mode/]]) {
        phase = state;
        const refused = await run();
        assert.equal(refused.code, 1);
        assert.equal(refused.stdout, '');
        assert.match(refused.stderr, error);
        assert.ok(!refused.stderr.includes(token), 'CLI diagnostics must not include the sandbox token');
        assert.deepEqual(seen.splice(0), requests);
    }
});
