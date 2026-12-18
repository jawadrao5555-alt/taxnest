'use strict';

const DURABLY_RECEIVED = new Set([
    'accepted', 'projected', 'rejected', 'retryable', 'pending-domain', 'blocked-dependency', 'reconciliation-required',
]);

// AgentCoreController returns one projection result per submitted event.
// Validate all supplied evidence before writing any terminal state. A
// missing result without a corresponding claim is still unconfirmed.
function validateConfirmation(reply, ids) {
    const invalid = () => { throw new Error('invalid_cloud_confirmation'); };
    if (!reply || reply.ok !== true || reply.error != null ||
        !Array.isArray(reply.results) || !reply.results.length || reply.results.length > ids.size ||
        (reply.received_count !== ids.size && reply.received_count !== reply.results.length) ||
        !Number.isInteger(reply.stored_count) || reply.stored_count < 0 ||
        !Number.isInteger(reply.duplicate_count) || reply.duplicate_count < 0 ||
        reply.stored_count + reply.duplicate_count !== reply.received_count ||
        !Array.isArray(reply.acknowledged_ids) || !Array.isArray(reply.rejected)) invalid();

    const ack = new Set(reply.acknowledged_ids);
    if (ack.size !== reply.acknowledged_ids.length) invalid();
    for (const id of ack) if (!ids.has(id)) invalid();

    const terminal = new Map();
    for (const row of reply.rejected) {
        if (!row || !ids.has(row.event_id) || terminal.has(row.event_id) ||
            row.error !== 'projection_rejected') invalid();
        terminal.set(row.event_id, row);
    }
    const mappings = new Map();
    for (const row of reply.results) {
        if (!row || !ids.has(row.event_id) || mappings.has(row.event_id) ||
            !DURABLY_RECEIVED.has(row.status)) invalid();
        const success = row.status === 'accepted' || row.status === 'projected';
        if (ack.has(row.event_id) !== success ||
            terminal.has(row.event_id) !== (row.status === 'rejected')) invalid();
        mappings.set(row.event_id, row);
    }
    for (const id of ack) if (!mappings.has(id)) invalid();
    for (const id of terminal.keys()) if (!mappings.has(id)) invalid();
    return { complete: mappings.size === ids.size,
        mappings: Object.fromEntries(mappings), terminal: Object.fromEntries(terminal) };
}

// One in-process flight even when timer, network-resume and manual callers
// request a drain together. fetch is injected so this remains plain Node.
class CloudSyncClient {
    constructor(options) {
        const opts = options || {};
        if (!opts.store) throw new Error('store is required');
        if (typeof opts.request !== 'function') throw new Error('request is required');
        this.store = opts.store;
        this.request = opts.request;
        this.batchSize = Number.isInteger(opts.batchSize) ? opts.batchSize : 100;
        this.deviceUid = String(opts.deviceUid || '');
        if (!this.deviceUid) throw new Error('deviceUid is required');
        this.inFlight = null;
        this.lastResult = null;
        this.afterId = null;
    }

    sync() {
        if (this.inFlight) return this.inFlight;
        this.inFlight = this._sync().finally(() => { this.inFlight = null; });
        return this.inFlight;
    }

    async _sync() {
        if (this.store.status().read_only) return (this.lastResult = { ok: false, error: 'store_read_only' });
        try {
            const events = this.store.beginSyncBatch(this.batchSize, this.afterId);
            if (!events.length) return (this.lastResult = { ok: true, sent: 0, pending: 0 });
            const ids = events.map(e => e.id);
            this.store.noteAttempt(ids);
            const response = await this.request({
                version: 1,
                device_uid: this.deviceUid,
                events: events.map((e) => ({
                    event_id: e.id,
                    event_type: e.type,
                    occurred_at: new Date(e.at_ms).toISOString(),
                    idempotency_key: e.idempotency_key,
                    ...(e.scope_lease_id ? { scope_lease_id: e.scope_lease_id, scope_lease: e.scope_lease } : {}),
                    ...(e.lease_chain ? { lease_chain: e.lease_chain } : {}),
                    scope: e.scope,
                    payload: e.payload,
                })),
            });
            const { complete, mappings, terminal } = validateConfirmation(response, new Set(ids));
            this.store.markSent(response.acknowledged_ids, mappings);
            this.store.markRejected(Object.keys(terminal), terminal);
            // Review rows stay queued. Only a fully persisted flight may
            // advance beyond them to avoid starving later signed events.
            if (complete) {
                this.store.finishSyncBatch();
                this.afterId = ids[ids.length - 1];
            }
            return (this.lastResult = { ok: complete,
                ...(!complete ? { error: 'partial_cloud_confirmation' } : {}),
                sent: response.acknowledged_ids.length,
                rejected: response.rejected,
                pending: this.store.status().pending_count });
        } catch (e) {
            return (this.lastResult = { ok: false, error: (e && e.message) || 'cloud_sync_failed', pending: this.store.status().pending_count });
        }
    }

    status() { return { in_flight: !!this.inFlight, last_result: this.lastResult }; }
}

module.exports = { CloudSyncClient };