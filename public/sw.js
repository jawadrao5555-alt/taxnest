// TaxNest Suite Service Worker — Tax DI / Nest Pra Pos / Nest FBR Pos
// Strategy: Stale-while-revalidate for static assets, network-first for HTML, offline fallback.
const CACHE_VERSION = 'taxnest-private-collections-20261115-r1'; // auto-bumped by deploy-live.sh — purges old caches + triggers SW update badge on every deploy (Task 710)
const STATIC_CACHE = `${CACHE_VERSION}-static`;
const RUNTIME_CACHE = `${CACHE_VERSION}-runtime`;
// OFFLINE-FIRST SALE SCREEN (Jul 2026): dedicated cache for /pos/invoice/create
// served CACHE-FIRST (instant boot on shop internet) with background revalidate.
// The page carries a baked fingerprint (window.tnBootFp) and self-reloads via
// /pos/api/boot-check when stale. Purged on ANY logout AND any /login POST
// (per-user data is baked into the HTML — audit rule, July 2026).
const SALE_CACHE = `${CACHE_VERSION}-sale`;
// A cached sale page contains authenticated, per-user boot data. "200 + HTML" is
// not enough proof that it is a usable sale document: a partially rendered error
// page, login page, or interrupted response would otherwise be replayed forever
// by the cache-first navigation path. Keep the markers deliberately structural,
// not product-data based, so an intentionally empty catalogue remains valid.
const SALE_DOCUMENT_MARKERS = {
    '/pos/invoice/create': 'pra',
    '/fbr-pos/create': 'fbr',
};
const SALE_DOCUMENT_HEADER = 'x-taxnest-sale-document';
// OFFLINE-FIRST TABLES BOARD (Task 819, Aug 2026): dedicated cache for
// /pos/restaurant/tables — network-first, offline fallback to last snapshot.
// Tables-first shops navigate here after every KOT/payment;
// cache lets the board open even with no internet (last-known snapshot).
// Purged on logout so the next staff member never sees stale table statuses.
const TABLES_CACHE = `${CACHE_VERSION}-tables`;
// OFFLINE COLD-START FOR THE WAITER TABLET (Sep 2026): dedicated cache for
// /pos/waiter — NETWORK-FIRST (cloud stays first while the net is up), offline
// fallback to the last validated copy so the WebView can reopen the page during
// an outage and keep punching orders through the shop PC's Local Core bridge.
// Same hygiene as SALE_CACHE: purged on ANY logout and any /login POST (the page
// bakes the waiter's own user id, name, grid prefs and permissions).
const WAITER_CACHE = `${CACHE_VERSION}-waiter`;
const WAITER_PAGE = '/pos/waiter';
const OFFLINE_PAGE = '/offline-splash';

// Task 865: durable cache name for per-client Tables serve-mode flags.
// Fixed (non-versioned) so it survives SW updates and is readable from page JS.
// Keys: 'cache-serve-{clientId}' — written (awaited) before the cached response
// is returned, so the flag is guaranteed present when the page reads it.
// The page gets its own clientId via a lightweight echo postMessage
// (TN_TABLES_QUERY_CLIENT_ID → e.source.id), then reads + consumes (deletes)
// the entry directly from the Cache API.
// Survives SW termination between navigate and page query — no in-memory state.
const TN_TABLES_META = 'tn-tables-meta';

const STATIC_ASSETS = [
    '/manifest.json',
    '/manifest-pos.json',
    '/manifest-fbrpos.json',
    '/icons/tax-di/icon-192.png',
    '/icons/tax-di/icon-512.png',
    '/icons/nest-pra/icon-192.png',
    '/icons/nest-pra/icon-512.png',
    '/icons/nest-fbr/icon-192.png',
    '/icons/nest-fbr/icon-512.png',
    '/js/pos-print-attempt.js?v=20260909',
    '/js/pos-deal-allocation.js?v=20261030-b02',
];

