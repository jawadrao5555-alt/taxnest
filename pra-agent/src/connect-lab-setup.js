'use strict';

const { createHash } = require('node:crypto');
const { request } = require('node:http');

function setupDeviceId(installUid) {
    if (typeof installUid !== 'string' || !/^dev-[a-f0-9]{24}$/.test(installUid)) return null;
    // RFC 4122 UUIDv5 using the URL namespace; do not replace the existing per-install ID.
    const bytes = createHash('sha1').update(Buffer.from('6ba7b8119dad11d180b400c04fd430c8', 'hex'))
        .update('urn:taxnest:lab-setup:' + installUid).digest().subarray(0, 16);
    bytes[6] = (bytes[6] & 15) | 0x50;
    bytes[8] = (bytes[8] & 63) | 0x80;
    return bytes.toString('hex').replace(/^(........)(....)(....)(....)(............)$/, '$1-$2-$3-$4-$5');
}

function setupPort(agentUrl) {
    const match = typeof agentUrl === 'string' && /^http:\/\/127\.0\.0\.1:([1-9][0-9]{0,4})\/api\/agent\/?$/.exec(agentUrl);
    return match && Number(match[1]) <= 65535 ? Number(match[1]) : null;
}

// This first-run request uses no paired native Agent config or credentials.
async function sendSetupHeartbeat(agentUrl, installUid, credential) {
    const port = setupPort(agentUrl), device_uid = setupDeviceId(installUid);
    if (!port || !device_uid || typeof credential !== 'string' || !/^tn_lab_setup_[0-9a-f]{64}$/.test(credential)) return false;
    const body = JSON.stringify({ device_uid });
    return new Promise(resolve => {
        const req = request({ hostname: '127.0.0.1', port, agent: false,
            path: '/api/connect/v1/lab-setup/heartbeat', method: 'POST', signal: AbortSignal.timeout(5000),
            headers: { authorization: 'Bearer ' + credential, 'content-type': 'application/json',
                accept: 'application/json', 'content-length': Buffer.byteLength(body) } }, res => {
            if (res.statusCode !== 200) { res.destroy(); return resolve(false); }
            let size = 0;
            const chunks = [];
            res.on('aborted', () => resolve(false));
            res.on('error', () => resolve(false));
            res.on('data', chunk => {
                size += chunk.length;
                if (size > 1024) { res.destroy(); return resolve(false); }
                chunks.push(chunk);
            });
            res.on('end', () => {
                try {
                    const result = JSON.parse(Buffer.concat(chunks));
                    resolve(result.environment === 'sandbox' && result.status === 'setup_seen' && result.fiscal_dispatch === 'off');
                } catch { resolve(false); }
            });
        });
        req.on('error', () => resolve(false));
        req.end(body);
    });
}
module.exports = { setupDeviceId, setupPort, sendSetupHeartbeat };
