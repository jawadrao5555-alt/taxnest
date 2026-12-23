'use strict';

// Shared by the primary Desktop IPC boundary and the restored session check.
// A cached web page alone is never an authorization.
function counterAdmission(scope, lease, snapshot, request, now = Date.now()) {
    const blocked = {selected:true, ready:false};
    if (!scope || !lease || !snapshot?.bootstrap || !request) return blocked;
    if (scope.branch_id === '0' && lease.head_office !== true) return blocked;
    const expires = Date.parse(lease.expires_at);
    if (!Number.isFinite(expires) || expires <= now || expires > now + 12 * 3600000) return blocked;
    const keys = ['company_id','branch_id','user_id','device_id'];
    const matches = (value, key) => !!scope[key] && String(value?.[key] || '') === String(scope[key]);
    if (!keys.every(key=>matches(lease.scope,key)) ||
        !keys.slice(0,3).every(key=>matches(request,key)) ||
        !['company_id','branch_id'].every(key=>matches(snapshot.scope,key))) return blocked;
    const settings = snapshot.settings;
    const identity = settings?.session_identity;
    if (!matches(identity,'user_id') || !['pos_admin','pos_cashier','company_admin','pos_manager'].includes(identity.role)
        || !settings.permission_version || !Array.isArray(settings.allowed_actions)
        || !Array.isArray(lease.allowed_actions) || !snapshot.catalog
        || !['both',request.pra_reporting_enabled ? 'pra' : 'local'].includes(settings.billing_scope)
        || typeof settings.pra_reporting_enabled !== 'boolean'
        || settings.pra_reporting_enabled !== request.pra_reporting_enabled) return blocked;
    const action = request.action;
    if (!['order.hold','order.settle'].includes(action) ||
        !settings.allowed_actions.includes(action) || !lease.allowed_actions.includes(action)) return blocked;
    if (request.business_date && snapshot.cash_days?.[request.business_date]?.closed) return blocked;
    return {selected:true, ready:true};
}
module.exports = {counterAdmission};
