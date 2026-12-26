'use strict';

// The operational state and its immutable event stream share one authenticated,
// atomically-replaced file. Thus no observable state can contain a projection
// without its event (or a high-water mark without both).
const crypto = require('crypto');
const held = require('./held-offers');
const fs = require('fs');
const path = require('path');
const { validateCommand, validateDomainEvent, EVENT_SCHEMA_VERSION, EVENT_SCHEMAS } = require('./schemas');
const { validateEvent } = require('./protocol');
const { EventStore } = require('./event-store');
const { validateAuthority, signWireEvent } = require('./lease-chain');

const MAGIC = Buffer.from('PRADOM1');
const FILE = 'domain-state.bin';
// Local-only kitchen slips queued by order.hold (see KOT block in _project).
const KOT_JOB_PREFIX = 'kot:';
const KOT_RETRY_BACKOFF_MS = [5000, 15000, 30000, 60000, 120000];
const PRINT_PROCESS_ID = crypto.randomBytes(16).toString('hex');
const TXN_FILE = 'domain-transaction.bin';
const MAX_BYTES = 128 * 1024 * 1024;

function clone(value) { return JSON.parse(JSON.stringify(value)); }
function commandDigest(command) {
    // at_ms is injected by trusted Main on every IPC attempt. It is deliberately
    // excluded so a byte-identical browser command ID/payload remains idempotent
    // across process restarts instead of conflicting solely because wall time moved.
    const semantic = Object.assign({}, command);
    delete semantic.at_ms;
    return crypto.createHash('sha256').update(JSON.stringify(semantic)).digest('hex');
}
function fail(code, message) { const e = new Error(message); e.code = code; throw e; }
// The current issuer signs immediate cash lots only. Neither a receipt quote
// nor a renderer-supplied policy can authorize a held price or a replacement.
function unissuedHeldTerms(row) {
    return ['promotion_quote','promotion_snapshot','counter_offer','cash_offer','cash_proof',
        'held_offer_policy','replacement_product_id','replacement_line','replacement_ticket','substitution']
        .some(field => row?.[field] != null);
}
function unsupportedHeldTerms(row) {
    return unissuedHeldTerms(row) || unissuedHeldTerms(row?.totals) ||
        [row?.lines,row?.items].some(lines=>Array.isArray(lines) && lines.some(unissuedHeldTerms));
}
function cents(value, name) {
    if (!Number.isInteger(value) || value < 0 || value > 99999999999) fail('invalid_money', name + ' must be non-negative integer cents');
    return value;
}
function quantity(value, name) {
    if (!Number.isFinite(value) || value <= 0 || value > 1000000000) fail('invalid_quantity', name + ' is invalid');
    return value;
}
function emptyState(scope, authority) {
    const rootScope = { company_id: scope.company_id, branch_id: scope.branch_id };
    return {
        v: 1, scope: rootScope, sequence: 0, revisions: {}, command_results: {}, events: [],
        catalog: null, orders: {}, sales: {}, tables: {}, stock: {}, recipes: {}, customers: {},
        cash_days: {}, staff_sessions: {}, print_queue: {}, identities: {}, settings: {},
        bootstrap: null, actors: {},
    };
}
function sameAuthority(a, b) {
    return String(a.company_id) === String(b.company_id) && String(a.branch_id) === String(b.branch_id);
}
function actorKey(scope) { return String(scope.device_id) + ':' + String(scope.user_id); }
function writeAll(fd, bytes) {
    let offset = 0;
    while (offset < bytes.length) {
        const written = fs.writeSync(fd, bytes, offset, bytes.length - offset);
        if (!written) throw new Error('short state write');
        offset += written;
    }
}

class LocalCoreDomain {
    constructor(options) {
        const opts = options || {};
        if (!Buffer.isBuffer(opts.encryptionKey) || opts.encryptionKey.length !== 32) {
            throw new Error('encryptionKey must be an explicit 32-byte Buffer');
        }
        this.key = Buffer.from(opts.encryptionKey);
        this.keyId = String(opts.encryptionKeyId || crypto.createHash('sha256').update(this.key).digest('hex').slice(0, 16));
        this.dir = opts.dataDir || path.join(process.cwd(), 'local-core');
        this.file = path.join(this.dir, FILE);
        this.transactionFile = path.join(this.dir, TXN_FILE);
        this.lockFile = path.join(this.dir, '.domain.lock');
        this.scope = opts.authorityScope ? clone(opts.authorityScope) : null;
        this.fault = typeof opts.fault === 'function' ? opts.fault : null;
        this.isTrustedOwner = typeof opts.isTrustedOwner === 'function' ? opts.isTrustedOwner : () => false;
        // The session snapshot prevents a command from gaining permissions it
        // did not have at shift start; the injected current-authority check
        // makes revocation effective immediately when available.
        this.permissionProvider = typeof opts.permissionProvider === 'function' ? opts.permissionProvider : null;
        this.allowAuthorityRotation = opts.allowAuthorityRotation === true;
        this.now = typeof opts.now === 'function' ? opts.now : Date.now;
        this.printProcessId = opts.printProcessId || PRINT_PROCESS_ID;
        const explicitRoot = opts.rootIdentity || opts.eventIdPrefix;
        this.eventIdPrefix = typeof explicitRoot === 'string' &&
            /^[a-z0-9-]{1,48}$/.test(explicitRoot) ? explicitRoot :
            'core-' + crypto.createHash('sha256').update([
                this.scope && this.scope.company_id, this.scope && this.scope.branch_id, this.keyId,
            ].join('|')).digest('hex').slice(0, 24);
        this.authorities = new Map();
        const suppliedAuthority = opts.authority || opts.scopeLease;
        this.authority = suppliedAuthority ? validateAuthority({
            lease_id: suppliedAuthority.lease_id || suppliedAuthority.id,
            signing_secret: suppliedAuthority.signing_secret,
            next_sequence: suppliedAuthority.next_sequence || (suppliedAuthority.chain && suppliedAuthority.chain.next_sequence),
            prev_hash: suppliedAuthority.prev_hash || (suppliedAuthority.chain && suppliedAuthority.chain.prev_hash),
            allowed_actions: suppliedAuthority.allowed_actions || suppliedAuthority.permissions,
            expires_at_ms: Number.isInteger(suppliedAuthority.expires_at_ms)
                ? suppliedAuthority.expires_at_ms
                : (typeof suppliedAuthority.expires_at === 'string' && Number.isFinite(Date.parse(suppliedAuthority.expires_at))
                    ? Date.parse(suppliedAuthority.expires_at) : undefined),
            scope: suppliedAuthority.scope,
            token: suppliedAuthority.token,
            head_office: suppliedAuthority.head_office === true,
            owner: suppliedAuthority.owner === true,
            staff_session_id: suppliedAuthority.staff_session_id,
            role: suppliedAuthority.role || null,
            permissions: suppliedAuthority.permissions || suppliedAuthority.allowed_actions,
        }, this.scope) : null;
        if (this.authority) this.authorities.set(actorKey(this.authority.scope), this.authority);
        this.eventStore = opts.eventStore || new EventStore({
            dataDir: this.dir, encryptionKey: this.key, encryptionKeyId: this.keyId,
            authorityScope: null,
        });
        if (!this.eventStore || typeof this.eventStore.append !== 'function') throw new Error('EventStore is required');
        // Domain is the company/branch authority; EventStore's older
        // single-device gate would incorrectly create a waiter-specific store.
        this.eventStore.authorityScope = null;
        fs.mkdirSync(this.dir, { recursive: true, mode: 0o700 });
        this.state = this._read();
        // A first command can be interrupted after the authenticated marker
        // exists but before the inaugural state file is installed.
        if (!this.state && !this.scope) {
            const pending = this._readEncrypted(this.transactionFile);
            if (pending && pending.state && pending.state.scope) this.scope = clone(pending.state.scope);
        }
        if (!this.state) {
            if (!this.scope) throw new Error('authorityScope is required for a new domain store');
            this.state = emptyState(this.scope, this.authority);
        } else if (this.scope && !sameAuthority(this.state.scope, this.scope)) {
            fail('scope_mismatch', 'domain store authority scope does not match');
        } else {
            this.scope = clone(this.state.scope);
        }
        this.state.actors = this.state.actors || {};
        this.state.sales = this.state.sales || {};
        if (!this.state.root_identity) {
            const priorId = this.state.events[0] && this.state.events[0].id;
            const priorRoot = typeof priorId === 'string' ? priorId.match(/^([a-z0-9-]{1,48})-\d{12}$/) : null;
            this.state.root_identity = priorRoot ? priorRoot[1] : this.eventIdPrefix;
        }
        this.eventIdPrefix = this.state.root_identity;
        if (this.authority && this.state.lease_chain &&
            this.state.lease_chain.lease_id === this.authority.lease_id &&
            !this.state.actors[actorKey(this.authority.scope)]) {
            this.authority.next_sequence = this.state.lease_chain.next_sequence;
            this.authority.prev_hash = this.state.lease_chain.prev_hash;
        }
        if (this.authority) this._installActorInMemory(this.state, this.authority, this.allowAuthorityRotation);
        this._recoverTransaction();
    }

    _encode(state) {
        const plaintext = Buffer.from(JSON.stringify(state));
        if (plaintext.length > MAX_BYTES) fail('storage_full', 'domain state exceeds size limit');
        const nonce = crypto.randomBytes(12);
        const id = Buffer.from(this.keyId);
        if (!id.length || id.length > 64) throw new Error('invalid encryption key id');
        const header = Buffer.concat([MAGIC, Buffer.from([1, id.length]), id, nonce]);
        const cipher = crypto.createCipheriv('aes-256-gcm', this.key, nonce);
        cipher.setAAD(header);
        return Buffer.concat([header, cipher.update(plaintext), cipher.final(), cipher.getAuthTag()]);
    }

    _read() {
        if (!fs.existsSync(this.file)) return null;
        const all = fs.readFileSync(this.file);
        // Backups represent an absent optional state file as a zero-length
        // entry. It is equivalent to absence, never to an unauthenticated state.
        if (!all.length) return null;
        if (all.length < MAGIC.length + 2 + 12 + 16 || !all.subarray(0, MAGIC.length).equals(MAGIC)) {
            fail('state_corrupt', 'invalid encrypted domain state');
        }
        const idLength = all[MAGIC.length + 1];
        const headerLength = MAGIC.length + 2 + idLength + 12;
        if (!idLength || idLength > 64 || all.length < headerLength + 16) fail('state_corrupt', 'invalid domain state header');
        if (all.subarray(MAGIC.length + 2, MAGIC.length + 2 + idLength).toString() !== this.keyId) {
            fail('state_key_mismatch', 'domain state encryption key does not match');
        }
        try {
            const decipher = crypto.createDecipheriv('aes-256-gcm', this.key, all.subarray(headerLength - 12, headerLength));
            decipher.setAAD(all.subarray(0, headerLength));
            decipher.setAuthTag(all.subarray(all.length - 16));
            const value = JSON.parse(Buffer.concat([
                decipher.update(all.subarray(headerLength, all.length - 16)), decipher.final(),
            ]).toString());
            this._validateState(value);
            return value;
        } catch (e) {
            if (e.code) throw e;
            fail('state_corrupt', 'domain state authentication failed');
        }
    }

    _readEncrypted(file) {
        if (!fs.existsSync(file)) return null;
        const all = fs.readFileSync(file);
        if (!all.length) return null;
        if (all.length < MAGIC.length + 2 + 12 + 16 || !all.subarray(0, MAGIC.length).equals(MAGIC)) fail('state_corrupt', 'invalid encrypted domain transaction');
        const idLength = all[MAGIC.length + 1];
        const headerLength = MAGIC.length + 2 + idLength + 12;
        if (!idLength || idLength > 64 || all.length < headerLength + 16 ||
            all.subarray(MAGIC.length + 2, MAGIC.length + 2 + idLength).toString() !== this.keyId) fail('state_corrupt', 'invalid domain transaction header');
        try {
            const decipher = crypto.createDecipheriv('aes-256-gcm', this.key, all.subarray(headerLength - 12, headerLength));
            decipher.setAAD(all.subarray(0, headerLength)); decipher.setAuthTag(all.subarray(all.length - 16));
            return JSON.parse(Buffer.concat([decipher.update(all.subarray(headerLength, all.length - 16)), decipher.final()]).toString());
        } catch (e) { fail('state_corrupt', 'domain transaction authentication failed'); }
    }

    _writeEncrypted(file, value) {
        const temp = file + '.tmp-' + process.pid + '-' + crypto.randomBytes(4).toString('hex');
        let fd;
        try {
            fd = fs.openSync(temp, 'wx', 0o600); writeAll(fd, this._encode(value)); fs.fsyncSync(fd);
            fs.closeSync(fd); fd = undefined; fs.renameSync(temp, file);
            try { const d = fs.openSync(this.dir, 'r'); fs.fsyncSync(d); fs.closeSync(d); } catch (e) {}
        } finally { if (fd !== undefined) try { fs.closeSync(fd); } catch (e) {} try { fs.unlinkSync(temp); } catch (e) {} }
    }

    // Both cashier windows write immediate sales to the same encrypted
    // EventStore, outside execute(). Commit its fence with the generation.
    _saleFence(state) {
        const fence = state.settings?.counter_fence;
        if (!fence) return undefined;
        return { company: String(state.scope.company_id), branch: String(state.scope.branch_id),
            day: fence.day, journal:fence.journal, opens_ms: fence.opens_ms, cutoff_ms: fence.cutoff_ms, blocked: !!(fence.closed || fence.requests[fence.day]),
            // Both cashiers share the authenticated catalog, even if a
            // suspended renderer hasn't refreshed its own menu yet.
            heldUnits: held.reservations(state.events),
            offerStarts: state.catalog?.offer_starts || [],
            cashOffers: (state.catalog?.counter_offers || []).filter(q=>q.cash_proof),
            offerProducts: [...(state.catalog?.counter_offers || []), ...(state.catalog?.delegated_offers || [])]
                .map(q => String(q.product_id)) };
    }

