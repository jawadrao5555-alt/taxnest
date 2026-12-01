'use strict';

const { timingSafeEqual } = require('node:crypto');
const { createServer } = require('node:http');

const endpoint = '/connect/local/v1/capabilities';
const tokenPattern = /^tn_local_[a-f0-9]{64}$/;

async function startConnectLocalCapabilities({
    enabled = false,
    token,
    port = 0,
    readState,
} = {}) {
    if (enabled !== true) {
        return null;
    }
    if (typeof token !== 'string' || !tokenPattern.test(token)
        || !Number.isInteger(port) || port < 0 || port > 65535
        || typeof readState !== 'function') {
        throw new TypeError('Connect Local API requires a scoped credential, port and state provider');
    }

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

        // The socket probe does not trust forwarded headers, DNS aliases or browser origins.
        if (req.socket.remoteAddress !== '127.0.0.1'
            || req.headers.host !== '127.0.0.1:' + server.address()?.port
            || req.headers.origin !== undefined
            || req.headers.forwarded !== undefined
            || Object.keys(req.headers).some(key => key.startsWith('x-forwarded-'))) {
            return reply(403, { error: 'local_connection_required' });
        }
        if (req.method !== 'GET' || req.url !== endpoint) {
            return reply(404, { error: 'not_found' });
        }

        const auth = typeof req.headers.authorization === 'string'
            ? Buffer.from(req.headers.authorization) : Buffer.alloc(0);
        if (auth.length !== expected.length || !timingSafeEqual(auth, expected)) {
            return reply(401, { error: 'unauthorized' });
        }

        try {
            const state = readState();
            // Whitelist scalar state only. Never return the Agent's full configuration or diagnostics.
            return reply(200, {
                version: 1,
                agent_paired: state?.paired === true,
                agent_running: state?.running === true,
                fiscal_dispatch_supported: false,
            });
        } catch {
            return reply(503, { error: 'agent_state_unavailable' });
        }
    });

    server.headersTimeout = 5000;
    server.requestTimeout = 5000;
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
