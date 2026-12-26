const axios = require('axios');
const fs = require('fs');
const path = require('path');
const os = require('os');
const { startPrinting, stopPrinting, getPrintStatus, reportPrinters, nudgePrintPoll } = require('./printer');
const { isCurrentHeartbeatRequest } = require('./heartbeat-guard');
const { replayCallbacks } = require('./callback-retry-policy');
const { describeResponse, decodeResponse } = require('./ims-result');
const { DiagnosticBuffer } = require('./diagnostic-buffer');
const { parseFiscalResult } = require('./fiscal-result');
const imsSoap = require('./ims-soap');
const imsDiscovery = require('./ims-discovery');
let discoveredIms = [];
let discoveredAt = 0;
const syncAlongsideIms = require('./pra-ims-bridge').createBridge({ axios, log: (...args) => log(...args) });

let pollInterval = null;
let heartbeatInterval = null;
let currentConfig = null;
let statusCallback = null;
let updateCallback = null;
let safeRestartHandler = null;

// Bounded in-memory log ring for Live Ops UPLOAD_REDACTED_LOGS (never ships secrets raw).
const LOG_RING_MAX = 80;
const logRing = [];

function pushLogLine(line) {
  const text = String(line == null ? '' : line).slice(0, 500);
  logRing.push(`${new Date().toISOString()} ${text}`);
  while (logRing.length > LOG_RING_MAX) logRing.shift();
}

function getRecentLogs(limit = 40) {
  const n = Math.max(1, Math.min(40, Number(limit) || 40));
  return logRing.slice(-n);
}

function setSafeRestartHandler(fn) {
  safeRestartHandler = typeof fn === 'function' ? fn : null;
}

// ─── Resilience state (Task 1062, Aug 2026) ─────────────────────────────────
// Offline "flapping" root cause: a single failed heartbeat/sync just waited
// for the next timer tick (30s/5s), the heartbeat awaited the whole callback-
// queue flush inside itself (up to 50 sequential 10s POSTs = beats starved),
// and nothing woke the agent after PC sleep / Wi-Fi drop. These guards keep
// ticks from overlapping, retry a failed beat quickly with jitter, and expose
// wakeAgent() so main.js can fire an immediate beat+sync on resume/reconnect.
let updateFence = false;
let commandFlights = 0;
let confirmedEmptyFor = null;
let wakeDeferred = false;
function fenceAgent(value) {
  updateFence = value;
  if (!value && wakeDeferred) {
    wakeDeferred = false;
    setTimeout(() => wakeAgent('deferred reconnect'), 0);
  }
}
function idleForUpdate() {
  const age = Date.now() - Date.parse(status.lastFiscalCheck);
  if (confirmedEmptyFor !== runGen || !status.running || !status.connected || status.fiscalConnectivity !== 'reachable' ||
      !(age >= 0 && age < 20000) || status.pendingCount !== 0 || commandFlights ||
      heartbeatInFlight || syncInFlight || flushInFlight || lanFlushInFlight ||
      sampleCallbackQueue().pending_callbacks !== 0) return false;
  try {
    return !fs.readdirSync(QUEUE_DIR).some(name => /^pra-ims-result-.*\.json/.test(name));
  } catch (e) { return e.code === 'ENOENT'; }
}
let heartbeatInFlight = false;
let syncInFlight = false;
let flushInFlight = false;
let heartbeatRetryTimer = null;
let heartbeatRetryCount = 0;
// Generation counter: bumped on every start/stop so retry timers scheduled by
// a previous run can never fire into a stopped/restarted agent.
let runGen = 0;
// Optional provider of extra heartbeat fields (set by main.js — e.g. NestPOS
// Desktop Offline Mode telemetry). Must return a plain object; failures are
// swallowed so telemetry can never break the heartbeat.
let heartbeatExtraProvider = null;

function setHeartbeatExtraProvider(fn) {
  heartbeatExtraProvider = typeof fn === 'function' ? fn : null;
}

// LAN Mode bridge (set by main.js): returns the running LAN server, or null.
// While the shop's internet is down the Caller ID phone can only reach that
// server, so the rings it collected are pushed here once a beat gets through.
let lanBridgeProvider = null;
let coreBridgeProvider = null;

