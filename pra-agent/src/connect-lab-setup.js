'use strict';

const { createHash } = require('node:crypto');
const http = require('node:http');
const https = require('node:https');
const { isIPv4 } = require('node:net');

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

function privateIpv4(host) {
    return typeof host === 'string' && isIPv4(host) && /^(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)/.test(host);
}

// The staged destination is set on the workstation, never by the caller or Laravel response.
// Corporate DNS names and private IPs both require the operator-pinned private address.
function setupTarget(agentUrl, staging) {
    if (staging?.enabled !== true) {
        const port = setupPort(agentUrl);
        return port ? { secure: false, options: { hostname: '127.0.0.1', port } } : null;
    }
    const { origin, ip } = staging;
    if (typeof origin !== 'string' || origin.length > 270 || agentUrl !== origin + '/api/agent' || !privateIpv4(ip)) return null;
    let parsed;
    try { parsed = new URL(origin); } catch { return null; }
    const host = parsed.hostname;
    if (parsed.protocol !== 'https:' || parsed.origin !== origin || parsed.pathname !== '/' || parsed.search || parsed.hash
        || parsed.username || parsed.password || (parsed.port && Number(parsed.port) < 1)) return null;
    if (['taxnest.pk', 'taxnest.com.pk'].some(live => host === live || host.endsWith('.' + live))) return null;
    if (isIPv4(host) ? host !== ip : !(host.length <= 253 && /\.[a-z][a-z0-9-]*[a-z0-9]$/.test(host)
        && host.split('.').every(s => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(s)))) return null;
    return { secure: true, options: {
        hostname: host, port: Number(parsed.port || 443), family: 4, rejectUnauthorized: true, minVersion: 'TLSv1.2',
        // No live DNS resolver or HTTP proxy can substitute the workstation-provisioned address.
        lookup: (name, opts, cb) => name === host
            ? (opts.all ? cb(null, [{ address: ip, family: 4 }]) : cb(null, ip, 4))
            : cb(new Error('Private setup origin changed')),
    } };
}

// This first-run request uses no paired native Agent config or credentials.
async function sendSetupHeartbeat(agentUrl, installUid, credential, staging) {
    const target = setupTarget(agentUrl, staging), device_uid = setupDeviceId(installUid);
    if (!target || !device_uid || typeof credential !== 'string' || !/^tn_lab_setup_[0-9a-f]{64}$/.test(credential)) return false;
    const body = JSON.stringify({ device_uid });
    return new Promise(resolve => {
        const req = (target.secure ? https : http).request({ ...target.options, agent: false,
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
module.exports = { setupDeviceId, setupPort, setupTarget, sendSetupHeartbeat };
