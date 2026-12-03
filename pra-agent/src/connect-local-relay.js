'use strict';

const { request } = require('node:http');

const MAX_BYTES = 64 * 1024;
const RECOVERY_HEADER = 'x-connect-external-invoice-id';
const externalId = /^[A-Za-z0-9_.:-]{1,128}$/;
const referencePattern = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i;

function makeSandboxIntakeRelay({ agentUrl, sandboxToken }) {
    // Derive the destination from the paired isolated Agent installation.
    // No production hosts, proxies, alternate IP spellings or caller-supplied destinations.
    const target = typeof agentUrl === 'string'
        && /^http:\/\/127\.0\.0\.1:([1-9][0-9]{0,4})\/api\/agent\/?$/.exec(agentUrl);
    if (!target || Number(target[1]) > 65535 || typeof sandboxToken !== 'string'
        || !/^tn_sandbox_[a-f0-9]{64}$/.test(sandboxToken)) {
        throw new TypeError('Connect intake requires a paired numeric-loopback QA server and sandbox credential');
    }

    return (method, { invoice, recoveryId }) => new Promise(resolve => {
        const submitting = method === 'POST';
        const payload = submitting ? JSON.stringify(invoice) : undefined;
        const failure = () => resolve({
            status: 502,
            body: { error: submitting ? 'submission_outcome_unknown' : 'recovery_unavailable' },
        });
        const upstream = request({
            hostname: '127.0.0.1',
            port: Number(target[1]),
            path: '/api/connect/v1/invoices' + (submitting ? '' : '/recovery'),
            method,
            signal: AbortSignal.timeout(5000),
            agent: false,
            headers: {
                authorization: 'Bearer ' + sandboxToken,
                accept: 'application/json',
                ...(submitting ? {
                    'content-type': 'application/json',
                    'content-length': Buffer.byteLength(payload),
                    'x-connect-mode': 'intake-only',
                } : { [RECOVERY_HEADER]: recoveryId }),
            },
        }, response => {
            // Never follow redirects, echo raw upstream bodies, or transport fiscal marks.
            const errors = { 401: 'sandbox_scope_unavailable', 403: 'sandbox_scope_unavailable',
                404: 'invoice_or_sandbox_unavailable', 409: 'intake_conflict_or_dispatch_enabled',
                422: 'invalid_invoice' };
            if (errors[response.statusCode]) {
                response.destroy();
                return resolve({ status: response.statusCode, body: { error: errors[response.statusCode] } });
            }
            if (response.statusCode !== (submitting ? 202 : 200)) {
                response.destroy();
                return failure();
            }
            const chunks = [];
            let size = 0;
            response.on('error', failure);
            response.on('aborted', failure);
            response.on('data', chunk => {
                size += chunk.length;
                if (size > MAX_BYTES) {
                    response.destroy();
                    return failure();
                }
                chunks.push(chunk);
            });
            response.on('end', () => {
                try {
                    const result = JSON.parse(Buffer.concat(chunks).toString('utf8'));
                    if (result?.environment !== 'sandbox' || result.service !== 'fbr_pos'
                        || result.status !== 'received' || result.reported !== false
                        || result.fiscal_number !== null || result.qr_payload !== null
                        || !referencePattern.test(result.reference ?? '')) return failure();
                    return resolve({ status: response.statusCode, body: {
                        reference: result.reference,
                        environment: 'sandbox',
                        service: 'fbr_pos',
                        status: 'received',
                        reported: false,
                        fiscal_number: null,
                        qr_payload: null,
                    } });
                } catch {
                    return failure();
                }
            });
        });
        upstream.on('error', failure);
        upstream.end(payload);
    });
}

module.exports = { makeSandboxIntakeRelay, MAX_BYTES, RECOVERY_HEADER, externalId };
