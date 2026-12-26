'use strict';

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { Transform } = require('node:stream');
const { pipeline } = require('node:stream/promises');
const { compare, validateUpdateInfo, CANONICAL_ZIP } = require('./release-manifest');

// Bind each temporary transfer to the authenticated release.
function offerKey(info, current) {
  if (!validateUpdateInfo(info, current).ok || compare(info.version, current) !== 1 ||
      !/^\d+\.\d+\.\d+$/.test(info.version) || info.tag !== 'v' + info.version ||
      !['nestpos-releases', 'taxnest'].some(repo => info.zip_url ===
        `https://github.com/jawadrao5555-alt/${repo}/releases/download/${info.tag}/${CANONICAL_ZIP}`)) return null;
  return [info.version, info.source_sha, info.zip_size, info.zip_sha256].join(':');
}

function redirect(options) {
  if (options.protocol !== 'https:' || (options.port && String(options.port) !== '443') ||
      !['github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'].includes(options.hostname)) {
    throw new Error('Untrusted Agent download redirect');
  }
}

async function stage({ root, info, current, download, progress, signal }) {
  if (!offerKey(info, current)) throw new Error('Invalid Agent release');
  await fs.promises.mkdir(root, { recursive: true, mode: 0o700 });
  if (!(await fs.promises.lstat(root)).isDirectory()) throw new Error('Invalid Agent stage');
  const file = path.join(root, 'verified.zip');
  const partial = path.join(root, 'transfer.part');
  const volume = await fs.promises.statfs(root);
  if (!Number.isSafeInteger(volume.bavail) || !Number.isSafeInteger(volume.bsize) || volume.bsize <= 0 ||
      volume.bavail * volume.bsize < info.zip_size + 128 * 1024 ** 2) {
    throw Object.assign(new Error('Insufficient space for Agent update'), { code: 'ENOSPC' });
  }
  const response = await download(info.zip_url, { responseType: 'stream', timeout: 60000,
    maxRedirects: 5, beforeRedirect: redirect, signal });
  const hash = crypto.createHash('sha256');
  let received = 0;
  try {
    await pipeline(response.data, new Transform({
      transform(chunk, _, next) {
        hash.update(chunk);
        received += chunk.length;
        if (received > info.zip_size) return next(new Error('Agent package exceeds release size'));
        progress(Math.floor(100 * received / info.zip_size));
        next(null, chunk);
      },
    }), fs.createWriteStream(partial, { flags: 'wx', mode: 0o600 }), { signal });
    const handle = await fs.promises.open(partial, 'r+');
    try { await handle.sync(); } finally { await handle.close(); }
    if (received !== info.zip_size || hash.digest('hex') !== info.zip_sha256.toLowerCase()) throw new Error('Agent release size or SHA-256 mismatch');
    await fs.promises.rename(partial, file);
    return file;
  } finally {
    await fs.promises.rm(partial, { force: true });
  }
}

function coreBlocker(root, runtime, expected) {
  // Do not open a closed company journal or mint any authority to update.
  let partitions;
  try { partitions = fs.readdirSync(root).filter(name => /^[a-f0-9]{64}$/i.test(name)); }
  catch (error) { if (error.code !== 'ENOENT') throw error; partitions = []; }
  if (!runtime) return expected || partitions.length ? 'journal' : null;
  if (partitions.length !== 1 || partitions[0] !== runtime.partition) return 'journal';
  if (fs.existsSync(path.join(root,runtime.partition,'domain-transaction.bin'))) return 'journal';
  if (runtime.syncing || runtime.renewing || runtime.client.inFlight || runtime.snapshotClient?.inFlight) return 'sync';
  // An ACK can reach disk before finishSyncBatch clears the durable flight.
  if (!Array.isArray(runtime.store.syncBatch) || runtime.store.syncBatch.length) return 'sync';
  const status = runtime.store.status();
  if (status.read_only !== false || status.storage_full !== false || status.pending_count !== 0 ||
      status.rejected_count !== 0 || status.corruption || runtime.interruptedKotOrders?.length) return 'journal';
  if (!Number.isSafeInteger(status.generation) || status.generation < 0) return 'journal';
  if (!runtime.domain) {
    return runtime.inspectedGeneration === status.generation && runtime.idleInspection === null ? null : 'journal';
  }
  if ((runtime.domain.state?.generation ?? 0) !== status.generation) return 'journal';
  return domainBlocker(runtime.domain.state);
}

function domainBlocker(state) {
  const records = value => value && typeof value === 'object' && !Array.isArray(value);
  if (!records(state?.orders) || !records(state.print_queue) ||
      (state.counterDrafts != null && !records(state.counterDrafts))) return 'journal';
  // Stock can already be reserved before the first order. Require a
  // refreshed catalog without allocations, even when a promotion expires.
  for (const key of ['counter_offers', 'delegated_offers']) {
    const offers = state.catalog?.[key];
    if (offers === undefined) continue;
    if (!Array.isArray(offers)) return 'journal';
    if (offers.some(row => !row || row.lot != null || row.delegate != null)) return 'counter';
  }
  const fence = state.settings?.counter_fence;
  if (fence != null) {
    if (!fence.requests || typeof fence.requests !== 'object') return 'journal';
    if (Object.values(fence.requests).some(request => request?.sealed !== true)) return 'counter';
  }
  if (Object.keys(state.counterDrafts || {}).length ||
      Object.values(state.orders).some(order => !['cancelled', 'settled'].includes(order.status) || order.reconciliation_required || order.kitchen_pending)) return 'counter';
  if (Object.values(state.print_queue).some(job => job.status !== 'completed')) return 'printer';
  return null;
}

module.exports = { offerKey, stage, coreBlocker, domainBlocker };
