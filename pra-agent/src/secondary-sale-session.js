'use strict';

// POS 2 uses its own cookie partition. Only the paired device journal and its
// sync worker are shared. The renderer never receives the server's lease.
function secondarySaleSession(win, origin, getRuntime) {
  const contents = win.webContents;
  let generation = 0;
  let grant = null;
  let shared = false;
  let observed = null;
  let refreshAfter = 0;
  function clear() { generation++; grant = null; refreshAfter = 0; }
  function journalFor(runtime) {
    const domain = runtime?.domain;
    // Read only the fence. Cloning the whole journal at every admission
    // would also walk every retained print job.
    const fence = domain?.restaurantFence ? domain.restaurantFence() :
      domain?.snapshot().settings?.counter_fence;
    if (fence?.restaurant) shared = true;
    const journal = (fence?.restaurant && fence.journal) || null;
    if (observed !== journal) {
      clear();
      observed = journal;
    }
    return journal;
  }
  async function snapshotReady() {
    if (win.isDestroyed()) return;
    const runtime = getRuntime();
    const journal = journalFor(runtime);
    if (!journal || Date.now() < refreshAfter || !inPos(contents.getURL())) return;
    if (grant?.runtime === runtime && grant.expires > Date.now() + 3600000) return;
    await refresh();
  }
  function inPos(url) {
    try {
      const page = new URL(url);
      return page.origin === origin && page.pathname.startsWith('/pos/') &&
        !/^\/pos\/(login|logout)(?:\/|$)/.test(page.pathname);
    } catch (_) { return false; }
  }

  async function refresh() {
    const runtime = getRuntime();
    if (!runtime || win.isDestroyed() || !inPos(contents.getURL())) return;
    const journal = journalFor(runtime);
    if (shared && !journal) return;
    const request = ++generation;
    refreshAfter = Date.now() + 60000;
    try {
      const response = await contents.session.fetch(origin + '/pos/desktop/local-core-scope', {
        headers: { Accept: 'application/json', 'X-NestPOS-Device-Uid': runtime.deviceUid,
          ...(journal ? { 'X-NestPOS-Shared-Counter': journal } : {}) },
        cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(15000),
      });
      const data = response.ok ? await response.json() : null;
      if (request !== generation || runtime !== getRuntime() || win.isDestroyed() ||
          journalFor(runtime) !== journal) return;
      grant = null;
      const lease = data?.lease;
      const scope = lease?.scope;
      const expires = Date.parse(lease?.expires_at);
      if (!inPos(contents.getURL()) || data?.success !== true || data.immediate_sale_allowed !== true ||
          !lease?.lease_id || !lease.token || !(expires > Date.now()) || expires > Date.now()+12*3600000 ||
          !Array.isArray(lease.allowed_actions) || !lease.allowed_actions.includes('order.settle') ||
          String(data.company_id) !== runtime.companyId || scope?.company_id !== runtime.companyId ||
          scope.device_id !== runtime.deviceUid ||
          (!/^[1-9]\d*$/.test(data.branch_id) && !(data.branch_id === '0' && journal && lease.head_office === true)) ||
          !/^[1-9]\d*$/.test(data.user_id) || scope.branch_id !== data.branch_id ||
          scope.user_id !== data.user_id) return;
      if (journal && data.shared_counter?.journal !== journal) return;

      grant = { runtime, expires, scope, lease, descriptor: data.shared_counter };
    } catch (_) { /* A disconnected cashier can use the existing unexpired grant. */ }
  }
  contents.on('did-start-navigation', (_event, url, _inPlace, isMainFrame) => {
    if (isMainFrame && (!inPos(url) || (shared && !_inPlace))) clear();
  });
  contents.on('did-finish-load', refresh);
  win.on('closed', clear);
  return {
    refresh,
    snapshotReady,
    selected() { journalFor(getRuntime()); return shared; },
    restaurant(primary) {
      return shared && this.scope() && require('./shared-restaurant-counter').sharedRestaurantCounter(
        grant.runtime, primary, grant.lease, grant.descriptor);
    },
    scope() {
      const runtime = getRuntime();
      const journal = journalFor(runtime);
      return grant && grant.runtime === runtime && grant.expires > Date.now() &&
        (!shared || (journal && grant.descriptor?.journal === journal)) &&
        !win.isDestroyed() && inPos(contents.getURL()) ? grant.scope : null;
    },
  };
}
module.exports = { secondarySaleSession };