    _recoverTransaction() {
        const transaction = this._readEncrypted(this.transactionFile);
        if (!transaction) return;
        if (!transaction || ![1, 2].includes(transaction.v) || !transaction.state ||
            (transaction.v === 1 && !transaction.event)) fail('state_corrupt', 'domain transaction is invalid');
        this._validateState(transaction.state);
        if (transaction.event) {
            validateEvent(transaction.event);
            this.eventStore.append(transaction.event); // append is idempotent after an interrupted append.
        }
        this.eventStore.setGeneration(transaction.state.generation || 0, this._saleFence(transaction.state));
        this._persist(transaction.state);
        fs.unlinkSync(this.transactionFile);
        this.state = transaction.state;
    }

    _validateState(value) {
        if (!value || value.v !== 1 || !Number.isInteger(value.sequence) || !Array.isArray(value.events) ||
            value.events.length !== value.sequence || !value.revisions || !value.command_results ||
            (value.generation != null && (!Number.isInteger(value.generation) || value.generation < 0)) ||
            (value.root_identity != null && !/^[a-z0-9-]{1,48}$/.test(value.root_identity))) {
            fail('state_corrupt', 'domain state structure is invalid');
        }
        value.events.forEach(validateDomainEvent);
        for (let i = 0; i < value.events.length; i++) {
            if (value.events[i].sequence !== i + 1) fail('state_corrupt', 'domain event sequence is not contiguous');
        }
        for (const actor of Object.values(value.actors || {})) {
            if (!actor || !actor.scope || !sameAuthority(actor.scope, value.scope) || !actor.chain ||
                !Number.isInteger(actor.chain.lease_id) || !Number.isInteger(actor.chain.next_sequence) ||
                actor.chain.next_sequence < 1 || !/^[a-f0-9]{64}$/.test(actor.chain.prev_hash)) {
                fail('state_corrupt', 'domain actor session is invalid');
            }
        }
    }

    _persist(next) {
        const temp = this.file + '.tmp-' + process.pid + '-' + crypto.randomBytes(4).toString('hex');
        let fd;
        try {
            fd = fs.openSync(temp, 'wx', 0o600);
            writeAll(fd, this._encode(next));
            fs.fsyncSync(fd); fs.closeSync(fd); fd = undefined;
            if (this.fault) this.fault('before_commit');
            fs.renameSync(temp, this.file);
            try { const d = fs.openSync(this.dir, 'r'); fs.fsyncSync(d); fs.closeSync(d); } catch (e) {}
        } finally {
            if (fd !== undefined) try { fs.closeSync(fd); } catch (e) {}
            try { fs.unlinkSync(temp); } catch (e) {}
        }
    }

    _locked(fn) {
        return this.eventStore.withSnapshotBarrier(() => this._domainLocked(fn));
    }

    _domainLocked(fn) {
        let fd;
        try {
            fd = fs.openSync(this.lockFile, 'wx', 0o600);
        } catch (e) {
            if (e.code === 'EEXIST') fail('concurrent_mutation', 'another domain mutation is in progress');
            throw e;
        }
        try {
            // Reload under the process lock so two engine instances cannot both win.
            const disk = this._read();
            if (disk) this.state = disk;
            return fn();
        } finally {
            if (fd !== undefined) fs.closeSync(fd);
            try { fs.unlinkSync(this.lockFile); } catch (e) {}
        }
    }

    // Recheck the scoped finding for every new freeze. Never acknowledge the
    // rejected outbox entry. Unknown records or any side effects still block.
    _holdsReviewed(count, scope, date, entry) {
        if (!Array.isArray(entry.reviews)) return false;
        const rejected = this.state.events.filter(e => this.eventStore.outboxState(e.id)?.state === 'rejected');
        return rejected.length === count && rejected.every(e => {
            if (e.type !== 'order.held' || e.payload.command_type !== 'order.hold' ||
                this.state.revisions[e.aggregate_id] !== 1 || this.state.sales[e.aggregate_id]) return false;
            const original = this.eventStore.findByIdempotency('domain-command:' + e.command_id);
            const hold = e.payload.data.order_snapshot;
            const order = this.state.orders[e.aggregate_id];
            if (!original?.lease_chain || original.id !== e.id || !hold || hold.table_id ||
                hold.business_date >= date || hold.order_id !== e.aggregate_id ||
                (order && (order.status !== 'open' || order.reserved_consumptions?.length)) ||
                !Array.isArray(hold.lines) || !hold.lines.length || hold.lines.some(line => line.recipe_snapshot?.length || line.direct_consumption_snapshot?.length ||
                    line.deal_snapshot?.length || line.consumptions?.length)) return false;
            const job = this.state.print_queue[KOT_JOB_PREFIX + e.aggregate_id];
            if (e.payload.data.kot_document && !job) return false;
            if (job && (job.status !== 'queued' || job.attempts !== 0 || job.print_phase || job.claim_token)) return false;
            return entry.reviews.some(r => r.journal === this.state.counter_journal &&
                ['delivery_conflict', 'inclusive_context', 'totals_mismatch'].includes(r.denial) &&
                e.scope.company_id === scope.company_id && e.scope.device_id === scope.device_id && e.scope.branch_id === scope.branch_id &&
                r.event === e.id && r.order === e.aggregate_id &&
                r.day === hold.business_date && r.actor === e.scope.user_id &&
                String(r.outlet) === e.scope.branch_id && r.lease === original.lease_chain.lease_id &&
                r.sequence === original.lease_chain.sequence);
        });
    }

    // Writer identity belongs to this encrypted journal, across cashier and
    // lease rotation. Persist it before enrollment so a lost reply is safe.
    counterJournalRequest(scope, leaseId) {
        return this._locked(() => {
            if (!sameAuthority(this.scope, scope)) fail('scope_mismatch', 'wrong outlet');
            // A read-only snapshot consumer has no command authority. It
            // cannot join the roster or sign on behalf of a real journal.
            if (!this.authorities.size && !this.state.counter_journal) return {};
            const lease = this._lease(scope);
            if (lease.lease_id !== leaseId || !sameAuthority(scope, lease.scope) ||
                (lease.expires_at_ms && this.now() > lease.expires_at_ms)) {
                fail('scope_lease_invalid', 'refresh this counter online');
            }
            if (!this.state.counter_journal) {
                const next = clone(this.state);
                next.counter_journal = crypto.randomUUID();
                next.generation = (next.generation || 0) + 1;
                this._commitStateOnly(next, 'counter-journal');
            }
            const request = { counter_journal: this.state.counter_journal };
            const fence = (this.state.settings || {}).counter_fence;
            if (!fence || fence.journal !== request.counter_journal) return request;
            const pending = Object.entries(fence.requests).find(([, v]) => !v.sealed);
            if (!pending) return request;
            const status = this.eventStore.status();
            // A queued close itself needs the final Z report to receive an ACK.
            // Its signed sequence must already match the server's tip. No
            // outstanding sale, payment, print, expense or rejection can pass.
            if (status.pending_count && this.eventStore.pending(Number.MAX_SAFE_INTEGER)
                .some(event => event.payload.command_type !== 'cash.close')) return request;
            if ((status.rejected_count && !this._holdsReviewed(status.rejected_count, lease.scope, ...pending)) || status.read_only || status.corruption ||
                status.generation !== this.state.generation || status.storage_full) return request;
            const [date, entry] = pending;
            const message = ['counter.freeze.v1', scope.company_id, scope.branch_id, scope.device_id,
                request.counter_journal, date, entry.challenge, leaseId, scope.user_id,
                lease.next_sequence - 1, lease.prev_hash].join('|');
            request.counter_proof = { challenge: entry.challenge,
                signature: crypto.createHmac('sha256', lease.signing_secret).update(message).digest('hex') };
            return request;
        });
    }

    canEditOffer(id,scope) {
        try {
            const s=this.state, order=s.orders[id];
            held.authorized(this,s,scope,order.business_date,order);
            held.validateBasket(this,s,scope,order.lines,true);
            return s.revisions[id]===1 && this._kitchenReceipts(s).has(order.kot_job_id);
        } catch (_) {return false;}
    }

    offerReplacements(id,scope,sourceId) {
        if (!this.canEditOffer(id,scope)) return [];
        const lines=this.state.orders[id].lines;
        const line=sourceId==null ? lines[0] : lines.find(l=>l.line_id===sourceId);
        if (!line) return [];
        return clone(this.state.catalog.counter_offers.filter(q=>{
            try {
                held.eligible(this,this.state,scope,q,line.quantity,false,lines.length>1);
                held.basketTotals(lines.map(l=>l===line ? {...l,held_offer:q} : l));
                return String(q.product_id)!==String(line.product_id) && q.lot!==line.held_offer.lot;
            } catch (_) {return false;}
        }));
    }

    canConfirmOffer(id,scope) {
        try {
            const s=this.state, order=s.orders[id];
            held.authorized(this,s,scope,order.business_date,order);
            return s.revisions[id]===2 && !!order.stop_ticket &&
                !this._kitchenPending({...order,offer_received:true},this._kitchenReceipts(s));
        } catch (_) {return false;}
    }

    missingOfferTickets(id,scope) {
        try {
            const s=this.state, order=s.orders[id];
            held.authorized(this,s,scope,order.business_date,order,'print');
            return [order.id,order.stop_ticket,order.replacement_ticket].filter(ticket=>{
                if (!ticket || s.revisions['kot:'+ticket]) return false;
                const job=s.print_queue['kot:'+ticket];
                return job?.local_only && job.order_id===ticket &&
                    (job.status==='completed' || (job.status==='claimed' &&
                    job.print_phase==='transport_started' && job.print_process_id!==this.printProcessId));
            });
        } catch (_) {return [];}
    }

    canRepeatLine(id, scope, quantity = 1, correct = false, voidAll = false) {
        const order = this.state.orders[id];
        if (!order || order.lines?.some(line=>line.held_offer) || order.status !== 'open' || this.state.revisions[id] !== order.lines?.length || this.holdRejected(id) ||
            !this.state.settings.counter_fence?.restaurant || !order.lines?.length ||
            this.state.settings.counter_fence.closed || this.state.settings.counter_fence.requests[order.business_date] ||
            !require('./counter-admission').tradingWindowOpen(this.state.settings.counter_fence, this.now()) ||
            this.eventStore.readOnly || this.eventStore.storageFull) return false;
        try {
            const command = {scope, type:correct ? 'order.line.correct' : 'order.line.add', aggregate_id:id, expected_revision:this.state.revisions[id],
                at_ms:this.now(), payload:{business_date:order.business_date, repeat_line_id:order.lines[0].line_id, ...(correct ? {reduce_by:voidAll ? order.lines[0].quantity : 1,confirmed_unprepared:true,
                    ...(voidAll ? {void_reason:'preview',prepared_quantity:0} : {})} : {repeat_quantity:quantity})}};
            this._authorize(command);
            this._project({...this.state, orders:{[id]:clone(order)}, stock:clone(this.state.stock),
                print_queue:{...this.state.print_queue}},command);
            return true;
        } catch (_) { return false; }
    }

    execute(input) {
        const command = validateCommand(input);
        if (!sameAuthority(command.scope, this.scope)) fail('scope_mismatch', 'command is outside this store scope');
        return this._locked(() => {
            const prior = this.state.command_results[command.id];
            if (prior) {
                if (prior.digest !== commandDigest(command)) {
                    fail('idempotency_conflict', 'command id was reused with different content');
                }
                return Object.assign({ duplicate: true }, clone(prior.result));
            }
            if (command.type.startsWith('order.') && this.state.events.some(e =>
                (e.type === 'order.held' || ['order.line.add','order.line.correct'].includes(e.payload.command_type)) && e.aggregate_id === command.aggregate_id &&
                this.eventStore.outboxState(e.id)?.state === 'rejected')) {
                fail('reconciliation_required', 'Keep the rejected original for reconciliation.');
            }
            const current = this.state.revisions[command.aggregate_id] || 0;
            if (current !== command.expected_revision) fail('revision_conflict', 'aggregate revision does not match');
            this._authorize(command);
            const fence = (this.state.settings || {}).counter_fence;
            if (fence && !command.type.startsWith('print.') && !command.type.startsWith('staff.')) {
                const data = command.payload;
                const day = (data.order_snapshot || data.sale_snapshot || data).business_date ||
                    (this.state.orders[command.aggregate_id] || {}).business_date || fence.day;
                if (day !== fence.day || fence.requests[day] || fence.closed ||
                    !require('./counter-admission').tradingWindowOpen(fence, this.now())) {
                    fail('counter_frozen', 'Day Close in progress or day changed. Sync and review before entering another bill.');
                }
            }
            if (fence && ['order.hold','order.settle'].includes(command.type)) {
                const offers = new Set([
                    ...(this.state.catalog.delegated_offers || []).map(q => String(q.product_id)),
                    ...(this.state.catalog.counter_offers || []).map(q => String(q.product_id)),
                    ...require('./counter-admission').offerBlocks(this.state.catalog.offer_starts, this.now()),
                ]);
                // Use the retained Hold at payment. The offer may have started
                // while the kitchen was preparing it, even without another sync.
                const held = command.type === 'order.hold' ? command.payload.order_snapshot :
                    this.state.orders[command.aggregate_id];
                if (!held?.lines?.[0]?.held_offer && held?.lines?.some(line =>
                    line.item_type === 'product' && offers.has(String(line.product_id)))) {
                    fail('offer_refresh_required', 'Refresh the offer online before holding or paying for this product.');
                }
            }
            const next = clone(this.state);
            if (['order.cancel', 'order.settle', 'order.claim'].includes(command.type) &&
                next.orders[command.aggregate_id]?.reconciliation_required === 'stock') {
                fail('reconciliation_required', 'Resolve the stock conflict before changing this order.');
            }
            // A claim or queued handoff can already be in the kitchen. Block new
            // whole cancellations without rewriting previously committed events.
            if (command.type === 'order.cancel' && next.orders[command.aggregate_id]?.kot_job_id && !next.orders[command.aggregate_id].void_ticket) {
                fail('kot_lines_immutable', 'Reconcile the original kitchen ticket before releasing stock.');
            }
            const result = this._project(next, command);
            const revision = current + 1;
            const sequence = next.sequence + 1;
            next.generation = (this.state.generation || 0) + 1;
            const signed = this._canonicalEvent(command, sequence, revision);
            const canonical = signed.event;
            const event = validateDomainEvent({
                schema_v: EVENT_SCHEMA_VERSION, id: canonical.id,
                command_id: command.id, type: canonical.type, aggregate_id: command.aggregate_id,
                revision, sequence, at_ms: command.at_ms, scope: command.scope,
                payload: clone(canonical.payload),
            });
            next.sequence = sequence;
            next.revisions[command.aggregate_id] = revision;
            next.events.push(event);
            const actor = next.actors[actorKey(command.scope)];
            actor.chain = { lease_id: canonical.lease_chain.lease_id,
                next_sequence: canonical.lease_chain.sequence + 1, prev_hash: signed.chain_hash };
            const response = { event, result: result || null };
            next.command_results[command.id] = {
                digest: commandDigest(command),
                result: response,
            };
            // The marker is encrypted and fsynced before either participant.
            // Recovery appends/reuses this exact event, commits this exact
            // projection, then removes the marker. No caller observes success
            // before all three operations have completed.
            const transaction = { v: 1, state: next, event: canonical };
            this._writeEncrypted(this.transactionFile, transaction);
            if (this.fault) this.fault('after_marker');
            this.eventStore.append(canonical);
            if (this.fault) this.fault('after_event_append');
            this.eventStore.setGeneration(next.generation, this._saleFence(next));
            if (this.fault) this.fault('after_generation');
            this._persist(next);
            if (this.fault) this.fault('after_state_commit');
            fs.unlinkSync(this.transactionFile);
            this.state = next;
            return Object.assign({ duplicate: false }, clone(response));
        });
    }

