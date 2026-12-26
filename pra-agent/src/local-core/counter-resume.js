'use strict';

const {createHash,createHmac,timingSafeEqual} = require('crypto');
const {heartbeatAllowsCore} = require('./lifecycle');
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const ttl = 12 * 3600000;

// Only Main ever sees the opaque OS-protected resume grant. The prior login,
// enrollment, device partition, lease, page and every served byte must match.
function binding(config, origin, cookies, now, session) {
    if (!config?.apiKey || !origin.startsWith('https://') || new URL(config.serverUrl).origin !== origin) return null;
    if (!session?.name || !/^[a-f0-9]{64}$/.test(session.key)) return null;
    const one = name => {
        const rows = cookies.filter(c=>c.name===name && c.httpOnly && c.value && c.expirationDate*1000>now);
        return rows.length===1 ? rows[0] : null;
    };
    const c = one(session.name);
    const proof = one('tn_counter_proof');
    if (!c || !proof?.secure || proof.path!==c.path || proof.domain!==c.domain ||
        !/^[a-f0-9]{64}$/.test(proof.value)) return null;
    // Symfony encodes cookie values on the wire. Laravel rotates the IV
    // on every StartSession response even when the logical session is unchanged.
    const expected = createHmac('sha256',session.key).update(decodeURIComponent(c.value)).digest();
    if (!timingSafeEqual(expected,Buffer.from(proof.value,'hex'))) return null;
    return digest(JSON.stringify([config.companyId,config.deviceUid,config.serverUrl,config.apiKey,
        origin,c.name,c.domain,c.path,session.key]));
}

function valid(data, context, now) {
    const {config, origin, cookies} = context;
    if (!data || !data.binding || data.binding !== binding(config,origin,cookies,now,data.scope.sessionBinding) ||
        !heartbeatAllowsCore(config,data.heartbeat)) return false;
    const {scope, heartbeat, page} = data;
    const expiry = Date.parse(scope.lease.expires_at);
    const saved = Date.parse(page.savedAt);
    return page.origin === origin && page.hash && page.assets &&
        saved <= now && now - saved < ttl && heartbeat.positive === true &&
        heartbeat.at_ms <= now && now - heartbeat.at_ms < ttl &&
        expiry > now && expiry <= now + ttl &&
        String(scope.company_id) === String(config.companyId) && scope.device_uid === config.deviceUid &&
        scope.lease.scope.device_id === config.deviceUid && !!scope.lease.chain?.signing_secret &&
        !!scope.lease.token && !!scope.lease.lease_id &&
        ['company_id','branch_id','user_id'].every(k=>(/^[1-9]\d*$/.test(scope[k]) ||
            (k === 'branch_id' && scope[k] === '0' && scope.lease.head_office === true)) &&
            String(scope[k]) === String(scope.lease.scope[k]) && String(scope[k]) === String(page[k]));
}

function seal(storage, context, trusted, heartbeat, page, now=Date.now()) {
    try {
        if (!storage.isEncryptionAvailable() || storage.getSelectedStorageBackend?.() === 'basic_text') return null;
        const {company_id,branch_id,user_id,device_uid,configCompanyId,lease,sessionBinding}=trusted;
        const data={scope:{company_id,branch_id,user_id,device_uid,configCompanyId,lease,sessionBinding},heartbeat,page,
            binding:binding(context.config,context.origin,context.cookies,now,sessionBinding)};
        if (!valid(data,context,now)) return null;
        return storage.encryptString(JSON.stringify(data)).toString('base64');
    } catch (_) {return null;}
}

function restore(storage, context, blob, now=Date.now()) {
    try {
        if (!blob || !storage.isEncryptionAvailable() || storage.getSelectedStorageBackend?.() === 'basic_text') return null;
        const data=JSON.parse(storage.decryptString(Buffer.from(blob,'base64')));
        return valid(data,context,now) ? data : null;
    } catch (_) {return null;}
}
module.exports={digest,seal,restore,binding};
