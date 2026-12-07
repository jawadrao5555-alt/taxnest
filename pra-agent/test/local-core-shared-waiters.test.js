'use strict';

const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { LocalCoreDomain } = require('../src/local-core/domain-engine');

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'shared-waiters-'));
const key = crypto.createHash('sha256').update('shared-waiters').digest();
const secret = Buffer.alloc(32, 7).toString('base64url');
const rootScope = { company_id: 'co', branch_id: 'br', device_id: 'pc', user_id: 'owner' };
function authority(id, scope, owner, permissions, role) {
    const actions = permissions || (owner ? ['*'] : ['order.hold']);
    return { lease_id: id, token: 'opaque-shared-waiter-lease-' + id, signing_secret: secret,
        next_sequence: 1, prev_hash: '0'.repeat(64), allowed_actions: actions,
        permissions: actions, expires_at_ms: Date.now() + 60000, scope, owner: !!owner,
        role: role || (owner ? 'owner' : 'waiter') };
}
let serial = 0;
function command(scope, type, aggregate, revision, payload) {
    return { v: 1, id: 'shared-command-' + (++serial), type, aggregate_id: aggregate,
        expected_revision: revision, at_ms: Date.now() + serial, scope, payload: payload || {} };
}
function orderSnapshot(orderId, tableId) {
    return {
        order_id: orderId, business_date: '2026-09-03',
        order_type: tableId == null ? 'takeaway' : 'dine_in',
        catalog_revision: 1, table_id: tableId == null ? null : String(tableId),
        table_revision: tableId == null ? null : 2,
        table_snapshot: tableId == null ? null : { id: String(tableId), revision: 2, table_number: '7' },
        lines: [{
            line_id: 'line-' + orderId, product_id: 'tea', product_revision: 3,
            name: 'Tea', quantity: 1, unit_price_cents: 100,
            tax_snapshot: { rate_basis_points: 0 }, recipe_snapshot: [],
            deal_snapshot: [], direct_consumption_snapshot: [],
        }],
        totals: { subtotal_cents: 100, tax_cents: 0, discount_cents: 0, total_cents: 100 },
    };
}

try {
    const domain = new LocalCoreDomain({
        dataDir: dir, encryptionKey: key, authorityScope: rootScope,
        authority: authority(1, rootScope, true), allowAuthorityRotation: true,
    });
    domain.importSnapshot({
        schema: 'local-core.snapshot.v1', revision: 1, scope: rootScope,
        payload: {
            catalog: { revision: 1, products: [{ id: 'tea', revision: 3, name: 'Tea' }],
                ingredients: [], tables: [
                    { id: '7', revision: 2, table_number: '7' },
                    { id: '8', revision: 2, table_number: '8' },
                    { id: '9', revision: 2, table_number: '9' },
                ] },
            orders: {}, sales: {}, tables: {}, stock: {}, recipes: {}, customers: {},
            cash_days: {}, staff_sessions: {}, settings: {},
        },
        hash: 'b'.repeat(64),
    });
    const waiterA = { company_id: 'co', branch_id: 'br', device_id: 'tablet-a', user_id: 'waiter-a' };
    const waiterB = { company_id: 'co', branch_id: 'br', device_id: 'tablet-b', user_id: 'waiter-b' };
    domain.registerActorSession(authority(2, waiterA, false));
    domain.registerActorSession(authority(3, waiterB, false));
    domain.execute(command(waiterB, 'order.hold', 'order-b', 0, {
        order_snapshot: orderSnapshot('order-b', null),
    }));
    domain.execute(command(waiterA, 'order.hold', 'order-a', 0, {
        order_snapshot: orderSnapshot('order-a', '7'),
    }));
    assert.throws(() => domain.execute(command(waiterB, 'order.hold', 'order-b-race', 0, {
        order_snapshot: orderSnapshot('order-b-race', '7'),
    })),
        (error) => error && error.code === 'already_claimed');
    assert.strictEqual(domain.snapshot().tables['7'].order_id, 'order-a', 'one shared table has exactly one winner');
    assert.strictEqual(domain.snapshot().orders['order-b-race'], undefined,
        'losing atomic hold leaves no partial order');
    assert.throws(() => domain.execute(command(waiterA, 'order.cancel', 'order-a', 1)),
        (error) => error && error.code === 'permission_denied');
    const ids = domain.events(0, 100).map((event) => event.id);
    assert.strictEqual(new Set(ids).size, ids.length, 'shared-domain event IDs are globally unique');
    const actorUsers = new Set(domain.events(0, 100).map((event) => event.scope.user_id));
    assert.deepStrictEqual(Array.from(actorUsers).sort(), ['waiter-a', 'waiter-b'],
        'both waiter authorities append to one shared event sequence');

    const cashierA = { company_id: 'co', branch_id: 'br', device_id: 'counter-a', user_id: 'cashier-a' };
    const cashierB = { company_id: 'co', branch_id: 'br', device_id: 'counter-b', user_id: 'cashier-b' };
    const cashierPermissions = ['order.hold', 'order.settle', 'table.shift'];
    domain.registerActorSession(authority(4, cashierA, false, cashierPermissions, 'cashier'));
    domain.registerActorSession(authority(5, cashierB, false, cashierPermissions, 'cashier'));
    domain.execute(command(cashierA, 'order.hold', 'cash-table-order', 0, {
        order_snapshot: orderSnapshot('cash-table-order', '8'),
    }));
    domain.execute(command(cashierB, 'table.shift', 'cash-table-order', 1, {
        order_id: 'cash-table-order', source_table_id: '8', target_table_id: '9',
    }));
    assert.strictEqual(domain.snapshot().orders['cash-table-order'].table_id, '9',
        'a second authenticated cashier can move the shared open table order');
    assert.strictEqual(domain.snapshot().tables['8'], undefined);
    assert.strictEqual(domain.snapshot().tables['9'].order_id, 'cash-table-order');

    const delivery = orderSnapshot('cash-delivery-order', null);
    delivery.order_type = 'delivery';
    delivery.customer_snapshot = { id: 'customer-1', name: 'Synthetic Customer' };
    delivery.delivery_address = 'Synthetic QA address';
    domain.execute(command(cashierA, 'order.hold', 'cash-delivery-order', 0, {
        order_snapshot: delivery,
    }));
    domain.execute(command(cashierB, 'order.settle', 'cash-delivery-order', 1, {
        sale_snapshot: {
            order_id: 'cash-delivery-order', business_date: '2026-09-03',
            items: [{
                line_id: 'line-cash-delivery-order', product_id: 'tea', name: 'Tea', quantity: 1,
                unit_price_cents: 100, tax_snapshot: { rate_basis_points: 0 }, recipe_snapshot: [],
            }],
            totals: { subtotal_cents: 100, tax_cents: 0, discount_cents: 0, total_cents: 100 },
            payment: { method: 'cash', received_cents: 100 },
        },
    }));
    assert.strictEqual(domain.snapshot().orders['cash-delivery-order'].status, 'settled',
        'a second authenticated cashier settles the shared delivery order offline');
    assert.strictEqual(domain.eventStore.pending(100).filter(event =>
        event.payload.aggregate_id === 'cash-delivery-order' && event.type === 'order.settled').length, 1,
    'the shared cashier settlement creates one durable cloud event');
    assert.throws(() => domain.registerActorSession(authority(6, {
        ...cashierA, company_id: 'other-company',
    }, false, ['order.hold'], 'cashier')), (error) => error && error.code === 'scope_mismatch');
    domain.close();
    console.log('shared waiter authority tests passed');
} finally {
    fs.rmSync(dir, { recursive: true, force: true });
}
