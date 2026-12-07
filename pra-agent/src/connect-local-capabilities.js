'use strict';

const { timingSafeEqual } = require('node:crypto');
const { createServer } = require('node:http');
const { makeSandboxIntakeRelay, MAX_BYTES, RECOVERY_HEADER, externalId } = require('./connect-local-relay');

const endpoint = '/connect/local/v1/capabilities';
const invoices = '/connect/local/v1/invoices';
const tokenPattern = /^tn_local_[a-f0-9]{64}$/;

async function startConnectLocalCapabilities({
    enabled = false,
    token,
    port = 0,
    readState,
    intake,
    printReceipt,
} = {}) {
    if (enabled !== true) {
        return null;
    }
    if (typeof token !== 'string' || !tokenPattern.test(token)
        || !Number.isInteger(port) || port < 0 || port > 65535
        || typeof readState !== 'function') {
        throw new TypeError('Connect Local API requires a scoped credential, port and state provider');
    }

    const relay = intake === undefined ? null : makeSandboxIntakeRelay(intake);
    const canPrint = relay?.imsEnabled === true && typeof printReceipt === 'function';
    let activeRelays = 0;
    const expected = Buffer.from('Bearer ' + token);
    const server = createServer(async (req, res) => {
        function reply(code, body) {
            res.writeHead(code, {
                'Cache-Control': 'no-store',
                'Content-Type': 'application/json; charset=utf-8',
                'X-Content-Type-Options': 'nosniff',
                'Connection': 'close',
            });
            res.end(JSON.stringify(body));
        }

        const headerCount = name => {
            let count = 0;
            for (let i = 0; i < req.rawHeaders.length; i += 2) {
                if (req.rawHeaders[i].toLowerCase() === name) count++;
            }
            return count;
        };

        // The socket probe does not trust forwarded headers, DNS aliases or browser origins.
        if (req.socket.remoteAddress !== '127.0.0.1'
            || req.headers.host !== '127.0.0.1:' + server.address()?.port
            || headerCount('host') !== 1
            || req.headers.origin !== undefined
            || req.headers.forwarded !== undefined
            || Object.keys(req.headers).some(key => key.startsWith('x-forwarded-') || key.startsWith('sec-fetch-'))) {
            return reply(403, { error: 'local_connection_required' });
        }
        const capabilities = req.method === 'GET' && req.url === endpoint;
        const ims = relay?.imsEnabled === true && (req.url === invoices + '/ims' || req.url === invoices + '/ims/recovery');
        const base = ims ? invoices + '/ims' : invoices;
        const submit = relay && (!ims || relay.imsSubmit) && req.method === 'POST' && req.url === base;
        const recover = relay && req.method === 'GET' && req.url === base + '/recovery';
        const printing = canPrint && req.method === 'POST' && req.url === invoices + '/ims/print';
        if (!capabilities && !submit && !recover && !printing) {
            return reply(404, { error: 'not_found' });
        }

        // Status/capability requests have no body or expectation handshake.
        if (req.headers['transfer-encoding'] !== undefined
            || (!submit && req.headers['content-length'] !== undefined && req.headers['content-length'] !== '0')
            || req.headers.expect !== undefined) {
            return reply(400, { error: 'body_not_allowed' });
        }

        const auth = typeof req.headers.authorization === 'string'
            ? Buffer.from(req.headers.authorization) : Buffer.alloc(0);
        if (headerCount('authorization') !== 1 || auth.length !== expected.length || !timingSafeEqual(auth, expected)) {
            return reply(401, { error: 'unauthorized' });
        }

        if (!capabilities) {
            if (activeRelays >= 4) return reply(503, { error: 'sandbox_intake_busy' });
            activeRelays++;
            try {
                let invoice, recoveryId;
                if (submit) {
                    const length = req.headers['content-length'];
                    if (headerCount('content-length') !== 1 || !/^[1-9][0-9]{0,5}$/.test(length ?? '')
                        || Number(length) > MAX_BYTES) return reply(413, { error: 'invalid_body_size' });
                    if (headerCount('content-type') !== 1
                        || !/^application\/json(?:;\s*charset=utf-8)?$/i.test(req.headers['content-type'] ?? '')
                        || req.headers['content-encoding'] !== undefined) return reply(415, { error: 'json_required' });
                    const chunks = [];
                    let size = 0;
                    const timer = setTimeout(() => req.destroy(), 5000);
                    try {
                        for await (const chunk of req) {
                            size += chunk.length;
                            if (size > Number(length)) return reply(400, { error: 'invalid_invoice' });
                            chunks.push(chunk);
                        }
                        invoice = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks)));
                    } catch {
                        if (!res.destroyed) return reply(400, { error: 'invalid_invoice' });
                        return;
                    } finally {
                        clearTimeout(timer);
                    }
                    if (size !== Number(length) || !invoice || Array.isArray(invoice) || typeof invoice !== 'object'
                        || typeof invoice.external_invoice_id !== 'string' || !externalId.test(invoice.external_invoice_id)) {
                        return reply(422, { error: 'invalid_invoice' });
                    }
                } else {
                    recoveryId = req.headers[RECOVERY_HEADER];
                    if (headerCount(RECOVERY_HEADER) !== 1 || typeof recoveryId !== 'string' || !externalId.test(recoveryId)) {
                        return reply(422, { error: 'invalid_external_invoice_id' });
                    }
                }
                // Re-evaluate after reading the request: pairing may have changed while its body arrived.
                const state = readState();
                if (state?.paired !== true || state.running !== true) {
                    return reply(503, { error: 'agent_scope_unavailable' });
                }
                if (printing) {
                    const controller = new AbortController();
                    const onClose = () => controller.abort();
                    res.once('close', onClose);
                    const signal = AbortSignal.any([controller.signal, AbortSignal.timeout(90000)]);
                    // Only return the result of the attended spool request. No printer name, receipt or remote diagnostics.
                    const codes = { sent_to_printer: 200, no_acknowledgement: 409, cancelled: 409,
                        unavailable: 503, printer_unavailable: 503, print_outcome_unknown: 502 };
                    let outcome;
                    try {
                        outcome = await printReceipt(recoveryId, signal);
                    } catch { /* A driver or connection may have failed after spooling. */ }
                    finally { res.removeListener('close', onClose); }
                    if (res.destroyed) return;
                    if (typeof outcome !== 'string' || !Object.hasOwn(codes, outcome)) outcome = 'print_outcome_unknown';
                    return reply(codes[outcome], { print_status: outcome });
                }
                if (ims && submit) {
                    if (invoice.schema_version !== 'connect-ims-v1') return reply(422, { error: 'ims_invoice_required' });
                    if (!(await relay.readiness()).ims) return reply(409, { error: 'ims_submission_unavailable' });
                    const current = readState();
                    if (current?.paired !== true || current.running !== true) return reply(503, { error: 'agent_scope_unavailable' });
                }
                const result = await relay.send(req.method, { invoice, recoveryId, ims });
                // Pairing can lapse while either intake or IMS is awaiting the sandbox.
                // A submission may already be persisted. Never retry or expose its receipt here.
                let current;
                try { current = readState(); } catch { /* lost scope */ }
                if (current?.paired !== true || current.running !== true) return reply(502, { error:
                    submit ? 'submission_outcome_unknown' : 'recovery_unavailable' });
                return reply(result.status, result.body);
            } catch {
                return reply(503, { error: 'agent_scope_unavailable' });
            } finally {
                activeRelays--;
            }
        }

        try {
            let state = readState();
            let readiness = { intake: false, ims: false };
            if (relay && state?.paired === true && state?.running === true && activeRelays < 4) {
                activeRelays++;
                try {
                    readiness = await relay.readiness();
                    // A delayed readiness response does not preserve obsolete device scope.
                    state = readState();
                } finally {
                    activeRelays--;
                }
            }
            // Whitelist scalar state only. Never return the Agent's full configuration or diagnostics.
            return reply(200, {
                version: 1,
                agent_paired: state?.paired === true,
                agent_running: state?.running === true,
                fiscal_dispatch_supported: relay?.imsSubmit === true,
                ...(canPrint ? { sandbox_ims_print_supported: true } : {}),
                ...(relay?.imsEnabled ? { sandbox_ims_submission_supported: relay.imsSubmit, sandbox_ims_recovery_supported: true,
                    sandbox_ims_submission_ready: readiness.ims && state?.paired === true && state.running === true } : {}),
                ...(relay ? {
                    sandbox_intake_supported: true,
                    sandbox_recovery_supported: true,
                    sandbox_intake_ready: readiness.intake && state?.paired === true && state?.running === true,
                } : {}),
            });
        } catch {
            return reply(503, { error: 'agent_state_unavailable' });
        }
    });

    server.headersTimeout = 5000;
    server.requestTimeout = 5000;
    server.on('checkContinue', (_request, response) => {
        response.writeHead(417, { 'Cache-Control': 'no-store', Connection: 'close' });
        response.end();
    });
    server.on('upgrade', (_request, socket) => socket.destroy());
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(port, '127.0.0.1', () => {
            server.removeListener('error', reject);
            resolve();
        });
    });
    return server;
}

module.exports = { startConnectLocalCapabilities };