function setLanBridge(fn) {
  lanBridgeProvider = typeof fn === 'function' ? fn : null;
}

function setCoreBridge(fn) {
  coreBridgeProvider = typeof fn === 'function' ? fn : null;
}

let lanFlushInFlight = false;

async function flushLanCallerEvents() {
  if (!currentConfig || !lanBridgeProvider) return;
  if (lanFlushInFlight) return; // one pusher — a retry must not double-post
  let lan = null;
  try { lan = lanBridgeProvider(); } catch (e) { return; }
  if (!lan || typeof lan.pendingEvents !== 'function') return;

  let pending = [];
  try { pending = lan.pendingEvents() || []; } catch (e) { return; }
  if (pending.length === 0) return;

  lanFlushInFlight = true;
  try {
    // 100 at a time — the server caps a batch at 200, and a shop that was off
    // the line all day must not send one giant request.
    const batch = pending.slice(0, 100);
    const res = await axios.post(
      `${currentConfig.serverUrl}/caller-events`,
      {
        events: batch.map((e) => ({
          // Identity of the ring. The phone's own uuid when it sent one;
          // otherwise a stable local one — the ring id ALONE would collide if
          // the buffer file were ever reset, so the ring time rides along.
          uuid: e.uuid || `lan-${e.id}-${e.at_ms}`,
          number: e.number,
          name: e.name,
          source: e.source,
          at: e.at_ms,
        })),
      },
      {
        headers: { Authorization: `Bearer ${currentConfig.apiKey}` },
        timeout: 15000,
      }
    );
    if (res.data && res.data.ok) {
      // Clear ONLY what the server acknowledged — anything else stays queued
      // for the next beat.
      lan.markSynced(batch.map((e) => e.id));
      log(`LAN caller rings synced: ${batch.length} sent, ${res.data.stored ?? 0} new`);
    }
  } catch (e) {
    // Line still bad / server unhappy — the rings stay in the LAN buffer and
    // the next successful beat tries again. Never noisy, never fatal.
    log('LAN caller sync deferred:', e.message);
  } finally {
    lanFlushInFlight = false;
  }
}

const status = {
  running: false,
  connected: false,
  lastSync: null,
  lastError: null,
  pendingCount: 0,
  submittedCount: 0,
  failedCount: 0,
  pendingCallbacks: 0,
  serverInfo: null,
  fiscalConnectivity: 'unknown',
  lastFiscalCheck: null,
};

const failedTxnIds = new Set();
const submittedTxnIds = new Set();

// Phase 4 — persistent callback retry queue.
// When `submit-result` fails (network/server blip), we save the payload to disk and replay it on every heartbeat.
const QUEUE_DIR = path.join(os.homedir(), '.taxnest-pra-agent');
const QUEUE_FILE = path.join(QUEUE_DIR, 'pending-callbacks.json');

function ensureQueueDir() {
  try { if (!fs.existsSync(QUEUE_DIR)) fs.mkdirSync(QUEUE_DIR, { recursive: true }); } catch (e) {}
}
function loadQueue() {
  try {
    ensureQueueDir();
    if (!fs.existsSync(QUEUE_FILE)) return [];
    return JSON.parse(fs.readFileSync(QUEUE_FILE, 'utf8') || '[]');
  } catch (e) { return []; }
}
// Sample only the existing /submit-result retry spool, not the separate
// pairing-scoped PRA-to-FBR IMS result journal. Do not alter replay behavior.
function sampleCallbackQueue() {
  let rows;
  try {
    rows = JSON.parse(fs.readFileSync(QUEUE_FILE, 'utf8'));
  } catch (error) {
    if (error?.code !== 'ENOENT') return { pending_callbacks: null, sampled_at: null };
    rows = [];
  }
  if (!Array.isArray(rows)) return { pending_callbacks: null, sampled_at: null };
  return { pending_callbacks: Math.min(100000, rows.length), sampled_at: new Date().toISOString() };
}
function saveQueue(queue) {
  try {
    ensureQueueDir();
    fs.writeFileSync(QUEUE_FILE, JSON.stringify(queue, null, 2));
  } catch (e) { log('Queue save failed:', e.message); }
}
function enqueueCallback(payload) {
  const q = loadQueue();
  // Dedupe by transaction_id — keep latest payload only
  const filtered = q.filter(p => p.transaction_id !== payload.transaction_id);
  filtered.push({ ...payload, _enqueuedAt: new Date().toISOString(), _attempts: 0 });
  saveQueue(filtered);
  status.pendingCallbacks = filtered.length;
}
async function flushCallbackQueue() {
  if (!currentConfig) return;
  // Single flusher at a time — the queue is replayed sequentially (ordered);
  // an overlapping second flush would double-POST the same callbacks.
  if (flushInFlight) return;
  flushInFlight = true;
  try {
    await flushCallbackQueueInner();
  } finally {
    flushInFlight = false;
  }
}

