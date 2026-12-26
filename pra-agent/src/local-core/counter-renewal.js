'use strict';

const {createHmac} = require('crypto');

// Called only after a verified inbound snapshot. Never block a local command,
// outbox upload or printer on the web session. The server owns every deadline.
async function renewCounter({current, runtime, origin, stillCurrent, invalidate, capture, now = Date.now}) {
    const old = current?.lease;
    const deadline = Date.parse(old?.expires_at);
    const remaining = deadline - now();
    const binding = current?.sessionBinding;
    if (!(remaining > 0 && remaining <= 3600000) || !binding?.key || !old.lease_id ||
        !origin.startsWith('https://') || runtime.renewing || !stillCurrent()) return false;
    runtime.renewing = true;
    try {
        const id = String(old.lease_id);
        const response = await current.webContents.session.fetch(origin + '/pos/desktop/local-core-scope', {
            credentials:'include', redirect:'error', cache:'no-store', signal:AbortSignal.timeout(15000),
            headers:{Accept:'application/json', 'X-NestPOS-Device-Uid':current.device_uid,
                'X-NestPOS-Counter-Resume':'1', 'X-NestPOS-Head-Office':'1', 'X-NestPOS-Renew':id,
                'X-NestPOS-Renew-Proof':createHmac('sha256',binding.key).update('renew:'+id).digest('hex')},
        });
        if (!stillCurrent() || current.lease !== old) return false;
        if ([401,403,419,422].includes(response.status)) { invalidate(); return false; }
        if (!response.ok || response.redirected) return false;
        const data = await response.json();
        if (!stillCurrent() || current.lease !== old || now() >= deadline) return false;
        const next = data?.lease;
        const expires = Date.parse(next?.expires_at);
        if (data?.renewed_from !== id || !data.success || !next?.chain?.signing_secret ||
            !next.token || !Number.isSafeInteger(next.lease_id) || next.lease_id <= old.lease_id ||
            !(expires > deadline && expires <= now() + 12*3600000)) return false;
        if (data.desktop_resume?.key !== binding.key || data.desktop_resume?.name !== binding.name ||
            next.head_office !== old.head_office || next.scope?.device_id !== current.device_uid ||
            !['company_id','branch_id','user_id'].every(k=>next.scope[k] === current[k] && data[k] === current[k]) ||
            !Array.isArray(next.allowed_actions) || !next.allowed_actions.includes('order.settle')) {
            invalidate();
            return false;
        }
        // Actor rotation retains Waiter sessions and the shared event store.
        // Prior signed events keep their original chain, scope and IDs.
        runtime.domain.registerActorSession({
            lease_id: next.lease_id, token: next.token, signing_secret: next.chain.signing_secret,
            next_sequence: next.chain.next_sequence, prev_hash: next.chain.prev_hash,
            allowed_actions: next.allowed_actions, expires_at_ms: expires,
            owner:true, head_office:next.head_office===true, scope:next.scope, allow_rotation:true,
        });
        current.lease = next;
        capture();
        return true;
    } catch (_) { return false; }
    finally { runtime.renewing = false; }
}
module.exports = {renewCounter};
