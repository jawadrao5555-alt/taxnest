'use strict';

const {createHash} = require('crypto');
const {heartbeatAllowsCore} = require('./lifecycle');
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const ttl = 12 * 3600000;

// Only Main ever sees the opaque OS-protected resume grant. The prior login,
// enrollment, device partition, lease, page and every served byte must match.
function binding(config, origin, cookies, now) {
    if (!config?.apiKey || !origin.startsWith('https://') || new URL(config.serverUrl).origin !== origin) return null;
    const sessions = cookies.filter(c=>c.httpOnly && c.value && /[-_]session$/i.test(c.name)
        && c.expirationDate * 1000 > now);
    if (sessions.length !== 1) return null;
    const c = sessions[0];
    return digest(JSON.stringify([config.companyId,config.deviceUid,config.serverUrl,config.apiKey,
        origin,c.name,c.domain,c.path,c.value]));
}

function valid(data, context, now) {
    const {config, origin, cookies} = context;
    if (!data || !data.binding || data.binding !== binding(config,origin,cookies,now) ||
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
        ['company_id','branch_id','user_id'].every(k=>/^[1-9]\d*$/.test(scope[k]) &&
            String(scope[k]) === String(scope.lease.scope[k]) && String(scope[k]) === String(page[k]));
}

function seal(storage, context, trusted, heartbeat, page, now=Date.now()) {
    try {
        if (!storage.isEncryptionAvailable() || storage.getSelectedStorageBackend?.() === 'basic_text') return null;
        const {company_id,branch_id,user_id,device_uid,configCompanyId,lease}=trusted;
        const data={scope:{company_id,branch_id,user_id,device_uid,configCompanyId,lease},heartbeat,page,
            binding:binding(context.config,context.origin,context.cookies,now)};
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
module.exports={digest,seal,restore};
