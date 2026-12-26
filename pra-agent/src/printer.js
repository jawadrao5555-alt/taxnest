// Silent printer routing ("Tareeqa 2") — the agent claims queued print jobs
// from the TaxNest server and prints them silently (no dialog) on the printer
// the shop admin picked on the Printer Settings page.
//
// Flow: report installed printers (on start + every 5 min) → poll /print-jobs
// (server-side claim, safe across restarts) → fetch rendered receipt/KOT HTML
// → write to a temp file and load into a hidden window (scripts stay dormant —
// templates only auto-print when ?auto_print=1 is in location.search, which a
// file:// URL never has) → webContents.print({ silent, deviceName }) → result.
//
// NEVER load receipt HTML via a base64 data: URL — Chromium rejects URLs over
// ~2 MB with ERR_INVALID_URL (-300), and receipts with embedded logos hit that
// (live failure: Pizza Master, Jul 2026). Temp file + loadFile has no size cap.
const { app, BrowserWindow } = require('electron');
const axios = require('axios');
const { stagePrint } = require('./print-temp');
const os = require('os');

const WebSocket = require('ws');
const { printerLaneKey, processPrintSchedule } = require('./printer-queue');
const { nextPollDelay } = require('./printer-poll-policy');
const { processCloudPrintJob } = require('./printer-job');
const { createWindowsPrintMonitor } = require('./windows-print-monitor');
const { normalizePaperProfiles, receiptPaperWidth, prepareThermalPaper } = require('./thermal-paper');
let paperProfiles = {};
function setPaperProfiles(value) { paperProfiles = normalizePaperProfiles(value); }

const agentVersion = require('../package.json').version;
const { RealtimeWakeClient, realtimeUrl } = require('./realtime-wake');

let printersInterval = null;
let jobsInterval = null;
const printWindows = new Map();
let printing = false;
let updateFence = false;
let nextEmptyPoll = null;
let lastJobAt = 0;
let confirmedEmptyFor = null;

// Never cancel a long poll: it may already own a claim. Let its normal
// completion wake the installer before a subsequent poll can be admitted.
function afterEmptyPoll() {
  if (!printing) return Promise.resolve();
  return new Promise(resolve => {
    const finish = () => {
      clearTimeout(timer);
      if (nextEmptyPoll === finish) nextEmptyPoll = null;
      resolve();
    };
    const timer = setTimeout(finish, 16000);
    nextEmptyPoll = finish;
  });
}
function idleForUpdate() {
  const age = Date.now() - Date.parse(printStatus.lastPollSuccessAt);
  return !!cfg && confirmedEmptyFor === cfg && !printing && !wakePollPending && !printChains.size &&
    !printStatus.lastPollError && age >= 0 && age < 20000 && Date.now() - lastJobAt > 60000;
}
function fencePrinter(value) { updateFence = value; }

let cfg = null;
let realtimeClient = null;
let realtimeHealthy = false;
let pollLoopNudge = null;
let wakePollPending = false;
let windowsPrintMonitor = null;
let windowsPrintTimer = null;

const printStatus = {
  printingEnabled: false,
  printersReported: 0,
  jobsPrinted: 0,
  jobsFailed: 0,
  lastPrintError: null,
  lastPollAt: null, lastPollSuccessAt: null, lastPollError: null,
};

function plog(...args) {
  console.log('[Printer]', new Date().toISOString(), ...args);
}

function getPrintStatus() {
  return { ...printStatus };
}

function getPrintWindow(laneKey) {
  const existing = printWindows.get(laneKey);
  if (existing && !existing.isDestroyed()) return existing;

  const win = new BrowserWindow({
    show: false,
    width: 420,
    height: 800,
    webPreferences: {
      nodeIntegration: false,
      contextIsolation: true,
      sandbox: true,
    },
  });
  printWindows.set(laneKey, win);
  win.on('closed', () => {
    if (printWindows.get(laneKey) === win) printWindows.delete(laneKey);
  });
  return win;
}

async function reportPrinters() {
  const sessionCfg = cfg;
  if (!sessionCfg) return;
  try {
    const win = getPrintWindow('__discovery__');
    const list = await win.webContents.getPrintersAsync();
    const printers = (list || []).slice(0, 50).map(p => ({
      name: p.name,
      displayName: p.displayName || p.name,
      isDefault: !!p.isDefault,
    }));
    await axios.post(
      `${sessionCfg.serverUrl}/printers`,
      {
        printers,
        // Per-counter routing (v1.9.0): this PC's own printer list is stored
        // on its device row so the admin can pick a printer PER counter.
        device_uid: sessionCfg.deviceUid || null,
        hostname: sessionCfg.hostname || null,
      },
      { headers: { Authorization: `Bearer ${sessionCfg.apiKey}` }, timeout: 10000 }
    );
    printStatus.printersReported = printers.length;
    plog(`Reported ${printers.length} printer(s) to server`);
  } catch (e) {
    plog('Printer report failed:', e.message);
  }
}

