'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { validWaiterAuthority } = require('../src/local-core/lan-tls');
const { currentPrinterInventory, snapshotReadiness, localCoreReadinessStatus, pairingReadinessGate } = require('../src/local-core/readiness');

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

test('a Windows queue explicitly set offline cannot make the assigned counter ready', () => {
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true,
    kot_printer: 'Kitchen',
    counter_kot_enabled: true,
    counter_kot_printer: 'Counter',
  } } });
  const kitchen = { name: 'Kitchen', workOffline: false };
  assert.equal(snapshotReadiness(configured, [kitchen, { name: 'Counter', workOffline: true }]).status,
    'printer_unavailable');
  assert.equal(snapshotReadiness(configured, [kitchen, { name: 'Counter', workOffline: false }]).ready, true);
});

test('serialized Windows offline flags block only the assigned queue until the next clean read', () => {
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen',
  } } });
  const online = { name: 'Kitchen', workOffline: false };
  for (const flag of [1, '1', 'true', ' TRUE ', 'True']) {
    for (const key of ['workOffline', 'WorkOffline']) {
      const blocked = { name: 'Kitchen', [key]: flag };
      for (const queues of [[blocked, online], [online, blocked]]) {
        assert.equal(snapshotReadiness(configured, queues).status, 'printer_unavailable');
      }
      assert.equal(snapshotReadiness(configured, [online, { name: 'Other', [key]: flag }]).ready, true);
    }
  }
  for (const flag of [0, '0', false, 'False', ' false ']) {
    assert.equal(snapshotReadiness(configured, [{ name: 'Kitchen', workOffline: flag }]).ready, true);
  }
});

test('numeric and serialized Windows offline status both block an assigned queue', () => {
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen',
  } } });
  for (const status of [7, '7', ' 7 ']) {
    for (const queue of [{ name: 'Kitchen', printerStatus: status, workOffline: false },
      { Name: 'Kitchen', PrinterStatus: status, WorkOffline: false }]) {
      const result = snapshotReadiness(configured, [queue, { name: 'Other', printerStatus: 3 }]);
      assert.equal(result.status, 'printer_unavailable');
      assert.equal(result.checks.printers, false);
    }
  }
  for (const status of [3, '3', undefined]) {
    assert.equal(snapshotReadiness(configured, [{ name: 'Kitchen', printerStatus: status }]).ready, true);
  }
});

test('conflicting inventory rows cannot advertise an assigned queue as ready in either order', () => {
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen',
  } } });
  const online = { name: 'Kitchen', printerStatus: 3 };
  for (const offline of [{ Name: ' KITCHEN ', WorkOffline: true }, { name: 'kitchen', printerStatus: '7' }]) {
    for (const queues of [[online, offline], [offline, online]]) {
      assert.equal(snapshotReadiness(configured, queues).status, 'printer_unavailable');
    }
  }
  assert.equal(snapshotReadiness(configured, [online, { name: 'Other', workOffline: true }]).ready, true);
  assert.equal(snapshotReadiness(configured, [online]).ready, true);
});

test('legacy saved KOT settings still validate the queue when the explicit silent-print flag is absent', () => {
  const legacyConfigured = snapshot({ settings: { allowed_actions: ['*'], print: {
    kot_printer: 'Legacy Kitchen', kot_printer_device: 'kitchen-agent',
  } } });
  const queue = { name: 'Legacy Kitchen', workOffline: false };
  assert.equal(snapshotReadiness(legacyConfigured, [], 'kitchen-agent').status, 'printer_unavailable');
  assert.equal(snapshotReadiness(legacyConfigured, [queue], 'counter-agent').status, 'printer_device_mismatch');
  assert.equal(snapshotReadiness(legacyConfigured, [queue], 'kitchen-agent').ready, true);

  const explicitlyManual = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: false, kot_printer: 'Retained old queue', kot_printer_device: 'other-agent',
  } } });
  assert.equal(snapshotReadiness(explicitlyManual, [], 'counter-agent').ready, true,
    'explicitly disabled automatic printing must preserve the manual/offline-order configuration');
});

test('a matching Windows queue on the wrong Agent cannot advertise offline KOT readiness', () => {
  const assignedElsewhere = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen', kot_printer_device: 'kitchen-agent',
  } } });
  const inventory = [{ name: 'Kitchen', workOffline: false }];
  const base = { offlineMode: true, runtimeActive: true,
    coreTlsEnabled: true, listenerRunning: true, waiterAuthorityReady: true, journal: {}, printers: inventory,
    snapshot: assignedElsewhere };
  assert.equal(localCoreReadinessStatus({ ...base,
    scope: { company_id: '1', branch_id: '2', device_id: 'counter-agent' },
  }).status, 'printer_device_mismatch');
  assert.equal(localCoreReadinessStatus({ ...base,
    scope: { company_id: '1', branch_id: '2', device_id: 'kitchen-agent' },
  }).ready, true);
  const splitCopy = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen', kot_printer_device: 'counter-agent',
    counter_kot_enabled: true, counter_kot_printer: 'Counter', counter_kot_printer_device: 'other-agent',
  } } });
  assert.equal(localCoreReadinessStatus({ ...base, snapshot: splitCopy,
    printers: [...inventory, { name: 'Counter' }],
    scope: { company_id: '1', branch_id: '2', device_id: 'counter-agent' },
  }).status, 'printer_device_mismatch');
});