    _installActorInMemory(state, authority, allowRotation) {
        if (!sameAuthority(state.scope, authority.scope)) fail('scope_mismatch', 'actor is outside branch authority');
        const key = actorKey(authority.scope);
        const existing = state.actors[key];
        if (existing && existing.revoked_at_ms) fail('actor_revoked', 'actor session is revoked');
        if (existing && existing.chain.lease_id !== authority.lease_id && !allowRotation) {
            fail('scope_lease_invalid', 'actor lease cannot replace active chain');
        }
        if (existing && existing.chain.lease_id === authority.lease_id) {
            authority.next_sequence = existing.chain.next_sequence;
            authority.prev_hash = existing.chain.prev_hash;
            return;
        }
        state.actors[key] = {
            scope: clone(authority.scope), role: authority.role || null,
            permissions: clone(authority.permissions || authority.allowed_actions),
            allowed_actions: clone(authority.allowed_actions), owner: authority.owner === true,
            ...(authority.clientUid ? {clientUid:authority.clientUid,clientDrawer:authority.clientDrawer} : {}),
            staff_session_id: authority.staff_session_id || null, registered_at_ms: this.now(),
            revoked_at_ms: null, chain: { lease_id: authority.lease_id,
                next_sequence: authority.next_sequence, prev_hash: authority.prev_hash },
        };
    }

    registerActorSession(input) {
        const authority = validateAuthority(input, input && input.scope);
        if (!sameAuthority(authority.scope, this.scope)) fail('scope_mismatch', 'actor is outside branch authority');
        return this._locked(() => {
            const next = clone(this.state);
            this._installActorInMemory(next, authority, input && input.allow_rotation === true);
            next.generation = (next.generation || 0) + 1;
            this._commitStateOnly(next, 'actor-register');
            this.authorities.set(actorKey(authority.scope), authority);
            return clone(next.actors[actorKey(authority.scope)]);
        });
    }

    revokeActorSession(scope) {
        if (!sameAuthority(scope || {}, this.scope)) fail('scope_mismatch', 'actor is outside branch authority');
        return this._locked(() => {
            const next = clone(this.state); const key = actorKey(scope);
            if (!next.actors[key]) fail('not_found', 'actor session does not exist');
            next.actors[key].revoked_at_ms = this.now();
            next.generation = (next.generation || 0) + 1;
            this._commitStateOnly(next, 'actor-revoke');
            this.authorities.delete(key);
            return true;
        });
    }

    _commitStateOnly(next, kind) {
        const transaction = { v: 2, kind, state: next };
        this._writeEncrypted(this.transactionFile, transaction);
        this.eventStore.setGeneration(next.generation);
        this._persist(next); fs.unlinkSync(this.transactionFile); this.state = next;
    }

    // The cloud balance is gross of unacknowledged local reservations.
    // Count each order once even when Hold and settlement both await ACK.
    // Never raise availability from a refresh while a reservation is pending.
    _limitPendingReservations(next, remote, pendingIds) {
        const ids = new Set();
        for (const event of this.state.events) {
            if (!['order.hold', 'order.line.add', 'order.line.correct', 'order.settle', 'order.cancel'].includes(event.payload.command_type)) continue;
            const id = String(event.aggregate_id);
            if (pendingIds.has(event.id)) ids.add(id);
            // A terminal refusal is not a stock return. Local consumption
            // still exists while another till can reduce the remote balance.
            if (this.eventStore.outboxState(event.id)?.state === 'rejected') {
                ids.add(id);
                if (this.state.orders[id]) {
                    next.orders[id] = clone(this.state.orders[id]);
                    next.orders[id].reconciliation_required = 'rejected_original';
                }
                if (this.state.sales[id]) next.sales[id] = clone(this.state.sales[id]);
            }
        }
        const parts = new Map();
        for (const id of ids) {
            const order = next.orders[id];
            if (!order || order.reservation_restored || (order.status === 'cancelled' && !order.void_ticket)) continue;
            for (const part of order.reserved_consumptions || []) {
                const key = String(part.stock_id);
                const bucket = parts.get(key) || { used: 0, orders: [] };
                bucket.used += Number(part.quantity);
                bucket.orders.push(order);
                parts.set(key, bucket);
            }
        }
        const qty = row => Number(row?.quantity ?? row?.current_stock ?? row);
        for (const [key, bucket] of parts) {
            const available = qty(remote[key]) - bucket.used;
            const local = qty(this.state.stock[key]);
            const conflict = !Number.isFinite(available) || !Number.isFinite(local) ||
                available < -0.0000001 || local < 0;
            if (conflict) {
                for (const order of bucket.orders) {
                    if (order.status === 'open') order.reconciliation_required = 'stock';
                }
            }
            if (remote[key] == null) { delete next.stock[key]; continue; }
            const limit = conflict ? 0 : Math.max(0, Math.min(local, Number(available.toFixed(8))));
            const row = next.stock[key];
            if (row && typeof row === 'object') {
                row[Object.hasOwn(row, 'quantity') ? 'quantity' : 'current_stock'] = limit;
            } else next.stock[key] = limit;
        }
    }

    /**
     * Installs an authenticated cloud baseline under the same journal/domain
     * generation barrier used by commands. Pending local aggregates are copied
     * over the baseline, so bootstrap can never erase work that has not ACKed.
     */
    importSnapshot(snapshot) {
        if (!snapshot || snapshot.schema !== 'local-core.snapshot.v1' ||
            !Number.isInteger(snapshot.revision) || snapshot.revision < 1 ||
            !snapshot.scope || !sameAuthority(snapshot.scope, this.scope) ||
            !snapshot.payload || typeof snapshot.payload !== 'object' || Array.isArray(snapshot.payload) ||
            typeof snapshot.hash !== 'string' || !/^[a-f0-9]{64}$/.test(snapshot.hash)) {
            fail('snapshot_invalid', 'snapshot structure or scope is invalid');
        }
        const fields = ['orders', 'sales', 'tables', 'stock', 'recipes', 'customers', 'cash_days', 'staff_sessions', 'settings'];
        for (const field of fields) {
            const value = snapshot.payload[field];
            if (value != null && (!value || typeof value !== 'object' || Array.isArray(value))) {
                fail('snapshot_invalid', field + ' must be an object');
            }
        }
        return this._locked(() => {
            const prior = this.state.bootstrap;
            if (prior && snapshot.revision < prior.revision) fail('stale_snapshot', 'snapshot is older than installed baseline');
            if (prior && snapshot.revision === prior.revision) {
                if (prior.hash !== snapshot.hash) fail('snapshot_revision_conflict', 'snapshot revision hash changed');
                return { imported: false, duplicate: true, revision: prior.revision, hash: prior.hash };
            }

            const next = clone(this.state);
            const fence = (snapshot.payload.settings || {}).counter_fence;
            if (fence && (!this.state.counter_journal || fence.journal !== this.state.counter_journal ||
                !/^\d{4}-\d{2}-\d{2}$/.test(fence.day) || !fence.requests || typeof fence.requests !== 'object')) {
                fail('snapshot_invalid', 'counter journal mismatch');
            }
            if ((this.state.settings || {}).counter_fence && !fence) {
                fail('snapshot_invalid', 'missing counter journal response');
            }
            next.catalog = clone(snapshot.payload.catalog || null);
            for (const field of fields) next[field] = clone(snapshot.payload[field] || {});

            const pendingIds = new Set(this.eventStore.pending(Number.MAX_SAFE_INTEGER).map((event) => event.id));
            const receipts = this._kitchenReceipts(this.state);
            // A rejected parent is still our reconciliation evidence. Never
            // replace its address, order, reservation or claim with a refresh.
            for (const event of this.state.events) {
                const rejectedHold=event.type==='order.held' && this.eventStore.outboxState(event.id)?.state==='rejected';
                // Sync of the edit does not establish receipt of its ticket.
                // Preserve the original reservation through unresolved transport.
                const local = this.state.orders[event.aggregate_id];
                if (local?.status==='open' && local.lines?.[0]?.held_offer && event.type==='order.held') pendingIds.add(event.id);
                if (local?.status === 'open' && ['order.line.correct','order.line.add'].includes(event.payload?.command_type) &&
                    (local.void_ticket || this._kitchenPending(local,receipts))) pendingIds.add(event.id);
                if (!pendingIds.has(event.id) && !rejectedHold) continue;
                const command = event.payload && event.payload.command_type;
                const id = String(event.aggregate_id);
                let field = null;
                if (command && command.startsWith('order.')) field = 'orders';
                else if (command && command.startsWith('table.')) field = 'tables';
                else if (command && command.startsWith('stock.')) field = 'stock';
                else if (command === 'recipe.set') field = 'recipes';
                else if (['customer.upsert', 'khata.debit', 'wasooli.record'].includes(command)) field = 'customers';
                else if (command && command.startsWith('staff.')) field = 'staff_sessions';
                else if (command && command.startsWith('print.')) field = 'print_queue';
                if (field) {
                    if (Object.prototype.hasOwnProperty.call(this.state[field], id)) next[field][id] = clone(this.state[field][id]);
                    else delete next[field][id];
                }
                if (command === 'order.settle' && Object.prototype.hasOwnProperty.call(this.state.sales || {}, id)) {
                    next.sales[id] = clone(this.state.sales[id]);
                }
                // Keep only this pending hold's reservations. Copying the whole
                // old table map silently discarded unrelated new cloud claims.
                if (['order.hold', 'order.line.add', 'order.line.correct', 'order.cancel', 'order.settle'].includes(command)) {
                    const order = next.orders[id];
                    if (rejectedHold && this.state.sales[id]) next.sales[id]=clone(this.state.sales[id]);
                    if (order && order.status === 'open') {
                        delete order.reconciliation_required;
                        const table = order.table_id;
                        if (table && this.state.tables[table]?.order_id === id) {
                            const remote = snapshot.payload.tables?.[table];
                            if (remote && String(remote.order_id) !== id) order.reconciliation_required = 'table';
                            next.tables[table] = clone(this.state.tables[table]);
                        }
                    }
                    for (const part of order?.reserved_consumptions || []) {
                        const key = part.stock_id;
                        const local = this.state.stock[key];
                        const remote = snapshot.payload.stock?.[key];
                        const qty = value => Number(value?.quantity ?? value?.current_stock ?? value);
                        // A refresh may lower available stock but cannot release
                        // a reservation or resurrect a missing ingredient.
                        if (remote == null || !Number.isFinite(qty(remote)) || qty(remote) < qty(local)) {
                            if (order.status === 'open') order.reconciliation_required = 'stock';
                        } else if (local != null) next.stock[key] = clone(local);
                    }
                }
                if (command && (command.startsWith('cash.') || command === 'refund.record')) {
                    next.cash_days = clone(this.state.cash_days);
                }
            }
            this._limitPendingReservations(next, snapshot.payload.stock || {}, pendingIds);
            next.events = clone(this.state.events);
            next.sequence = this.state.sequence;
            next.revisions = clone(this.state.revisions);
            next.command_results = clone(this.state.command_results);
            next.identities = clone(this.state.identities);
            next.print_queue = next.print_queue || clone(this.state.print_queue);
            next.actors = clone(this.state.actors);
            next.root_identity = this.state.root_identity;
            next.generation = (this.state.generation || 0) + 1;
            next.bootstrap = { revision: snapshot.revision, hash: snapshot.hash,
                imported_at_ms: this.now(), mode: 'full-refresh-merge' };
            this._validateState(next);

            const transaction = { v: 2, kind: 'snapshot', state: next };
            this._writeEncrypted(this.transactionFile, transaction);
            if (this.fault) this.fault('after_snapshot_marker');
            this.eventStore.setGeneration(next.generation, this._saleFence(next));
            if (this.fault) this.fault('after_snapshot_generation');
            this._persist(next);
            if (this.fault) this.fault('after_snapshot_commit');
            fs.unlinkSync(this.transactionFile);
            this.state = next;
            return { imported: true, duplicate: false, revision: snapshot.revision,
                hash: snapshot.hash, pending_preserved: pendingIds.size };
        });
    }