// Per-printer mutex: calls targeting the SAME Windows queue must stay ordered
// or their loadFile/listeners can race and print the wrong content. Different
// physical queues get independent hidden windows and may print in parallel —
// a kitchen KOT must not wait behind its counter copy (or vice versa).
const printChains = new Map();
function printHtml(html, deviceName, jobType = 'bill', beforeSpool = null, documentName = null) {
  if (updateFence) return Promise.resolve({ success: false, error: 'update_handoff' });
  lastJobAt = Date.now();
  const laneKey = printerLaneKey(deviceName);
  const previous = printChains.get(laneKey) || Promise.resolve();
  // Snapshot this job's explicitly selected mode; later settings changes affect new jobs.
  const paperMode = Object.hasOwn(paperProfiles, deviceName) ? paperProfiles[deviceName] : null;
  const run = () => printHtmlUnlocked(html, deviceName, jobType, laneKey, paperMode, beforeSpool, documentName);
  const p = previous.then(run, run);
  const tail = p.catch(() => {});
  printChains.set(laneKey, tail);
  tail.finally(() => {
    if (printChains.get(laneKey) === tail) printChains.delete(laneKey);
  });
  return p;
}

// Load HTML into the hidden window and print silently on `deviceName`.
// Resolves { success, error }. Never rejects.
function printHtmlUnlocked(html, deviceName, jobType = 'bill', laneKey = printerLaneKey(deviceName), paperMode = null, beforeSpool = null, documentName = null) {
  return new Promise((resolve) => {
    let settled = false;
    let dispatched = false;
    let driverAnswered = false;
    let win;
    let staged;
    let timer;
    let settleTimer;
    let customPaper = false;
    const onClosed = () => done(false, 'print window closed');
    const done = (success, error, preSpool = false) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      clearTimeout(settleTimer);
      // CRITICAL: drop any pending load listener — a stale listener firing on
      // the NEXT job's load would print the same content twice.
      try { if (win && !win.isDestroyed()) win.webContents.removeAllListeners('did-finish-load'); } catch (e) {}
      try { if (win) win.removeListener('closed', onClosed); } catch (e) {}
      // Best-effort temp file cleanup — content is already rasterized by now.
      staged?.release();
      // A thermal window has print-media emulation/CSS; discard it so no
      // later default-mode job inherits those overrides. Also destroy on
      // failure so a late load/driver callback cannot reuse the next job's DOM.
      if (win && (customPaper || !success)) { try { win.destroy(); } catch (e) {} }
      resolve({ success, error: error || null, ...(preSpool ? { preSpool: true } : {}),
        ...(!success && dispatched && !driverAnswered && jobType === 'kot' ? { uncertain: true } : {}) });
    };

    try {
      win = getPrintWindow(laneKey);
    } catch (e) {
      return done(false, `window: ${e.message}`);
    }
    win.once('closed', onClosed);

    // Hard timeout — a wedged load/driver must never jam the queue.
    timer = setTimeout(() => done(false, 'print timeout (30s)'), 30000);

    win.webContents.once('did-finish-load', () => {
      // Give layout/fonts/images a moment to settle before rasterizing.
      // Task 1287: Urdu tickets use the ~5.5 MB Jameel Noori Nastaleeq web
      // font — on a cold cache a fixed delay would rasterize the fallback
      // Naskh mid-download. Wait for document.fonts (bounded at 8s inside the
      // page; the 30s hard timer above still guards the whole job). KOTs have
      // no customer-logo layout and are time-critical for the kitchen, so once
      // the document and fonts are ready they use a short 100 ms settle. Bills
      // and proof prints retain the 500 ms driver-safety settle.
      // English/Roman tickets resolve instantly — document.fonts.ready is
      // already settled when no faces are pending.
      const settleMs = (jobType === 'kot' || jobType === 'kot_void') ? 100 : 500;
      const fontsWait = win.webContents
        .executeJavaScript(
          "(function(){try{if(document.fonts&&document.fonts.ready){return Promise.race([document.fonts.ready,new Promise(function(r){setTimeout(r,8000);})]).then(function(){return 'fonts-ok';});}}catch(e){}return 'no-fontface-api';})()",
          true
        )
        .catch(() => 'fonts-wait-error');
      fontsWait.then(() => {
        if (settled) return;
        settleTimer = setTimeout(async () => {
        try {
          if (settled) return;
          let target = deviceName;
          if (deviceName) {
            // During restart/update the Windows default can point to a different
            // counter. Only submit to the specifically assigned installed queue.
            try {
              const queues = await win.webContents.getPrintersAsync();
              const folded = name => String(name || '').trim().replace(/\s+/g, ' ').toLowerCase();
              const matches = queues.filter(queue => folded(queue.name) === folded(deviceName));
              target = matches.find(queue => queue.name === deviceName)?.name;
              if (!beforeSpool && !target && matches.length === 1) target = matches[0].name;
              if (!target) return done(false, 'Assigned printer unavailable or ambiguous', true);
            } catch (_) {
              return done(false, 'Windows printer list could not be read', true);
            }
          }
          if (settled) return;
          const width = await receiptPaperWidth(win.webContents, target, paperMode);
          if (settled) return;
          customPaper = width !== null;
          const pageSize = customPaper ? await prepareThermalPaper(win.webContents, width) : null;
          if (settled) return;
          if (documentName) {
            // Chromium uses the document title for the Windows spool job.
            // Continue printing even if tagging fails; the monitor will require evidence.
            await win.webContents.executeJavaScript('document.title = ' + JSON.stringify(documentName)).catch(() => {});
            if (settled) return;
          }
          // A Connect receipt may have waited behind another job or an operator dialog.
          // Recheck its original and the exact requested queue at the driver boundary.
          if (beforeSpool && (!target || !(await beforeSpool(target)))) return done(false, 'Receipt authorization changed', true);
          if (settled) return;
          if (dispatched) return;
          dispatched = true;
          win.webContents.print(
            {
              silent: true,
              deviceName: target,
              printBackground: true,
              margins: { marginType: 'none' },
              // Omitting pageSize alone makes Electron 42 fall back to A4.
              // Explicitly query this queue's driver defaults, including
              // 58/80mm rolls, instead of imposing one size on every printer.
              ...(pageSize ? { pageSize } : { usePrinterDefaultPageSize: true }),
            },
            (ok, failureReason) => {
              driverAnswered = true;
              clearTimeout(timer);
              done(!!ok, ok ? null : (failureReason || 'print failed'));
            }
          );
        } catch (e) {
          clearTimeout(timer);
          done(false, `print: ${e.message}`);
        }
      }, settleMs);
      });
    });

    // Temp file + loadFile — a data: URL over ~2 MB fails with ERR_INVALID_URL
    // (big embedded logos). file:// carries no query string, so the templates'
    // ?auto_print=1 guard keeps their own scripts dormant, same as before.
    try {
      staged = stagePrint(html, os.tmpdir(), () => app.getPath('userData'));
    } catch (e) {
      clearTimeout(timer);
      const reason = ['ENOSPC', 'EDQUOT'].includes(e.code) ? 'ENOSPC: no space before dispatch' : 'cannot stage print';
      return done(false, `tmpfile: ${reason}`, true);
    }
    win.loadFile(staged.file).catch((e) => {
      clearTimeout(timer);
      done(false, `load: ${e.message}`);
    });
  });
}

