'use strict';

// The renderer selects the cart row. Authority, journal and origin belong to the main process.
module.exports = async function reserveOfferStock(event, row, runtime) {
    try {
        if (runtime.client || !runtime.domain || !runtime.lease || !row?.csrf ||
            !event.senderFrame || event.senderFrame !== event.sender.mainFrame) return false;
        // The renderer cannot turn a missing outlet into a head-office grant.
        const branch=runtime.scope?.branch_id;
        if (typeof branch!=='string' || !/^(0|[1-9]\d*)$/.test(branch) ||
            (branch==='0') !== (runtime.lease.head_office===true) ||
            !['company_id','branch_id','user_id','device_id'].every(key=>
                runtime.scope[key] && String(runtime.scope[key])===runtime.lease.scope?.[key])) return false;
        const origin = new URL(runtime.serverUrl).origin;
        if (!origin.startsWith('https://') || new URL(event.sender.getURL()).origin !== origin) return false;
        // Unsynced kitchen consumption is invisible to the server. Never let a
        // later allocation draw on the units still on this journal.
        const state = runtime.domain.snapshot();
        const delegation = {};
        if (Object.hasOwn(row,'delegate_lease_id')) {
            const target = row.delegate_lease_id;
            if (typeof target !== 'string' || !/^[1-9][0-9]{0,17}$/.test(target) ||
                !Array.isArray(state.catalog?.offer_delegates)) return false;
            const matches = state.catalog.offer_delegates.filter(d => d.lease_id === target);
            const delegate = matches[0];
            if (matches.length !== 1 || !delegate.client || delegate.client === runtime.scope.device_id ||
                !delegate.user_id || String(delegate.user_id) === runtime.scope.user_id ||
                typeof delegate.drawer !== 'string' || !/^(?:[1-9][0-9]*)?$/.test(delegate.drawer)) return false;
            delegation.delegate_lease_id = target;
        }
        const status = runtime.domain.eventStore.status();
        if (status.pending_count || status.rejected_count || status.corruption || status.read_only ||
            status.storage_full || Object.values(state.orders).some(order =>
                !['cancelled','settled'].includes(order.status) && order.reserved_consumptions?.some(part =>
                    String(part.stock_id).startsWith('ingredient-') || String(part.stock_id) === String(row.product_id)))) return false;
        const {lease_id, token} = runtime.lease;
        const {counter_journal} = runtime.domain.counterJournalRequest(runtime.scope, lease_id);
        if (!counter_journal || !token) return false;
        const {product_id, price, units, version, percent} = row;
        const response = await event.sender.session.fetch(origin + '/pos/desktop/counter-offer-stock', {
            method:'POST', redirect:'error', headers:{Accept:'application/json','Content-Type':'application/json',
                'X-CSRF-TOKEN':row.csrf},
            body:JSON.stringify({lease_id,lease_token:token,journal:counter_journal,...delegation,product_id,price,units,version,percent}),
        });
        return response.ok && (await response.json()).success === true;
    } catch (_) { return false; }
};
