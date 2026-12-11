'use strict';

const { execFile } = require('node:child_process');
const { createHash, randomUUID } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { promisify } = require('node:util');

const retentionMs = 7 * 24 * 60 * 60 * 1000;
const historyLimit = 3000;
// Cold CIM and event-log initialization can exceed ten seconds. Bound the
// whole read to one interval for uncertain jobs. poll() prevents overlap.
const probeTimeoutMs = 30000;
// The idle monitor probes every 60 seconds and a cold probe may take 30.
// After two minutes without a successful read, retained queue names cannot
// establish that the shop's printer is still available for offline pairing.
const printerInventoryFreshMs = 2 * 60 * 1000;
const documentPattern = /^TaxNest-[a-f0-9-]{36}$/i;
const folded = value => String(value || '').trim().toLowerCase();
const finalState = state => ['completed', 'cancelled', 'no_document', 'pre_spool_failed'].includes(state);

const readSpooler = String.raw`
$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
$jobs = @(Get-CimInstance -ClassName Win32_PrintJob -Property Document,Name,JobId,StatusMask -Filter "Document LIKE 'TaxNest-%'" |
  ForEach-Object {
    [pscustomobject]@{
      document = $_.Document
      printer = ($_.Name -replace ',\s*\d+$', '')
      id = $_.JobId
      flags = $_.StatusMask
    }
  })
$printers = @(Get-CimInstance -ClassName Win32_Printer -Property Name,DriverName,PortName,Default,WorkOffline,PrinterStatus |
  Select-Object -First 100 Name, DriverName, PortName, Default, WorkOffline, PrinterStatus)
$events = @()
$cancellations = @()
$logAvailable = $false
try {
  $channel = 'Microsoft-Windows-PrintService/Operational'
  $logAvailable = (Get-WinEvent -ListLog $channel).IsEnabled
  if ($logAvailable -and $env:TAXNEST_WATCH_PRINT_HISTORY -eq '1') {
    $eventRows = @(Get-WinEvent -FilterHashtable @{LogName=$channel; Id=307,310; StartTime=(Get-Date).AddDays(-7)} -MaxEvents 1500 |
      ForEach-Object {
        $userData = ([xml]$_.ToXml()).Event.UserData
        $eventData = if ($_.Id -eq 307) { $userData.DocumentPrinted } else { $userData.DocumentDeleted }
        $printer = if ($_.Id -eq 307) { $eventData.Param5 } else { $eventData.Param4 }
        if ($eventData.Param2 -match '^TaxNest-[a-f0-9-]{36}$') {
          [pscustomobject]@{ document = [string]$eventData.Param2; printer = [string]$printer; id = [string]$eventData.Param1; eventId = $_.Id }
        }
      })
    $events = @($eventRows | Where-Object eventId -eq 307)
    $cancellations = @($eventRows | Where-Object eventId -eq 310)
  }
} catch {
  if ($_.FullyQualifiedErrorId -notlike 'NoMatchingEventsFound*') { $logAvailable = $false }
}
[pscustomobject]@{ jobs=$jobs; printers=$printers; completed=$events; cancelled=$cancellations; logAvailable=$logAvailable } | ConvertTo-Json -Depth 4 -Compress
`;

async function readWindowsPrintEvidence(watchHistory, run = promisify(execFile)) {
  const powershell = path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe');
  const encoded = Buffer.from(readSpooler, 'utf16le').toString('base64');
  const { stdout } = await run(powershell, ['-NoProfile', '-NonInteractive', '-EncodedCommand', encoded], {
    windowsHide: true, timeout: probeTimeoutMs, maxBuffer: 2 * 1024 * 1024, encoding: 'utf8',
    env: { ...process.env, TAXNEST_WATCH_PRINT_HISTORY: watchHistory ? '1' : '0' },
  }).catch(error => {
    // Avoid dumping the encoded command or printer details into diagnostics.
    if (error.killed) throw new Error('Windows queue probe terminated (limit ' + probeTimeoutMs + ' ms)');
    throw new Error('Windows queue probe failed (' + (error.code || 'unknown') + ')');
  });
  const data = JSON.parse(stdout);
  if (typeof data.logAvailable !== 'boolean' || !Array.isArray(data.jobs) || !Array.isArray(data.completed) || !Array.isArray(data.cancelled) || !Array.isArray(data.printers)) throw new Error('Invalid Windows queue response');
  return data;
}