async function flushCallbackQueueInner() {
  let q = loadQueue();
  if (q.length === 0) {
    status.pendingCallbacks = 0;
    return;
  }
  log(`Flushing ${q.length} pending callback(s)…`);
  const remaining = await replayCallbacks(q, {
    canContinue: () => !!currentConfig,
    post: async (item) => {
      await axios.post(
        `${currentConfig.serverUrl}/submit-result`,
        {
          transaction_id: item.transaction_id,
          success: item.success,
          pra_invoice_number: item.pra_invoice_number,
          response: item.response,
          error: item.error,
          offline: item.offline || false,
          outcome_unknown: item.outcome_unknown || false,
          submission_claim: item.submission_claim || null,
          agent_version: item.agent_version || currentConfig.appVersion || '1.0.0',
          version: item.version || null,
          ims_version: item.ims_version || null,
          requested_environment: item.requested_environment || null,
          client_environment: item.client_environment || null,
        },
        { headers: { Authorization: `Bearer ${currentConfig.apiKey}` }, timeout: 10000 }
      );
    },
    log,
  });
  saveQueue(remaining);
  status.pendingCallbacks = remaining.length;
}

function getStatus() {
  return { ...status, deviceUid: currentConfig?.deviceUid || null, localIms: discoveredIms, printer: getPrintStatus() };
}

function notify() {
  if (statusCallback) statusCallback(getStatus());
}

function log(...args) {
  console.log('[Agent]', new Date().toISOString(), ...args);
  try {
    pushLogLine(args.map((a) => (typeof a === 'string' ? a : JSON.stringify(a))).join(' '));
  } catch (e) {
    pushLogLine(String(args[0] || ''));
  }
}

function clearHeartbeatRetry() {
  if (heartbeatRetryTimer) {
    clearTimeout(heartbeatRetryTimer);
    heartbeatRetryTimer = null;
  }
}

// After a FAILED beat, retry quickly (with jitter) instead of sitting red for
// the rest of the 30s tick — brief blips (router hiccup, slow server) recover
// in seconds. Capped at 2 quick retries; the regular interval remains the
// long-term driver, so a genuinely-down network never causes a retry storm.
function scheduleHeartbeatRetry() {
  if (!currentConfig) return;
  if (heartbeatRetryTimer) return;
  if (heartbeatRetryCount >= 2) return;
  heartbeatRetryCount += 1;
  const base = heartbeatRetryCount === 1 ? 3000 : 8000;
  const delay = base + Math.floor(Math.random() * 3000); // jitter
  const gen = runGen;
  heartbeatRetryTimer = setTimeout(() => {
    heartbeatRetryTimer = null;
    if (gen !== runGen || !currentConfig) return;
    log(`Heartbeat quick-retry #${heartbeatRetryCount}…`);
    heartbeat();
  }, delay);
}

