// Keep process-scoped QA credentials out of spawned renderer/utility environments.
const connectLocalMode = process.env.TAXNEST_CONNECT_LOCAL_API_ENABLED === '1';
const connectLocalToken = connectLocalMode ? process.env.TAXNEST_CONNECT_LOCAL_API_TOKEN : undefined;
const connectSandboxIntake = connectLocalMode && process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_INTAKE_ENABLED === '1';
const connectSandboxIms = connectSandboxIntake && process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_IMS_ENABLED === '1';
const connectSandboxImsRecovery = connectSandboxIms || (connectSandboxIntake && process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_IMS_RECOVERY_ENABLED === '1');
const connectSandboxPrint = connectSandboxImsRecovery && process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_PRINT_ENABLED === '1';
const connectLabSetupUrl = process.env.TAXNEST_CONNECT_LAB_SETUP_AGENT_URL;
const connectLabStaging = Object.freeze({
  enabled: process.env.TAXNEST_CONNECT_LAB_STAGING_SETUP === '1',
  origin: process.env.TAXNEST_CONNECT_LAB_STAGING_ORIGIN,
  ip: process.env.TAXNEST_CONNECT_LAB_STAGING_IPV4,
});
const connectSandboxToken = connectSandboxIntake ? process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_TOKEN : undefined;
delete process.env.TAXNEST_CONNECT_LOCAL_API_TOKEN;
delete process.env.TAXNEST_CONNECT_LOCAL_SANDBOX_TOKEN;

const { app, BrowserWindow, Tray, Menu, ipcMain, Notification, nativeImage, shell, dialog, safeStorage } = require('electron');

// Silent printing from a hidden window renders BLANK pages on some Windows
// GPUs/drivers when hardware acceleration is on (live failure: ZFC Pizza
// Point, Jul 2026 — jobs report success, paper comes out empty on every
// queue, while manual visible-window prints work fine). CPU rasterization
// is more than enough for receipt-sized pages. MUST run before app ready.
app.disableHardwareAcceleration();

const path = require('path');
const fs = require('fs');
const os = require('os');
const crypto = require('crypto');
const { spawn } = require('child_process');
const axios = require('axios');
const Store = require('electron-store');
const { startAgent, stopAgent, getStatus, setHeartbeatExtraProvider, setLanBridge, setCoreBridge, wakeAgent, heartbeat, setSafeRestartHandler } = require('./src/agent');
const { validateUpdateInfo } = require('./src/release-manifest');
const { registerPortableUninstall } = require('./src/windows-uninstall');
const { buildUpdateHandoffScript } = require('./src/update-handoff');
const { canWriteUpdateDestination } = require('./src/update-install-access');
const { buildRecoveryScript, registerRecovery } = require('./src/update-recovery');
const { pruneCompletedRecovery } = require('./src/update-recovery-retention');
const { shouldStopHandoff, nextHandoff } = require('./src/update-retry');
const { failedHandoff, recoveryPending } = require('./src/update-install-result');
const { retireLegacyElectronLogin } = require('./src/windows-login-item');
const { heartbeatDiagnostics } = require('./src/heartbeat-diagnostics');
const offlineSnapshot = require('./src/offline-snapshot');
const { createLanServer } = require('./src/lan-server');
const { createLocalCoreLanTls, validWaiterAuthority } = require('./src/local-core/lan-tls');
const { loadOrCreateTlsIdentity } = require('./src/local-core/lan-tls-identity');
const { LocalCoreDomain } = require('./src/local-core/domain-engine');
const { EventStore } = require('./src/local-core/event-store');
const { heartbeatAllowsCore } = require('./src/local-core/lifecycle');
const { SafeStorageKeyProvider, loadOrCreateCoreKey } = require('./src/local-core/key-store');
const { CloudSyncClient } = require('./src/local-core/cloud-sync');
const { SnapshotSyncClient } = require('./src/local-core/snapshot-sync');
const { createEventIngress } = require('./src/local-core/ingress');
const { createSaleAcceptance } = require('./src/local-core/sale-acceptance');
const { createBackup, recoverInterruptedRestore } = require('./src/local-core/backup');
const { currentPrinterInventory, localCoreReadinessStatus, pairingReadinessGate } = require('./src/local-core/readiness');
const { printHtml: printHtmlSilent, getLocalPrinters, setPaperProfiles, getWindowsPrintHistory } = require('./src/printer');
const { drainLocalKotQueue } = require('./src/local-kot');
const { openPosWindow, getPosWindowRef, isPosWindowOpen, applyKiosk, openFbrPosWindow, isSecondaryPosPrintSender } = require('./src/pos-window');
const {
  DEFAULT_SERVER_URL,
  canonicalAgentServerUrl,
  migrateAgentConfig,
} = require('./src/server-url');

const DOWNLOAD_URL = 'https://taxnest.pk/download/agent?type=exe';
const { createCompanyConfigurator } = require('./src/company-configurator');
const BUILD_INFO = require('./src/build-info').loadBuildInfo(app.getVersion(), path.join(__dirname, 'build-info.json'));
const BUILD_TIMESTAMP = BUILD_INFO.build;
let updateInfo = { available: false, currentBuild: BUILD_TIMESTAMP };

// ─── Zip-based SELF-UPDATE ──────────────────────────────────────────────────
// The TaxNest server's heartbeat response carries `agent_update`
// = { version, zip_url, zip_size } (server-side cached GitHub latest-release
// info — agents never hit api.github.com directly, so shared-ISP rate limits
// can't break update checks; the zip itself downloads from GitHub's CDN).
// When the server advertises a NEWER version we download the portable zip,
// extract it with PowerShell (no extra deps), then hand off to a detached
// updater .cmd that kills this app, robocopies the new files over the install
// folder and relaunches. No NSIS installer / code-signing needed.
let updateInProgress = false;
// Per-version retry state (Task 1062): a failed download/extract used to be
// blocked for the WHOLE app run (attemptedVersions Set) — and shop agents run
// for weeks, so one bad Wi-Fi moment stranded the shop on the old version
// with a "Click to download" banner. Now each newer version is re-attempted
// on a backoff schedule while the server still advertises it, hard-capped so
// a truly poisoned zip can never download/restart-loop the shop.
const UPDATE_MAX_ATTEMPTS = 6;
const UPDATE_BACKOFF_MS = [2 * 60e3, 5 * 60e3, 15 * 60e3, 30 * 60e3, 60 * 60e3];
const updateAttempts = new Map(); // version -> { count, nextAt }
// Unlike in-memory download retries, a failed file-copy handoff survives an
// Agent restart. Without this guard the old executable starts, downloads the
// same ZIP, and launches the updater forever.
// Last self-update attempt outcome — piggybacked on the heartbeat so a stuck
// shop is VISIBLE server-side instead of silent.
let lastUpdateAttempt = null; // { target, stage, error, at }

function parseVer(v) {
  const m = String(v || '').trim().replace(/^v/i, '').match(/^(\d+)\.(\d+)\.(\d+)$/);
  return m ? [+m[1], +m[2], +m[3]] : null;
}

function isNewerVersion(remote, local) {
  const r = parseVer(remote);
  const l = parseVer(local);
  if (!r || !l) return false;
  for (let i = 0; i < 3; i++) {
    if (r[i] > l[i]) return true;
    if (r[i] < l[i]) return false;
  }
  return false;
}

let availableUpdate = null;
let offeredGeneration = null;
let offerTimestamp = 0;
let offerEpoch = 0;
function clearOffer(unavailable) {
  availableUpdate = null;
  offeredGeneration = null;
  offerTimestamp = 0;
  offerEpoch++;
  if (updateInfo.recoveryPending) return;
  const notify = updateInfo.available || updateInfo.checkUnavailable;
  updateInfo = {available:false, checkUnavailable:!!unavailable, currentBuild:app.getVersion()};
  if (notify) sendUpdateState();
}
function currentOffer(generation) {
  const age = Date.now() - offerTimestamp;
  return availableUpdate && generation === agentWork.updateGeneration() &&
    generation === offeredGeneration && age >= 0 && age < 45000;
}
let updateHandoff = false;
let reservationFlights = 0;
let transfer = null;
let nextExtractionAt = 0;
let externalCounter = false;
let lanTransitions = 0;
let uncertainListener = false;
const staging = require('./src/update-stage');
const updateSpace = require('./src/update-space');
const agentWork = require('./src/agent');
const printerWork = require('./src/printer');

function updateBlocker(manual) {
  try {
    // Closing a shell only hides it. Never infer an empty cart from focus,
    // keyboard inactivity or a renderer-supplied claim.
    if (isQuitting || getPosWindowRef(1) !== null || getPosWindowRef(2) !== null ||
        require('./src/pos-window').getFbrWindowRef() !== null || externalCounter || trustedPosScope) return 'counter';
    // A paired till may be reconnecting without a local journal or a window.
    // Never open the encrypted pairing records to decide update eligibility.
    if ((store.has('cashierClient') && store.get('cashierClient') !== false) || store.has('cashierLanClient') || store.has('cashierLanHost')) return 'lan';
    const lan = lanServer?.status();
    if (connectLocalMode || getLanSettings().enabled !== false || coreLanTls ||
        lanTransitions || uncertainListener || (lanServer && (lan?.running !== false ||
        lan.transitioning !== false || lan.pending_events !== 0 || lan.error !== null))) return 'lan';
    if (require('./src/lan-server').hasPendingCallerEvents(app.getPath('userData'))) return 'lan';
    if (!manual) {
      const seconds = require('electron').powerMonitor.getSystemIdleTime();
      if (!Number.isFinite(seconds) || seconds < 120) return 'active';
    }
    if (reservationFlights || localKotBusy || coreStartupError) return 'journal';
    if (!agentWork.idleForUpdate()) return 'sync';
    return staging.coreBlocker(path.join(app.getPath('userData'), 'local-core'), coreRuntime, getPosSettings().offlineMode);
  } catch (_) { return 'unknown'; }
}

function fenceHandoff(value) {
  updateHandoff = value;
  agentWork.fenceAgent(value);
  printerWork.fencePrinter(value);
}

function autoUpdateEnabled() {
  return store.get('autoUpdateEnabled') === true;
}