async function reportJobResult(job, success, error, sessionCfg, evidence = {}) {
  try {
    await axios.post(
      `${sessionCfg.serverUrl}/print-jobs/${job.id}/result`,
      {
        success,
        error: error ? String(error).slice(0, 500) : null,
        device_uid: sessionCfg.deviceUid || null,
        version: agentVersion,
        ...evidence,
      },
      { headers: { Authorization: `Bearer ${sessionCfg.apiKey}`, ...(job.claim_token ? { 'X-Print-Claim-Token': job.claim_token } : {}) }, timeout: 10000 }
    );
  } catch (e) {
    // If the result is lost after content fetch, the server parks this job
    // as unconfirmed; it must not blindly retry a possibly printed slip.
    plog(`Result report failed for job ${job.id}:`, e.message);
  }
}

async function processPrintJob(job, sessionCfg) {
    const monitor = cfg === sessionCfg ? windowsPrintMonitor : null;
    const documentName = monitor?.begin(job);
    const result = await processCloudPrintJob(job, {
      fetchContent: () => axios.get(
      `${sessionCfg.serverUrl}/print-jobs/${job.id}/content`,
      { params: {device_uid: sessionCfg.deviceUid || undefined, version: agentVersion}, headers: { Authorization: `Bearer ${sessionCfg.apiKey}`, ...(job.claim_token ? { 'X-Print-Claim-Token': job.claim_token } : {}) }, timeout: 15000, responseType: 'text' }
      ),
      printHtml: (html, printer, type) => printHtml(html, printer, type, null, documentName),
      report: (job, evidence) => {
        const {success, error, ...details} = evidence;
        return reportJobResult(job, success, error, sessionCfg, details);
      },
    });
    monitor?.submitted(documentName, result);
    if (result.outcome === 'no_document') {
      plog(`Job ${job.id}: no document; no print submitted`);
    } else if (result.success) {
      printStatus.jobsPrinted += 1;
      printStatus.lastPrintError = null;
      plog(`Job ${job.id} (${job.type}) accepted by Windows on "${job.target_printer}"`);
    } else {
      printStatus.jobsFailed += 1;
      printStatus.lastPrintError = result.error;
      plog(`Job ${job.id} failed at ${result.stage}: ${result.error}`);
    }
}