async function heartbeat() {
  if (updateFence) return;
  if (!currentConfig) return;
  // Overlap guard: a slow beat (10s timeout) must never stack with the next
  // tick or a wake/retry-triggered beat.
  if (heartbeatInFlight) return heartbeatInFlight.done;
  const activeConfig = currentConfig;
  const requestConfig = Object.freeze({ ...activeConfig });
  const requestGen = runGen;
  let finishHeartbeat;
  const done = new Promise((resolve) => { finishHeartbeat = resolve; });
  const flight = { requestGen, done };
  heartbeatInFlight = flight;
  const stillCurrent = () => isCurrentHeartbeatRequest(requestGen, activeConfig, {
    runGen, currentConfig, running: status.running,
  });
  try {
    if (Date.now()-discoveredAt>60000) {
      discoveredIms = await imsDiscovery.discover(axios); discoveredAt=Date.now();
    }
    let extra = {};
    if (heartbeatExtraProvider) {
      try { extra = heartbeatExtraProvider() || {}; } catch (e) { extra = {}; }
    }
    if (extra.agent_diagnostics && typeof extra.agent_diagnostics === 'object') {
      const operational = extra.agent_diagnostics;
      extra = {
        ...extra,
        agent_diagnostics: { ...operational, queue: { ...operational.queue, ...sampleCallbackQueue() } },
      };
    }
    let diagnostics = null, diagnosticBatch = null;
    try {
      if (requestConfig.deviceUid) {
        diagnostics = new DiagnosticBuffer(QUEUE_DIR, requestConfig);
        diagnostics.capture(extra.agent_diagnostics);
        diagnosticBatch = diagnostics.batch();
      }
    } catch (_) { /* Diagnostic storage must never block heartbeat or billing. */ }
    const res = await axios.post(
      `${requestConfig.serverUrl}/heartbeat`,
      {
        version: requestConfig.appVersion || '1.0.0',
        update_guard: 'idle-v1',
        build: requestConfig.appBuild || null,
        company_id: requestConfig.companyId,
        // Per-counter routing (v1.9.0): persistent device identity so the
        // server can tell multi-counter installs (same key) apart.
        device_uid: requestConfig.deviceUid || null,
        hostname: requestConfig.hostname || null,
        local_fbr_ims: discoveredIms,
        // PC Name (v1.9.0): shopkeeper-entered friendly name ("Counter 1").
        // Sent only when non-blank; server never wipes an existing name on blank.
        pc_name: requestConfig.pcName || null,
        ...extra,
        ...(diagnosticBatch ? {diagnostic_evidence: diagnosticBatch} : {}),
      },
      {
        headers: { Authorization: `Bearer ${requestConfig.apiKey}` },
        timeout: 10000,
      }
    );
    // A delayed response belongs to the config/generation that made it. It
    // must not mark a replacement agent connected, invoke Core, or mutate any
    // other status after stop or a company/device switch.
    if (!stillCurrent()) return;
    try { if (diagnostics && diagnosticBatch) diagnostics.acknowledge(res.data?.diagnostic_evidence_ack, diagnosticBatch); } catch (_) { /* Preserve normal heartbeat on storage failure. */ }
    status.connected = true;
    status.serverInfo = res.data.company;
    status.lastError = null;
    heartbeatRetryCount = 0;
    clearHeartbeatRetry();
    if (coreBridgeProvider) {
      try { coreBridgeProvider(requestConfig, res.data || {}); } catch (e) {}
    }
    // Self-update: the server piggybacks the latest release info on every
    // heartbeat; main.js decides whether it is actually newer.
    // A custom endpoint may serve a private installation, but must never
    // authorize a public executable update. Reject redirected heartbeats.
    const updateOrigin = requestConfig.serverUrl === 'https://taxnest.pk/api/agent' &&
      requestConfig.apiKey && res.data.ok === true && requestConfig.companyId &&
      String(res.data.company?.id) === String(requestConfig.companyId) &&
      res.request?.res?.responseUrl === requestConfig.serverUrl + '/heartbeat';
    if (updateCallback) {
      try { updateCallback(updateOrigin && !flight.stockChanged ? res.data.agent_update : null, false, runGen); } catch (e) {}
    }

    const healed = res.data.healed || 0;
    const repromoted = res.data.repromoted || 0;
    const stuck = (res.data.stuck_transaction_ids || []).length;
    log(`Heartbeat OK · healed=${healed} repromoted=${repromoted} stuck=${stuck}`);

    // Live Ops pending commands (allow-listed). Background — never block beats.
    if (Array.isArray(res.data.pending_commands) && res.data.pending_commands.length > 0) {
      commandFlights++;
      try {
        const liveOps = require('./live-ops-commands');
        liveOps.processPendingCommands({
          config: requestConfig,
          commands: res.data.pending_commands,
          axios,
          log,
          syncOnce: () => syncOnce(),
          getStatus: () => getStatus(),
          getRecentLogs: (n) => getRecentLogs(n),
          refreshPrinters: async () => {
            await reportPrinters();
            return { reported: true, printers: getPrintStatus().printersReported };
          },
          enqueueTestPrint: async (payload) => {
            // Controlled pipeline only: never invent a local Windows print.
            // Server ENQUEUE_TEST_PRINT (or shop UI) creates pos_print_jobs;
            // this command refreshes printers and nudges the existing claim loop.
            await reportPrinters();
            const nudged = nudgePrintPoll();
            return {
              pipeline: 'pos_print_jobs',
              printers_refreshed: true,
              poll_nudged: !!nudged,
              note: nudged
                ? 'Print poll nudged — pending server test jobs will claim via silent print pipeline'
                : 'Printing loop not active; start agent printing first, or use server ENQUEUE_TEST_PRINT then RESYNC',
              payload_echo: payload && typeof payload === 'object' ? { has_printer: !!payload.printer } : {},
            };
          },
          requestRestart: (reason) => {
            if (typeof safeRestartHandler === 'function') {
              safeRestartHandler(reason || 'live_ops_safe_restart');
              return true;
            }
            return false;
          },
        }).catch(() => {}).finally(() => { commandFlights--; });
      } catch (e) { commandFlights--; }
    }

    // Force-update advertise (server sets force_update after owner-approved remediation).
    if (res.data.force_update && updateCallback && res.data.agent_update) {
      try { updateCallback(updateOrigin ? res.data.agent_update : null, false, runGen); } catch (e) {}
    }

    // Phase 4 — replay any callbacks that previously failed. Runs in the
    // BACKGROUND (still ordered — single flusher): up to 50 sequential 10s
    // POSTs must never sit inside the heartbeat's critical path, or one bad
    // patch of connectivity starves the beats and the badge flaps offline.
    flushCallbackQueue().catch(() => {});

    // LAN Mode: the line is clearly up (this beat landed), so hand the cloud
    // any caller rings that could only reach the shop's own PC. Background,
    // never inside the beat's critical path.
    flushLanCallerEvents().catch(() => {});

    // Phase 5 — if server reports stuck rows, trigger an immediate sync sweep
    if (stuck > 0 || repromoted > 0) {
      syncOnce().catch(() => {});
    }
  } catch (e) {
    if (!stillCurrent()) return;
    status.connected = false;
    // A later successful invoice poll does not reauthorize an offer.
    try { updateCallback?.(null, false, runGen, true); } catch (_) {}
    status.lastError = `Heartbeat failed: ${e.message}`;
    log('Heartbeat failed:', e.message);
    scheduleHeartbeatRetry();
  } finally {
    if (heartbeatInFlight === flight) heartbeatInFlight = false;
    finishHeartbeat();
  }
  if (stillCurrent()) notify();
}