async function handleAgentUpdate(info, manual = false, generation = offeredGeneration, unavailable = false) {
  let workDir;
  let ownTransfer;
  let updStage = 'check'; // telemetry: which phase a failure happened in
  try {
    if (generation !== agentWork.updateGeneration() || updateHandoff) return;
    if (!info || !info.version || !info.zip_url) return clearOffer(unavailable || !!info);
    // Host pin: only ever download update zips from our own GitHub releases.
    // (No code-signing available, so a compromised/misconfigured server must
    // not be able to point agents at an arbitrary zip.)
    // Aug 2026: updates are moving to the public releases-only repo
    // (nestpos-releases) so the main source repo can go private. Accept BOTH
    // hosts during the transition — old agents pin only the taxnest host.
    const TRUSTED_UPDATE_HOSTS = [
      'https://github.com/jawadrao5555-alt/taxnest/releases/download/',
      'https://github.com/jawadrao5555-alt/nestpos-releases/releases/download/',
    ];
    if (!TRUSTED_UPDATE_HOSTS.some((h) => String(info.zip_url).startsWith(h))) {
      console.log('[self-update] REJECTED zip_url outside trusted release host');
      return clearOffer(true);
    }
    const manifestCheck = validateUpdateInfo(info, app.getVersion());
    if (!manifestCheck.ok) {
      console.log(`[self-update] REJECTED ${manifestCheck.code}; no bytes downloaded`);
      lastUpdateAttempt = { target: null, stage: 'manifest', error: manifestCheck.code, at: new Date().toISOString() };
      return clearOffer(true);
    }
    if (process.platform !== 'win32' || !app.isPackaged) return;
    const key = staging.offerKey(info, app.getVersion());
    if (!key || info.min_agent_version !== app.getVersion()) return clearOffer(true);
    if (manual && (!currentOffer(generation) || info !== availableUpdate)) return;
    if (!manual) {
      if (key !== staging.offerKey(availableUpdate, app.getVersion())) offerEpoch++;
      offerTimestamp = Date.now();
      availableUpdate = info;
      offeredGeneration = generation;
    }
    if (updateInProgress) return;
    if (!manual && !autoUpdateEnabled()) return;
    const priorHandoff = store.get('updateHandoffState') || {};
    if (recoveryPending(priorHandoff, (file, encoding) => fs.readFileSync(file, encoding))) {
      updateInfo = {
        available: true, downloading: false, latestBuild: info.version,
        currentBuild: app.getVersion(), downloadUrl: DOWNLOAD_URL,
        recoveryPending: true, manualRequired: true,
        error: 'An earlier installation has not finished. Windows recovery is pending.',
      };
      sendUpdateState();
      return; // do not overlap a live/interrupted copy or sweep its source ZIP
    }
    if (shouldStopHandoff(priorHandoff, info.version)) {
      updateInfo = {
        available: true, downloading: false, latestBuild: info.version,
        currentBuild: app.getVersion(), downloadUrl: DOWNLOAD_URL,
        autoRetrying: false, manualRequired: true,
        error: 'Automatic installation could not replace the running Agent. Close the Agent and install manually.',
      };
      lastUpdateAttempt = { target: info.version, stage: 'install', error: updateInfo.error, at: new Date().toISOString() };
      sendUpdateState();
      return;
    }
    // Backoff-gated retry (was: one attempt per version per run). This runs
    // on every heartbeat (~30s); the nextAt gate turns that into 2m/5m/15m/
    // 30m/60m re-attempts, capped at UPDATE_MAX_ATTEMPTS per app run.
    const attemptState = updateAttempts.get(info.version) || { count: 0, nextAt: 0 };
    if (attemptState.count >= UPDATE_MAX_ATTEMPTS) {
      // Auto-retry exhausted — NOW surface the manual download banner as the
      // way out (until then it stays quiet while retries are still pending).
      if (!updateInfo.manualRequired) {
        updateInfo = {
          available: true,
          downloading: false,
          latestBuild: info.version,
          currentBuild: BUILD_TIMESTAMP,
          downloadUrl: DOWNLOAD_URL,
          autoRetrying: false,
          manualRequired: true,
          error: updateInfo.error || 'Auto-update failed repeatedly',
        };
        sendUpdateState();
      }
      return;
    }
    if (Date.now() < attemptState.nextAt) return;
    const destDir = path.dirname(process.execPath);
    updStage = 'install_access';
    if (!canWriteUpdateDestination(destDir)) {
      updateInfo = {
        available: true, downloading: false, latestBuild: info.version,
        currentBuild: app.getVersion(), downloadUrl: DOWNLOAD_URL,
        manualRequired: true, installerPermissionRequired: true,
        error: 'Windows does not allow this Agent to update its installation folder. Use the official Windows installer with an administrator.',
      };
      lastUpdateAttempt = { target: info.version, stage: updStage, error: updateInfo.error, at: new Date().toISOString() };
      sendUpdateState();
      return;
    }
    const epoch = offerEpoch;
    const stillOffered = () => epoch === offerEpoch && currentOffer(generation) &&
      key === staging.offerKey(availableUpdate, app.getVersion()) &&
      (manual || autoUpdateEnabled()) && !ownTransfer?.signal.aborted;
    const defer = reason => {
      updateInProgress = false;
      transfer = null;
      if (reason === 'offer') {
        if (!currentOffer(generation) && availableUpdate && offeredGeneration === generation) return clearOffer(true);
        updateInfo = {available:false, checkUnavailable:true, currentBuild:app.getVersion()};
        sendUpdateState();
        return;
      }
      updateInfo = { available: true, latestBuild: info.version, currentBuild: app.getVersion(),
        deferred: reason, manual: !autoUpdateEnabled() };
      const space = reason.startsWith('space_');
      lastUpdateAttempt = {target:info.version, stage:space ? reason : 'deferred', error:space ? reason : null, at:new Date().toISOString()};
      sendUpdateState();
    };
    // .68 keeps its one-shot TEMP transfer. Require admission before
    // downloading as well as before extraction, backup and process exit.
    if (!manual && Date.now() < nextExtractionAt) return;
    updateInProgress = true;
    transfer = ownTransfer = new AbortController();
    // Finish the heartbeat callback itself before sampling fiscal work.
    await new Promise(resolve => setImmediate(resolve));
    if (!stillOffered()) return defer('offer');
    const initial = updateBlocker(manual);
    if (initial) return defer(initial);
    await printerWork.afterEmptyPoll();
    if (!stillOffered()) return defer('offer');
    const pending = updateBlocker(manual);
    if (pending || !printerWork.idleForUpdate()) return defer(pending || 'printer');
    workDir = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest-agent-update-' + Date.now() + '-'));
    updStage = 'download';
    updateInfo = { available: true, downloading: true, latestBuild: info.version, currentBuild: BUILD_TIMESTAMP,
      downloadUrl: DOWNLOAD_URL, progress: 0 };
    sendUpdateState();
    const zipPath = await staging.stage({
      root: workDir,
      info, current: app.getVersion(), signal: ownTransfer.signal,
      download: (url, options) => axios.get(url, options),
      progress: pct => {
        if (pct !== updateInfo.progress) {
          updateInfo = { ...updateInfo, progress: pct };
          sendUpdateState();
        }
      },
    });
    if (!stillOffered()) return defer('offer');
    const blocker = updateBlocker(manual);
    if (blocker) return defer(blocker);
    await printerWork.afterEmptyPoll();
    if (!stillOffered()) return defer('offer');
    const beforeExtract = updateBlocker(manual);
    if (beforeExtract || !printerWork.idleForUpdate()) return defer(beforeExtract || 'printer');
    // Do not repeatedly expand a large archive when work resumes mid-extraction.
    nextExtractionAt = Date.now() + 5 * 60000;

    const installKey = crypto.createHash('sha256').update(destDir.toLowerCase()).digest('hex').slice(0, 20);
    const recoveryRoot = path.join(app.getPath('userData'), 'update-recovery', installKey);
    const paths = {zip:zipPath, temp:os.tmpdir(), recovery:recoveryRoot, install:destDir};
    const beforeExpand = await updateSpace.plan(paths);
    if (!stillOffered()) return defer('offer');
    const capacity = beforeExpand();
    if (capacity) return defer(capacity);
    const resumed = updateBlocker(manual);
    if (resumed || !printerWork.idleForUpdate()) return defer(resumed || 'printer');

    // Best-effort sweep of stale update dirs (old fixed-name one included).
    // A dir that is some process's CWD refuses deletion — skip it silently;
    // it becomes deletable after the next reboot.
    try {
      for (const entry of fs.readdirSync(os.tmpdir())) {
        if (!/^taxnest-agent-update(-\d+(-[A-Za-z0-9]{6})?)?$/.test(entry)) continue;
        try {
          const stale = path.join(os.tmpdir(), entry), stat = fs.lstatSync(stale);
          // Never sweep another installation's live download/extraction.
          if (stat.isDirectory() && !stat.isSymbolicLink() && Date.now() - stat.mtimeMs > 7 * 86400e3)
            fs.rmSync(stale, { recursive: true, force: true });
        } catch (e) {}
      }
    } catch (e) {}
    const extractDir = path.join(workDir, 'extracted');

    // Extract with PowerShell — zero extra npm dependencies.
    updStage = 'extract';
    const extractStartedAt = Date.now();
    updateInfo = { ...updateInfo, preparing: true };
    sendUpdateState();
    await new Promise((resolve, reject) => {
      const psq = (s) => `'${String(s).replace(/'/g, "''")}'`;
      const ps = spawn('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command',
        `Expand-Archive -LiteralPath ${psq(zipPath)} -DestinationPath ${psq(extractDir)} -Force`], { windowsHide: true });
      let err = '';
      ps.stderr.on('data', (d) => { err += d.toString(); });
      ps.on('close', (code) => (code === 0 ? resolve() : reject(new Error(err || `Expand-Archive exited ${code}`))));
      ps.on('error', reject);
    });
    console.log('[self-update] package extracted in %d ms', Date.now() - extractStartedAt);

    // Locate the folder holding the new exe (zip root folder = TaxNest-PRA-Agent).
    updStage = 'locate';
    const exeName = path.basename(process.execPath);
    let srcDir = null;
    const candidates = [extractDir,
      ...fs.readdirSync(extractDir, { withFileTypes: true })
        .filter((e) => e.isDirectory())
        .map((e) => path.join(extractDir, e.name))];
    for (const dir of candidates) {
      if (fs.existsSync(path.join(dir, exeName))) { srcDir = dir; break; }
    }
    if (!srcDir) throw new Error(`${exeName} not found inside the update zip`);
    // Electron fs reads ASAR without evaluating any downloaded JavaScript.
    const archive = path.join(srcDir, 'resources', 'app.asar');
    const pkg = JSON.parse(fs.readFileSync(path.join(archive, 'package.json'), 'utf8'));
    const build = require('./src/build-info').loadBuildInfo(info.version, path.join(archive, 'build-info.json'));
    if (pkg.name !== info.product || pkg.version !== info.version || !build.builtAt) {
      throw new Error('Agent package version does not match release');
    }

    const handoffSpace = await updateSpace.plan({...paths, extracted:srcDir});
    // Never cancel a possible cloud print claim. Re-check all admissions
    // after extraction/poll, then fence synchronously before the next await.
    await printerWork.afterEmptyPoll();
    if (!stillOffered()) return defer('offer');
    const changed = updateBlocker(manual);
    if (changed || !printerWork.idleForUpdate()) return defer(changed || 'printer');
    const shortage = handoffSpace();
    if (shortage) return defer(shortage);
    fenceHandoff(true);
    updStage = 'handoff';
    // Do not put the only rollback copy in TEMP: Windows cleanup or the next
    // download's sweep may remove it after an interrupted installation.
    // This runs only after the pending-handoff guard above. Never delete a
    // pending/failed backup or the copy referenced by the durable journal.
    pruneCompletedRecovery(recoveryRoot, priorHandoff.recoveryPath);
    const recoveryDir = path.join(recoveryRoot, String(Date.now()));
    fs.mkdirSync(recoveryDir, { recursive: true });
    const backupDir = path.join(recoveryDir, 'backup');
    const cmdPath = path.join(recoveryDir, 'apply-update.cmd');
    const resultPath = path.join(recoveryDir, 'apply-update.result');
    const recoveryPath = path.join(recoveryDir, 'repair-update.cmd');
    const readyPath = path.join(recoveryDir, 'backup.ready');
    const exePath = path.join(destDir, exeName);
    // Shut down this instance via stopAgent()/app.quit() below. The
    // single-instance lock prevents a twin on this profile.
    // If files remain locked, robocopy restores the backup rather than
    // uninstalling another installation or touching saved config.
    const script = buildUpdateHandoffScript({
      exePath, srcDir, destDir, backupDir,
      logPath: path.join(recoveryDir, 'apply-update.log'),
      resultPath, sourcePid: process.pid, recoveryPath, readyPath,
    });
    fs.writeFileSync(recoveryPath, buildRecoveryScript({
      exePath, destDir, backupDir, readyPath, resultPath, recoveryPath,
      logPath: path.join(recoveryDir, 'repair-update.log'),
    }));
    fs.writeFileSync(cmdPath, script);
    // Arm recovery before persisting handoff or quitting. If Windows refuses
    // registration, keep this running installation and use normal backoff.
    await registerRecovery(exePath, recoveryPath);
    if (!stillOffered()) {
      fenceHandoff(false);
      return defer('offer');
    }
    // Registering Windows recovery can take up to 30 seconds. Input may
    // resume and even a previously empty fiscal or printer poll can expire.
    const lateBlocker = handoffSpace(recoveryDir) || updateBlocker(manual);
    if (lateBlocker || !printerWork.idleForUpdate()) {
      fenceHandoff(false);
      return defer(lateBlocker || 'printer');
    }
    fs.writeFileSync(resultPath, 'preparing');

    console.log('[self-update] handing off to updater script, quitting…');
    lastUpdateAttempt = { target: info.version, stage: 'handoff', error: null, at: new Date().toISOString() };
    updateInfo = { ...updateInfo, downloading: false, preparing: false, downloaded: true, progress: 100 };
    sendUpdateState();

    store.set('updateHandoffState', { ...nextHandoff(priorHandoff, info.version), resultPath, recoveryPath });
    await new Promise((resolve, reject) => {
      const child = spawn('cmd.exe', ['/d', '/v:off', '/s', '/c', `""${cmdPath}""`], { windowsVerbatimArguments: true, detached: true, stdio: 'ignore', windowsHide: true, cwd: recoveryDir });
      child.once('error', error => {
        try { fs.writeFileSync(resultPath, 'failed_updater_start'); } catch (_) {}
        reject(error);
      });
      child.once('spawn', () => { child.unref(); resolve(); });
    });
    // The updater now owns the extracted source. A shutdown notification
    // failure cannot release the admission fence or remove that source.
    isQuitting = true;
    try { stopAgent(); } catch (_) { console.log('[self-update] Agent shutdown notification failed'); }
    setTimeout(() => {
      app.quit();
      // If an Electron window/handle refuses graceful quit, only this Agent
      // instance exits. The detached updater waits for its exact PID.
      setTimeout(() => app.exit(0), 5000).unref();
    }, 500);
  } catch (e) {
    if (ownTransfer && updateHandoff) fenceHandoff(false);
    if (ownTransfer?.signal.aborted) {
      updateInProgress = false;
      updateInfo = {available:true, manualRequired:true, latestBuild:info.version, currentBuild:app.getVersion(), downloadUrl:DOWNLOAD_URL};
      sendUpdateState();
      return;
    }
    if (info?.version) {
      const count = updateAttempts.get(info.version)?.count || 0;
      const backoff = UPDATE_BACKOFF_MS[Math.min(count, UPDATE_BACKOFF_MS.length - 1)];
      updateAttempts.set(info.version, {count: count + 1, nextAt: Date.now() + backoff});
    }
    const reason = e?.code === 'ENOSPC' ? 'Insufficient disk space' :
      (updStage === 'download' ? 'Release transfer or digest check failed' :
        'Agent update failed at ' + updStage);
    console.log('[self-update]', reason);
    const attemptsSoFar = (updateAttempts.get(info && info.version) || { count: 0 }).count;
    const retryPending = attemptsSoFar < UPDATE_MAX_ATTEMPTS;
    // Heartbeat telemetry — the server stores this so a stuck shop is visible.
    lastUpdateAttempt = {
      target: (info && info.version) || null,
      stage: updStage,
      error: reason,
      at: new Date().toISOString(),
    };
    // While auto-retry is still pending, keep the banner QUIET (no "Click to
    // download" button) — staff should never need to act; retries handle it.
    updateInfo = {
      ...updateInfo,
      downloading: false,
      preparing: false,
      error: reason,
      downloaded: false,
      lowSpace: e?.code === 'ENOSPC',
      autoRetrying: retryPending && autoUpdateEnabled(),
      manualRequired: !retryPending,
    };
    sendUpdateState();
    updateInProgress = false;
  } finally {
    if (ownTransfer && transfer === ownTransfer) transfer = null;
    if (workDir && !updateHandoff) await fs.promises.rm(workDir, {recursive:true, force:true, maxRetries:2}).catch(() => {});
  }
}

function sendUpdateState() {
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.webContents.send('update-available', updateInfo);
  }
}

const store = new Store();
const { normalizePaperProfiles } = require('./src/thermal-paper');
setPaperProfiles(store.get('printerPaperProfiles', {}));
let mainWindow = null;
let tray = null;
let isQuitting = false;
let connectPrintScope = null;
let connectLocalStartup = Promise.resolve();
const { makeConnectLocalListenerLifecycle } = require('./src/connect-local-listener-lifecycle');
const connectLocalListener = makeConnectLocalListenerLifecycle(startConnectLocalCapabilitiesForScope);

function connectSetupWindow(event) {
  const web = mainWindow && !mainWindow.isDestroyed() && mainWindow.webContents;
  return web && event.sender === web && event.senderFrame === web.mainFrame
    && event.senderFrame.url === require('node:url').pathToFileURL(path.join(__dirname, 'index.html')).href;
}

ipcMain.handle('connect-lab-options', async event => {
  if (!connectSetupWindow(event)) return null;
  // The listener binds asynchronously. One read after startup returns its final capability.
  await connectLocalStartup;
  if (!connectSetupWindow(event)) return null;
  const setup = require('./src/connect-lab-setup');
  const id = setup.setupTarget(connectLabSetupUrl, connectLabStaging) ? setup.setupDeviceId(getDeviceUid()) : null;
  return { id, pc: id ? os.hostname() : null, canPrint: !!connectPrintScope,
    ...(id && connectLabStaging.enabled ? { setupOrigin: connectLabStaging.origin } : {}) };
});

ipcMain.handle('connect-lab-heartbeat', async (event, credential) => {
  if (!connectSetupWindow(event)) return false;
  return require('./src/connect-lab-setup').sendSetupHeartbeat(connectLabSetupUrl, getDeviceUid(), credential, connectLabStaging);
});

