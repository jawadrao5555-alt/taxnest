'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createWindowsPrintMonitor, readWindowsPrintEvidence, statusFromWindows } = require('../src/windows-print-monitor');
const { physicalEvidenceNote, printHistoryLabels } = require('../src/windows-print-history-ui');
const { snapshotReadiness } = require('../src/local-core/readiness');

const session = { companyId: '7', serverUrl: 'https://example.invalid/api/agent', deviceUid: 'test-device' };
const kitchen = { id: 17, transaction_id: 41, restaurant_order_id: 62, type: 'kot', target_printer: 'Kitchen' };
const bill = { id: 18, transaction_id: 41, type: 'bill', target_printer: 'Counter' };

function fixture(t) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest-print-monitor-'));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  let now = 1000000;
  const data = { jobs: [], completed: [], cancelled: [], printers: [], logAvailable: true };
  const options = { directory, session, now: () => now += 31000, read: async () => data };
  return { options, data, monitor: createWindowsPrintMonitor(options) };
}

test('separate queues automatically complete each slip against its own Windows evidence', async t => {
  const { monitor, data } = fixture(t);
  const kotTag = monitor.begin(kitchen);
  const billTag = monitor.begin(bill);
  monitor.submitted(kotTag, { outcome: 'spool_accepted' });
  monitor.submitted(billTag, { outcome: 'spool_accepted' });
  data.jobs = [{ document: kotTag, printer: 'Kitchen', id: 501, flags: 0x40 }];
  data.completed = [{ document: billTag, printer: 'Counter', id: 502 }];
  await monitor.poll();
  assert.ok(monitor.snapshot().jobs.every(job => job.paperConfirmed === false));
  assert.deepEqual(monitor.snapshot().jobs.map(job => [job.jobId, job.state, job.windowsJobId]), [
    [18, 'completed', 502], [17, 'paper_out', 501],
  ]);
  data.jobs[0].flags = 0x10;
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[1].state, 'printing');
  data.jobs = [];
  data.completed.push({ document: kotTag, printer: 'Kitchen', id: 501 });
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[1].state, 'completed');
});

test('Windows completion never claims physical paper and uncertain reprint requires a tray check', () => {
  assert.equal(printHistoryLabels.completed, 'Windows reports completed');
  assert.equal(physicalEvidenceNote({ state: 'accepted', paperConfirmed: false }), 'Physical paper not confirmed.');
  for (const state of ['unknown', 'completed', 'cancelled']) {
    assert.match(physicalEvidenceNote({ state, paperConfirmed: false }), /Check the printer tray before reprinting\./);
  }
  assert.equal(physicalEvidenceNote({ state: 'completed', paperConfirmed: true }), '');
  assert.equal(physicalEvidenceNote({ state: 'pre_spool_failed', paperConfirmed: false }), '');
});

test('a vanished job, wrong queue, or reused Windows job ID cannot establish completion', async t => {
  const { monitor, data } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  data.jobs = [{ document: tag, printer: 'Kitchen', id: 23, flags: 0 }];
  await monitor.poll();
  data.jobs = [];
  data.completed = [
    { document: tag, printer: 'Counter', id: 23 },
    { document: tag, printer: 'Kitchen', id: 24 },
  ];
  data.logAvailable = false;
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
  assert.equal(monitor.snapshot().health, 'event_log_unavailable');
  assert.equal(monitor.snapshot().jobs[0].windowsJobId, 23);
});

test('history survives restart and is scoped to the paired company and device', async t => {
  const { monitor, data, options } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.stop();
  const restarted = createWindowsPrintMonitor(options);
  assert.equal(restarted.snapshot().jobs[0].state, 'unknown');
  data.completed = [{ document: tag, printer: 'Kitchen', id: 24 }];
  await restarted.poll();
  assert.equal(restarted.snapshot().jobs[0].state, 'completed');
  for (const changed of [{ companyId: '8' }, { deviceUid: 'different' }]) {
    const other = createWindowsPrintMonitor({ ...options, session: { ...session, ...changed } });
    assert.deepEqual(other.snapshot().jobs, []);
  }
  assert.equal(createWindowsPrintMonitor({ ...options, session: {} }), null);
});

