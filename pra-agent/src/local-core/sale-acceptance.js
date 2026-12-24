'use strict';

const crypto = require('crypto');
const { MAX_PAYLOAD_BYTES } = require('./protocol');
const SCOPE_KEYS = ['company_id', 'branch_id', 'device_id', 'user_id'];

function sameScope(left, right) {
    return object(left) && object(right) && SCOPE_KEYS.every((key) =>
        String(left[key] || '') === String(right[key] || ''));
}

function fail(code, message) {
    const error = new Error(message);
    error.code = code;
    throw error;
}

function object(value) {
    return !!value && typeof value === 'object' && !Array.isArray(value);
}

function money(value) {
    const number = Number(value);
    if (!Number.isFinite(number) || number < 0 || number > 999999999 || Math.round(number * 100) !== number * 100) {
        fail('invalid_sale', 'invalid money value');
    }
    return number;
}

function createSaleAcceptance(options) {
    const opts = options || {};
    if (typeof opts.storeProvider !== 'function' || typeof opts.scopeProvider !== 'function' ||
        typeof opts.isAuthorized !== 'function') throw new Error('sale acceptance dependencies are required');

    return function accept(context, command, admittedCash = false) {
        if (!opts.isAuthorized(context)) return { ok: false, error: 'unauthorized' };
        const store = opts.storeProvider();
        if (!store) return { ok: false, error: 'core_disabled' };
        try {
            if (!object(command) || Buffer.byteLength(JSON.stringify(command), 'utf8') > MAX_PAYLOAD_BYTES) {
                fail('invalid_sale', 'sale command is invalid or too large');
            }
            const expected = opts.scopeProvider();
            const scope = command.scope;
            if (!sameScope(scope, expected)) {
                fail('scope_mismatch', 'sale scope does not match the authenticated desktop session');
            }
            const office = scope.branch_id === '0';
            const lease = office ? opts.leaseProvider?.() : null;
            if (office && (!admittedCash || command.payment_method !== 'cash' || lease?.head_office !== true ||
                !sameScope(scope,lease.scope) || !lease.token || !lease.lease_id ||
                !lease.allowed_actions?.includes('order.settle') || !(Date.parse(lease.expires_at) > Date.now()))) {
                fail('scope_mismatch', 'head office requires primary counter authorization');
            }
            if (!/^[1-9]\d*$/.test(String(scope.company_id)) ||
                (!office && !/^[1-9]\d*$/.test(String(scope.branch_id))) ||
                !/^[1-9]\d*$/.test(String(scope.user_id)) || !String(scope.device_id || '')) {
                fail('scope_mismatch', 'sale requires positive company, branch, user and device scope');
            }
            if (typeof command.offline_uuid !== 'string' ||
                !/^[A-Za-z0-9][A-Za-z0-9._:-]{15,63}$/.test(command.offline_uuid)) {
                fail('invalid_sale', 'offline_uuid is required');
            }
            if (!['cash', 'card'].includes(command.payment_method) || command.provisional ||
                command.inventory_enabled || (!command.pra_reporting_enabled && !(admittedCash && command.pra_reporting_enabled === false && command.payment_method === 'cash')) || command.order_type || command.customer_credit ||
                command.incoming_order_id || command.recalled_order_id || command.table_id ||
                command.online_payment_confirmed) {
                fail('unsupported_sale', 'sale is outside the Local Core immediate-sale slice');
            }
            if (!Array.isArray(command.items) || !command.items.length || command.items.length > 200) {
                fail('invalid_sale', 'sale items are required');
            }
            const items = command.items.map((line) => {
                if (!object(line) || typeof line.name !== 'string' || !line.name.trim() || line.name.length > 255 ||
                    !Number.isInteger(Number(line.quantity)) || Number(line.quantity) < 1 || Number(line.quantity) > 9999) {
                    fail('invalid_sale', 'invalid sale line');
                }
                const unitPrice = money(line.unit_price);
                const lineTotal = money(line.line_total);
                if (line.type === 'deal') fail('unsupported_sale', 'deal sales are not supported offline');
                if (Math.abs(lineTotal - Math.round(unitPrice * Number(line.quantity) * 100) / 100) > 0.001) {
                    fail('totals_mismatch', 'line snapshot does not add up');
                }
                return {
                    name: line.name.trim(), quantity: Number(line.quantity), unit_price: unitPrice,
                    line_total: lineTotal, type: line.type || 'product', item_id: line.item_id || null,
                    is_tax_exempt: !!line.is_tax_exempt, _manual: !!line._manual,
                };
            });
            const totals = command.totals;
            if (!object(totals)) fail('invalid_sale', 'totals snapshot is required');
            const subtotal = money(totals.subtotal);
            const discountAmount = money(totals.discount_amount);
            const taxAmount = money(totals.tax_amount);
            const totalAmount = money(totals.total_amount);
            const lineSubtotal = Math.round(items.reduce((sum, item) => sum + item.line_total, 0) * 100) / 100;
            if (Math.abs(lineSubtotal - subtotal) > 0.001 ||
                (!totals.tax_inclusive && Math.round(subtotal - discountAmount + taxAmount) !== totalAmount) ||
                (totals.tax_inclusive && Math.round(subtotal - discountAmount) !== totalAmount)) {
                fail('totals_mismatch', 'sale totals do not add up');
            }
            const idHash = crypto.createHash('sha256').update(command.offline_uuid).digest('hex').slice(0, 32);
            const id = 'sale-' + idHash;
            const idempotencyKey = 'sale:' + command.offline_uuid;
            const sale = {
                ...(admittedCash ? { counter_reporting: command.pra_reporting_enabled } : {}),
                offline_uuid: command.offline_uuid, payment_method: command.payment_method,
                items, totals, discount_type: command.discount_type,
                discount_value: money(command.discount_value || 0),
                cash_received: command.payment_method === 'cash' && command.cash_received != null
                    ? money(command.cash_received) : null,
                terminal_id: command.terminal_id || null,
                customer_id: Number.isSafeInteger(command.customer_id) && command.customer_id > 0 ? command.customer_id : null,
                customer_name: typeof command.customer_name === 'string' ? command.customer_name.slice(0, 255) : null,
                customer_phone: typeof command.customer_phone === 'string' ? command.customer_phone.slice(0, 40) : null,
            };
            const existing = store.findByIdempotency(idempotencyKey);
            if (existing) {
                if (existing.id !== id || !sameScope(existing.scope, scope) ||
                    ((admittedCash || existing.payload.sale?.counter_reporting !== undefined) &&
                    !require('util').isDeepStrictEqual(existing.payload.sale, sale))) {
                    fail('idempotency_conflict', 'offline_uuid was reused');
                }
                return { ok: true, status: 'duplicate', duplicate: true, event_id: existing.id,
                    receipt: existing.payload.receipt };
            }
            // Replay the original receipt above, but never allocate a second
            // number from either cashier window while the journal is sealed.
            const fence = store.counterFence;
            if (fence && (fence.blocked || !require('./counter-admission').tradingWindowOpen(fence, Date.now()) ||
                fence.company !== String(scope.company_id) ||
                fence.branch !== String(scope.branch_id) ||
                (command.business_date && command.business_date !== fence.day))) {
                fail('counter_frozen', 'Counter requires a current, open trading day.');
            }
            // Never let a stale full-price cart bypass an offer. An expired
            // snapshot still needs refresh. Replays above retain their price.
            if (fence?.offerProducts?.length || fence?.offerStarts?.length) {
                const offers = new Set([...(fence.offerProducts || []),
                    ...require('./counter-admission').offerBlocks(fence.offerStarts, Date.now())]);
                if (items.some(line => line.type === 'product' && offers.has(String(line.item_id)))) {
                    fail('offer_refresh_required', 'Refresh the offer online before payment.');
                }
            }
            const next = store.allocateLocalSaleSequence();
            const deviceFragment = crypto.createHash('sha256').update(String(scope.device_id)).digest('hex').slice(0, 8).toUpperCase();
            const receipt = {
                local_bill_number: 'DL-' + deviceFragment + '-' + String(next).padStart(6, '0'),
                total_amount: totalAmount, payment_method: command.payment_method,
                accepted_at: new Date(Number(command.occurred_at_ms) || Date.now()).toISOString(),
                label: admittedCash && !command.pra_reporting_enabled ? 'LOCAL / SYNC PENDING' : 'LOCAL / PRA PENDING',
            };
            const result = store.append({
                ...(office ? {scope_lease_id:lease.lease_id, scope_lease:lease.token} : {}),
                v: 1, id, idempotency_key: idempotencyKey, scope: {
                    company_id: String(scope.company_id), branch_id: String(scope.branch_id),
                    device_id: String(scope.device_id), user_id: String(scope.user_id),
                },
                type: 'sale.created', at_ms: Number(command.occurred_at_ms) || Date.now(),
                payload: { schema: 'pra.manual-immediate.v1', sale, receipt, local_sequence: next },
            });
            if (typeof opts.onAccepted === 'function') opts.onAccepted(result);
            return { ok: true, status: result.duplicate ? 'duplicate' : 'accepted_local',
                duplicate: !!result.duplicate, event_id: id, receipt: result.event.payload.receipt };
        } catch (error) {
            return { ok: false, error: error.code || 'invalid_sale' };
        }
    };
}

module.exports = { createSaleAcceptance };