const printConnectReceipt = require('./src/connect-print-controller').createConnectReceiptPrinter({
  getScope: () => connectPrintScope,
  getPrinter: () => getMigratedAgentConfig()?.receiptPrinter,
  scopeActive: scope => {
    if (isQuitting || !mainWindow || mainWindow.isDestroyed()) return false;
    const state = require('./src/agent').getLocalConnectState(scope);
    return state.paired && state.running;
  },
  recover: (scope, recoveryId) => require('./src/connect-local-relay').makeSandboxIntakeRelay({
    agentUrl: scope.serverUrl, sandboxToken: connectSandboxToken, imsDeviceUid: scope.deviceUid,
    imsCompanyId: String(scope.companyId), imsSubmit: false,
  }).send('GET', { recoveryId, ims: true }),
  printers: getLocalPrinters, qr: value => require('qrcode').toDataURL(value),
  confirm: async (name, invoice, signal, localRequest) => (await dialog.showMessageBox(mainWindow, {
    type: 'question', buttons: ['Cancel', 'Print one copy'], defaultId: 0, cancelId: 0, signal,
    message: 'Print sandbox acknowledgement for ' + invoice + ' on ' + name + '?',
    detail: (localRequest ? 'A local application requested this copy. ' : '')
      + 'Check the printer before confirming a reprint. Each confirmation sends one copy.',
  })).response === 1,
  print: printHtmlSilent,
});

ipcMain.handle('connect-ims-print', async (event, id) =>
  connectSetupWindow(event) ? printConnectReceipt(id) : 'unavailable');

async function startConnectLocalCapabilitiesForScope(scope) {
  if (!connectLocalMode) return null;
  const port = Number(process.env.TAXNEST_CONNECT_LOCAL_API_PORT);
  if (!scope || !Number.isInteger(port) || port < 1024 || port > 65535) return null;
  try {
    const { startConnectLocalCapabilities } = require('./src/connect-local-capabilities');
    const { getLocalConnectState } = require('./src/agent');
    const listener = await startConnectLocalCapabilities({
      enabled: true, token: connectLocalToken, port, readState: () => getLocalConnectState(scope),
      ...(connectSandboxPrint ? { printReceipt: (id, signal) => printConnectReceipt(id, signal, true) } : {}),
      ...(connectSandboxIntake ? { intake: { agentUrl: scope.serverUrl, sandboxToken: connectSandboxToken,
        ...(connectSandboxImsRecovery ? { imsDeviceUid: scope.deviceUid, imsCompanyId: String(scope.companyId), imsSubmit: connectSandboxIms } : {}) } } : {}),
    });
    if (isQuitting) {
      listener.close();
      return null;
    }
    return listener;
  } catch {
    // A disabled, invalid or occupied probe must not affect the regular Agent.
    console.warn('[connect-local] capability listener unavailable');
    return null;
  }
}

function refreshConnectLocalCapabilities(scope) {
  // Config/API-key rotation must replace the listener bound to the previous
  // Agent scope. The lifecycle also closes a late listener from a stale start.
  connectPrintScope = null;
  connectLocalStartup = connectLocalListener.replace(scope).then(listener => {
    if (listener && connectSandboxImsRecovery && !isQuitting) connectPrintScope = scope;
    return listener;
  });
  return connectLocalStartup;
}


// Live Ops SAFE_AGENT_RESTART — Electron's documented self-relaunch only.
// No shell commands. Result POST is deferred by the command handler before this runs.
setSafeRestartHandler((reason) => {
  console.log('[live-ops] safe agent restart requested:', reason || 'live_ops_safe_restart');
  try {
    app.relaunch();
  } catch (e) {
    console.log('[live-ops] app.relaunch failed:', e && e.message);
    return false;
  }
  isQuitting = true;
  try { stopAgent(); } catch (e) {}
  setTimeout(() => {
    try { app.quit(); } catch (e) {}
  }, 400);
  return true;
});

function getMigratedAgentConfig() {
  const migrated = migrateAgentConfig(store.get('config'));
  if (migrated.changed) {
    store.set('config', migrated.config);
    console.log('[server-url] legacy TaxNest domain migrated to taxnest.pk');
  }
  return migrated.config;
}

// ─── NestPOS Desktop (POS screen shell) settings ────────────────────────────
function getPosSettings() {
  const s = store.get('posSettings') || {};
  return { cashierClient: store.get("cashierClient")===true, openOnStartup: !!s.openOnStartup, kiosk: !!s.kiosk, offlineMode: !!s.offlineMode, askDownloadLocation: !!s.askDownloadLocation };
}

function setPosSettings(next) {
  const current = store.get('posSettings') || {};
  store.set('posSettings', {
    ...current,
    openOnStartup: !!next.openOnStartup,
    kiosk: !!next.kiosk,
    offlineMode: !!next.offlineMode,
    askDownloadLocation: typeof next.askDownloadLocation === 'boolean' ? next.askDownloadLocation : !!current.askDownloadLocation,
  });
}

// ─── NestPOS LAN Mode (this PC becomes the shop's local server) ─────────────
// Opt-in. OFF = nothing listens and the agent behaves exactly as before.
// ON = waiter tablets and the Caller ID phone can reach this PC by IP, so the
// shop keeps working through an internet cut. See src/lan-server.js.
let lanServer = null;
let coreLanTls = null;
let coreRuntime = null;
let coreTimer = null;
let coreStartupError = null;
let coreBackupTelemetry = { last_success_at: null, last_failure_code: null, last_failure_at: null, backup_count: 0, backup_bytes: 0 };
let trustedPosScope = null;
let secondaryCashier = null;
const { secondarySaleSession } = require('./src/secondary-sale-session');
let trustedScopeGeneration = 0;
let lastPositiveCoreHeartbeat = null;
const cashierLan = require('./src/cashier-lan');
const cashierVault = cashierLan.vault(store,safeStorage);
const satellite = require('./src/cashier-client').cashierClient({
  storage:cashierVault, current:primarySession, heartbeat:()=>lastPositiveCoreHeartbeat,
  capture:(...args)=>offlineSnapshot.captureSnapshot(...args),
});
const cashierHost = cashierLan.host({
  storage:cashierVault, wake:()=>scheduleCoreSync(0),
  context() {
    const contents=getPosWindowRef()?.webContents;
    const settings=getLanSettings();
    const config=withAppMeta(store.get('config') || {});
    if (!contents || trustedPosScope?.webContents!==contents || !coreRuntime?.domain ||
        getPosSettings().cashierClient || !getPosSettings().offlineMode ||
        !settings.enabled || !settings.coreTlsEnabled || !heartbeatAllowsCore(config,lastPositiveCoreHeartbeat) ||
        !(Date.parse(trustedPosScope.lease?.expires_at)>Date.now())) return null;
    const origin=new URL(config.serverUrl).origin;
    if(new URL(contents.getURL()).origin!==origin) return null;
    return {runtime:coreRuntime,primary:currentCoreLanScope(),lease:trustedPosScope.lease,
      session:contents.session,origin};
  },
});
function cashierDispatch(event,action,input) {
  try {
    if(!event.senderFrame || event.senderFrame!==event.sender.mainFrame) return cashierLan.blocked();
    const origin=new URL(store.get('config').serverUrl).origin;
    return satellite.dispatch(event.sender,origin,action,input);
  } catch (_) {return cashierLan.blocked();}
}
const counterResume = require('./src/local-core/counter-resume');
let resumedPage = null;
let pendingPrimaryScope = null;
let primaryScopeRequest = 0;
function clearTrustedPosScope() {
  trustedScopeGeneration++;
  pendingPrimaryScope = null;
  trustedPosScope = null;
  resumedPage = null;
  if (!isQuitting) store.delete('counterResume');
}
function primarySession(ses, origin) {
  const win = getPosWindowRef();
  const config = withAppMeta(store.get('config') || {});
  if (!win || win.webContents.session !== ses || !getPosSettings().offlineMode ||
      !config.serverUrl || new URL(config.serverUrl).origin !== origin) return null;
  return { win, config };
}
offlineSnapshot.setCounterHooks({
  async saved(ses,origin,page) {
    if(getPosSettings().cashierClient) return satellite.cached(ses,origin,page);
    const generation = trustedScopeGeneration;
    const cookies = await ses.cookies.get({url:origin+'/pos/invoice/create'});
    const current = primarySession(ses,origin);
    if (!current || generation !== trustedScopeGeneration || current.win.webContents !== trustedPosScope?.webContents) return;
    const blob = counterResume.seal(safeStorage,{config:current.config,origin,cookies},
      trustedPosScope,lastPositiveCoreHeartbeat,page);
    if (blob) store.set('counterResume',blob);
  },
  active(ses,origin) {
    if(getPosSettings().cashierClient) return satellite.active(ses,origin);
    return resumedPage && primarySession(ses,origin) && trustedPosScope &&
      Date.parse(trustedPosScope.lease.expires_at)>Date.now() ? resumedPage : null;
  },
  async resume(ses,origin,readPage) {
    const generation = trustedScopeGeneration;
    if(getPosSettings().cashierClient) return satellite.cached(ses,origin,null,readPage);
    const blob = store.get('counterResume');
    if (!blob || trustedPosScope) return null;
    const cookies = await ses.cookies.get({url:origin+'/pos/invoice/create'});
    const current = primarySession(ses,origin);
    if (!current) return null;
    const {config,win} = current;
    const data = counterResume.restore(safeStorage,{config,origin,cookies},blob);
    if (!data) return null;
    const response = await readPage(data.page);
    if (!response || generation !== trustedScopeGeneration || trustedPosScope ||
        store.get('counterResume') !== blob || primarySession(ses,origin)?.win !== win) return null;
    // A fresh denial invalidates the sealed grant. An already live heartbeat
    // always wins over the cached one, including its waiter lease list.
    const heartbeat = lastPositiveCoreHeartbeat || data.heartbeat;
    if (!heartbeatAllowsCore(config,heartbeat)) return null;
    trustedPosScope = {...data.scope,webContents:win.webContents};
    lastPositiveCoreHeartbeat = heartbeat;
    try {
      openLocalCoreRuntime(config);
      const snapshot = coreLanDomain()?.snapshot();
      const request = {...data.scope,action:'order.hold',pra_reporting_enabled:snapshot?.settings?.pra_reporting_enabled};
      const ready = require('./src/local-core/counter-admission').counterAdmission(
        currentCoreLanScope(),data.scope.lease,snapshot,request);
      if (!ready.ready) throw Error('counter_unavailable');
      resumedPage = data.page;
      const lan = getLanSettings();
      if (lan.enabled && lan.coreTlsEnabled) coreLanInstance().start().catch(()=>{});
      return response;
    } catch (_) {
      stopCoreRuntime(true);
      return null;
    }
  },
});
async function refreshTrustedPosScope(ses, origin, attempt = 0) {
  if(getPosSettings().cashierClient) return satellite.refresh(ses,origin);
  const pw = getPosWindowRef();
  if (!pw || !ses || !origin) return null;
  const generation = trustedScopeGeneration;
  const contents = pw.webContents;
  const configAtStart = store.get('config') || {};
  const request = ++primaryScopeRequest;
  pendingPrimaryScope = null;
  const missing = !trustedPosScope;
  const device = getDeviceUid();
  const current = () => {
    try {
      const url = new URL(contents.getURL());
      const config = store.get('config') || {};
      return missing && !trustedPosScope && !isQuitting && !updateHandoff &&
        url.protocol === 'https:' && !getPosSettings().cashierClient &&
        request === primaryScopeRequest && generation === trustedScopeGeneration &&
        primarySession(ses,origin)?.win.webContents === contents && device === getDeviceUid() &&
        config.companyId === configAtStart.companyId && config.apiKey === configAtStart.apiKey &&
        config.serverUrl === configAtStart.serverUrl && url.origin === origin &&
        /^\/pos\/invoice\/create\/?$/.test(url.pathname);
    } catch (_) { return false; }
  };
  // Only replay a missed primary login fetch. A heartbeat is never a grant.
  const missed = () => {
    // A lost response may already have issued an unused lease. Bound retries.
    if (attempt < 3 && current()) pendingPrimaryScope = () => {
      if (current()) void refreshTrustedPosScope(ses, origin, attempt + 1);
    };
    return null;
  };
  let received = false;
  try {
    const response = await ses.fetch(origin + '/pos/desktop/local-core-scope', {
      credentials:'include', cache:'no-store', signal:AbortSignal.timeout(15000),
      ...(attempt ? { redirect:'manual' } : {}),
      headers: {
      Accept: 'application/json',
      'X-NestPOS-Device-Uid': getDeviceUid(),
      'X-NestPOS-Counter-Resume': '1',
      'X-NestPOS-Head-Office': '1',
    } });
    received = true;
    if (!response.redirected && [502,503,504].includes(response.status)) return missed();
    if (generation === trustedScopeGeneration && ([401,403,419].includes(response.status) ||
        (response.status === 422 && trustedPosScope?.lease?.head_office === true))) {
      clearTrustedPosScope();
      return null;
    }
    const data = response.ok ? await response.json() : null;
    const config = store.get('config') || {};
    if (request !== primaryScopeRequest || (attempt && (!current() || response.redirected)) ||
        generation !== trustedScopeGeneration || !getPosWindowRef() ||
        getPosWindowRef().webContents !== contents || config.companyId !== configAtStart.companyId ||
        !data || !data.success || String(data.company_id) !== String(config.companyId || '') ||
        (!/^[1-9]\d*$/.test(String(data.branch_id)) && !(data.branch_id === '0' && data.lease?.head_office === true)) || !/^[1-9]\d*$/.test(String(data.user_id))) return null;
    const lease = data.lease;
    if (!lease || !lease.lease_id || !lease.token || !lease.chain || !lease.chain.signing_secret) return null;
    const leaseScope = lease.scope || {};
    if (String(leaseScope.company_id || '') !== String(data.company_id) ||
        String(leaseScope.branch_id || '') !== String(data.branch_id) ||
        String(leaseScope.user_id || '') !== String(data.user_id) ||
        String(leaseScope.device_uid || leaseScope.device_id || '') !== getDeviceUid() ||
        (leaseScope.device_uid && leaseScope.device_id &&
         String(leaseScope.device_uid) !== String(leaseScope.device_id))) return null;
    trustedPosScope = { company_id: String(data.company_id), branch_id: String(data.branch_id),
      user_id: String(data.user_id), webContents: contents, configCompanyId: String(config.companyId || ''),
      device_uid: getDeviceUid(), lease, sessionBinding:data.desktop_resume };
    // A lease is tied to the logged-in user/branch. Never retain a domain made
    // under an older login's authority.
    if (coreRuntime && coreRuntime.domain) {
      try { coreRuntime.domain.close(); } catch (e) {}
      coreRuntime.idleInspection = undefined;
      coreRuntime.domain = null;
      coreRuntime.snapshotClient = null;
    }
    if (attempt) scheduleCoreSync(0);
    return trustedPosScope;
  } catch (e) { return received ? null : missed(); }
}