async function syncOnce() {
  if (updateFence) return;
  if (!currentConfig) return;
  // Overlap guard: a shop with a slow PRA endpoint (30s/invoice) must never
  // stack 5s-tick sweeps — that caused duplicate submits of the same pending
  // rows to race each other.
  if (syncInFlight) return;
  syncInFlight = true;
  try {
    await syncOnceInner();
    await syncAlongsideIms(currentConfig);
  } finally {
    syncInFlight = false;
  }
}

async function syncOnceInner() {
  const startedAt = runGen;
  try {
    const res = await axios.get(`${currentConfig.serverUrl}/pending-invoices`, {
      headers: { Authorization: `Bearer ${currentConfig.apiKey}` },
      params: {
        // Additive evidence only. Older servers ignore these query values and
        // older agents remain supported when they omit them.
        version: currentConfig.appVersion || '1.0.0',
        device_uid: currentConfig.deviceUid || null,
      },
      timeout: 15000,
    });

    const { invoices, pra_endpoint, pra_token, pra_mode, pra_environment, count, fiscal_product } = res.data;
    confirmedEmptyFor = count === 0 && Array.isArray(invoices) && !invoices.length ? startedAt : null;
    status.fiscalConnectivity = 'reachable';
    status.lastFiscalCheck = new Date().toISOString();
    status.pendingCount = count;
    status.connected = true;
    notify();

    if (count === 0) {
      status.lastSync = new Date().toISOString();
      log('No pending invoices');
      notify();
      return;
    }

    log(`Found ${count} pending invoices`);

    for (const inv of invoices) {
      await submitToPra(inv, pra_endpoint, pra_token, pra_mode, pra_environment, fiscal_product === 'fbrpos');
    }

    status.lastSync = new Date().toISOString();
    notify();
  } catch (e) {
    status.fiscalConnectivity = 'unreachable';
    status.lastFiscalCheck = new Date().toISOString();
    status.connected = false;
    status.lastError = `Sync failed: ${e.message}`;
    log('Sync failed:', e.message);
    notify();
  }
}

