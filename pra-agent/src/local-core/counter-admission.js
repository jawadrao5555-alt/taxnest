'use strict';

// Use the authenticated shop window, not the renderer clock or calendar date.
// Older journals have no bounds until their first compatible snapshot.
function tradingWindowOpen(fence, now) {
    if (!fence || (fence.opens_ms === undefined && fence.cutoff_ms === undefined)) return true;
    return Number.isSafeInteger(fence.opens_ms) && Number.isSafeInteger(fence.cutoff_ms) &&
        fence.opens_ms <= now && now < fence.cutoff_ms;
}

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
    const fence = settings?.counter_fence;
    if (fence && (fence.closed || !fence.requests || fence.requests[fence.day] ||
        (request.business_date && fence.day !== request.business_date) || !tradingWindowOpen(fence, now))) return blocked;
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
// Never surface the journal, names, event IDs, credentials or another outlet's counts.
function counterSummary(scope, lease, snapshot, request, store, now = Date.now()) {
    const admission = counterAdmission(scope, lease, snapshot, request, now);
    if (!admission.ready) return admission;
    if (store.readOnly || store.storageFull) return {selected:true,ready:false};
    const summary = { pending:0, rejected:0, uncertain:0, failed:0, queued:0,
        expires:Date.parse(lease.expires_at) };
    for (const [id, row] of store.outbox) {
        if (!['queued','rejected'].includes(row.state)) continue;
        const event = store.events.get(id);
        if (!event || !['company_id','branch_id'].every(k=>String(event.scope?.[k])===String(scope[k]))) continue;
        summary[row.state === 'queued' ? 'pending' : 'rejected']++;
    }
    // Reconcile against originals, including an ACK lost on either side of
    // restart. Only the original cashier on this enrolled counter sees refs.
    summary.recent = [];
    // Bridge only an acknowledged original into an authenticated held-list
    // refresh. A cached cloud row alone never transfers write authority.
    const transferred=[];
    for (const [id,event] of store.events) {
        if (event.type!=='order.held' || !['company_id','branch_id','device_id','user_id']
            .every(k=>String(event.scope?.[k])===String(scope[k]))) continue;
        const row=store.outbox.get(id), ack=row?.sync_result, key=event.payload?.aggregate_id;
        if (!key || row?.state!=='sent' || ack?.status!=='projected' || ack.event_id!==id ||
            ack.order_aggregate_id!==key || !Number.isSafeInteger(ack.order_id) || ack.order_id<1 ||
            snapshot.orders?.[key] || snapshot.sales?.[key]) continue;
        const held=snapshot.orders?.[String(ack.order_id)];
        if (held?.source==='agent_core' && String(held.company_id)===String(scope.company_id) &&
            String(held.created_by)===String(scope.user_id) && ['held','preparing','ready'].includes(held.status)) {
            transferred.push({id:ack.order_id,local:key});
        }
    }
    if (transferred.length) summary.transferred=transferred;
    for (const [id, event] of store.events) {
        if (!['sale.created','order.settled'].includes(event.type) ||
            !['company_id','branch_id','device_id','user_id'].every(k=>String(event.scope?.[k])===String(scope[k]))) continue;
        const sale = event.type === 'sale.created' ? event.payload.sale : event.payload.data?.sale_snapshot;
        if (sale?.payment_method !== 'cash' || typeof sale.counter_reporting !== 'boolean') continue;
        const ref = event.payload.receipt?.local_bill_number || sale.order_ref?.order_number || sale.order_id;
        const state = store.outbox.get(id)?.state;
        if (!ref || !Number.isFinite(sale.totals?.total_amount)) continue;
        summary.recent.unshift({ref:String(ref).slice(0,64), amount:sale.totals.total_amount, at:event.at_ms,
            sync:state === 'sent' ? 'acknowledged' : state === 'queued' ? 'pending' : 'check original'});
        if (summary.recent.length > 5) summary.recent.pop();
    }
    for (const job of Object.values(snapshot.print_queue || {})) {
        if (!job.local_only || job.kind !== 'kot') continue;
        if (job.parent_rejected) summary.rejectedKitchen=(summary.rejectedKitchen||0)+1;
        if (job.status === 'claimed' && job.print_phase === 'transport_started') summary.uncertain++;
        else if (job.parent_rejected) continue;
        else if (job.status === 'queued') summary[job.last_error ? 'failed' : 'queued']++;
    }
    if (lease.allowed_actions.includes('cash.close') && snapshot.settings.allowed_actions.includes('cash.close')) {
        const orders=Object.values(snapshot.orders || {});
        summary.closeReview={
            open:orders.filter(o=>['open','held','preparing','ready'].includes(o.status)).length,
            conflicts:orders.filter(o=>o.reconciliation_required).length,
            unresolved:summary.pending+summary.rejected,
        };
    }
    return {...admission, summary};
}
// The snapshot records the next scheduled start even when no offer was
// active at sync. Only a refreshed catalog may remove an expired block.
function offerBlocks(starts, now) {
    return (starts || []).filter(row => !Number.isSafeInteger(row.at_ms) || now >= row.at_ms)
        .map(row => String(row.product_id));
}
module.exports = {offerBlocks, counterAdmission, counterSummary, tradingWindowOpen};