// ── Offline KOT drain ───────────────────────────────────────────────────
// Local Core holds (waiter tablet / counter during an internet cut) queue a
// LOCAL-ONLY kitchen slip in the domain's print_queue. This loop prints them
// on the shop PC's silent printer. It never touches the cloud print-job poll:
// the cloud learns of the slip from the order.held event (local handoff), and
// stamps the lines printed ONLY from the durable print.complete ack this
// drain issues after the paper really came out. If the shop PC gives up
// (handoff window over) it hands the slip back and the cloud prints it.
const LOCAL_KOT_DRAIN_MS = 3000;
let localKotTimer = null;
let localKotBusy = false;
function scheduleLocalKotDrain(delayMs) {
  if (localKotTimer) clearTimeout(localKotTimer);
  localKotTimer = setTimeout(async () => {
    localKotTimer = null;
    if (updateHandoff || localKotBusy) { scheduleLocalKotDrain(LOCAL_KOT_DRAIN_MS); return; }
    localKotBusy = true;
    try {
      const domain = coreRuntime && coreRuntime.domain;
      if (domain) {
        const drained = await drainLocalKotQueue(domain, {
          printHtml: printHtmlSilent,
          onUncertain: (orderId) => {
            if (!coreRuntime || coreRuntime.domain !== domain || !orderId) return;
            coreRuntime.interruptedKotOrders = [...new Set([String(orderId), ...(coreRuntime.interruptedKotOrders || [])])].slice(0, 50);
            wakeAgent('local-kot-interrupted');
          },
          deviceId: coreRuntime.deviceUid,
          scope: currentCoreLanScope(),
          log: (line) => console.log(line),
        });
        // The ack/hand-back is an outbox event: let it travel now, not on the
        // next 5 s tick, so the cloud's handoff clock sees it as early as possible.
        if (drained && (drained.acked || drained.handed_back)) {
          try { scheduleCoreSync(250); } catch (e) {}
        }
      }
    } catch (e) {
      console.log('[local-kot] drain error: ' + (e && e.message ? e.message : e));
    } finally {
      localKotBusy = false;
      if (coreRuntime) scheduleLocalKotDrain(LOCAL_KOT_DRAIN_MS);
    }
  }, Number.isFinite(delayMs) ? delayMs : LOCAL_KOT_DRAIN_MS);
}

function stopCoreRuntime(clearScope) {
  if (coreTimer) { clearTimeout(coreTimer); coreTimer = null; }
  if (localKotTimer) { clearTimeout(localKotTimer); localKotTimer = null; }
  try { if (coreLanTls) coreLanTls.stop(); } catch (e) {}
  try { if (coreRuntime && coreRuntime.domain) coreRuntime.domain.close(); } catch (e) {}
  try { if (coreRuntime && coreRuntime.store) coreRuntime.store.close(); } catch (e) {}
  coreRuntime = null;
  if (clearScope) clearTrustedPosScope();
}

function coreEndpoint(serverUrl) {
  return String(serverUrl || '').replace(/\/+$/, '') + '/v2/events';
}

function scheduleCoreSync(delay) {
  if (!coreRuntime || coreRuntime.syncing) return;
  // A new sale or heartbeat cannot override a failed batch's retry floor.
  delay = Math.max(delay || 0, (coreRuntime.retryAt || 0) - Date.now());
  if (coreTimer) clearTimeout(coreTimer);
  coreTimer = setTimeout(async () => {
    const runtime = coreRuntime;
    if (!runtime) return;
    if (updateHandoff) return scheduleCoreSync(1000);
    runtime.syncing = true;
    const result = await runtime.client.sync().catch(() => ({ok:false}));
    if (runtime !== coreRuntime) return;
    if (result.ok && trustedPosScope && lastPositiveCoreHeartbeat) {
      try {
        const domain = coreLanDomain();
        if (domain && !runtime.snapshotClient) {
          const config = store.get('config') || {};
          runtime.snapshotClient = new SnapshotSyncClient({
            domain,
            // Immutable identity captured from the positive heartbeat/config
            // boundary. Domain sharing intentionally clears EventStore's old
            // single-device gate, so it is not an identity source.
            deviceUid: runtime.deviceUid,
            scopeProvider: currentCoreLanScope,
            leaseProvider: () => trustedPosScope && trustedPosScope.lease,
            heartbeatProvider: () => lastPositiveCoreHeartbeat,
            request: async (query) => {
              const owner = trustedPosScope;
              const stillCurrent = () => owner && owner === trustedPosScope && runtime === coreRuntime && domain === runtime.domain;
              if (!stillCurrent()) throw new Error('snapshot_scope_changed');
              const response = await axios.post(String(config.serverUrl || '').replace(/\/+$/, '') + '/v2/snapshot', query, {
                headers: { Authorization: 'Bearer ' + config.apiKey }, timeout: 30000,
              }).catch(error => {
                if (stillCurrent() && [401,403,419].includes(error.response?.status)) clearTrustedPosScope();
                throw error;
              });
              if (!stillCurrent()) throw new Error('snapshot_scope_changed');
              return response.data;
            },
          });
        }
        const current = trustedPosScope;
        const snapshot = await runtime.snapshotClient?.sync();
        if (snapshot?.ok && current && current === trustedPosScope && runtime === coreRuntime) {
          // The second window may predate the primary journal. Never wait
          // for its own authenticated web session on the primary sync path.
          void cashierHost.check().catch(()=>{});
          void secondaryCashier?.snapshotReady().catch(() => {});
          const origin = new URL(current.webContents.getURL()).origin;
          const session = current.webContents.session;
          void require('./src/local-core/counter-renewal').renewCounter({
            current, runtime, origin,
            stillCurrent: () => runtime === coreRuntime && current === trustedPosScope &&
              !!primarySession(session, origin) && current.webContents === getPosWindowRef()?.webContents,
            invalidate: clearTrustedPosScope,
            capture: () => offlineSnapshot.captureSnapshot(session, origin, origin + '/pos/invoice/create').catch(()=>{}),
          });
        }
      } catch (e) {
        console.log('[local-core] inbound snapshot refused:', e && e.code, e && e.message);
      }
    }
    if (runtime !== coreRuntime) return;
    runtime.syncing = false;
    runtime.failures = result.ok ? 0 : Math.min(runtime.failures + 1, 5);
    runtime.retryAt = result.ok ? 0 : Date.now() + Math.min(30000 * Math.pow(2, runtime.failures - 1), 10 * 60 * 1000);
    scheduleCoreSync(result.ok ? 30000 : 0);
  }, delay);
}

function openLocalCoreRuntime(config) {
  const companyId = String(config.companyId || '');
  const deviceUid = String(config.deviceUid || '');
  if (!companyId || !deviceUid) {
    stopCoreRuntime(true);
    coreStartupError = { code: 'core_scope_unavailable', message: 'Local Core requires company and device identity',
      at: new Date().toISOString() };
    return { enabled: false, error: coreStartupError.code };
  }
  const crypto_ = require('crypto');
  const partition = crypto_.createHash('sha256').update(companyId + '\n' + deviceUid).digest('hex');
  const credentialFingerprint = crypto_.createHash('sha256').update(String(config.apiKey || '')).digest('hex');
  const runtimeKey = partition + '|' + String(config.serverUrl || '') + '|' + credentialFingerprint;
  if (coreRuntime && coreRuntime.key === runtimeKey) {
    scheduleCoreSync(0);
    return coreRuntime.store.status();
  }
  // Reopening the same company/device must not erase a valid POS login scope.
  if (coreRuntime && (coreRuntime.companyId !== companyId ||
      coreRuntime.deviceUid !== deviceUid)) clearTrustedPosScope();
  stopCoreRuntime(false);
  try {
    const root = path.join(app.getPath('userData'), 'local-core');
    const encryption = loadOrCreateCoreKey({
      dataDir: root,
      keyProvider: new SafeStorageKeyProvider(safeStorage),
    });
    const partitionDir = path.join(root, partition);
    recoverInterruptedRestore(partitionDir);
    const store_ = new EventStore({
      dataDir: partitionDir,
      encryptionKey: encryption.key,
      encryptionKeyId: encryption.keyId,
      authorityScope: { company_id: companyId, device_id: deviceUid },
    });
    if (store_.readOnly) throw new Error('Local Core journal authentication failed');
    const runtime = {
      key: runtimeKey, partition, companyId, deviceUid, store: store_, encryptionKey: Buffer.from(encryption.key),
      encryptionKeyId: encryption.keyId, partitionDir, domain: null, failures: 0,
      client: new CloudSyncClient({
        store: store_,
        deviceUid,
        request: async (wire) => {
          const response = await axios.post(coreEndpoint(config.serverUrl), wire, {
            headers: { Authorization: 'Bearer ' + config.apiKey },
            timeout: 15000,
          });
          return response.data;
        },
      }),
    };
    coreRuntime = runtime;
    coreStartupError = null;
    // The authenticated heartbeat opened this company's encrypted partition.
    // Inspect old print claims before starting a new drain. A claim that never
    // reached transport can be retried; an interrupted transport needs staff
    // confirmation because paper may already be in the kitchen.
    runtime.interruptedKotOrders = [];
    try {
      const domainStateFile = path.join(partitionDir, require('./src/local-core/domain-engine').DOMAIN_STATE_FILE);
      if (fs.existsSync(domainStateFile)) {
        const inspector = new LocalCoreDomain({ dataDir: partitionDir, encryptionKey: encryption.key,
          encryptionKeyId: encryption.keyId, eventStore: store_ });
        try {
          runtime.inspectedGeneration = inspector.state.generation ?? 0;
          runtime.idleInspection = staging.domainBlocker(inspector.state);
          runtime.interruptedKotOrders = inspector.interruptedLocalPrints().map((job) => job.order_id)
            .filter((id) => typeof id === 'string').slice(0, 50);
        } finally { inspector.close(); }
      } else {
        runtime.inspectedGeneration = 0;
        runtime.idleInspection = null;
      }
    } catch (e) {
      // A corrupt or unavailable state must still fail closed. Never infer a
      // completed print or retry a possible kitchen slip on inspection error.
      console.log('[local-kot] interrupted print inspection failed:', e && e.code || 'unknown');
    }
    if (secondaryCashier) void secondaryCashier.refresh();
    scheduleLocalKotDrain(LOCAL_KOT_DRAIN_MS);
    if (runtime.interruptedKotOrders.length) {
      console.log('[local-kot] uncertain kitchen print outcomes:', runtime.interruptedKotOrders.length);
      try { wakeAgent('local-kot-interrupted'); } catch (e) {}
    }
    // Scope and heartbeat may arrive in either order. Refresh from the owning
    // authenticated Electron session after a successful open; stale responses
    // are rejected by refreshTrustedPosScope's generation/config/window checks.
    try {
      const pw = getPosWindowRef();
      const origin = pw && new URL(pw.webContents.getURL()).origin;
      if (!trustedPosScope && pw && origin && /^https?:$/.test(new URL(origin).protocol)) refreshTrustedPosScope(pw.webContents.session, origin);
    } catch (e) {}
    try {
      const retained = Number(store.get('localCoreBackupMaxRetained'));
      const backupResult = createBackup({
        store: store_,
        encryptionKey: encryption.key,
        encryptionKeyId: encryption.keyId,
        partition,
        backupDir: path.join(app.getPath('userData'), 'local-core-backups'),
        automatic: true,
        maxRetained: Number.isInteger(retained) && retained >= 0 ? retained : 7,
      });
      coreBackupTelemetry = { last_success_at: new Date().toISOString(), last_failure_code: null, last_failure_at: null,
        backup_count: backupResult.backup_count, backup_bytes: backupResult.backup_bytes };
    } catch (e) {
      coreBackupTelemetry = Object.assign({}, coreBackupTelemetry, { last_failure_code: 'local_core_backup_failed',
        last_failure_at: new Date().toISOString() });
      console.log('[local-core] backup failed: local_core_backup_failed');
    }
    scheduleCoreSync(0);
    return store_.status();
  } catch (e) {
    stopCoreRuntime(false);
    coreStartupError = {
      code: 'core_secure_storage_unavailable',
      message: String((e && e.message) || 'Local Core secure storage failed').slice(0, 240),
      at: new Date().toISOString(),
    };
    console.log('[local-core] startup refused:', coreStartupError.message);
    return { enabled: false, error: coreStartupError.code };
  }
}

function applyCoreHeartbeat(config, heartbeat) {
  if (!getPosSettings().offlineMode || !heartbeatAllowsCore(config, heartbeat)) {
    lastPositiveCoreHeartbeat = null;
    if (getPosSettings().cashierClient) satellite.clear();
    stopCoreRuntime(true);
    coreStartupError = null;
    return { enabled: false };
  }
  lastPositiveCoreHeartbeat = Object.assign({}, heartbeat, { positive: true, at_ms: Date.now() });
  if (getPosSettings().cashierClient) {
    const contents=getPosWindowRef()?.webContents;
    if(contents && contents.getURL().startsWith(new URL(config.serverUrl).origin+'/pos/invoice/create'))
      void satellite.refresh(contents.session,new URL(config.serverUrl).origin);
    return {enabled:false};
  }
  const result = openLocalCoreRuntime(config);
  if (coreRuntime && pendingPrimaryScope && !updateHandoff) {
    const retry = pendingPrimaryScope;
    pendingPrimaryScope = null;
    retry();
  }
  const lan = getLanSettings();
  if (lan.enabled && lan.coreTlsEnabled && coreRuntime) {
    try { coreLanInstance().start().catch((e) => console.log('[local-core-lan] start refused:', e && e.message)); } catch (e) {}
  }
  return result;
}

function applyLocalCoreSetting() {
  if (!getPosSettings().offlineMode) {
    lastPositiveCoreHeartbeat = null;
    if (getPosSettings().cashierClient) satellite.clear();
    stopCoreRuntime(true);
    coreStartupError = null;
  } else {
    // Enabling locally does not open storage. Ask for a fresh authenticated
    // heartbeat; only its positive company/device gate may open Core.
    try { wakeAgent('local-core-setting'); } catch (e) {}
  }
}

function getLanSettings() {
  const s = store.get('lanSettings') || {};
  const port = Number(s.port);
  return {
    enabled: !!s.enabled,
    coreTlsEnabled: !!s.coreTlsEnabled,
    port: Number.isInteger(port) && port > 0 && port <= 65535 ? port : 8531,
  };
}

