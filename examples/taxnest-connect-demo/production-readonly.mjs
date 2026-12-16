import { pathToFileURL } from 'node:url';

const root = 'https://taxnest.pk/api/connect/v1/production/';
const services = new Set(['fbr_pos', 'fbr_di', 'pra_eims']);
const actions = new Set(['guide', 'recover', 'receipt']);
const safeTag = /^[a-zA-Z0-9_-]{1,45}$/;
const sourceByReason = Object.freeze({
    central_confirmed: 'provider', ims_local_only: 'local_ims', provider_accepted: 'provider',
    provider_rejected: 'provider', ims_rejected: 'local_ims', dispatch_paused: 'taxnest',
    not_dispatched: 'unknown', response_pending: 'pending', outcome_unverified: 'pending', unknown: 'unknown',
});
const nextActions = Object.freeze({
    central_confirmed: 'Use the saved original. Do not resubmit.',
    ims_local_only: 'Check the original for separate central confirmation. Do not resubmit.',
    provider_accepted: 'Use the saved original. Do not resubmit.',
    provider_rejected: 'Ask the company owner to review the original rejection.',
    ims_rejected: 'Ask the company owner to review the original IMS rejection.',
    dispatch_paused: 'Ask the company owner to check if production dispatch is enabled.',
    not_dispatched: 'Ask the company owner to check the approved branch setup.',
    response_pending: 'Check the same original later. Do not resubmit.',
    outcome_unverified: 'Check the same original later or ask the owner to reconcile it. Do not resubmit.',
    unknown: 'Ask the company owner to reconcile the same original. Do not resubmit.',
});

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
    if (action === 'recover') headers['X-Connect-Diagnostics'] = '1';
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
        if (action === 'recover') {
            const details = {
                401: ['check_key', 'request', 'Confirm your current branch key and Authorization header.'],
                403: ['check_scope', 'unknown', 'Ask the owner to verify your approval and scope.'],
                404: ['unavailable_in_scope', 'unknown', 'Verify the service and original ID with the owner.'],
                409: ['reconcile_original', 'unknown', 'Reconcile the original; do not resubmit.'],
                422: ['invalid_lookup', 'request', 'Check the original ID format and send one ID header.'],
                429: ['rate_limited', 'request', 'Wait before another read. Do not submit again.'],
            }[response.status];
            if (details) {
                const [reason, source, nextAction] = details;
                summary.diagnostic = {reason, source, nextAction};
            }
        }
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
    const reason = body.diagnostic?.reason;
    if (typeof reason === 'string' && Object.hasOwn(nextActions, reason)) {
        summary.diagnostic = {reason, source: sourceByReason[reason], nextAction: nextActions[reason]};
    }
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
