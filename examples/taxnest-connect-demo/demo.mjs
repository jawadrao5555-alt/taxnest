import { createServer } from 'node:http';
import { randomUUID } from 'node:crypto';
import { pathToFileURL } from 'node:url';

const capabilitiesPath = '/api/connect/v1/capabilities';
const path = '/api/connect/v1/invoices';
const recoveryPath = path + '/recovery';
const recoveryHeader = 'x-connect-external-invoice-id';
const demoId = /^DEMO-[A-Za-z0-9_.-]{1,59}$/;
const sandboxToken = /^tn_sandbox_[a-f0-9]{64}$/;

const mockReceiptStatusContract = {
    local_acknowledgement: {
        status: 'ims_local_accepted', may_expose_saved_fiscal_number_and_qr: true,
        implies_central_reporting: false,
    },
    uncertain_result: {
        status: 'verification_pending', recovery_method: 'GET',
        recovery_path: recoveryPath, external_id_header: 'X-Connect-External-Invoice-Id',
        automatic_resubmission: false,
    },
    sandbox_commercial_metering_eligible: false,
};

const mockCapabilities = {
    api_version: 'v1', environment: 'sandbox', service: 'fbr_pos',
    sandbox_authorized: true, fiscal_dispatch: 'off',
    intake_only_supported: true, intake_only_ready: true, external_invoice_recovery_supported: true,
    receipt_status_contract: mockReceiptStatusContract,
    production_supported: false, invoice_schemas: ['legacy-service-v1'],
};
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i;

export function invoice(id) {
    return {
        external_invoice_id: id, issued_at: '2026-12-01T09:00:00+05:00',
        currency: 'PKR', lines: [{
            service_code: 'DEMO_SERVICE', quantity: '1.000', unit_price: '100.00',
            discount_amount: '0.00', tax_amount: '0.00', line_total: '100.00',
        }], subtotal: '100.00', discount_amount: '0.00', tax_amount: '0.00',
        invoice_total: '100.00', received_amount: '100.00', payment_method: 'cash',
    };
}

function loopback(base) {
    const url = new URL(base);
    if (!['127.0.0.1', '[::1]'].includes(url.hostname) || url.protocol !== 'http:'
        || url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
        throw new Error('Use a plain HTTP numeric loopback origin, with no path or credentials.');
    }
    return url.origin;
}

export function mockServer() {
    const byId = new Map();
    const byReference = new Map();
    return createServer(async (req, res) => {
        const reply = (code, value) => {
            res.writeHead(code, {'content-type': 'application/json', 'cache-control': 'no-store'});
            res.end(JSON.stringify(value));
        };
        if (req.headers.authorization !== 'Bearer demo-only') return reply(401, {error: 'unauthorized'});
        if (req.method === 'GET' && req.url === capabilitiesPath) return reply(200, mockCapabilities);
        if (req.method === 'POST' && req.url === path) {
            if (req.headers['x-connect-mode'] !== 'intake-only') return reply(422, {error: 'intake-only required'});
            let body = '';
            req.setEncoding('utf8');
            for await (const part of req) {
                body += part;
                if (Buffer.byteLength(body) > 32768) return reply(413, {error: 'too large'});
            }
            let value;
            try { value = JSON.parse(body); } catch { return reply(422, {error: 'invalid JSON'}); }
            const id = value?.external_invoice_id;
            if (typeof id !== 'string' || !/^[A-Za-z0-9_.-]{1,64}$/.test(id)) {
                return reply(422, {error: 'missing invoice ID'});
            }
            const existing = byId.get(id);
            if (existing && existing.body !== body) return reply(409, {error: 'changed invoice'});
            if (!existing && byId.size >= 100) return reply(503, {error: 'demo capacity reached'});
            const record = existing ?? {body, result: {
                reference: randomUUID(), environment: 'sandbox', service: 'fbr_pos', reported: false,
                status: 'received', fiscal_number: null, qr_payload: null, central_verification: 'unknown',
            }};
            byId.set(id, record);
            byReference.set(record.result.reference, record.result);
            return reply(202, record.result);
        }
        if (req.method === 'GET' && req.url === recoveryPath) {
            const id = req.headers[recoveryHeader];
            if (typeof id !== 'string' || !demoId.test(id)) return reply(422, {error: 'invalid demo invoice ID'});
            const record = byId.get(id);
            return record ? reply(200, record.result) : reply(404, {error: 'not found'});
        }
        if (req.method === 'GET' && req.url.startsWith(path + '/')) {
            const result = byReference.get(req.url.slice(path.length + 1));
            if (result) return reply(200, result);
        }
        return reply(404, {error: 'not found'});
    });
}