function setLanSettings(next) {
  const port = Number(next && next.port);
  store.set('lanSettings', {
    enabled: !!(next && next.enabled),
    coreTlsEnabled: !!(next && next.coreTlsEnabled),
    port: Number.isInteger(port) && port > 0 && port <= 65535 ? port : 8531,
  });
}

function currentCoreLanScope() {
  if (!coreRuntime || !trustedPosScope) return null;
  return {
    company_id: coreRuntime.companyId,
    branch_id: trustedPosScope.branch_id,
    device_id: coreRuntime.deviceUid,
    user_id: trustedPosScope.user_id,
  };
}

function waiterAuthorityForToken(token) {
  const heartbeat = lastPositiveCoreHeartbeat || {};
  const details = heartbeat.local_core && typeof heartbeat.local_core === 'object' ? heartbeat.local_core : {};
  const leases = Array.isArray(details.waiter_leases) ? details.waiter_leases :
    (Array.isArray(heartbeat.waiter_leases) ? heartbeat.waiter_leases : []);
  const lease = leases.find((candidate) => candidate && String(candidate.token || '') === String(token || ''));
  if (!lease || lease.revoked === true || lease.role !== 'waiter') return null;
  const authority = coreRuntime ? { company_id: coreRuntime.companyId, device_id: coreRuntime.deviceUid } : {};
  if (String(lease.company_id || '') !== String(authority.company_id || '') ||
      String(lease.device_id || authority.device_id || '') !== String(authority.device_id || '')) return null;
  return Object.assign({}, lease, {
    device_id: String(authority.device_id || ''),
    permissions: Array.isArray(lease.permissions) ? lease.permissions :
      (Array.isArray(lease.allowed_actions) ? lease.allowed_actions : []),
  });
}

function currentWaiterPairingAuthority() {
  const heartbeat = lastPositiveCoreHeartbeat || {};
  const details = heartbeat.local_core && typeof heartbeat.local_core === 'object' ? heartbeat.local_core : {};
  if (details.waiter_pairing_lease && details.waiter_pairing_lease.token) {
    return waiterAuthorityForToken(details.waiter_pairing_lease.token);
  }
  const leases = Array.isArray(details.waiter_leases) ? details.waiter_leases :
    (Array.isArray(heartbeat.waiter_leases) ? heartbeat.waiter_leases : []);
  const active = leases.map((lease) => waiterAuthorityForToken(lease && lease.token)).filter(Boolean);
  return active.length === 1 ? active[0] : null;
}

function coreLanDomain(boundScope, waiterAuthority) {
  if (waiterAuthority) {
    if (!coreRuntime || !boundScope || waiterAuthority.role !== 'waiter') return null;
    const domain = coreLanDomain();
    if (!domain || String(boundScope.company_id) !== String(domain.state.scope.company_id) ||
        String(boundScope.branch_id) !== String(domain.state.scope.branch_id)) return null;
    const lease = waiterAuthority;
    const explicitWaiterActions = (Array.isArray(lease.permissions) ? lease.permissions : [])
      .filter((action) => ['order.cancel', 'order.settle'].includes(action));
    const waiterActions = Array.from(new Set([
      'order.hold', 'order.claim',
      'table.claim', 'table.release', 'table.shift',
    ].concat(explicitWaiterActions)));
    domain.registerActorSession({
      lease_id: lease.lease_id, token: lease.token,
      signing_secret: lease.chain.signing_secret,
      next_sequence: lease.chain.next_sequence, prev_hash: lease.chain.prev_hash,
      allowed_actions: waiterActions, permissions: waiterActions, role: 'waiter',
      expires_at_ms: Number.isFinite(Number(lease.expires_at))
        ? Number(lease.expires_at) : Date.parse(String(lease.expires_at)),
      staff_session_id: lease.staff_session_id, owner: false, scope: boundScope,
      allow_rotation: true,
    });
    return domain;
  }
  const scope = currentCoreLanScope();
  if (!scope || !coreRuntime) return null;
  if (boundScope && ['company_id', 'branch_id'].some(
    (key) => String(boundScope[key] || '') !== String(scope[key] || '')
  )) return null;
  if (!coreRuntime.domain) {
    const lease = trustedPosScope.lease;
    coreRuntime.domain = new LocalCoreDomain({
      dataDir: coreRuntime.partitionDir,
      encryptionKey: coreRuntime.encryptionKey,
      encryptionKeyId: coreRuntime.encryptionKeyId,
      authorityScope: scope,
      eventStore: coreRuntime.store,
      isTrustedOwner: () => false,
      authority: {
        lease_id: lease.lease_id, token: lease.token, head_office:lease.head_office===true,
        signing_secret: lease.chain.signing_secret,
        next_sequence: lease.chain.next_sequence,
        prev_hash: lease.chain.prev_hash,
        allowed_actions: lease.allowed_actions,
        expires_at: lease.expires_at,
        // The renderer never supplies this authority. The authenticated
        // server-issued allow-list remains enforced, while Desktop does not
        // require a second synthetic staff shift merely to use the same login.
        owner: true,
        scope,
      },
      allowAuthorityRotation: true,
    });
  }
  return coreRuntime.domain;
}

function coreLanInstance() {
  if (!coreLanTls) {
    if (!safeStorage.isEncryptionAvailable()) throw new Error('OS safeStorage unavailable');
    const identity = loadOrCreateTlsIdentity({
      dataDir: app.getPath('userData'),
      protector: {
        protect: (bytes) => safeStorage.encryptString(bytes.toString('base64')),
        unprotect: (bytes) => Buffer.from(safeStorage.decryptString(bytes), 'base64'),
      },
    });
    coreLanTls = createLocalCoreLanTls({
      cashier:cashierHost,
      dataDir: app.getPath('userData'),
      port: getLanSettings().port < 65535 ? getLanSettings().port + 1 : 8532,
      identity,
      domainProvider: coreLanDomain,
      waiterAuthorityProvider: waiterAuthorityForToken,
      pairingAuthorityProvider: currentWaiterPairingAuthority,
      actorRegistrar: (scope, authority) => !!coreLanDomain(scope, authority),
      actorRevoker: (scope) => {
        try { return !!(coreRuntime && coreRuntime.domain && coreRuntime.domain.revokeActorSession(scope)); }
        catch (e) { return false; }
      },
    });
  }
  return coreLanTls;
}

function lanInstance() {
  if (!lanServer) {
    lanServer = createLanServer({
      dataDir: app.getPath('userData'),
      port: getLanSettings().port,
      version: app.getVersion(),
      // Asked fresh on every browser hit, so a device that opens the address
      // right after the shop switched LAN Mode off reads a plain sentence
      // instead of a half-alive page.
      isEnabled: () => getLanSettings().enabled,
      log: (m) => console.log('[lan]', m),
    });
  }
  return lanServer;
}

// Restart the listener to match the saved settings. Always stop first so a
// port change actually moves the server instead of leaving the old one up.
async function applyLanSettings() {
  lanTransitions++;
  try { return await transitionLanSettings(); }
  finally { lanTransitions--; }
}

async function transitionLanSettings() {
  const s = getLanSettings();
  const srv = lanInstance();
  try { await srv.stop(); } catch (e) { uncertainListener = true; }
  try { if (coreLanTls) await coreLanTls.stop(); } catch (e) { uncertainListener = true; }
  // Recreate so a changed base port moves the TLS listener as well. The
  // certificate remains the same per-install identity in safeStorage.
  coreLanTls = null;
  if (s.enabled) {
    try { await srv.start(s.port); } catch (e) { console.log('[lan] start failed:', e && e.message); }
    if (s.coreTlsEnabled && coreRuntime) {
      try { await coreLanInstance().start(); } catch (e) { console.log('[local-core-lan] start refused:', e && e.message); }
    }
  }
  return srv.status();
}