function diagnosticScalar(data, keys, depth = 0) {
  if (!data || typeof data !== 'object' || depth > 3) return null;
  for (const [key, value] of Object.entries(data)) {
    if (keys.includes(String(key).toLowerCase()) && ['string', 'number'].includes(typeof value)) {
      const scalar = String(value).trim();
      if (scalar) return scalar.slice(0, 64);
    }
    const nested = diagnosticScalar(value, keys, depth + 1);
    if (nested) return nested;
  }
  return null;
}

function normaliseDiagnosticEnvironment(value) {
  const normalized = String(value || '').trim().toLowerCase();
  if (['production', 'prod', 'live'].includes(normalized)) return 'production';
  if (['test', 'testing', 'sandbox'].includes(normalized)) return 'test';
  return null;
}

function callbackDiagnostics(data, requestedEnvironment) {
  return {
    version: currentConfig?.appVersion || null,
    ims_version: diagnosticScalar(data, ['imsversion', 'ims_version', 'componentversion', 'component_version']),
    requested_environment: normaliseDiagnosticEnvironment(requestedEnvironment),
    // Only a value explicitly returned by the local component counts as
    // client-reported. The requested server setting is stored separately.
    client_environment: normaliseDiagnosticEnvironment(
      diagnosticScalar(data, ['environment', 'environmentname', 'environment_name', 'mode'])
    ),
  };
}