test('queue probe failure preserves last evidence and skipped jobs are never labeled Windows-complete', async t => {
  const { options, data } = fixture(t);
  let fail = false;
  const monitor = createWindowsPrintMonitor({
    ...options, read: async () => {
      if (fail) throw new Error('Queue service unavailable');
      return data;
    },
  });
  const tag = monitor.begin(kitchen);
  monitor.submitted(monitor.begin(bill), { outcome: 'no_document' });
  data.jobs = [{ document: tag, printer: 'Kitchen', id: 501, flags: 0x20 }];
  data.printers = [{ Name: 'Kitchen' }];
  assert.equal(monitor.snapshot().printerInventoryAvailable, false);
  await monitor.poll();
  assert.equal(monitor.snapshot().printerInventoryAvailable, true);
  fail = true;
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'queue_unavailable');
  assert.equal(monitor.snapshot().printerInventoryAvailable, false);
  assert.equal(monitor.snapshot().printers[0].name, 'Kitchen');
  assert.deepEqual(monitor.snapshot().jobs.map(job => job.state), ['no_document', 'offline']);
  assert.equal(statusFromWindows({ state: 'queued' }, null, { flags: 0x2 | 0x80 }), 'printer_error');
  assert.equal(statusFromWindows({ state: 'queued' }, null, { flags: 0x80 }), 'completed');
  assert.equal(statusFromWindows({ state: 'queued' }, null, { flags: 0x100 }), 'unknown');
  fail = false;
  data.logAvailable = false;
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'event_log_unavailable');
  assert.equal(monitor.snapshot().printerInventoryAvailable, true);
});

test('stale Windows printer inventory cannot authorize offline LAN pairing', async t => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest-print-freshness-'));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  let clock = 1000000;
  const monitor = createWindowsPrintMonitor({ directory, session, now: () => clock,
    read: async () => ({ jobs: [], completed: [], cancelled: [],
      printers: [{ Name: 'Kitchen', WorkOffline: false }], logAvailable: true }) });
  await monitor.poll();
  assert.equal(monitor.snapshot().printerInventoryAvailable, true);
  clock += 120001;
  assert.equal(monitor.snapshot().printerInventoryAvailable, false,
    'a sleeping or stalled Windows monitor must not certify retained queue names');
  await monitor.poll();
  assert.equal(monitor.snapshot().printerInventoryAvailable, true,
    'a new successful Windows probe can restore readiness');
});

test('a backward system clock jump permits a fresh Windows inventory probe', async t => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest-print-clock-'));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  let clock = 1000000;
  let probes = 0;
  const monitor = createWindowsPrintMonitor({ directory, session, now: () => clock,
    read: async () => {
      probes++;
      return { jobs: [], completed: [], cancelled: [],
        printers: [{ Name: 'Kitchen', WorkOffline: false }], logAvailable: true };
    } });
  await monitor.poll();
  assert.equal(probes, 1);
  clock -= 300000;
  assert.equal(monitor.snapshot().printerInventoryAvailable, false);
  await monitor.poll();
  assert.equal(probes, 2, 'a clock rollback must not block recovery until the old time catches up');
  assert.equal(monitor.snapshot().printerInventoryAvailable, true);
});

test('the monitor avoids overlapping Windows probes and ignores responses after a pairing switch', async t => {
  const { options } = fixture(t);
  let resolve;
  let calls = 0;
  const monitor = createWindowsPrintMonitor({
    ...options, read: () => {
      calls++;
      return new Promise(done => { resolve = done; });
    },
  });
  const tag = monitor.begin(kitchen);
  const active = monitor.poll();
  await monitor.poll();
  assert.equal(calls, 1);
  monitor.stop();
  resolve({ completed: [{ document: tag, printer: 'Kitchen', id: 14 }], jobs: [] });
  await active;
  assert.equal(monitor.snapshot().jobs[0].state, 'submitting');
});

test('cancellation requires an explicit Windows record for the same document and queue', async t => {
  const { monitor, data } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  data.cancelled = [{ document: tag, printer: 'Counter', id: 14 }];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
  data.cancelled = [{ document: tag, printer: 'Kitchen', id: 14 }];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'cancelled');
});

test('ambiguous live queue matches cannot finalize a slip from a single event', async t => {
  for (const channel of ['completed', 'cancelled']) {
    const { monitor, data } = fixture(t);
    const tag = monitor.begin(kitchen);
    monitor.submitted(tag, { outcome: 'spool_accepted' });
    const first = { document: tag, printer: 'Kitchen', id: 51, flags: 0 };
    data.jobs = [first, { ...first, id: 52 }];
    data[channel] = [first];
    await monitor.poll();
    const uncertain = monitor.snapshot().jobs[0];
    assert.equal(uncertain.state, 'unknown');
    assert.equal(uncertain.windowsJobId, undefined);
    assert.equal(uncertain.paperConfirmed, false);

    // Once the duplicate queue entries clear, a unique event can resolve it.
    data.jobs = [];
    await monitor.poll();
    const resolved = monitor.snapshot().jobs[0];
    assert.equal(resolved.state, channel);
    assert.equal(resolved.windowsJobId, 51);
    assert.equal(resolved.paperConfirmed, false);
  }
});

