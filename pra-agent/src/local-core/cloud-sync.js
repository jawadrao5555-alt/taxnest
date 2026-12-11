'use strict';

const DURABLY_RECEIVED = new Set([
    'accepted', 'projected', 'rejected', 'retryable', 'pending-domain', 'blocked-dependency', 'reconciliation-required',
]);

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
        let events = this.store.pending(this.batchSize, undefined, this.afterId);
        if (!events.length && this.afterId !== null) {
            // Start a new traversal only in a separate request: wrapping
            // within a batch would reorder a signed lease on the wire.
            this.afterId = null;
            events = this.store.pending(this.batchSize);
        }
        if (!events.length) return (this.lastResult = { ok: true, sent: 0, pending: 0 });
        try {
            this.store.noteAttempt(events.map((e) => e.id));
            const submittedIds = new Set(events.map((e) => e.id));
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
            // A failed application receipt can still echo submitted IDs. It
            // does not prove the inbox committed the batch, so keep the same
            // durable range for an exact retry after the lease is repaired.
            if (response && response.ok === false) throw new Error('cloud_batch_rejected');
            // A server response is untrusted input. Never allow an ACK for an
            // event that was not in this exact flight to mutate the outbox.
            // Protocol IDs are strings. Coercing a number or a one-element
            // array can falsely retire a queued sale or advance its lease.
            const acknowledged = response && Array.isArray(response.acknowledged_ids)
                ? Array.from(new Set(response.acknowledged_ids
                    .filter((id) => submittedIds.has(id))))
                : [];
            const acknowledgedSet = new Set(acknowledged);
            const mappings = Object.create(null);
            if (response && Array.isArray(response.results)) {
                for (const result of response.results) {
                    if (!result || !submittedIds.has(result.event_id)) continue;
                    if (Object.hasOwn(mappings, result.event_id)) throw new Error('ambiguous_cloud_response');
                    mappings[result.event_id] = result;
                }
            }
            const rejected = response && Array.isArray(response.rejected) ? response.rejected : [];
            const terminal = Object.create(null);
            for (const rejection of rejected) {
                if (rejection && rejection.error === 'projection_rejected' && submittedIds.has(rejection.event_id)) {
                    const result = mappings[rejection.event_id];
                    // The API includes terminal rejections in both results and rejected.
                    if (Object.hasOwn(terminal, rejection.event_id) || acknowledgedSet.has(rejection.event_id) ||
                        (result && result.status !== 'rejected')) throw new Error('ambiguous_cloud_response');
                    terminal[rejection.event_id] = rejection;
                }
            }
            // Validate the complete untrusted receipt before mutating durable
            // state. A partial mutation could otherwise retire a sale that the
            // same response also rejects, or let a duplicate result decide
            // whether a later signed lease range may be selected.
            this.store.markSent(acknowledged, mappings);
            this.store.markRejected(Object.keys(terminal), terminal);
            // The server persists and validates the whole inbox batch before
            // reporting projection results. A pending review may be passed
            // only when every event in this request is known to have reached
            // that inbox. A lost/partial response must retry this same range
            // before any later signed sequences are selected.
            if (response && response.ok === true && events.every(({ id }) =>
                acknowledgedSet.has(id) || Object.hasOwn(terminal, id) ||
                    DURABLY_RECEIVED.has(mappings[id]?.status))) {
                this.afterId = events[events.length - 1].id;
            }
            return (this.lastResult = { ok: true, sent: acknowledged.length,
                rejected,
                pending: this.store.status().pending_count });
        } catch (e) {
            return (this.lastResult = { ok: false, error: (e && e.message) || 'cloud_sync_failed', pending: this.store.status().pending_count });
        }
    }

    status() { return { in_flight: !!this.inFlight, last_result: this.lastResult }; }
}

module.exports = { CloudSyncClient };
