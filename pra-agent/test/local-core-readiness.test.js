'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { snapshotReadiness, localCoreReadinessStatus, pairingReadinessGate } = require('../src/local-core/readiness');

function snapshot(overrides) {
  return Object.assign({
    bootstrap: { revision: 7, hash: 'a'.repeat(64) },
    catalog: { products: [{ id: 'product-1', name: 'Tea' }], taxes: [] },
    settings: { allowed_actions: ['order.hold'], print: { silent_print_enabled: false } },
  }, overrides || {});
}

test('never advertises readiness before an authenticated catalog snapshot exists', () => {
  assert.equal(snapshotReadiness(null, []).status, 'snapshot_required');
  assert.equal(snapshotReadiness({ bootstrap: { revision: 1, hash: 'a'.repeat(64) } }, []).status, 'snapshot_incomplete');
  assert.equal(snapshotReadiness(snapshot({ catalog: { products: [], taxes: [] } }), []).status, 'menu_unavailable');
});

test('requires the server permission snapshot and preserves a no-printer online-default shop', () => {
  const noPermissions = snapshot({ settings: { allowed_actions: [], print: { silent_print_enabled: false } } });
  assert.equal(snapshotReadiness(noPermissions, []).status, 'permissions_unavailable');

  const result = snapshotReadiness(snapshot(), []);
  assert.equal(result.ready, true);
  assert.deepEqual(result.checks, { snapshot: true, menu: true, taxes: true, permissions: true, printers: true });
});

test('configured kitchen and counter queues must both exist in the Windows inventory', () => {
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true,
    kot_printer: 'Kitchen 80mm',
    counter_kot_enabled: true,
    counter_kot_printer: 'Counter 80mm',
  } } });
  assert.equal(snapshotReadiness(configured, []).status, 'printer_unavailable');
  assert.equal(snapshotReadiness(configured, [{ name: 'Kitchen 80mm' }]).status, 'printer_unavailable');
  assert.equal(snapshotReadiness(configured, [{ name: 'KITCHEN 80MM' }, { Name: 'Counter 80mm' }]).ready, true);
});

test('an enabled print policy cannot silently omit its assigned queues', () => {
  const incomplete = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true,
    kot_printer: '',
    counter_kot_enabled: false,
  } } });
  assert.equal(snapshotReadiness(incomplete, [{ name: 'Windows Default' }]).status, 'printer_configuration_incomplete');
});

test('a running listener is not advertised ready until store, scope, snapshot and printers pass', () => {
  const base = {
    offlineMode: true, runtimeActive: true, scope: { company_id: '1', branch_id: '2' },
    coreTlsEnabled: true, listenerRunning: true, journal: { read_only: false, storage_full: false },
    printers: [],
  };
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: null }).status, 'snapshot_required');
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: snapshot() }).status, 'listener_running');
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: snapshot() }).ready, true);
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: snapshot(), listenerRunning: false }).status, 'listener_unavailable');
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: snapshot(), scope: null }).status, 'cashier_login_required');
});

test('pairing payload stays fail-closed when the renderer button is bypassed', () => {
  assert.deepEqual(pairingReadinessGate(null), { allowed: false, error: 'core_tls_unavailable' });
  assert.deepEqual(pairingReadinessGate({ ready: false, status: 'snapshot_required' }),
    { allowed: false, error: 'snapshot_required' });
  assert.deepEqual(pairingReadinessGate({ ready: true, status: 'listener_running' }),
    { allowed: true, error: null });
});