async function sandboxClient(origin, token) {
    const options = {redirect: 'error', headers: {authorization: 'Bearer ' + token, accept: 'application/json'}};
    async function fetchJson(endpoint, expected, request = {}) {
        const response = await fetch(origin + endpoint, {...options, ...request, signal: AbortSignal.timeout(5000)});
        if (response.status !== expected) throw new Error('Unexpected HTTP status: ' + response.status);
        return response.json();
    }
    async function fetchSandbox(endpoint, expected, request = {}) {
        const result = await fetchJson(endpoint, expected, request);
        if (result?.environment !== 'sandbox' || result?.service !== 'fbr_pos' || !uuid.test(result.reference)) {
            throw new Error('Refused unexpected sandbox response.');
        }
        if (result.status !== 'received' || result.reported !== false
            || result.central_verification !== 'unknown' || result.fiscal_number !== null
            || result.qr_payload !== null) {
            throw new Error('Refused a response outside intake-only mode. Check local bridge settings.');
        }
        return result;
    }
    const capabilities = await fetchJson(capabilitiesPath, 200);
    if (capabilities?.api_version !== 'v1' || capabilities.environment !== 'sandbox'
        || capabilities.service !== 'fbr_pos' || capabilities.sandbox_authorized !== true
        || capabilities.fiscal_dispatch !== 'off' || capabilities.intake_only_supported !== true
        || capabilities.intake_only_ready !== true || capabilities.production_supported !== false
        || !Array.isArray(capabilities.invoice_schemas)
        || !capabilities.invoice_schemas.includes('legacy-service-v1')) {
        throw new Error('Sandbox capabilities did not confirm safe intake-only mode.');
    }
    async function lookup(reference) {
        const result = await fetchSandbox(path + '/' + reference, 200);
        if (result.reference !== reference) {
            throw new Error('The authenticated sandbox reference did not match.');
        }
        return result;
    }
    async function recover(id, reference) {
        if (capabilities.external_invoice_recovery_supported !== true) {
            throw new Error('Sandbox capabilities did not confirm read-only invoice recovery.');
        }
        const contract = capabilities.receipt_status_contract;
        const uncertain = contract?.uncertain_result;
        const local = contract?.local_acknowledgement;
        if (contract?.sandbox_commercial_metering_eligible !== false
            || uncertain?.status !== 'verification_pending' || uncertain.recovery_method !== 'GET'
            || uncertain.recovery_path !== recoveryPath
            || typeof uncertain.external_id_header !== 'string'
            || uncertain.external_id_header.toLowerCase() !== recoveryHeader
            || uncertain.automatic_resubmission !== false
            || local?.status !== 'ims_local_accepted' || local.implies_central_reporting !== false
            || local.may_expose_saved_fiscal_number_and_qr !== true) {
            throw new Error('Sandbox receipt contract did not confirm read-only recovery without replay or commercial metering.');
        }
        // Do not use the advertised route or header as a request destination.
        const result = await fetchSandbox(recoveryPath, 200, {
            headers: {...options.headers, [recoveryHeader]: id},
        });
        if (result.reference !== reference) {
            throw new Error('The recovered sandbox reference did not match.');
        }
        return result;
    }
    return {lookup, recover, fetchSandbox, headers: options.headers};
}