function statusFromWindows(job, completed, row) {
  if (completed) return 'completed';
  if (!row) return job.state === 'submitting' ? 'submitting' : 'unknown';
  const flags = Number(row.flags) || 0;
  if (flags & 0x40) return 'paper_out';
  if (flags & 0x20) return 'offline';
  if (flags & (0x2 | 0x200 | 0x400)) return 'printer_error';
  if (flags & 0x1) return 'paused';
  // Deletion can overlap completion bits. Keep polling for a clear outcome.
  if (flags & (0x4 | 0x100)) return 'unknown';
  // Windows PRINTED/COMPLETE are spooler evidence, not a paper sensor.
  if (flags & (0x80 | 0x1000)) return 'completed';
  return (flags & 0x10) ? 'printing' : 'queued';
}

function indexRows(rows) {
  const index = new Map();
  for (const row of rows) {
    if (!documentPattern.test(row.document) || !row.printer || !Number.isSafeInteger(Number(row.id)) || Number(row.id) < 1) continue;
    const key = folded(row.document) + '\0' + folded(row.printer);
    // Ambiguous matches are never used as evidence.
    index.set(key, index.has(key) ? null : row);
  }
  return index;
}

function createWindowsPrintMonitor({ directory, session, read = readWindowsPrintEvidence, now = Date.now }) {
  const scope = [session.serverUrl, session.companyId, session.deviceUid];
  if (scope.some(value => !value)) return null;
  const key = createHash('sha256').update(JSON.stringify(scope)).digest('hex');
  const file = path.join(directory, 'print-history-' + key + '.json');
  let jobs = [];
  let health = 'waiting';
  let historyDirty = false;
  let printers = [];
  let printerInventoryAvailable = false;
  let lastPoll = null;
  let lastChecked = null;
  let running = false;
  let stopped = false;
  try {
    const saved = JSON.parse(fs.readFileSync(file, 'utf8'));
    jobs = saved.filter(job => documentPattern.test(job.document) && Number.isFinite(job.startedAt));
    for (const job of jobs) {
      if (job.state === 'submitting') job.state = 'unknown';
    }
  } catch (_) {}
  function trim() {
    const observedAt = now();
    const cutoff = observedAt - retentionMs;
    jobs = jobs.filter(job => job.startedAt >= cutoff).slice(0, historyLimit);
    return observedAt;
  }
  function save() {
    trim();
    try {
      fs.writeFileSync(file + '.tmp', JSON.stringify(jobs), { mode: 0o600 });
      fs.renameSync(file + '.tmp', file);
      historyDirty = false;
    } catch (_) { historyDirty = true; }
  }
  trim();

  function begin(job) {
    if (stopped) return null;
    const document = 'TaxNest-' + randomUUID();
    jobs.unshift({
      document, jobId: job.id, transactionId: job.transaction_id, orderId: job.restaurant_order_id,
      kind: job.type, printer: job.target_printer || '', startedAt: now(), state: 'submitting',
    });
    save();
    return document;
  }
  function submitted(document, result) {
    const job = jobs.find(item => item.document === document);
    if (!job || stopped || finalState(job.state)) return;
    if (result.outcome === 'no_document') job.state = 'no_document';
    else if (result.outcome === 'pre_spool_failed') {
      job.state = 'pre_spool_failed';
      job.stage = result.stage;
    } else if (result.outcome === 'output_unknown' && job.state === 'submitting') job.state = 'unknown';
    else if (job.state === 'submitting') job.state = 'accepted';
    save();
  }

  async function poll() {
    trim();
    const outstanding = jobs.filter(job => !finalState(job.state));
    const interval = outstanding.some(job => job.state !== 'unknown') ? 0 : (outstanding.length ? 30000 : 60000);
    const elapsed = lastPoll === null ? Infinity : now() - lastPoll;
    // A backward Windows clock correction invalidates the saved inventory;
    // probe again rather than waiting for wall time to catch up.
    if (running || stopped || (elapsed >= 0 && elapsed < interval)) return;
    running = true;
    lastPoll = now();
    const watched = new Set(jobs.map(job => job.document));
    try {
      const data = await read(outstanding.length > 0);
      if (stopped) return;
      const queue = indexRows(data.jobs);
      const completed = indexRows(data.completed);
      const cancelled = indexRows(data.cancelled || []);
      let changed = false;
      for (const job of jobs) {
        if (!watched.has(job.document) || finalState(job.state)) continue;
        const key = folded(job.document) + '\0' + folded(job.printer);
        const exact = row => row && (!job.windowsJobId || job.windowsJobId === Number(row.id));
        const observed = queue.get(key);
        const event = completed.get(key);
        const row = exact(observed) ? observed : null;
        const evidence = exact(event) && (!row || Number(row.id) === Number(event.id)) ? event : null;
        const deletion = cancelled.get(key);
        const cancellation = !row && !evidence && exact(deletion) ? deletion : null;
        // A missing entry is undefined, while null means several matches.
        // Never finalize from one channel when the opposite outcome is also
        // plausible. A known different job ID does not contradict this slip.
        const proposed = cancellation ? 'cancelled' : statusFromWindows(job, evidence, row);
        // Before the first ID is pinned, a live row must not override a
        // different or ambiguous event for the same document and printer.
        const conflictingFirstId = !job.windowsJobId && row && [event, deletion].some(
          entry => entry === null || (entry && Number(entry.id) !== Number(row.id))
        );
        const ambiguous = conflictingFirstId || observed === null
          || (proposed === 'completed' && (deletion === null || exact(deletion)))
          || (proposed === 'cancelled' && event === null);
        const state = ambiguous ? 'unknown' : proposed;
        const windowsJobId = ambiguous ? job.windowsJobId
          : Number((evidence || row || cancellation)?.id) || job.windowsJobId;
        if (state !== job.state || windowsJobId !== job.windowsJobId) {
          changed = true;
          job.state = state;
          job.windowsJobId = windowsJobId;
          job.updatedAt = now();
        }
      }
      printers = (data.printers || []).map(printer => ({
        name: printer.Name, driver: printer.DriverName, port: printer.PortName,
        isDefault: printer.Default === true, workOffline: printer.WorkOffline === true,
        printerStatus: printer.PrinterStatus,
      }));
      printerInventoryAvailable = true;
      lastChecked = now();
      health = data.logAvailable ? 'online' : 'event_log_unavailable';
      if (changed) historyDirty = true;
    } catch (_) {
      printerInventoryAvailable = false;
      if (!stopped) health = 'queue_unavailable';
    } finally {
      running = false;
      // A final slip may never change again. Retry only the local history write,
      // even when the spooler is unavailable. Never resubmit a print here.
      if (!stopped && historyDirty) save();
    }
  }

  return {
    begin, submitted, poll,
    stop() { stopped = true; },
    snapshot() {
      const observedAt = trim();
      const inventoryAge = lastChecked === null ? Infinity : observedAt - lastChecked;
      // Windows can prove queue/spooler state, but it has no reliable receipt
      // paper sensor.  Keep that boundary explicit for every persisted attempt
      // so no UI or caller can treat a 307/COMPLETE signal as physical proof.
      return {
        health: historyDirty ? 'storage_error' : health,
        lastChecked,
        printers,
        printerInventoryAvailable: !stopped && printerInventoryAvailable &&
          inventoryAge >= 0 && inventoryAge <= printerInventoryFreshMs,
        jobs: jobs.map(({ document, ...job }) => ({ ...job, paperConfirmed: false })),
      };
    },
  };
}

module.exports = { createWindowsPrintMonitor, readWindowsPrintEvidence, statusFromWindows };