test('ambiguous queue evidence preserves the pinned Windows ID across recovery', async t => {
  const { monitor, data } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  const row = { document: tag, printer: 'Kitchen', id: 61, flags: 0x10 };
  data.jobs = [row];
  await monitor.poll();
  data.jobs.push({ ...row, id: 62 });
  data.completed = [row];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
  assert.equal(monitor.snapshot().jobs[0].windowsJobId, 61);
  data.jobs = [];
  data.completed = [{ ...row, id: 62 }];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
  data.completed = [row];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'completed');
});

test('a cold spooler has a bounded probe and must return complete evidence', async () => {
  const evidence = { jobs: [], printers: [], completed: [], cancelled: [], logAvailable: false };
  const result = await readWindowsPrintEvidence(true, async (_, args, options) => {
    assert.ok(options.timeout > 11000 && options.timeout <= 30000);
    assert.equal(options.env.TAXNEST_WATCH_PRINT_HISTORY, '1');
    assert.ok(args.includes('-NonInteractive'));
    return { stdout: JSON.stringify(evidence) };
  });
  assert.deepEqual(result, evidence);
  await assert.rejects(readWindowsPrintEvidence(false, async () => ({
    stdout: JSON.stringify({ ...evidence, logAvailable: 'false' }),
  })), /Invalid Windows queue response/);
});

test('a terminated probe cannot confirm a slip and the next poll can recover', async t => {
  const { options, data } = fixture(t);
  let failed = false;
  const monitor = createWindowsPrintMonitor({
    ...options,
    read: watch => readWindowsPrintEvidence(watch, async () => {
      if (!failed) {
        failed = true;
        throw Object.assign(new Error('private diagnostic'), { killed: true });
      }
      return { stdout: JSON.stringify(data) };
    }),
  });
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'queue_unavailable');
  assert.equal(monitor.snapshot().jobs[0].state, 'accepted');
  data.completed.push({ document: tag, printer: 'Kitchen', id: 501 });
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'online');
  assert.equal(monitor.snapshot().jobs[0].state, 'completed');
});

test('Windows can read its disposable runner queue and completion channel', { skip: process.platform !== 'win32' }, async () => {
  const result = await readWindowsPrintEvidence(true);
  assert.ok(Array.isArray(result.printers));
  assert.ok(Array.isArray(result.jobs));
  assert.ok(Array.isArray(result.completed));
  assert.ok(Array.isArray(result.cancelled));
  assert.equal(typeof result.logAvailable, 'boolean');
});

test('an offline Windows device blocks automatic KOT readiness until its queue recovers', async t => {
  const { monitor, data } = fixture(t);
  const snapshot = {
    bootstrap: { revision: 1, hash: 'a'.repeat(64) },
    catalog: { products: [{ id: 1 }], taxes: [] },
    settings: { allowed_actions: ['order.hold'], print: { silent_print_enabled: true, kot_printer: 'Kitchen' } },
  };
  data.printers = [
    { Name: 'Kitchen', WorkOffline: false, PrinterStatus: 7 },
    { Name: 'Counter', WorkOffline: false, PrinterStatus: 3 },
  ];
  await monitor.poll();
  assert.equal(snapshotReadiness(snapshot, monitor.snapshot().printers).status, 'printer_unavailable');
  data.printers[0].PrinterStatus = 3;
  await monitor.poll();
  assert.equal(snapshotReadiness(snapshot, monitor.snapshot().printers).status, 'ready');
});

test('conflicting terminal events stay uncertain until only one outcome remains', async t => {
  for (const outcome of ['completed', 'cancelled']) {
    const { monitor, data } = fixture(t);
    const tag = monitor.begin(kitchen);
    monitor.submitted(tag, { outcome: 'spool_accepted' });
    const row = { document: tag, printer: 'Kitchen', id: 71, flags: 0x10 };
    data.jobs = [row];
    await monitor.poll();
    data.jobs = [];
    data.completed = [row];
    data.cancelled = [row];
    await monitor.poll();
    const uncertain = monitor.snapshot().jobs[0];
    assert.equal(uncertain.state, 'unknown');
    assert.equal(uncertain.windowsJobId, 71);
    assert.equal(uncertain.paperConfirmed, false);
    data[outcome === 'completed' ? 'cancelled' : 'completed'] = [{ ...row, id: 72 }];
    await monitor.poll();
    assert.equal(monitor.snapshot().jobs[0].state, outcome);
  }
});