async function submitToPra(invoice, praEndpoint, praToken, praMode, praEnvironment = null, isFbrPos = false) {
  const isFiscalDevice = praMode === 'fiscal_device';
  const claimEvidence = invoice.submission_claim ? { submission_claim: invoice.submission_claim } : {};
  log(`Submitting txn ${invoice.transaction_id} to PRA${isFiscalDevice ? ' (Fiscal Device — localhost:8524)' : ''}`);

  try {
    // FBR-only protocol selection. PRA transport remains unchanged.
    let fiscalEndpoint = praEndpoint;
    if (isFbrPos && isFiscalDevice) {
      const candidates = (await imsDiscovery.discover(axios)).filter(s => new URL(s.url).port === new URL(praEndpoint).port);
      if (candidates.length > 1) throw new Error("FBR IMS discovery requires exactly one compatible service; no invoice sent");
      if (candidates.length === 1) fiscalEndpoint = candidates[0].url;
    }
    const praRes = imsSoap.endpoint(fiscalEndpoint) ? await imsSoap.submit(axios, fiscalEndpoint, invoice.payload) : await axios.post(fiscalEndpoint, invoice.payload, {
      headers: {
        Authorization: `Bearer ${praToken}`,
        'Content-Type': 'application/json',
      },
      timeout: 30000,
    });

    const data = isFbrPos ? decodeResponse(praRes.data) : praRes.data;
    const diagnostics = { ...(isFiscalDevice ? callbackDiagnostics(data, invoice.requested_environment || praEnvironment) : {}), ...claimEvidence,
      ...(isFbrPos && Number(praRes.status) >= 200 && Number(praRes.status) < 300 ? { ims_diagnostic: 'response_received', ims_response_fields: describeResponse(data) } : {}) };
    // Tolerant comparison — the local IMS Fiscal Device service may return Code as a NUMBER (100),
    // while the cloud API returns a string ('100'). A strict === would misreport success as failure.
    const fiscalResult = parseFiscalResult(data);
    const success = fiscalResult.accepted;
    const praInvoiceNumber = fiscalResult.number;

    if (success && praInvoiceNumber) {
      log(`✅ PRA accepted txn ${invoice.transaction_id}: ${praInvoiceNumber}`);
      await reportResult(invoice.transaction_id, true, praInvoiceNumber, data, null, false, diagnostics);
      if (failedTxnIds.has(invoice.transaction_id)) {
        failedTxnIds.delete(invoice.transaction_id);
        status.failedCount = failedTxnIds.size;
      }
      if (!submittedTxnIds.has(invoice.transaction_id)) {
        submittedTxnIds.add(invoice.transaction_id);
        status.submittedCount = submittedTxnIds.size;
      }
    } else {
      const err = data?.Response || data?.message || JSON.stringify(data);
      log(`❌ PRA rejected txn ${invoice.transaction_id}: ${err}`);
      // Pass any invoice number we DID receive — the server has a regex rescue
      // (fiscal-number pattern) that flips the row to 'submitted' if PRA actually issued one,
      // preventing a duplicate re-submission of an already-fiscalized bill.
      await reportResult(invoice.transaction_id, false, praInvoiceNumber || null,
        data && typeof data === 'object' ? data : null, err, false,
        { ...diagnostics, ...(isFbrPos && (success || !data || typeof data !== 'object' || !String(data.Code ?? data.code ?? '')) ? { outcome_unknown: true } : {}) });
      failedTxnIds.add(invoice.transaction_id);
      status.failedCount = failedTxnIds.size;
    }
  } catch (e) {
    let errMsg = e.response?.data ? JSON.stringify(e.response.data) : e.message;
    // Transport-level failure = IMS service down / no internet / timeout — NOT a PRA rejection.
    // These bills stay QUEUED (server marks them 'offline') and auto-sync when the service is back.
    const transportError = !e.response
      || /ECONNREFUSED|ENOTFOUND|ETIMEDOUT|ECONNABORTED|EHOSTUNREACH|ENETUNREACH|ECONNRESET|socket hang up|Network Error|timeout of/i
        .test(String(e.code || '') + ' ' + (e.message || ''));
    if (isFiscalDevice && /ECONNREFUSED|ENOTFOUND|ETIMEDOUT/i.test(e.message || '')) {
      errMsg = `IMS Fiscal Device service is NOT running on this PC (localhost:8524 unreachable). Install/start PRAL's IMS Fiscal Device software, then bills will sync automatically. (${e.message})`;
    }
    if (transportError) {
      const definitelyNotConnected = /ECONNREFUSED|ENOTFOUND|EHOSTUNREACH|ENETUNREACH/.test(String(e.code || ''));
      const unknownOutcome = isFbrPos && !definitelyNotConnected;
      log(unknownOutcome ? `Verification required for txn ${invoice.transaction_id}: ${errMsg}`
        : `Offline for txn ${invoice.transaction_id}, queued for retry: ${errMsg}`);
      await reportResult(
        invoice.transaction_id,
        false,
        null,
        e.response?.data,
        errMsg,
        true,
        { ...(isFiscalDevice ? callbackDiagnostics(e.response?.data, praEnvironment) : {}), ...claimEvidence,
          ...(unknownOutcome ? { outcome_unknown: true } : {}) }
      );
      // Not counted as "failed" — this is a connectivity wait, not a rejection.
      if (failedTxnIds.has(invoice.transaction_id)) {
        failedTxnIds.delete(invoice.transaction_id);
        status.failedCount = failedTxnIds.size;
      }
    } else {
      log(`❌ PRA error txn ${invoice.transaction_id}: ${errMsg}`);
      await reportResult(
        invoice.transaction_id,
        false,
        null,
        e.response?.data,
        errMsg,
        false,
        { ...(isFiscalDevice ? callbackDiagnostics(e.response?.data, praEnvironment) : {}), ...claimEvidence,
          ...(isFbrPos && Number(e.response?.status) >= 500 ? { outcome_unknown: true } : {}) }
      );
      failedTxnIds.add(invoice.transaction_id);
      status.failedCount = failedTxnIds.size;
    }
  }
}