function openPos(slotNumber = 1) {
  if (updateHandoff) return false;
  try {
    const config = getMigratedAgentConfig();
    const posConfig =
      config && config.serverUrl ? config : { serverUrl: DEFAULT_SERVER_URL };
    const s = getPosSettings();
    if (slotNumber === 2) {
      if (s.cashierClient) return false;
      // A second login must not replace the single paired Agent or Local Core scope.
      const win = openPosWindow(posConfig, {
        slotNumber,
        shouldAskDownloadLocation: () => getPosSettings().askDownloadLocation,
        isQuitting: () => isQuitting,
      });
      if (!win.secondarySaleSession) {
        const origin = new URL(posConfig.serverUrl).origin;
        win.secondarySaleSession = secondarySaleSession(win, origin, () => {
          const config = getMigratedAgentConfig();
          return coreRuntime && config && String(config.companyId) === coreRuntime.companyId &&
            new URL(config.serverUrl).origin === origin && getPosSettings().offlineMode ? coreRuntime : null;
        });
      }
      secondaryCashier = win.secondarySaleSession;
      return true;
    }
    openPosWindow(posConfig, {
      cashierClient: s.cashierClient,
      kiosk: s.kiosk,
      isOfflineEnabled: () => getPosSettings().offlineMode,
      shouldAskDownloadLocation: () => getPosSettings().askDownloadLocation,
      onKioskToggle: (kioskNow) => {
        setPosSettings({ ...getPosSettings(), kiosk: kioskNow });
        buildTrayMenu();
      },
      onLoggedIn: async (ses, origin, isCurrent) => {
        const configured = await autoConfigureAgent(ses, origin, 'pos', isCurrent);
        if (isCurrent()) await refreshTrustedPosScope(ses, origin);
        return configured;
      },
      // Keep-alive (v1.5.2): POS window hides on close and must only REALLY
      // close when the whole app is quitting (tray Quit / self-update).
      isQuitting: () => isQuitting,
    });
    const posWin = getPosWindowRef();
    if (posWin && !posWin.__localCoreScopeWired) {
      posWin.__localCoreScopeWired = true;
      posWin.webContents.on('did-navigate', (_e, url) => {
        if (/\/pos\/(login|logout)(?:[/?#]|$)/.test(String(url))) {
          clearTrustedPosScope();
          if(getPosSettings().cashierClient && store.get('cashierLanClient')) {
            try {
              const client=cashierVault.read('cashierLanClient');
              if (client?.key || client?.pending) satellite.clear();
            } catch (_) {satellite.clear();}
          } else cashierHost.revoke();
        }
      });
      posWin.on('closed', clearTrustedPosScope);
    }
    // First open "installs" NestPOS as its own app: Desktop + Start Menu
    // shortcuts with the NestPOS icon (relaunch straight into the POS).
    try {
      if (process.platform === 'win32' && !store.get('posShortcutCreated')) {
        createNestposShortcuts(true);
      }
    } catch (e) {}
    return true;
  } catch (e) {
    console.log('[pos-window] open failed:', e && e.message);
    return false;
  }
}

// FBR POS window (v1.6.0): simpler second shell window for the FBR panel.
// Failure here must never touch the agent or the PRA POS window.
function openFbrPos() {
  if (updateHandoff) return false;
  try {
    const config = getMigratedAgentConfig();
    const posConfig =
      config && config.serverUrl ? config : { serverUrl: DEFAULT_SERVER_URL };
    openFbrPosWindow(posConfig, { isQuitting: () => isQuitting,
      onLoggedIn: (ses, origin, isCurrent) => autoConfigureAgent(ses, origin, 'fbrpos', isCurrent),
    });
    return true;
  } catch (e) {
    console.log('[fbr-window] open failed:', e && e.message);
    return false;
  }
}

// ─── NestPOS as a SEPARATE app (Desktop icon + own taskbar identity) ────────
// The POS window already carries its own Windows AppUserModelID
// ('com.taxnest.nestpos', set in pos-window.js) so it groups separately on
// the taskbar with its own icon and can be pinned. These shortcuts complete
// the picture: a "NestPOS" icon on the Desktop + Start Menu that launches
// this same exe with --pos, which opens the POS screen directly (agent stays
// in the tray). Exe name/path untouched — self-update keeps shortcuts valid.
function nestposIconPath() {
  const candidates = [
    path.join(process.resourcesPath || '', 'nestpos.ico'),
    path.join(__dirname, 'assets', 'nestpos.ico'),
  ];
  for (const p of candidates) {
    try { if (p && fs.existsSync(p)) return p; } catch (e) {}
  }
  return null;
}

function createNestposShortcuts(showNote) {
  if (process.platform !== 'win32') return false;
  try {
    const shortcutOpts = {
      target: process.execPath,
      args: '--pos',
      description: 'NestPOS — POS sale screen (billing, printing, PRA sync)',
      appUserModelId: 'com.taxnest.nestpos',
    };
    const ico = nestposIconPath();
    if (ico) {
      shortcutOpts.icon = ico;
      shortcutOpts.iconIndex = 0;
    }
    const targets = [
      path.join(app.getPath('desktop'), 'NestPOS.lnk'),
      path.join(
        app.getPath('appData'),
        'Microsoft', 'Windows', 'Start Menu', 'Programs', 'NestPOS.lnk'
      ),
    ];
    let ok = false;
    for (const lnk of targets) {
      try {
        if (shell.writeShortcutLink(lnk, 'create', shortcutOpts)) ok = true;
      } catch (e) {
        console.log('[nestpos-shortcut] write failed:', lnk, e && e.message);
      }
    }
    if (ok) {
      store.set('posShortcutCreated', true);
      if (showNote && Notification.isSupported()) {
        new Notification({
          title: 'NestPOS installed',
          body: 'NestPOS icon has been added to your Desktop — next time open the POS straight from there.',
        }).show();
      }
    }
    return ok;
  } catch (e) {
    console.log('[nestpos-shortcut] failed:', e && e.message);
    return false;
  }
}

// Authenticated first-run pairing confirms the company's identity before any
// new company or rotated key replaces local credentials. Legacy Agents retain
// their existing endpoint; this new client never falls back around confirmation.
const autoConfigureAgent = createCompanyConfigurator({
  getConfig: () => getMigratedAgentConfig(),
  saveConfig: config => store.set('config', config),
  showMessageBox: options => dialog.showMessageBox(options),
  onConfigured: config => {
    clearTrustedPosScope();
    stopAgent();
    const scope = withAppMeta(config);
    startAgent(scope, sendStatusUpdate, handleAgentUpdate);
    refreshConnectLocalCapabilities(scope);
    try {
      if (mainWindow && !mainWindow.isDestroyed()) {
        mainWindow.webContents.send('config-autofilled', { companyId: config.companyId });
      }
    } catch (_) {}
  },
});

function createWindow(startHidden) {
  mainWindow = new BrowserWindow({
    width: 720,
    height: 720,
    minWidth: 600,
    minHeight: 600,
    title: 'TaxNest PRA Sync Agent',
    icon: path.join(__dirname, 'assets', 'icon.png'),
    show: !startHidden,
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
    },
    autoHideMenuBar: true,
  });

  mainWindow.loadFile('index.html');

  mainWindow.on('close', (e) => {
    if (!isQuitting) {
      e.preventDefault();
      mainWindow.hide();
      if (Notification.isSupported()) {
        new Notification({
          title: 'TaxNest Agent',
          body: 'Agent is still running in the system tray. Right-click the icon to quit.',
        }).show();
      }
      return false;
    }
  });
}

function createTray() {
  const iconPath = path.join(__dirname, 'assets', 'tray.png');
  let icon;
  try {
    icon = nativeImage.createFromPath(iconPath);
    if (icon.isEmpty()) icon = nativeImage.createEmpty();
  } catch (e) {
    icon = nativeImage.createEmpty();
  }

  tray = new Tray(icon);
  tray.setToolTip('NestPOS Desktop — TaxNest PRA Sync Agent');

  buildTrayMenu();
  tray.on('click', () => mainWindow && mainWindow.show());
}

function buildTrayMenu() {
  if (!tray) return;
  const posSettings = getPosSettings();
  const contextMenu = Menu.buildFromTemplate([
    {
      label: 'Open POS 1',
      click: () => openPos(),
    },
    {
      label: 'Open POS 2',
      click: () => openPos(2),
    },
    {
      label: 'Open FBR POS Screen',
      click: () => openFbrPos(),
    },
    {
      label: 'Add NestPOS Icon to Desktop',
      click: () => createNestposShortcuts(true),
    },
    {
      label: 'Kiosk Mode (POS full-screen)',
      type: 'checkbox',
      checked: posSettings.kiosk,
      click: (item) => {
        setPosSettings({ ...getPosSettings(), kiosk: item.checked });
        applyKiosk(item.checked);
      },
    },
    { type: 'separator' },
    {
      label: 'Agent Settings / Status',
      click: () => mainWindow && mainWindow.show(),
    },
    { label: `TaxNest PRA Agent v${app.getVersion()}`, enabled: false },
    { type: 'separator' },
    {
      label: 'Quit Agent',
      click: () => {
        isQuitting = true;
        stopAgent();
        app.quit();
      },
    },
  ]);

  tray.setContextMenu(contextMenu);
}

// ONE instance only — launching the NestPOS desktop icon (or the agent again)
// while the agent is already running must NOT start a twin agent (two agents
// = double heartbeats + double silent prints). The second launch forwards its
// argv here and exits; we open/focus the POS window or the agent window.
const gotInstanceLock = app.requestSingleInstanceLock();
if (!gotInstanceLock) {
  // Losing instance: quit immediately. ALL startup below lives inside the
  // else-branch so a losing instance can never briefly run a twin agent
  // (createWindow/createTray/startAgent) before quit lands.
  app.quit();
} else {
  app.on('second-instance', (_event, argv) => {
    // whenReady guard: survives the boot race (login-item auto-start + user
    // double-clicks the NestPOS icon before this instance is ready).
    app.whenReady().then(() => {
      try {
        if ((argv || []).includes('--pos')) {
          openPos();
          return;
        }
        if (mainWindow && !mainWindow.isDestroyed()) {
          mainWindow.show();
          mainWindow.focus();
        }
      } catch (e) {}
    });
  });

  app.whenReady().then(() => {
    const previousUpdate = store.get('updateHandoffState');
    if (previousUpdate && !isNewerVersion(previousUpdate.target, app.getVersion()) &&
        !recoveryPending(previousUpdate, (file, encoding) => fs.readFileSync(file, encoding))) {
      store.delete('updateHandoffState'); // target version actually started
    } else if (previousUpdate) {
      lastUpdateAttempt = failedHandoff(previousUpdate, app.getVersion(), isNewerVersion,
        (file, encoding) => fs.readFileSync(file, encoding));
    }
    // Agent windows keep the agent identity; the POS window overrides its own
    // AppUserModelID in pos-window.js so NestPOS groups separately on the taskbar.
    try { app.setAppUserModelId('com.taxnest.pra-agent'); } catch (e) {}

    // Belt & braces for the CWD-lock trap: whatever directory we were launched
    // from (an older updater script used to start us inside its temp workDir),
    // move to the install dir so this process never holds a temp dir hostage.
    try { process.chdir(path.dirname(process.execPath)); } catch (e) {}

    // Self-updating ZIP installs used to create uninstall.bat without a
    // Windows Installed Apps entry. Repair them on startup; NSIS installs are
    // ignored because their executable lives outside the portable directory.
    if (process.platform === 'win32' && app.isPackaged) {
      registerPortableUninstall({ version: app.getVersion() }).catch(() => {});
    }

    // Offline Mode telemetry: every heartbeat reports whether NestPOS Desktop
    // Offline Mode is ON and when the sale-screen snapshot was last captured,
    // so admins can spot stale snapshots remotely. Read lazily each beat (the
    // toggle can change at runtime); any failure = fields simply omitted.
    setHeartbeatExtraProvider(() => {
      const out = { offline_mode: getPosSettings().offlineMode ? 1 : 0 };
      try {
        const info = offlineSnapshot.snapshotInfo();
        out.snapshot_saved_at = info && info.savedAt ? info.savedAt : null;
      } catch (e) {
        out.snapshot_saved_at = null;
      }
      // Self-update telemetry (Task 1062): only sent AFTER an attempt happened
      // this run — absent fields must never wipe server-stored values.
      if (lastUpdateAttempt && lastUpdateAttempt.target) {
        out.update_target = lastUpdateAttempt.target;
        out.update_stage = lastUpdateAttempt.stage || null;
        out.update_error = lastUpdateAttempt.error || null;
        out.update_attempted_at = lastUpdateAttempt.at || null;
      }
      out.agent_diagnostics = heartbeatDiagnostics(getStatus());
      if (getPosSettings().offlineMode) {
        if (coreRuntime && coreRuntime.interruptedKotOrders && coreRuntime.interruptedKotOrders.length) {
          out.local_kot_interrupted_order_ids = coreRuntime.interruptedKotOrders;
        }
        if (coreStartupError) {
          out.local_core_error_code = coreStartupError.code;
          out.local_core_error = coreStartupError.message;
          out.local_core_error_at = coreStartupError.at;
        } else if (coreRuntime && coreRuntime.store) {
          const coreStatus = coreRuntime.store.status();
          out.local_core_pending = coreStatus.pending_count;
          out.local_core_read_only = coreStatus.read_only ? 1 : 0;
          out.local_core_storage_full = coreStatus.storage_full ? 1 : 0;
        }
        // Aggregate health only: never paths, scope identifiers or key data.
        out.local_core_backup_last_success_at = coreBackupTelemetry.last_success_at;
        out.local_core_backup_last_failure_code = coreBackupTelemetry.last_failure_code;
        out.local_core_backup_last_failure_at = coreBackupTelemetry.last_failure_at;
        out.local_core_backup_count = coreBackupTelemetry.backup_count;
        out.local_core_backup_bytes = coreBackupTelemetry.backup_bytes;
      }
      return out;
    });

    // LAN Mode: hand the agent a way to reach the local server, so rings the
    // Caller ID phone could only deliver here (internet down) are forwarded to
    // the cloud on the first beat that gets through. Lazy — creating the
    // instance does NOT start a listener; LAN mode still has to be switched on.
    setLanBridge(() => (lanServer ? lanServer : null));
    setCoreBridge((config_, heartbeat) => applyCoreHeartbeat(config_, heartbeat));

    // Wake triggers (Task 1062): after PC sleep/resume or a Wi-Fi drop the
    // agent used to sit "Offline" until the next timer tick happened to
    // succeed. Fire an immediate beat + sync on power resume, screen unlock
    // and network reconnect so the badge recovers within seconds. powerMonitor
    // is only usable after app ready. Failures here must never touch the agent.
    try {
      const { powerMonitor, net } = require('electron');
      powerMonitor.on('resume', () => { try { wakeAgent('power-resume'); } catch (e) {} });
      powerMonitor.on('unlock-screen', () => { try { wakeAgent('screen-unlock'); } catch (e) {} });
      // No network 'online' event in the main process — poll the OS
      // connectivity flag and fire on the offline→online transition.
      let wasOnline = true;
      try { wasOnline = net.isOnline(); } catch (e) {}
      setInterval(() => {
        let onlineNow;
        try { onlineNow = net.isOnline(); } catch (e) { return; }
        if (onlineNow && !wasOnline) {
          try { wakeAgent('network-reconnect'); } catch (e) {}
        }
        wasOnline = onlineNow;
      }, 10000);
    } catch (e) {
      console.log('[wake-triggers] setup failed:', e && e.message);
    }

    // Launched via the NestPOS desktop icon (--pos): go straight to the POS
    // screen, keep the agent window hidden in the tray.
    const posLaunch = process.argv.includes('--pos');

    createWindow(posLaunch);
    createTray();

    // Windows Startup Apps previously used Electron's implicit registry name
    // on some installs. Use a stable branded name for new registrations.
    app.setLoginItemSettings({
      openAtLogin: true,
      openAsHidden: true,
      ...(process.platform === 'win32' && app.isPackaged
        ? { name: 'TaxNest PRA Agent', path: process.execPath } : {}),
    });
    if (process.platform === 'win32' && app.isPackaged) {
      retireLegacyElectronLogin().catch(() => {});
    }

    const config = getMigratedAgentConfig();
    let connectScope = null;
    if (config && config.serverUrl && config.apiKey && config.companyId) {
      connectScope = withAppMeta(config);
      startAgent(connectScope, sendStatusUpdate, handleAgentUpdate);
    }
    refreshConnectLocalCapabilities(connectScope);

    // NestPOS Desktop: open the POS screen when launched with --pos (desktop
    // icon) or when "open on startup" is ticked (shop PCs).
    // try/catch + additive design — a shell failure must never touch the agent.
    try {
      if (posLaunch || getPosSettings().openOnStartup) {
        const opened = openPos();
        // Keep the shop PC clean: POS front and center, agent window in tray.
        if (opened && mainWindow) mainWindow.hide();
      }
    } catch (e) {
      console.log('[pos-window] startup open failed:', e && e.message);
    }

    // LAN Mode: bring the shop's local server up if the owner switched it on.
    // Additive + guarded — a LAN failure must never disturb PRA sync.
    try {
      if (getLanSettings().enabled) {
        applyLanSettings().then((st) => {
          console.log('[lan] ' + (st.running ? 'ready on ' + st.urls.join(', ') : 'NOT running: ' + (st.error || 'unknown')));
        });
      }
    } catch (e) {
      console.log('[lan] startup failed:', e && e.message);
    }
  });
}

// Per-counter printer routing (v1.9.0, Task 1166): every install identifies
// itself with a persistent random device UID (generated once, stored in the
// same electron-store as the config) + the PC hostname. Multi-counter shops
// run the SAME company key on several PCs — the UID is what tells the server
// which counter is which, so each cashier's bills print on their own counter.
function getDeviceUid() {
  let uid = store.get('deviceUid');
  if (!uid || typeof uid !== 'string') {
    const rand = require('crypto').randomBytes(12).toString('hex');
    uid = 'dev-' + rand;
    store.set('deviceUid', uid);
    console.log('[device-id] generated persistent device UID:', uid);
  }
  return uid;
}

// Attach the real app version/build so heartbeats report them to the server
// (the server piggybacks `agent_update` info on the heartbeat response).
function withAppMeta(config) {
  // Final boundary guard: every network client receives a canonical TaxNest
  // URL even if an older renderer or stored payload somehow supplied the
  // retired hostname.
  const normalized = migrateAgentConfig(config).config || config || {};
  return {
    ...normalized,
    appVersion: app.getVersion(),
    appBuild: BUILD_TIMESTAMP,
    deviceUid: getDeviceUid(),
    hostname: (() => { try { return os.hostname(); } catch (e) { return null; } })(),
    // PC Name (v1.9.0): shopkeeper-entered friendly label; empty = not set.
    pcName: normalized.pcName ? String(normalized.pcName).trim() : '',
  };
}

app.on('window-all-closed', (e) => {
  e.preventDefault();
});

app.on('before-quit', () => {
  isQuitting = true;
  stopCoreRuntime(true);
  stopAgent();
  connectLocalListener.close();
  connectPrintScope = null;
  // Free the LAN port so a restart (or an update swap) can bind it again.
  try { if (lanServer) lanServer.stop(); } catch (e) {}
});

function sendStatusUpdate(status) {
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.webContents.send('status-update', status);
  }
}

ipcMain.handle('get-config', () => {
  // Reading Settings is also a repair operation. This closes the gap where
  // the running Agent had migrated but the form still displayed stale
  // taxnest.com.pk data from electron-store.
  const cfg = getMigratedAgentConfig() || {};
  // Always surface pcName and receiptPrinter so the UI fields load correctly.
  return { ...cfg, pcName: cfg.pcName || '', receiptPrinter: cfg.receiptPrinter || '',
    printerPaperProfiles: normalizePaperProfiles(store.get('printerPaperProfiles', {})) };
});

ipcMain.handle('save-config', async (event, config) => {
  if (updateHandoff) return {ok:false, error:'update_handoff'};
  // Physical queue settings belong to this PC, not a paired company. Older
  // callers that omit the field and automatic pairing must not erase them.
  if (Object.hasOwn(config, 'printerPaperProfiles')) {
    const profiles = normalizePaperProfiles(config.printerPaperProfiles);
    store.set('printerPaperProfiles', profiles);
    setPaperProfiles(profiles);
  }
  const { printerPaperProfiles: _paperProfiles, ...connectionConfig } = config;
  // Persist pcName + receiptPrinter alongside the other config fields.
  const toStore = {
    ...connectionConfig,
    serverUrl: canonicalAgentServerUrl(config.serverUrl || DEFAULT_SERVER_URL),
    pcName: (config.pcName || '').trim(),
    receiptPrinter: (config.receiptPrinter || '').trim(),
  };
  store.set('config', toStore);
  stopAgent();
  const scope = withAppMeta(toStore);
  startAgent(scope, sendStatusUpdate, handleAgentUpdate);
  refreshConnectLocalCapabilities(scope);

  // Task 1187: if the shopkeeper explicitly chose a real (non-virtual) printer,
  // activate silent receipt printing on the server right now so the very next
  // bill prints silently — no extra step on the Printer Settings page required.
  // blank/virtual = printerExplicit is false, so we skip and never touch the
  // server's existing setting (precedence rule: only a deliberate new pick wins).
  let printerActivated = false;
  if (config.printerExplicit && toStore.receiptPrinter && toStore.serverUrl && toStore.apiKey) {
    try {
      const resp = await axios.post(
        `${toStore.serverUrl}/device-printer`,
        {
          receipt_printer: toStore.receiptPrinter,
          explicit: true,
          device_uid: getDeviceUid(),
          hostname: (() => { try { return os.hostname(); } catch (e) { return null; } })(),
        },
        { headers: { Authorization: `Bearer ${toStore.apiKey}` }, timeout: 10000 }
      );
      printerActivated = !!(resp.data && resp.data.silent_print_enabled);
    } catch (e) {
      console.log('[save-config] printer activation failed (non-fatal):', e && e.message);
    }
  }

  return { ok: true, printerActivated };
});