test('LAN IPC refuses QR creation for denied, missing, stale or offline readiness evidence', async () => {
  const source = fs.readFileSync(path.join(__dirname, '../main.js'), 'utf8');
  const start = source.indexOf('function currentLocalCoreReadiness(');
  const end = source.indexOf("ipcMain.handle('lan-core-list-devices'", start);
  const configured = snapshot({ settings: { allowed_actions: ['*'], print: {
    silent_print_enabled: true, kot_printer: 'Kitchen',
  } } });
  const now = 1_000_000;
  const history = { health: 'online', lastChecked: now, printers: [{ name: 'Kitchen' }] };
  const handlers = new Map();
  let offerCount = 0;
  let scope = { company_id: '1', branch_id: '2', device_id: '1' };
  const settings = { enabled: true, coreTlsEnabled: true };
  const activeLease = { lease_id: 'fixture', token: 'fixture', role: 'waiter', chain: { signing_secret: 'fixture' },
    company_id: '1', branch_id: '2', device_id: '1', user_id: '4', permissions: ['order.hold'], expires_at: now + 1 };
  let waiter = activeLease;
  let current = configured;
  const context = vm.createContext({
    coreRuntime: { domain: { snapshot: () => current } },
    coreStartupError: null,
    currentCoreLanScope: () => scope,
    currentWaiterPairingAuthority: () => waiter,
    validWaiterAuthority,
    Date: { now: () => now },
    getLanSettings: () => settings,
    ipcMain: { handle: (name, handler) => handlers.set(name, handler) },
    lanInstance: () => ({ status: () => ({ running: true }) }),
    coreLanTls: { status: () => ({ running: true }) },
    coreLanInstance: () => { offerCount++; throw new Error('stop before generating a test offer'); },
    getPosSettings: () => ({ offlineMode: true }),
    getWindowsPrintHistory: () => history,
    currentPrinterInventory: data => currentPrinterInventory(data, now),
    localCoreReadinessStatus,
    pairingReadinessGate,
  });
  vm.runInContext(source.slice(start, end), context);
  const readiness = () => context.currentLocalCoreReadiness({ coreTlsEnabled: true }, { running: true });
  const status = handlers.get('get-lan-status');
  const pair = handlers.get('lan-core-pairing-payload');
  const denied = async reason => {
    assert.equal(status().offline_ready, false);
    const reply = await pair();
    assert.equal(reply.ok, false);
    assert.equal(reply.error, reason);
    assert.equal(reply.qr, undefined);
    assert.equal(offerCount, 0);
  };
  assert.equal(readiness().ready, true);
  for (const deniedLease of [null, { ...activeLease, expires_at: now }, { ...activeLease, revoked: true },
    { ...activeLease, branch_id: '3' }, { ...activeLease, device_id: '5' }]) {
    waiter = deniedLease;
    await denied('waiter_pairing_unavailable');
  }
  waiter = activeLease;
  scope = null;
  await denied('cashier_login_required');
  scope = { company_id: '1', branch_id: '2', device_id: '1' };
  current = null;
  await denied('snapshot_required');
  current = configured;
  history.lastChecked = now - 120_001;
  await denied('printer_unavailable');
  history.lastChecked = now;
  history.health = 'queue_unavailable';
  await denied('printer_unavailable');
  history.health = 'event_log_unavailable';
  history.printers[0].printerStatus = 7;
  await denied('printer_unavailable');
  delete history.printers[0].printerStatus;
  settings.enabled = false;
  await denied('core_tls_unavailable');
  settings.enabled = true;
  assert.equal(status().offline_ready, true);
  await pair();
  assert.equal(offerCount, 1);
  current = snapshot();
  history.health = 'unsupported';
  assert.equal(readiness().ready, true, 'manual printing needs no Windows queue proof');
});

test('a running listener is not advertised ready until store, scope, snapshot and printers pass', () => {
  const base = {
    offlineMode: true, runtimeActive: true, scope: { company_id: '1', branch_id: '2' },
    coreTlsEnabled: true, listenerRunning: true, waiterAuthorityReady: true, journal: { read_only: false, storage_full: false },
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

test('legacy printer inventory provides fresh idle queues without negative or stale proof', () => {
  const now = 1_000_000;
  const snapshotWithPrinter = snapshot({ settings: { allowed_actions: ['order.hold'],
    print: { silent_print_enabled: true, kot_printer: 'Kitchen' } } });
  const history = { health: 'printer_inventory_only', lastChecked: now, printers: [
    { name: 'Kitchen', workOffline: false, printerStatus: 3 },
  ] };
  assert.equal(snapshotReadiness(snapshotWithPrinter, currentPrinterInventory(history, now)).ready, true);
  for (const status of [undefined, 0, 1, 2, 6, 7]) {
    history.printers[0].printerStatus = status;
    assert.equal(snapshotReadiness(snapshotWithPrinter, currentPrinterInventory(history, now)).ready, false);
  }
  history.printers[0].printerStatus = 3;
  assert.equal(snapshotReadiness(snapshotWithPrinter, currentPrinterInventory(history, now + 120_001)).ready, false);
  history.health = 'queue_unavailable';
  assert.equal(snapshotReadiness(snapshotWithPrinter, currentPrinterInventory(history, now)).ready, false);
});