async function reportResult(txnId, success, praInvoiceNumber, response, error, offline = false, diagnostics = {}) {
  const payload = {
    transaction_id: txnId,
    success,
    pra_invoice_number: praInvoiceNumber,
    response,
    error,
    offline,
    agent_version: currentConfig?.appVersion || '1.0.0',
    device_uid: currentConfig?.deviceUid || null,
    ...diagnostics,
  };
  try {
    await axios.post(
      `${currentConfig.serverUrl}/submit-result`,
      payload,
      {
        headers: { Authorization: `Bearer ${currentConfig.apiKey}` },
        timeout: 10000,
      }
    );
  } catch (e) {
    // Phase 4 — never lose a successful PRA result.
    // Persist the callback so we can replay it on the next heartbeat.
    log(`⚠️ Callback to server failed for txn ${txnId} (${e.message}) — queued for retry`);
    enqueueCallback(payload);
    notify();
  }
}

// Immediate beat + sync sweep — called by main.js on power resume and network
// reconnect so the badge recovers within seconds instead of waiting for the
// next 30s tick after PC sleep / Wi-Fi drop. In-flight guards make this safe
// to call at any time; a stopped agent ignores it.
function wakeAgent(reason) {
  if (!currentConfig || !status.running) return;
  // A network change invalidates the last empty poll even if registration
  // has temporarily fenced the heartbeat and sync loops.
  confirmedEmptyFor = null;
  if (updateFence) { wakeDeferred = true; return; }
  log(`Wake trigger (${reason || 'unknown'}) — immediate heartbeat + sync`);
  heartbeatRetryCount = 0;
  clearHeartbeatRetry();
  heartbeat().catch(() => {});
  syncOnce().catch(() => {});
}

function startAgent(config, onStatusChange, onAgentUpdate) {
  if (pollInterval || heartbeatInterval) {
    stopAgent();
  }

  runGen += 1;
  currentConfig = config;
  statusCallback = onStatusChange;
  updateCallback = onAgentUpdate || null;
  status.running = true;
  heartbeatRetryCount = 0;
  notify();

  log('Starting agent', { server: config.serverUrl, company: config.companyId });

  heartbeat();
  syncOnce();

  heartbeatInterval = setInterval(heartbeat, 30000);
  pollInterval = setInterval(syncOnce, 5000);

  // Silent printer routing — report printers + poll/print queued jobs.
  // Runs alongside PRA sync; harmless when the shop hasn't enabled it
  // (server just returns zero jobs).
  startPrinting(config);
}

function stopAgent() {
  stopPrinting();
  if (coreBridgeProvider) {
    try { coreBridgeProvider(null, null); } catch (e) {}
  }
  runGen += 1; // invalidate any pending quick-retry timers
  // Let a newly started configuration heartbeat immediately; an old request's
  // finally block is identity-guarded and cannot clear the new flight.
  heartbeatInFlight = false;
  clearHeartbeatRetry();
  heartbeatRetryCount = 0;
  if (pollInterval) {
    clearInterval(pollInterval);
    pollInterval = null;
  }
  if (heartbeatInterval) {
    clearInterval(heartbeatInterval);
    heartbeatInterval = null;
  }
  status.running = false;
  status.connected = false;
  notify();
  log('Agent stopped');
}

function getLocalConnectState(scope) {
  if (!scope || !currentConfig
    || scope.companyId !== currentConfig.companyId
    || scope.serverUrl !== currentConfig.serverUrl
    || scope.deviceUid !== currentConfig.deviceUid
    || scope.apiKey !== currentConfig.apiKey) {
    throw new Error('Connect Local API scope is inactive');
  }
  return { paired: status.running && status.connected, running: status.running };
}

module.exports = {
  idleForUpdate, fenceAgent, updateGeneration: () => runGen,
  invalidateStockOffer() {
    if (heartbeatInFlight) heartbeatInFlight.stockChanged = true;
  },
  startAgent,
  stopAgent,
  getStatus,
  getLocalConnectState,
  setHeartbeatExtraProvider,
  setLanBridge,
  setCoreBridge,
  wakeAgent,
  heartbeat,
  getRecentLogs,
  setSafeRestartHandler,
};