const OFFLINE_HTML = `<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TaxNest — Offline</title><style>*{margin:0;padding:0;box-sizing:border-box}body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:linear-gradient(135deg,#059669,#047857);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;color:#fff}.box{text-align:center;background:rgba(255,255,255,.08);backdrop-filter:blur(20px);border:1px solid rgba(255,255,255,.15);border-radius:20px;padding:50px 40px;max-width:420px;box-shadow:0 25px 60px rgba(0,0,0,.3)}.ico{font-size:64px;margin-bottom:20px}h1{font-size:28px;margin-bottom:10px;font-weight:700}.sub{opacity:.85;font-size:15px;margin-bottom:30px;line-height:1.6}.status{background:rgba(0,0,0,.2);padding:16px;border-radius:12px;border-left:4px solid #fbbf24;text-align:left;font-size:14px}.btn{margin-top:24px;display:inline-block;background:#fff;color:#059669;padding:12px 28px;border-radius:10px;font-weight:600;text-decoration:none;border:none;cursor:pointer;font-size:15px}</style></head><body><div class="box"><div class="ico">📡</div><h1>TaxNest se rabta nahi ho saka</h1>
<p class="sub">Internet ya server mein aarzi masla ho sakta hai. Pending bills dobara submit na karein aur browser data clear na karein.</p>
<div class="status" role="status" id="connection">Connection wapas aane par page dobara khulega.</div>
<button class="btn" onclick="location.reload()">Try Again</button></div>
<script>
let timer, checking = false, delay = 5000;
async function checkConnection() {
    if (checking) return;
    checking = true;
    clearTimeout(timer);
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 20000);
    let reachable = false;
    try {
        const result = await fetch('/up', {
            method: 'HEAD', cache: 'no-store', redirect: 'error',
            credentials: 'omit', signal: controller.signal
        });
        reachable = result.ok;
    } catch (_) {
        // A connected network interface alone does not prove server access.
    } finally {
        clearTimeout(timeout);
        checking = false;
    }
    if (reachable) {
        // A healthy /up can coexist with a broken page. Limit automatic
        // reloads in this tab without recording URLs, identities or orders.
        try {
            const key = 'tn.lastOfflineReload';
            const elapsed = Date.now() - Number(sessionStorage.getItem(key) || 0);
            if (elapsed < 60000 && elapsed >= 0) {
                document.getElementById('connection').textContent =
                    'Server se rabta hai. Page abhi nahi khula. Try Again dabayein ya support se rabta karein.';
                timer = setTimeout(checkConnection, 60000 - elapsed);
                return;
            }
            sessionStorage.setItem(key, String(Date.now()));
        } catch (_) {
            document.getElementById('connection').textContent = 'Server se rabta hai. Try Again dabayein.';
            return;
        }
        return location.reload();
    }
    delay = Math.min(delay * 2, 60000);
    document.getElementById('connection').textContent =
        'Agla automatic check ' + delay / 1000 + ' seconds mein hoga.';
    timer = setTimeout(checkConnection, delay);
}
window.addEventListener('online', checkConnection);
timer = setTimeout(checkConnection, delay);
</script></body></html>`;
const SALE_RECOVERY_HTML = `<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TaxNest — Sale Screen Recovery</title><style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f8fafc;color:#172033;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.box{max-width:440px;text-align:center;background:#fff;border:1px solid #e2e8f0;border-radius:18px;padding:34px;box-shadow:0 18px 42px rgba(15,23,42,.11)}h1{font-size:21px;margin:0 0 10px}p{color:#64748b;line-height:1.55;margin:0 0 22px}button{border:0;border-radius:10px;background:#4f46e5;color:#fff;font-weight:700;padding:12px 22px;font-size:15px;cursor:pointer}</style></head><body><main class="box"><h1>Sale screen needs a fresh copy</h1><p>The saved screen was incomplete, so it was not opened. Check the internet connection and try again.</p><button onclick="var u=new window.URL(window.location.href);u.searchParams.set('__tn_sale_recover','1');window.location.replace(u.href)">Try again</button></main></body></html>`;