test('duplicate events on one channel cannot authorize the opposite outcome', async t => {
  for (const channel of ['completed', 'cancelled']) {
    const { monitor, data } = fixture(t);
    const tag = monitor.begin(kitchen);
    monitor.submitted(tag, { outcome: 'spool_accepted' });
    const row = { document: tag, printer: 'Kitchen', id: 81 };
    data.completed = [row];
    data.cancelled = [row];
    data[channel].push({ ...row, id: 82 });
    await monitor.poll();
    assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
    assert.equal(monitor.snapshot().jobs[0].windowsJobId, undefined);
  }
});

for (const channel of ['completed', 'cancelled']) {
  test(`conflicting first queue and ${channel} IDs cannot pin a slip across restart`, async t => {
    const { monitor, data, options } = fixture(t);
    const tag = monitor.begin(kitchen);
    monitor.submitted(tag, { outcome: 'spool_accepted' });
    const row = { document: tag, printer: 'Kitchen', id: 91 };
    data.jobs = [{ ...row, flags: 0x80 }];
    data[channel] = [{ ...row, id: '92' }];
    await monitor.poll();
    const pending = monitor.snapshot().jobs[0];
    assert.equal(pending.state, 'unknown');
    assert.equal(pending.windowsJobId, undefined);
    assert.equal(pending.paperConfirmed, false);

    data.jobs = [];
    const restarted = createWindowsPrintMonitor(options);
    await restarted.poll();
    const resolved = restarted.snapshot().jobs[0];
    assert.equal(resolved.state, channel);
    assert.equal(resolved.windowsJobId, 92);
    assert.equal(resolved.paperConfirmed, false);
  });
}

test('duplicate completion records cannot pin an unrelated live queue ID', async t => {
  const { monitor, data } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  const row = { document: tag, printer: 'Kitchen', id: 93, flags: 0x80 };
  data.jobs = [row];
  data.completed = [row, { ...row, id: 94 }];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'unknown');
  assert.equal(monitor.snapshot().jobs[0].windowsJobId, undefined);
  data.completed = [{ ...row, id: '93' }];
  await monitor.poll();
  assert.equal(monitor.snapshot().jobs[0].state, 'completed');
  assert.equal(monitor.snapshot().jobs[0].windowsJobId, 93);
});

for (const flags of [0x4 | 0x80, 0x100 | 0x1000]) {
  test(`mixed deletion and completion flags ${flags} cannot permanently finalize a slip`, async t => {
    const { monitor, data, options } = fixture(t);
    const tag = monitor.begin(kitchen);
    monitor.submitted(tag, { outcome: 'spool_accepted' });
    const row = { document: tag, printer: 'Kitchen', id: 95 };
    data.jobs = [{ ...row, flags }];
    await monitor.poll();
    const pending = monitor.snapshot().jobs[0];
    assert.equal(pending.state, 'unknown');
    assert.equal(pending.windowsJobId, 95);
    assert.equal(pending.paperConfirmed, false);

    data.jobs = [];
    data.cancelled = [row];
    const restarted = createWindowsPrintMonitor(options);
    await restarted.poll();
    assert.equal(restarted.snapshot().jobs[0].state, 'cancelled');
    assert.equal(restarted.snapshot().jobs[0].paperConfirmed, false);
  });
}

test('a failed history write retries even after the last slip becomes final', async t => {
  const { monitor, data, options } = fixture(t);
  const tag = monitor.begin(kitchen);
  monitor.submitted(tag, { outcome: 'spool_accepted' });
  const history = fs.readdirSync(options.directory).find(name => name.endsWith('.json'));
  const blocked = path.join(options.directory, history + '.tmp');
  fs.mkdirSync(blocked);
  data.completed = [{ document: tag, printer: 'Kitchen', id: 96 }];
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'storage_error');
  data.completed = [];
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'storage_error');
  fs.rmdirSync(blocked);
  await monitor.poll();
  assert.equal(monitor.snapshot().health, 'online');

  const restarted = createWindowsPrintMonitor(options);
  const jobs = restarted.snapshot().jobs;
  assert.equal(jobs.length, 1);
  assert.equal(jobs[0].state, 'completed');
  assert.equal(jobs[0].windowsJobId, 96);
  assert.equal(jobs[0].paperConfirmed, false);
});