// Long-poll (v1.6.2, ZFC "instant print" request Aug 2026): ?wait=8 asks the
// server to HOLD the request up to 8s and answer the moment a job is enqueued
// (checked server-side every 250ms) — jobs start printing ~quarter-second
// after the cashier hits Print instead of waiting out a fixed poll interval.
// Returns the suggested delay (ms) before the next poll:
//   - jobs were printed            → 0   (more may follow in a rush)
//   - server held the request      → 0   (server already did the waiting)
//   - instant empty answer         → 1500 (old server / no hold — never tight-loop)
//   - network/server error         → 3000
async function pollPrintJobs() {
  const sessionCfg = cfg;
  if (updateFence || !sessionCfg || printing) return 1500; // one batch at a time — receipts must not interleave
  printing = true;
  printStatus.lastPollAt = new Date().toISOString();
  let nextDelay = 1500;
  try {
    // timeout must comfortably exceed the server's max hold (8s).
    // device_uid (v1.9.0): the server hands us our own counter's stamped jobs
    // plus unstamped company-wide jobs; another counter's jobs are never ours.
    const deviceParam = sessionCfg.deviceUid ? `&device_uid=${encodeURIComponent(sessionCfg.deviceUid)}` : '';
    const res = await axios.get(`${sessionCfg.serverUrl}/print-jobs?wait=8${deviceParam}`, {
      params: {version: agentVersion},
      headers: { Authorization: `Bearer ${sessionCfg.apiKey}` },
      timeout: 15000,
    });
    const jobs = (res.data && res.data.jobs) || [];
    if (printStatus.lastPollError) plog('Cloud print polling recovered');
    printStatus.lastPollSuccessAt = new Date().toISOString();
    printStatus.lastPollError = null;
    if (jobs.length > 0 || (res.data && res.data.held)) {
      nextDelay = 0;
    }
    // Copies from one KOT send may print on independent kitchen/counter queues
    // in parallel. A later send for the SAME order waits until every copy in
    // the prior wave has reported its result, so KOT numbering/stamping cannot
    // race after an offline backlog. Unrelated orders remain concurrent.
    if (jobs.length) lastJobAt = Date.now();
    await processPrintSchedule(jobs, (job) => processPrintJob(job, sessionCfg));
    confirmedEmptyFor = res.data?.ok === true && Array.isArray(res.data.jobs) && !jobs.length
      ? sessionCfg : null;
    if (confirmedEmptyFor && nextEmptyPoll) nextEmptyPoll();
  } catch (e) {
    if (!printStatus.lastPollError) plog('Cloud print polling failed:', e.code || 'request_failed');
    printStatus.lastPollError = e.code || 'request_failed';
    nextDelay = 3000;
  } finally {
    printing = false;
  }
  return nextDelay;
}