    _canonicalEvent(command, sequence, revision) {
        const types = {
            'order.hold': 'order.held', 'order.line.add': 'order.updated', 'order.line.correct': 'order.updated',
            'order.claim': 'order.updated', 'order.cancel': 'order.cancelled', 'order.settle': 'order.settled',
            'table.claim': 'order.updated', 'table.release': 'order.updated', 'table.shift': 'order.updated',
            'stock.set': 'stock.adjusted', 'stock.adjust': 'stock.adjusted',
            'customer.upsert': 'customer.ledger.posted', 'khata.debit': 'customer.khata.posted',
            'wasooli.record': 'customer.wasooli.posted', 'refund.record': 'customer.refund.posted',
            'cash.open': 'cash.opened', 'cash.expense': 'expense.created', 'cash.close': 'day-close.created',
            'staff.start': 'staff.shift.recorded', 'staff.end': 'staff.shift.recorded',
            'print.enqueue': 'print.requested', 'print.claim': 'print.requested',
            'print.complete': 'print.completed', 'print.fail': 'print.requested',
        };
        const type = types[command.type];
        if (!type) fail('invalid_command_type', 'command has no canonical event');
        const lease = this._lease(command.scope);
        const payload = { schema: EVENT_SCHEMAS[type], command_type: command.type,
            aggregate_id: command.aggregate_id, aggregate_revision: revision, data: clone(command.payload) };
        // Bind the recovery contract to the signed hold, never to a later heartbeat.
        if (command.type === 'order.hold' && payload.data.kot_document) {
            payload.data.handoff_policy = 'confirm_before_retry';
        }
        const id = this.eventIdPrefix + '-' + String(sequence).padStart(12, '0');
        const idempotency = 'domain-command:' + command.id;
        const wire = { event_id: id, event_type: type, occurred_at: new Date(command.at_ms).toISOString(),
            idempotency_key: idempotency, scope: command.scope, payload };
        const signed = signWireEvent(wire, lease);
        return { chain_hash: signed.chain_hash, event: validateEvent({
            v: 1, id, idempotency_key: idempotency, scope: command.scope, type, at_ms: command.at_ms,
            scope_lease_id: lease.lease_id, scope_lease: lease.token || 'signed-chain-v1',
            lease_chain: { lease_id: lease.lease_id, sequence: signed.sequence,
                prev_hash: signed.prev_hash, signature: signed.signature },
            payload,
        }) };
    }

    _authorize(command) {
        const lease = this._lease(command.scope);
        const actor = this.state.actors[actorKey(command.scope)];
        if (!actor || actor.revoked_at_ms) fail('actor_session_required', 'active actor session is required');
        if (!sameAuthority(lease.scope, command.scope) ||
            (Number.isInteger(lease.expires_at_ms) && this.now() >= lease.expires_at_ms)) {
            fail('scope_lease_invalid', 'trusted scope lease does not authorize this command');
        }
        const leasePermissions = lease.allowed_actions;
        if (!leasePermissions.includes('*') && !leasePermissions.includes(command.type)) fail('permission_denied', 'scope lease denies this command');
        if (actor.owner === true || this.isTrustedOwner(clone(command.scope), command) === true) return;
        const permissions = Array.isArray(actor.permissions) ? actor.permissions : [];
        if (!permissions.includes('*') && !permissions.includes(command.type)) fail('permission_denied', 'permission snapshot denies this command');
        if (this.permissionProvider && this.permissionProvider(clone(command.scope), command.type, clone(actor)) !== true) {
            fail('permission_revoked', 'current permission authority denies this command');
        }
    }

    _lease(scope) {
        const authority = this.authorities.get(actorKey(scope));
        const actor = this.state && this.state.actors && this.state.actors[actorKey(scope)];
        if (authority && actor && !actor.revoked_at_ms) {
            authority.next_sequence = actor.chain.next_sequence;
            authority.prev_hash = actor.chain.prev_hash;
            return authority;
        }
        fail('scope_lease_required', 'a trusted scope lease is required');
    }

