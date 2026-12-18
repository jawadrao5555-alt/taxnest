'use strict';

const { execFile } = require('node:child_process');
const { createHash, randomUUID } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { promisify } = require('node:util');

const retentionMs = 7 * 24 * 60 * 60 * 1000;
const historyLimit = 3000;
const documentPattern = /^TaxNest-[a-f0-9-]{36}$/i;
const folded = value => String(value || '').trim().toLowerCase();
const finalState = state => ['completed', 'cancelled', 'no_document', 'pre_spool_failed'].includes(state);

const legacyPrinterHeader = 'TaxNestPrinterInventoryV1';
const readSpooler = String.raw`
$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
# Stock Windows 7 PowerShell 2 has neither CIM cmdlets nor ConvertTo-Json.
# Only read printer inventory here: WMI inventory does not prove job status.
if ($PSVersionTable.PSVersion.Major -lt 3) {
  function WireText([string]$text) {
    return [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($text))
  }
  $legacyPrinters = @(Get-WmiObject -Class Win32_Printer |
    Select-Object -First 100 Name, DriverName, PortName, Default, WorkOffline, PrinterStatus)
  'TaxNestPrinterInventoryV1'
  foreach ($item in $legacyPrinters) {
    if ($null -eq $item.WorkOffline -or $null -eq $item.PrinterStatus) { continue }
    $fields = @((WireText $item.Name), (WireText $item.DriverName), (WireText $item.PortName),
      ([int][bool]$item.Default), ([int][bool]$item.WorkOffline), ([int]$item.PrinterStatus))
    $fields -join [char]9
  }
  return
}
$jobs = @(Get-CimInstance -ClassName Win32_PrintJob -Filter "Document LIKE 'TaxNest-%'" |
  ForEach-Object {
    [pscustomobject]@{
      document = $_.Document
      printer = ($_.Name -replace ',\s*\d+$', '')
      id = $_.JobId
      flags = $_.StatusMask
    }
  })
$printers = @(Get-CimInstance -ClassName Win32_Printer |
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

async function readWindowsPrintEvidence(watchHistory) {
  const powershell = path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe');
  const encoded = Buffer.from(readSpooler, 'utf16le').toString('base64');
  const { stdout } = await promisify(execFile)(powershell, ['-NoProfile', '-NonInteractive', '-EncodedCommand', encoded], {
    windowsHide: true, timeout: 10000, maxBuffer: 2 * 1024 * 1024, encoding: 'utf8',
    env: { ...process.env, TAXNEST_WATCH_PRINT_HISTORY: watchHistory ? '1' : '0' },
  });
  return decodePrinterEvidence(stdout);
}

function decodePrinterEvidence(stdout) {
  const lines = stdout.replace(/^\uFEFF/, '').trimEnd().split(/\r?\n/);
  if (lines[0] === legacyPrinterHeader) {
    if (lines.length > 101) throw new Error('Invalid legacy printer inventory');
    const text = value => {
      const data = Buffer.from(value, 'base64');
      if (data.toString('base64') !== value) throw new Error('Invalid legacy printer inventory');
      return data.toString('utf8');
    };
    const printers = lines.slice(1).map(line => {
      const fields = line.split('\t');
      if (fields.length !== 6 || !/^[01]$/.test(fields[3]) || !/^[01]$/.test(fields[4]) || !/^\d{1,5}$/.test(fields[5])) {
        throw new Error('Invalid legacy printer inventory');
      }
      return { Name: text(fields[0]), DriverName: text(fields[1]), PortName: text(fields[2]),
        Default: fields[3] === '1', WorkOffline: fields[4] === '1', PrinterStatus: Number(fields[5]) };
    });
    return { inventoryOnly: true, jobs: [], completed: [], cancelled: [], printers, logAvailable: false };
  }
  const data = JSON.parse(stdout);
  if (!Array.isArray(data.jobs) || !Array.isArray(data.completed) || !Array.isArray(data.cancelled) || !Array.isArray(data.printers)) throw new Error('Invalid Windows queue response');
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
  // Windows PRINTED/COMPLETE are spooler evidence, not a paper sensor.
  if (flags & (0x80 | 0x1000)) return 'completed';
  if (flags & (0x4 | 0x100)) return 'unknown';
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
  let printers = [];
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
    const cutoff = now() - retentionMs;
    jobs = jobs.filter(job => job.startedAt >= cutoff).slice(0, historyLimit);
  }
  function save() {
    trim();
    try {
      fs.writeFileSync(file + '.tmp', JSON.stringify(jobs), { mode: 0o600 });
      fs.renameSync(file + '.tmp', file);
    } catch (_) { health = 'storage_error'; }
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
    if (running || stopped || (lastPoll !== null && now() - lastPoll < interval)) return;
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
        if (data.inventoryOnly === true || !watched.has(job.document) || finalState(job.state)) continue;
        const key = folded(job.document) + '\0' + folded(job.printer);
        const exact = row => row && (!job.windowsJobId || job.windowsJobId === Number(row.id));
        const observed = queue.get(key);
        const event = completed.get(key);
        const row = exact(observed) ? observed : null;
        const evidence = exact(event) && (!row || Number(row.id) === Number(event.id)) ? event : null;
        const deletion = cancelled.get(key);
        const cancellation = !row && !evidence && exact(deletion) ? deletion : null;
        const state = cancellation ? 'cancelled' : statusFromWindows(job, evidence, row);
        const windowsJobId = Number((evidence || row || cancellation)?.id) || job.windowsJobId;
        if (state !== job.state || windowsJobId !== job.windowsJobId) {
          changed = true;
          job.state = state;
          job.windowsJobId = windowsJobId;
          job.updatedAt = now();
        }
      }
      printers = (data.printers || []).map(printer => ({
        name: printer.Name, driver: printer.DriverName, port: printer.PortName,
        isDefault: printer.Default === true, workOffline: printer.WorkOffline === true || printer.WorkOffline === 1 ||
          (typeof printer.WorkOffline === 'string' && /^(?:true|1)$/i.test(printer.WorkOffline.trim())),
        printerStatus: printer.PrinterStatus,
      }));
      lastChecked = now();
      health = data.inventoryOnly === true ? 'printer_inventory_only' : (data.logAvailable ? 'online' : 'event_log_unavailable');
      if (changed) save();
    } catch (_) {
      if (!stopped) health = 'queue_unavailable';
    } finally { running = false; }
  }

  return {
    begin, submitted, poll,
    stop() { stopped = true; },
    snapshot() {
      trim();
      return { health, lastChecked, printers, jobs: jobs.map(({ document, ...job }) => ({ ...job })) };
    },
  };
}

module.exports = { createWindowsPrintMonitor, decodePrinterEvidence, readWindowsPrintEvidence, statusFromWindows };