// Self-scheduling poll loop — replaces the old fixed setInterval so the next
// long-poll opens IMMEDIATELY after the previous one answers (no dead gap
// between polls where a fresh job would sit unnoticed).
let pollLoopStop = null;
function startPollLoop() {
  let stopped = false;
  let timer = null;
  const nudge = () => {
    wakePollPending = true;
    if (!stopped && timer) { clearTimeout(timer); timer = null; tick(); }
  };
  pollLoopNudge = nudge;
  pollLoopStop = () => {
    stopped = true;
    if (timer) { clearTimeout(timer); timer = null; }
    if (pollLoopNudge === nudge) pollLoopNudge = null;
  };
  const tick = async () => {
    if (stopped) return;
    wakePollPending = false;
    let delay = 1500;
    try {
      delay = await pollPrintJobs();
    } catch (e) {
      delay = 3000; // pollPrintJobs never throws, but never let the loop die
    }
    if (stopped) return;
    // WebSocket wakeups accelerate this loop, but are not treated as a guarantee:
    // a half-open socket or missed gateway broadcast still gets a bounded HTTP
    // recovery poll without creating concurrent requests or a busy loop.
    delay = nextPollDelay(delay, realtimeHealthy, wakePollPending);
    timer = setTimeout(tick, delay);
  };
  tick();
}

function startPrinting(config) {
  stopPrinting();
  cfg = config;
  if (process.platform === 'win32') {
    windowsPrintMonitor = createWindowsPrintMonitor({ directory: app.getPath('userData'), session: config });
    if (windowsPrintMonitor) {
      const monitor = windowsPrintMonitor;
      windowsPrintTimer = setInterval(() => monitor.poll(), 5000);
      monitor.poll();
    }
  }
  printStatus.printingEnabled = true;
  plog('Silent printing started');

  reportPrinters();
  printersInterval = setInterval(reportPrinters, 5 * 60 * 1000);
  // v1.6.2: long-poll loop (was fixed 2s setInterval) — near-instant prints.
  startPollLoop();
  if (config.deviceUid && config.serverUrl && config.apiKey) {
    realtimeClient = new RealtimeWakeClient({
      WebSocket,
      url: realtimeUrl(config.serverUrl, config.deviceUid),
      apiKey: config.apiKey,
      onWake: () => { if (pollLoopNudge) pollLoopNudge(); },
      onState: (healthy) => {
        realtimeHealthy = healthy;
        if (!healthy && pollLoopNudge) pollLoopNudge();
      },
      log: plog,
    });
    realtimeClient.start();
  }
}

function stopPrinting() {
  clearInterval(windowsPrintTimer);
  windowsPrintTimer = null;
  windowsPrintMonitor?.stop();
  windowsPrintMonitor = null;
  if (printersInterval) { clearInterval(printersInterval); printersInterval = null; }
  if (pollLoopStop) { pollLoopStop(); pollLoopStop = null; }
  if (realtimeClient) { realtimeClient.stop(); realtimeClient = null; }
  realtimeHealthy = false;
  wakePollPending = false;
  if (jobsInterval) { clearInterval(jobsInterval); jobsInterval = null; }
  // Do not destroy per-printer windows or clear their chains here. stopAgent()
  // can be followed immediately by startAgent() with refreshed config; an
  // in-flight Windows spool callback must settle before the new session may
  // use that same printer lane. Electron closes hidden windows on process exit.
  cfg = null;
  confirmedEmptyFor = null;
  if (printStatus.printingEnabled) plog('Silent printing stopped');
  printStatus.printingEnabled = false;
}

// printHtml is also used by the NestPOS Desktop POS window bridge
// (pos-print-html IPC) for in-app silent receipt printing.

/**
 * Return the list of printers installed on this PC — used by the agent
 * setup screen's Receipt Printer dropdown so the shopkeeper can pick
 * their counter's printer without leaving the setup form.
 * Reuses the dedicated discovery window (creates one if not yet open).
 */
async function getLocalPrinters() {
  try {
    const win = getPrintWindow('__discovery__');
    const list = await win.webContents.getPrintersAsync();
    return (list || []).map(p => ({
      name: p.name,
      displayName: p.displayName || p.name,
      isDefault: !!p.isDefault,
    }));
  } catch (e) {
    plog('getLocalPrinters failed:', e.message);
    return [];
  }
}

/**
 * Force an immediate print-job poll (controlled pipeline claim path).
 * Used by Live Ops TEST_PRINT — does not invent local print jobs.
 */
function nudgePrintPoll() {
  if (typeof pollLoopNudge === 'function') {
    pollLoopNudge();
    return true;
  }
  return false;
}

function getWindowsPrintHistory() {
  return windowsPrintMonitor?.snapshot() ?? {
    health: process.platform === 'win32' ? 'inactive' : 'unsupported', lastChecked: null, printers: [], jobs: [],
  };
}

module.exports = { idleForUpdate, afterEmptyPoll, fencePrinter, getWindowsPrintHistory, setPaperProfiles, startPrinting, stopPrinting, getPrintStatus, printHtml, getLocalPrinters, reportPrinters, nudgePrintPoll };