    _project(s, c) {
        const p = c.payload;
        const plainObject = (value) => !!value && typeof value === 'object' && !Array.isArray(value);
        const entityId = (value) => String(value);
        const catalogEntities = (name) => {
            if (!s.catalog) return [];
            const values = s.catalog[name];
            if (Array.isArray(values)) return values;
            if (plainObject(values)) return Object.values(values);
            return [];
        };
        const findEntity = (name, id) => catalogEntities(name).find((entry) =>
            entry && entityId(entry.id == null ? entry[`${name.slice(0, -1)}_id`] : entry.id) === entityId(id));
        const validateRevision = (expected, entity, name) => {
            if (expected == null) return;
            if ((!Number.isInteger(expected) || expected < 0) &&
                (typeof expected !== 'string' || !expected.length)) {
                fail('invalid_revision', `${name} revision is invalid`);
            }
            const actual = entity && (entity.revision == null
                ? (entity.version == null ? entity.updated_at : entity.version) : entity.revision);
            if (actual == null || String(actual) !== String(expected)) {
                fail('revision_conflict', `${name} revision does not match`);
            }
        };
        const stockQuantity = (id) => {
            const value = s.stock[entityId(id)];
            return plainObject(value) ? Number(value.quantity == null ? value.current_stock : value.quantity) : Number(value);
        };
        const setStockQuantity = (id, value) => {
            const key = entityId(id);
            if (plainObject(s.stock[key])) {
                if (Object.prototype.hasOwnProperty.call(s.stock[key], 'quantity')) s.stock[key].quantity = value;
                else s.stock[key].current_stock = value;
            } else s.stock[key] = value;
        };
        const validateConsumption = (part, multiplier, reserved) => {
            if (!plainObject(part) || part.stock_id == null) fail('invalid_order_snapshot', 'consumption stock id is required');
            quantity(part.quantity, 'consumption quantity');
            const key = entityId(part.stock_id);
            if (!Object.prototype.hasOwnProperty.call(s.stock, key) || !Number.isFinite(stockQuantity(key))) {
                fail('ingredient_not_found', 'consumption ingredient does not exist');
            }
            const ingredient = findEntity('ingredients', key);
            if (!ingredient) fail('ingredient_not_found', 'consumption ingredient is not in catalog');
            if ([false, 0, '0'].includes(ingredient.active) || [false, 0, '0'].includes(ingredient.is_active) || ingredient.deleted_at) {
                fail('ingredient_unavailable', 'consumption ingredient is unavailable');
            }
            validateRevision(part.ingredient_revision == null ? part.stock_revision : part.ingredient_revision,
                ingredient || (plainObject(s.stock[key]) ? s.stock[key] : null), 'ingredient');
            reserved[key] = (reserved[key] || 0) + part.quantity * multiplier;
        };
        const validateRecipe = (product, supplied, expectedRevision) => {
            let current = s.recipes[entityId(product.id)];
            if (current == null) current = product.recipe_snapshot == null ? product.recipe : product.recipe_snapshot;
            if (s.settings?.counter_fence?.recipe_correction && supplied.some(p=>p.version != null) &&
                (!Array.isArray(current) || supplied.some(p=>!Number.isSafeInteger(p.version) || p.version < 1 ||
                    !current.some(row=>row.stock_id===p.stock_id && row.version===p.version)))) {
                fail('recipe_conflict','Check the original ingredient versions.');
            }
            if (current == null) return;
            const parts = Array.isArray(current) ? current : current.parts;
            if (!Array.isArray(parts)) fail('invalid_recipe', 'current product recipe is invalid');
            validateRevision(expectedRevision, Array.isArray(current) ? product : current, 'recipe');
            const normalized = (values) => values.map((part) => ({
                stock_id: entityId(part.stock_id == null ? part.ingredient_id : part.stock_id),
                quantity: Number(part.quantity == null ? part.quantity_needed : part.quantity),
            })).sort((a, b) => a.stock_id.localeCompare(b.stock_id));
            if (JSON.stringify(normalized(parts)) !== JSON.stringify(normalized(supplied))) {
                fail('recipe_conflict', 'frozen recipe does not match current recipe');
            }
        };
        // The renderer may omit part versions. Freeze them from the authenticated
        // catalog in the local journal, separately from the original signed lines.
        const recipeVersion = id => {
            const parts = s.recipes[entityId(id)];
            return Array.isArray(parts) ? JSON.stringify(parts.map(part =>
                [String(part.stock_id), part.version ?? null]).sort((a,b)=>a[0].localeCompare(b[0]))) : null;
        };
        const checkRecipe = (order, line, product) => {
            const original = order.counter_recipe_versions?.[line.product_id];
            const latest = recipeVersion(line.product_id);
            if ((original !== undefined && original !== latest) ||
                (line.recipe_snapshot.length && latest === null && product.recipe_snapshot == null && product.recipe == null)) {
                fail('recipe_conflict','Recipe changed. Reconcile this Hold before continuing.');
            }
            validateRecipe(product, line.recipe_snapshot, line.recipe_revision);
        };
        // Both correction and settlement validate the entire original
        // reservation, not just the ingredients needed for the smaller bill.
        const correctionReservation = (order,line,initial) => {
            const deny = () => fail('correction_unavailable','Review the original reservation.');
            const recipe = line.recipe_snapshot;
            const direct = line.direct_consumption_snapshot;
            if (!Array.isArray(recipe) || !Array.isArray(direct) || direct.length > 1 ||
                line.was_made || Number(line.prepared_quantity)>0 || (recipe.length && direct.length)) deny();
            const parts = recipe.length ? recipe : direct;
            const current = s.recipes[entityId(line.product_id)];
            if (recipe.length && (s.settings.counter_fence?.recipe_correction !== true || line.has_recipe !== true || !Array.isArray(current) ||
                !order.counter_recipe_versions?.[line.product_id] || current.length !== recipe.length)) deny();
            if (!recipe.length && line.has_recipe) deny();
            if (parts.length !== order.reserved_consumptions.length) deny();
            const checked = Object.create(null);
            return parts.map((part,i)=>{
                const key = part.stock_id;
                if (recipe.length) {
                    if (!/^ingredient-[1-9]\d*$/.test(key) || current[i].stock_id !== key ||
                        !Number.isSafeInteger(part.version) || part.version < 1 || current[i].version !== part.version ||
                        current[i].quantity !== part.quantity || Math.round(part.quantity*10000)/10000 !== part.quantity) deny();
                } else if (key !== String(line.product_id) || part.quantity !== 1) deny();
                if (checked[key]) deny();
                validateConsumption(part,initial,checked);
                const reserved = order.reserved_consumptions.find(row=>row.stock_id===key);
                if (!reserved || reserved.quantity !== checked[key] || stockQuantity(key)<0) deny();
                return {reserved,unit:part.quantity};
            });
        };
        let receipts;
        const confirmedKot = id => {
            receipts ??= this._kitchenReceipts(s);
            return receipts.has(id);
        };
        // Printer transport can succeed even if writing print.complete failed.
        // A completed queue flag alone never authorizes the next kitchen step.
        const additionsConfirmed = order => {
            if (!order.addition_job_id) return true;
            return confirmedKot(order.kot_job_id) && order.lines.slice(1).every((line,index)=>{
                const id = KOT_JOB_PREFIX + line.line_id;
                const job = s.print_queue[id];
                return job?.parent_order_id === c.aggregate_id && job.parent_revision === index + 2 &&
                    job.order_id === line.line_id && confirmedKot(id);
            });
        };
        const getOrder = () => {
            const order = s.orders[c.aggregate_id];
            if (!order) fail('not_found', 'order does not exist');
            if (order.reconciliation_required || this.holdRejected(c.aggregate_id)) fail('reconciliation_required', 'Conflicting shop and cloud records. Reconcile this order before continuing.');
            if (order.void_ticket && c.type !== 'order.cancel') fail('void_pending','Confirm the kitchen stop before closing this order.');
            if (order.status !== 'open') fail('order_closed', 'order is immutable after settlement or cancellation');
            return order;
        };
        switch (c.type) {
        case 'catalog.replace':
            if (!Array.isArray(p.products)) fail('invalid_catalog', 'catalog products are required');
            s.catalog = { id: c.aggregate_id, captured_at_ms: c.at_ms, products: clone(p.products), taxes: clone(p.taxes || []) };
            return s.catalog;
        case 'order.line.correct':
        case 'order.line.add': {
            const correcting = c.type === 'order.line.correct';
            // Each repeat creates one new revision of the original menu line. Derive
            // the price, ingredients and kitchen fields from the original.
            const order = getOrder();
            const line = order.lines?.[0];
            if (line?.held_offer) {
                held.check(correcting && !unissuedHeldTerms(p.replacement_line));
                const hash=crypto.createHash('sha256').update(c.aggregate_id+'|2').digest('hex').slice(0,32);
                return held.edit(this,s,c,order,confirmedKot,hash);
            }
            const prior = s.print_queue[order.kot_job_id];
            const revision = c.expected_revision;
            // Revision counts tickets, not units on the first ticket.
            const initial = line?.quantity;
            const count = p.repeat_quantity === undefined ? 1 : p.repeat_quantity;
            const units = order.lines.reduce((sum, row) => sum + row.quantity, 0);
            const last = s.print_queue[order.addition_job_id || order.kot_job_id];
            const fence = s.settings?.counter_fence;
            const product = findEntity('products', line?.product_id);
            const price = line?.unit_price_cents;
            const inclusive = order.totals.tax_inclusive === true;
            const facts = line?.tax_snapshot;
            const basis = facts?.rate_basis_points;
            const taxAt = n => !inclusive || facts?.exempt ? 0 : Math.round(price*n*basis/(10000+basis));
            if ((!correcting && Object.keys(p).some(k=>!['business_date','repeat_line_id','repeat_quantity','addition_note'].includes(k))) ||
                unsupportedHeldTerms(order) || !confirmedKot(order.kot_job_id) || !additionsConfirmed(order) ||
                !fence?.restaurant || !s.settings.allowed_actions?.includes(c.type) ||
                order.business_date !== p.business_date || order.business_date !== fence.day ||
                order.held_by_user_id !== c.scope.user_id || order.held_by_device_id !== c.scope.device_id ||
                s.settings.session_identity?.user_id !== c.scope.user_id || order.reconciliation_required ||
                revision < 1 || revision >= 200 || order.lines?.length !== revision || !line || !line.line_id ||
                last?.status !== 'completed' || last.document?.lines?.[0]?.line_id !== order.lines[revision-1].line_id ||
                order.lines.slice(1).some(l => l.product_id !== line.product_id || ![1,2].includes(l.quantity) || l.unit_price_cents !== price) ||
                line.line_id !== p.repeat_line_id || !Number.isSafeInteger(initial) || initial < 1 || ![1,2].includes(count) || units + count > 200 ||
                prior?.document?.lines?.[0]?.quantity !== initial || line.item_type !== 'product' ||
                !['takeaway','dine_in'].includes(order.order_type) || line.skip_kitchen || line.deal_snapshot.length ||
                line.promotion_quote || line.promotion_snapshot || line.item_discount?.amount_cents ||
                require('./counter-admission').offerBlocks(s.catalog.offer_starts, this.now()).includes(String(line.product_id)) ||
                s.catalog.delegated_offers?.some(q=>String(q.product_id)===String(line.product_id)) ||
                s.catalog.counter_offers?.some(q=>String(q.product_id)===String(line.product_id)) ||
                !product || Math.round(Number(product.price)*100) !== price || price <= 0 || price%100 ||
                order.totals.discount_cents || !Number.isInteger(basis) || basis < 0 ||
                typeof facts?.exempt !== 'boolean' || !!facts.inclusive !== inclusive ||
                (inclusive && (facts.menu_rate_basis_points ?? basis) !== basis) ||
                (!inclusive && !facts.exempt && basis !== 0) ||
                !Number.isSafeInteger(price*(units+count)) || !Number.isSafeInteger(price*(units+count)*basis) ||
                (order.totals.tax_cents || 0) !== taxAt(units) ||
                order.totals.subtotal_cents !== price*units || order.totals.total_cents !== price*units ||
                prior?.status !== 'completed' || prior.document?.lines?.length !== 1 ||
                prior.document.lines[0].line_id !== line.line_id) {
                fail('repeat_unavailable','Check the original counter, kitchen ticket and saved price before adding.');
            }
            checkRecipe(order,line,product);
            const ticket = 'extra-' + crypto.createHash('sha256').update(c.aggregate_id+'|'+(revision+1)).digest('hex').slice(0,32);
            if (ticket === line.line_id || s.print_queue[KOT_JOB_PREFIX+ticket]) fail('already_exists','Addition already exists');
            if (correcting) {
                const voidAll = p.reduce_by === initial;
                const fields = ['business_date','repeat_line_id','reduce_by','confirmed_unprepared'];
                if (voidAll) {
                    fields.push('void_reason','prepared_quantity');
                    if (!fence.kitchen_void || !(Number(c.scope.branch_id) > 0) || !s.settings.allowed_actions.includes('order.cancel') ||
                        order.order_type !== 'takeaway' || order.table_id ||
                        p.prepared_quantity !== 0 || typeof p.void_reason !== 'string' || p.void_reason !== p.void_reason.trim() ||
                        !/^[\p{L}\p{M}\p{N} ,.!?()-]{3,160}$/u.test(p.void_reason)) {
                        fail('correction_unavailable','Confirm no preparation and record the reason.');
                    }
                    this._authorize({...c,type:'order.cancel'});
                }
                // Only one completed original line, no edits or customer-supplied prices.
                if (revision !== 1 || !Number.isSafeInteger(p.reduce_by) || p.reduce_by < 1 || p.reduce_by > initial ||
                    p.confirmed_unprepared !== true || !confirmedKot(order.kot_job_id) ||
                    Object.keys(p).some(k=>!fields.includes(k)) ||
                    order.claimed_by || [false,0,'0'].includes(product.is_active) || product.deleted_at ||
                    !Array.isArray(s.settings.allowed_actions) || !s.settings.allowed_actions.includes('order.line.correct')) {
                    fail('correction_unavailable','Review the original printed quantity.');
                }
                correctionReservation(order,line,initial);
                // Original signed hold and original KOT remain immutable.
                const kept = initial - p.reduce_by;
                order.correction_job_id = KOT_JOB_PREFIX + ticket;
                if (voidAll) {
                    order.void_ticket = ticket;
                    order.void_reason = p.void_reason;
                } else {
                    order.lines[0] = {...line,quantity:kept};
                    for (const key of ['line_subtotal_cents','net_line_cents']) {
                        if (key in line) {
                            if (line[key] !== price * initial) fail('correction_unavailable','Review original amount.');
                            order.lines[0][key] = price * kept;
                        }
                    }
                    for (const key of ['subtotal_cents','gross_subtotal_cents','total_cents']) {
                        if (order.totals[key] != null) order.totals[key] = price * kept;
                    }
                    order.totals.tax_cents = taxAt(kept);
                }
                const document = {...clone(prior.document),order_id:ticket,
                    order_label:(voidAll ? 'VOID - CANCEL ALL ' : 'CORRECTION - CANCEL ')+p.reduce_by+' OF '+initial+' - KEEP '+kept+' / '+(prior.document.order_label || c.aggregate_id),
                    lines:[{...clone(prior.document.lines[0]),line_id:ticket,quantity:p.reduce_by}]};
                s.print_queue[order.correction_job_id] = {
                    status:'queued',kind:'kot',local_only:true,order_id:ticket,parent_order_id:c.aggregate_id,
                    parent_revision:2, correction:true, kot_paper:prior.kot_paper,document,
                    attempts:0,queued_at_ms:c.at_ms,last_error:null,next_attempt_at_ms:0,
                };
                return order;
            }
            const addition = {...clone(line),line_id:ticket,line_uid:ticket,quantity:count};
            for (const field of ['line_subtotal_cents','net_line_cents']) {
                if (field in line) {
                    if (line[field] !== price*initial) fail('repeat_unavailable','Check the original menu total.');
                    addition[field] = price * count;
                }
            }
            // Only annotate the extra portion. Never replace instructions on a ticket already sent.
            if (Object.hasOwn(p,'addition_note')) {
                const note = p.addition_note;
                const original = line.special_notes ?? '';
                const printed = prior.document.lines[0].special_notes ?? '';
                if (typeof original !== 'string' || printed !== original || (line.notes ?? original) !== original ||
                    typeof note !== 'string' ||
                    (original && (fence.append_extra_note !== true || !note.startsWith(original + ', ') ||
                        !note.slice(original.length + 2).trim())) || !note.trim() || note !== note.trim() ||
                    !/^[\p{L}\p{M}\p{N} ,.!?()-]{1,80}$/u.test(note)) {
                    fail('repeat_unavailable','Check the instructions for this extra item.');
                }
                addition.special_notes = note;
                addition.notes = note;
            }
            const document = {...clone(prior.document),order_id:ticket,
                order_label:'ADD +'+count+' '+(prior.document.order_label || c.aggregate_id),
                lines:[{...clone(prior.document.lines[0]),line_id:ticket,quantity:count}]};
            if (p.addition_note) document.lines[0].special_notes = p.addition_note;
            // Run normal catalog, recipe, availability and print validation
            // inside this one projection. No second Hold, event or bill.
            const scratch = {...s,orders:{},tables:{}};
            const delta = this._project(scratch, {...c,type:'order.hold',aggregate_id:ticket,
                payload:{order_snapshot:{order_id:ticket,order_type:'takeaway',business_date:order.business_date,
                    lines:[addition],totals:{...order.totals,subtotal_cents:price*count,total_cents:price*count,gross_subtotal_cents:price*count,tax_cents:taxAt(count)}},kot_document:document}});
            s.print_queue[delta.kot_job_id].parent_order_id = c.aggregate_id;
            s.print_queue[delta.kot_job_id].parent_revision = revision + 1;
            order.lines.push(delta.lines[0]);
            for (const part of delta.reserved_consumptions) {
                const existing = order.reserved_consumptions.find(v=>v.stock_id===part.stock_id);
                if (existing) existing.quantity += part.quantity;
                else order.reserved_consumptions.push(part);
            }
            for (const key of ['subtotal_cents','gross_subtotal_cents','total_cents']) {
                if (order.totals[key] != null) order.totals[key] += price * count;
            }
            order.totals.tax_cents = taxAt(units+count);
            order.addition_job_id = delta.kot_job_id;
            return order;
        }
        case 'order.hold': {
            if (s.orders[c.aggregate_id]) fail('already_exists', 'order already exists');
            const snapshot = p.order_snapshot;
            if (!plainObject(snapshot) || snapshot.order_id !== c.aggregate_id ||
                typeof snapshot.business_date !== 'string' || !snapshot.business_date ||
                typeof snapshot.order_type !== 'string' || !snapshot.order_type ||
                !Array.isArray(snapshot.lines) || !snapshot.lines.length ||
                !plainObject(snapshot.totals)) {
                fail('invalid_order_snapshot', 'complete immutable order snapshot is required');
            }
            if (unissuedHeldTerms(p) || unsupportedHeldTerms(snapshot)) {
                fail('held_terms_unavailable','No signed held promotion or replacement authority.');
            }
            const promo=snapshot.lines.some(line=>line?.held_offer!=null);
            if (promo) {
                held.authorized(this,s,c.scope,snapshot.business_date,null,'hold',snapshot);
                const kot=p.kot_document;
                if (snapshot.lines.length>1) {
                    const {lines,...metadata}=snapshot;
                    held.check(Buffer.byteLength(JSON.stringify(metadata))<=1536 &&
                        Buffer.byteLength(JSON.stringify(snapshot.customer_ref ?? null))<=512);
                }
                held.check(snapshot.order_type==='takeaway' && snapshot.table_id==null && !snapshot.delivery_handoff &&
                    kot?.lines?.length===snapshot.lines.length && snapshot.lines.every((line,i)=>{
                        const printed=kot.lines[i];
                        return printed?.line_id===line.line_id && printed.quantity===line.quantity &&
                            printed.name===line.name && (printed.special_notes || '')===(line.special_notes || line.notes || '');
                    }));
                const t=held.validateBasket(this,s,c.scope,snapshot.lines);
                held.check(Object.keys(t).every(k=>t[k]===snapshot.totals[k]) &&
                    !snapshot.totals.item_discount_cents &&
                    (snapshot.totals.gross_subtotal_cents??t.subtotal_cents)===t.subtotal_cents);
            }
            if (s.cash_days[snapshot.business_date] && s.cash_days[snapshot.business_date].closed) {
                fail('business_day_closed', 'business date is closed');
            }
            cents(snapshot.totals.total_cents, 'total');
            cents(snapshot.totals.subtotal_cents == null ? snapshot.totals.total_cents : snapshot.totals.subtotal_cents, 'subtotal');
            cents(snapshot.totals.tax_cents || 0, 'tax');
            cents(snapshot.totals.discount_cents || 0, 'discount');
            if (s.settings?.session_identity && snapshot.customer_ref?.id != null) {
                const customer = s.customers[String(snapshot.customer_ref.id)];
                if (!customer || String(customer.id) !== String(snapshot.customer_ref.id) || customer.deleted_at ||
                    [false, 0, '0'].includes(customer.is_active) ||
                    (snapshot.customer_ref.phone && customer.phone && String(snapshot.customer_ref.phone) !== String(customer.phone))) {
                    fail('customer_conflict', 'Refresh the selected customer before holding this order.');
                }
            }
            if (snapshot.delivery_handoff != null) {
                const contact=snapshot.customer_ref, customer=s.customers[String(contact?.id)];
                if (snapshot.order_type!=='delivery' || snapshot.delivery_handoff!=='cloud_collection_v1' ||
                    snapshot.table_id!=null || snapshot.delivery_collection_mode!=='rider' || !customer ||
                    String(customer.company_id)!==String(c.scope.company_id) || String(customer.id)!==String(contact.id) ||
                    ![1,'1',true].includes(customer.is_active) || customer.deleted_at ||
                    !contact.phone || contact.phone!==customer.phone || contact.name!==customer.name ||
                    !snapshot.delivery_address || snapshot.delivery_address!==customer.address || snapshot.delivery_address.length>500 ||
                    snapshot.lines.some(l=>l.type!=='product'||l.skip_kitchen||l.fulfillment && l.fulfillment!=='delivery')) {
                    fail('delivery_conflict','Check the saved contact and address before holding delivery.');
                }
            }
            validateRevision(snapshot.catalog_revision, s.catalog, 'catalog');
            const products = catalogEntities('products');
            if (!s.catalog || !products.length) fail('catalog_unavailable', 'a product catalog is required to hold an order');
            const reserved = {};
            const lineIds = new Set();
            let calculatedSubtotal = 0;
            snapshot.lines.forEach((line) => {
                if (!plainObject(line) || typeof line.line_id !== 'string' || !line.line_id ||
                    line.product_id == null || !plainObject(line.tax_snapshot) ||
                    !Array.isArray(line.recipe_snapshot) || !Array.isArray(line.deal_snapshot) ||
                    !Array.isArray(line.direct_consumption_snapshot)) {
                    fail('invalid_order_snapshot', 'order line snapshots are incomplete');
                }
                if (lineIds.has(line.line_id)) fail('invalid_order_snapshot', 'order line ids must be unique');
                lineIds.add(line.line_id);
                quantity(line.quantity, 'line quantity'); cents(line.unit_price_cents, 'line price');
                calculatedSubtotal += line.unit_price_cents * line.quantity;
                const product = findEntity('products', line.product_id);
                if (!product) fail('product_not_found', 'order product is not in catalog');
                if ([false, 0, '0'].includes(product.active) || [false, 0, '0'].includes(product.is_active) || product.deleted_at) {
                    fail('product_unavailable', 'order product is unavailable');
                }
                // Simple counter lines must match the authenticated catalog, even
                // if a renderer supplies no revision. Never reprice a held sale.
                if (s.settings?.session_identity && (line.item_type || line.type) === 'product' && product.price != null) {
                    const price = Number(product.price);
                    if (!Number.isFinite(price) || price < 0 || Math.round(price * 100) !== line.unit_price_cents) {
                        fail('product_price_changed', 'Price changed. Refresh this item before holding the order.');
                    }
                }
                validateRevision(line.product_revision, product, 'product');
                if (promo) return; // Signed lot already debited the exact recipe.
                validateRecipe(product, line.recipe_snapshot, line.recipe_revision);
                line.recipe_snapshot.forEach((part) => validateConsumption(part, line.quantity, reserved));
                line.direct_consumption_snapshot.forEach((part) => validateConsumption(part, line.quantity, reserved));
                (line.deal_snapshot || []).forEach((component) => {
                    if (!plainObject(component) || component.product_id == null) {
                        fail('invalid_order_snapshot', 'deal component snapshot is incomplete');
                    }
                    const componentProduct = findEntity('products', component.product_id);
                    if (!componentProduct) fail('product_not_found', 'deal component product is not in catalog');
                    if ([false, 0, '0'].includes(componentProduct.active) || [false, 0, '0'].includes(componentProduct.is_active) ||
                        componentProduct.deleted_at) fail('product_unavailable', 'deal component product is unavailable');
                    validateRevision(component.product_revision, componentProduct, 'deal product');
                    validateRecipe(componentProduct, component.recipe_snapshot || [], component.recipe_revision);
                    const componentQuantity = component.quantity == null ? component.qty : component.quantity;
                    quantity(componentQuantity, 'deal component quantity');
                    if (!Array.isArray(component.recipe_snapshot) ||
                        !Array.isArray(component.direct_consumption_snapshot || [])) {
                        fail('invalid_order_snapshot', 'deal consumption snapshots are incomplete');
                    }
                    component.recipe_snapshot.forEach((part) =>
                        validateConsumption(part, line.quantity * componentQuantity, reserved));
                    (component.direct_consumption_snapshot || []).forEach((part) =>
                        validateConsumption(part, line.quantity * componentQuantity, reserved));
                });
            });
            if (!Number.isInteger(calculatedSubtotal) ||
                calculatedSubtotal !== (snapshot.totals.subtotal_cents == null
                    ? snapshot.totals.total_cents : snapshot.totals.subtotal_cents)) {
                fail('invalid_order_totals', 'order subtotal does not match its lines');
            }
            const expectedTotal = calculatedSubtotal - (snapshot.totals.discount_cents || 0) +
                (snapshot.totals.tax_inclusive === true ? 0 : (snapshot.totals.tax_cents || 0));
            if (expectedTotal !== snapshot.totals.total_cents) {
                fail('invalid_order_totals', 'order total does not match tax and discount');
            }
            Object.entries(reserved).forEach(([id, used]) => {
                if (stockQuantity(id) < used) fail('insufficient_stock', 'insufficient ingredient stock');
            });
            const tableId = snapshot.table_id == null ? null : entityId(snapshot.table_id);
            if (tableId) {
                const tableCatalog = catalogEntities('tables');
                const table = findEntity('tables', tableId);
                if (!tableCatalog.length || !table) fail('table_not_found', 'table is not in catalog');
                if ([false, 0, '0'].includes(table.active) || [false, 0, '0'].includes(table.is_active) || table.deleted_at) {
                    fail('table_unavailable', 'table is unavailable');
                }
                validateRevision(snapshot.table_revision, table, 'table');
                if (s.tables[tableId]) fail('already_claimed', 'table already has an order');
            }
            // Offline KOT rides INSIDE the hold (optional payload.kot_document):
            // paired waiters may only send order.*/table.* commands, so a
            // separate print.enqueue is impossible for them. The kitchen slip is
            // a LOCAL-ONLY print_queue job (kind 'kot', never an outbox event);
            // the same document travels to the cloud in this event's data so the
            // cloud records a local HANDOFF (no cloud slip while the shop PC owns
            // it); the lines are stamped printed only by the durable
            // print.complete ack after the paper really came out.
            const kot = p.kot_document;
            if (kot != null) {
                if (!plainObject(kot) || kot.kind !== 'kot' || !Array.isArray(kot.lines) || !kot.lines.length ||
                    (kot.order_id != null && String(kot.order_id) !== c.aggregate_id)) {
                    fail('invalid_kot_document', 'kot document must reference this order and carry kitchen lines');
                }
                kot.lines.forEach((line) => {
                    if (!plainObject(line) || typeof line.line_id !== 'string' || !lineIds.has(line.line_id) ||
                        typeof line.name !== 'string' || !line.name) {
                        fail('invalid_kot_document', 'kot lines must reference held order lines');
                    }
                    quantity(line.quantity, 'kot line quantity');
                });
                if (s.print_queue[KOT_JOB_PREFIX + c.aggregate_id]) fail('already_exists', 'kot job already exists');
            }
            Object.entries(reserved).forEach(([id, used]) => setStockQuantity(id, stockQuantity(id) - used));
            // The same encrypted transaction consumes a saved draft. Lost
            // acknowledgements and restarts must never offer it again.
            for (const [key,draft] of Object.entries(s.counterDrafts || {})) {
                const actor = JSON.parse(key);
                if (draft.id === c.aggregate_id && actor[2] === c.scope.device_id && actor[3] === c.scope.user_id) {
                    delete s.counterDrafts[key];
                }
            }
            const immutable = clone(snapshot);
            delete immutable.kitchen_pending;
            delete immutable.offer_received;
            delete immutable.stop_ticket;
            delete immutable.replacement_ticket;
            delete immutable.addition_job_id;
            delete immutable.correction_job_id;
            delete immutable.void_ticket;
            delete immutable.void_reason;
            delete immutable.counter_recipe_versions;
            if (s.settings?.counter_fence) {
                immutable.counter_recipe_versions = Object.fromEntries(immutable.lines
                    .filter(line=>line.item_type === 'product')
                    .map(line=>[line.product_id,recipeVersion(line.product_id)]));
            }
            immutable.lines.forEach((line) => { line.consumed = true; });
            s.orders[c.aggregate_id] = Object.assign({}, immutable, {
                id: c.aggregate_id, order_id: c.aggregate_id, status: 'open',
                table_id: tableId, reserved_consumptions: Object.entries(reserved)
                    .map(([stock_id, reserved_quantity]) => ({ stock_id, quantity: reserved_quantity })),
                reservation_restored: false, held_at_ms: c.at_ms, claimed_by: null,
                // Who punched it (waiter "meray orders" offline filter + counter label).
                held_by_user_id: c.scope.user_id == null ? null : String(c.scope.user_id),
                held_by_device_id: c.scope.device_id == null ? null : String(c.scope.device_id),
                kot_job_id: kot == null ? null : KOT_JOB_PREFIX + c.aggregate_id,
            });
            if (tableId) {
                s.tables[tableId] = { order_id: c.aggregate_id, claimed_by: c.scope.device_id,
                    claimed_at_ms: c.at_ms, table_revision: snapshot.table_revision == null ? null : snapshot.table_revision };
            }
            if (kot != null) {
                s.print_queue[KOT_JOB_PREFIX + c.aggregate_id] = {
                    status: 'queued', kind: 'kot', local_only: true, order_id: c.aggregate_id,
                    // Freeze presentation from the trusted snapshot, never the waiter payload.
                    // Printer assignment is still resolved at claim under the routing barrier.
                    kot_paper: ['58mm', '80mm'].includes(s.settings?.print?.kot_paper) ? s.settings.print.kot_paper : null,
                    ...(promo ? {correction:true} : {}),
                    document: Object.assign(clone(kot), { order_id: c.aggregate_id }),
                    attempts: 0, queued_at_ms: c.at_ms, last_error: null, next_attempt_at_ms: 0,
                };
            }
            return s.orders[c.aggregate_id];
        }
        case 'order.claim': {
            const o = getOrder();
            if (o.lines?.[0]?.held_offer) held.check(false);
            if (o.claimed_by && o.claimed_by !== c.scope.device_id) fail('already_claimed', 'order was claimed by another device');
            o.claimed_by = c.scope.device_id; o.claimed_at_ms = o.claimed_at_ms || c.at_ms; return o;
        }
        case 'order.cancel': {
            const o = getOrder();
            if (s.cash_days[o.business_date] && s.cash_days[o.business_date].closed) fail('business_day_closed', 'business date is closed');
            if (o.void_ticket) {
                this._authorize({...c,type:'order.line.correct'});
                const fence = s.settings.counter_fence;
                if (c.expected_revision !== 2 || !fence?.kitchen_void || !fence.restaurant ||
                    !s.settings.allowed_actions?.includes('order.line.correct') || !s.settings.allowed_actions.includes('order.cancel') ||
                    o.held_by_device_id !== c.scope.device_id || o.held_by_user_id !== c.scope.user_id ||
                    s.settings.session_identity?.user_id !== c.scope.user_id || o.business_date !== p.business_date ||
                    fence.day !== p.business_date || p.void_ticket !== o.void_ticket ||
                    p.kitchen_received !== true || p.prepared_quantity !== 0 ||
                    Object.keys(p).some(k=>!['business_date','void_ticket','kitchen_received','prepared_quantity'].includes(k)) ||
                    !confirmedKot(o.kot_job_id) || !confirmedKot(o.correction_job_id)) {
                    fail('void_pending','Verify the kitchen stop and original counter.');
                }
                const line = o.lines[0];
                const product = findEntity('products',line.product_id);
                if (!product || [false,0,'0'].includes(product.is_active) || product.deleted_at)
                    fail('void_pending','Reconcile the original menu item.');
                checkRecipe(o,line,product);
                correctionReservation(o,line,line.quantity);
                // No local stock credit. Only an acknowledged cancellation followed by
                // a fresh authorized snapshot may return availability.
                o.status = 'cancelled';
                return o;
            }
            if (o.reservation_restored) fail('already_cancelled', 'order reservation was already restored');
            (o.reserved_consumptions || []).forEach((part) =>
                setStockQuantity(part.stock_id, stockQuantity(part.stock_id) + part.quantity));
            o.reservation_restored = true;
            o.lines.forEach((line) => { line.consumed = false; });
            if (o.table_id && s.tables[o.table_id] && s.tables[o.table_id].order_id === o.id) delete s.tables[o.table_id];
            o.status = 'cancelled'; return o;
        }
        case 'order.settle': {
            const o = getOrder();
            if (s.cash_days[o.business_date] && s.cash_days[o.business_date].closed) fail('business_day_closed', 'business date is closed');
            if (!additionsConfirmed(o)) fail('addition_pending','Reconcile each kitchen ticket before payment.');
            if (unsupportedHeldTerms(o.lines?.[0]?.held_offer ? {...o,replacement_ticket:null} : o) || unissuedHeldTerms(p) || unsupportedHeldTerms(p.sale_snapshot)) {
                fail('held_terms_unavailable','Check the original non-promotional order.');
            }
            const promo=o.lines?.[0]?.held_offer;
            if (promo) {
                held.authorized(this,s,c.scope,o.business_date,o,'settle',p.sale_snapshot);
                held.check(!this._kitchenPending(o,this._kitchenReceipts(s)) && !p.online_payment_confirmed);
                held.settlement(s,o,p.sale_snapshot);
            } else if (p.sale_snapshot?.items?.some?.(item=>item?.held_offer!=null)) held.check(false);
            if (o.correction_job_id && (o.held_by_user_id !== c.scope.user_id || o.held_by_device_id !== c.scope.device_id ||
                !confirmedKot(o.kot_job_id) || !confirmedKot(o.correction_job_id) ||
                p.sale_snapshot?.payment?.method !== 'cash')) {
                fail('correction_pending','Confirm the original correction ticket before cash.');
            }
            if (o.delivery_handoff) fail('online_collection_required','Use the synced delivery order for collection.');
            const sale = p.sale_snapshot;
            if (!sale || typeof sale !== 'object' || Array.isArray(sale) ||
                sale.order_id !== o.id || sale.business_date !== o.business_date ||
                !Array.isArray(sale.items) || !sale.items.length ||
                !sale.totals || typeof sale.totals !== 'object' ||
                !sale.payment || typeof sale.payment !== 'object') {
                fail('invalid_sale_snapshot', 'immutable full sale snapshot is required');
            }
            cents(sale.totals.total_cents, 'total'); cents(sale.totals.tax_cents || 0, 'tax');
            sale.items.forEach((line) => {
                quantity(line.quantity, 'sale line quantity');
                cents(line.unit_price_cents, 'sale line price');
                if (!line.tax_snapshot || typeof line.tax_snapshot !== 'object' ||
                    !Array.isArray(line.recipe_snapshot)) fail('invalid_sale_snapshot', 'sale line snapshots are incomplete');
            });
            // A stale recalled view must not consume the reservation or emit a
            // sale the cloud cannot match. Legacy holds without these fields
            // retain their existing settlement contract.
            if (typeof o.totals?.tax_inclusive === 'boolean' && sale.payment.method === 'cash') {
                const same = require('util').isDeepStrictEqual;
                const changed = !Array.isArray(o.lines) || o.lines.length !== sale.items.length ||
                    o.lines.some((line,i)=>{
                        const row=sale.items[i];
                        return ['line_id','product_id','quantity','unit_price_cents'].some(k=>String(line[k])!==String(row[k])) ||
                            ['tax_snapshot','recipe_snapshot','deal_snapshot','direct_consumption_snapshot']
                                .some(k=>!same(line[k] ?? [],row[k] ?? []));
                    });
                if (changed || ['subtotal_cents','tax_cents','discount_cents','total_cents','tax_inclusive']
                    .some(k=>o.totals[k]!==sale.totals[k])) {
                    fail('sale_snapshot_conflict','Reload the original held order. No cash settlement was recorded.');
                }
            }
            if (!promo && s.settings?.counter_fence && sale.payment.method === 'cash') {
                // Revalidate the reserved units without consuming them again.
                // A newer catalog cannot reprice or re-recipe an unpaid Hold.
                const checked = Object.create(null);
                for (const line of o.lines || []) {
                    if (line.item_type !== 'product') continue;
                    const product = findEntity('products', line.product_id);
                    if (!product || [false,0,'0'].includes(product.is_active) ||
                        [false,0,'0'].includes(product.active) || product.deleted_at) {
                        fail('product_unavailable','Check this held item online before taking cash.');
                    }
                    if (product.price != null && Math.round(Number(product.price)*100) !== line.unit_price_cents) {
                        fail('product_price_changed','Menu price changed. Check the original order before taking cash.');
                    }
                    validateRevision(line.product_revision, product, 'product');
                    checkRecipe(o,line,product);
                    for (const part of [...line.recipe_snapshot,...line.direct_consumption_snapshot]) {
                        validateConsumption(part,line.quantity,checked);
                    }
                }
            }
            if (!promo && o.correction_job_id) {
                const original = s.print_queue[o.kot_job_id].document.lines[0].quantity;
                const released = s.print_queue[o.correction_job_id].document.lines[0].quantity;
                const kept = o.lines[0].quantity;
                if (o.lines.length !== 1 || !Number.isSafeInteger(released) || released < 1 ||
                    kept < 1 || kept + released !== original) fail('reconciliation_required','Check the original reservation.');
                for (const {reserved,unit} of correctionReservation(o,o.lines[0],original)) {
                    const key = reserved.stock_id;
                    reserved.quantity = Math.round(unit*kept*10000)/10000;
                    setStockQuantity(key, Math.round((stockQuantity(key)+unit*released)*10000)/10000);
                }
            }
            o.sale_snapshot = clone(sale);
            o.totals = clone(sale.totals);
            o.payment_snapshot = clone(sale.payment);
            // The sale projection and restaurant order transition are changes
            // to the same cloned state committed by the single order.settled
            // marker/event/outbox transaction.
            if (s.sales[o.id]) fail('already_settled', 'sale projection already exists');
            s.sales[o.id] = { order_id: o.id, business_date: o.business_date,
                settled_at_ms: c.at_ms, snapshot: clone(sale) };
            // Only this order's claim is consumed by its atomic cash sale.
            if (o.table_id && s.tables[o.table_id]?.order_id === o.id) delete s.tables[o.table_id];
            o.status = 'settled'; o.settled_at_ms = c.at_ms; return o;
        }
        case 'table.claim': {
            const existing = s.tables[c.aggregate_id];
            if (existing && existing.order_id !== p.order_id) fail('already_claimed', 'table already has a different order');
            s.tables[c.aggregate_id] = { order_id: p.order_id, claimed_by: c.scope.device_id, claimed_at_ms: c.at_ms };
            return s.tables[c.aggregate_id];
        }
        case 'table.release':
            if (s.tables[c.aggregate_id] && p.order_id && s.tables[c.aggregate_id].order_id !== p.order_id) fail('claim_conflict', 'table claim does not match');
            delete s.tables[c.aggregate_id]; return null;
        case 'table.shift': {
            if (c.aggregate_id !== p.order_id) fail('invalid_command', 'table shift aggregate must be the order');
            const source = s.tables[p.source_table_id];
            if (!source || source.order_id !== p.order_id) fail('claim_conflict', 'source table claim does not match');
            if (s.tables[p.target_table_id]) fail('target_occupied', 'target table is not free');
            const order = s.orders[p.order_id];
            if (!order || order.status !== 'open') fail('not_found', 'open order does not exist');
            s.tables[p.target_table_id] = Object.assign({}, source, { shifted_at_ms: c.at_ms });
            delete s.tables[p.source_table_id];
            order.table_id = p.target_table_id;
            return { order_id: p.order_id, source_table_id: p.source_table_id, target_table_id: p.target_table_id };
        }
        case 'stock.set':
            s.stock[c.aggregate_id] = Number(p.quantity); if (!Number.isFinite(s.stock[c.aggregate_id]) || s.stock[c.aggregate_id] < 0) fail('invalid_quantity', 'stock is invalid');
            return { quantity: s.stock[c.aggregate_id] };
        case 'stock.adjust': {
            if (!Number.isFinite(p.delta)) fail('invalid_quantity', 'stock delta is invalid');
            const next = (s.stock[c.aggregate_id] || 0) + p.delta;
            if (next < 0) fail('insufficient_stock', 'stock cannot become negative');
            s.stock[c.aggregate_id] = next; return { quantity: next };
        }
        case 'recipe.set':
            if (!Array.isArray(p.parts)) fail('invalid_recipe', 'recipe parts are required');
            p.parts.forEach((x) => quantity(x.quantity, 'recipe quantity'));
            s.recipes[c.aggregate_id] = clone(p.parts); return s.recipes[c.aggregate_id];
        case 'customer.upsert': {
            const old = s.customers[c.aggregate_id];
            s.customers[c.aggregate_id] = Object.assign({}, old || { balance_cents: 0, ledger: [] }, clone(p), {
                balance_cents: old ? old.balance_cents : 0, ledger: old ? old.ledger : [],
            });
            return s.customers[c.aggregate_id];
        }
        case 'khata.debit': {
            if (p.business_date && s.cash_days[p.business_date] && s.cash_days[p.business_date].closed) fail('business_day_closed', 'business date is closed');
            const customer = s.customers[c.aggregate_id]; if (!customer) fail('not_found', 'customer does not exist');
            const amount = cents(p.amount_cents, 'amount'); if (!amount) fail('invalid_money', 'amount must be positive');
            customer.ledger.push({ type: 'debit', amount_cents: amount, reference: p.reference, at_ms: c.at_ms });
            customer.balance_cents += amount; return { balance_cents: customer.balance_cents };
        }
        case 'wasooli.record': {
            if (p.business_date && s.cash_days[p.business_date] && s.cash_days[p.business_date].closed) fail('business_day_closed', 'business date is closed');
            const customer = s.customers[c.aggregate_id]; if (!customer) fail('not_found', 'customer does not exist');
            const amount = cents(p.amount_cents, 'amount');
            if (!amount || amount > customer.balance_cents) fail('exceeds_outstanding', 'wasooli exceeds outstanding balance');
            customer.ledger.push({ type: 'wasooli', amount_cents: amount, reference: p.reference, at_ms: c.at_ms });
            customer.balance_cents -= amount; return { balance_cents: customer.balance_cents };
        }
        case 'refund.record': {
            const order = s.orders[p.order_id]; if (!order || order.status !== 'settled') fail('invalid_refund', 'settled original order is required');
            if (s.cash_days[order.business_date] && s.cash_days[order.business_date].closed) fail('business_day_closed', 'original business date is closed');
            const amount = cents(p.amount_cents, 'amount');
            order.refunded_cents = (order.refunded_cents || 0) + amount;
            if (order.refunded_cents > order.totals.total_cents) fail('refund_exceeded', 'refund exceeds original total');
            if (p.method === 'khata') {
                if (!order.payment_snapshot || order.payment_snapshot.method !== 'credit') {
                    fail('invalid_refund', 'khata refund requires a credit-paid original');
                }
                const customer = s.customers[p.customer_id];
                if (!customer || customer.balance_cents < amount) fail('invalid_refund', 'customer khata cannot be refunded');
                customer.ledger.push({ type: 'refund', amount_cents: amount, reference: p.order_id, at_ms: c.at_ms });
                customer.balance_cents -= amount;
            }
            (p.line_ids || []).forEach((id) => {
                const line = order.lines.find((x) => x.id === id);
                if (line && line.consumed && !line.restored) {
                    line.recipe_snapshot.forEach((part) => { s.stock[part.stock_id] = (s.stock[part.stock_id] || 0) + part.quantity * line.quantity; });
                    line.restored = true;
                }
            });
            return { refunded_cents: order.refunded_cents };
        }
        case 'cash.open':
            if (s.cash_days[p.business_date]) fail('already_exists', 'cash day already exists');
            s.cash_days[p.business_date] = { opening_cents: cents(p.opening_cents, 'opening'), expenses: [], closed: false };
            return s.cash_days[p.business_date];
        case 'cash.expense': {
            const day = s.cash_days[p.business_date]; if (!day) fail('not_found', 'cash day does not exist');
            if (day.closed) fail('business_day_closed', 'business date is closed');
            day.expenses.push({ id: c.aggregate_id, amount_cents: cents(p.amount_cents, 'amount'), note: p.note || '', at_ms: c.at_ms });
            return day.expenses[day.expenses.length - 1];
        }
        case 'cash.close': {
            const day = s.cash_days[p.business_date]; if (!day) fail('not_found', 'cash day does not exist');
            if (day.closed) fail('business_day_closed', 'business date is already closed');
            if (Object.values(s.orders).some((o) => o.business_date === p.business_date && ['open','held','preparing','ready'].includes(o.status))) fail('open_orders', 'business date has open orders');
            day.closed = true; day.closed_at_ms = c.at_ms; day.counted_cents = cents(p.counted_cents, 'counted');
            return day;
        }
        case 'staff.start':
            if (s.staff_sessions[c.aggregate_id] && !s.staff_sessions[c.aggregate_id].ended_at_ms) fail('already_exists', 'staff session is already active');
            s.staff_sessions[c.aggregate_id] = { id: c.aggregate_id, user_id: p.user_id,
                permissions: clone(p.permissions), started_at_ms: c.at_ms }; return s.staff_sessions[c.aggregate_id];
        case 'staff.end': {
            const session = s.staff_sessions[c.aggregate_id]; if (!session || session.ended_at_ms) fail('not_found', 'active staff session does not exist');
            session.ended_at_ms = c.at_ms; return session;
        }
        case 'print.enqueue':
            if (s.print_queue[c.aggregate_id]) fail('already_exists', 'print job already exists');
            s.print_queue[c.aggregate_id] = { status: 'queued', document: clone(p.document), attempts: 0 }; return s.print_queue[c.aggregate_id];
        case 'print.claim': {
            const job = s.print_queue[c.aggregate_id];
            if (!job || job.status !== 'queued' || job.local_only === true) fail('claim_conflict', 'print job is not claimable');
            job.status = 'claimed'; job.claimed_by = c.scope.device_id; job.claim_token = p.claim_token; job.attempts++; return job;
        }
        case 'print.complete': case 'print.fail': {
            const job = s.print_queue[c.aggregate_id];
            const parent=job?.local_only && s.orders[job.parent_order_id || job.order_id];
            if (parent?.lines?.[0]?.held_offer) {
                held.authorized(this,s,c.scope,parent.business_date,parent,'print');
                held.check(c.type==='print.complete' &&
                    (job.print_phase==='transport_started' || p.receipt_reference!=null));
            }
            if (p.receipt_reference!=null || p.kitchen_received!=null) {
                const id=job?.parent_order_id || job?.order_id;
                held.check(c.type==='print.complete' && p.kind==='kot' && p.kitchen_received===true &&
                    typeof p.receipt_reference==='string' && /^[^\x00-\x1f\x7f]{3,80}$/u.test(p.receipt_reference) &&
                    p.receipt_reference.trim()===p.receipt_reference && p.order_id===job?.order_id &&
                    this.missingOfferTickets(id,c.scope).includes(p.order_id));
                job.status='completed'; job.completed_at_ms=c.at_ms;
                delete job.claim_token; delete job.claimed_by;
                return job;
            }
            if (!job || job.status !== 'claimed' || job.claim_token !== p.claim_token || job.claimed_by !== c.scope.device_id) {
                fail('claim_conflict', 'print job claim does not match');
            }
            // Local-only KOT jobs reach this ONLY as the durable acknowledgement
            // to the cloud: print.complete = the kitchen really has the slip
            // (cloud stamps the lines); print.fail{terminal:true} = the shop PC
            // gives the slip back (cloud prints it through its own KOT path).
            // Retryable local failures never come here (finishLocalPrint).
            if (job.local_only === true) {
                if (c.type==='print.fail' && this.holdRejected(job.order_id)) {
                    fail('parent_hold_rejected','Do not hand a rejected order to another printer.');
                }
                if (p.kind !== 'kot' || String(p.order_id || '') !== String(job.order_id || '')) {
                    fail('invalid_command', 'local kot acknowledgement must name its order');
                }
                if (c.type === 'print.fail' && p.terminal !== true) fail('invalid_command', 'local kot jobs only fail terminally');
            }
            const terminal = c.type === 'print.fail' && p.terminal === true;
            job.status = c.type === 'print.complete' ? 'completed' : (terminal ? 'failed' : 'queued');
            job.completed_at_ms = c.type === 'print.complete' ? c.at_ms : null;
            if (terminal) { job.failed_at_ms = c.at_ms; job.last_error = p.error == null ? 'print_failed' : String(p.error).slice(0, 240); }
            delete job.claim_token; delete job.claimed_by; return job;
        }
        default: fail('invalid_command_type', 'unsupported command');
        }
    }

