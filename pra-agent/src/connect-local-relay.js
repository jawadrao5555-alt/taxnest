'use strict';

const { imsReceipt } = require('./connect-ims-receipt');
const { request } = require('node:http');

// Match the Cloud intake maximum, separately from bounded response buffering.
const MAX_BYTES = 32 * 1024;
const MAX_RESPONSE_BYTES = 64 * 1024;
const RECOVERY_HEADER = 'x-connect-external-invoice-id';
const externalId = /^[A-Za-z0-9_.:-]{1,128}$/;
const referencePattern = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i;

function makeSandboxIntakeRelay({ agentUrl, sandboxToken, imsDeviceUid, imsCompanyId, imsSubmit = false }) {
    // Derive the destination from the paired isolated Agent installation.
    // No production hosts, proxies, alternate IP spellings or caller-supplied destinations.
    const target = typeof agentUrl === 'string'
        && /^http:\/\/127\.0\.0\.1:([1-9][0-9]{0,4})\/api\/agent\/?$/.exec(agentUrl);
    if (!target || Number(target[1]) > 65535 || typeof sandboxToken !== 'string'
        || !/^tn_sandbox_[a-f0-9]{64}$/.test(sandboxToken)) {
        throw new TypeError('Connect intake requires a paired numeric-loopback QA server and sandbox credential');
    }

    if (imsDeviceUid !== undefined && (typeof imsDeviceUid !== 'string'
        || !/^dev-[a-f0-9]{24}$/.test(imsDeviceUid)
        || typeof imsCompanyId !== 'string' || !/^[1-9][0-9]{0,18}$/.test(imsCompanyId))) throw new TypeError('Invalid paired device');

    function readSandbox({ path, method, headers, payload, success }) {
        return new Promise(resolve => {
            const failure = () => resolve(null);
            const upstream = request({
                hostname: '127.0.0.1',
                port: Number(target[1]),
                path: '/api/connect/v1/' + path,
                method,
                signal: AbortSignal.timeout(5000),
                agent: false,
                headers: {
                    authorization: 'Bearer ' + sandboxToken,
                    accept: 'application/json',
                    ...headers,
                },
            }, response => {
                // Never follow redirects or transport a non-success body.
                if (response.statusCode !== success) {
                    response.destroy();
                    return resolve({ status: response.statusCode, json: null });
                }
                const chunks = [];
                let size = 0;
                response.on('error', failure);
                response.on('aborted', failure);
                response.on('data', chunk => {
                    size += chunk.length;
                    if (size > MAX_RESPONSE_BYTES) {
                        response.destroy();
                        return failure();
                    }
                    chunks.push(chunk);
                });
                response.on('end', () => {
                    try {
                        const json = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks)));
                        return resolve({ status: response.statusCode, json });
                    } catch {
                        return failure();
                    }
                });
            });
            upstream.on('error', failure);
            upstream.end(payload);
        });
    }

    async function readiness() {
        const headers = imsDeviceUid ? { 'x-connect-device-uid': imsDeviceUid, 'x-connect-company-id': imsCompanyId } : {};
        const probe = await readSandbox({ path: 'capabilities', method: 'GET', success: 200, headers });
        const caps = probe?.json;
        const scoped = caps?.api_version === 'v1' && caps.environment === 'sandbox' && caps.service === 'fbr_pos'
            && caps.sandbox_authorized === true && caps.external_invoice_recovery_supported === true
            && caps.production_supported === false;
        return {
            intake: scoped && caps.fiscal_dispatch === 'off' && caps.intake_only_supported === true && caps.intake_only_ready === true,
            ims: scoped && !!imsDeviceUid && imsSubmit === true && caps.ims_submission_supported === true,
        };
    }

    async function send(method, { invoice, recoveryId, ims = false }) {
        const submitting = method === 'POST';
        if (ims && (!imsDeviceUid || (submitting && (imsSubmit !== true || invoice?.schema_version !== 'connect-ims-v1'))))
            return { status: 422, body: { error: 'ims_invoice_required' } };
        const payload = submitting ? JSON.stringify(invoice) : undefined;
        if (submitting && Buffer.byteLength(payload) > MAX_BYTES) {
            return { status: 413, body: { error: 'invalid_body_size' } };
        }
        const result = await readSandbox({
            path: 'invoices' + (submitting ? '' : '/recovery'),
            method,
            payload,
            success: submitting ? 202 : 200,
            headers: submitting ? {
                'content-type': 'application/json',
                'content-length': Buffer.byteLength(payload),
                'x-connect-mode': ims ? 'ims-submit' : 'intake-only',
                ...(ims ? { 'x-connect-device-uid': imsDeviceUid, 'x-connect-company-id': imsCompanyId } : {}),
            } : { [RECOVERY_HEADER]: recoveryId, ...(ims ? { 'x-connect-device-uid': imsDeviceUid, 'x-connect-company-id': imsCompanyId } : {}) },
        });
        const errors = { 401: 'sandbox_scope_unavailable', 403: 'sandbox_scope_unavailable',
            404: 'invoice_or_sandbox_unavailable', 409: 'intake_conflict_or_dispatch_enabled',
            413: 'invalid_body_size', 422: 'invalid_invoice' };
        if (errors[result?.status]) {
            return { status: result.status, body: { error: errors[result.status] } };
        }
        const json = result?.json;
        if (ims) {
            const receipt = imsReceipt(json);
            return receipt ? { status: result.status, body: receipt }
                : { status: 502, body: { error: submitting ? 'submission_outcome_unknown' : 'recovery_unavailable' } };
        }
        // Never echo raw upstream bodies or transport fiscal marks.
        if (json?.environment !== 'sandbox' || json.service !== 'fbr_pos'
            || json.status !== 'received' || json.reported !== false
            || json.fiscal_number !== null || json.qr_payload !== null
            || typeof json.reference !== 'string' || !referencePattern.test(json.reference)) {
            return { status: 502, body: {
                error: submitting ? 'submission_outcome_unknown' : 'recovery_unavailable',
            } };
        }
        return { status: result.status, body: {
            reference: json.reference,
            environment: 'sandbox',
            service: 'fbr_pos',
            status: 'received',
            reported: false,
            fiscal_number: null,
            qr_payload: null,
        } };
    }

    return { readiness, send, imsEnabled: !!imsDeviceUid, imsSubmit: !!imsDeviceUid && imsSubmit === true };
}

module.exports = { makeSandboxIntakeRelay, MAX_BYTES, RECOVERY_HEADER, externalId };