ipcMain.handle('get-windows-print-history', (event) => {
  if (!mainWindow || event.sender !== mainWindow.webContents
      || event.senderFrame !== mainWindow.webContents.mainFrame) return null;
  return getWindowsPrintHistory();
});
ipcMain.handle('open-windows-printer-settings', async (event) => {
  if (process.platform !== 'win32' || !mainWindow || event.sender !== mainWindow.webContents
      || event.senderFrame !== mainWindow.webContents.mainFrame) return false;
  await shell.openExternal('ms-settings:printers');
  return true;
});

// Task 1187: enumerate this PC's installed printers for the setup-form
// Receipt Printer dropdown. Called on form load + manual refresh.
ipcMain.handle('get-printers', async () => {
  try {
    const printers = await getLocalPrinters();
    return { ok: true, printers };
  } catch (e) {
    return { ok: false, printers: [], error: e && e.message };
  }
});

ipcMain.handle('get-status', () => {
  return getStatus();
});

ipcMain.handle('toggle-agent', (event, enabled) => {
  if (updateHandoff) return {ok:false, error:'update_handoff'};
  if (enabled) {
    const config = store.get('config');
    if (config && config.serverUrl && config.apiKey && config.companyId) {
      startAgent(withAppMeta(config), sendStatusUpdate, handleAgentUpdate);
      return { ok: true, running: true };
    }
    return { ok: false, error: 'Configure agent first' };
  } else {
    clearTrustedPosScope();
    stopAgent();
    return { ok: true, running: false };
  }
});

ipcMain.handle('get-auto-update', () => autoUpdateEnabled());

ipcMain.handle('set-auto-update', (event, enabled) => {
  if (event.sender !== mainWindow?.webContents || typeof enabled !== 'boolean' || updateHandoff) {
    return autoUpdateEnabled();
  }
  store.set('autoUpdateEnabled', enabled);
  if (!enabled) transfer?.abort();
  return autoUpdateEnabled();
});

ipcMain.handle('check-update', async (event, interactive) => {
  if (event.sender !== mainWindow?.webContents) return null;
  if (interactive === true && getStatus().running) await heartbeat();
  if (interactive === true && getStatus().connected && !autoUpdateEnabled() && currentOffer(offeredGeneration) && !updateInProgress) {
    const update = availableUpdate;
    const epoch = offerEpoch;
    const result = await dialog.showMessageBox(mainWindow, {
      type: 'question',
      title: 'TaxNest Agent Update',
      message: `Install TaxNest Agent v${update.version}?`,
      detail: 'The Agent will restart to finish installing the update.',
      buttons: ['Install update', 'Cancel'],
      defaultId: 0,
      cancelId: 1,
    });
    if (result.response === 0 && epoch === offerEpoch && currentOffer(offeredGeneration) && getStatus().connected) {
      void handleAgentUpdate(availableUpdate, true);
      return updateInfo;
    }
    return null;
  }
  if (interactive === true && !getStatus().connected && !updateInfo.available) {
    return { checkUnavailable: true };
  }
  return updateInfo;
});

ipcMain.handle('open-download', async () => {
  await shell.openExternal(DOWNLOAD_URL);
  return { ok: true };
});

ipcMain.handle('get-version', () => ({ ...BUILD_INFO, version: app.getVersion() }));

// ─── NestPOS Desktop (POS screen shell) IPC ─────────────────────────────────
ipcMain.handle('get-pos-settings', () => getPosSettings());

ipcMain.handle('save-pos-settings', (event, s) => {
  if (updateHandoff) return {ok:false, error:'update_handoff'};
  setPosSettings(s || {});
  applyLocalCoreSetting();
  applyKiosk(!!(s && s.kiosk));
  buildTrayMenu();
  return { ok: true };
});

ipcMain.handle('open-installation-folder', async () => { await shell.openPath(path.dirname(process.execPath)); return {ok:true}; });
ipcMain.handle('open-installed-apps', async () => { if(process.platform!=='win32') return {ok:false}; await shell.openExternal('ms-settings:appsfeatures'); return {ok:true}; });

ipcMain.handle('open-pos-window', (_event, slotNumber = 1) => ({
  ok: (slotNumber === 1 || slotNumber === 2) && openPos(slotNumber),
}));

// Explicit owner/cashier click only; no renderer-supplied destination.
ipcMain.handle('open-pos-browser', async () => {
  if (updateHandoff) return {ok:false};
  externalCounter = true;
  try {
    const { posBrowserUrl } = require('./src/pos-browser-url');
    const config = getMigratedAgentConfig();
    await shell.openExternal(posBrowserUrl(config && config.serverUrl ? config.serverUrl : DEFAULT_SERVER_URL));
    return { ok: true };
  } catch (_) { return { ok: false }; }
});

// Sensitive Core ingress is Electron IPC only. The exact POS webContents is
// the authentication boundary; no HTTP/LAN route exists for these records.
const appendCoreEventFromPos = createEventIngress({
  isAuthorized: (event) => {
    const pw = getPosWindowRef();
    return !!(pw && !pw.isDestroyed() && event && event.sender === pw.webContents);
  },
  storeProvider: () => (coreRuntime && getPosSettings().offlineMode ? coreRuntime.store : null),
  onAccepted: () => scheduleCoreSync(0),
});
ipcMain.handle('local-core-append-event', (event, input) => appendCoreEventFromPos(event, input));
const acceptCoreSaleFromPos = createSaleAcceptance({
  leaseProvider: () => trustedPosScope?.lease,
  isAuthorized: (event) => {
    const pw = getPosWindowRef();
    return !!(pw && !pw.isDestroyed() && event && event.sender === pw.webContents);
  },
  storeProvider: () => (coreRuntime && getPosSettings().offlineMode ? coreRuntime.store : null),
  scopeProvider: () => {
    const authority = coreRuntime ? { company_id: coreRuntime.companyId, device_id: coreRuntime.deviceUid } : null;
    const pw = getPosWindowRef();
    if (!trustedPosScope || !pw || trustedPosScope.webContents !== pw.webContents ||
        trustedPosScope.configCompanyId !== String((authority && authority.company_id) || '')) return null;
    return {
      company_id: String((authority && authority.company_id) || ''),
      device_id: String((authority && authority.device_id) || ''),
      branch_id: trustedPosScope.branch_id,
      user_id: trustedPosScope.user_id,
    };
  },
  onAccepted: () => scheduleCoreSync(0),
});
const acceptSecondarySale = createSaleAcceptance({
  isAuthorized: isSecondaryPosPrintSender,
  storeProvider: () => coreRuntime && getPosSettings().offlineMode ? coreRuntime.store : null,
  scopeProvider: () => secondaryCashier?.scope(),
  onAccepted: () => scheduleCoreSync(0),
});
function primaryAdmission(event, request) {
  if(getPosSettings().cashierClient) return cashierDispatch(event,'admission',request);
  if (!getPosSettings().offlineMode) return {selected:false};
  if (isSecondaryPosPrintSender(event)) {
    if (!secondaryCashier?.selected()) return {selected:false};
    return sharedRestaurant(event)?.admission(request) || {selected:true,ready:false};
  }
  try {
    const domain = ownedCoreDomain(event);
    if (!domain || coreRuntime.store.readOnly || coreRuntime.store.storageFull) return {selected:true, ready:false};
    if (request?.summary === true) return require('./src/local-core/counter-admission').counterSummary(
      currentCoreLanScope(), trustedPosScope.lease, domain.snapshot(), request, coreRuntime.store);
    return require('./src/local-core/counter-admission').counterAdmission(
      currentCoreLanScope(), trustedPosScope.lease, domain.snapshot(), request);
  } catch (_) { return {selected:true, ready:false}; }
}
ipcMain.handle('local-core-admission-v1', primaryAdmission);
ipcMain.handle('local-core-counter-draft-v1',(event,request)=>{
  if(getPosSettings().cashierClient) return cashierLan.blocked();
  try {
    const action = {...request,action:'order.hold',summary:false,business_date:request.day};
    const gate=primaryAdmission(event,action);
    if (!gate.ready || !/^\d{1,16}$/.test(String(request.terminal)) ||
        request.reporting!==request.pra_reporting_enabled) return {ok:false};
    const domain=ownedCoreDomain(event);
    const data=domain.counterDraft(currentCoreLanScope(),{...request,terminal:String(request.terminal)});
    return {ok:true,data};
  } catch (error) { return {ok:false,error:error.code || 'draft_unavailable'}; }
});

ipcMain.handle('local-core-accept-immediate-sale', (event, input) => {
  if(getPosSettings().cashierClient) return cashierLan.blocked();
  if (isSecondaryPosPrintSender(event)) {
    if (input?.payment_method !== 'cash' || input?.local_first === true) {
      return {ok:false,error:'secondary_requires_online'};
    }
    const scope = secondaryCashier?.scope();
    if (!scope) return { ok: false, error: 'trusted_scope_unavailable' };
    if (secondaryCashier.selected()) return { ok:false,error:'secondary_requires_hold' };
    return acceptSecondarySale(event, { ...input, scope: { ...input?.scope, device_id: scope.device_id } });
  }
  if (!trustedPosScope || trustedPosScope.webContents !== event.sender) return { ok: false, error: 'trusted_scope_unavailable' };
  const supplied = input && input.scope;
  if (!supplied || String(supplied.company_id) !== trustedPosScope.company_id ||
      String(supplied.branch_id) !== trustedPosScope.branch_id || String(supplied.user_id) !== trustedPosScope.user_id) {
    return { ok: false, error: 'scope_mismatch' };
  }
  input = Object.assign({}, input, { scope: Object.assign({}, input && input.scope, {
    company_id: trustedPosScope.company_id, branch_id: trustedPosScope.branch_id,
    user_id: trustedPosScope.user_id, device_id: coreRuntime && coreRuntime.deviceUid,
  }) });
  if (input.local_first === true || input.pra_reporting_enabled === false) {
    const admission = primaryAdmission(event, { ...supplied, action:'order.settle',
      pra_reporting_enabled:input.pra_reporting_enabled, business_date:input.business_date });
    if (!admission.ready || input.payment_method !== 'cash' || !/^\d{4}-\d{2}-\d{2}$/.test(input.business_date || '')) {
      return { ok:false, error:'local_authority_unavailable' };
    }
    return acceptCoreSaleFromPos(event, input, true);
  }
  return acceptCoreSaleFromPos(event, input);
});