function saleDocumentLooksLikeLogin(response) {
    try {
        return response.redirected || /\/(?:pos|fbr-pos)\/login(?:[/?#]|$)/.test(new URL(response.url || '', location.origin).pathname);
    } catch (_) {
        return !!response.redirected;
    }
}

async function isValidSaleDocument(response, variant) {
    const contentType = response && response.headers && response.headers.get('content-type') || '';
    if (!response || !response.ok || response.redirected || !contentType.includes('text/html')) return false;
    try {
        const html = await response.clone().text();
        return html.length > 4096
            && html.includes(`data-tn-sale-document="${variant}"`)
            && html.includes('data-tn-sale-root')
            && html.includes('function restaurantPos()')
            && html.includes('window.tnBootFp');
    } catch (_) {
        return false;
    }
}

async function saleDocumentBuildAssetsReady(response, allowNetwork = true) {
    if (!response || !response.ok) return false;
    try {
        const html = await response.clone().text();
        const urls = [...html.matchAll(/(?:src|href)=["']([^"']*\/build\/[^"'?#]+(?:\?[^"']*)?)["']/gi)]
            .map(match => new URL(match[1], location.origin));
        // Every current authenticated shell is emitted by @vite. No build
        // references means this is not a production-compatible sale document.
        // Cross-origin build assets can work online, but this worker has no
        // verified offline copy of them. Do not silently ignore a required file.
        if (!urls.length || urls.some(url => url.origin !== location.origin)) return false;
        const paths = [...new Set(urls.map(url => url.href))];

        let staticCache;
        try { staticCache = await caches.open(STATIC_CACHE); } catch (_) {}
        for (const path of paths) {
            let cached;
            try { cached = (staticCache && await staticCache.match(path)) || await caches.match(path); } catch (_) {}
            if (cached && cached.ok) continue;
            if (!allowNetwork) return false;

            let asset;
            try {
                asset = await fetch(path, { cache: 'no-store', credentials: 'same-origin' });
            } catch (_) {
                return false;
            }
            if (!asset || !asset.ok) return false;
            // Storage/quota failure must not hide a healthy online document.
            // Never clear IndexedDB, Local Core or another user's/offline queues.
            try { if (staticCache) await staticCache.put(path, asset.clone()); } catch (_) {}
        }
        return true;
    } catch (_) {
        return false;
    }
}

async function isValidCachedSaleDocument(response, variant) {
    if (!response || !response.ok || response.redirected) return false;
    // Current server responses are stamped after Laravel has rendered the full
    // universal view. Network writes still undergo the body-marker validation
    // below before cache.put(), so this fast header check is safe and avoids
    // decoding a multi-megabyte catalogue twice on every cache-first open.
    // Missing cached assets go straight to fresh HTML; probing old asset hashes
    // over the network first can block an otherwise healthy online navigation.
    if ((response.headers.get(SALE_DOCUMENT_HEADER) || '') === variant) {
        return saleDocumentBuildAssetsReady(response, false);
    }
    // One-time upgrade path for a cache written by an older worker: accept it
    // only if the new structural markers are really present.
    return (await isValidSaleDocument(response, variant))
        && saleDocumentBuildAssetsReady(response, false);
}

async function fetchSaleDocument(request, cache, variant, keepAlive) {
    const response = await fetch(request);
    const valid = await isValidSaleDocument(response, variant);
    if (valid) {
        // The live HTML and its offline copy have different readiness rules.
        // A separate asset prefetch may fail/hang even though Chromium can load
        // the document's scripts/styles normally (including an asset origin).
        // Never replace valid online HTML with the offline recovery card or
        // delay showing it while preparing the next offline start.
        // Own a separate body before returning the live response: respondWith
        // consumes that body while delayed asset preparation is still running.
        const offlineResponse = response.clone();
        const prepareOfflineCopy = (async () => {
            if (await saleDocumentBuildAssetsReady(offlineResponse)) {
                await cache.put(request, offlineResponse);
            }
        })().catch(() => {}); // Quota/storage failure leaves online billing usable.
        if (keepAlive) keepAlive(prepareOfflineCopy);
        else await prepareOfflineCopy;
    }
    return { response, valid };
}

// A cached waiter page is an authenticated document too: only a fully rendered
// waiter view (structural markers, never product data) may become the offline copy.
async function isValidWaiterDocument(response) {
    const contentType = response && response.headers && response.headers.get('content-type') || '';
    if (!response || !response.ok || response.redirected || !contentType.includes('text/html')) return false;
    try {
        const html = await response.clone().text();
        return html.length > 2048
            && html.includes('data-tn-waiter-document')
            && html.includes('function waiterApp()');
    } catch (_) {
        return false;
    }
}

function saleRecoveryResponse() {
    return new Response(SALE_RECOVERY_HTML, {
        status: 503,
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
    });
}

self.addEventListener('install', e => {
    e.waitUntil(
        caches.open(STATIC_CACHE).then(c =>
            Promise.all([
                c.addAll(STATIC_ASSETS).catch(()=>{}),
                c.put(OFFLINE_PAGE, new Response(OFFLINE_HTML, { headers: { 'Content-Type': 'text/html' } }))
            ])
        )
    );
    // NOTE: Don't auto-skipWaiting — let the client (pwa-update toast / pwa-refresh-btn) opt-in via SKIP_WAITING.
    // This prevents jarring mid-task reloads. First-time installs activate immediately anyway (no controller to wait for).
});

self.addEventListener('activate', e => {
    e.waitUntil(
        caches.keys().then(keys =>
            Promise.all(keys.filter(k => !k.startsWith(CACHE_VERSION)).map(k => caches.delete(k)))
        ).then(() => self.clients.claim())
    );
});

// Administrative collections and shared landing pages must never recover an old
// retail/dashboard response after a category cutover, account switch or deploy.
// Dedicated retail sale/table/waiter cache handlers below intentionally stay intact.
function isPrivateCollectionPath(path) {
    return /^\/fbr-pos\/(?:school-fees|hospital)(?:\/|$)/.test(path)
        || /^\/fbr-pos\/(?:dashboard|transactions|day-close)(?:\/|$)/.test(path);
}
function responseForbidsStorage(response) {
    return /(?:^|,)\s*(?:private|no-store)\b/i.test(response?.headers?.get('cache-control') || '');
}
async function evictNavigation(request) {
    const names = await caches.keys();
    await Promise.all(names.map(async name => (await caches.open(name)).delete(request)));
}
function privateOfflineResponse() {
    return new Response(OFFLINE_HTML, {status:503, headers:{'Content-Type':'text/html; charset=utf-8', 'Cache-Control':'no-store'}});
}

self.addEventListener('fetch', e => {
    const req = e.request;
    const url = new URL(req.url);
    if (url.origin !== location.origin) return;

    if (req.method === 'GET' && isPrivateCollectionPath(url.pathname)) {
        e.respondWith((async () => {
            await evictNavigation(req);
            try { return await fetch(req, {cache:'no-store'}); }
            catch (_) { return privateOfflineResponse(); }
        })());
        return;
    }

    // Session hygiene: ANY logout (DI /logout, /pos/logout, /fbr-pos/logout, admin, franchise —
    // GET or POST) purges all cached authenticated pages so the next user on a shared
    // terminal can never see the previous session's pages, even offline.
    if (url.pathname.includes('/logout')) {
        e.waitUntil(Promise.all([caches.delete(RUNTIME_CACHE), caches.delete(SALE_CACHE), caches.delete(TABLES_CACHE), caches.delete(WAITER_CACHE), caches.delete(TN_TABLES_META)]));
        return;
    }

    // User-switch hygiene: a LOGIN submit means a (possibly different) user is
    // starting a session — drop the cached sale screen, it bakes per-user data
    // (PRA toggle, role gates, discount limit, grid prefs).
    if (req.method === 'POST' && url.pathname.includes('/login')) {
        // Tables board is cache-first + bakes per-session data — must be purged
        // alongside the sale screen on user-switch so a new login never sees the
        // previous session's table snapshot (cross-user exposure on shared terminals).
        e.waitUntil(Promise.all([caches.delete(SALE_CACHE), caches.delete(TABLES_CACHE), caches.delete(WAITER_CACHE), caches.delete(TN_TABLES_META)]));
        return;
    }

    // Pairing nonces/credentials and mutable Agent download redirects must
    // never enter any offline runtime cache, even when opened as navigation.
    if (url.pathname.includes('/desktop/agent-') || url.pathname === '/download/agent') return;

    // Offer quotes are baked into the cache-first PRA sale document. A successful
    // create/update must evict that document before returning control to the
    // editor; otherwise a quick New Sale can add an obsolete quote before the
    // delayed boot check, whose busy-cart guard correctly refuses to reload it.
    // No cart is repriced, failed saves keep their fallback, and FBR is untouched.
    if (['POST', 'PUT', 'PATCH'].includes(req.method) && /^\/pos\/promotions(?:\/\d+)?$/.test(url.pathname)) {
        e.respondWith((async () => {
            const response = await fetch(req);
            if (response.ok || response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
                try {
                    const sale = await caches.open(SALE_CACHE);
                    await sale.delete(new URL('/pos/invoice/create', location.origin).href);
                } catch (_) {} // Disabled cache must never turn a successful save into a retry.
            }
            return response;
        })());
        return;
    }

    if (req.method !== 'GET') return;

    // OFFLINE-FIRST SALE SCREEN: exact match only — query-string variants
    // (?table_id, ?edit_bill, ?updated) stay network-only via skipPatterns.
    // Cache-first + background revalidate, except a browser hard reload which
    // deliberately prefers a fresh network document. Both cache reads and writes
    // validate sale-specific boot markers; login/error/partial HTML must never
    // become the active offline copy. Offline with no valid copy → recovery page.
    if (req.mode === 'navigate' && SALE_DOCUMENT_MARKERS[url.pathname] && url.search === '') {
        e.respondWith((async () => {
            // CacheStorage may be disabled/full in a terminal profile. Keep
            // network validation available without promising offline persistence.
            let c;
            try { c = await caches.open(SALE_CACHE); } catch (_) {}
            c ||= { match: async () => undefined, put: async () => {}, delete: async () => false };
            const variant = SALE_DOCUMENT_MARKERS[url.pathname];
            let cached;
            try { cached = await c.match(req); } catch (_) {}
            if (cached && !(await isValidCachedSaleDocument(cached, variant))) {
                try { await c.delete(req); } catch (_) {}
                cached = undefined;
            }
            const network = () => fetchSaleDocument(req, c, variant, work => e.waitUntil(work));
            // Chrome marks a hard refresh as cache:'reload'. Some terminals send
            // Cache-Control:no-cache instead, so honor that signal too. A live
            // document always wins; a broken 5xx/network result safely falls back
            // to the last validated screen rather than leaving a blank POS.
            const forceFresh = req.cache === 'reload'
                || /(?:^|,)\s*no-cache\s*(?:,|$)/i.test(req.headers.get('cache-control') || '');
            if (forceFresh) {
                try {
                    const fresh = await network();
                    if (saleDocumentLooksLikeLogin(fresh.response)) await c.delete(req);
                    if (fresh.valid || !cached || saleDocumentLooksLikeLogin(fresh.response)) {
                        return fresh.valid || saleDocumentLooksLikeLogin(fresh.response)
                            ? fresh.response : saleRecoveryResponse();
                    }
                    return cached;
                } catch (_) {
                    return cached || (await caches.match(OFFLINE_PAGE)) || saleRecoveryResponse();
                }
            }
            if (cached) {
                e.waitUntil(network().then(fresh => {
                    // A background auth redirect means this session is no longer
                    // usable. Delete the personal document immediately; its own
                    // boot check will redirect the already-open page to login.
                    if (saleDocumentLooksLikeLogin(fresh.response)) return c.delete(req);
                }).catch(() => {})); // Keep the cache refresh alive after navigation.
                return cached;
            }
            try {
                const fresh = await network();
                return fresh.valid || saleDocumentLooksLikeLogin(fresh.response)
                    ? fresh.response : saleRecoveryResponse();
            } catch (_) {
                return (await caches.match(OFFLINE_PAGE)) || saleRecoveryResponse();
            }
        })());
        return;
    }

    // TABLES BOARD (Task 819): exact match on /pos/restaurant/tables (no query string).
    // Network-FIRST: table statuses must always be fresh after every KOT/payment
    // transition — cache-first would return stale status on the very navigation this
    // flow triggers. Cache is updated on every successful network response so that an
    // offline fallback exists; on fetch failure serve the last snapshot (with the
    // auto-reload banner handled inside tables.blade).
    //
    // Task 865: when serving from TABLES_CACHE, write a durable per-client flag to
    // TN_TABLES_META cache (awaited before returning the response — guaranteed present
    // when the page reads it). The page gets its own clientId via a lightweight echo
    // postMessage (TN_TABLES_QUERY_CLIENT_ID → e.source.id), then reads and consumes
    // the flag directly from the Cache API. Survives SW termination between navigate
    // and page query; keyed by clientId so concurrent tabs don't interfere.
    if (req.mode === 'navigate' && url.pathname === '/pos/restaurant/tables' && url.search === '') {
        const resultingClientId = e.resultingClientId;
        e.respondWith((async () => {
            const c = await caches.open(TABLES_CACHE);
            try {
                const res = await fetch(req);
                const ct = res.headers.get('content-type') || '';
                if (res.ok && !res.redirected && ct.includes('text/html')) {
                    c.put(req, res.clone());
                    // Fresh network serve: remove any stale cached-serve flag for this client.
                    if (resultingClientId) {
                        caches.open(TN_TABLES_META)
                            .then(mc => mc.delete(self.location.origin + '/__tn_tables_meta_' + resultingClientId))
                            .catch(() => {});
                    }
                }
                return res;
            } catch (err) {
                // Offline / server unreachable: serve last-known snapshot.
                // tables.blade auto-reloads on 'online' event.
                const cached = await c.match(req);
                if (cached) {
                    // AWAITED before `return cached` — flag is durably stored before
                    // the browser parses the cached HTML and scripts execute.
                    // Survives SW termination; page reads from Cache API directly.
                    if (resultingClientId) {
                        try {
                            const mc = await caches.open(TN_TABLES_META);
                            await mc.put(self.location.origin + '/__tn_tables_meta_' + resultingClientId,
                                new Response('1', { headers: { 'Content-Type': 'text/plain' } }));
                        } catch (_) {}
                    }
                    return cached;
                }
                return (await caches.match(OFFLINE_PAGE)) || Response.error();
            }
        })());
        return;
    }

    // WAITER TABLET (Sep 2026): exact match on /pos/waiter (no query string).
    // Network-FIRST — the cloud is the authority whenever it answers, and the
    // cache is refreshed from every valid network document. Only when the
    // network itself fails (shop internet down) does the last validated copy
    // load; the page then reads tables/orders and punches holds through the
    // shop PC's Local Core bridge. A login redirect (session gone) is returned
    // as-is and the stale personal copy is dropped, never replayed. With no
    // valid copy the recovery page appears — the same honest state as before.
    if (req.mode === 'navigate' && url.pathname === WAITER_PAGE && url.search === '') {
        e.respondWith((async () => {
            const c = await caches.open(WAITER_CACHE);
            try {
                const res = await fetch(req);
                if (await isValidWaiterDocument(res)) c.put(req, res.clone());
                else if (saleDocumentLooksLikeLogin(res)) await c.delete(req);
                return res;
            } catch (err) {
                const cached = await c.match(req);
                if (cached && await isValidWaiterDocument(cached)) return cached;
                if (cached) await c.delete(req);
                return (await caches.match(OFFLINE_PAGE)) || saleRecoveryResponse();
            }
        })());
        return;
    }

    // Never cache: auth, API, admin, agent, FBR submit, payment posting, livewire, debugbar
    // '/pos/receipt-settings' (Task 1377): a runtime-cached copy of this page is
    // served whenever the network blips, and its form then POSTs an OLD field set —
    // toggles that did not exist when the copy was cached are silently ignored or
    // wiped (owner 21 Aug 2026: "QR uncheck karne ke baad bhi QR chhap raha hai",
    // local bill lost its tax line). '/fbr-pos/receipt-settings' was already skipped
    // for the same reason; the PRA page was missed.
    //
    // Task 1393 — SETTINGS PAGES ARE NEVER CACHED, AND ALWAYS IN SIBLING PAIRS.
    // Every page below renders a form that rebuilds whole option blocks from
    // checkbox presence, so serving an outdated copy is enough to switch a shop's
    // options off. Note the patterns are substring matches and '/pos/x' does NOT
    // match '/fbr-pos/x' (the char before "pos" is '-', not '/') — that asymmetry
    // is exactly how the PRA receipt page was missed while its FBR twin was listed.
    // When a new settings page is added, add BOTH panels' paths here.
    const SETTINGS_PAGES = [
        '/pos/receipt-settings',            '/fbr-pos/receipt-settings',
        '/pos/business-profile',            '/fbr-pos/business-profile',
        '/pos/printer-settings',            '/fbr-pos/printer-settings',
        '/pos/customize',                   '/fbr-pos/customize',
        '/pos/pra-settings',                '/fbr-pos/settings',
        '/pos/features',                    // PRA-only (Customize wizard; FBR has no twin)
        '/pos/restaurant/kitchen-settings', // PRA-only (KOT settings)
    ];
    // 💊 Pharmacy Mode (Task 1558): batch stock, expiry claims and the pharmacy
    // reports are live inventory/money screens behind an authenticated session —
    // a runtime-cached copy would survive logout and could show the NEXT user a
    // previous shop's stock. Network-only, like every other authenticated
    // stock/settings screen.
    const skipPatterns = ['/pos/tax-integrations', '/pos/di-sandbox', '/api/', '/login', '/logout', '/register', '/admin/', '/agent/', '/livewire/', '/_debugbar/', '/setup-', '/sanctum/', '/broadcasting/', '/pos/invoice/create', '/pos/v2/invoice/create', '/pos/create-invoice', '/fbr-pos/create', '/edit-failed', '/pos/restaurant/kds', '/pos/waiter/', '/proof-bill', '/pos/customers', '/pos/riders/tracking', '/fbr-pos/held/', '/fbr-pos/transaction/', '/return', '/pos/restaurant/tables', '/track/', '/fbr-pos/pharmacy/', ...SETTINGS_PAGES];
    // '/pos/waiter/' above covers the waiter API + sub-pages; the bare page with a
    // query string (not handled by the WAITER_CACHE block) stays network-only too.
    if (url.pathname === WAITER_PAGE || skipPatterns.some(p => url.pathname.includes(p))) return;

    // Generic HTML honors server privacy, including redirects after cutover.
    if (req.mode === 'navigate') {
        e.respondWith((async () => {
            try {
                const res = await fetch(req);
                if (responseForbidsStorage(res)) {
                    await evictNavigation(req);
                } else if (res.ok) {
                    // A quota/write failure must not discard a valid live response.
                    try {
                        await (await caches.open(RUNTIME_CACHE)).put(req, res.clone());
                    } catch (_) {
                        try { await evictNavigation(req); } catch (_) {}
                    }
                }
                return res;
            } catch (_) {
                const cached = await caches.match(req);
                if (cached && !responseForbidsStorage(cached)) return cached;
                if (cached) await evictNavigation(req);
                return (await caches.match(OFFLINE_PAGE)) || privateOfflineResponse();
            }
        })());
        return;
    }

    // Vite hashed build assets (immutable): cache-first (no revalidation)
    if (url.pathname.startsWith('/build/')) {
        e.respondWith(
            caches.match(req).then(cached => cached || fetch(req).then(res => {
                if (res.ok) {
                    const copy = res.clone();
                    caches.open(STATIC_CACHE).then(c => c.put(req, copy));
                }
                return res;
            }))
        );
        return;
    }

    // Other static assets (icons, fonts, images, stray css/js): stale-while-revalidate
    const isStatic = /\.(css|js|png|jpg|jpeg|svg|gif|webp|woff2?|ttf|ico)$/i.test(url.pathname)
        || url.pathname.startsWith('/icons/')
        || url.pathname.startsWith('/img/');
    if (isStatic) {
        e.respondWith(
            caches.match(req).then(cached => {
                const fetchPromise = fetch(req).then(res => {
                    if (res.ok) {
                        const copy = res.clone();
                        caches.open(STATIC_CACHE).then(c => c.put(req, copy));
                    }
                    return res;
                }).catch(() => cached);
                return cached || fetchPromise;
            })
        );
        return;
    }

    // Default: network-first, fall back to cache
    e.respondWith(
        fetch(req).catch(() => caches.match(req))
    );
});

// === PUSH NOTIFICATION SUPPORT (mall-grade alerts) ===
self.addEventListener('push', e => {
    let data = { title: 'TaxNest', body: 'New notification', icon: '/icons/tax-di/icon-192.png', tag: 'general', url: '/' };
    if (e.data) {
        try { data = { ...data, ...e.data.json() }; } catch (_) { data.body = e.data.text(); }
    }
    e.waitUntil(self.registration.showNotification(data.title, {
        body: data.body,
        icon: data.icon,
        badge: data.badge || data.icon,
        tag: data.tag,
        data: { url: data.url, ...(data.data || {}) },
        requireInteraction: data.requireInteraction || false,
        silent: false,
        vibrate: [200, 100, 200],
        actions: data.actions || []
    }));
});

self.addEventListener('notificationclick', e => {
    e.notification.close();
    const targetUrl = (e.notification.data && e.notification.data.url) || '/';
    e.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(clientList => {
            for (const client of clientList) {
                if (client.url.includes(targetUrl) && 'focus' in client) return client.focus();
            }
            if (self.clients.openWindow) return self.clients.openWindow(targetUrl);
        })
    );
});

// Notify clients when a new SW version is ready
self.addEventListener('message', e => {
    if (e.data && e.data.type === 'SKIP_WAITING') self.skipWaiting();
    // Sale screen detected it is stale (boot fingerprint mismatch) — drop the
    // cached copy so its imminent reload fetches fresh from the network.
    if (e.data && e.data.type === 'TN_DROP_SALE_CACHE') e.waitUntil(caches.delete(SALE_CACHE));
    // Task 644 (ZFC, Aug 2026): SALE_CACHE re-prime after a browser-data clear.
    // The very first navigation after a clear is NOT SW-controlled (the SW
    // registers post-load), so SALE_CACHE stayed empty and the SECOND open was
    // still a full network fetch on shop internet. The sale screen posts this
    // when it boots with no controller — fetch+cache it once in the background
    // so the next open is offline-first again. URL is whitelisted (never cache
    // arbitrary pages into SALE_CACHE); redirects/non-HTML rejected same as the
    // navigate path above.
    if (e.data && e.data.type === 'TN_PRIME_SALE_CACHE') {
        e.waitUntil((async () => {
            try {
                const saleUrls = ['/pos/invoice/create', '/fbr-pos/create'];
                const c = await caches.open(SALE_CACHE);
                await Promise.all(saleUrls.map(async (u) => {
                    const cached = await c.match(u);
                    if (cached && await isValidCachedSaleDocument(cached, SALE_DOCUMENT_MARKERS[u])) return;
                    if (cached) await c.delete(u);
                    await fetchSaleDocument(new Request(new URL(u, location.origin), {
                        credentials: 'same-origin'
                    }), c, SALE_DOCUMENT_MARKERS[u]);
                }));
            } catch (err) { /* best-effort — normal second-load prime still applies */ }
        })());
    }
    // Task 823 (Aug 2026): TABLES_CACHE re-prime after a browser-data clear.
    // Same gap as TN_PRIME_SALE_CACHE above: the first /pos/restaurant/tables
    // visit after a clear is NOT SW-controlled, so TABLES_CACHE stayed empty
    // and a Tables-first shop going offline right after a reset hit the
    // offline splash instead of the cached board. tables.blade posts this when
    // it boots with no controller — fetch+cache once in the background. Fixed
    // URL (never cache arbitrary pages); redirects/non-HTML rejected same as
    // the navigate path above.
    if (e.data && e.data.type === 'TN_PRIME_TABLES_CACHE') {
        e.waitUntil((async () => {
            try {
                const url = '/pos/restaurant/tables';
                const c = await caches.open(TABLES_CACHE);
                if (await c.match(url)) return; // already primed
                const res = await fetch(url, { credentials: 'same-origin' });
                const ct = res.headers.get('content-type') || '';
                if (res.ok && !res.redirected && ct.includes('text/html')) await c.put(url, res.clone());
            } catch (err) { /* best-effort — next online visit still primes via navigate path */ }
        })());
    }
    // Waiter page (Sep 2026): WAITER_CACHE re-prime after a browser-data clear
    // or a fresh install — the first visit is not SW-controlled, so the page
    // posts this once it boots without a controller. Fixed URL, validated
    // document only (never a login redirect or partial HTML).
    if (e.data && e.data.type === 'TN_PRIME_WAITER_CACHE') {
        e.waitUntil((async () => {
            try {
                const c = await caches.open(WAITER_CACHE);
                const cached = await c.match(WAITER_PAGE);
                if (cached && await isValidWaiterDocument(cached)) return;
                if (cached) await c.delete(WAITER_PAGE);
                const res = await fetch(WAITER_PAGE, { credentials: 'same-origin' });
                if (await isValidWaiterDocument(res)) await c.put(WAITER_PAGE, res.clone());
            } catch (err) { /* best-effort — next online visit primes via the navigate path */ }
        })());
    }
    // Task 865: lightweight echo — page asks "what is my client ID?" so it can
    // look up its own per-client cache-serve flag in TN_TABLES_META without the
    // SW needing any in-memory state (survives SW termination). The flag itself
    // is stored durably in the Cache API and consumed (deleted) by the page after
    // reading. e.source.id equals e.resultingClientId recorded at navigate time.
    if (e.data && e.data.type === 'TN_TABLES_QUERY_CLIENT_ID') {
        if (e.ports && e.ports[0]) {
            e.ports[0].postMessage({ type: 'TN_TABLES_CLIENT_ID_RESP', clientId: e.source && e.source.id });
        }
    }
});
