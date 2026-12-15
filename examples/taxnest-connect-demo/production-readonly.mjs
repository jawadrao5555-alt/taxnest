import { pathToFileURL } from 'node:url';

const root = 'https://taxnest.pk/api/connect/v1/production/';
const services = new Set(['fbr_pos', 'fbr_di', 'pra_eims']);
const actions = new Set(['guide', 'recover', 'receipt']);
const safeTag = /^[a-zA-Z0-9_-]{1,45}$/;

export async function checkProduction({service, action, externalId, key}, request = fetch) {
    if (!services.has(service) || !actions.has(action) ||
        (action === 'receipt' && service !== 'fbr_pos')) throw new Error('Unsupported service/action.');
    if (typeof key !== 'string' || !key || /[\s\u0000-\u001f\u007f]/.test(key)) {
        throw new Error('Use a scoped branch key in TAXNEST_CONNECT_KEY.');
    }
    const validId = service === 'fbr_pos' ? /^[A-Za-z0-9_.-]{1,64}$/ : /^[A-Za-z0-9_.:-]{1,128}$/;
    if (action !== 'guide' && (typeof externalId !== 'string' || !validId.test(externalId))) {
        throw new Error('Give the exact existing external invoice ID for this service.');
    }
    if (action === 'guide' && externalId !== undefined) throw new Error('The guide does not take an external invoice ID.');
    const suffix = {guide: 'guide', recover: 'invoices/recovery', receipt: 'invoices/receipt'}[action];
    const headers = { Authorization: 'Bearer ' + key, Accept: action === 'recover' ? 'application/json' : '*/*' };
    if (action !== 'guide') headers['X-Connect-External-Invoice-Id'] = externalId;

    let response;
    try {
        response = await request(root + service + '/' + suffix, {
            method: 'GET', headers, redirect: 'error', signal: AbortSignal.timeout(15000),
        });
    } catch {
        throw new Error('Request failed, timed out or tried to redirect. No retry attempted.');
    }
    const summary = { service, action, http: response.status, ok: response.ok };
    const type = (response.headers.get('content-type') ?? '').split(';')[0].trim().toLowerCase();
    if (!response.ok) {
        await response.body?.cancel();
        return summary;
    }
    if (action !== 'recover') {
        await response.body?.cancel();
        summary.documentReceived = action === 'guide' ? type === 'text/html' : ['text/html','application/pdf'].includes(type);
        summary.ok = summary.documentReceived;
        return summary;
    }
    if (type !== 'application/json') {
        await response.body?.cancel();
        return {...summary, ok: false};
    }
    let body;
    try { body = await response.json(); } catch { return {...summary, ok: false}; }
    if (!body || typeof body !== 'object' || Array.isArray(body) ||
        body.environment !== 'production' || body.service !== service ||
        typeof body.status !== 'string' || !safeTag.test(body.status)) return {...summary, ok: false};
    summary.status = body.status;
    if (typeof body.reported === 'boolean') summary.reported = body.reported;
    summary.fiscalNumberPresent = typeof body.fiscal_number === 'string' && body.fiscal_number.length > 0;
    return summary;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    try {
        const [, , service, action, externalId, ...rest] = process.argv;
        if (rest.length) throw new Error('Usage: node production-readonly.mjs <service> <guide|recover|receipt> [existing-id]');
        const result = await checkProduction({service, action, externalId, key: process.env.TAXNEST_CONNECT_KEY});
        console.log(JSON.stringify(result));
        process.exitCode = result.ok ? 0 : 1;
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}