function redacted(result) {
    return {reference: result.reference, status: result.status, reported: result.reported === true,
        central_verification: result.central_verification,
        has_fiscal_number: Boolean(result.fiscal_number), has_qr_payload: Boolean(result.qr_payload)};
}

export async function lookupOnly(base, token, reference) {
    const origin = loopback(base);
    if (typeof token !== 'string' || !sandboxToken.test(token)
        || typeof reference !== 'string' || !uuid.test(reference)) {
        throw new Error('A scoped sandbox credential and known synthetic reference are required.');
    }
    const client = await sandboxClient(origin, token);
    return redacted(await client.lookup(reference));
}

export async function recoverOnly(base, token, id, reference) {
    const origin = loopback(base);
    if (typeof token !== 'string' || !sandboxToken.test(token)
        || typeof id !== 'string' || !demoId.test(id)
        || typeof reference !== 'string' || !uuid.test(reference)) {
        throw new Error('A scoped sandbox credential, original DEMO- invoice ID and known synthetic reference are required.');
    }
    const client = await sandboxClient(origin, token);
    return redacted(await client.recover(id, reference));
}

export async function exchange(base, token, id, {preflightReference} = {}) {
    const origin = loopback(base);
    if (typeof id !== 'string' || !demoId.test(id)) throw new Error('A synthetic DEMO- invoice ID is required.');
    if (token !== 'demo-only' && (typeof token !== 'string' || !sandboxToken.test(token) || preflightReference === undefined)) {
        throw new Error('A scoped sandbox credential and known synthetic reference are required.');
    }
    if (preflightReference !== undefined
        && (typeof preflightReference !== 'string' || !uuid.test(preflightReference))) {
        throw new Error('A known synthetic sandbox reference is required.');
    }
    const client = await sandboxClient(origin, token);
    if (preflightReference !== undefined) await client.lookup(preflightReference);
    const body = JSON.stringify(invoice(id));
    const submit = () => client.fetchSandbox(path, 202, {
        method: 'POST', body, headers: {...client.headers, 'content-type': 'application/json', 'X-Connect-Mode': 'intake-only'},
    });
    const first = await submit();
    const retry = await submit();
    const lookup = await client.lookup(first.reference);
    if (first.reference !== retry.reference || first.reference !== lookup.reference) {
        throw new Error('The original, retry and status responses did not match.');
    }
    return redacted(lookup);
}

export async function runMock() {
    const server = mockServer();
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    try {
        return await exchange('http://127.0.0.1:' + server.address().port, 'demo-only', 'DEMO-' + randomUUID());
    } finally {
        await new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve()));
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    try {
        const args = process.argv.slice(2);
        let result;
        if (args.length === 0) {
            result = await runMock();
        } else if (args.length === 3 && args[0] === '--local-status') {
            result = await lookupOnly(args[1], process.env.CONNECT_DEMO_SANDBOX_TOKEN, args[2]);
        } else if (args.length === 4 && args[0] === '--local-recover') {
            result = await recoverOnly(args[1], process.env.CONNECT_DEMO_SANDBOX_TOKEN, args[2], args[3]);
        } else {
            const [flag, base, id, preflightReference] = args;
            const token = process.env.CONNECT_DEMO_SANDBOX_TOKEN;
            if (args.length !== 4 || flag !== '--local-sandbox' || !demoId.test(id)
                || !uuid.test(preflightReference) || !sandboxToken.test(token ?? '')) {
                throw new Error('Usage: --local-recover <loopback origin> <original-DEMO-invoice-id> <known-synthetic-reference> or --local-status <loopback origin> <known-synthetic-reference> or --local-sandbox <loopback origin> <DEMO-invoice-id> <known-synthetic-reference>; set CONNECT_DEMO_SANDBOX_TOKEN privately.');
            }
            result = await exchange(base, token, id, {preflightReference});
        }
        console.log(JSON.stringify(result));
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}