const POS_CORE_COMMANDS = new Set([
  'order.hold', 'order.line.add', 'order.line.correct', 'order.claim', 'order.cancel', 'order.settle',
  'table.claim', 'table.release', 'stock.set', 'stock.adjust', 'customer.upsert', 'khata.debit',
  'wasooli.record', 'refund.record', 'cash.open', 'cash.expense', 'cash.close', 'staff.start',
  'staff.end', 'print.enqueue', 'print.claim', 'print.complete', 'print.fail',
]);
const POS_CORE_PROJECTIONS = new Set([
  'catalog', 'orders', 'tables', 'stock', 'recipes', 'customers', 'cash_days',
  'staff_sessions', 'print_queue', 'revisions',
]);
function sharedRestaurant(event) {
  const primary = currentCoreLanScope();
  if (!isSecondaryPosPrintSender(event) || !primary || !getPosSettings().offlineMode ||
      trustedPosScope?.webContents !== getPosWindowRef()?.webContents ||
      !(Date.parse(trustedPosScope?.lease?.expires_at) > Date.now())) return null;
  return secondaryCashier?.restaurant(primary) || null;
}
function ownedCoreDomain(event) {
  const pw = getPosWindowRef();
  if (!event || !pw || pw.isDestroyed() || event.sender !== pw.webContents ||
      !trustedPosScope || trustedPosScope.webContents !== event.sender ||
      !coreRuntime || !getPosSettings().offlineMode) return null;
  return coreLanDomain(currentCoreLanScope());
}
ipcMain.handle('local-core-reserve-offer-stock-v1', async (event,row) => {
  if (updateHandoff || getPosSettings().cashierClient || isSecondaryPosPrintSender(event)) return false;
  const domain = ownedCoreDomain(event);
  if (!domain) return false;
  reservationFlights++;
  try {
    clearOffer(true);
    const ok = await require('./src/reserve-offer-stock')(event,row,{
      domain, scope:currentCoreLanScope(),
      lease:trustedPosScope?.lease, serverUrl:store.get('config')?.serverUrl,
    });
    if (ok) scheduleCoreSync(0);
    return ok;
  } finally {
    reservationFlights--;
    // A lost response can still mean committed stock. Discard any offer
    // obtained before this attempt finished, including a delayed heartbeat.
    agentWork.invalidateStockOffer();
    clearOffer(true);
  }
});
ipcMain.handle('local-core-command-v1', (event, input) => {
  if(getPosSettings().cashierClient) return cashierDispatch(event,'command',input);
  try {
    const shared = sharedRestaurant(event);
    const domain = shared || ownedCoreDomain(event);
    if (!domain) return { ok: false, success: false, state: 'rejected', error: 'trusted_scope_unavailable' };
    if (!input || input.v !== 1 || !POS_CORE_COMMANDS.has(input.type)) {
      return { ok: false, success: false, state: 'rejected', error: 'command_not_supported' };
    }
    const result = domain.execute({
      v: 1, id: input.id, type: input.type, aggregate_id: input.aggregate_id,
      expected_revision: input.expected_revision, at_ms: Date.now(),
      scope: currentCoreLanScope(), payload: input.payload || {},
    });
    scheduleCoreSync(0);
    return { ok: true, success: true, local: true, pending: true, state: 'pending', result };
  } catch (e) {
    return { ok: false, success: false, local: true, state: 'rejected',
      error: (e && e.code) || 'command_rejected', message: String((e && e.message) || '').slice(0, 240) };
  }
});
ipcMain.handle('local-core-query-v1', (event, input) => {
  if(getPosSettings().cashierClient) return cashierDispatch(event,'query',input);
  try {
    const shared = sharedRestaurant(event);
    const domain = shared || ownedCoreDomain(event);
    if (!domain) return { ok: false, success: false, state: 'rejected', error: 'trusted_scope_unavailable' };
    const projection = input && input.v === 1 && input.projection;
    if (!POS_CORE_PROJECTIONS.has(projection)) {
      return { ok: false, success: false, state: 'rejected', error: 'query_not_supported' };
    }
    if (shared) {
      return shared.queryReply(projection, input.id) || { ok:false,success:false,error:'query_not_supported' };
    }
    const snapshot = domain.snapshot();
    let data = snapshot[projection];
    if (projection === 'catalog' && data) {
      // Only the paired counter's scoped query receives its delegated lots.
      data = { ...data };
      delete data.delegated_offers;
    }
    if (projection === 'orders' && data) {
      for (const [id, order] of Object.entries(data)) {
        if (domain.canRepeatLine?.(id, currentCoreLanScope())) order.can_repeat_line = true;
        else delete order.can_repeat_line;
        const original = order.lines?.[0]?.special_notes ?? '';
        order.can_repeat_note = !!order.can_repeat_line && (order.lines[0].notes ?? original) === original &&
          (original === '' || (snapshot.settings.counter_fence?.append_extra_note === true &&
            typeof original === 'string' && original.trim() === original && /^[\p{L}\p{M}\p{N} ,.!?()-]{1,77}$/u.test(original)));
        const units = order.lines?.[0]?.quantity;
        const canCorrect = units >= 2 && !!domain.canRepeatLine?.(id, currentCoreLanScope(), 1, true);
        order.can_void_kot = !!domain.canRepeatLine?.(id, currentCoreLanScope(), 1, true, true);
        order.can_confirm_void = !!order.void_ticket && !order.kitchen_pending && order.status === 'open' && !order.reconciliation_required &&
          snapshot.settings.counter_fence?.kitchen_void === true &&
          order.held_by_user_id === currentCoreLanScope().user_id && order.held_by_device_id === currentCoreLanScope().device_id &&
          snapshot.print_queue?.[order.correction_job_id]?.status === 'completed';
        if (order.lines?.[0]?.held_offer) {
          const scope = currentCoreLanScope();
          order.can_edit_offer = !!domain.canEditOffer?.(id, scope);
          order.can_confirm_offer = !!domain.canConfirmOffer?.(id, scope);
          order.offer_replacements = order.can_edit_offer && order.lines.length === 1 ? domain.offerReplacements?.(id, scope) || [] : [];
          if (order.lines.length > 1 && order.can_edit_offer) {
            order.line_replacements = order.lines.map(line => ({
              line_id: line.line_id, choices: domain.offerReplacements?.(id, scope, line.line_id) || [],
            }));
          }
          order.offer_missing_tickets = domain.missingOfferTickets?.(id, scope) || [];
        }
        order.can_reduce_pair = order.lines?.length === 1 && units === 2 && (canCorrect || !!order.can_edit_offer);
        order.can_reduce_partial = order.lines?.length === 1 && units > 2 && (canCorrect || !!order.can_edit_offer);
        order.can_repeat_pair = !!order.can_repeat_line && domain.canRepeatLine(id, currentCoreLanScope(), 2);
      }
    }
    if (input.id != null && data && typeof data === 'object') data = data[String(input.id)] || null;
    return { ok: true, success: true, local: true, pending: false, state: 'local',
      sequence: snapshot.sequence, data };
  } catch (e) {
    return { ok: false, success: false, local: true, state: 'rejected',
      error: (e && e.code) || 'query_rejected', message: String((e && e.message) || '').slice(0, 240) };
  }
});

// ─── NestPOS LAN Mode IPC ───────────────────────────────────────────────────
ipcMain.handle('cashier-lan-settings', (event,action,value)=>{
  if (updateHandoff) return {message:'Update in progress.'};
  try {
    if (!connectSetupWindow(event)) throw Error();
    if (action==='revoke') {
      cashierHost.revoke();
      return {message:'Host access revoked. Reconcile originals on this PC.'};
    }
    if (!getPosSettings().offlineMode) throw Error();
    if(action==='invite') return {code:coreLanInstance().cashierOffer(value),message:'Private invitation expires in three minutes.'};
    if(action==='client' && !getPosWindowRef() && !getPosWindowRef(2) && !trustedPosScope &&
        !store.get('counterResume') && !cashierHost.paired()) {
      const status=coreRuntime?.store.status();
      if(!getPosSettings().cashierClient && (!status || status.read_only || status.storage_full ||
          status.event_count || status.pending_count || status.rejected_count)) throw Error();
      cashierLan.decode(value);
      store.set('cashierClient',true);
      stopCoreRuntime(true);
      satellite.configure(value);
      return {message:'Client mode only. Open POS and sign in as cashier online now.'};
    }
  } catch (_) {}
  return {message:'Unavailable. Check Offline Mode, enrollment, drawer and the original host.'};
});

ipcMain.handle('get-lan-settings', () => getLanSettings());

ipcMain.handle('save-lan-settings', async (event, s) => {
  if (updateHandoff) return {ok:false, error:'update_handoff'};
  setLanSettings(s || {});
  return await applyLanSettings();
});

function currentLocalCoreReadiness(settings, coreTlsStatus, journal = coreRuntime?.store?.status()) {
  let snapshot = null;
  let printers = [];
  const scope = currentCoreLanScope();
  const waiter = scope ? currentWaiterPairingAuthority() : null;
  const waiterAuthorityReady = validWaiterAuthority(waiter, Date.now()) &&
    String(waiter.company_id) === String(scope.company_id) &&
    String(waiter.branch_id) === String(scope.branch_id) &&
    String(waiter.device_id) === String(scope.device_id);
  try { snapshot = coreRuntime?.domain?.snapshot() || null; } catch (_) {}
  try { printers = currentPrinterInventory(getWindowsPrintHistory()); } catch (_) {}
  return localCoreReadinessStatus({
    offlineMode: getPosSettings().offlineMode,
    startupError: coreStartupError,
    journal,
    runtimeActive: !!coreRuntime,
    scope,
    waiterAuthorityReady,
    snapshot,
    printers,
    coreTlsEnabled: settings.coreTlsEnabled,
    listenerRunning: coreTlsStatus.running === true,
  });
}

ipcMain.handle('get-lan-status', () => {
  const st = lanInstance().status();
  let core_tls = { running: false };
  try { if (coreLanTls) core_tls = coreLanTls.status(); } catch (e) {}
  const settings = getLanSettings();
  const journal = coreRuntime?.store?.status();
  const readiness = currentLocalCoreReadiness(settings, core_tls, journal);
  return { ...st, enabled: settings.enabled, core_tls, local_status: readiness.status,
    offline_ready: settings.enabled && readiness.ready, readiness_checks: readiness.checks,
    pending_sync: journal ? journal.pending_count : null };
});

ipcMain.handle('lan-core-pairing-payload', async () => {
  const settings = getLanSettings();
  let coreTlsStatus = { running: false };
  try { if (coreLanTls) coreTlsStatus = coreLanTls.status(); } catch (_) {}
  if (!settings.enabled) return { ok: false, error: 'core_tls_unavailable' };
  const gate = pairingReadinessGate(currentLocalCoreReadiness(settings, coreTlsStatus));
  if (!gate.allowed) return { ok: false, error: gate.error };
  try {
    const offer = coreLanInstance().pairingPayload();
    const qr = await require('qrcode').toDataURL(offer.encoded, { errorCorrectionLevel: 'M', margin: 1, width: 300 });
    return { ok: true, payload: offer.payload, encoded: offer.encoded, qr };
  } catch (e) {
    return { ok: false, error: 'core_tls_unavailable' };
  }
});

ipcMain.handle('lan-core-list-devices', () => coreLanTls ? coreLanTls.listDevices() : []);
ipcMain.handle('lan-core-revoke-device', (_event, id) => ({
  ok: !!(coreLanTls && coreLanTls.revoke(String(id || ''))),
}));

ipcMain.handle('lan-forget-devices', () => {
  lanInstance().forgetDevices();
  return lanInstance().status();
});

// The paired-device list never leaves this PC — it is IPC only, never a LAN
// route, so a device on the shop WiFi cannot enumerate the shop's tablets.
ipcMain.handle('lan-list-devices', () => lanInstance().listDevices());

ipcMain.handle('lan-remove-device', (event, id) => {
  const removed = lanInstance().removeDevice(id);
  return { ok: removed, devices: lanInstance().listDevices(), status: lanInstance().status() };
});

// Silent-print bridge for the POS window (window.nestposDesktop.printHtml).
// Accepts calls ONLY from the POS window itself — a stray/child page can
// never feed paper to the shop printer.
ipcMain.handle('pos-print-html', async (event, html, deviceName) => {
  const pw = getPosWindowRef();
  if (event.sender !== pw?.webContents && !isSecondaryPosPrintSender(event)) {
    return { success: false, error: 'unauthorized' };
  }
  if (!html || typeof html !== 'string') {
    return { success: false, error: 'empty html' };
  }
  try {
    return await printHtmlSilent(html, deviceName || undefined);
  } catch (e) {
    return { success: false, error: (e && e.message) || 'print failed' };
  }
});

// ─── FBR IMS Fiscal Service helper ──────────────────────────────────────────
// FBRIMS is FBR's OWN software (runs as a separate service on localhost:8524).
// We cannot merge it into this app, but we CAN detect it, download it from
// FBR's official server, and launch its installer — one-stop setup for shops.
const IMS_DOWNLOAD_URL = 'https://download.fbr.gov.pk/IMS_Setup/FBRIMS.zip';

function sendImsProgress(payload) {
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.webContents.send('ims-progress', payload);
  }
}

ipcMain.handle('check-ims-service', async () => {
  const services = await require('./src/ims-discovery').discover(axios);
  let praReachable=false;
  try { await axios.get('http://127.0.0.1:8524/',{timeout:1500,maxRedirects:0,validateStatus:()=>true}); praReachable=true; } catch (_) {}
  return { running: services.length > 0, pra_reachable:praReachable, services, environment: 'unknown' };
});

ipcMain.handle('install-fbr-ims', async () => {
  if (updateHandoff) return {ok:false, error:'update_handoff'};
  const { imsMode } = require('./src/ims-visibility');
  if (!['fbr','both'].includes(imsMode(getStatus()))) {
    return { ok: false, error: 'Connect an FBR fiscal-device company before installing FBR IMS.' };
  }
  if (process.platform !== 'win32') {
    return { ok: false, error: 'FBR IMS software only runs on Windows. Use the shop\'s Windows PC.' };
  }
  const os = require('os');
  const fs = require('fs');
  const { spawn } = require('child_process');
  const tmpDir = path.join(os.tmpdir(), 'taxnest-fbrims');
  const zipPath = path.join(tmpDir, 'FBRIMS.zip');
  const extractDir = path.join(tmpDir, 'extracted');
  try {
    fs.mkdirSync(tmpDir, { recursive: true });
    sendImsProgress({ stage: 'download', percent: 0, message: 'Downloading FBRIMS.zip from FBR...' });
    // timeout here = connection/response-start timeout; stalled streams are aborted below.
    const res = await axios.get(IMS_DOWNLOAD_URL, { responseType: 'stream', timeout: 60000 });
    const total = parseInt(res.headers['content-length'] || '0', 10);
    let done = 0;
    await new Promise((resolve, reject) => {
      const out = fs.createWriteStream(zipPath);
      let idleTimer = null;
      const resetIdle = () => {
        if (idleTimer) clearTimeout(idleTimer);
        idleTimer = setTimeout(() => {
          res.data.destroy(new Error('Download stalled (no data for 60s). Check the internet connection and try again.'));
        }, 60000);
      };
      resetIdle();
      res.data.on('data', (chunk) => {
        done += chunk.length;
        resetIdle();
        if (total) sendImsProgress({ stage: 'download', percent: Math.round((done / total) * 100) });
      });
      const fail = (err) => { if (idleTimer) clearTimeout(idleTimer); reject(err); };
      res.data.on('error', fail);
      out.on('error', fail);
      out.on('finish', () => { if (idleTimer) clearTimeout(idleTimer); resolve(); });
      res.data.pipe(out);
    });
    sendImsProgress({ stage: 'extract', message: 'Extracting FBR installer...' });
    fs.rmSync(extractDir, { recursive: true, force: true });
    fs.mkdirSync(extractDir, { recursive: true });
    await new Promise((resolve, reject) => {
      // Single-quoted PowerShell strings = no $-expansion; ' escaped by doubling.
      const psq = (s) => `'${String(s).replace(/'/g, "''")}'`;
      const ps = spawn('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command',
        `Expand-Archive -LiteralPath ${psq(zipPath)} -DestinationPath ${psq(extractDir)} -Force`], { windowsHide: true });
      let err = '';
      ps.stderr.on('data', (d) => { err += d.toString(); });
      ps.on('close', (code) => (code === 0 ? resolve() : reject(new Error(err || `Expand-Archive exited ${code}`))));
      ps.on('error', reject);
    });
    const found = [];
    const walk = (dir, depth) => {
      if (depth > 3) return;
      for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, entry.name);
        if (entry.isDirectory()) walk(p, depth + 1);
        else if (/\.(exe|msi)$/i.test(entry.name)) found.push(p);
      }
    };
    walk(extractDir, 0);
    const setup = found.find((f) => /setup|install/i.test(path.basename(f))) || found[0] || null;
    if (!['fbr','both'].includes(imsMode(getStatus()))) {
      return { ok: false, error: 'The connected company changed. FBR IMS installer was not launched.' };
    }
    sendImsProgress({ stage: 'launch', message: setup ? 'Launching FBR installer...' : 'Opening extracted folder...' });
    if (setup) {
      await shell.openPath(setup);
    }
    shell.openPath(extractDir);
    return { ok: true, installer: setup, folder: extractDir };
  } catch (e) {
    sendImsProgress({ stage: 'error', message: e.message });
    return { ok: false, error: e.message };
  }
});

ipcMain.handle('test-connection', async (event, config) => {
  const axios = require('axios');
  try {
    const serverUrl = canonicalAgentServerUrl(config.serverUrl || DEFAULT_SERVER_URL);
    const res = await axios.post(
      `${serverUrl}/heartbeat`,
      { version: app.getVersion(), company_id: config.companyId },
      {
        headers: { Authorization: `Bearer ${config.apiKey}` },
        timeout: 10000,
      }
    );
    return { ok: true, data: res.data };
  } catch (e) {
    return {
      ok: false,
      error: e.response?.data?.error || e.message,
      status: e.response?.status,
    };
  }
});