    _kitchenPending(order,receipts) {
        if (order.lines?.[0]?.held_offer) {
            return !receipts.has(order.kot_job_id) || !!(order.stop_ticket &&
                (!order.offer_received || !receipts.has(order.correction_job_id) ||
                (order.replacement_ticket && !receipts.has('kot:'+order.replacement_ticket))));
        }
        if (!order.addition_job_id && !order.correction_job_id) return false;
        if (!receipts.has(order.kot_job_id)) return true;
        if (order.correction_job_id) return !receipts.has(order.correction_job_id);
        return order.lines.slice(1).some(line=>!receipts.has(KOT_JOB_PREFIX+line.line_id));
    }

    _kitchenReceipts(state) {
        const receipts = new Set();
        for (const event of state.events) {
            if (event.type !== 'print.completed' || event.payload?.data?.kind !== 'kot') continue;
            const job = state.print_queue[event.aggregate_id];
            if (job?.status === 'completed' && job.order_id === event.payload.data.order_id &&
                this.eventStore.outboxState(event.id)?.state !== 'rejected') receipts.add(event.aggregate_id);
        }
        return receipts;
    }

    // A scoped cashier view is valid for one encrypted projection only.
    cashierGeneration() { return this.state.generation ?? 0; }

    restaurantFence() {
        const fence = this.state.settings?.counter_fence;
        return fence && {restaurant: fence.restaurant, journal: fence.journal};
    }

    // Drafts are private to a counter actor, never part of LAN snapshots,
    // cloud events, reservations, stock, cash, printed tickets or sales.
    snapshot() {
        const {counterDrafts, ...visible} = this.state;
        const copy=clone(visible);
        let receipts;
        for (const order of Object.values(copy.orders)) {
            if (order.status !== 'open' || (!order.addition_job_id && !order.correction_job_id && !order.lines?.[0]?.held_offer)) continue;
            receipts ??= this._kitchenReceipts(this.state);
            order.kitchen_pending = this._kitchenPending(order,receipts);
        }
        for (const event of this.state.events) {
            if ((event.type!=='order.held' && !['order.line.add','order.line.correct'].includes(event.payload?.command_type)) ||
                this.eventStore.outboxState(event.id)?.state!=='rejected') continue;
            const key=event.aggregate_id;
            if (copy.orders[key]) copy.orders[key].reconciliation_required='hold_rejected';
            for (const job of Object.values(copy.print_queue)) {
                if (job?.local_only && (job.parent_order_id === key ||
                    (event.type === 'order.held' && job.order_id === key))) job.parent_rejected = true;
            }
        }
        return copy;
    }

    counterDraft(scope, request) {
        if (!scope || !sameAuthority(this.scope,scope)) fail('scope_mismatch','Different counter outlet');
        return this._locked(()=>{
            this._authorize({type:'order.hold',scope});
            const state = this.state;
            const key = JSON.stringify([scope.company_id,scope.branch_id,scope.device_id,scope.user_id,request.terminal]);
            const prior = state.counterDrafts?.[key];
            if (request.op === 'status') return prior ? {id:prior.id, saved:prior.saved, size:prior.items.length} : null;
            if (!['read','save','clear'].includes(request.op) ||
                !/^[a-zA-Z0-9][a-zA-Z0-9._:-]{15,63}$/.test(request.id || '') ||
                (prior && prior.id !== request.id)) fail('draft_conflict','Check existing counter draft');
            const next = clone(state);
            next.counterDrafts ||= {};
            if (request.op === 'clear') {
                if (!prior) return null;
                delete next.counterDrafts[key];
            } else {
                const value = request.op === 'read' ? prior : request;
                if (!value || state.orders[value.id] || state.sales[value.id] ||
                    state.command_results['order-hold:'+value.id] ||
                    value.reporting !== state.settings?.pra_reporting_enabled ||
                    value.day !== request.day || !/^\d{4}-\d\d-\d\d$/.test(value.day) ||
                    state.cash_days[value.day]?.closed || !['takeaway','dine_in','delivery'].includes(value.kind) ||
                    !Array.isArray(value.items) || !value.items.length || value.items.length > 100 ||
                    (prior && request.op==='read' && (this.now()<prior.saved || this.now()-prior.saved>43200000))) {
                    fail('draft_conflict','Draft requires reconciliation');
                }
                // A delivery draft isn't a rider assignment, collection, KOT
                // or order. Only the same actor can read the contact details.
                const delivery = value.kind==='delivery' || value.items.some(row=>row.fulfillment==='delivery');
                if (!delivery && (value.address || value.collection || value.charge) ||
                    value.address != null && (typeof value.address!=='string' || value.address.length>500) ||
                    value.collection != null && !['counter','rider'].includes(value.collection) ||
                    value.charge != null && (!Number.isSafeInteger(value.charge) || value.charge<0 || value.charge>9999999)) {
                    fail('draft_conflict','Check delivery details');
                }
                let contact=null;
                if (value.contact) {
                    const {id,name,phone}=value.contact;
                    if (!delivery || typeof name!=='string' || name.length>150 ||
                        typeof phone!=='string' || phone.length>40) fail('draft_conflict','Check contact');
                    if (id!=null) {
                        const customer=state.customers?.[id];
                        if (!/^[1-9][0-9]*$/.test(String(id)) || !customer || String(customer.id)!==String(id) ||
                            customer.company_id!=null && String(customer.company_id)!==String(scope.company_id) ||
                            customer.deleted_at || [0,'0',false].includes(customer.is_active) ||
                            String(customer.name||'')!==name || String(customer.phone||'')!==phone) {
                            fail('customer_conflict','Review customer details before restoring');
                        }
                    }
                    contact={id,name,phone};
                    if (id!=null && value.address && value.address===state.customers[id].address) {
                        contact.address=value.address;
                    }
                }
                const items = value.items.map(row=>{
                    const item=state.catalog?.products?.find(p=>String(p.id)===String(row.id));
                    if (!item || item.deleted_at || [0,'0',false].includes(item.is_active) ||
                        [0,'0',false].includes(item.active) || !Number.isInteger(row.qty) || row.qty<1 || row.qty>999 ||
                        !Number.isSafeInteger(row.cents) || row.cents<0 || item.price == null ||
                        Math.round(Number(item.price)*100)!==row.cents || typeof row.note!=='string' || row.note.length>500) {
                        fail('draft_catalog_conflict','Refresh the menu and check the original items');
                    }
                    if (row.fulfillment!=null && !['dine_in','takeaway','delivery'].includes(row.fulfillment)) {
                        fail('draft_conflict','Unknown service mode');
                    }
                    return {id:String(item.id),qty:row.qty,cents:row.cents,note:row.note,fulfillment:row.fulfillment||null};
                });
                if (typeof value.notes!=='string' || value.notes.length>1000) fail('draft_conflict','Check kitchen notes');
                if (request.op==='read') return {...clone(prior),contact};
                next.counterDrafts[key]={id:value.id,day:value.day,kind:value.kind,reporting:value.reporting,
                    items,notes:value.notes,saved:this.now(),contact,address:value.address||'',
                    charge:value.charge||0,collection:value.collection||null};
            }
            next.generation=(next.generation||0)+1;
            this._commitStateOnly(next,'counter-draft');
            return request.op==='save' ? {id:request.id,saved:next.counterDrafts[key].saved,size:request.items.length} : null;
        });
    }
    events(afterSequence, limit) {
        const after = Number.isInteger(afterSequence) ? afterSequence : 0;
        return clone(this.state.events.filter((e) => e.sequence > after).slice(0, Number.isInteger(limit) ? limit : 100));
    }
    nextIdentity(namespace) {
        if (typeof namespace !== 'string' || !namespace) fail('invalid_identity', 'identity namespace is required');
        return this._locked(() => {
            const next = clone(this.state);
            next.identities[namespace] = (next.identities[namespace] || 0) + 1;
            this._persist(next); this.state = next; return next.identities[namespace];
        });
    }

    // ── Local-only print queue (offline KOT) ─────────────────────────────
    // These jobs are created by order.hold (payload.kot_document) and drained
    // by the agent's own printer on the shop PC. Claim and retryable failure
    // are NOT domain commands (an outbox event per paper-out retry would be
    // noise). Only the OUTCOME is durable: print.complete (kitchen has the
    // slip → cloud stamps the lines) or print.fail{terminal} (handed back →
    // cloud prints). The cloud opened the handoff from the order.held event.
    // Consult the durable terminal result, independently of printer state.
    // In particular null hold_synced_at_ms is not proof that a Hold is pending.
    holdRejected(orderId) {
        const parent = this.state.print_queue[KOT_JOB_PREFIX + orderId]?.parent_order_id || orderId;
        return (this.state.events || []).some(event =>
            (event.type === 'order.held' || ['order.line.add','order.line.correct'].includes(event.payload?.command_type)) &&
            String(event.aggregate_id) === String(parent) && this.eventStore.outboxState(event.id)?.state === 'rejected');
    }
    localPrintJobs(nowMs) {
        const now = Number.isFinite(nowMs) ? nowMs : this.now();
        return Object.entries(this.state.print_queue || {})
            .filter(([, job]) => job && job.local_only === true && job.status === 'queued' &&
                Number(job.next_attempt_at_ms || 0) <= now && !this.holdRejected(job.order_id))
            .map(([id, job]) => Object.assign({ id }, clone(job), { hold_synced_at_ms: this._holdSyncedAtMs(job) }));
    }
    // When did the cloud accept the order.held event that created this local
    // KOT job? A non-rejected null is pending (internet down: the shop PC is
    // the only printer there is, keep retrying). A number = the cloud knows the
    // order since then, and after the handoff window it prints the slip itself
    // — so the drain must stop and hand the job back (print.fail terminal).
    _holdSyncedAtMs(job) {
        if (!job || !job.order_id) return null;
        const held = (this.state.events || []).find((event) =>
            event && (job.parent_order_id
                ? ['order.line.add','order.line.correct'].includes(event.payload.command_type) && event.aggregate_id === job.parent_order_id &&
                    event.revision === (job.parent_revision || 2)
                : event.type === 'order.held' && String(event.aggregate_id) === String(job.order_id)));
        if (!held) return Number(job.queued_at_ms || 0) || null; // compacted away = old = treat as long synced
        const outbox = this.eventStore && typeof this.eventStore.outboxState === 'function'
            ? this.eventStore.outboxState(held.id) : null;
        if (!outbox) return Number(job.queued_at_ms || 0) || null;
        return outbox.state === 'sent' ? Number(outbox.updated_at_ms) || null : null;
    }
    // Claim token + revision needed to issue the print.complete / print.fail
    // acknowledgement command for a claimed local job.
    localPrintAckInput(jobId) {
        const job = (this.state.print_queue || {})[jobId];
        if (!job || job.local_only !== true || job.status !== 'claimed') return null;
        return { claim_token: job.claim_token, order_id: job.order_id,
            expected_revision: this.state.revisions[jobId] || 0 };
    }
    // A claim alone never touched the printer. After a process restart it can
    // safely return to the queue. Once transport began the outcome is unknown:
    // preserve the claim and ask the cloud to show Action Required instead of
    // silently reprinting a possible kitchen slip.
    interruptedLocalPrints() {
        return this._locked(() => {
            const next = clone(this.state);
            let changed = false;
            const uncertain = [];
            for (const [id, job] of Object.entries(next.print_queue || {})) {
                if (!job || job.local_only !== true || job.status !== 'claimed' ||
                    job.print_process_id === this.printProcessId) continue;
                if (job.print_phase === 'claimed') {
                    job.status = 'queued';
                    job.next_attempt_at_ms = this.now();
                    job.last_error = 'interrupted_before_printer_transport';
                    delete job.claim_token; delete job.claimed_by;
                    delete job.claimed_at_ms; delete job.print_phase; delete job.print_process_id;
                    changed = true;
                } else {
                    uncertain.push({ id, order_id: job.order_id });
                }
            }
            if (changed) { this._persist(next); this.state = next; }
            return uncertain;
        });
    }
    markLocalPrintTransport(jobId, claimToken) {
        return this._locked(() => {
            const next = clone(this.state);
            const job = next.print_queue[jobId];
            if (!job || job.local_only !== true || job.status !== 'claimed' ||
                job.claim_token !== claimToken || job.print_process_id !== this.printProcessId) {
                fail('claim_conflict', 'local print job claim does not match');
            }
            if (this.holdRejected(job.order_id)) fail('parent_hold_rejected','Check the rejected original before printing.');
            if (job.print_phase !== 'claimed') fail('claim_conflict','Transport may already have started.');
            job.print_phase = 'transport_started';
            this._persist(next); this.state = next;
        });
    }
    claimLocalPrint(jobId, deviceId, listedAttempts) {
        if (typeof jobId !== 'string' || !jobId) fail('invalid_print_job', 'print job id is required');
        return this._locked(() => {
            const next = clone(this.state);
            const job = next.print_queue[jobId];
            if (!job || job.local_only !== true) fail('not_found', 'local print job does not exist');
            // A previous batch may have yielded to another drain. Do not
            // consume a newly requeued attempt using an old ready-list entry.
            if (job.status !== 'queued' || (listedAttempts != null && listedAttempts !== (job.attempts || 0))) {
                fail('claim_conflict', 'local print job is not claimable');
            }
            if (this.holdRejected(job.order_id)) fail('parent_hold_rejected','Check the rejected original before printing.');
            // Capture current routing and handoff under the same barrier as
            // the claim. They are ephemeral, never frozen into print_queue.
            const context = {
                hold_synced_at_ms: this._holdSyncedAtMs(job),
                print_settings: { ...clone((next.settings && next.settings.print) || {}), kot_paper: job.kot_paper || null },
            };
            job.status = 'claimed'; job.claimed_by = deviceId == null ? null : String(deviceId);
            job.claim_token = crypto.randomBytes(16).toString('hex');
            job.claimed_at_ms = this.now(); job.attempts = (job.attempts || 0) + 1;
            job.print_phase = 'claimed'; job.print_process_id = this.printProcessId;
            this._persist(next); this.state = next;
            return Object.assign({ id: jobId }, clone(job), context);
        });
    }
    finishLocalPrint(jobId, claimToken, ok, error) {
        if (typeof jobId !== 'string' || !jobId) fail('invalid_print_job', 'print job id is required');
        return this._locked(() => {
            const next = clone(this.state);
            const job = next.print_queue[jobId];
            if (!job || job.local_only !== true || job.status !== 'claimed' || job.claim_token !== claimToken) {
                fail('claim_conflict', 'local print job claim does not match');
            }
            delete job.claim_token; delete job.claimed_by;
            delete job.print_phase; delete job.print_process_id;
            if (ok) {
                job.status = 'completed'; job.completed_at_ms = this.now(); job.last_error = null;
            } else {
                // Printer off / paper out: keep the slip, retry with backoff — the
                // kitchen must still get it once the printer answers again.
                const step = Math.min(Math.max(job.attempts, 1) - 1, KOT_RETRY_BACKOFF_MS.length - 1);
                job.status = 'queued'; job.last_error = error == null ? 'print_failed' : String(error).slice(0, 240);
                job.next_attempt_at_ms = this.now() + KOT_RETRY_BACKOFF_MS[step];
            }
            this._persist(next); this.state = next;
            return Object.assign({ id: jobId }, clone(job));
        });
    }
    close() { this.key.fill(0); }
}

module.exports = { LocalCoreDomain, DomainEngine: LocalCoreDomain, DOMAIN_STATE_FILE: FILE, KOT_JOB_PREFIX };
