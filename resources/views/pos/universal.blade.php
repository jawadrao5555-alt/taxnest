Y��x-���jם��i��+��j[h��ܢ���N���|�Ozo+^����ם<x-pos-layout>
{{-- DIVERGENCE NOTE (updated 7 Aug 2026): the 24 Jul sale-screen redesign (nav
     sale-tools teleport, compact grid rows, Akhri Bills strip, notes+discount
     one-row, bada total band, one-tap CASH/CARD Alt+1/2) is now ALSO ported to
     the FBR universal (fbr-pos/universal.blade.php) — owner approved via video
     note. Keep the two footers/grids in sync going forward (FBR = blue chrome,
     per-item tax, no method hint, no gridEditMode). --}}
@php
    $isSaaf = ($company->pos_dashboard_style ?? 'default') === 'saaf';
    // "Bill rokein" (owner, 23 Aug 2026): a PLAIN retail shop — no tables, no
    // KOT, no kitchen, no delivery — parks unfinished carts in its own store
    // (pos_held_sales) instead of the restaurant held-order flow, which such a
    // shop can never display again. Same predicate as typeFlowGate, inverted.
    $retailHold = !\App\Services\PosParkedBills::restaurantShaped($features);
    $barcodeRelevant = \App\Services\PosFeatureService::moduleRelevant($company, 'barcode');
@endphp
@if($isSaaf)<link rel="stylesheet" href="{{ asset('css/pos-saaf.css') }}?v=5">@endif
{{-- Boot splash (customer report, 25 Jul 2026): on slow shop connections this large
     page looked BLANK WHITE after a hard refresh until Alpine parsed and the grid
     painted. Inline-styled overlay shows the moment its bytes stream in and stays
     until restaurantPos.init() reaches its final ready signal. A bounded watchdog
     turns startup failure into an actionable recovery instead of an endless spinner.
     Do NOT move product JSON out of the page (offline billing depends on inline data). --}}
<div id="tn-boot-splash" data-tn-sale-boot-splash
     data-failure-title="{{ __('pos.sale_screen_boot_failed_title') }}"
     data-failure-hint="{{ __('pos.sale_screen_boot_failed_hint') }}"
     role="status" style="position:fixed;inset:0;z-index:9999;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;background:#f9fafb;">
    <style>
        @keyframes tnBootSpin { to { transform: rotate(360deg); } }
        #tn-boot-splash .tn-boot-spinner { width:44px;height:44px;border:4px solid #e5e7eb;border-top-color:#7c3aed;border-radius:50%;animation:tnBootSpin .8s linear infinite; }
        .dark #tn-boot-splash { background:#111827 !important; }
        .dark #tn-boot-splash .tn-boot-title { color:#e5e7eb !important; }
    </style>
    <div class="tn-boot-spinner"></div>
    <div id="tn-boot-title" class="tn-boot-title" style="font-weight:800;color:#374151;font-size:15px;">{{ __('pos.nestpos_loading') }}</div>
    <div id="tn-boot-hint" style="color:#9ca3af;font-size:12px;">{{ __('pos.slow_internet_hint') }}</div>
    <button id="tn-boot-retry" type="button" hidden style="border:0;border-radius:8px;background:#7c3aed;color:#fff;padding:10px 16px;font-weight:700;cursor:pointer;">{{ __('pos.sale_screen_try_again') }}</button>
</div>
{{-- Task 658 (Aug 2026): bake only the TXT.* keys this screen actually uses
     (PosI18n scans this blade — extraction can never go stale). Full __('pos')
     was ~245KB / ~4,400 keys; the used subset is a few hundred. QA: deploy
     preflight runs scripts/pos-i18n-check.php (missing keys in en/rur/ur or
     dynamic non-literal TXT subscript access fail the deploy). --}}
<script type="application/json" id="tn-pos-i18n">{!! json_encode(\App\Support\PosI18n::baked('pos/universal', \App\Support\PosVocabulary::replacements()), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' !!}</script>
<script>window.TXT = (function () { try { return JSON.parse(document.getElementById('tn-pos-i18n').textContent) || {}; } catch (e) { return {}; } })();</script>
<script>
// SALE_CACHE idempotent re-prime. Originally this ran only on the first
// uncontrolled visit after browser-data clear. It now runs after every successful
// document load: the worker exits immediately when a validated copy exists, while
// an invalid-entry eviction, manual cache clear, or watchdog cache-bypass recovery
// gets a guaranteed replacement for the next offline open.
(function () {
    try {
        if (!('serviceWorker' in navigator)) return;
        window.addEventListener('load', function () {
            navigator.serviceWorker.ready.then(function (reg) {
                if (reg.active) reg.active.postMessage({ type: 'TN_PRIME_SALE_CACHE', url: '/pos/invoice/create' });
            }).catch(function () {});
        });
    } catch (e) { /* best-effort */ }
})();
</script>
<script>
    // A valid cached document is not enough if Alpine or its baked boot data fails
    // after parsing. Keep the splash until the component itself reports readiness;
    // report a small support-safe diagnostic and make exactly one fresh, cache-bypass
    // attempt before exposing a manual retry. This deliberately does NOT treat an
    // empty catalogue or a hidden grid as a failure.
    (function () {
        var variant = 'pra', retryKey = 'tn-sale-boot-recovery:' + location.pathname;
        var splash = document.getElementById('tn-boot-splash');
        var title = document.getElementById('tn-boot-title');
        var hint = document.getElementById('tn-boot-hint');
        var retry = document.getElementById('tn-boot-retry');
        var state = { ready: false, failed: false, recovering: false };
        function diagnostic(reason, detail) {
            var payload = {
                variant: variant, reason: String(reason || 'unknown').slice(0, 80),
                message: String(detail || '').slice(0, 180), online: navigator.onLine,
                controlled: !!(navigator.serviceWorker && navigator.serviceWorker.controller),
                path: location.pathname
            };
            console.error('TaxNest sale boot failed', payload);
            try { localStorage.setItem('tn_sale_boot_diagnostic', JSON.stringify(payload)); } catch (_) {}
            try {
                fetch('{{ route('pos.api.boot-diagnostics', [], false) }}', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    credentials: 'same-origin', body: JSON.stringify(payload)
                }).catch(function () {});
            } catch (_) {}
        }
        function freshAttempt() {
            if (state.recovering) return;
            state.recovering = true;
            try { navigator.serviceWorker && navigator.serviceWorker.controller && navigator.serviceWorker.controller.postMessage({ type: 'TN_DROP_SALE_CACHE' }); } catch (_) {}
            var next = new URL(location.href);
            next.searchParams.set('__tn_sale_recover', '1');
            location.replace(next.pathname + '?' + next.searchParams.toString());
        }
        function fail(reason, detail) {
            if (state.ready || state.failed) return;
            state.failed = true;
            diagnostic(reason, detail);
            if (title) title.textContent = splash.getAttribute('data-failure-title');
            if (hint) hint.textContent = splash.getAttribute('data-failure-hint');
            if (retry) { retry.hidden = false; retry.onclick = freshAttempt; }
            // One cache-bypass navigation only. The query-string route is deliberately
            // outside SALE_CACHE, and the session flag prevents a reload loop.
            try {
                if (navigator.onLine && !new URL(location.href).searchParams.has('__tn_sale_recover') && !sessionStorage.getItem(retryKey)) {
                    sessionStorage.setItem(retryKey, '1');
                    setTimeout(freshAttempt, 700);
                }
            } catch (_) {}
        }
        window.tnSaleBoot = {
            validResponse: async function (response) {
                if (!response || !response.ok || response.redirected || !((response.headers.get('content-type') || '').includes('text/html'))) return false;
                try {
                    var html = await response.clone().text();
                    return html.length > 4096
                        && html.includes('data-tn-sale-document="pra"')
                        && html.includes('data-tn-sale-root')
                        && html.includes('function restaurantPos()')
                        && html.includes('window.tnBootFp');
                } catch (_) { return false; }
            },
            ready: function () {
                if (state.ready) return;
                state.ready = true;
                try { sessionStorage.removeItem(retryKey); } catch (_) {}
                try {
                    var clean = new URL(location.href);
                    if (clean.searchParams.delete('__tn_sale_recover')) history.replaceState({}, '', clean.pathname + (clean.search || '') + clean.hash);
                } catch (_) {}
                if (splash) splash.remove();
            },
            fail: fail
        };
        window.addEventListener('error', function (e) {
            if (!state.ready && (e.error || e.filename)) fail('runtime_error', (e.message || '').slice(0, 180));
        });
        window.addEventListener('unhandledrejection', function (e) {
            if (!state.ready) fail('unhandled_rejection', String(e.reason || '').slice(0, 180));
        });
        setTimeout(function () { fail('startup_timeout', 'sale component did not become ready within 15 seconds'); }, 15000);
    })();
</script>
{{-- One-click Silent Printing prompt (owner mandate, 25 Jul 2026 — "sab ke liye
     solve karo"): shops with a connected Desktop Agent almost never find
     /pos/printer-settings, so first prints stutter via browser printing forever.
     Floating card (fixed — never disturbs the Screen-Fit layout), ADMIN/MANAGER
     ONLY + not pending; server re-validates everything (smartPrinterPick) so
     this block is presentational. Dismiss / manual settings save = never again. --}}
@php
    $__pp = $company->printerSettings();
    $__ppUser = auth('pos')->user();
    $__ppShow = $__ppUser && !$__ppUser->isPosCashier()
        && !$company->isPending()
        && $company->agent_enabled
        && !$__pp['silent_print_enabled']
        && empty($__pp['prompt_dismissed_at'])
        && !empty($__pp['available_printers'])
        && !empty($__pp['printers_reported_at'])
        && \Carbon\Carbon::parse($__pp['printers_reported_at'])->gt(now()->subDays(7));
    $__ppPick = $__ppShow ? \App\Http\Controllers\PosController::smartPrinterPick($__pp['available_printers']) : null;
    // Billing Scope (07 Aug 2026): stream lock for this account — 'both' (default),
    // 'local' (offline billing only) or 'pra' (PRA billing only). Drives which
    // sale-screen entry points render; server guards re-enforce everything.
    // Task 1186: EXPLICIT scope only — the derived default governs visibility,
    // never the sale-screen write affordances (F9/F10 provisional buttons must
    // keep rendering for a derived-'pra' reporting-ON cashier).
    $uBillScope = $__ppUser?->posBillingScopeExplicit() ?? 'both';
    // Delivery Board on the sale screen (Task 431, owner voice note 10 Aug 2026):
    // shopkeeper request — delivery manager ke liye TEESRI alag ID/window na khole.
    // Button shows under the SAME verdict as the nav "Deliveries" link (pos-app
    // layout line ~709): delivery feature ON + riders plan gate + Custom Access
    // tick ($posNavCan-equivalent, incl. no-delivery-manager fallback inside
    // posCustomAllows). The board itself opens in a lazy modal IFRAME pointing at
    // /pos/deliveries — the route's own gates (PosAuth + deliveryGate + stream
    // scope) re-enforce everything server-side; zero boot cost until opened.
    $showDeliveriesBoardBtn = !empty($features->delivery)
        && \App\Services\PosFeatureService::planAllows($company, 'riders_enabled')
        && (($__ppUser?->posCustomAllows('deliveries')) ?? true);
    // Quick Return (Task 681): bill number likh kar seedha return form —
    // button sirf tab dikhta hai jab returnsAllowed (Task 678 single verdict);
    // server /pos/return-lookup + return routes sab kuch re-enforce karte hain.
    $canQuickReturn = \App\Services\PosAccessService::returnsAllowed($__ppUser);
@endphp
@if($__ppShow)
<div id="tn-silent-prompt" class="fixed bottom-4 left-4 z-40 max-w-sm rounded-xl bg-purple-800 text-white px-4 py-3 shadow-sm">
    <div class="flex items-start gap-3">
        <svg class="w-6 h-6 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
        <div class="flex-1">
            <div class="font-bold text-sm">{{ __('pos.direct_printing_available') }}</div>
            <p class="text-xs text-purple-100 mt-0.5">{{ __('pos.silent_prompt_body') }}@if($__ppPick) Printer: <b>{{ $__ppPick }}</b>@endif</p>
            <div class="flex items-center gap-2 mt-2">
                @if($__ppPick)
                <button type="button" onclick="tnSilentPromptAct('enable', this)" class="bg-white text-purple-800 font-bold text-xs px-3 py-1.5 rounded-lg">{{ __('pos.yes_turn_on') }}</button>
                @else
                <a href="{{ route('pos.printer-settings') }}" class="bg-white text-purple-800 font-bold text-xs px-3 py-1.5 rounded-lg">{{ __('pos.choose_printer') }}</a>
                @endif
                <button type="button" onclick="tnSilentPromptAct('dismiss', this)" class="text-purple-200 hover:text-white text-xs underline">{{ __('pos.no_keep_as_is') }}</button>
            </div>
        </div>
    </div>
</div>
<script>
    function tnSilentPromptAct(action, btn) {
        btn.disabled = true;
        fetch('{{ route('pos.api.printer-prompt') }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': (document.querySelector('meta[name=csrf-token]') || {}).content || ''
            },
            body: JSON.stringify({ action: action })
        }).then(function (r) { return r.json(); }).then(function (d) {
            var el = document.getElementById('tn-silent-prompt');
            if (action === 'enable' && d && d.success) {
                if (el) el.innerHTML = '<div class="font-bold text-sm text-center"></div>'; el.firstChild.textContent = window.TXT.silent_print_on;
                setTimeout(function () { location.reload(); }, 1200);
            } else if (el) { el.remove(); }
        }).catch(function () {
            var el = document.getElementById('tn-silent-prompt');
            if (el) el.remove();
        });
    }
</script>
@endif
<style>
*, *::before, *::after { font-family: 'Inter', system-ui, -apple-system, sans-serif; }
/* Delivery is an operational action, not a skin accent: fixed neutral states
   retain readable contrast under every company colour skin and never glow. */
.tn-deliveries-button { color:#1e293b; background:#f8fafc; border:1px solid #94a3b8; box-shadow:none !important; }
.tn-deliveries-button:hover { color:#0f172a; background:#e2e8f0; border-color:#64748b; box-shadow:none !important; }
.tn-deliveries-button:focus-visible { outline:2px solid #475569; outline-offset:2px; box-shadow:none !important; }
.dark .tn-deliveries-button { color:#f1f5f9; background:#334155; border-color:#94a3b8; }
.dark .tn-deliveries-button:hover { color:#fff; background:#475569; border-color:#cbd5e1; }
@keyframes cartPop { 0% { transform: scale(1); } 50% { transform: scale(1.12); } 100% { transform: scale(1); } }
@keyframes slideIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
@keyframes slideOut { from { opacity: 1; transform: translateX(0); max-height: 120px; } to { opacity: 0; transform: translateX(60px); max-height: 0; padding-top:0; padding-bottom:0; margin:0; } }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
@keyframes fadeInUp { from { opacity: 0; transform: translateY(8px) scale(0.97); } to { opacity: 1; transform: translateY(0) scale(1); } }
@keyframes shimmer { 0% { background-position: -200% 0; } 100% { background-position: 200% 0; } }
@keyframes pulse-ring { 0% { transform: scale(0.8); opacity: 1; } 100% { transform: scale(1.8); opacity: 0; } }
@keyframes scaleIn { 0% { transform: scale(0); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
@keyframes qtyPop { 0% { transform: scale(1); } 40% { transform: scale(1.2); } 100% { transform: scale(1); } }
@keyframes cartItemAdd { 0% { opacity: 0; transform: translateX(-20px) scale(0.95); } 100% { opacity: 1; transform: translateX(0) scale(1); } }
@keyframes ripple { to { transform: scale(4); opacity: 0; } }
@keyframes toastSlide { from { transform: translateX(120%); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
@keyframes toastSlideOut { from { transform: translateX(0); opacity: 1; } to { transform: translateX(120%); opacity: 0; } }
@keyframes floatBadge { 0% { transform: translateY(0) scale(1); } 50% { transform: translateY(-3px) scale(1.05); } 100% { transform: translateY(0) scale(1); } }
@keyframes cardEnter { from { opacity: 0; transform: translateY(16px) scale(0.92); } to { opacity: 1; transform: translateY(0) scale(1); } }
@keyframes pulseGlow { 0%, 100% { box-shadow: 0 0 0 0 rgba(124,58,237,0.4); } 50% { box-shadow: 0 0 0 6px rgba(124,58,237,0); } }
.cart-pop { animation: cartPop 0.25s cubic-bezier(0.34, 1.56, 0.64, 1); }
.qty-pop { animation: qtyPop 0.2s cubic-bezier(0.34, 1.56, 0.64, 1); }
.slide-in { animation: slideIn 0.25s cubic-bezier(0.16, 1, 0.3, 1); }
.fade-in { animation: fadeInUp 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
.cart-item-enter { animation: cartItemAdd 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
.cart-item-exit { animation: slideOut 0.25s ease forwards; overflow: hidden; }
.skeleton { background: linear-gradient(90deg, #e5e7eb 25%, #f3f4f6 50%, #e5e7eb 75%); background-size: 200% 100%; animation: shimmer 1.5s ease-in-out infinite; }
.dark .skeleton { background: linear-gradient(90deg, #1f2937 25%, #374151 50%, #1f2937 75%); background-size: 200% 100%; }
.prod-card { transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1); cursor: pointer; position: relative; animation: cardEnter 0.35s cubic-bezier(0.16, 1, 0.3, 1) both; }
.prod-card:nth-child(2) { animation-delay: 0.02s; } .prod-card:nth-child(3) { animation-delay: 0.04s; } .prod-card:nth-child(4) { animation-delay: 0.06s; } .prod-card:nth-child(5) { animation-delay: 0.08s; } .prod-card:nth-child(6) { animation-delay: 0.1s; }
.prod-card:hover { transform: translateY(-6px) scale(1.02); box-shadow: 0 20px 40px -12px rgba(0,0,0,0.18), 0 0 0 1px rgba(124,58,237,0.1); }
.prod-card:active { transform: translateY(-2px) scale(0.97); transition-duration: 0.1s; }
.prod-card .quick-add { opacity: 0; transform: scale(0.5) rotate(-90deg); transition: all 0.25s cubic-bezier(0.34, 1.56, 0.64, 1); }
.prod-card:hover .quick-add { opacity: 1; transform: scale(1) rotate(0deg); }
.prod-card.stock-out { opacity: 0.5; pointer-events: none; filter: grayscale(0.5); }
.prod-card.stock-out.allow-add { opacity: 0.7; pointer-events: auto; filter: grayscale(0.3); }
.prod-card .cart-qty-badge { animation: floatBadge 2s ease-in-out infinite; }
.letter-A,.letter-B { background: linear-gradient(135deg, #f472b6, #ec4899, #db2777) !important; }
.letter-C,.letter-D { background: linear-gradient(135deg, #a78bfa, #8b5cf6, #7c3aed) !important; }
.letter-E,.letter-F { background: linear-gradient(135deg, #60a5fa, #3b82f6, #2563eb) !important; }
.letter-G,.letter-H { background: linear-gradient(135deg, #34d399, #10b981, #059669) !important; }
.letter-I,.letter-J { background: linear-gradient(135deg, #fbbf24, #f59e0b, #d97706) !important; }
.letter-K,.letter-L { background: linear-gradient(135deg, #f87171, #ef4444, #dc2626) !important; }
.letter-M,.letter-N { background: linear-gradient(135deg, #c084fc, #a855f7, #9333ea) !important; }
.letter-O,.letter-P { background: linear-gradient(135deg, #38bdf8, #0ea5e9, #0284c7) !important; }
.letter-Q,.letter-R { background: linear-gradient(135deg, #fb923c, #f97316, #ea580c) !important; }
.letter-S,.letter-T { background: linear-gradient(135deg, #2dd4bf, #14b8a6, #0d9488) !important; }
.letter-U,.letter-V { background: linear-gradient(135deg, #e879f9, #d946ef, #c026d3) !important; }
.letter-W,.letter-X { background: linear-gradient(135deg, #818cf8, #6366f1, #4f46e5) !important; }
.letter-Y,.letter-Z { background: linear-gradient(135deg, #a3e635, #84cc16, #65a30d) !important; }
.cat-pill { transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1); white-space: nowrap; position: relative; overflow: hidden; }
/* Alpine's selected-row :style replaces inline styles; keep wrapping in CSS. */
.tn-sale-root [data-search-result-name] { display: block; min-width: 0; max-width: 100%; white-space: normal; overflow-wrap: anywhere; }
.cat-pill:hover { transform: translateY(-2px) scale(1.05); box-shadow: 0 4px 12px rgba(0,0,0,0.08); }
.cat-pill.active { background: linear-gradient(135deg, #7c3aed, #a855f7); color: white; box-shadow: 0 1px 2px rgba(0,0,0,.08); transform: scale(1.05); }
.cart-item { transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1); }
.cart-item:hover { background: rgba(139,92,246,0.06); }
.stock-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
.stock-available { background: #22c55e; box-shadow: 0 0 6px rgba(34,197,94,0.4); }
.stock-low { background: #f59e0b; box-shadow: 0 0 6px rgba(245,158,11,0.5); animation: pulseGlow 2s ease-in-out infinite; }
.stock-low { --tw-shadow-color: rgba(245,158,11,0.4); }
.stock-out { background: #ef4444; box-shadow: 0 0 4px rgba(239,68,68,0.3); }
.btn-ripple { position: relative; overflow: hidden; }
.btn-ripple::after { content: ''; position: absolute; width: 100%; padding-top: 100%; border-radius: 50%; background: rgba(255,255,255,0.2); top: 50%; left: 50%; transform: translate(-50%, -50%) scale(0); opacity: 1; transition: none; }
.btn-ripple:active::after { animation: ripple 0.5s ease-out; }
.toast-enter { animation: toastSlide 0.4s cubic-bezier(0.16, 1, 0.3, 1); }
.toast-exit { animation: toastSlideOut 0.3s ease forwards; }
.price-badge { background: linear-gradient(135deg, rgba(124,58,237,0.08), rgba(124,58,237,0.15)); border: 1px solid rgba(124,58,237,0.15); border-radius: 8px; padding: 2px 8px; }
.dark .price-badge { background: linear-gradient(135deg, rgba(167,139,250,0.1), rgba(167,139,250,0.2)); border-color: rgba(167,139,250,0.2); }
/* ── Cart column full height (ZFC customer feedback, 25 Jul 2026) ──
   The two action-bar rows used to span the FULL width, so the band above the
   cart column sat empty. The bars now live INSIDE the left (products) column
   and the cart column rises to the very top. Custom classes (not Tailwind
   utilities) so no rebuild-dependency for the responsive flip. */
.tn-body-row { display: flex; flex-direction: column; flex: 1 1 0%; min-width: 0; min-height: 0; overflow: hidden; }
.tn-left-col { display: flex; flex-direction: column; min-width: 0; min-height: 0; overflow: hidden; }
.tn-sale-root { height: calc(100vh - 60px); height: calc(100dvh - 60px); max-height: calc(100dvh - 60px); }
@media (min-width: 768px) {
    .tn-body-row { flex-direction: row; }
    .tn-left-col { flex: 1 1 0%; }
}
@media (max-width: 767px) {
    /* Mobile: bars stack ABOVE the cart exactly like before — cart fills the rest */
    .tn-body-row > .tn-cart-col { flex: 1 1 0%; min-height: 0; }
}
@media (min-width: 768px) and (max-height: 760px) {
    /* Browser zoom reduces the CSS viewport height. Keep the complete cart,
       totals and final actions reachable instead of clipping them at the root. */
    .tn-cart-col { min-height: 0; overflow-y: auto; }
    .tn-cart-col [x-ref="cartList"] { flex: 1 1 auto; min-height: 8rem; max-height: 55vh; max-height: 55dvh; overflow-y: auto; }
    .mobile-sticky-pay {
        position: sticky;
        bottom: 0;
        z-index: 20;
        padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 8px);
        background: #f9fafb;
        border-top: 1px solid rgba(148,163,184,.28);
    }
    .dark .mobile-sticky-pay { background: #111827; }
}
@media (min-width: 768px) and (max-width: 1023px) {
    .tn-cart-col { min-height: 0; overflow-y: auto; }
    .tn-cart-col [x-ref="cartList"] { flex: 1 1 auto; min-height: 8rem; max-height: 55vh; max-height: 55dvh; overflow-y: auto; }
    .mobile-sticky-pay { position: sticky; bottom: 0; z-index: 20; background: #f9fafb; border-top: 1px solid rgba(148,163,184,.28); padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 8px); }
    .dark .mobile-sticky-pay { background: #111827; }
}

/* ── WIDE-CART layout (owner-approved "Variant A" mockup, 28 Jul 2026) ──
   Products-hidden mode (showProducts=false) par DESKTOP layout flip: top bars
   full-width rehte hain, neeche cart poori width LEFT me phailta hai aur payment/
   totals ka block RIGHT column ban jata hai (product grid area collapse).
   .tn-cart-main / .tn-cart-side wrappers are display:contents by DEFAULT, so the
   normal (grid-ON) layout and mobile are bit-for-bit unchanged. Mobile (<768px)
   kabhi widecart nahi hota. Custom classes — no Tailwind rebuild dependency. */
.tn-cart-main { display: flex; flex-direction: column; flex: 1 1 0%; min-width: 0; min-height: 0; }
.tn-cart-side { display: contents; }
/* Wheel/touch may chain from the list into its own footer rail, not the page. */
.tn-cart-col { overscroll-behavior-y: contain; }
/* Legacy fallback (no display:contents): wrappers become plain flex columns that
   reproduce the original stacking — cart list pane flexes, footer pane sizes to
   content — so old WebViews keep a working (normal) cart layout. */
@supports not (display: contents) {
    .tn-cart-main { display: flex; flex-direction: column; flex: 1 1 0%; min-width: 0; min-height: 0; }
    .tn-cart-side { display: flex; flex-direction: column; flex-shrink: 0; }
}
@media (min-width: 768px) {
    .tn-widecart { flex-direction: column; }
    /* Widecart: left col shrinks to the bars' height — its overflow:hidden would
       clip the search dropdown to a 1px sliver (owner report, 1 Aug 2026). Let it
       overflow (grid is display:none anyway) and lift it above the cart panes. */
    .tn-widecart .tn-left-col { flex: 0 0 auto; overflow: visible; position: relative; z-index: 30; }
    /* Products area shrinks to just the category strip + Akhri Bills (toggle wapas ON karne ka raasta wahin hai) */
    .tn-widecart .tn-left-col > div.flex-1 { flex: 0 0 auto; }
    .tn-widecart [x-ref="gridContainer"] { display: none; }
    .tn-widecart .tn-cart-col { width: 100% !important; flex: 1 1 0%; min-height: 0; flex-direction: row; border-left: 0; border-top: 1px solid rgba(148,163,184,.28); }
    .tn-widecart .tn-cart-main { display: flex; flex-direction: column; flex: 1 1 0%; min-width: 0; min-height: 0; }
    .tn-widecart .tn-cart-side { display: flex; flex-direction: column; flex: 0 0 400px; width: 400px; min-height: 0; overflow-y: auto; border-left: 1px solid rgba(148,163,184,.28); }
    .tn-widecart .tn-cart-side > div:first-child { border-top: 0; }

    /* ── C-style totals card in widecart (owner pick, 28 Jul 2026) ──
       Variant C ka "Payment" look: white card, halki dark-gray rows label-left /
       value-right, neeche border ke baad Grand Total theme-accent color me bada.
       Sirf DESKTOP widecart me — normal grid-ON band aur mobile band (purple)
       bilkul unchanged. Theme-safe: accent color pos-app ke --accent-* vars se. */
    /* NOTE: body-prefixed + .bg-purple-900 repeated for specificity — pos-app ka
       theme engine `body:not([data-theme=purple]) .bg-purple-900 {...!important}`
       (0,2,1) warna is rule ko beat kar deta hai (red/blue/etc themes par). */
    /* Owner (ZFC 28 Jul 2026): normal-mode totals band must be DARK BLACK — the
       theme engine's bg-purple-900 remap washed it to a light accent shade on
       non-purple themes ("light black"). :not(.tn-widecart) keeps the C-style
       white totals card untouched; extra class hops out-rank the theme's
       body:not([data-theme=purple]) .bg-purple-900 override. */
    body .tn-body-row:not(.tn-widecart) .tn-cart-col .tn-total-band.bg-purple-900 { background: #0b0f14 !important; }
    body .tn-widecart .tn-total-band.bg-purple-900 { background: #fff !important; border-top: 1px solid #e5e7eb; padding: 12px 16px; }
    .tn-widecart .tn-total-band > .flex { flex-direction: column; align-items: stretch; gap: 8px; }
    .tn-widecart .tn-total-band > .flex > .min-w-0 { width: 100%; }
    .tn-widecart .tn-total-band > .flex > .min-w-0 > .flex { justify-content: space-between; font-size: 13px; line-height: 1.5; }
    .tn-widecart .tn-total-band > .flex > .text-right { border-top: 1px solid #e5e7eb; padding-top: 8px; display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
    .tn-widecart .tn-total-band .text-white\/75 { color: #4b5563 !important; }
    .tn-widecart .tn-total-band .text-white\/60 { color: #374151 !important; }
    .tn-widecart .tn-total-band .text-white\/50 { color: #6b7280 !important; }
    .tn-widecart .tn-total-band .text-orange-300 { color: #dc2626 !important; }
    .tn-widecart .tn-total-band .text-green-300 { color: #059669 !important; }
    .tn-widecart .tn-total-band .text-red-300 { color: #dc2626 !important; }
    .tn-widecart .tn-total-band .bg-white\/15 { background: #f3f4f6 !important; color: #4b5563 !important; }
    .tn-widecart .tn-total-band .total-line { color: hsl(var(--accent-h, 263), var(--accent-s, 70%), var(--accent-l, 50%)) !important; }
}

@media (max-width: 767px) {
    /* ── Mobile cart fix (owner iPhone screenshot, 25 Jul 2026) ──
       The sale screen has a FIXED app height, so the tall cart footer (Notes +
       Total band + pay buttons) gets clipped on phones and the sticky pay block
       used to hover OVER Order Notes with a see-through background (background:
       inherit resolved to the parent's translucent bg-gray-50/80). Fix: let the
       whole cart column scroll on mobile and dock the pay block with a SOLID
       background + top hairline so content scrolls cleanly underneath it. */
    .tn-cart-col { overflow-y: auto; }
    .tn-cart-col [x-ref="cartList"] { flex: 1 1 auto; min-height: 8rem; max-height: 55vh; max-height: 55dvh; overflow-y: auto; }
    .mobile-sticky-pay { position: sticky; bottom: 0; z-index: 20; background: #f9fafb; border-top: 1px solid rgba(148,163,184,.28); box-shadow: 0 -10px 24px rgba(0,0,0,.10); padding-bottom: env(safe-area-inset-bottom, 0); }
    .dark .mobile-sticky-pay { background: #111827; }
    .mobile-collapse-header { cursor: pointer; user-select: none; }
    .mobile-collapse-header::after { content: '▾'; float: right; transition: transform 0.2s; font-size: 10px; color: #9ca3af; }
    .mobile-collapse-header.collapsed::after { transform: rotate(-90deg); }
    .prod-card { min-height: 0; }
    .prod-card:hover { transform: none; box-shadow: 0 4px 12px rgba(0,0,0,0.08); }
    .prod-card:active { transform: scale(0.96); }
    .cart-item { padding: 10px 12px !important; }
    .cart-item .qty-btn-mobile { min-width: 44px; min-height: 44px; }

    /* ── Mobile polish (Jul 2026): keyboard hints are meaningless on touch ── */
    .tn-sale-root kbd { display: none !important; }

    /* Toggles strip: wrap neatly instead of clipping PRA Reporting off-screen */
    .tn-toggles-strip { flex-wrap: wrap; justify-content: center; row-gap: 4px; column-gap: 14px; padding: 5px 8px; }
    .tn-toggles-strip .w-px { display: none; }
    .tn-toggles-strip span:first-child { white-space: nowrap; }

    /* Guided-flow coach strip: single tidy line — no chevrons, tighter pills */
    .tn-flow-strip { gap: 3px; padding: 4px 6px; flex-wrap: nowrap; overflow-x: auto; }
    .tn-flow-strip svg { display: none; }
    .tn-flow-strip span[x-text] { padding: 2px 7px; font-size: 10px; white-space: nowrap; }

    /* Action bar (2 rows since Jul 2026): customer full-width on row 1, search full-width
       on row 2; buttons wrap below their row (nothing clipped anymore) */
    .tn-action-bar { flex-wrap: wrap; row-gap: 6px; }
    .tn-action-row1 > div:first-child { min-width: 0 !important; max-width: none !important; flex: 1 1 100%; }
    .tn-action-row2 > .flex-1.relative { flex: 1 1 100%; }
    /* Tidy wrap (25 Jul 2026): stretch the action-bar buttons evenly so wrapped
       rows form a clean grid instead of ragged left-hugging pills. */
    .tn-action-row1 > button, .tn-action-row2 > button { flex: 1 1 auto; justify-content: center; }
    .tn-action-row1 > div.overflow-hidden { flex: 1 1 auto; display: flex; }
    .tn-action-row1 > div.overflow-hidden > button { flex: 1 1 auto; }
    /* F-key chips are meaningless on touch — hide them, show the text labels instead */
    .tn-key-chip { display: none !important; }
    .tn-action-bar > button > span.hidden:not(.font-mono) { display: inline; }

    /* Product grid: tighter cards, always-visible + button (no hover on touch) */
    [x-ref="gridContainer"] { padding: 8px; }
    [x-ref="gridContainer"] .grid { gap: 8px; }
    .prod-card .quick-add { opacity: 1; transform: none; }
    .prod-card .price-badge { font-size: 12px; padding: 1px 6px; }
    .cat-pill { padding-left: 12px; padding-right: 12px; }
}
/* The header intentionally changes to its compact variant below lg.  This
   includes the Desktop Agent's 900px minimum: unlike a phone, its sale area
   stays desktop-shaped, but its top chrome cannot safely host the teleported
   tool rail.  Keep only the fallback control strip adaptive here; do not
   apply phone cart or touch styling to tablet/desktop viewports. */
@media (min-width: 768px) and (max-width: 1023px) {
    .tn-toggles-strip { flex-wrap: wrap; justify-content: center; row-gap: 4px; column-gap: 14px; padding: 5px 8px; }
    .tn-toggles-strip .w-px { display: none; }
    .tn-toggles-strip span:first-child { white-space: nowrap; }
}
.priority-badge { position: relative; }
.priority-badge::after { content: ''; position: absolute; top: -1px; right: -1px; width: 8px; height: 8px; background: #ef4444; border-radius: 50%; }
::-webkit-scrollbar { width: 4px; height: 4px; }
::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 4px; }
.dark ::-webkit-scrollbar-thumb { background: #4b5563; }
.hide-scrollbar::-webkit-scrollbar { display: none; }
.hide-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
.freq-badge { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; font-size: 9px; padding: 1px 6px; border-radius: 999px; font-weight: 700; }
.swipe-hint { position: absolute; right: 0; top: 0; bottom: 0; width: 60px; background: linear-gradient(90deg, transparent, rgba(239,68,68,0.1)); display: flex; align-items: center; justify-content: center; opacity: 0; transition: opacity 0.2s; pointer-events: none; }
.cart-item:hover .swipe-hint { opacity: 1; }
@keyframes confettiFall { 0% { transform: translateY(-20px) rotate(0deg) scale(0); opacity: 1; } 50% { opacity: 1; } 100% { transform: translateY(200px) rotate(720deg) scale(1); opacity: 0; } }
@keyframes successPulse { 0% { box-shadow: 0 0 0 0 rgba(34,197,94,0.5); } 70% { box-shadow: 0 0 0 20px rgba(34,197,94,0); } 100% { box-shadow: 0 0 0 0 rgba(34,197,94,0); } }
@keyframes checkDraw { 0% { stroke-dashoffset: 24; } 100% { stroke-dashoffset: 0; } }
@keyframes receiptSlideUp { from { opacity: 0; transform: translateY(30px) scale(0.95); } to { opacity: 1; transform: translateY(0) scale(1); } }
.search-glow:focus { box-shadow: 0 0 0 3px rgba(124,58,237,0.15), 0 0 20px rgba(124,58,237,0.1) !important; border-color: #7c3aed !important; }
.dark .search-glow:focus { box-shadow: 0 0 0 3px rgba(167,139,250,0.2), 0 0 20px rgba(167,139,250,0.08) !important; }
@keyframes heldBadgePulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.25); } }
.held-badge-pulse { animation: heldBadgePulse 1.5s ease-in-out infinite; }
.cat-pill.active::after { content: ''; position: absolute; bottom: 0; left: 15%; right: 15%; height: 3px; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.8), transparent); border-radius: 2px; }
.total-animate { transition: all 0.4s cubic-bezier(0.16, 1, 0.3, 1); }
.confetti-piece { position: absolute; width: 8px; height: 8px; border-radius: 2px; animation: confettiFall 1.5s cubic-bezier(0.25, 0.46, 0.45, 0.94) forwards; pointer-events: none; }
.receipt-modal-enter { animation: receiptSlideUp 0.4s cubic-bezier(0.16, 1, 0.3, 1); }
.success-icon-animate { animation: successPulse 1.5s ease-out 0.3s; }

/* -----------------------------------------------------------
   Phase 6 — PREMIUM POLISH LAYER (v13)
   Pure additive CSS. No HTML/JS structural changes.
   Design tokens, refined hover states, tighter rhythm,
   better numerics, consistent button feel, calmer chrome.
   ----------------------------------------------------------- */

:root {
    --tn-radius:14px;
    --tn-radius-sm:10px;
    --tn-ease: cubic-bezier(0.16, 1, 0.3, 1);
    --tn-dur-fast:.15s;
    --tn-dur:.2s;
    --tn-primary:#6366f1;       /* indigo-500 */
    --tn-primary-strong:#4f46e5;/* indigo-600 */
    --tn-accent:#a855f7;        /* purple-500 */
    --tn-success:#16a34a;
    --tn-success-strong:#15803d;
    --tn-warning:#f59e0b;
    --tn-danger:#ef4444;
    --tn-surface:#ffffff;
    --tn-ink:#0f172a;
    --tn-mute:#64748b;
}
.dark :root, .dark { --tn-surface:#0b0f1a; --tn-ink:#f1f5f9; }

/* Tabular numerics for ALL prices/totals — zero shift between digits */
[x-text*="toLocaleString"], .tn-num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }

/* Universal button-press micro-interaction (additive — doesn't override per-button colors) */
button { transition: transform var(--tn-dur-fast) var(--tn-ease), box-shadow var(--tn-dur) var(--tn-ease), background-color var(--tn-dur) var(--tn-ease), color var(--tn-dur) var(--tn-ease), opacity var(--tn-dur) var(--tn-ease); }
button:not(:disabled):active { transform: translateY(1px) scale(0.98); }

/* Cart row — softer hover + active accent stripe on the left */
.cart-item { position: relative; border-radius: 10px; margin: 0 4px; border-bottom: none !important; }
.cart-item + .cart-item { border-top: 1px solid rgba(148,163,184,.12); }
.cart-item:hover { background: linear-gradient(90deg, rgba(124,58,237,.04), transparent); }
.cart-item::before { content:""; position:absolute; left:0; top:8px; bottom:8px; width:3px; border-radius:3px; background: transparent; transition: background var(--tn-dur) var(--tn-ease); }
.cart-item.cart-row-active::before { background: linear-gradient(180deg, var(--tn-accent), var(--tn-primary)); }
.cart-item.cart-row-active { background: linear-gradient(90deg, rgba(168,85,247,.10), rgba(99,102,241,.04)) !important; outline: none !important; }

/* Cart qty input — clearer & more touch-friendly */
[data-qty-input] { font-variant-numeric: tabular-nums; letter-spacing: .02em; }
[data-qty-input]:focus { box-shadow: 0 0 0 3px rgba(99,102,241,.18) !important; }

/* Larger, smoother total */
.total-line { font-variant-numeric: tabular-nums; letter-spacing: -.01em; }

/* Pay button — premium primary action */
.pay-btn-premium {
    background: linear-gradient(135deg, #16a34a 0%, #059669 60%, #047857 100%);
    box-shadow: 0 1px 2px rgba(0,0,0,.08);
    letter-spacing: .01em;
}
.pay-btn-premium:hover:not(:disabled) { box-shadow: 0 2px 4px rgba(0,0,0,.10); transform: translateY(-1px); }

/* Section dividers — calmer, hairline, dark-mode aware */
.tn-hairline { border-color: rgba(148,163,184,.16) !important; }
.dark .tn-hairline { border-color: rgba(148,163,184,.12) !important; }

/* Empty-state container — gentler tone, soft float */
@keyframes tnFloat { 0%,100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
.tn-empty { animation: fadeIn .35s var(--tn-ease) both; }
.tn-empty-icon { animation: tnFloat 3s ease-in-out infinite; }

/* Touch-friendly tap targets on tablets (>= sm, < lg) */
@media (min-width: 640px) and (max-width: 1023px) {
    .cart-item button, .cat-pill, .prod-card { min-height: 40px; }
}

/* Reduce visual clutter — strip default focus outlines on click, keep keyboard a11y */
button:focus:not(:focus-visible) { outline: none; }
input:focus:not(:focus-visible) { outline: none; }

/* Modal backdrop — calmer, less heavy */
.tn-modal-backdrop { background: rgba(15,23,42,.55); backdrop-filter: blur(8px); }

/* Honor reduced-motion */
@media (prefers-reduced-motion: reduce) {
    *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; transition-duration: .01ms !important; }
}
</style>
<link rel="stylesheet" href="{{ asset('css/premium-pos.css') }}?v={{ @filemtime(public_path('css/premium-pos.css')) }}">
<script>
window.history.pushState(null, null, window.location.href);
window.addEventListener('popstate', function() {
    window.history.pushState(null, null, window.location.href);
});
</script>

{{-- Screen Fit: CSS zoom needs an inverse logical height so manual values above
     100% cannot push the payment rail below the viewport. Offsets match the
     rendered shell: 60px desktop/tablet, 64px PRA phone. Auto mode picks the zoom; manual % is
     per-device via localStorage 'tn_screen_fit'. Empty string = normal 100% layout. --}}
<div data-tn-sale-document="pra" data-tn-sale-root x-data="restaurantPos()" @wheel="handleGlobalWheel($event)" class="tn-premium-sale tn-sale-root flex flex-col overflow-hidden bg-gray-50 dark:bg-gray-950" :style="fitStyleStr">
    @include('pos.partials.kot-action-required-banner', ['canOfferKotReprint' => true])
    @include('pos.partials.kot-status-banner')

    {{-- Task 127: Starter offline-locked notice — persistent (while offline), dismissible.
         Shows ONLY when the shop is offline AND the plan does not allow offline billing,
         so cashiers know this is a package limit, not a bug. Admin/owner get an upgrade
         link to billing; confined cashiers get "ask your admin" text instead.
         Uses amber (warning) tones — not red — since nothing is broken. --}}
    <div x-cloak x-show="syncStatus === 'offline' && !offlineAllowed && !offlineLockDismissed"
         data-pos-free-access-notice
         class="flex items-start gap-3 px-4 py-2.5 bg-amber-50 dark:bg-amber-900/30 border-b border-amber-300 dark:border-amber-700 flex-shrink-0">
        <svg class="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>
        <div class="flex-1 min-w-0">
            <p class="text-[13px] font-bold text-amber-800 dark:text-amber-200">{{ __('pos.offline_locked_title') }}</p>
            <p class="text-[12px] text-amber-700 dark:text-amber-300">{{ __('pos.offline_locked_body') }}
                @if(auth('pos')->user()?->isPosCashier())
                    <span class="font-semibold">{{ __('pos.offline_locked_ask_admin') }}</span>
                @endif
            </p>
        </div>
        @unless(auth('pos')->user()?->isPosCashier())
        <a href="{{ route('pos.billing') }}" class="flex-shrink-0 px-3 py-1.5 rounded-lg text-[12px] font-bold bg-amber-600 hover:bg-amber-700 text-white transition self-center">{{ __('pos.offline_locked_upgrade') }}</a>
        @endunless
        <button type="button" @click="offlineLockDismissed = true" class="flex-shrink-0 p-1 rounded-lg text-amber-700 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-800/40 transition self-center" title="{{ __('pos.dismiss') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>

    {{-- ═══════════ NAV SALE TOOLS (Jul 2026 redesign, owner-approved mockup) ═══════════
         Desktop (md+): the utility pills (Local/Failed/Reprint/Held + sync), the "+ New Sale"
         action and a "Switches" dropdown (PRA / Auto-Print / Auto-KOT) live INSIDE the black
         top-nav — teleported into #tn-nav-sale-tools (pos-app.blade.php) via x-teleport so
         they KEEP this restaurantPos() Alpine scope. The old in-page buttons + toggles strip
         below stay as the compact-layout fallback (lg:hidden) — same state, same handlers.
         Desktop Agent windows can be 900 CSS px wide, where the full desktop chrome leaves
         no reliable room for this teleported strip. --}}
    <template x-teleport="#tn-nav-sale-tools">
        {{-- mx-auto: centered while it fits; parent #tn-nav-sale-tools is overflow-x-auto so on
             narrow screens the strip scrolls instead of spilling over the user menu (ZFC bug). --}}
        <div class="flex items-center gap-1.5 mx-auto flex-shrink-0" x-data="{ switchesOpen: false, autoPrintLoading: false, autoKotLoading: false, swTop: 0, swRight: 0 }">

            {{-- + New Sale — replaces the static nav link on this page (action = clear & restart) --}}
            <button @click="newSale()" data-nav-new-sale="action" class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-white bg-purple-600 hover:bg-purple-700 shadow-sm transition flex-shrink-0" title="{{ __('pos.ti_new_sale_clear') }}">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
                <span class="hidden lg:inline">{{ __('pos.new_sale') }}</span>
            </button>

            {{-- Local (provisional) bills — F10. Hidden for 'pra'-scoped staff:
                 their provisional list is server-emptied anyway. --}}
            @if($uBillScope !== 'pra')
            <button @click="openLocalBills()" class="relative flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-purple-700 dark:text-purple-400 bg-purple-50 dark:bg-purple-900/20 border border-purple-200 dark:border-purple-800 hover:bg-purple-100 transition flex-shrink-0" title="Provisional bills (local — not submitted to PRA). Press F10.">
                <span class="tn-key-chip text-[9px] bg-purple-400/30 px-1 rounded">F10</span>
                <span class="hidden lg:inline">{{ __('pos.local_word') }}</span>
                <span x-show="localBills.length > 0" class="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 bg-purple-600 text-white text-[9px] rounded-full flex items-center justify-center font-bold" x-text="localBills.length"></span>
            </button>
            @endif

            {{-- Pending Deliveries (Task 114) — today's delivery provisionals, one-click final.
                 Button only appears when there IS something pending (light footprint). --}}
            {{-- Task 524: button purani unassigned par bhi khulta hai (reachability),
                 magar numeric badge sirf FRESH ginti dikhata hai. --}}
            <button data-tn-delivery-action="pending" x-show="deliveryBefore || pendingDeliveryBills().length > 0 || staleDeliveryBills().length > 0" x-cloak @click="openPendingDeliveries()" class="relative flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 transition flex-shrink-0" title="{{ __('pos.pending_deliveries_hint') }}">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
                <span class="hidden lg:inline">{{ __('pos.pending_deliveries') }}</span>
                <span x-show="pendingDeliveryBills().length > 0" class="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 bg-amber-600 text-white text-[9px] rounded-full flex items-center justify-center font-bold" x-text="pendingDeliveryBills().length + (deliveryBefore ? ' +' : '')"></span>
            </button>

            {{-- Delivery Board (Task 431): rider assign / delivered / settle in a modal
                 iframe — delivery manager ko alag ID/window ki zaroorat nahi. --}}
            @if($showDeliveriesBoardBtn)
            <button data-tn-delivery-action="board" type="button" onclick="tnOpenDeliveryBoard()" class="tn-deliveries-button flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold transition flex-shrink-0" title="{{ __('pos.deliveries_board') }}">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
                <span class="hidden lg:inline">{{ __('pos.deliveries_board') }}</span>
            </button>
            @endif

            {{-- Failed PRA bills — F11 --}}
            <button @click="openFailedBills()" class="relative flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-red-700 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 hover:bg-red-100 transition flex-shrink-0" title="{{ __('pos.ti_failed_pra_f11') }}">
                <span class="tn-key-chip text-[9px] bg-red-400/30 px-1 rounded">F11</span>
                <span class="hidden lg:inline">{{ __('pos.failed_word_html') }}</span>
                <span x-show="failedBills.length > 0" class="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 bg-red-600 text-white text-[9px] rounded-full flex items-center justify-center font-bold animate-pulse" x-text="failedBills.length"></span>
            </button>

            {{-- Reprint today's bills — Alt+R (teal family, no-blue rule) --}}
            <button @click="openReprint()" class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-teal-700 dark:text-teal-400 bg-teal-50 dark:bg-teal-900/20 border border-teal-200 dark:border-teal-800 hover:bg-teal-100 transition flex-shrink-0" title="{{ __('pos.ti_reprint_today') }}">
                <span class="tn-key-chip text-[9px] bg-teal-400/30 px-1 rounded">Alt+R</span>
                <span class="hidden lg:inline">{{ __('pos.reprint') }}</span>
            </button>

            {{-- Quick Return (Task 681) — bill number likho, seedha return form.
                 Sirf returnsAllowed staff (Task 678 verdict). Rose family. --}}
            @if($canQuickReturn)
            <button @click="openQuickReturn()" class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-rose-700 dark:text-rose-400 bg-rose-50 dark:bg-rose-900/20 border border-rose-200 dark:border-rose-800 hover:bg-rose-100 transition flex-shrink-0" title="{{ __('pos.quick_return_hint') }}">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 15v-1a4 4 0 00-4-4H8m0 0l3 3m-3-3l3-3m9 14V5a2 2 0 00-2-2H6a2 2 0 00-2 2v16l4-2 4 2 4-2 4 2z"/></svg>
                <span class="hidden lg:inline">{{ __('pos.quick_return') }}</span>
            </button>
            @endif

            {{-- Held orders — F3 RETIRED (owner, 26 Jul 2026).
                 25 Aug 2026 (ZFC ki shikayat): ab takeaway/delivery bhi hold hote
                 hain, magar TABLE board sirf table-wali tiles dikhata hai —
                 bina-table held order counter par kahin nazar hi nahi aata tha
                 (shop ne scroll kar ke dhoonda). Is liye yeh chip ab TABLE
                 companies par BHI hai.
                 Jagah ka jhagra (koi shop upar chahti hai, koi jahan hai wahin)
                 switch se nahi, KHUD-CHHUPNE se hal hua: table companies par chip
                 sirf tab aata hai jab koi held order MAUJOOD ho. Zero held =
                 screen bilkul waisi hi jaisi pehle thi. --}}
            <button x-show="{{ ($features->tables ?? false) ? 'heldWindowList().length > 0' : 'true' }}" x-cloak @click="activeHeldIndex = 0; showHeldOrders = !showHeldOrders" class="relative flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 transition flex-shrink-0" title="{{ __('pos.ti_held_orders') }}">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span class="hidden lg:inline">{{ __('pos.held') }}</span>
                <span x-show="heldWindowList().length > 0" class="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 bg-red-500 text-white text-[9px] rounded-full flex items-center justify-center font-bold" x-text="heldWindowList().length"></span>
            </button>

            {{-- 🟢/🟡/🔴 Auto-Sync status pill — same logic as the mobile copy --}}
            <button type="button" @click="openOfflineQueue()" class="flex items-center gap-1.5 px-2 py-1.5 rounded-lg text-[10px] font-bold border transition flex-shrink-0"
                 :class="syncStatus === 'online' ? 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800' : (syncStatus === 'syncing' ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800' : 'bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300 border-red-200 dark:border-red-800')"
                 :title="offlineNeedsLogin ? window.TXT.ti_session_expired_sync : (syncStatus === 'online' ? (window.TXT.ti_auto_sync_online + ((failedBills.length + offlineQueueCount) ? ' · ' + (failedBills.length + offlineQueueCount) + window.TXT.ti_pending_click_sync : '')) : (syncStatus === 'syncing' ? window.TXT.ti_syncing_pending : window.TXT.ti_offline_auto_sync))">
                <span class="w-2 h-2 rounded-full"
                      :class="syncStatus === 'online' ? 'bg-emerald-500' : (syncStatus === 'syncing' ? 'bg-amber-500 animate-pulse' : 'bg-red-500 animate-pulse')"></span>
                <span class="hidden xl:inline" x-text="syncStatus === 'online' ? window.TXT.online : (syncStatus === 'syncing' ? window.TXT.syncing_word : window.TXT.offline)"></span>
                <span x-show="(failedBills.length + offlineQueueCount) > 0" class="px-1.5 rounded-full text-[9px] font-black"
                      :class="syncStatus === 'online' ? 'bg-emerald-600 text-white' : 'bg-red-600 text-white'"
                      x-text="failedBills.length + offlineQueueCount"></span>
            </button>

            {{-- PRA/LOCAL billing-MODE badge (Task 1164, owner 18 Aug 2026) — always-visible
                 stream sign so nobody has to open Switches to know which mode the screen is
                 billing in. Bound to root praEnabled → an admin flip in the Switches dropdown
                 updates it instantly; scope-locked cashiers keep the server-baked static value.
                 DISTINCT from the Auto-Sync pill (that one = network): shield icon + PRA ON /
                 LOCAL wording, no status dot. Hidden for Standalone-edition companies. --}}
            @if(($company->pos_integration_mode ?? 'pra') !== 'standalone')
            <span class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[10px] font-black uppercase tracking-wide border flex-shrink-0 select-none"
                  :class="praEnabled ? 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800' : 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800'"
                  :title="praEnabled ? window.TXT.ti_pra_mode_on : window.TXT.ti_pra_mode_local">
                <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.031 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                <span x-text="praEnabled ? window.TXT.pra_mode_on : window.TXT.pra_mode_local"></span>
            </span>
            @endif

            {{-- Switches dropdown — PRA Reporting / Auto-Print / Auto-KOT (same handlers
                 as the mobile toggles strip; cashiers see the read-only PRA badge).
                 NOTE: wrapper is intentionally NOT `relative` — the panel is position:fixed
                 (anchored to the button rect on open) so it escapes the overflow-x-auto
                 clipping of #tn-nav-sale-tools and stays attached to its trigger. --}}
            <div class="flex-shrink-0">
                <button type="button" x-ref="swBtn" @click="switchesOpen = !switchesOpen; if (switchesOpen) { var r = $refs.swBtn.getBoundingClientRect(); swTop = r.bottom + 8; swRight = Math.max(8, window.innerWidth - r.right); }" class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] font-bold text-white bg-white/10 hover:bg-white/20 ring-1 ring-white/15 transition" title="{{ __('pos.ti_switches') }}">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    <span class="hidden lg:inline">{{ __('pos.switches') }}</span>
                    <svg class="w-3 h-3 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </button>
                {{-- Panel is position:fixed anchored to the button rect (computed on open) —
                     it must escape the overflow-x-auto clip of #tn-nav-sale-tools AND stay
                     visually attached to its trigger on wide screens (strip is centered). --}}
                <div x-show="switchesOpen" x-cloak @click.outside="switchesOpen = false" x-transition
                     :style="'top:' + swTop + 'px; right:' + swRight + 'px;'"
                     class="fixed bg-white dark:bg-gray-900 rounded-xl shadow-2xl shadow-black/20 border border-gray-200/80 dark:border-gray-700/80 p-3 z-[100] w-64 space-y-3">

                    @if(($company->pos_integration_mode ?? 'pra') !== 'standalone')
                    {{-- Billing Scope: stream-locked staff (incl. managers) get the
                         read-only badge — their reporting flag is welded to the scope. --}}
                    @if(auth('pos')->user()?->isPosCashier() || $uBillScope !== 'both')
                    @php $praAssignedOnNav = (bool) (auth('pos')->user()?->praReportingEnabled($company)); @endphp
                    <div class="flex items-center justify-between gap-2" title="{{ __('pos.ti_pra_admin_set') }}">
                        <span class="text-[10px] uppercase tracking-wider font-extrabold text-purple-700 dark:text-purple-300">{{ __('pos.pra_reporting') }}</span>
                        @if($praAssignedOnNav)
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 text-[10px] font-black uppercase tracking-wide">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> {{ __('pos.online') }}
                        </span>
                        @else
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-gray-500 dark:text-gray-400 text-[10px] font-black uppercase tracking-wide">
                            <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span> {{ __('pos.offline') }}
                        </span>
                        @endif
                    </div>
                    @else
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] uppercase tracking-wider font-extrabold text-purple-700 dark:text-purple-300">{{ __('pos.pra_reporting') }}</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                @click="praLoading = true; fetch('{{ route('pos.api.toggle-pra') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { praEnabled = !!d.enabled; praLoading = false; window.tnNotify && window.tnNotify(window.TXT.pra_reporting, praEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); }).catch(() => { praLoading = false; alert(window.TXT.toggle_failed); })"
                                :disabled="praLoading"
                                :class="praEnabled ? 'bg-purple-600' : 'bg-gray-400 dark:bg-gray-600'"
                                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                                <span :class="praEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
                            </button>
                            <span x-text="praEnabled ? 'ON' : 'OFF'" :class="praEnabled ? 'text-purple-700 dark:text-purple-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
                            <span x-show="praLoading" class="text-[10px] text-purple-500 animate-pulse">…</span>
                        </div>
                    </div>
                    @endif
                    @endif

                    <div class="flex items-center justify-between gap-2" title="{{ __('pos.ti_auto_print_hint') }}">
                        <span class="text-[10px] uppercase tracking-wider font-extrabold text-emerald-700 dark:text-emerald-300">{{ __('pos.auto_print_label') }}</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                @click="autoPrintLoading = true; fetch('{{ route('pos.api.toggle-auto-print') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { autoPrintEnabled = !!d.enabled; kitchenSettings.print_on_pay = autoPrintEnabled; autoPrintLoading = false; window.tnNotify && window.tnNotify(window.TXT.auto_print_receipt, autoPrintEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); }).catch(() => { autoPrintLoading = false; alert(window.TXT.toggle_failed); })"
                                :disabled="autoPrintLoading"
                                :class="autoPrintEnabled ? 'bg-emerald-600' : 'bg-gray-400 dark:bg-gray-600'"
                                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                                <span :class="autoPrintEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
                            </button>
                            <span x-text="autoPrintEnabled ? 'ON' : 'OFF'" :class="autoPrintEnabled ? 'text-emerald-700 dark:text-emerald-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
                            <span x-show="autoPrintLoading" class="text-[10px] text-emerald-500 animate-pulse">…</span>
                        </div>
                    </div>

                    @if($features->kot ?? false)
                    <div class="flex items-center justify-between gap-2" title="{{ __('pos.ti_auto_kot_hint') }}">
                        <span class="text-[10px] uppercase tracking-wider font-extrabold text-orange-700 dark:text-orange-300">{{ __('pos.auto_kot_label') }}</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                @click="autoKotLoading = true; fetch('{{ route('pos.api.toggle-auto-kot') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { if (d.success) { autoKotEnabled = !!d.enabled; window.tnNotify && window.tnNotify(window.TXT.auto_kot, autoKotEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); } else { alert(d.message || window.TXT.toggle_failed); } autoKotLoading = false; }).catch(() => { autoKotLoading = false; alert(window.TXT.toggle_failed); })"
                                :disabled="autoKotLoading"
                                :class="autoKotEnabled ? 'bg-orange-600' : 'bg-gray-400 dark:bg-gray-600'"
                                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                                <span :class="autoKotEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
                            </button>
                            <span x-text="autoKotEnabled ? 'ON' : 'OFF'" :class="autoKotEnabled ? 'text-orange-700 dark:text-orange-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
                            <span x-show="autoKotLoading" class="text-[10px] text-orange-500 animate-pulse">…</span>
                        </div>
                    </div>
                    @endif

                    @if(($features->kitchen ?? false) || ($features->kot ?? false) || ($features->tables ?? false))
                    {{-- Order Sound (owner request, 1 Aug 2026): chime when a NEW waiter
                         order lands. DEVICE-level pref (localStorage) — sound is a
                         per-counter choice, not a company setting. Default ON. --}}
                    <div class="flex items-center justify-between gap-2" title="{{ __('pos.ti_order_sound_hint') }}">
                        <span class="text-[10px] uppercase tracking-wider font-extrabold text-teal-700 dark:text-teal-300">{{ __('pos.order_sound_label') }}</span>
                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                @click="orderSound = !orderSound; try { localStorage.setItem('pos_order_sound', orderSound ? '1' : '0'); } catch(e) {} if (orderSound) playOrderChime(); window.tnNotify && window.tnNotify(window.TXT.order_sound_label, orderSound ? window.TXT.enabled_word : window.TXT.disabled_word);"
                                :class="orderSound ? 'bg-teal-600' : 'bg-gray-400 dark:bg-gray-600'"
                                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                                <span :class="orderSound ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
                            </button>
                            <span x-text="orderSound ? 'ON' : 'OFF'" :class="orderSound ? 'text-teal-700 dark:text-teal-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
                        </div>
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </template>

    {{-- PRA Reporting + Auto-Print toggles strip — COMPACT-LAYOUT FALLBACK ONLY (lg:hidden)
         since the Jul 2026 redesign moved these switches into the top-nav dropdown on wide screens.
         Keeping the fallback through the tablet/Desktop-Agent range makes the controls render
         in the normal page flow rather than inside a width-starved header scroller.
         autoPrintEnabled lives on the parent restaurantPos() scope (mirrors kitchenSettings.print_on_pay)
         so toggling immediately updates the receipt-iframe URL on the very next sale, no refresh needed. --}}
    <div class="tn-toggles-strip flex lg:hidden items-center justify-end gap-4 px-3 py-1.5 bg-purple-50 dark:bg-purple-900/10 border-b border-purple-100 dark:border-purple-900/30 flex-shrink-0"
         x-data="{
            autoPrintLoading: false,
            autoKotLoading: false
         }">

        {{-- COUNTER chip — MOBILE copy (Task 1349): the desktop one lives in the
             cart-column header, which is hidden below md. --}}
        <button type="button" x-show="allTerminals.length > 0" x-cloak @click="showTerminalPicker = true"
                class="flex items-center gap-1 px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-wide mr-auto"
                :class="terminalId ? 'bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800' : 'bg-white dark:bg-gray-800 text-gray-500 dark:text-gray-400 border-dashed border-gray-300 dark:border-gray-600'">
            <svg class="w-3 h-3 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M4 7l1 12a1 1 0 001 1h12a1 1 0 001-1l1-12M4 7l1.2-2.4A1 1 0 016.1 4h11.8a1 1 0 01.9.6L20 7M9 11h6"/></svg>
            <span x-text="terminalId ? terminalName() : window.TXT.counter_pick_prompt"></span>
        </button>

        {{-- PRA Reporting — hidden entirely for Standalone-edition companies (no
             government integration): flipping it ON would queue every sale for PRA
             submission that can only fail. togglePra also rejects server-side. --}}
        @if(($company->pos_integration_mode ?? 'pra') !== 'standalone')
        @if(auth('pos')->user()?->isPosCashier() || $uBillScope !== 'both')
        {{-- Owner rule (20 Jul 2026): cashiers do NOT get the PRA toggle — the admin
             ASSIGNS each cashier Online/Offline from /pos/team. Read-only badge only;
             togglePra also rejects cashier POSTs server-side. Billing Scope (07 Aug
             2026): scope-locked managers get the same read-only badge. --}}
        @php $praAssignedOn = (bool) (auth('pos')->user()?->praReportingEnabled($company)); @endphp
        <div class="flex items-center gap-2" title="{{ __('pos.ti_pra_admin_set') }}">
            <span class="text-[10px] uppercase tracking-wider font-extrabold text-purple-700 dark:text-purple-300">{{ __('pos.pra_reporting') }}</span>
            @if($praAssignedOn)
            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 text-[10px] font-black uppercase tracking-wide">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> {{ __('pos.online') }}
            </span>
            @else
            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-gray-500 dark:text-gray-400 text-[10px] font-black uppercase tracking-wide">
                <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span> {{ __('pos.offline') }}
            </span>
            @endif
        </div>

        <div class="w-px h-4 bg-purple-200 dark:bg-purple-800/40"></div>
        @else
        <div class="flex items-center gap-2">
            <span class="text-[10px] uppercase tracking-wider font-extrabold text-purple-700 dark:text-purple-300">{{ __('pos.pra_reporting') }}</span>
            <button type="button"
                @click="praLoading = true; fetch('{{ route('pos.api.toggle-pra') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { praEnabled = !!d.enabled; praLoading = false; window.tnNotify && window.tnNotify(window.TXT.pra_reporting, praEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); }).catch(() => { praLoading = false; alert(window.TXT.toggle_failed); })"
                :disabled="praLoading"
                :class="praEnabled ? 'bg-purple-600' : 'bg-gray-400 dark:bg-gray-600'"
                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                <span :class="praEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
            </button>
            <span x-text="praEnabled ? 'ON' : 'OFF'" :class="praEnabled ? 'text-purple-700 dark:text-purple-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
            <span x-show="praLoading" class="text-[10px] text-purple-500 animate-pulse">…</span>
        </div>

        <div class="w-px h-4 bg-purple-200 dark:bg-purple-800/40"></div>
        @endif
        @endif

        {{-- Auto-Print on Sale (Phase 4) — bound to parent restaurantPos() scope --}}
        <div class="flex items-center gap-2" title="{{ __('pos.ti_auto_print_hint') }}">
            <span class="text-[10px] uppercase tracking-wider font-extrabold text-emerald-700 dark:text-emerald-300">{{ __('pos.auto_print_label') }}</span>
            <button type="button"
                @click="autoPrintLoading = true; fetch('{{ route('pos.api.toggle-auto-print') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { autoPrintEnabled = !!d.enabled; kitchenSettings.print_on_pay = autoPrintEnabled; autoPrintLoading = false; window.tnNotify && window.tnNotify(window.TXT.auto_print_receipt, autoPrintEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); }).catch(() => { autoPrintLoading = false; alert(window.TXT.toggle_failed); })"
                :disabled="autoPrintLoading"
                :class="autoPrintEnabled ? 'bg-emerald-600' : 'bg-gray-400 dark:bg-gray-600'"
                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                <span :class="autoPrintEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
            </button>
            <span x-text="autoPrintEnabled ? 'ON' : 'OFF'" :class="autoPrintEnabled ? 'text-emerald-700 dark:text-emerald-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
            <span x-show="autoPrintLoading" class="text-[10px] text-emerald-500 animate-pulse">…</span>
        </div>

        @if($features->kot ?? false)
        <div class="w-px h-4 bg-purple-200 dark:bg-purple-800/40"></div>

        {{-- Auto-KOT (Phase 5+) — when ON, the kitchen ticket print dialog also pops
             open right after a successful payment of a held/restaurant order. --}}
        <div class="flex items-center gap-2" title="{{ __('pos.ti_auto_kot_hint') }}">
            <span class="text-[10px] uppercase tracking-wider font-extrabold text-orange-700 dark:text-orange-300">{{ __('pos.auto_kot_label') }}</span>
            <button type="button"
                @click="autoKotLoading = true; fetch('{{ route('pos.api.toggle-auto-kot') }}', { method:'POST', headers:{ 'X-CSRF-TOKEN':'{{ csrf_token() }}', 'Content-Type':'application/json', 'Accept':'application/json' } }).then(r => r.json()).then(d => { if (d.success) { autoKotEnabled = !!d.enabled; window.tnNotify && window.tnNotify(window.TXT.auto_kot, autoKotEnabled ? window.TXT.enabled_word : window.TXT.disabled_word); } else { alert(d.message || window.TXT.toggle_failed); } autoKotLoading = false; }).catch(() => { autoKotLoading = false; alert(window.TXT.toggle_failed); })"
                :disabled="autoKotLoading"
                :class="autoKotEnabled ? 'bg-orange-600' : 'bg-gray-400 dark:bg-gray-600'"
                class="relative inline-flex h-5 w-10 flex-shrink-0 cursor-pointer rounded-full transition-colors duration-200 ease-in-out shadow-inner">
                <span :class="autoKotEnabled ? 'translate-x-5' : 'translate-x-0.5'" class="pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out mt-0.5"></span>
            </button>
            <span x-text="autoKotEnabled ? 'ON' : 'OFF'" :class="autoKotEnabled ? 'text-orange-700 dark:text-orange-300' : 'text-gray-500 dark:text-gray-400'" class="text-[10px] font-black w-7"></span>
            <span x-show="autoKotLoading" class="text-[10px] text-orange-500 animate-pulse">…</span>
        </div>
        @endif
    </div>

    {{-- ═══════════ GUIDED FLOW STEP INDICATOR (opt-in, default OFF) ═══════════ --}}
    {{-- Display-only coach strip. Highlights the current flowStep. Never blocks clicks. --}}
    @php
        // Order types available for THIS company — mirrors the header Dine In / Takeaway /
        // Delivery buttons (dine_in gated on tables, delivery gated on delivery, takeaway
        // always). Drives the guided Order-Type step: shown only when 2+ types exist, so
        // pure single-type retail stays byte-identical (no pointless one-option step).
        $guidedTypes = [];
        if ($features->tables) $guidedTypes[] = 'dine_in';
        $guidedTypes[] = 'takeaway';
        if ($features->delivery) $guidedTypes[] = 'delivery';
        $hasTypeStep = count($guidedTypes) > 1;
    @endphp
    {{-- Coach strip REMOVED (owner, 30 Jul 2026): payment-flow bar ki zaroorat nahi, screen bara ho.
         Guided Enter-chain behavior itself is untouched; the hasTypeStep block above still feeds the Order-Type overlay below. --}}

    {{-- ═══════════ GUIDED FLOW: ORDER-TYPE STEP (opt-in) ═══════════ --}}
    {{-- Owner-specified keyboard step BETWEEN Items and Cart. Reached by pressing Enter on an
         empty search box (cart already has items) when 2+ order types exist. Arrow keys move the
         highlight (handled in handleKey), Enter confirms + drops into cart, Esc returns to search. --}}
    @if($hasTypeStep)
    <div x-cloak x-show="guidedFlow && flowStep === 'type'" x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center p-4">
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-md p-6 border border-gray-100 dark:border-gray-800">
            <div class="text-center mb-5">
                <h3 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('pos.order_type') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">&uarr; &darr; {{ __('pos.select') }} &middot; Enter {{ __('pos.confirm') }} &middot; Esc {{ __('pos.back_word') }}</p>
            </div>
            <div class="space-y-2">
                <template x-for="(k, i) in guidedOrderTypes()" :key="k">
                    <button type="button" @click="flowTypeIndex = i; confirmGuidedType()"
                        :class="flowTypeIndex === i ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/30 ring-2 ring-emerald-500 text-emerald-800 dark:text-emerald-200' : 'border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800'"
                        class="w-full flex items-center gap-3 px-4 py-3 rounded-xl border-2 text-left font-bold transition">
                        <span :class="flowTypeIndex === i ? 'bg-emerald-600 text-white' : 'bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400'" class="w-7 h-7 flex items-center justify-center rounded-full text-sm flex-shrink-0" x-text="i + 1"></span>
                        <span x-text="guidedTypeLabel(k)"></span>
                        <span x-show="flowTypeIndex === i" class="ml-auto text-emerald-600 dark:text-emerald-400 text-xs">Enter</span>
                    </button>
                </template>
            </div>
        </div>
    </div>
    @endif

    {{-- ── BODY ROW (ZFC feedback, 25 Jul 2026): action-bar rows 1+2 moved INSIDE the
         left (products) column so the cart column spans the FULL height — the band
         above the cart used to sit empty. Mobile stacking order unchanged (bars on
         top, cart below via .tn-body-row column direction under 768px). --}}
    <div class="tn-body-row tn-sale-workspace" :class="!showProducts ? 'tn-widecart' : ''">
    <div class="tn-left-col tn-product-panel" :class="mobileView === 'menu' ? 'flex-1' : ''">

    {{-- flex-wrap: on narrow displays the action buttons wrap to a second row instead of
         being clipped off-screen (overflow-hidden root swallows anything past the edge).
         ROW 1 (owner, 24 Jul 2026): customer box WIDE + order-context widgets + utility
         buttons; category + full-width search moved to their own ROW 2 below. --}}
    <div class="tn-action-bar tn-action-row1 flex flex-wrap items-center gap-2 px-3 pt-2 pb-1.5 bg-white dark:bg-gray-900 flex-shrink-0">

        {{-- Customer box: FIRST in the action bar for ALL styles — the guided flow
             starts with the customer step, so this box must stay at the start (owner,
             23 Jul 2026: the earlier saaf move to the cart panel broke the sequence
             and put the category dropdown where customer used to be — REVERTED; do
             not relocate this box per-style again). --}}
        @include('pos.partials.sale-customer-box')


        {{-- Top "Table" button REMOVED (owner, 26 Jul 2026) — sirf frontend se.
             Picker ab Dine In pill se khulta hai (selected table pill par dikhta
             hai, waiter-order teal badge bhi wahin shift ho gaya); TABLE board
             neeche cart ke saath maujood hai. openTablePicker/selectedTable ka
             poora backend flow UNTOUCHED. --}}

        {{-- Order-type switcher (Dine In / Takeaway / Delivery): RESTAURANT-category
             companies only (owner rule, Jul 2026). A plain retail/general store has no
             order types — a lone always-on "Takeaway" pill just confuses cashiers, so
             the whole widget is hidden unless a restaurant feature (tables/KOT/kitchen)
             or Delivery is enabled. orderType silently stays 'takeaway' underneath. --}}
        @if(($features->tables ?? false) || ($features->kot ?? false) || ($features->kitchen ?? false) || ($features->delivery ?? false))
        <div data-tn-order-type-switcher class="flex items-center rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden flex-shrink-0" title="{{ __('pos.ti_choose_order_type') }}">
            @if($features->tables)
            {{-- Dine In pill (owner, 26 Jul 2026): selected table isi pill mein
                 dikhta hai ("Dine In · T-3"); dobara click = picker (table change).
                 Teal count chip = waiter orders waiting in the picker (Table-se-Bill
                 badge — top Table button ke saath yahan shift hua; INLINE chip,
                 absolute nahi — parent div overflow-hidden badge kaat deta). --}}
            <button data-video="counter-dine-in" @click="setOrderType('dine_in')" :aria-pressed="orderType === 'dine_in'" style="min-height:44px;" class="flex items-center gap-1 px-3.5 py-2 text-sm font-bold transition-all focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-black dark:focus-visible:outline-white" :class="orderType === 'dine_in' ? 'bg-purple-600 text-white' : 'bg-gray-50 dark:bg-gray-800 text-gray-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700'">
                <span x-text="selectedTable ? window.TXT.dine_in_t_prefix + selectedTable.table_number : window.TXT.dine_in"></span>
                <span x-show="incomingOrders.length > 0" x-cloak class="min-w-[16px] h-[16px] px-1 bg-teal-600 text-white text-[9px] rounded-full inline-flex items-center justify-center font-bold animate-pulse" x-text="incomingOrders.length"></span>
            </button>
            @endif
            <button @click="setOrderType('takeaway')" :aria-pressed="orderType === 'takeaway'" style="min-height:44px;" class="px-3.5 py-2 text-sm font-bold transition-all focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-black dark:focus-visible:outline-white border-x border-gray-200 dark:border-gray-700" :class="orderType === 'takeaway' ? 'bg-purple-600 text-white' : 'bg-gray-50 dark:bg-gray-800 text-gray-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700'">{{ __('pos.takeaway') }}</button>
            @if($features->delivery)
            <button @click="setOrderType('delivery')" :aria-pressed="orderType === 'delivery'" style="min-height:44px;" class="px-3.5 py-2 text-sm font-bold transition-all focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-black dark:focus-visible:outline-white" :class="orderType === 'delivery' ? 'bg-purple-600 text-white' : 'bg-gray-50 dark:bg-gray-800 text-gray-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700'">{{ __('pos.delivery') }}</button>
            @endif
        </div>

        {{-- Item #3 (owner, Jul 2026): delivery charges input MOVED to the cart panel's
             Delivery section (customer feedback, 25 Jul 2026) — see "Delivery Charges"
             strip under the Current Order header. Mechanism unchanged: TAX-EXEMPT manual
             cart line via setDeliveryCharge(). --}}
        @endif

        <div class="w-px h-6 bg-gray-200 dark:bg-gray-700 hidden sm:block flex-shrink-0"></div>

        @if($isSaaf)
        {{-- SAAF: "Mazeed" toggle — reveals the secondary toolbar buttons (hidden by
             pos-saaf.css via [data-saaf-secondary]) without removing them from the DOM,
             so ALL features + F-key shortcuts keep working exactly as on the Full look. --}}
        <button type="button" onclick="document.body.classList.toggle('saaf-show-all')" class="saaf-more-btn flex items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold border border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition flex-shrink-0" title="{{ __('pos.ti_more_options') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.75a.75.75 0 110-1.5.75.75 0 010 1.5zM12 12.75a.75.75 0 110-1.5.75.75 0 010 1.5zM12 18.75a.75.75 0 110-1.5.75.75 0 010 1.5z"/></svg>
            <span>{{ __('pos.more_btn') }}</span>
        </button>
        @endif
        <button @if($isSaaf) data-saaf-secondary="1" @endif @click="priorityOrder = !priorityOrder" class="hidden sm:flex items-center gap-1 px-2.5 py-2 rounded-xl text-xs font-semibold border transition" :class="priorityOrder ? 'bg-red-50 dark:bg-red-900/20 border-red-300 text-red-600' : 'border-gray-200 dark:border-gray-700 text-gray-500 hover:bg-gray-50'">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
            <span>{{ __('pos.rush_title') }}</span>
        </button>

        {{-- Screen Fit control (Jul 2026): cashier picks Auto or a fixed % for THIS display; saved per device.
             Visible on ALL sizes including mobile (owner request Jul 2026) — icon-only below lg. --}}
        <div @if($isSaaf) data-saaf-secondary="1" @endif class="relative block flex-shrink-0" @click.away="showFitMenu = false">
            <button @click="showFitMenu = !showFitMenu" class="flex items-center gap-1 px-2 py-2 rounded-xl text-xs font-bold text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 hover:bg-purple-50 hover:text-purple-600 hover:border-purple-300 transition" title="{{ __('pos.ti_screen_fit') }}">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V5a1 1 0 011-1h3m8 0h3a1 1 0 011 1v3m0 8v3a1 1 0 01-1 1h-3m-8 0H5a1 1 0 01-1-1v-3"/></svg>
                <span class="hidden lg:inline" x-text="fitLabel()"></span>
            </button>
            <div x-show="showFitMenu" x-cloak x-transition class="absolute right-0 top-full mt-1 w-48 bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-xl shadow-2xl z-50 overflow-hidden">
                <p class="px-3 pt-2 pb-1 text-[9px] font-bold uppercase tracking-wider text-gray-400">{{ __('pos.screen_fit') }}</p>
                <button @click="setFit('auto')" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 'auto' ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>{{ __('pos.fit_auto_recommended') }}</span><span x-show="screenFit === 'auto'" class="text-purple-600 dark:text-purple-400">✓</span></button>
                <button @click="setFit(0.8)" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 0.8 ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>{{ __('pos.fit_80_compact') }}</span><span x-show="screenFit === 0.8" class="text-purple-600 dark:text-purple-400">✓</span></button>
                <button @click="setFit(0.9)" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 0.9 ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>90%</span><span x-show="screenFit === 0.9" class="text-purple-600 dark:text-purple-400">✓</span></button>
                <button @click="setFit(1)" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 1 ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>{{ __('pos.fit_100_standard') }}</span><span x-show="screenFit === 1" class="text-purple-600 dark:text-purple-400">✓</span></button>
                <button @click="setFit(1.1)" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 1.1 ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>110%</span><span x-show="screenFit === 1.1" class="text-purple-600 dark:text-purple-400">✓</span></button>
                <button @click="setFit(1.25)" class="w-full flex items-center justify-between px-3 py-2 text-left text-xs font-semibold hover:bg-purple-50 dark:hover:bg-purple-900/20 transition" :class="screenFit === 1.25 ? 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-gray-200'"><span>{{ __('pos.fit_125_large') }}</span><span x-show="screenFit === 1.25" class="text-purple-600 dark:text-purple-400">✓</span></button>
            </div>
        </div>

        <button @if($isSaaf) data-saaf-secondary="1" @endif @click="showShortcuts = true" class="hidden sm:flex items-center gap-1 px-2 py-2 rounded-xl text-xs font-bold text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 hover:bg-purple-50 hover:text-purple-600 hover:border-purple-300 transition flex-shrink-0" title="{{ __('pos.ti_keyboard_shortcuts_f1') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3C6.5 3 2 6.58 2 11c0 2.24 1.12 4.27 2.94 5.72L4 21l4.28-2.55c1.15.35 2.4.55 3.72.55 5.5 0 10-3.58 10-8s-4.5-8-10-8z"/></svg>
            <span class="hidden lg:inline">{{ __('pos.keys') }}</span>
            <span class="text-[8px] font-mono bg-gray-200 dark:bg-gray-700 px-1 rounded hidden sm:inline">F1</span>
        </button>

        {{-- Quick Type — OPT-IN (Customize POS toggle); hidden server-side when OFF. --}}
        @if($company->pos_quick_type_enabled ?? false)
        <button @if($isSaaf) data-saaf-secondary="1" @endif @click="openQuickType()" class="flex items-center gap-1 px-2 py-2 rounded-xl text-xs font-bold text-sky-700 dark:text-sky-400 bg-sky-50 dark:bg-sky-900/20 border border-sky-200 dark:border-sky-800 hover:bg-sky-100 hover:border-sky-300 transition flex-shrink-0" title="{{ \App\Support\PosVocabulary::t('ti_quick_type_f7') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
            <span class="hidden lg:inline">{{ __('pos.quick_type') }}</span>
            <span class="text-[8px] font-mono bg-sky-200 dark:bg-sky-800/50 px-1 rounded hidden sm:inline">F7</span>
        </button>
        @endif

        {{-- Manual Item — only when inventory mode is OFF (Simple Mode).
             Lets the cashier bill an ad-hoc item that isn't in the product list.
             Optional checkbox in the modal also persists it to /pos/products. --}}
        <template x-if="!isInventoryEnabled()">
            <button @click="openManualItem()" class="flex items-center gap-1 px-2 py-2 rounded-xl text-xs font-bold text-emerald-700 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800 hover:bg-emerald-100 hover:border-emerald-300 transition flex-shrink-0" title="{{ __('pos.ti_add_manual_item') }}">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                <span class="hidden lg:inline">{{ __('pos.manual') }}</span>
            </button>
        </template>

        {{-- New Sale — MOBILE ONLY since Jul 2026 redesign (desktop copy teleported into the top-nav) --}}
        <button @click="newSale()" data-nav-new-sale="action" class="flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-green-700 dark:text-green-400 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 hover:bg-green-100 transition">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
            <span class="hidden sm:inline">{{ __('pos.new_word') }}</span>
        </button>

    </div>

    {{-- ── ACTION BAR ROW 2 (owner, 24 Jul 2026): category + a FULL-WIDTH product search
         get their own row so the search box is big and readable on every screen; the
         customer box sits alone (wide) on row 1. Bill-action buttons stay next to search. --}}
    <div class="tn-action-bar tn-action-row2 flex flex-wrap items-center gap-2 px-3 pt-1.5 pb-2 bg-white dark:bg-gray-900 border-b border-gray-200 dark:border-gray-800 flex-shrink-0 shadow-sm">

        {{-- CATEGORY DROPDOWN (optional filter) — same activeCategory as the grid pills, so the two
             stay in sync. Default "All Categories" = old behavior, byte-identical. Unlike the pills
             it is ALWAYS visible (even when the grid is hidden). NOTE (22 Jul 2026): category scopes
             the browsable GRID only — search is always GLOBAL (whole catalog), per customer request.
             Hidden automatically when the company has no categories/services/deals to pick. --}}
        @if(\App\Services\PosPromotions::enabled($company))
        <button type="button" @click="refreshOffers()" :disabled="refreshingOffers || submitting" class="px-3 py-2 text-xs rounded-lg border border-purple-300 text-purple-700 dark:text-purple-300">{{ __('pos_promotions.refresh') }}</button>
        @endif
        <div class="relative flex-shrink-0" x-show="catOptions().length > 0 || allServices.length > 0 || allDeals.length > 0" x-cloak>
            <select x-model="activeCategory" title="{{ __('pos.ti_category_pra') }}"
                    class="appearance-none pl-3 pr-8 py-2.5 rounded-xl text-xs font-bold border-2 cursor-pointer max-w-[150px] shadow-sm transition focus:ring-2 focus:ring-purple-500 focus:border-purple-400"
                    :class="activeCategory !== 'all' ? 'border-purple-400 bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-300'">
                <option value="all">{{ __('pos.all_categories') }}</option>
                <template x-for="c in catOptions()" :key="c"><option :value="c" x-text="c"></option></template>
                <template x-if="allServices.length > 0"><option value="services">{{ __('pos.services') }}</option></template>
                <template x-if="allDeals.length > 0"><option value="deals">{{ __('pos.deals_label') }}</option></template>
            </select>
            <svg class="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
        </div>

        <div class="flex-1 relative" style="min-width:170px; max-width:640px;">
            <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            <input type="search" x-ref="searchInput" x-model="searchQuery" @input="onSearchInput()" @keydown.arrow-down.prevent="moveHighlight(1)" @keydown.arrow-up.prevent="moveHighlight(-1)" @keydown.enter.prevent.stop="addHighlightedItem($event)" @keydown.tab="if(flowStep === 'type'){ $event.preventDefault(); } else if(!searchQuery && cart.length > 0){ $event.preventDefault(); enterCartMode('last'); }" @focus="if(searchQuery) showSearchDropdown = true" @click.away="showSearchDropdown = false" placeholder="{{ $isSaaf ? __('pos.search_or_scan_hint') : __('pos.ph_search_products') }}" class="search-glow w-full pl-10 pr-10 py-2.5 rounded-xl text-sm border-2 border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-purple-500 focus:border-purple-400 transition shadow-sm" autocomplete="one-time-code" name="pos_product_search_nofill" data-lpignore="true" data-form-type="other" role="combobox">
            <kbd x-show="!searchQuery" class="absolute right-3 top-1/2 -translate-y-1/2 text-[9px] text-gray-400 bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5 rounded border border-gray-200 dark:border-gray-600 font-mono">Ctrl+S</kbd>
            <button x-show="searchQuery" @click="searchQuery = ''; showSearchDropdown = false; filterProducts(); $refs.searchInput.focus()" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
            {{-- Smart Product Creation — empty-state.
                 SIMPLE MODE (inventory OFF): inline "+ Create '<name>' (Enter)" creates product on the fly.
                 INVENTORY MODE (inventory ON): "Open Products" button — never auto-creates. --}}
            <div x-show="searchQuery.trim().length > 0 && searchSuggestions.length === 0 && !quickCreating" x-transition
                 class="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl shadow-2xl z-50 overflow-hidden">
                <template x-if="!isInventoryEnabled()">
                    <button type="button" @click="quickCreateProduct()"
                        class="w-full flex items-center gap-3 px-3 py-3 text-left hover:bg-purple-50 dark:hover:bg-purple-900/20 transition group">
                        <div class="w-8 h-8 rounded-lg flex items-center justify-center bg-gradient-to-br from-purple-500 to-purple-700 text-white flex-shrink-0 shadow">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-bold text-gray-900 dark:text-white">{{ __('pos.create_q_prefix') }}<span x-text="searchQuery"></span>"</p>
                            <p class="text-[10px] text-gray-400">{{ __('pos.adds_instantly_set_price') }}</p>
                        </div>
                        <span class="text-[9px] font-mono bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300 px-1.5 py-0.5 rounded border border-purple-200 dark:border-purple-800">⏎</span>
                    </button>
                </template>
                <template x-if="isInventoryEnabled()">
                    <div class="px-3 py-3">
                        <p class="text-sm font-semibold text-gray-700 dark:text-gray-200">{{ __('pos.product_not_found') }}</p>
                        <p class="text-[10px] text-gray-400 mb-2">{{ __('pos.inventory_mode_products_hint') }}</p>
                        <a href="{{ route('pos.products') }}" class="inline-flex items-center gap-1.5 text-[11px] font-bold text-purple-600 dark:text-purple-400 hover:text-purple-800 dark:hover:text-purple-300">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                            {{ __('pos.open_products') }}
                        </a>
                    </div>
                </template>
            </div>
            <div x-show="quickCreating" x-transition class="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-800 border border-purple-200 rounded-xl shadow-2xl z-50 px-3 py-3">
                <p class="text-xs text-gray-500 flex items-center gap-2">
                    <svg class="w-4 h-4 animate-spin text-purple-600" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                    {{ __('pos.creating_q_prefix') }}<span x-text="searchQuery" class="font-semibold"></span>"…
                </p>
            </div>
            {{-- Compact search dropdown GLOBAL (customer feedback, 23 Jul 2026 — was Saaf-only):
                 one line per product (no category sub-label), tighter rows, taller list so more
                 results fit without scrolling. Stock dots stay (inline after the name). --}}
            <div x-show="showSearchDropdown && searchSuggestions.length > 0" x-transition class="absolute top-full left-0 right-0 mt-1 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl shadow-2xl z-50 overflow-y-auto" style="max-height:min(60vh,480px);" x-ref="searchDropdown">
                <template x-for="(s, i) in searchSuggestions.slice(0, searchDisplayCount)" :key="s.id + s.type">
                    <button data-search-result @click="quickAddItem(s)" @mouseenter="highlightIndex = i"
                        :data-hl="i === highlightIndex ? 'true' : 'false'"
                        class="w-full flex items-center gap-3 px-3 py-1.5 text-left"
                        :style="i === highlightIndex ? 'background:#7c3aed !important; border-radius:10px; margin:2px 4px; width:calc(100% - 8px); box-shadow:0 4px 12px rgba(124,58,237,0.4);' : 'margin:2px 4px; width:calc(100% - 8px);'">
                        <template x-if="s.image">
                            <img :src="s.image" class="w-7 h-7 rounded-lg object-cover flex-shrink-0" :style="i === highlightIndex ? 'outline:2px solid white; outline-offset:1px;' : ''">
                        </template>

                        <template x-if="!s.image">
                            <div class="w-7 h-7 rounded-lg flex items-center justify-center flex-shrink-0 bg-purple-100 dark:bg-purple-900/50 text-purple-600 dark:text-purple-300" :style="i === highlightIndex ? 'background:white; color:#7c3aed;' : ''">
                                <span class="text-xs font-bold" x-text="s.name.charAt(0)"></span>
                            </div>
                        </template>
                        <div class="min-w-0 flex flex-1 items-center gap-1.5">
                            <span data-search-result-name class="min-w-0 text-sm font-bold leading-snug text-gray-800 dark:text-gray-100" :style="i === highlightIndex ? 'color:white;' : ''" x-text="s.name"></span>
                            @if($company->inventory_enabled)
                            <template x-if="s.stockStatus && s.stockStatus !== 'available'"><span class="stock-dot flex-shrink-0" :class="'stock-' + s.stockStatus"></span></template>
                            @endif
                        </div>
                        <span data-search-result-price class="ml-auto text-right whitespace-nowrap text-sm font-extrabold flex-shrink-0 text-purple-600 dark:text-purple-300" :style="i === highlightIndex ? 'color:white;' : ''" x-text="'Rs. ' + Number(s.price).toLocaleString()"></span>
                    </button>
                </template>
                <button type="button" x-show="searchSuggestions.length > searchDisplayCount" @click.stop="searchDisplayCount += 60; $refs.searchInput?.focus()" class="w-full px-4 py-3 text-sm font-semibold text-purple-700 dark:text-purple-300 hover:bg-purple-50 dark:hover:bg-gray-700">
                    {{ __('pos.load_more_prefix') }}<span x-text="searchSuggestions.length - searchDisplayCount"></span>)
                </button>
            </div>
        </div>

        {{-- ── PROVISIONAL BILLS (Local) — header shortcut. Same pattern as Held. ── --}}
        {{-- 🟢/🟡/🔴 Auto-Sync status pill — live network + pending-bill indicator. --}}
        {{-- Offline-first (Jul 2026): badge now ALSO counts device-queued offline bills; click = sync now. --}}
        <button type="button" x-cloak @click="openOfflineQueue()" class="flex md:hidden items-center gap-1.5 px-2.5 py-1.5 rounded-xl text-[11px] font-bold border transition"
             :class="syncStatus === 'online' ? 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800' : (syncStatus === 'syncing' ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800' : 'bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300 border-red-200 dark:border-red-800')"
             :title="offlineNeedsLogin ? window.TXT.ti_session_expired_sync : (syncStatus === 'online' ? (window.TXT.ti_auto_sync_online + ((failedBills.length + offlineQueueCount) ? ' · ' + (failedBills.length + offlineQueueCount) + window.TXT.ti_pending_click_sync : '')) : (syncStatus === 'syncing' ? window.TXT.ti_syncing_pending : window.TXT.ti_offline_auto_sync))">
            <span class="w-2 h-2 rounded-full"
                  :class="syncStatus === 'online' ? 'bg-emerald-500' : (syncStatus === 'syncing' ? 'bg-amber-500 animate-pulse' : 'bg-red-500 animate-pulse')"></span>
            <span x-text="syncStatus === 'online' ? window.TXT.online : (syncStatus === 'syncing' ? window.TXT.syncing_word : window.TXT.offline)"></span>
            <span x-show="(failedBills.length + offlineQueueCount) > 0" class="ml-0.5 px-1.5 rounded-full text-[9px] font-black"
                  :class="syncStatus === 'online' ? 'bg-emerald-600 text-white' : 'bg-red-600 text-white'"
                  x-text="failedBills.length + offlineQueueCount"></span>
        </button>
        {{-- PRA/LOCAL billing-MODE badge (Task 1164) — mobile copy of the nav badge.
             Same praEnabled binding; distinct from Auto-Sync (network) pill above. --}}
        @if(($company->pos_integration_mode ?? 'pra') !== 'standalone')
        <span x-cloak class="flex md:hidden items-center gap-1 px-2.5 py-1.5 rounded-xl text-[10px] font-black uppercase tracking-wide border select-none"
              :class="praEnabled ? 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800' : 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800'"
              :title="praEnabled ? window.TXT.ti_pra_mode_on : window.TXT.ti_pra_mode_local">
            <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.031 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
            <span x-text="praEnabled ? window.TXT.pra_mode_on : window.TXT.pra_mode_local"></span>
        </span>
        @endif
        {{-- Click → modal with Edit / Delete / Make Final actions inline. F10 shortcut. --}}
        @if($uBillScope !== 'pra')
        <button @click="openLocalBills()" class="relative flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-purple-700 dark:text-purple-400 bg-purple-50 dark:bg-purple-900/20 border border-purple-200 dark:border-purple-800 hover:bg-purple-100 transition" title="Provisional bills (local — not submitted to PRA). Press F10.">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
            <span class="tn-key-chip text-[10px] bg-purple-400/30 px-1 rounded">F10</span>
            <span class="hidden sm:inline">{{ __('pos.local_word') }}</span>
            <span x-show="localBills.length > 0" class="absolute -top-1 -right-1 min-w-[20px] h-5 px-1 bg-purple-600 text-white text-[10px] rounded-full flex items-center justify-center font-bold" x-text="localBills.length"></span>
        </button>
        @endif

        {{-- Pending Deliveries (Task 114) — mobile copy of the nav badge --}}
        <button data-tn-delivery-action="pending" x-show="deliveryBefore || pendingDeliveryBills().length > 0 || staleDeliveryBills().length > 0" x-cloak @click="openPendingDeliveries()" class="relative flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 transition" title="{{ __('pos.pending_deliveries_hint') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
            <span>{{ __('pos.pending_deliveries') }}</span>
            <span x-show="pendingDeliveryBills().length > 0" class="absolute -top-1 -right-1 min-w-[20px] h-5 px-1 bg-amber-600 text-white text-[10px] rounded-full flex items-center justify-center font-bold" x-text="pendingDeliveryBills().length + (deliveryBefore ? ' +' : '')"></span>
        </button>

        {{-- Waiter box RETIRED (Table-se-Bill, Jul 2026): waiter orders now live inside
             the Select-Table picker (purple "Order Tayyar" tables + counter orders).
             The drawer + F6 stay as a hidden fallback (KOT reprint lives there). --}}

        {{-- ── FAILED BILLS — header shortcut. F11. Red theme = needs attention. ── --}}
        {{-- Click → modal with Retry / Edit / Delete actions inline. --}}
        <button @click="openFailedBills()" class="relative flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-red-700 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 hover:bg-red-100 transition" title="{{ __('pos.ti_failed_pra_f11') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span class="tn-key-chip text-[10px] bg-red-400/30 px-1 rounded">F11</span>
            <span class="hidden sm:inline">{{ __('pos.failed_word_html') }}</span>
            <span x-show="failedBills.length > 0" class="absolute -top-1 -right-1 min-w-[20px] h-5 px-1 bg-red-600 text-white text-[10px] rounded-full flex items-center justify-center font-bold animate-pulse" x-text="failedBills.length"></span>
        </button>

        {{-- Delivery Board (Task 431) — mobile copy of the nav-strip button --}}
        @if($showDeliveriesBoardBtn)
        <button data-tn-delivery-action="board" type="button" onclick="tnOpenDeliveryBoard()" class="tn-deliveries-button flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold transition" title="{{ __('pos.deliveries_board') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
            <span>{{ __('pos.deliveries_board') }}</span>
        </button>
        @endif

        {{-- ── REPRINT — header shortcut. Alt+R. Today's bills, click = instant print. ── --}}
        {{-- Read-only: cashier + admin both allowed. Teal family (no-blue rule).       --}}
        <button @click="openReprint()" class="relative flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-teal-700 dark:text-teal-400 bg-teal-50 dark:bg-teal-900/20 border border-teal-200 dark:border-teal-800 hover:bg-teal-100 transition" title="{{ __('pos.ti_reprint_today') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
            <span class="tn-key-chip text-[10px] bg-teal-400/30 px-1 rounded">Alt+R</span>
            <span class="hidden sm:inline">{{ __('pos.reprint') }}</span>
        </button>

        {{-- Quick Return (Task 681) — mobile copy of the nav-strip button --}}
        @if($canQuickReturn)
        <button @click="openQuickReturn()" class="flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-rose-700 dark:text-rose-400 bg-rose-50 dark:bg-rose-900/20 border border-rose-200 dark:border-rose-800 hover:bg-rose-100 transition" title="{{ __('pos.quick_return_hint') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 15v-1a4 4 0 00-4-4H8m0 0l3 3m-3-3l3-3m9 14V5a2 2 0 00-2-2H6a2 2 0 00-2 2v16l4-2 4 2 4-2 4 2z"/></svg>
            <span class="hidden sm:inline">{{ __('pos.quick_return') }}</span>
        </button>
        @endif

        {{-- Held pill — table companies: TABLE board hi single surface hai (F3 retired) --}}
        @unless($features->tables ?? false)
        <button @click="activeHeldIndex = 0; showHeldOrders = !showHeldOrders" class="relative flex md:hidden items-center gap-1 px-3 py-2 rounded-xl text-xs font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 transition" title="{{ __('pos.ti_held_orders') }}">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span class="hidden sm:inline">{{ __('pos.held') }}</span>
            <span x-show="heldOrders.length > 0" class="absolute -top-1 -right-1 w-5 h-5 bg-red-500 text-white text-[10px] rounded-full flex items-center justify-center font-bold" x-text="heldOrders.length"></span>
        </button>
        @endunless

        {{-- Hold / Send-to-Kitchen / Pay group REMOVED from the action bar (Jul 2026 redesign):
             Hold + Pay already live in the cart footer; Send to Kitchen moved there too
             (next to Provisional + PAY) so ALL bill actions sit in ONE place. --}}
    </div>

    {{-- Old full-width flex-row opener removed (25 Jul 2026): .tn-body-row above is the
         row container now; this inner div is the PRODUCTS area (grid) only. --}}
        <div class="flex-1 flex flex-col overflow-hidden" :class="mobileView === 'menu' ? 'flex' : 'hidden md:flex'">

            {{-- Category pills strip REMOVED globally (customer feedback, 23 Jul 2026 — was
                 Saaf-only declutter): the row ate vertical space; category filtering lives in
                 the always-visible dropdown next to search (same activeCategory). The strip
                 now renders for ALL companies (25 Jul 2026 — hosts the per-user grid edit
                 chip); the master Products toggle stays inventory-OFF only. Do NOT re-add
                 the pills. --}}
            <div class="tn-cat-strip flex items-center gap-2 px-3 py-2 bg-white dark:bg-gray-900 border-b border-gray-100 dark:border-gray-800 flex-shrink-0">
                <div class="flex items-center gap-2 overflow-x-auto hide-scrollbar flex-1 min-w-0">
                    <template x-if="!gridEditMode">
                        <div class="flex items-center gap-2 min-w-0">
                            <span x-show="showProducts" class="text-[11px] text-gray-400 dark:text-gray-500 px-1 whitespace-nowrap" x-text="window.TXT.items_colon + (allProducts.filter(p => isItemVisible(p)).length + allServices.filter(s => isItemVisible(s)).length + allDeals.filter(d => isItemVisible(d)).length)"></span>
                            <span x-show="!showProducts" class="text-[11px] text-gray-400 dark:text-gray-500 italic px-1 whitespace-nowrap">{{ __('pos.grid_hidden_hint') }}</span>
                        </div>
                    </template>
                    {{-- Edit-mode banner (Roman Urdu — customer-facing) --}}
                    <template x-if="gridEditMode">
                        <span class="text-[11px] font-semibold text-purple-700 dark:text-purple-300 px-1 whitespace-nowrap">{{ __('pos.tap_item_hide_show') }}</span>
                    </template>
                </div>
                {{-- "Sab Wapas Dikhao" — resets ALL of this user's grid prefs (edit mode only) --}}
                <button type="button" x-show="gridEditMode && hiddenPrefCount > 0" x-cloak @click="resetGridPrefs()" :disabled="gridPrefBusy"
                        class="flex-shrink-0 px-2.5 py-1.5 rounded-full text-[11px] font-bold border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 transition disabled:opacity-50">
                    {{ __('pos.show_all_again') }}
                </button>
                {{-- PER-USER grid edit chip (owner, 25 Jul 2026): ALL roles — each user
                     hides/shows items on their OWN grid only. Search never affected. --}}
                <button type="button" @click="gridEditMode = !gridEditMode; filterProducts(); if (!gridEditMode) syncAutoWidecart()"
                        class="flex-shrink-0 flex items-center gap-1.5 px-2.5 py-1.5 rounded-full text-[11px] font-bold border transition"
                        :class="gridEditMode ? 'bg-purple-600 border-purple-600 text-white' : 'bg-gray-50 dark:bg-gray-800 border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300'"
                        :title="gridEditMode ? window.TXT.ti_grid_edit_done : window.TXT.ti_grid_edit_start">
                    <svg x-show="!gridEditMode" class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                    <svg x-show="gridEditMode" x-cloak class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <span x-text="gridEditMode ? window.TXT.done_word : window.TXT.grid_arrange" class="whitespace-nowrap"></span>
                </button>
                {{-- MASTER products toggle — ab inventory mode mein BHI (owner, 30 Jul 2026):
                     Products OFF sirf grid chhupata hai, search se catalog items add hote rehte
                     hain, is liye billing brick nahi hoti. Wide-cart split isi par chalta hai. --}}
                <button type="button" @click="toggleShowProducts()" role="switch" :aria-checked="showProducts ? 'true' : 'false'"
                        class="flex-shrink-0 flex items-center gap-1.5 px-2.5 py-1.5 rounded-full text-[11px] font-bold border transition"
                        :class="showProducts ? 'bg-emerald-50 dark:bg-emerald-900/20 border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300' : 'bg-gray-100 dark:bg-gray-800 border-gray-200 dark:border-gray-700 text-gray-500 dark:text-gray-400'"
                        :title="showProducts ? window.TXT.ti_show_products_on : window.TXT.ti_show_products_off">
                    <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                    <span x-text="showProducts ? window.TXT.products_word : window.TXT.products_off" class="whitespace-nowrap"></span>
                    <span class="relative inline-flex h-4 w-7 items-center rounded-full transition flex-shrink-0" :class="showProducts ? 'bg-emerald-600' : 'bg-gray-400 dark:bg-gray-600'">
                        <span class="inline-block h-3 w-3 transform rounded-full bg-white transition" :class="showProducts ? 'translate-x-3.5' : 'translate-x-0.5'"></span>
                    </span>
                </button>
                
            </div>

            <div x-ref="gridContainer" tabindex="0" @keydown.arrow-right.prevent="moveGridFocus(1)" @keydown.arrow-left.prevent="moveGridFocus(-1)" @keydown.arrow-down.prevent="moveGridFocus(gridCols)" @keydown.arrow-up.prevent="moveGridFocus(-gridCols)" @keydown.enter.prevent="addGridFocusedItem()" class="tn-product-grid flex-1 overflow-y-auto p-3 outline-none">

                <template x-if="loading">
                    <div class="tn-product-grid-list grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                        <template x-for="i in 12"><div class="rounded-xl overflow-hidden flex items-center gap-2 px-2.5 py-2.5 bg-white dark:bg-gray-900 border border-gray-100 dark:border-gray-800"><div class="skeleton w-8 h-8 rounded-lg flex-shrink-0"></div><div class="flex-1 space-y-1.5"><div class="skeleton h-3 rounded w-3/4"></div><div class="skeleton h-2.5 rounded w-1/3"></div></div></div></template>
                    </div>
                </template>

                {{-- ═══ COMPACT PRODUCT LIST (Jul 2026 redesign, owner-approved mockup) ═══
                     Big image cards replaced by dense 2-column text rows: tiny thumb (only when a
                     real image exists), name + badges, price, cart-qty badge, + button. Same
                     handleProductClick / gridFocus / stock-out semantics — calcGridCols reads the
                     rendered grid so arrow-key navigation adapts automatically. Class names
                     .prod-card / .price-badge / .cart-qty-badge / .quick-add / .stock-out kept
                     (CSS + tests rely on them). --}}
                <template x-if="!loading">
                    <div class="tn-product-grid-list grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                        <template x-for="(item, idx) in displayItems" :key="item.id + '-' + item.type">
                            {{-- GRID EDIT MODE (per-user, 25 Jul 2026): tile click toggles THIS user's
                                 visibility pref instead of adding to cart; hidden tiles render dimmed. --}}
                            <div :id="'grid-item-' + idx" class="tn-product-card prod-card flex items-center gap-2.5 px-2.5 py-2 bg-white dark:bg-gray-900 rounded-xl border border-gray-100 dark:border-gray-800 shadow-sm fade-in cursor-pointer hover:border-purple-300 dark:hover:border-purple-700 transition" :class="[gridFocusMode && gridFocusIndex === idx ? 'ring-2 ring-purple-500' : '', gridEditMode ? '' : (item.stockStatus === 'out' && blockOutOfStock ? 'stock-out' : (item.stockStatus === 'out' && !blockOutOfStock ? 'stock-out allow-add' : '')), gridEditMode && !isItemVisible(item) ? 'opacity-40' : '']" @click="gridEditMode ? toggleItemVisibility(item) : handleProductClick(item)">
                                <template x-if="item.image">
                                    <img :src="item.image" :alt="item.name" class="tn-product-media w-9 h-9 rounded-lg object-cover flex-shrink-0" loading="lazy" onerror="this.style.display='none';">
                                </template>
                                <template x-if="!item.image">
                                    <div class="tn-product-fallback" aria-hidden="true" x-text="(item.name || '').slice(0, 1)"></div>
                                </template>
                                <div class="tn-product-meta flex-1 min-w-0">
                                    <div class="flex items-center gap-1.5 min-w-0">
                                        <p class="text-sm font-bold text-gray-900 dark:text-white truncate leading-tight" x-text="item.name"></p>
                                        @if($company->inventory_enabled)
                                        <template x-if="item.stockStatus === 'low'"><span class="stock-dot stock-low flex-shrink-0" title="{{ __('pos.ti_low_stock') }}"></span></template>
                                        <template x-if="item.stockStatus === 'out'"><span class="px-1.5 py-0.5 bg-red-500/90 text-white text-[8px] font-bold rounded-md flex-shrink-0">OUT</span></template>
                                        <template x-if="item.hasRecipe"><span class="text-[10px] flex-shrink-0" title="Recipe">&#x1F373;</span></template>
                                        @endif
                                        <template x-if="item.is_tax_exempt && !item.is_third_schedule"><span class="px-1.5 py-0.5 bg-green-500/90 text-white text-[8px] font-bold rounded-md flex-shrink-0">{{ __('pos.no_tax_t') }}</span></template>
                                        <template x-if="item.is_third_schedule"><span class="px-1.5 py-0.5 bg-blue-500/90 text-white text-[8px] font-bold rounded-md flex-shrink-0">3rd Sch</span></template>
                                         <template x-if="item.type === 'deal' && item.deal_type === 'special'"><span class="px-1.5 py-0.5 bg-amber-500/90 text-white text-[8px] font-bold rounded-md flex-shrink-0">{{ __('pos.special_deal') }}</span></template>
                                         <template x-if="item.type === 'deal' && item.deal_type !== 'special'"><span class="px-1.5 py-0.5 bg-sky-500/90 text-white text-[8px] font-bold rounded-md flex-shrink-0">{{ __('pos.regular_deal') }}</span></template>
                                    </div>
                                    <template x-if="item.type === 'deal' && item.components">
                                        <p class="text-[10px] text-gray-500 dark:text-gray-400 truncate mt-0.5" x-text="item.components" :title="item.components"></p>
                                    </template>
                                     <template x-if="item.type === 'deal' && item.deal_type === 'special'">
                                         <p class="text-[10px] text-amber-600 dark:text-amber-400 truncate mt-0.5" x-text="[(item.remaining_total !== null ? window.TXT.deal_remaining_total + ': ' + item.remaining_total : ''), (item.remaining_daily !== null ? window.TXT.deal_remaining_today + ': ' + item.remaining_daily : ''), (item.special_start_time ? item.special_start_time.slice(0,5) + '–' + item.special_end_time.slice(0,5) : '')].filter(Boolean).join(' · ')"></p>
                                     </template>
                                </div>
                                <span class="tn-product-price price-badge text-sm font-extrabold text-purple-600 dark:text-purple-400 flex-shrink-0" x-text="'Rs. ' + Number(item.price).toLocaleString()"></span>
                                <template x-if="getCartQty(item) > 0">
                                    <span class="cart-qty-badge text-[10px] bg-gradient-to-br from-purple-500 to-purple-700 text-white w-6 h-6 rounded-full flex items-center justify-center font-bold shadow-sm flex-shrink-0" x-text="getCartQty(item)"></span>
                                </template>
                                <button @click.stop="gridEditMode ? toggleItemVisibility(item) : handleProductClick(item)" class="quick-add w-7 h-7 rounded-full text-white flex items-center justify-center shadow-sm transition-all flex-shrink-0" :class="gridEditMode ? (isItemVisible(item) ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-gray-400 hover:bg-gray-500') : 'bg-purple-600 hover:bg-purple-700'">
                                    <svg x-show="!gridEditMode" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                                    {{-- Edit mode: open eye = visible, slashed eye = hidden (this user only) --}}
                                    <svg x-show="gridEditMode && isItemVisible(item)" x-cloak class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                    <svg x-show="gridEditMode && !isItemVisible(item)" x-cloak class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                                </button>
                            </div>
                        </template>
                    </div>
                </template>

                <template x-if="!loading && displayItems.length === 0">
                    <div class="tn-empty flex flex-col items-center justify-center py-24 px-6 text-gray-400 text-center">
                        <div class="tn-empty-icon w-28 h-28 rounded-full bg-purple-100 dark:bg-purple-900/40 flex items-center justify-center mb-5">
                            <svg class="w-14 h-14 text-purple-400 dark:text-purple-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M21 21l-4.35-4.35M11 18a7 7 0 100-14 7 7 0 000 14z"/></svg>
                        </div>
                        <p class="text-lg font-bold text-gray-700 dark:text-gray-200" x-text="showProducts ? window.TXT.no_products_match : window.TXT.products_grid_off"></p>
                        <p class="text-sm mt-1.5 text-gray-400 dark:text-gray-500 max-w-[280px]" x-text="showProducts ? window.TXT.try_different_category : window.TXT.products_toggle_off_hint"></p>
                        <button @click="restoreProductGrid()" class="mt-5 px-5 py-2.5 text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 rounded-xl shadow-sm">{{ __('pos.show_all_products') }}</button>
                    </div>
                </template>

                <template x-if="!loading && filteredItems.length > displayCount">
                    <div class="flex justify-center py-4">
                        <button @click="loadMore()" class="px-6 py-2.5 text-sm font-semibold text-purple-600 bg-purple-50 dark:bg-purple-900/20 rounded-xl hover:bg-purple-100 transition border border-purple-200 dark:border-purple-800">
                            {{ __('pos.load_more_prefix') }}<span x-text="filteredItems.length - displayCount"></span> remaining)
                        </button>
                    </div>
                </template>
            </div>

            {{-- ═══ AKHRI BILLS strip (Jul 2026 redesign) — today's last bills as one-click
                 preview chips. Reuses the existing bill preview (Alt+R modal data); list is
                 loaded on init + refreshed after every successful sale. Desktop only. --}}
            <div x-show="reprintBills.length > 0" x-cloak class="hidden md:flex items-center gap-2 px-3 py-1.5 bg-white dark:bg-gray-900 border-t border-gray-100 dark:border-gray-800 flex-shrink-0 overflow-hidden">
                <span class="text-[10px] font-extrabold uppercase tracking-wider text-gray-400 dark:text-gray-500 flex-shrink-0">{{ __('pos.recent_bills') }}</span>
                <div class="flex items-center gap-1.5 overflow-x-auto hide-scrollbar min-w-0 flex-1">
                    <template x-for="bill in reprintBills.slice(0, 8)" :key="'strip-' + bill.id">
                        <button type="button" @click="openReprintPreview(bill)" :disabled="reprintBusyId === bill.id"
                            class="flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[10px] font-bold bg-gray-50 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 hover:bg-purple-50 hover:border-purple-200 hover:text-purple-700 dark:hover:bg-purple-900/20 transition flex-shrink-0 disabled:opacity-50"
                            :title="window.TXT.bill_preview_prefix + (billDisplayNumber(bill) || bill.pra_invoice_number || bill.invoice_number)">
                            <span x-text="billDisplayNumber(bill) || bill.pra_invoice_number || bill.invoice_number"></span>
                            <span class="font-extrabold text-purple-600 dark:text-purple-400" x-text="'Rs.' + Number(bill.total_amount).toLocaleString()"></span>
                        </button>
                    </template>
                </div>
                <button type="button" @click="openReprint()" class="text-[10px] font-bold text-purple-600 dark:text-purple-400 hover:text-purple-800 flex-shrink-0 px-1.5" title="{{ __('pos.ti_all_todays_bills') }}">{{ __('pos.all_arrow') }}</button>
            </div>

            <div class="tn-mobile-cart-bar md:hidden flex items-center gap-2 px-3 py-2 bg-white dark:bg-gray-900 border-t border-gray-200 dark:border-gray-800">
                <button @click="mobileView = 'cart'" data-cart-menu-open class="flex-1 flex items-center justify-center gap-2 py-2.5 rounded-xl bg-purple-600 text-white text-sm font-bold shadow-sm" aria-label="{{ __('pos.cart') }}">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 100 4 2 2 0 000-4z"/></svg>
                    {{ __('pos.cart') }}
                    <span class="bg-white/20 px-1.5 rounded-full text-xs" x-text="Number(cartQtyCount.toFixed(2)).toLocaleString()"></span>
                    <span class="text-xs opacity-80" x-text="'Rs. ' + Number(roundedTotal).toLocaleString()"></span>
                </button>
            </div>

            {{-- Floating "Edit Cart" pill REMOVED (customer feedback, 25 Jul 2026) —
                 it overlapped product tiles and irritated cashiers mid-punching.
                 Cart edit stays reachable via the cart header Edit button, F6,
                 Ctrl+E, Tab-from-search and arrow keys. FBR port untouched (frozen). --}}
        </div>

    {{-- closes .tn-left-col (action bars + products area) --}}
    </div>

        {{-- Cart column widened again (owner, 24 Jul 2026: buttons one-line + compact tiles) 320/380/420 → 340/400/460 --}}
        <div class="tn-cart-rail tn-cart-col w-full md:w-[340px] lg:w-[400px] xl:w-[460px] bg-white dark:bg-gray-900 border-l border-gray-200 dark:border-gray-800 flex flex-col flex-shrink-0 shadow-xl" :class="mobileView === 'cart' ? 'flex' : 'hidden md:flex'">
            {{-- WIDE-CART wrapper (Variant A, 28 Jul 2026): display:contents by default —
                 zero layout change. In .tn-widecart desktop mode this becomes the LEFT
                 (wide) pane: header + banners + cart list. --}}
            <div class="tn-cart-main">
            <div class="tn-cart-header flex flex-shrink-0 items-center gap-2 px-3 py-2.5 border-b border-gray-100 dark:border-gray-800">
                <button @click="mobileView = 'menu'" data-cart-menu-back class="md:hidden p-1.5 text-purple-600 hover:bg-purple-50 dark:hover:bg-purple-900/20 rounded-lg">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </button>
                <svg class="w-5 h-5 text-purple-600 dark:text-purple-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 100 4 2 2 0 000-4z"/></svg>
                <span class="text-sm font-bold text-gray-900 dark:text-white flex-1">{{ __('pos.current_order') }}</span>
                <button x-show="cart.length > 0" @click="enterCartMode()" class="flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold transition-all"
                    :style="cartMode ? 'background:#7c3aed; color:white; box-shadow:0 2px 8px rgba(124,58,237,0.3);' : 'background:#f3e8ff; color:#7c3aed;'"
                    :title="cartMode ? window.TXT.ti_cart_mode_on : window.TXT.ti_enter_cart_mode">
                    <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    <span x-text="cartMode ? window.TXT.editing_word : window.TXT.edit"></span>
                    <kbd x-show="!cartMode" class="px-1.5 py-0.5 rounded bg-white/70 dark:bg-gray-900/40 text-[9px] font-extrabold leading-none">F6</kbd>
                </button>
                {{-- COUNTER chip (Task 1349) — DEVICE-level counter for this billing
                     machine. Lives in the cart header on purpose: the top-nav sale-tools
                     strip is overflow-x-auto and collapses to a few pixels on ~1440px
                     screens, so a chip there would be unreachable. The cart column is a
                     fixed-width, always-visible pane. Only rendered when the shop has
                     actually created counters; unset = billing unchanged. Mobile has its
                     own copy in the md:hidden toggles strip. --}}
                <button type="button" x-show="allTerminals.length > 0" x-cloak @click="showTerminalPicker = true"
                        class="hidden md:flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold border flex-shrink-0 transition"
                        :class="terminalId ? 'bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800 hover:bg-indigo-100' : 'bg-gray-50 dark:bg-gray-800 text-gray-500 dark:text-gray-400 border-dashed border-gray-300 dark:border-gray-600 hover:bg-gray-100'"
                        :title="window.TXT.counter_chip_hint">
                    <svg class="w-3 h-3 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M4 7l1 12a1 1 0 001 1h12a1 1 0 001-1l1-12M4 7l1.2-2.4A1 1 0 016.1 4h11.8a1 1 0 01.9.6L20 7M9 11h6"/></svg>
                    <span class="truncate max-w-[96px] xl:max-w-[140px]" x-text="terminalId ? terminalName() : window.TXT.counter_pick_prompt"></span>
                </button>
                <template x-if="priorityOrder"><span class="text-[10px] bg-red-100 text-red-600 px-2 py-0.5 rounded-full font-bold">URGENT</span></template>
                {{-- Task #643: loaded waiter order ki pehchaan — order number + waiter naam
                     badge, taake cashier ko pata ho kis ka order cart mein khula hai. --}}
                <template x-if="incomingOrderId && incomingOrderInfo">
                    <span class="text-[10px] bg-teal-100 dark:bg-teal-900/30 text-teal-700 dark:text-teal-300 px-2 py-0.5 rounded-full font-bold truncate max-w-[160px]" :title="(incomingOrderInfo.order_number || '') + (incomingOrderInfo.waiter ? ' · ' + incomingOrderInfo.waiter : '')" x-text="(incomingOrderInfo.order_number || '') + (incomingOrderInfo.waiter ? ' · ' + incomingOrderInfo.waiter : '')"></span>
                </template>
                {{-- Task #643: claimed waiter order par Order Cancel — wohi warning modal
                     (items + KOT alert); sirf allowed roles (baked verdict). --}}
                <button x-show="incomingOrderId && canOrderCancel" x-cloak @click="cartCancelIncoming()" class="px-2 py-1 rounded-lg text-[10px] font-bold bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-red-600 dark:text-red-400 hover:bg-red-100 transition" :title="window.TXT.incoming_cancel_btn || 'Cancel'">{{ __('pos.incoming_cancel_btn') }}</button>
                {{-- Order-type badge: restaurant-category companies only (matches the header widget gate). --}}
                @if(($features->tables ?? false) || ($features->kot ?? false) || ($features->kitchen ?? false) || ($features->delivery ?? false))
                <span class="text-[10px] bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300 px-2 py-0.5 rounded-full font-semibold" x-text="orderType.replace('_', ' ').toUpperCase()"></span>
                @endif
                <template x-if="selectedTable">
                    <span class="text-[10px] bg-blue-100 dark:bg-blue-900/30 text-blue-700 dark:text-blue-300 px-2 py-0.5 rounded-full font-semibold" x-text="'T-' + selectedTable.table_number"></span>
                </template>
            </div>

            <div class="tn-cart-list flex-1 min-h-0 overflow-y-auto" x-ref="cartList">
                {{-- Item #3 relocation (customer feedback, 25 Jul 2026): Delivery charges input
                 lives HERE in the cart's Delivery section (was: top action bar) — visible
                 whenever order type = Delivery, with or without a selected customer.
                 Mechanism unchanged: setDeliveryCharge() adds/updates the TAX-EXEMPT manual
                 "Delivery Charges" cart line; switching order type removes it. --}}
            @if($features->delivery ?? false)
            <template x-if="hasDeliveryPortion()">
                <div class="px-3 py-2 bg-purple-50 dark:bg-purple-900/10 border-b border-purple-100 dark:border-purple-900/20 flex items-center gap-2">
                    <svg class="w-4 h-4 text-purple-600 dark:text-purple-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0zM13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
                    <span class="text-xs font-bold text-purple-700 dark:text-purple-300 flex-1">{{ __('pos.delivery_charges') }}</span>
                    <span class="text-[10px] font-bold text-gray-500 dark:text-gray-400">Rs</span>
                    <input type="number" min="0" step="1" x-model="deliveryChargeInput" @change="setDeliveryCharge()" @keydown.enter.prevent="setDeliveryCharge()" placeholder="0"
                           autocomplete="off" name="pos_delivery_charge_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="w-20 rounded-md border-purple-200 dark:border-purple-800 dark:bg-gray-800 dark:text-white text-xs px-1.5 py-1 focus:ring-purple-500 focus:border-purple-500">
                </div>
            </template>
            @endif

            <button type="button" data-order-customer-control x-show="!selectedCustomer || (!hasDeliveryPortion() && !typeFlowGate)" @click="showCustomerPicker = true"
                    class="mx-3 my-1 self-start rounded-lg border px-2 py-1 text-xs font-semibold">
                <span x-show="!selectedCustomer">{{ __('pos.add_customer_btn') }}</span>
                <span x-show="selectedCustomer">{{ __('pos.select_customer') }}</span>
            </button>
            <template x-if="typeFlowGate && selectedCustomer && !hasDeliveryPortion()">
                <div class="mx-3 my-1 flex flex-wrap items-center gap-2">
                    <span x-show="orderType === 'takeaway' && orderCustomerPhone && !showCartCustomerDetails"
                          data-takeaway-customer-phone class="text-xs font-semibold" dir="ltr" x-text="orderCustomerPhone"></span>
                    <button type="button" data-toggle-cart-customer-details :aria-expanded="showCartCustomerDetails"
                            aria-controls="pos-cart-customer-details" @click="showCartCustomerDetails = !showCartCustomerDetails"
                            class="rounded-lg border px-2 py-1 text-xs font-semibold">
                        <span x-show="!showCartCustomerDetails">{{ __('pos.show_cart_customer_details') }}</span>
                        <span x-show="showCartCustomerDetails">{{ __('pos.hide_cart_customer_details') }}</span>
                    </button>
                </div>
            </template>
            <template x-if="selectedCustomer && (hasDeliveryPortion() || (typeFlowGate && showCartCustomerDetails))">
                <div id="pos-cart-customer-details" :data-delivery-customer="hasDeliveryPortion() ? '' : null" class="px-3 py-2 bg-blue-50 dark:bg-blue-900/10 border-b border-blue-100 dark:border-blue-900/20 space-y-2">
                    <div class="min-w-0">
                        <div class="flex items-start gap-2">
                            <p class="text-xs font-semibold text-blue-800 dark:text-blue-200 min-w-0 flex-1 break-words" x-text="orderCustomerName"></p>
                            <button type="button" @click="showCustomerPicker = true" class="shrink-0 text-[10px] font-semibold underline">{{ __('pos.select_customer') }}</button>
                            <template x-if="customerStats && customerStats.is_frequent"><span class="freq-badge">VIP</span></template>
                        </div>
                        <p class="text-xs text-blue-600 dark:text-blue-400" x-text="orderCustomerPhone || window.TXT.no_phone"></p>
                        <template x-if="customerStats">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 mt-0.5">
                                {{-- Clickable (owner request, 1 Aug 2026 — ZFC): opens the customer history modal --}}
                                <button type="button" @click="if (selectedCustomer?.id) loadCustomerHistory(selectedCustomer.id)" class="text-[10px] font-semibold text-blue-700 dark:text-blue-300 underline decoration-dotted underline-offset-2 hover:text-blue-900 dark:hover:text-blue-100" x-text="(customerStats.total_orders || 0) + window.TXT.sfx_orders" title="{{ __('pos.ti_view_history') }}"></button>
                                <span class="text-[10px] text-gray-400">•</span>
                                <span class="text-[10px] font-semibold text-blue-700 dark:text-blue-300" x-text="'Rs. ' + Number(customerStats.total_spent || 0).toLocaleString() + window.TXT.sfx_spent"></span>
                                <template x-if="customerStats.last_order_date">
                                    <span class="text-[10px] text-gray-400">•</span>
                                </template>
                                <template x-if="customerStats.last_order_date">
                                    <span class="text-[10px] text-blue-600 dark:text-blue-400" x-text="window.TXT.last_colon + customerStats.last_order_date"></span>
                                </template>
                            </div>
                        </template>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button" data-save-attached-caller x-show="selectedCustomer && !selectedCustomer.id && selectedCustomer.phone" x-cloak
                                @click="saveAttachedCallerCustomer()" class="flex-shrink-0 px-2 py-1.5 rounded-lg text-xs font-bold text-purple-800 dark:text-purple-200 bg-purple-100 dark:bg-purple-900/40 hover:bg-purple-200">
                            {{ __('pos.caller_save_customer') }}
                        </button>
                        <button type="button" data-edit-customer-contact x-show="selectedCustomer && selectedCustomer.id" x-cloak
                                @click="editCustomerContact(selectedCustomer)" :disabled="editingCustomerId !== null"
                                class="flex-shrink-0 px-2 py-1.5 rounded-lg text-xs font-bold text-purple-800 dark:text-purple-200 bg-purple-100 dark:bg-purple-900/40 disabled:opacity-50">{{ __('pos.edit') }}</button>
                        <button type="button" x-show="hasDeliveryPortion()" x-cloak data-edit-delivery-contact
                                @click="openDeliveryContactEditor()" class="flex-shrink-0 rounded-lg bg-blue-100 px-2 py-1.5 text-xs font-bold text-blue-800">
                            {{ __('pos.edit_order_delivery_address') }}
                        </button>
                        <dialog x-ref="deliveryContactEditor" @keydown.stop aria-labelledby="delivery-contact-title"
                                class="m-auto w-11/12 max-w-sm rounded-xl bg-white p-4 text-gray-900 shadow-xl backdrop:bg-black/60 dark:bg-gray-900 dark:text-white">
                            <form @submit.prevent="saveDeliveryContact()" class="space-y-3">
                                <h2 id="delivery-contact-title" class="font-bold">{{ __('pos.edit_order_delivery_address') }}</h2>
                                <p class="text-xs text-gray-500">{{ __('pos.order_delivery_address_hint') }}</p>
                                <label class="block text-sm">{{ __('pos.order_delivery_address') }}
                                    <textarea x-model="deliveryContactDraft.address" maxlength="500" rows="2"
                                              class="mt-1 block w-full rounded border-gray-300 dark:bg-gray-800"></textarea>
                                </label>
                                <div class="flex justify-end gap-2">
                                    <button type="button" @click="$refs.deliveryContactEditor.close()" class="rounded border px-3 py-1">{{ __('pos.cancel') }}</button>
                                    <button type="submit" class="rounded bg-blue-700 px-3 py-1 text-white">{{ __('pos.save_btn') }}</button>
                                </div>
                            </form>
                        </dialog>
                        {{-- Task 1380 (owner video, Aug 2026): attached customer ko YAHIN se
                             hatane ka rasta. Pehle clear ka ✕ sirf products column ke customer
                             search box par tha, is liye call se bana customer is card par
                             chipka reh jata tha (Takeaway/Dine In par switch karne se bhi).
                             Delivery-address wale ✕ se alag pehchan: yeh card ke UPAR-DAAYEN
                             kone par gol bordered button hai (address ka ✕ neeche dropdown ki
                             qatar mein, red) — aur yeh poora customer record hatata hai.
                             Card .tn-cart-main ke andar hai, is liye dono layouts (grid ON
                             aur products-OFF wide cart) mein wahin dikhta hai. --}}
                        {{-- Task 1381: attached customer ko wahin se call back — cashier ko
                             Haaliya calls kholne ki zaroorat nahi. Sirf Caller ID wali shops
                             par, aur sirf jab number mojood ho. --}}
                        @if(\App\Services\PosFeatureService::callerIdLive($company))
                        <button type="button" x-show="selectedCustomer && selectedCustomer.phone" x-cloak
                                @click="callerDialBack({ phone: selectedCustomer.phone, name: selectedCustomer.name }, { attach: false })" :disabled="callerDialBusy"
                                title="{{ __('pos.ti_call_back') }}" aria-label="{{ __('pos.ti_call_back') }}"
                                class="flex-shrink-0 w-7 h-7 rounded-full flex items-center justify-center text-indigo-600 dark:text-indigo-300 bg-white/70 dark:bg-gray-900/40 border border-indigo-200 dark:border-indigo-800 hover:bg-indigo-600 hover:text-white hover:border-indigo-600 disabled:opacity-60 transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                        </button>
                        @endif
                        <button type="button" @click="clearAttachedCustomer()" title="{{ __('pos.ti_remove_customer') }}" aria-label="{{ __('pos.ti_remove_customer') }}"
                                class="flex-shrink-0 w-7 h-7 rounded-full flex items-center justify-center text-blue-500 dark:text-blue-300 bg-white/70 dark:bg-gray-900/40 border border-blue-200 dark:border-blue-800 hover:bg-red-500 hover:text-white hover:border-red-500 transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                    {{-- Keep the editor on its own row so contact actions cannot shrink it. --}}
                    <template x-if="hasDeliveryPortion()">
                        <div class="mt-2 w-full min-w-0 flex-none space-y-2">
                            <div class="flex items-center gap-1">
                                <select x-model="selectedDeliveryAddress" aria-label="{{ __('pos.ph_full_delivery_address') }}" @change="_deliveryAddressChoiceVersion = (_deliveryAddressChoiceVersion || 0) + 1" class="flex-1 min-w-0 text-sm font-medium rounded-md border-blue-200 dark:border-blue-800 dark:bg-gray-800 dark:text-white py-1.5 px-2 focus:ring-blue-500 focus:border-blue-400">
                                    <option value="">{{ __('pos.delivery_address_divider') }}</option>
                                    <template x-for="(a, ai) in customerAddresses" :key="a.id ?? ('t' + ai)">
                                        <option :value="a.address" :selected="a.address === selectedDeliveryAddress" x-text="(a.label ? a.label + ': ' : '') + a.address"></option>
                                    </template>
                                </select>
                                {{-- ZFC (Aug 2026): purana address wahin se DELETE bhi ho sake —
                                     selected address ka ✕. Customers page ka chakkar khatam. --}}
                                <button x-show="selectedDeliveryAddress && customerAddresses.some(a => a.address === selectedDeliveryAddress)" @click="deleteSelectedAddress()" title="{{ __('pos.ti_delete_address') }}" class="text-xs font-bold text-red-500 dark:text-red-400 px-2 py-1.5 rounded-md border border-red-200 dark:border-red-800 hover:bg-red-50 dark:hover:bg-red-900/30 whitespace-nowrap">✕</button>
                                <button type="button" :aria-expanded="showAddrNew" aria-controls="tnNewAddrEditor" @click="showAddrNew = !showAddrNew; if (showAddrNew) { addressSaveError = ''; $nextTick(() => document.getElementById('tnNewAddrInput')?.focus()) }" class="text-xs font-bold text-blue-600 dark:text-blue-300 px-2 py-1.5 rounded-md border border-blue-200 dark:border-blue-800 hover:bg-blue-100 dark:hover:bg-blue-900/30 whitespace-nowrap">{{ __('pos.new_short') }}</button>
                            </div>
                            <p x-show="selectedDeliveryAddress" x-text="selectedDeliveryAddress" class="whitespace-pre-wrap break-words text-sm text-blue-900 dark:text-blue-100"></p>
                            <div id="tnNewAddrEditor" x-show="showAddrNew" x-cloak class="space-y-2">
                                <label for="tnNewAddrInput" class="block text-xs font-semibold">{{ __('pos.ph_full_delivery_address') }}</label>
                                <textarea id="tnNewAddrInput" rows="4" maxlength="500" x-model="newAddrText" aria-required="true" aria-describedby="tnNewAddrError" data-required-message="{{ __('validation.required', ['attribute' => __('pos.ph_full_delivery_address')]) }}" @input="addressSaveError = ''" :disabled="addressSaving" @keydown.escape.prevent="if (!addressSaving) showAddrNew = false" autocomplete="off" name="pos_new_addr_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore class="block w-full min-w-0 resize-y text-sm rounded-md border-blue-200 dark:border-blue-800 dark:bg-gray-800 dark:text-white py-1.5 px-2"></textarea>
                                <p id="tnNewAddrError" x-show="addressSaveError" x-text="addressSaveError" role="alert" class="text-xs text-red-700 dark:text-red-300"></p>
                                <label for="tnNewAddrLabel" class="block text-xs font-semibold">{{ __('pos.ph_addr_label') }}</label>
                                <input id="tnNewAddrLabel" type="text" maxlength="50" x-model="newAddrLabel" :disabled="addressSaving" @keydown.enter.prevent="saveNewAddress()" autocomplete="off" name="pos_new_addr_label_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore class="block w-full min-w-0 text-sm rounded-md border-blue-200 dark:border-blue-800 dark:bg-gray-800 dark:text-white py-1.5 px-2">
                                <button type="button" @click="saveNewAddress()" :disabled="addressSaving" class="text-xs font-bold text-white bg-blue-600 hover:bg-blue-700 px-2 py-1.5 rounded-md disabled:opacity-50" :aria-busy="addressSaving">{{ __('pos.save_btn') }}</button>
                            </div>
                        </div>
                    </template>
                </div>
            </template>

            <!-- ─── EDIT MODE BANNER — visible whenever a provisional bill is loaded for editing ─── -->
            <template x-if="editingBillId">
                <div class="px-3 py-2 bg-amber-50 dark:bg-amber-900/20 border-b border-amber-200 dark:border-amber-800 flex items-center gap-2">
                    <svg class="w-4 h-4 text-amber-600 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    <div class="flex-1 min-w-0">
                        <p class="text-xs font-bold text-amber-700 dark:text-amber-400 truncate">{{ __('pos.editing_bill') }} <span x-text="editingBillNumber"></span></p>
                        <p class="text-[10px] text-amber-600/80 dark:text-amber-500/80">{{ __('pos.f9_update_stays_provisional') }}</p>
                    </div>
                    <button @click="cancelEditMode()" class="text-[10px] font-bold px-2 py-1 rounded-lg bg-white dark:bg-gray-800 text-amber-700 dark:text-amber-400 border border-amber-300 dark:border-amber-700 hover:bg-amber-100 transition whitespace-nowrap">{{ __('pos.cancel') }}</button>
                </div>
            </template>
                <template x-if="cart.length === 0">
                    <div class="tn-empty flex flex-col items-center justify-center h-full text-gray-400 py-16 px-6 text-center">
                        <div class="tn-empty-icon w-24 h-24 rounded-full bg-purple-100 dark:bg-purple-900/40 flex items-center justify-center mb-5">
                            <svg class="w-12 h-12 text-purple-400 dark:text-purple-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 100 4 2 2 0 000-4z"/></svg>
                        </div>
                        <p class="text-base font-bold text-gray-700 dark:text-gray-200">{{ __('pos.your_cart_is_empty') }}</p>
                        <p class="text-xs mt-1.5 text-gray-400 dark:text-gray-500 max-w-[220px]">{{ __($barcodeRelevant ? 'pos.tap_product_hint' : 'pos.pra_tap_product_hint_no_barcode') }}</p>
                    </div>
                </template>
                <template x-if="cartMode && cart.length > 0">
                    <div style="background:linear-gradient(90deg,#7c3aed,#6d28d9); padding:6px 12px; display:flex; align-items:center; gap:8px;">
                        <svg class="w-3.5 h-3.5" style="color:white; flex-shrink:0;" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                        <span style="color:rgba(255,255,255,0.9); font-size:10px; font-weight:600;">{{ __('pos.cart_keys_hint') }}</span>
                    </div>
                </template>
                {{-- Compact cart rows (customer feedback, 23 Jul 2026): tighter padding + smaller
                     qty stepper so 6-8 items fit before scrolling (was ~4-5). Touch targets on
                     phones still enforced by mobile.css min-height. --}}
                <template x-for="(item, index) in cart" :key="item.cart_uid">
                    <div class="tn-cart-line cart-item cart-item-enter px-3 py-1.5 cursor-pointer relative"
                        :class="activeCartIndex === index ? 'cart-row-active' : ''"
                        @click="selectCartRow(index)" :data-cart-index="index" :data-cart-fulfillment="item.fulfillment || orderType">
                        <div class="flex items-center gap-2.5">
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-bold text-gray-900 dark:text-white truncate flex items-center gap-1.5">
                                    <span class="truncate" x-text="item.item_name"></span>
                                    <span x-show="item.promotion_quote" class="text-[10px] text-purple-700 dark:text-purple-300" x-text="item.promotion_quote ? item.promotion_quote.title + ' −' + item.promotion_quote.percent + '%' : ''"></span>
                                    <span x-show="item.fulfillment && !item.skip_kitchen" class="text-[10px] font-semibold" x-text="fulfillmentLabel(item.fulfillment)"></span>
                                    <template x-if="item._isQuickCreated">
                                        <span class="flex-shrink-0 whitespace-nowrap text-[8px] font-bold uppercase tracking-wider text-purple-700 bg-purple-100 dark:bg-purple-900/30 dark:text-purple-300 px-1.5 py-0.5 rounded">{{ __('pos.no_recipe') }}</span>
                                    </template>
                                </p>
                                 <template x-if="item.item_type === 'deal' && (item.deal_components || []).length">
                                     <p class="text-[10px] text-purple-600 dark:text-purple-300 mt-0.5 truncate" x-text="item.deal_components.map(c => c.quantity + 'x ' + c.name).join(', ')"></p>
                                 </template>
                                {{-- Inline price editor moved OUT of this narrow column to a full-width
                                     panel below the flex row (Aug 2026 overlap fix) — see below. --}}
                                <template x-if="quickPriceCartUid !== item.cart_uid">
                                    <p class="text-[11px] text-gray-400 mt-0.5 truncate">
                                        <span x-text="'Rs. ' + Number(item.unit_price).toLocaleString() + window.TXT.per_unit_sfx"></span>
                                        <template x-if="item._isQuickCreated && Number(item.unit_price) === 0">
                                            <button @click.stop="openQuickPrice(item)" class="ml-1 text-purple-600 hover:underline font-semibold">{{ __('pos.set_price') }}</button>
                                        </template>
                                    </p>
                                </template>
                            </div>
                            <div class="tn-qty-stepper flex items-center gap-0.5 bg-gray-100 dark:bg-gray-800 rounded-xl p-0.5">
                                <button @click.stop="updateQty(index, -1)" class="tn-qty-decrement w-7 h-7 flex items-center justify-center rounded-lg hover:bg-white dark:hover:bg-gray-700 text-gray-600 dark:text-gray-400 transition active:scale-90 shadow-sm hover:shadow">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" d="M20 12H4"/></svg>
                                </button>
                                <input type="text" inputmode="decimal" autocomplete="off"
                                    data-qty-input
                                    :data-qty-row="index"
                                    x-init="$el.value = item.quantity"
                                    x-effect="if (document.activeElement !== $el) { $el.value = item.quantity; }"
                                    @click.stop="onQtyFocus(index, $event)"
                                    @mousedown.stop
                                    @focus.stop="onQtyFocus(index, $event)"
                                    @keydown="onQtyKeydown(index, $event)"
                                    @input.stop="onQtyInput(index, $event)"
                                    @blur="onQtyBlur(index, $event)"
                                    class="tn-qty-value w-12 h-7 text-center text-base font-extrabold bg-white dark:bg-gray-900 text-gray-900 dark:text-white border-0 rounded-lg focus:ring-2 focus:ring-purple-500 shadow-inner px-1">
                                <button @click.stop="updateQty(index, 1)" class="tn-qty-increment w-7 h-7 flex items-center justify-center rounded-lg hover:bg-white dark:hover:bg-gray-700 text-gray-600 dark:text-gray-400 transition active:scale-90 shadow-sm hover:shadow">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" d="M12 4v16m8-8H4"/></svg>
                                </button>
                            </div>
                            <div class="text-right min-w-[60px]">
                                <p class="tn-line-total text-sm font-extrabold text-gray-900 dark:text-white" x-text="'Rs.' + getItemTotal(item).toLocaleString()"></p>
                            </div>
                            {{-- Cart rows v3 (owner + ZFC feedback, 26 Jul 2026): per-item TAX + Disc
                                 icon buttons AND the per-item note input REMOVED — bill-level Discount
                                 (footer) + bill-level note are the only surfaces. Data fields
                                 (is_tax_exempt / item_discount_* / special_notes) stay in the cart
                                 model + every payload so recalled/edited bills keep their values.
                                 Keyboard T / Alt+T tax toggle kept (NO TAX badge shows state). --}}
                            {{-- Per-item note SIDE BUTTON (owner, 3 Aug 2026): 26 Jul ki
                                 cart-height complaint wale hamesha-khule inputs wapas NAHI
                                 aaye — note sirf button dabane par khulta hai. KOT template
                                 special_notes pehle se chhapta hai. --}}
                            {{-- ZFC (owner video, 23 Aug 2026): idle rang gray-300 tha — cashier ko
                                 pen sirf hover par nazar aata tha ("mouse le jao to dikhta hai").
                                 Ab idle par bhi amber tint + solid icon, note likha ho to bhara amber. --}}
                            <button @click.stop="toggleItemNote(index)" data-item-note-button title="{{ __('pos.item_note_btn') }}"
                                :class="(item.special_notes || '').length ? 'text-amber-600 bg-amber-100 dark:bg-amber-900/40 dark:text-amber-300' : 'text-amber-500/80 bg-amber-50 dark:bg-amber-900/20 dark:text-amber-400/80'"
                                class="p-1.5 flex-shrink-0 hover:text-amber-700 hover:bg-amber-100 dark:hover:bg-amber-900/40 rounded-lg transition active:scale-90">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                            </button>
                            <button @click.stop="removeFromCart(index)" data-video="cart-remove" :data-line-id="item.line_id || ''" class="p-1.5 flex-shrink-0 text-red-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 rounded-lg transition active:scale-90">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </button>
                        </div>
                        {{-- Inline price editor (quick-created / zero-price row) — FULL-WIDTH panel (Aug 2026):
                             inside the narrow name column the Rs. input + hint collided with qty/total on
                             small widths & zoomed screens ("words mix ho rahe"). Same handlers/refs as before. --}}
                        <template x-if="quickPriceCartUid === item.cart_uid">
                            <div class="flex items-center gap-2 mt-1.5 px-2 py-1.5 rounded-lg bg-purple-50 dark:bg-purple-900/20" @click.stop>
                                <span class="text-[11px] font-bold text-purple-700 dark:text-purple-300 whitespace-nowrap">Rs.</span>
                                <input type="number" min="0" step="any" x-ref="quickPriceInput" data-quick-price-input
                                    x-model.number="quickPriceValue"
                                    @keydown.enter.prevent="saveQuickPrice(index, true)"
                                    @keydown.escape.prevent="cancelQuickPrice()"
                                    @blur="saveQuickPrice(index)"
                                    placeholder="{{ __('pos.ph_enter_price') }}"
                                    class="w-24 flex-shrink-0 text-sm font-bold bg-white dark:bg-gray-800 border-2 border-purple-300 dark:border-purple-700 rounded-md px-2 py-1 text-gray-900 dark:text-white focus:ring-2 focus:ring-purple-500 focus:outline-none">
                                <span class="text-[10px] text-gray-400 truncate min-w-0">{{ __('pos.save_esc_hint') }}</span>
                            </div>
                        </template>
                        {{-- Read-only chips for values carried in from recalled/edited bills or the
                             T/Alt+T tax shortcut (no per-item editors any more, but the cashier must
                             still SEE the state — NO TAX chip is the only exempt indicator now). --}}
                        <div x-show="item.is_tax_exempt || item.is_third_schedule || (item.item_discount_value || 0) > 0 || (item.special_notes || '').length > 0" class="mt-0.5 flex items-center gap-1 flex-wrap">
                            <span x-show="item.is_tax_exempt && !item.is_third_schedule" class="text-[9px] font-bold px-1.5 py-0.5 rounded bg-green-500 text-white">{{ __('pos.no_tax_t') }}</span>
                            <span x-show="item.is_third_schedule" class="text-[9px] font-bold px-1.5 py-0.5 rounded bg-blue-500 text-white">3rd Sch</span>
                            <span x-show="(item.item_discount_value || 0) > 0" class="text-[9px] font-bold px-1.5 py-0.5 rounded bg-orange-100 text-orange-600" x-text="(item.item_discount_type || 'percentage') === 'percentage' ? '-' + item.item_discount_value + '%' : '-Rs.' + item.item_discount_value"></span>
                            <span x-show="(item.special_notes || '').length > 0 && !item._showNote" class="text-[9px] px-1.5 py-0.5 rounded bg-amber-50 text-amber-700 dark:bg-amber-900/20 dark:text-amber-300 truncate max-w-[180px]" x-text="item.special_notes"></span>
                        </div>
                        {{-- Per-item note inline input (side button se khulta hai) --}}
                        <template x-if="item._showNote">
                            <div class="mt-1.5" @click.stop>
                                <input type="text" maxlength="190" x-model="item.special_notes"
                                    :data-item-note="index"
                                    autocomplete="one-time-code" name="item_note_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                                    @keydown.stop
                                    @keydown.enter.prevent="item._showNote = false"
                                    @keydown.escape.prevent="item._showNote = false"
                                    placeholder="{{ __('pos.ph_item_note') }}"
                                    class="w-full text-[11px] rounded-lg border-amber-300 dark:border-amber-700 bg-amber-50/50 dark:bg-amber-900/10 dark:text-white px-2 py-1.5 focus:ring-amber-500 focus:border-amber-500">
                            </div>
                        </template>
                    </div>
                </template>
            </div>
            {{-- closes .tn-cart-main --}}
            </div>

            {{-- WIDE-CART wrapper: RIGHT payment column in widecart mode (totals band +
                 pay buttons + TABLE strip); display:contents otherwise. --}}
            <div class="tn-cart-side">
            <div class="tn-payment-dock border-t border-gray-200 dark:border-gray-700 bg-gray-50/80 dark:bg-gray-900/80 backdrop-blur-sm">
                {{-- Order Notes textarea REMOVED (owner, 26 Jul 2026 — cart height). kitchenNotes
                     model + N-shortcut guard stay intact (handler no-ops when the ref is absent);
                     per-item notes (kitchen_notes feature) unaffected. Only the order-level
                     Discount trigger remains, right-aligned on a slim row. --}}
                <div class="px-3 py-1 flex items-center justify-end gap-1.5">
                    {{-- Bill Note toggle (owner, 28 Jul 2026): Dine-In sends the KOT at Hold time —
                         the Pay-modal note comes too late for the kitchen. This opens a one-line
                         input bound to the SAME kitchenNotes model as the Pay-modal field (one
                         note, two surfaces). Collapsed by default: zero cart-height cost. --}}
                    <button data-kot-note-toggle @click="showCartNote = !showCartNote; if (showCartNote) $nextTick(() => $refs.cartNoteInput?.focus())" class="shrink-0 text-[10px] font-bold px-2.5 py-1.5 rounded-lg border transition" :class="(kitchenNotes || '').length > 0 ? 'bg-amber-100 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800' : 'bg-gray-100 dark:bg-gray-800 text-gray-500 border-gray-200 dark:border-gray-700 hover:bg-gray-200'">
                        <span x-text="(kitchenNotes || '').length > 0 ? '✎ Note ✓' : '✎ Note'"></span>
                    </button>
                    <button @click="showDiscount = !showDiscount" class="shrink-0 text-[10px] font-bold px-2.5 py-1.5 rounded-lg border transition" :class="discountAmount > 0 ? 'bg-orange-100 dark:bg-orange-900/20 text-orange-600 border-orange-200 dark:border-orange-800' : 'bg-gray-100 dark:bg-gray-800 text-gray-500 border-gray-200 dark:border-gray-700 hover:bg-gray-200'">
                        <span x-text="discountAmount > 0 ? '-Rs. ' + Number(discountAmount).toLocaleString() : window.TXT.pct_discount"></span>
                    </button>
                </div>
                <div class="px-3 pb-1.5" x-show="showCartNote" x-transition x-cloak>
                    {{-- Aug 2026 (restaurant feedback): multiple items need SEPARATE note lines —
                         textarea so Enter makes a new line (each line prints numbered on the KOT). Esc = close. --}}
                    <textarea x-model="kitchenNotes" x-ref="cartNoteInput" data-pay-note rows="2"
                        autocomplete="off" name="pos_cart_note_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                        placeholder="{{ __('pos.ph_bill_note_multi') }}"
                        @keydown.escape.prevent="showCartNote = false"
                        class="w-full text-xs bg-amber-50/60 dark:bg-amber-900/10 border border-amber-100 dark:border-amber-900/30 rounded-lg px-2.5 py-1.5 text-gray-700 dark:text-gray-300 focus:ring-amber-400 placeholder-gray-400 resize-y"></textarea>
                        @include('pos.partials.kot-note-status')
                </div>
                <div class="px-3 pb-1.5" x-show="showDiscount" x-transition>
                    <div class="p-2 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl space-y-1.5">
                        <div class="flex items-center gap-1.5">
                            <span class="text-[8px] text-gray-400" x-text="window.TXT.limit_colon + effectiveDiscountLimit + '%'"></span>
                            <button x-show="!managerOverrideActive && hasManagerPin && posRole !== 'pos_admin'" @click="requestManagerOverride()" class="text-[8px] font-bold text-blue-600 hover:text-blue-800 px-1">{{ __('pos.override') }}</button>
                            <span x-show="managerOverrideActive" class="text-[8px] font-bold text-green-600 px-1">{{ __('pos.unlocked') }}</span>
                        </div>
                        <div class="flex gap-1">
                            <button @click="discountType = 'percentage'" class="flex-1 text-[10px] font-bold py-1 rounded-lg transition" :class="discountType === 'percentage' ? 'bg-purple-100 text-purple-700' : 'bg-gray-100 text-gray-500'">%</button>
                            <button @click="discountType = 'amount'" class="flex-1 text-[10px] font-bold py-1 rounded-lg transition" :class="discountType === 'amount' ? 'bg-purple-100 text-purple-700' : 'bg-gray-100 text-gray-500'">Rs.</button>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <input type="number" x-ref="billDiscountInput" x-model.number="discountValue" @input="if(!checkDiscountLimit(discountValue, discountType)) { discountValue = discountType === 'percentage' ? effectiveDiscountLimit : maxAmountDiscount; showToast(window.TXT.discount_capped_at + effectiveDiscountLimit + '%' + (discountType === 'amount' ? ' of bill (Rs. ' + maxAmountDiscount.toLocaleString() + ')' : ''), 'error'); } recalcDiscount()" min="0" :max="discountType === 'percentage' ? effectiveDiscountLimit : maxAmountDiscount" step="any" :placeholder="discountType === 'percentage' ? window.TXT.ph_max_pfx + effectiveDiscountLimit + '%' : window.TXT.ph_direct_amount" class="flex-1 text-xs bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg px-2 py-1.5 text-gray-900 dark:text-white focus:ring-purple-500">
                            <button @click="discountValue = 0; recalcDiscount(); showDiscount = false" class="text-[10px] text-red-500 hover:text-red-700 px-1.5">{{ __('pos.clear') }}</button>
                        </div>
                        <div x-show="discountType === 'percentage'" class="flex gap-1 flex-wrap">
                            <template x-for="q in [5, 10, 15, 20, 25, 30, 40, 50].filter(v => v <= effectiveDiscountLimit)" :key="'pct-' + q">
                                <button @click="discountType = 'percentage'; discountValue = q; recalcDiscount()" class="text-[10px] font-bold px-2.5 py-1 bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 rounded-md hover:bg-purple-100 hover:text-purple-700 transition" x-text="q + '%'"></button>
                            </template>
                        </div>
                        <div x-show="discountType === 'amount'" class="flex gap-1 flex-wrap">
                            <template x-for="q in [50, 100, 200, 500, 1000].filter(v => v <= effectiveSubtotal)" :key="'amt-' + q">
                                <button @click="discountType = 'amount'; discountValue = q; recalcDiscount()" class="text-[10px] font-bold px-2.5 py-1 bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 rounded-md hover:bg-purple-100 hover:text-purple-700 transition" x-text="'Rs.' + q"></button>
                            </template>
                        </div>
                    </div>
                </div>
                {{-- Jul 2026 redesign: BADA TOTAL BAND (mockup parity) — solid brand band
                     (bg-purple-900 → theme engine remaps per theme), big white total,
                     items·qty pill + method-aware "Card pe" hint. All original rows kept. --}}
                <div class="tn-order-summary tn-total-band px-3 py-2 bg-purple-900">
                    <div class="flex items-end justify-between gap-2">
                        <div class="min-w-0 space-y-0.5 text-[11px] leading-tight text-white/75">
                            <div class="flex gap-2"><span>{{ __('pos.subtotal') }}</span><span x-text="'Rs. ' + Number(subtotal).toLocaleString()"></span></div>
                            <div x-show="itemDiscountsTotal > 0" class="flex gap-2 text-orange-300">
                                <span>{{ __('pos.item_disc') }}</span>
                                <span x-text="'-Rs. ' + Number(itemDiscountsTotal).toLocaleString()"></span>
                            </div>
                            <div x-show="discountAmount > 0" class="flex gap-2 text-orange-300">
                                <span x-text="discountType === 'percentage' ? window.TXT.discount_paren + discountValue + '%)' : 'Discount'"></span>
                                <span x-text="'-Rs. ' + Number(discountAmount).toLocaleString()"></span>
                            </div>
                            <div x-show="exemptAmount > 0" class="flex gap-2 text-green-300"><span>{{ __('pos.tax_exempt') }}</span><span x-text="'-Rs. ' + Number(exemptAmount).toLocaleString()"></span></div>
                            <div class="flex gap-2"><span x-text="taxInclusive ? (window.TXT.tax_paren + taxRate + window.TXT.pct_incl) : (window.TXT.tax_paren + taxRate + '%)')"></span><span x-text="'Rs. ' + Number(taxAmount).toLocaleString()"></span></div>
                            <div x-show="imsFee > 0" class="flex gap-2"><span>FBR POS Fee</span><span x-text="'Rs. ' + imsFee.toFixed(2)"></span></div>
                            <div x-show="Math.abs(roundOff) > 0.001" class="flex gap-2 text-white/60">
                                <span>{{ __('pos.round_off') }}</span>
                                <span x-text="(roundOff >= 0 ? '+ Rs. ' : '− Rs. ') + Math.abs(roundOff).toFixed(2)"></span>
                            </div>
                            <div class="pt-0.5">
                                <span class="inline-flex items-center rounded-full bg-white/15 px-2 py-0.5 text-[9px] font-bold text-white" x-text="cart.length + window.TXT.sfx_items_mid + Number(cartQtyCount.toFixed(2)).toLocaleString() + window.TXT.sfx_qty"></span>
                            </div>
                        </div>
                        <div class="text-right shrink-0">
                            <div class="text-[9px] font-bold tracking-widest text-white/60 uppercase" x-text="cartMethodHint ? window.TXT.total_cash : window.TXT.total_word"></div>
                            <div class="tn-grand-total total-animate total-line text-3xl font-black text-white leading-none" x-text="'Rs. ' + Number(roundedTotal).toLocaleString()" :class="cartAnimating ? 'cart-pop' : ''"></div>
                            {{-- Owner (24 Aug 2026, ZFC): yeh hint "nano" tha — cashier ko
                                 CASH/CARD dabaye baghair card wali raqam nazar aani chahiye.
                                 Bara + bold + gold, taake grahak ko foran batayi ja sake. --}}
                            <div x-show="cartMethodHint" x-cloak class="text-xs font-bold text-amber-300 mt-0.5" x-text="cartMethodHint"></div>
                        </div>
                    </div>
                    <div x-show="posRole === 'pos_admin' && getCartCost() > 0" class="flex justify-between text-[10px] text-white/50 pt-1">
                        <span>{{ __('pos.est_cost') }}</span><span x-text="'Rs. ' + r2(getCartCost()).toLocaleString()"></span>
                    </div>
                    <div x-show="posRole === 'pos_admin' && getCartCost() > 0" class="flex justify-between text-[10px] font-semibold" :class="(totalAmount - taxAmount - imsFee - getCartCost()) >= 0 ? 'text-green-300' : 'text-red-300'">
                        <span>{{ __('pos.est_profit') }}</span><span x-text="'Rs. ' + r2(totalAmount - taxAmount - imsFee - getCartCost()).toLocaleString()"></span>
                    </div>
                </div>
                <div class="tn-payment-actions px-3 pb-3 pt-2 space-y-2 mobile-sticky-pay">
                    {{-- ═══ Task 781: IN-PANEL TABLE ACTIONS ═══ (direct-open shops only)
                         Jab table ka order cart mein khula ho (recalled ya claimed waiter),
                         board popup ke saare actions yahin milte hain: Proof Bill, FINAL
                         (print-choice modal ke saath), KOT Dobara, Aakhri Add-on KOT,
                         Table Badlein, Order Cancel. Flag OFF = block render hi nahi hota. --}}
                    @if($features->tables ?? false)
                    <div x-show="panelTableActionsVisible()" x-cloak class="rounded-xl border border-purple-200 dark:border-purple-800 bg-purple-50 dark:bg-purple-900/20 p-2 space-y-1.5">
                        <div class="flex items-center justify-between px-1">
                            <span class="text-[10px] font-black uppercase tracking-wide text-purple-700 dark:text-purple-300">{{ __('pos.panel_table_actions_title') }}</span>
                            <span class="text-[10px] font-bold text-gray-500 dark:text-gray-400" x-text="panelTableInfo() ? 'T-' + panelTableInfo().table_number : (panelOrderMeta().order_number || '')"></span>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5">
                            <button @click="panelProofBill('cash')" :disabled="submitting || boardBusy" class="py-2 px-1 rounded-lg text-[11px] font-bold text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 hover:bg-blue-100 disabled:opacity-40 transition">&#128462; {{ __('pos.panel_proof_bill') }} — Cash</button>
                            <button @click="panelProofBill('card')" :disabled="submitting || boardBusy" class="py-2 px-1 rounded-lg text-[11px] font-bold text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 hover:bg-blue-100 disabled:opacity-40 transition">&#128462; {{ __('pos.panel_proof_bill') }} — Card</button>
                            <button @click="panelAskFinal()" :disabled="submitting || boardBusy" class="py-2 px-1 rounded-lg text-[11px] font-extrabold text-white bg-green-600 hover:bg-green-700 disabled:opacity-40 transition" x-text="window.TXT.make_final_rs_prefix + Math.round(roundedTotal).toLocaleString()"></button>
                        </div>
                        {{-- Task 1379: kitchen-ticket reprint gate ($canKotReprint =
                             company switch + per-cashier Custom Access tick). --}}
                        @if((($features->kot ?? false) || ($features->kitchen ?? false)) && ($canKotReprint || $canKotLastAddon))
                        <div class="grid {{ ($canKotReprint && $canKotLastAddon) ? 'grid-cols-2' : 'grid-cols-1' }} gap-1.5" x-show="panelKotSent()">
                            @if($canKotReprint)
                            <button @click="panelResendKot()" :disabled="submitting || boardBusy" title="{{ __('pos.kot_resend_btn') }}" class="py-1.5 px-1 rounded-lg text-[10px] font-bold text-orange-700 dark:text-orange-300 bg-orange-50 dark:bg-orange-900/20 border border-orange-200 dark:border-orange-800 hover:bg-orange-100 disabled:opacity-40 transition">{{ __('pos.resend_short') }}</button>
                            @endif
                            @if($canKotLastAddon)
                            <button @click="panelLastKot()" :disabled="submitting || boardBusy" title="{{ __('pos.ti_kot_last_addon') }}" class="py-1.5 px-1 rounded-lg text-[10px] font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 disabled:opacity-40 transition">{{ __('pos.kot_last_addon_short') }}</button>
                            @endif
                        </div>
                        @endif
                        <div class="grid grid-cols-2 gap-1.5">
                            <button x-show="panelTableInfo()" @click="panelAskShift()" :disabled="submitting || boardBusy" class="py-1.5 px-1 rounded-lg text-[10px] font-bold text-teal-700 dark:text-teal-300 bg-teal-50 dark:bg-teal-900/20 border border-teal-200 dark:border-teal-800 hover:bg-teal-100 disabled:opacity-40 transition">&#8644; {{ __('pos.panel_table_shift') }}</button>
                            <button x-show="canOrderCancel" @click="panelCancelAsk()" :disabled="submitting || boardBusy" class="py-1.5 px-1 rounded-lg text-[10px] font-bold text-red-700 dark:text-red-300 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 hover:bg-red-100 disabled:opacity-40 transition">{{ __('pos.order_cancel_table_free') }}</button>
                        </div>
                    </div>
                    @endif
                    {{-- ONE-TAP method buttons (owner, 26 Jul 2026): CASH/CARD finalize the
                         bill DIRECTLY with that method — tax rate auto-follows the company's
                         tax module (taxRules/pricing mode), no second 8%/16% choice popup.
                         The PAY (F8) button below keeps the Pay modal (method choice + note).
                         Failures surface via showToast (modal-independent). --}}
                    <div x-show="incomingOrderId" x-cloak class="grid grid-cols-2 gap-2 mb-2">
                        <button type="button" @click="saveIncomingOrder()" data-video="order-edit-save" :disabled="submitting || incomingEditBusy"
                            class="py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-extrabold disabled:opacity-40">
                            <span x-show="!incomingEditBusy">{{ __('pos.waiter_edit_save_kitchen') }}</span>
                            <span x-show="incomingEditBusy">{{ __('pos.waiter_edit_saving') }}</span>
                        </button>
                        <button type="button" @click="preparePayment()" :disabled="submitting || incomingEditBusy"
                            class="py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold disabled:opacity-40">
                            {{ __('pos.waiter_edit_take_payment') }}
                        </button>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <button @click="quickCashPay()" :disabled="cart.length === 0 || submitting" class="py-1.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white disabled:opacity-30 shadow-sm transition flex flex-col items-center gap-0.5">
                            <span class="flex items-center gap-1.5 text-xs font-extrabold leading-none"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>{{ __('pos.cash_word') }}</span>
                            <span class="flex items-center gap-1 leading-none"><span class="text-[9px] text-white/75" x-text="cart.length ? 'Rs. ' + Number(cartTotalForMethod('cash')).toLocaleString() : ''"></span><kbd class="text-[8px] bg-white/20 px-1 rounded font-mono">Alt+1</kbd></span>
                        </button>
                        <button @click="payingHeldOrderId = null; saveAsProvisional = false; payMethodIndex = 1; payPrintReceipt = billPrintDefault(orderType); processPayment('card')" :disabled="cart.length === 0 || submitting" class="py-1.5 rounded-xl bg-gray-700 hover:bg-gray-800 dark:bg-gray-600 dark:hover:bg-gray-700 text-white disabled:opacity-30 shadow-sm transition flex flex-col items-center gap-0.5">
                            <span class="flex items-center gap-1.5 text-xs font-extrabold leading-none"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>{{ __('pos.card_word') }}</span>
                            <span class="flex items-center gap-1 leading-none"><span class="text-[9px] text-white/75" x-text="cart.length ? 'Rs. ' + Number(cartTotalForMethod('card')).toLocaleString() : ''"></span><kbd class="text-[8px] bg-white/20 px-1 rounded font-mono">Alt+2</kbd></span>
                        </button>
                    </div>
                    <div class="grid gap-2 {{ ($features->tables ?? false) ? 'grid-cols-2' : 'grid-cols-3' }}">
                        <button @click="if(cart.length && confirm(window.TXT.clear_entire_cart)) { clearCart(); }" :disabled="cart.length === 0" class="py-2 text-xs font-bold text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-900/20 rounded-xl border border-red-200 dark:border-red-800 hover:bg-red-100 disabled:opacity-30 transition flex items-center justify-center gap-0.5">{{ __('pos.clear') }} <kbd class="text-[8px] bg-red-200/50 dark:bg-red-800/30 px-1 rounded font-mono">F4</kbd></button>
                        <button data-hold-order @click="retailHold ? retailHoldStart() : holdOrder()" :disabled="cart.length === 0 || submitting || (!retailHold && (holdBlockedByManual() || hasDealItems()))" :title="(!retailHold && (holdBlockedByManual() || hasDealItems())) ? window.TXT.ti_manual_deals_pay_first : window.TXT.hs_hold_title" class="py-2 text-xs font-bold text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 rounded-xl border border-amber-200 dark:border-amber-800 hover:bg-amber-100 disabled:opacity-30 disabled:cursor-not-allowed transition flex items-center justify-center gap-1">
                            <svg x-show="submitting" class="w-3 h-3 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                            <span x-text="submitting ? window.TXT.holding_ellipsis : window.TXT.hold_word"></span>
                            <kbd x-show="!submitting" class="text-[8px] bg-amber-200/50 dark:bg-amber-800/30 px-1 rounded ml-0.5 font-mono">F5</kbd>
                        </button>
                        @unless($features->tables ?? false)
                        <button @click="retailHold ? openRetailHeld() : (showHeldOrders = !showHeldOrders)" class="relative py-2 text-xs font-bold text-purple-600 dark:text-purple-400 bg-purple-50 dark:bg-purple-900/20 rounded-xl border border-purple-200 dark:border-purple-800 hover:bg-purple-100 transition flex items-center justify-center gap-0.5">
                            {{ __('pos.recall') }}
                            @if($retailHold)<kbd class="text-[8px] bg-purple-200/50 dark:bg-purple-800/30 px-1 rounded font-mono">F3</kbd>@endif
                            <span x-show="(retailHold ? retailHeldAll().length : heldOrders.length) > 0" class="absolute -top-1.5 -right-1.5 w-5 h-5 bg-red-500 text-white text-[9px] font-bold rounded-full flex items-center justify-center held-badge-pulse shadow-sm" x-text="retailHold ? retailHeldAll().length : heldOrders.length"></span>
                        </button>
                        @endunless
                    </div>
                    <!-- ─── SAVE PROVISIONAL + PAY — ONE line (owner, 24 Jul 2026): frees a full
                         button-row of cart height; Provisional 2/5, PAY 3/5 (stays dominant).
                         Jul 2026 redesign: Send to Kitchen (KOT companies) joins this row —
                         it was removed from the action bar so all bill actions live here. ─── -->
                    @if($features->kot ?? false)
                    <button @click="sendToKitchen()" :disabled="cart.length === 0 || submitting || holdBlockedByManual() || hasDealItems()" :title="(holdBlockedByManual() || hasDealItems()) ? window.TXT.ti_manual_deals_pay_first_cart : window.TXT.ti_kot_saves_no_payment" class="w-full py-2 rounded-xl text-xs font-bold bg-orange-500 hover:bg-orange-600 text-white disabled:opacity-30 disabled:cursor-not-allowed shadow-sm transition flex items-center justify-center gap-1.5">
                        <span class="text-sm leading-none">🍳</span>
                        <span x-text="submitting ? window.TXT.sending_ellipsis : window.TXT.send_to_kitchen"></span>
                        <kbd class="text-[9px] bg-orange-700/40 px-1.5 py-0.5 rounded font-mono flex-shrink-0">Alt+K</kbd>
                    </button>
                    @endif
                    <div class="grid grid-cols-5 gap-2">
                        @if($uBillScope !== 'pra')
                        <button @click="saveProvisionalDirect()" :disabled="cart.length === 0 || submitting || (!editingBillId && !canProvisional())" :title="(!editingBillId && !canProvisional()) ? window.TXT.ti_provisional_delivery_only : ''" class="col-span-2 min-w-0 py-3 rounded-xl text-xs font-bold text-white bg-amber-500 hover:bg-amber-600 disabled:opacity-30 shadow-sm transition flex items-center justify-center gap-1">
                            <svg x-show="!submitting" class="w-3.5 h-3.5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"/></svg>
                            <svg x-show="submitting" class="w-3.5 h-3.5 flex-shrink-0 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                            <span class="truncate" x-text="editingBillId ? (window.TXT.update_bill_prefix + editingBillNumber) : window.TXT.provisional_word"></span>
                            <kbd class="text-[9px] bg-amber-700/40 px-1.5 py-0.5 rounded font-mono flex-shrink-0">F9</kbd>
                        </button>
                        @endif
                        <button data-video="open-payment" @click="preparePayment()" :disabled="cart.length === 0 || submitting" class="pay-btn-premium btn-ripple {{ $uBillScope !== 'pra' ? 'col-span-3' : 'col-span-5' }} min-w-0 py-3 rounded-xl text-sm font-extrabold text-white disabled:opacity-30">
                            <span class="flex items-center justify-center gap-1.5">
                                <svg x-show="submitting" class="w-4 h-4 flex-shrink-0 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                                <svg x-show="!submitting" class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                                {{ __('pos.pay_rs') }} <span x-text="Number(roundedTotal).toLocaleString()"></span>
                                <kbd x-show="!submitting" class="text-[9px] bg-green-500/30 px-1.5 rounded font-mono flex-shrink-0">F8</kbd>
                            </span>
                        </button>
                    </div>
                </div>
            </div>

            @if($features->tables ?? false)
            {{-- ═══ TABLE BOARD (customer request ×3, owner-approved Jul 2026;
                 owner 26 Jul 2026: strip cart chhota kar rahi thi → board ab ek
                 "TABLE" BUTTON ke andar MODAL mein khulta hai, cart full-size) ═══
                 Slim one-row button below the cart keeps the live pulse (status
                 counts + chalu raqam); click / Alt+B opens the board modal.
                 Tile click opens an ACTION MENU (never a direct action) — View/
                 Edit, Final-with-confirm, KOT resend, Free table — which kills
                 the "anjaane mein bill final" accidents. Same table-status feed
                 as the Select-Table picker (single source, no duplicate system). --}}
            <div class="border-t-2 border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-gray-950 flex-shrink-0">
                <button type="button" @click="tableBoardOpen = true" class="w-full flex items-center gap-2 px-3 py-1.5 hover:bg-gray-100 dark:hover:bg-gray-900 transition" title="{{ __('pos.ti_open_table_board') }}">
                    <svg class="w-3.5 h-3.5 text-teal-700 dark:text-teal-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M5 10v9m14-9v9M4 5h16a1 1 0 011 1v3H3V6a1 1 0 011-1z"/></svg>
                    <span class="text-[11px] font-black text-gray-700 dark:text-gray-300 tracking-wide">{{ __('pos.kot_table_label') }}</span>
                    <span x-show="boardCounts().occupied > 0" class="min-w-[16px] px-1 py-0.5 bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-[9px] rounded-full font-black" x-text="boardCounts().occupied"></span>
                    <span x-show="boardCounts().reserved > 0" class="min-w-[16px] px-1 py-0.5 bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300 text-[9px] rounded-full font-black" x-text="boardCounts().reserved"></span>
                    <span x-show="boardCounts().waiter > 0" class="min-w-[16px] px-1 py-0.5 bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300 text-[9px] rounded-full font-black animate-pulse" x-text="boardCounts().waiter"></span>
                    {{-- 'C' (counter-orders) badge REMOVED (ZFC 5 Aug 2026) — counter
                         orders ab board par nahi dikhte, sirf ghanti panel mein. --}}
                    <span x-show="heldNoTable().length > 0" class="min-w-[16px] px-1 py-0.5 bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300 text-[9px] rounded-full font-black" title="{{ __('pos.ti_held_orders_no_table') }}" x-text="'H' + heldNoTable().length"></span>
                    <span class="flex-1"></span>
                    {{-- Chalti hui raqam — sab khule orders (tables + counter) ka live sum --}}
                    <span x-show="boardOpenTotal() > 0" class="text-[9px] font-bold text-gray-500 dark:text-gray-400 whitespace-nowrap" title="{{ __('pos.ti_tables_running_amount') }}" x-text="'Rs ' + boardOpenTotal().toLocaleString() + window.TXT.running_amount_sfx"></span>
                    <kbd class="text-[8px] bg-gray-200 dark:bg-gray-800 text-gray-500 dark:text-gray-400 px-1 py-0.5 rounded font-mono flex-shrink-0">Alt+B</kbd>
                    <svg class="w-3.5 h-3.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V6a2 2 0 012-2h2m8 0h2a2 2 0 012 2v2m0 8v2a2 2 0 01-2 2h-2M8 20H6a2 2 0 01-2-2v-2"/></svg>
                </button>
            </div>

            {{-- TABLE BOARD MODAL — z-40 so the tile ACTION MENU / FINAL confirm
                 (both z-50) stack ABOVE it. Tile/chip click closes the modal
                 first (cart or menu becomes the focus). ESC yahan tabhi chalta
                 hai jab menu/confirm khule na hon (unka apna ESC pehle hai). --}}
            <div x-show="tableBoardOpen" x-cloak x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-40 flex items-center justify-center p-4" @click.self="tableBoardOpen = false" @keydown.escape.window="if (tableBoardOpen && !boardMenuTable && !boardConfirm && !boardShift && !showPayModal) tableBoardOpen = false">
                <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-lg max-h-[80vh] flex flex-col overflow-hidden" x-transition.scale.90>
                    <div class="p-4 border-b border-gray-100 dark:border-gray-800 flex items-center gap-2">
                        <svg class="w-4 h-4 text-teal-700 dark:text-teal-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M5 10v9m14-9v9M4 5h16a1 1 0 011 1v3H3V6a1 1 0 011-1z"/></svg>
                        <h3 class="text-base font-black text-gray-900 dark:text-white">{{ __('pos.table_board') }}</h3>
                        <span x-show="boardCounts().occupied > 0" class="min-w-[18px] px-1.5 py-0.5 bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-[10px] rounded-full font-black text-center" x-text="boardCounts().occupied"></span>
                        <span x-show="boardCounts().reserved > 0" class="min-w-[18px] px-1.5 py-0.5 bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300 text-[10px] rounded-full font-black text-center" x-text="boardCounts().reserved"></span>
                        <span x-show="boardCounts().waiter > 0" class="min-w-[18px] px-1.5 py-0.5 bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300 text-[10px] rounded-full font-black text-center animate-pulse" x-text="boardCounts().waiter"></span>
                        {{-- 'C' badge REMOVED (ZFC 5 Aug 2026) — counter orders sirf ghanti panel mein. --}}
                        <span x-show="heldNoTable().length > 0" class="min-w-[18px] px-1.5 py-0.5 bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300 text-[10px] rounded-full font-black text-center" title="{{ __('pos.ti_held_orders_no_table') }}" x-text="'H' + heldNoTable().length"></span>
                        <span class="flex-1"></span>
                        <span x-show="boardOpenTotal() > 0" class="text-[11px] font-bold text-gray-500 dark:text-gray-400 whitespace-nowrap" title="{{ __('pos.ti_tables_running_amount') }}" x-text="'Rs ' + boardOpenTotal().toLocaleString() + window.TXT.running_amount_sfx"></span>
                        <button @click="tableBoardOpen = false" class="text-gray-400 hover:text-gray-600 flex-shrink-0"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                    </div>
                    <div class="p-3 overflow-y-auto">
                        <div x-show="!tablesLoading && tablesError && tableFloors.length" class="mb-3 text-xs text-amber-600 dark:text-amber-400" role="status">
                            <p x-text="tableStatusErrorMessage()"></p>
                            <p>{{ __('pos.tables_cached_warning') }}</p>
                            <button type="button" @click="loadTableStatus()" class="mt-1 font-bold underline">{{ __('pos.tables_offline_retry') }}</button>
                        </div>
                        <p x-show="tablesCheckedAt" class="mb-2 text-xs text-gray-500 dark:text-gray-400"><span>{{ __('pos.tables_last_checked') }}</span> <span x-text="tablesCheckedAt ? new Date(tablesCheckedAt).toLocaleTimeString() : ''"></span></p>
                        <template x-if="tableFloors.length === 0">
                            <p class="text-xs text-center py-6" :class="(tablesError && !tablesLoading) ? 'text-amber-600 dark:text-amber-400 font-bold' : 'text-gray-400'" x-text="tablesLoading ? window.TXT.tables_loading_js : (tablesError ? tableStatusErrorMessage() : window.TXT.no_tables_set)"></p>
                        </template>
                        <template x-for="floor in tableFloors" :key="'bf' + floor.name">
                            <div>
                                <p x-show="tableFloors.length > 1" class="text-[10px] font-bold text-gray-400 uppercase mt-1.5 px-1" x-text="floor.name"></p>
                                <div class="grid grid-cols-3 gap-2 mt-1.5">
                                    <template x-for="t in floor.tables" :key="'bt' + t.id">
                                        <button type="button" @click="tableBoardOpen = false; boardTileClick(t)" class="rounded-lg border-2 px-2 py-1.5 text-left transition hover:scale-[1.02]" :class="boardTileClass(t)">
                                            <span class="flex items-center justify-between gap-1">
                                                <span class="text-xs font-black" x-text="'T-' + t.table_number"></span>
                                                <span class="text-[10px] font-bold whitespace-nowrap" :class="boardTileUrgent(t) ? 'animate-pulse' : ''" x-text="(boardTileUrgent(t) ? '⚠ ' : '') + boardTileTime(t)"></span>
                                            </span>
                                            <span class="block text-[10px] truncate font-medium opacity-90" x-text="boardTileSub(t)"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>
                        {{-- Counter Orders (bina table) REMOVED from the board (ZFC + owner,
                             5 Aug 2026): dining board sirf TABLES dikhaye — waiter ke
                             takeaway/delivery orders ab SIRF ghanti (incoming) panel mein
                             milte hain (wahan wahi ATOMIC claim → cart-load path chalta hai). --}}
                        {{-- Held Orders (bina table) — F3 window RETIRED (owner 26 Jul 2026):
                             jo held orders kisi table pe NAHIN hain woh yahan amber chips
                             mein dikhte hain. Click = tiles jaisa ACTION MENU (kabhi direct
                             action nahi). Table waale held orders tiles pe occupied hain. --}}
                        <template x-if="heldNoTable().length > 0">
                            <div class="mt-2.5">
                                <p class="text-[10px] font-bold text-amber-600 dark:text-amber-400 uppercase px-1">{{ __('pos.held_orders_no_table') }}</p>
                                <div class="grid grid-cols-3 gap-2 mt-1.5">
                                    <template x-for="o in heldNoTable()" :key="'bh' + o.id">
                                        <button type="button" @click="tableBoardOpen = false; heldMenu = o" class="rounded-lg border-2 px-2 py-1.5 text-left transition hover:scale-[1.02] border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 text-amber-800 dark:text-amber-200">
                                            <span class="flex items-center justify-between gap-1">
                                                <span class="text-[11px] font-black truncate" x-text="o.order_number"></span>
                                                <span class="text-[10px] font-bold whitespace-nowrap" x-text="'Rs ' + Math.round(o.total_amount || 0).toLocaleString()"></span>
                                            </span>
                                            <span class="block text-[10px] truncate font-medium opacity-90" x-text="(o.customer_name ? o.customer_name + ' • ' : '') + ((o.items || []).length) + window.TXT.sfx_items"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
            @endif
            {{-- closes .tn-cart-side --}}
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════
         PAY MODAL — Final payment ONLY (Cash / Card → PRA submit).
         Provisional save is now a SEPARATE button + F9 shortcut
         in the right sidebar (no modal, no checkbox, no key conflict).
         ═══════════════════════════════════════════════════════════════ -->
    {{-- x-effect close branch: clear payingHeldOrderId whenever the modal is dismissed
         (ESC / click-away / Cancel). Without this a cancelled held-order payment left the
         stale id behind and the NEXT normal cart sale silently routed to payHeldOrderDirect
         for that old held order (processPayment checks payingHeldOrderId first). --}}
    <div x-show="showPayModal" x-cloak x-transition.opacity x-effect="if (showPayModal) { submitting = false; saveAsProvisional = false; payMethodIndex = (payPreselect === 1 ? 1 : 0); payPreselect = null; cashReceived = ''; payPrintReceipt = billPrintDefault(payModalOrderType()); } else if (!submitting) { payingHeldOrderId = null; payPrintReceipt = billPrintDefault(orderType); }" class="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="showPayModal = false">
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" x-transition.scale.90>
            <div class="p-5 text-center border-b border-gray-100 dark:border-gray-800">
                <h3 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('pos.payment') }}</h3>
                <span hidden x-effect="loadCheckoutOnlineQuote(showPayModal && payingOrderAwaitingOnline() ? checkoutOnlineOrderId() : null)"></span>
                {{-- Item #8 (owner, Jul 2026): held/dine-in orders pay with an EMPTY cart, so
                     the cart-based roundedTotal showed Rs. 0 here. payModalTotal switches to a
                     method-aware estimate computed from the held order itself (server total
                     from payOrder stays authoritative on the receipt). --}}
                <p x-show="!payingOrderAwaitingOnline()" class="text-3xl font-extrabold mt-2 text-purple-600 dark:text-purple-400" x-text="'Rs. ' + Number(payModalTotal).toLocaleString()"></p>
                <label x-show="payModalHasDelivery && historicalMixedPayment()" class="block text-sm font-semibold mt-2">{{ __('pos.fulfill_collection') }}<select data-pay-delivery-collection :value="deliveryCollectionMode || (payModalOrderType() === 'delivery' ? 'rider' : 'counter')" @change="deliveryCollectionMode = $event.target.value; cashReceived = ''" class="mt-1 w-full rounded text-sm text-gray-900"><option value="counter">{{ __('pos.fulfill_paid_counter') }}</option><option value="rider">{{ __('pos.fulfill_rider_cash') }}</option></select></label>
                <div x-show="payModalRiderCash > 0" class="text-sm mt-2 space-y-1" data-payment-collection-summary><p><span>{{ __('pos.fulfill_counter_amount') }}</span> <strong x-text="'Rs. ' + payModalCounterCash.toLocaleString()"></strong></p><p><span>{{ __('pos.fulfill_rider_amount') }}</span> <strong x-text="'Rs. ' + payModalRiderCash.toLocaleString()"></strong></p></div>
                <p x-show="!payingOrderAwaitingOnline() && !payingHeldOrderId && Math.abs(roundOff) > 0.001" class="text-[10px] text-gray-400 mt-0.5" x-text="(roundOff >= 0 ? window.TXT.rounded_up_by : window.TXT.rounded_down_by) + 'Rs. ' + Math.abs(roundOff).toFixed(2)"></p>
                {{-- Card-save mode: live bachat hint — total above is method-aware. --}}
                <p x-show="!payingOrderAwaitingOnline() && modalCardSaving > 0" x-cloak class="text-[11px] font-bold text-emerald-600 dark:text-emerald-400 mt-1" x-text="payMethodIndex === 1 ? (window.TXT.card_discount_rs + Number(modalCardSaving).toLocaleString() + window.TXT.savings_suffix) : (window.TXT.card_pay_rs_prefix + Number(modalCardSaving).toLocaleString() + window.TXT.saved_amount_sfx)"></p>
                <p x-show="stockError" class="text-xs text-red-500 mt-2 bg-red-50 dark:bg-red-900/20 p-2 rounded-lg" x-text="stockError"></p>
                <p x-show="submitting" class="text-xs text-purple-500 mt-2">{{ __('pos.processing_payment') }}</p>
            </div>
            {{-- Delivery Riders: rider picker REMOVED from the pay modal (owner, 20 Jul 2026)
                 — rider assignment now happens ONLY on the /pos/deliveries board after
                 payment; cash bills enter the rider khata the moment a rider is assigned. --}}
            <div x-show="!payingOrderAwaitingOnline()" class="p-4 grid grid-cols-2 gap-3">
                <div class="col-span-2 border rounded p-2 space-y-2" data-staff-discount-panel>
                    <a href="{{ route('pos.staff-discounts') }}" target="_blank" rel="noopener" class="underline text-xs">{{ __('pos.sale_staff_requests_settings') }}</a>
                    <button type="button" x-show="!staffDiscount" @click="openStaffDiscount()" :disabled="!cart.length || submitting" class="border rounded p-2 text-sm">{{ __('pos.sale_staff_request_discount') }}</button>
                    <template x-if="staffDiscount"><div class="space-y-2">
                        <select aria-label="Employee" x-model="staffDiscount.employee_id" :disabled="!!staffDiscountRequest" class="w-full"><option value="">{{ __('pos.sale_staff_choose_employee') }}</option><template x-for="person in staffDiscountEmployees" :key="person.id"><option :value="person.id" x-text="person.name"></option></template></select>
                        <select aria-label="{{ __('pos.sale_staff_kind') }}" x-model="staffDiscount.kind" :disabled="!!staffDiscountRequest"><option value="staff">Staff</option><option value="family">Family</option></select>
                        <input aria-label="{{ __('pos.sale_staff_reason') }}" x-model="staffDiscount.reason" :disabled="!!staffDiscountRequest" maxlength="500" placeholder="Reason" class="w-full">
                        <select aria-label="{{ __('pos.sale_staff_discount_type') }}" x-model="discountType" @change="recalcDiscount()" :disabled="!!staffDiscountRequest"><option value="percentage">Percent</option><option value="amount">Rupees</option></select>
                        <input aria-label="{{ __('pos.sale_staff_discount_value') }}" type="number" min="0.01" step="0.01" x-model.number="discountValue" @input="recalcDiscount()" :disabled="!!staffDiscountRequest" class="w-28">
                        <p class="text-xs">{{ __('pos.sale_staff_payment_hint') }}</p>
                        <button type="button" x-show="staffDiscountRequest" @click="checkStaffApproval()" class="border rounded p-2">{{ __('pos.sale_staff_check_approval') }}</button>
                        <span x-text="staffDiscountRequest ? ('#' + staffDiscountRequest.id + ': ' + staffDiscountRequest.status) : ''"></span>
                        <button type="button" x-show="!staffDiscountRequest" @click="staffDiscount=null; discountValue=0" class="border rounded p-2">{{ __('pos.sale_staff_cancel_proposal') }}</button>
                    </div></template>
                </div>
                <button data-video="cash-payment" @click="payMethodIndex = 0; processPayment('cash')" :disabled="submitting" :class="payMethodIndex === 0 ? 'ring-2 ring-green-500 ring-offset-2 dark:ring-offset-gray-900 scale-105 shadow-sm border-green-400' : ''" class="py-4 rounded-xl text-center border-2 transition disabled:opacity-50 bg-green-50 dark:bg-green-900/20 border-green-200 dark:border-green-800 hover:bg-green-100 hover:border-green-400">
                    <svg x-show="submitting" class="w-8 h-8 mx-auto mb-1 animate-spin text-green-600" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                    <svg x-show="!submitting" class="w-8 h-8 mx-auto mb-1 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    <span class="text-sm font-bold text-green-700 dark:text-green-400" x-text="submitting ? window.TXT.processing_ellipsis : window.TXT.cash_title"></span>
                    <span class="block text-lg font-black tabular-nums text-green-700 dark:text-green-300" x-text="'Rs. ' + paymentAmountFor('cash').toLocaleString()"></span>
                    <span class="block text-[10px] font-semibold mt-0.5 text-green-600/60" x-text="(taxInclusive ? window.TXT.incl_tax_prefix : window.TXT.tax_colon) + (taxRules['cash'] || 16) + '%'"></span>
                    <kbd x-show="!submitting" class="block mt-0.5 text-[9px] font-mono text-green-500/60">{{ __('pos.press_1') }}</kbd>
                </button>
                <button @click="payMethodIndex = 1; processPayment('card')" :disabled="submitting" :class="payMethodIndex === 1 ? 'ring-2 ring-blue-500 ring-offset-2 dark:ring-offset-gray-900 scale-105 shadow-sm border-blue-400' : ''" class="py-4 rounded-xl text-center border-2 transition disabled:opacity-50 bg-blue-50 dark:bg-blue-900/20 border-blue-200 dark:border-blue-800 hover:bg-blue-100 hover:border-blue-400">
                    <svg x-show="submitting" class="w-8 h-8 mx-auto mb-1 animate-spin text-blue-600" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                    <svg x-show="!submitting" class="w-8 h-8 mx-auto mb-1 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                    <span class="text-sm font-bold text-blue-700 dark:text-blue-400" x-text="submitting ? window.TXT.processing_ellipsis : window.TXT.card_title"></span>
                    <span class="block text-lg font-black tabular-nums text-blue-700 dark:text-blue-300" x-text="'Rs. ' + paymentAmountFor('card').toLocaleString()"></span>
                    <span class="block text-[10px] font-semibold mt-0.5 text-blue-600/60" x-text="(taxInclusive ? window.TXT.incl_tax_prefix : window.TXT.tax_colon) + (taxRules['debit_card'] || taxRules['card'] || 8) + '%' + (modalCardSaving > 0 ? ' • Save Rs. ' + Number(modalCardSaving).toLocaleString() : '')"></span>
                    <kbd x-show="!submitting" class="block mt-0.5 text-[9px] font-mono text-blue-500/60">{{ __('pos.press_2') }}</kbd>
                </button>
            </div>
            <div x-show="payingOrderAwaitingOnline()" class="p-4">
                <div class="mb-3 rounded-xl border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/20 px-3 py-2 text-xs">
                    <div class="flex justify-between font-black text-indigo-700 dark:text-indigo-300"><span>{{ __('pos.online_amount_label') }}</span><span x-text="checkoutOnlineAmountText"></span></div>
                    <div class="flex justify-between mt-1 font-bold text-amber-700 dark:text-amber-300"><span>{{ __('pos.remaining_amount_label') }}</span><span x-text="checkoutOnlineAmountText"></span></div>
                    <p class="mt-1 text-[10px] font-black uppercase tracking-wide text-indigo-600 dark:text-indigo-300">{{ __('pos.online_payment_pending_status') }}</p>
                </div>
                <button x-show="checkoutOnlineQuote?.error" type="button" @click="loadCheckoutOnlineQuote(checkoutOnlineOrderId())" class="mb-2 w-full rounded-lg border border-red-200 px-3 py-2 text-xs font-bold text-red-700 dark:text-red-300">{{ __('pos.online_quote_retry') }}</button>
                <button @click="confirmAwaitedPayment()" :disabled="submitting || checkoutOnlineAmount === null" class="w-full py-4 rounded-xl text-sm font-black text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 transition">{{ __('pos.confirm_online_received') }}</button>
            </div>
            {{-- Cash Received / Wapsi (owner request, Jul 2026): optional input — cashier
                 types the note customer gave; big green "Wapas dein" shows the change.
                 CASH only (hidden when Card highlighted). Soft warning if under-paid —
                 never blocks. data-cash-input keyboard guard: digits type, Enter pays cash.
                 Aug 2026 (owner): per-company OPT-IN via companies.pos_cash_received_enabled
                 (default OFF, switch at POS Customize); column rides posConfigRev so
                 cached offline screens refresh when a company flips it. --}}
            @if(!empty($company->pos_cash_received_enabled))
            <div x-show="payMethodIndex === 0 && !payingOrderAwaitingOnline()" class="px-4 pb-2" @click.stop>
                <div class="flex items-center gap-2">
                    <input type="text" inputmode="decimal" x-model="cashReceived" data-cash-input
                        autocomplete="off" name="pos_cash_received_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                        placeholder="{{ __('pos.ph_cash_received') }}"
                        class="flex-1 min-w-0 text-sm font-bold bg-green-50/60 dark:bg-green-900/10 border border-green-200 dark:border-green-900/40 rounded-lg px-2.5 py-2 text-gray-800 dark:text-gray-200 focus:ring-green-400 placeholder-gray-400">
                    <template x-for="amt in [500, 1000, 5000]" :key="amt">
                        <button type="button" @click="cashReceived = String(amt)" class="px-2.5 py-2 rounded-lg text-xs font-bold bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300 hover:bg-green-100 dark:hover:bg-green-900/30 transition" x-text="amt >= 1000 ? (amt/1000) + 'k' : amt"></button>
                    </template>
                </div>
                <p x-show="parseFloat(cashReceived) - payModalCounterCash > 0.001" x-cloak class="mt-1.5 text-center text-base font-black text-green-600 dark:text-green-400" x-text="window.TXT.change_rs_prefix + Math.round(parseFloat(cashReceived) - payModalCounterCash).toLocaleString()"></p>
                <p x-show="cashReceived !== '' && parseFloat(cashReceived) > 0 && payModalCounterCash - parseFloat(cashReceived) > 0.001" x-cloak class="mt-1.5 text-center text-[11px] font-bold text-amber-600 dark:text-amber-400" x-text="window.TXT.short_by_rs + Math.round(payModalCounterCash - parseFloat(cashReceived)).toLocaleString() + window.TXT.more_needed_sfx"></p>
            </div>
            @endif
            {{-- Bill note (owner, 26 Jul 2026): per-item note inputs removed from cart rows —
                 THIS is now the single note surface, at final-bill time. Bound to kitchenNotes
                 which already rides every payload (sale/hold/update/offline). data-pay-note
                 keyboard guard in the modal handler stops 1/2/Enter shortcuts while typing. --}}
            <div class="px-4 pb-2" @click.stop>
                <textarea x-model="kitchenNotes" data-pay-note rows="2"
                    autocomplete="off" name="pos_bill_note_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                    placeholder="{{ __('pos.ph_bill_note_multi') }}"
                    class="w-full text-xs bg-amber-50/60 dark:bg-amber-900/10 border border-amber-100 dark:border-amber-900/30 rounded-lg px-2.5 py-1.5 text-gray-700 dark:text-gray-300 focus:ring-amber-400 placeholder-gray-400 resize-y"></textarea>
                    @include('pos.partials.kot-note-status')
            </div>
            {{-- Task 514: per-bill receipt auto-print choice (default = company setting;
                 unticked = SIRF is bill ki receipt auto-print skip — KOT/PRA/popup untouched). --}}
            <div class="px-4 pb-1" @click.stop>
                <label class="flex items-center gap-2 text-[11px] text-gray-600 dark:text-gray-300 cursor-pointer select-none">
                    <input type="checkbox" x-model="payPrintReceipt" class="w-4 h-4 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                    <span>{{ __('pos.final_print_receipt') }}</span>
                </label>
            </div>
            <div class="px-4 pb-0.5">
                <p class="text-center text-[10px] text-gray-400 dark:text-gray-500 font-medium">{{ __('pos.use_word') }} <kbd class="px-1 font-mono text-gray-500 dark:text-gray-400">&larr;</kbd> <kbd class="px-1 font-mono text-gray-500 dark:text-gray-400">&rarr;</kbd> {{ __('pos.choose_to_confirm') }}</p>
            </div>
            <div class="p-4 pt-2">
                <button @click="showPayModal = false" :disabled="submitting" class="w-full py-2.5 rounded-xl text-sm font-semibold text-gray-500 hover:text-gray-700 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 transition disabled:opacity-50">{{ __('pos.cancel') }} <span class="text-[9px] text-gray-400 font-mono ml-1">ESC</span></button>
            </div>
        </div>
    </div>

    @if($features->tables)
    <div x-show="showTablePicker" x-cloak x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="closeTablePicker()">
        {{-- Pizza Master feedback (Jul 2026): bara "chart" layout — saari tables ek
             nazar mein (max-w-md → max-w-3xl, 3 → up-to-6 columns). --}}
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-3xl max-h-[85vh] overflow-hidden" x-transition.scale.90>
            <div class="p-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('pos.select_table') }}</h3>
                    <p class="text-[10px] text-gray-400 mt-0.5">{{ __('pos.order_type_keyboard_hint') }}</p>
                </div>
                <button @click="closeTablePicker()" class="text-gray-400 hover:text-gray-600"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
            </div>
            {{-- Select-Table picker (Dine-In, Jul 2026): LIVE floors + tables, refreshed on every open via
                 /pos/restaurant/api/table-status. Green=free, amber=reserved, red=occupied.
                 Selecting a table RESERVES it server-side (race-safe) before it sticks. --}}
            <div class="p-4 max-h-[65vh] overflow-y-auto">
                <p x-show="tablesCheckedAt" class="mb-2 text-xs text-gray-500 dark:text-gray-400"><span>{{ __('pos.tables_last_checked') }}</span> <span x-text="tablesCheckedAt ? new Date(tablesCheckedAt).toLocaleTimeString() : ''"></span></p>
                <template x-if="tablesLoading && tableFloors.length === 0">
                    <p class="text-center text-sm text-gray-400 py-6">{{ __('pos.loading_tables') }}</p>
                </template>
                <template x-if="!tablesLoading && tableFloors.length === 0 && !tablesError">
                    <p class="text-center text-sm text-gray-400 py-6">{{ __('pos.no_tables_configured') }}</p>
                </template>
                {{-- Rabta toot jaye to sach: tables "configure nahi" nahi hain, load nahi ho sakeen. --}}
                <template x-if="!tablesLoading && tablesError">
                    <div class="text-center py-6">
                        <p role="status" class="text-sm font-bold text-amber-600 dark:text-amber-400" x-text="tableStatusErrorMessage()"></p>
                        <p x-show="tableFloors.length" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('pos.tables_cached_warning') }}</p>
                        <button type="button" @click="loadTableStatus()" class="mt-3 px-4 py-2 rounded-xl bg-amber-500 text-white text-sm font-bold">{{ __('pos.tables_offline_retry') }}</button>
                    </div>
                </template>
                <template x-for="floor in tableFloors" :key="floor.name">
                    <div class="mb-3">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 mb-1.5" x-text="floor.name"></p>
                        <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2">
                            <template x-for="t in floor.tables" :key="t.id">
                                {{-- Table-se-Bill (Jul 2026): occupied table WITH a waiting waiter
                                     order = clickable purple "Order Tayyar" card (claim + load to
                                     cart). 26 Jul 2026 (owner item 5): occupied WITHOUT waiter order
                                     ab bhi clickable — board ACTION MENU khulta hai (view/final/shift)
                                     — magar sirf jab cart KHALI ho. ZFC (3 Aug 2026): bhara cart ab
                                     DISABLED button NAHI — chup-chaap dead tile se cashier samjha
                                     table hamesha ke liye PHANS gaya; ab click chalta hai aur
                                     selectTable() hint deta hai (view-only rule barqarar). --}}
                                <button data-video="counter-table" @click="selectTable(t)" class="py-3 px-2 rounded-xl text-center border-2 transition"
                                    :class="(incomingForTable(t) ? 'border-purple-400 bg-purple-50 dark:bg-purple-900/20 hover:border-purple-500 hover:scale-105' : (t.status === 'occupied' ? (cart.length > 0 ? 'border-red-300 bg-red-50 dark:bg-red-900/20 cursor-not-allowed' : 'border-red-300 bg-red-50 dark:bg-red-900/20 hover:border-red-500 hover:scale-105') : (t.status === 'reserved' ? 'border-amber-300 bg-amber-50 dark:bg-amber-900/20 hover:border-amber-400 hover:scale-105' : 'border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 hover:border-purple-400 hover:scale-105'))) + (tablePickerFlat()[tablePickerIndex]?.id === t.id ? ' ring-2 ring-emerald-500 ring-offset-1 dark:ring-offset-gray-900' : '')">
                                    {{-- Top-view table + chairs diagram (color = status) --}}
                                    <svg viewBox="0 0 48 48" class="w-8 h-8 mx-auto mb-1" :class="incomingForTable(t) ? 'text-purple-500' : (t.status === 'occupied' ? 'text-red-500' : (t.status === 'reserved' ? 'text-amber-500' : 'text-green-500 dark:text-green-400'))" fill="currentColor" aria-hidden="true">
                                        <rect x="17" y="1.5" width="14" height="7" rx="3"/>
                                        <rect x="17" y="39.5" width="14" height="7" rx="3"/>
                                        <rect x="1.5" y="17" width="7" height="14" rx="3"/>
                                        <rect x="39.5" y="17" width="7" height="14" rx="3"/>
                                        <circle cx="24" cy="24" r="13"/>
                                        <circle cx="24" cy="24" r="8.5" fill="#fff" fill-opacity="0.35"/>
                                    </svg>
                                    <p class="text-sm font-bold" :class="incomingForTable(t) ? 'text-purple-700 dark:text-purple-300' : (t.status === 'occupied' ? 'text-red-600' : 'text-gray-900 dark:text-white')" x-text="'T-' + t.table_number"></p>
                                    <template x-if="incomingForTable(t)">
                                        <span>
                                            {{-- ZFC issue #10b: "Order Tayyar" misled — order is only PUNCHED, not ready. --}}
                                            <span class="inline-block text-[9px] font-bold text-white bg-purple-600 rounded-full px-1.5 py-px animate-pulse">{{ __('pos.new_order') }}</span>
                                            <span class="block text-[9px] text-purple-600 dark:text-purple-300 font-medium truncate" x-text="incomingForTable(t).waiter + ' • Rs ' + Math.round(incomingForTable(t).total_amount).toLocaleString()"></span>
                                             <span class="block text-[9px] text-purple-500 dark:text-purple-300 font-bold" x-text="elapsedSince(incomingForTable(t).created_at || t.occupied_since)"></span>
                                        </span>
                                    </template>
                                    <template x-if="!incomingForTable(t)">
                                        <span>
                                            {{-- ZFC (31 Aug 2026): counter par punch kiye gaye order ki RAKAM
                                                 is tile par ghayab thi — sirf "Occupied • 5m" dikhta tha, jabke
                                                 waiter order saaf "naam • Rs 400" dikhata hai. Table Board ka
                                                 tile (boardTileSub) hamesha rakam dikhata raha, is liye do
                                                 surfaces aapas mein mutazad thay aur cashier ko har table
                                                 kholni parti thi. Ab dono ek hi formula par hain. --}}
                                            <p x-show="!t.order" class="text-[10px] text-gray-400" x-text="t.seats + window.TXT.sfx_seats"></p>
                                            <span x-show="t.order" class="block text-[9px] font-bold text-red-600 dark:text-red-300 truncate" x-text="tableOrderLine(t)"></span>
                                            <span x-show="t.status === 'occupied'" class="text-[9px] text-red-500 font-medium" x-text="window.TXT.occupied_word + (elapsedSince(t.occupied_since) ? ' • ' + elapsedSince(t.occupied_since) : '')"></span>
                                            <span x-show="t.status === 'reserved'" class="text-[9px] text-amber-600 font-medium" x-text="window.TXT.reserved_word + (elapsedSince(t.locked_at) ? ' • ' + elapsedSince(t.locked_at) : '')"></span>
                                        </span>
                                    </template>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>
                {{-- Counter Orders (bina table) REMOVED from the picker (ZFC + owner,
                     5 Aug 2026): "Select Table" sirf tables ke liye hai — waiter ke
                     takeaway/delivery orders SIRF ghanti (incoming) panel mein dikhte
                     hain, wahan se wahi atomic claim → cart-load path chalta hai. --}}
            </div>
        </div>
    </div>

    <div x-show="cashierConflict" x-cloak data-video="cashier-conflict" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4">
        <section role="dialog" aria-modal="true" aria-label="{{ __('pos.cashier_handoff_title') }}" class="w-full max-w-sm rounded-2xl bg-white dark:bg-gray-900 p-5 shadow-xl space-y-3">
            <h2 class="font-bold text-lg">{{ __('pos.cashier_handoff_title') }}</h2>
            <p class="text-sm">{{ __('pos.cashier_handoff_assigned') }}: <strong x-text="cashierConflict?.assigned_cashier || '#' + cashierConflict?.assigned_cashier_id"></strong></p>
            <p class="text-sm">{{ __('pos.cashier_handoff_help') }}</p>
            @if(auth('pos')->user()->isPosAdmin())
            <label class="block text-sm">{{ __('pos.cashier_handoff_target') }}
                <select data-video="handoff-cashier" x-model="handoffCashierId" :disabled="handoffBusy" class="mt-1 w-full rounded-lg border p-2 dark:bg-gray-800">
                    <option value="">{{ __('pos.cashier_handoff_choose') }}</option>
                    <template x-for="cashier in (cashierConflict?.cashiers || [])" :key="cashier.id">
                        <option :value="cashier.id" x-text="cashier.name" :disabled="Number(cashier.id) === Number(cashierConflict?.assigned_cashier_id)"></option>
                    </template>
                </select>
            </label>
            <p class="text-xs">{{ __('pos.cashier_handoff_confirm') }}</p>
            <button data-video="handoff-confirm" @click="transferCashier()" :disabled="handoffBusy || !handoffCashierId" class="w-full rounded-lg bg-purple-600 text-white p-2 disabled:opacity-50">{{ __('pos.cashier_handoff_transfer') }}</button>
            @endif
            <p x-show="handoffError" x-text="handoffError" role="alert" class="text-sm text-red-600"></p>
            <button data-video="handoff-close" @click="cashierConflict = null" :disabled="handoffBusy" class="w-full rounded-lg border p-2">{{ __('pos.close') }}</button>
        </section>
    </div>

    {{-- ═══ TABLE BOARD ACTION MENU (Jul 2026) ═══
         Tile click NEVER acts directly — this menu is the single control hub
         for a table: View/Edit (recall to cart), Final (confirm modal), KOT
         resend, Free/Cancel. Waiter orders go through the ATOMIC claim first
         (invariant) and are never Free-able from here. --}}
    <div x-show="boardMenuTable" x-cloak x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="boardMenuTable = null" @keydown.escape.window="if (boardShift) { boardShift = null; } else if (boardConfirm) { boardConfirm = null; } else if (boardMenuTable) { boardMenuTable = null; }">
        <template x-if="boardMenuTable">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-xs overflow-hidden" x-transition.scale.90>
                <div class="p-4 border-b border-gray-100 dark:border-gray-800 flex items-start gap-3">
                    <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0" :class="boardIsWaiter(boardMenuTable) ? 'bg-purple-100 dark:bg-purple-900/30 text-purple-600' : (boardMenuTable.status === 'occupied' ? 'bg-red-100 dark:bg-red-900/30 text-red-600' : (boardMenuTable.status === 'reserved' ? 'bg-amber-100 dark:bg-amber-900/30 text-amber-600' : 'bg-green-100 dark:bg-green-900/30 text-green-600'))">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M5 10v9m14-9v9M4 5h16a1 1 0 011 1v3H3V6a1 1 0 011-1z"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-black text-gray-900 dark:text-white" x-text="'T-' + boardMenuTable.table_number"></p>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate" x-text="boardMenuSummary()"></p>
                         <template x-if="boardMenuTable.order">
                             <div class="mt-1 flex flex-wrap gap-1">
                                 <span class="text-[9px] font-black px-1.5 py-0.5 rounded bg-cyan-100 text-cyan-700 dark:bg-cyan-900/40 dark:text-cyan-300 uppercase" x-text="orderTypeName(boardMenuTable.order.order_type)"></span>
                                 <span class="text-[9px] font-black px-1.5 py-0.5 rounded" :class="boardMenuTable.order.online_payment_awaited_at ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'" x-text="boardMenuTable.order.online_payment_awaited_at ? window.TXT.payment_online_pending : window.TXT.payment_unpaid"></span>
                             </div>
                         </template>
                    </div>
                    <button @click="boardMenuTable = null" class="text-gray-400 hover:text-gray-600 flex-shrink-0"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                </div>
                <div class="p-3 space-y-2">
                    <template x-if="!boardMenuTable.order && boardMenuTable.status === 'available'">
                        <button @click="boardReserve()" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-white bg-teal-600 hover:bg-teal-700 disabled:opacity-40 transition">{{ __('pos.new_order_reserve_table') }}</button>
                    </template>
                    <template x-if="boardMenuTable.order">
                        <div class="space-y-2">
                            {{-- Items list (Pizza Master feedback, Jul 2026): popup mein dikhna
                                 chahiye ke table par KYA laga hua hai — lazy-fetched on open. --}}
                            <div class="max-h-36 overflow-y-auto rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-100 dark:border-gray-800 px-3 py-2">
                                <template x-if="boardMenuItems === null">
                                    <p class="text-[11px] text-gray-400 text-center py-1">{{ __('pos.items_loading') }}</p>
                                </template>
                                <template x-if="Array.isArray(boardMenuItems) && boardMenuItems.length === 0">
                                    <p class="text-[11px] text-gray-400 text-center py-1">{{ __('pos.no_items_found') }}</p>
                                </template>
                                <template x-for="(it, idx) in (Array.isArray(boardMenuItems) ? boardMenuItems : [])" :key="idx">
                                    <div class="flex items-start justify-between gap-2 py-1">
                                        <span class="min-w-0 flex-1 text-sm font-bold leading-snug text-gray-800 dark:text-gray-200 break-words" x-text="(parseFloat(it.quantity) || 1) + ' × ' + it.item_name"></span>
                                        <span class="text-sm font-extrabold tabular-nums text-gray-700 dark:text-gray-300 flex-shrink-0 whitespace-nowrap" x-text="'Rs ' + Math.round(parseFloat(it.subtotal ?? 0) || ((parseFloat(it.quantity)||1) * (parseFloat(it.unit_price)||0))).toLocaleString()"></span>
                                    </div>
                                </template>
                            </div>
                            <template x-if="boardOnlineQuote && boardOnlineQuote.error">
                                <button type="button" @click="loadBoardOnlineQuote(boardMenuTable)"
                                    class="w-full rounded-lg border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/20 px-3 py-2 text-[11px] font-bold text-red-700 dark:text-red-300">
                                    {{ __('pos.online_quote_retry') }}
                                </button>
                            </template>
                             <template x-if="boardMenuTable.order.online_payment_awaited_at">
                                 <div class="rounded-xl border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/20 px-3 py-2 text-xs">
                                     <div class="flex justify-between gap-3 font-black text-indigo-700 dark:text-indigo-300"><span>{{ __('pos.online_amount_label') }}</span><span x-text="boardOnlineQuoteText()"></span></div>
                                     <div class="flex justify-between gap-3 mt-1 font-bold text-amber-700 dark:text-amber-300"><span>{{ __('pos.remaining_amount_label') }}</span><span x-text="boardOnlineQuoteText()"></span></div>
                                     <p class="mt-1 text-[10px] font-black uppercase tracking-wide text-indigo-600 dark:text-indigo-300">{{ __('pos.online_payment_pending_status') }}</p>
                                 </div>
                             </template>
                            <button @click="boardViewEdit()" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-purple-700 dark:text-purple-300 bg-purple-50 dark:bg-purple-900/20 border border-purple-200 dark:border-purple-800 hover:bg-purple-100 disabled:opacity-40 transition" x-text="boardBusy ? window.TXT.loading_generic : (boardMenuTable.order.source === 'waiter' ? window.TXT.add_items : window.TXT.open_edit_bill)"></button>
                            {{-- Proof Bill (Pizza Master feedback, Jul 2026): customer ko bill
                                 dikhana ho to FINAL kiye BAGHAIR parchi — koi invoice nahi banta. --}}
                            <button @click="boardProofBill('cash')" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 hover:bg-blue-100 disabled:opacity-40 transition">{{ __('pos.sale_proof_cash') }}</button>
                            <button @click="boardProofBill('card')" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 hover:bg-blue-100 disabled:opacity-40 transition">{{ __('pos.sale_proof_card') }}</button>
                            {{-- ONLINE ADAIGI (owner, 26 Aug 2026): dine-in table kehta hai
                                 "online bhej deta hoon" — nishan lagao, proof bill khud
                                 ONLINE likh dega aur bill tasdeeq ke baghair final nahi
                                 hoga. Proof Bill ke UPAR nahi, saath rakha hai taake
                                 cashier pehle nishan lagaye phir parchi nikale. --}}
                            {{-- A marked table must not make the cashier first Open/Edit Bill
                                 just to acknowledge the transfer. This deliberately starts the
                                 same server-gated finalisation path as Final: it receives the
                                 422 gate, then reuses onlineConfirm to post the confirmation. --}}
                            <template x-if="boardMenuTable.order.online_payment_awaited_at">
                                <button @click="boardOnlinePayment()" :disabled="boardBusy || !boardOnlineQuoteReady()" class="w-full py-3 rounded-xl text-sm font-black text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40 transition shadow-sm" x-text="window.TXT.online_payment_prefix + boardOnlineQuoteText()"></button>
                            </template>
                            <template x-if="!boardMenuTable.order.online_payment_awaited_at">
                                <button @click="toggleOnlinePayment(boardMenuTable.order, true)" :disabled="boardBusy || onlineMarkBusy === boardMenuTable.order.id || !boardOnlineQuoteReady()"
                                        class="w-full py-2.5 px-3 rounded-xl text-sm font-bold border transition disabled:opacity-40 text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-900/20 border-indigo-200 dark:border-indigo-800 hover:bg-indigo-100 flex items-center justify-between gap-3">
                                    <span><span>&#128179;</span> <span>{{ __('pos.online_mark_btn') }}</span></span>
                                    <span class="font-black tabular-nums whitespace-nowrap" x-text="boardOnlineQuoteText()"></span>
                                </button>
                            </template>
                            <button x-show="!boardMenuTable.order.online_payment_awaited_at" @click="boardAskFinal()" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-extrabold text-white bg-green-600 hover:bg-green-700 disabled:opacity-40 transition" x-text="window.TXT.make_final_rs_prefix + Math.round(boardMenuTable.order.total_amount).toLocaleString()"></button>
                            {{-- Task 1379: reprint gate — see $canKotReprint. --}}
                            @if((($features->kot ?? false) || ($features->kitchen ?? false)) && $canKotReprint)
                            <button x-show="boardMenuTable.order.kot_sent_at" @click="boardResendKot()" :disabled="boardBusy" class="w-full py-2 rounded-xl text-xs font-bold text-orange-700 dark:text-orange-300 bg-orange-50 dark:bg-orange-900/20 border border-orange-200 dark:border-orange-800 hover:bg-orange-100 disabled:opacity-40 transition">{{ __('pos.kot_resend_btn') }}</button>
                            @endif
                            {{-- Task 753 MISSED-DELTA RECOVERY: akhri add-on (delta) KOT ka reprint —
                                 physical print fail par slip wapas nikalne ka rasta.
                                 Owner 25 Aug 2026: ab yeh apne alag switch par hai. --}}
                            @if((($features->kot ?? false) || ($features->kitchen ?? false)) && $canKotLastAddon)
                            <button x-show="boardMenuTable.order.kot_sent_at" @click="boardLastKot()" :disabled="boardBusy" title="{{ __('pos.ti_kot_last_addon') }}" class="w-full py-2 rounded-xl text-xs font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 hover:bg-amber-100 disabled:opacity-40 transition">{{ __('pos.kot_last_addon_btn') }}</button>
                            @endif
                            {{-- Table Shift (owner batch, 26 Jul 2026): har role, sirf
                                 KHALI table par, timer continue, KOT reprint NAHI. --}}
                            <button @click="boardAskShift()" :disabled="boardBusy" class="w-full py-2 rounded-xl text-xs font-bold text-teal-700 dark:text-teal-300 bg-teal-50 dark:bg-teal-900/20 border border-teal-200 dark:border-teal-800 hover:bg-teal-100 disabled:opacity-40 transition">&#8644; Table Badlein (Shift)</button>
                            {{-- Task #409 (owner, 10 Aug 2026): waiter orders are now cancellable
                                 HERE too — same warning modal + soft-cancel endpoint as cashier
                                 orders. The old "cancel from waiter/admin side only" note lied:
                                 no such cancel existed anywhere. --}}
                            <button x-show="canOrderCancel" @click="boardFree()" :disabled="boardBusy" class="w-full py-2 rounded-xl text-xs font-bold text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 hover:bg-red-100 disabled:opacity-40 transition">{{ __('pos.order_cancel_table_free') }}</button>
                        </div>
                    </template>
                    <template x-if="!boardMenuTable.order && boardMenuTable.status === 'reserved'">
                        <button @click="boardFree()" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-300 dark:border-amber-700 hover:bg-amber-100 disabled:opacity-40 transition">{{ __('pos.end_reservation_free_table') }}</button>
                    </template>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══ TABLE BOARD FINAL CONFIRM (Jul 2026) ═══
         The anti-"anjaane mein final" step: table + amount shown big, then an
         explicit CASH/CARD choice. Menu closes before this opens (no overlap). --}}
    <div x-show="boardConfirm" x-cloak x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="if (!boardBusy) boardConfirm = null">
        <template x-if="boardConfirm">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" x-transition.scale.90>
                <div class="p-5 text-center border-b border-gray-100 dark:border-gray-800">
                    <p class="text-xs font-bold text-gray-400 uppercase tracking-wide">{{ __('pos.bill_will_be_final') }}</p>
                    <p class="text-2xl font-black text-gray-900 dark:text-white mt-1" x-text="'T-' + boardConfirm.table.table_number"></p>
                    <p class="text-lg font-extrabold text-green-600 mt-0.5" x-text="boardConfirmAmountText()"></p>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.finalize_confirm_choose_payment') }}</p>
                </div>
                @if(!empty($company->pos_cash_received_enabled))
                <div x-show="!boardPaymentAwaitingOnline()" class="px-4 pt-4">
                    <label for="board-cash-received" class="block mb-1 text-xs font-bold text-gray-600 dark:text-gray-300">{{ __('pos.cash_received_now') }}</label>
                    <input id="board-cash-received" type="number" min="0" step="0.01" inputmode="decimal"
                        autocomplete="off" x-model="boardConfirm.cashReceived" :disabled="boardBusy"
                        @keydown.stop @keydown.enter.prevent="if (!$event.repeat) boardFinalPay('cash')"
                        placeholder="{{ __('pos.ph_cash_received') }}"
                        class="w-full rounded-lg border border-green-200 bg-green-50/60 px-2.5 py-2 text-sm font-bold text-gray-800 dark:border-green-900/40 dark:bg-green-900/10 dark:text-gray-200">
                    <p x-show="boardCashDue() !== null" class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                        {{ __('pos.fulfill_counter_amount') }} <strong x-text="boardCashDue() === null ? '' : 'Rs. ' + boardCashDue().toLocaleString()"></strong>
                    </p>
                    <p aria-live="polite" class="mt-1 text-xs font-bold" :class="boardCashDifference() < 0 ? 'text-amber-600' : 'text-green-600'" x-text="boardCashDifferenceText()"></p>
                    <button type="button" x-show="boardConfirm.cashQuote?.error" @click="loadBoardCashQuote()" :disabled="boardBusy"
                        class="mt-1 text-xs font-bold text-green-700 underline dark:text-green-300">{{ __('pos.sale_screen_try_again') }}</button>
                </div>
                @endif
                <div x-show="!boardPaymentAwaitingOnline()" class="p-4 grid grid-cols-2 gap-3">
                    <button @click="boardFinalPay('cash')" :disabled="boardBusy" class="py-4 rounded-xl text-center border-2 transition disabled:opacity-50 bg-green-50 dark:bg-green-900/20 border-green-200 dark:border-green-800 hover:bg-green-100 hover:border-green-400">
                        <p class="text-sm font-black text-green-700 dark:text-green-300">CASH</p>
                    </button>
                    <button @click="boardFinalPay('card')" :disabled="boardBusy" class="py-4 rounded-xl text-center border-2 transition disabled:opacity-50 bg-blue-50 dark:bg-blue-900/20 border-blue-200 dark:border-blue-800 hover:bg-blue-100 hover:border-blue-400">
                        <p class="text-sm font-black text-blue-700 dark:text-blue-300">CARD</p>
                    </button>
                </div>
             <div x-show="boardPaymentAwaitingOnline()" class="p-4">
                 <div class="mb-3 rounded-xl border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/20 px-3 py-2 text-xs">
                     <div class="flex justify-between font-black text-indigo-700 dark:text-indigo-300"><span>{{ __('pos.online_amount_label') }}</span><span x-text="'Rs ' + Math.round(Number(boardConfirm.onlineTotal || 0)).toLocaleString()"></span></div>
                     <div class="flex justify-between mt-1 font-bold text-amber-700 dark:text-amber-300"><span>{{ __('pos.remaining_amount_label') }}</span><span x-text="'Rs ' + Math.round(Number(boardConfirm.onlineTotal || 0)).toLocaleString()"></span></div>
                     <p class="mt-1 text-[10px] font-black uppercase tracking-wide text-indigo-600 dark:text-indigo-300">{{ __('pos.online_payment_pending_status') }}</p>
                 </div>
                 <button @click="_onlineOkByOrder[boardConfirm.table.order.id] = true; boardFinalPay('qr_payment')" :disabled="boardBusy" class="w-full py-4 rounded-xl text-sm font-black text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 transition">{{ __('pos.confirm_online_received') }}</button>
             </div>
                {{-- Task 514 (Zahid Irfan, 12 Aug 2026): PER-BILL receipt print choice —
                     default company setting se aata hai (dine-in → print_on_pay_dinein),
                     cashier is EK bill ke liye override kar sakta hai. Sirf receipt
                     AUTO-print skip hoti hai; KOT/PRA/popup/manual print untouched. --}}
                <div class="px-4 pb-2">
                    <label class="flex items-center gap-2 text-[11px] text-gray-600 dark:text-gray-300 cursor-pointer select-none">
                        <input type="checkbox" x-model="boardPrintReceipt" class="w-4 h-4 rounded border-gray-300 text-green-600 focus:ring-green-500">
                        <span>{{ __('pos.final_print_receipt') }}</span>
                    </label>
                </div>
                <div class="px-4 pb-4">
                    <button @click="boardConfirm = null" :disabled="boardBusy" class="w-full py-2 rounded-xl text-xs font-bold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 transition" x-text="boardBusy ? window.TXT.bill_creating : window.TXT.cancel_go_back"></button>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══ UNSENT-CART SWITCH PROMPT (ZFC, Aug 2026) ═══
         Table already selected + unsent items in the cart, and the cashier moves
         to a DIFFERENT table or Takeaway/Delivery: explicit choice — take items
         along, or remove them. Silent carry-over band. z-[60] so it stacks above
         the table picker (picker stays open behind for Esc/cancel). --}}
    <div x-show="tableSwitchPrompt" x-cloak x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm z-[60] flex items-center justify-center p-4" @click.self="tableSwitchPrompt = null">
        <template x-if="tableSwitchPrompt">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" x-transition.scale.90>
                <div class="p-5 text-center border-b border-gray-100 dark:border-gray-800">
                    <div class="w-12 h-12 mx-auto rounded-full bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center mb-2">
                        <svg class="w-6 h-6 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.947-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126z"/></svg>
                    </div>
                    <p x-show="tableSwitchPrompt?.kind !== 'recall'" class="text-xs font-bold text-gray-400 uppercase tracking-wide">{{ __('pos.unsent_items_in_cart') }}</p>
                    <p x-show="tableSwitchPrompt?.kind === 'recall'" class="text-xs font-bold text-gray-400 uppercase tracking-wide">{{ __('pos.recall_dirty_title') }}</p>
                    <p class="text-2xl font-black text-gray-900 dark:text-white mt-1" x-text="tableSwitchTargetLabel()"></p>
                    <p x-show="tableSwitchPrompt?.kind !== 'recall'" class="text-[12px] text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.unsent_take_or_remove_q') }}</p>
                    <p x-show="tableSwitchPrompt?.kind === 'recall'" class="text-[12px] text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.recall_dirty_q') }}</p>
                    <p x-show="tableSwitchPrompt?.kind === 'recall' && !tableSwitchPrompt?.canSave" class="text-[11px] text-amber-600 dark:text-amber-400 mt-1">{{ __('pos.recall_dirty_save_na_hint') }}</p>
                </div>
                {{-- Task 1028: recall-dirty variant — save-first (jab mumkin) / discard / cancel --}}
                <div x-show="tableSwitchPrompt?.kind !== 'recall'" class="p-4 space-y-2">
                    <button @click="confirmTableSwitch('move')" class="w-full py-3 rounded-xl text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 transition ring-offset-2 dark:ring-offset-gray-900" :class="tableSwitchIndex === 0 ? 'ring-2 ring-purple-500' : ''">1 · {{ __('pos.unsent_take_items_btn') }}</button>
                    <button @click="confirmTableSwitch('discard')" class="w-full py-3 rounded-xl text-sm font-bold text-red-700 dark:text-red-300 bg-red-50 dark:bg-red-900/20 border-2 border-red-200 dark:border-red-800 hover:bg-red-100 hover:border-red-400 transition ring-offset-2 dark:ring-offset-gray-900" :class="tableSwitchIndex === 1 ? 'ring-2 ring-red-500' : ''">2 · {{ __('pos.unsent_remove_items_btn') }}</button>
                </div>
                <div x-show="tableSwitchPrompt?.kind === 'recall'" class="p-4 space-y-2">
                    <button x-show="tableSwitchPrompt?.canSave" @click="confirmTableSwitch('save')" class="w-full py-3 rounded-xl text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 transition ring-offset-2 dark:ring-offset-gray-900" :class="tableSwitchIndex === 0 ? 'ring-2 ring-purple-500' : ''">1 · {{ __('pos.recall_save_switch_btn') }}</button>
                    <button @click="confirmTableSwitch('discard')" class="w-full py-3 rounded-xl text-sm font-bold text-red-700 dark:text-red-300 bg-red-50 dark:bg-red-900/20 border-2 border-red-200 dark:border-red-800 hover:bg-red-100 hover:border-red-400 transition ring-offset-2 dark:ring-offset-gray-900" :class="(tableSwitchPrompt?.canSave ? tableSwitchIndex === 1 : tableSwitchIndex === 0) ? 'ring-2 ring-red-500' : ''"><span x-text="tableSwitchPrompt?.canSave ? '2' : '1'"></span> · {{ __('pos.recall_discard_switch_btn') }}</button>
                </div>
                <div class="px-4 pb-4">
                    <button @click="tableSwitchPrompt = null" class="w-full py-2 rounded-xl text-xs font-bold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 transition">{{ __('pos.recall_stay_btn') }}</button>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══ Task 565: PRINT-CONFIRM YES/NO DIALOG (opt-in per company) ═══
         Flag ON: payment success par auto-print chain se pehle FORAN yeh chhota
         in-screen dialog (naya browser popup nahi). Keyboard handleKey ke TOPMOST
         block se chalta hai (Enter=Yes default, Tab=toggle, Esc=No) — yahan sirf
         mouse clicks. z-index inline (arbitrary Tailwind class = Vite rebuild trap);
         receipt popup / board modals (z-50/60) ke UPAR rehna zaroori hai. --}}
    <div x-show="showPrintConfirm" x-cloak x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm flex items-center justify-center p-4" style="display:none;z-index:80;">
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-xs overflow-hidden" x-transition.scale.90>
            <div class="p-5 text-center">
                <div class="w-12 h-12 mx-auto rounded-full bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center mb-2">
                    <svg class="w-6 h-6 text-purple-600 dark:text-purple-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4H7v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                </div>
                <p class="text-lg font-black text-gray-900 dark:text-white">{{ __('pos.print_confirm_q') }}</p>
                <p class="text-[11px] text-gray-400 dark:text-gray-500 mt-1">{{ __('pos.print_confirm_keys_hint') }}</p>
            </div>
            <div class="px-4 pb-4 grid grid-cols-2 gap-2">
                <button type="button" x-ref="printConfirmYes" @click="resolvePrintConfirm(true)" @focus="printConfirmChoice = 'yes'"
                        class="py-3 rounded-xl text-sm font-bold text-white bg-purple-600 hover:bg-purple-700 transition ring-offset-2 dark:ring-offset-gray-900 focus:outline-none"
                        :class="printConfirmChoice === 'yes' ? 'ring-2 ring-purple-500' : ''">{{ __('pos.print_confirm_yes') }}</button>
                <button type="button" x-ref="printConfirmNo" @click="resolvePrintConfirm(false)" @focus="printConfirmChoice = 'no'"
                        class="py-3 rounded-xl text-sm font-bold text-gray-700 dark:text-gray-200 bg-gray-100 dark:bg-gray-800 border-2 border-gray-200 dark:border-gray-700 hover:bg-gray-200 dark:hover:bg-gray-700 transition ring-offset-2 dark:ring-offset-gray-900 focus:outline-none"
                        :class="printConfirmChoice === 'no' ? 'ring-2 ring-gray-500 border-gray-400 dark:border-gray-500' : ''">{{ __('pos.print_confirm_no') }}</button>
            </div>
        </div>
    </div>

    {{-- ═══ Task 1349: COUNTER (TERMINAL) PICKER ═══
         Device-level: jo counter yahan chuna jaye wo ISI machine par yaad rehta
         hai (localStorage) aur har bill ke saath jata hai. "Koi nahin" chunne par
         billing bilkul pehle jaisi (counter khali) chalti rehti hai. z-index
         inline — arbitrary Tailwind class = Vite rebuild trap. --}}
    <div x-show="showTerminalPicker" x-cloak x-transition.opacity @click.self="showTerminalPicker = false"
         class="fixed inset-0 bg-black/60 backdrop-blur-sm flex items-center justify-center p-4" style="display:none;z-index:70;">
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" x-transition.scale.90>
            <div class="px-5 pt-5 pb-3">
                <p class="text-lg font-black text-gray-900 dark:text-white">{{ __('pos.counter_picker_title') }}</p>
                <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.counter_picker_hint') }}</p>
            </div>
            <div class="px-4 pb-2 max-h-[50vh] overflow-y-auto space-y-1.5">
                <template x-for="t in allTerminals" :key="t.id">
                    <button type="button" @click="setTerminal(t.id)"
                            class="w-full flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl border text-left transition"
                            :class="terminalId === t.id ? 'bg-indigo-50 dark:bg-indigo-900/20 border-indigo-300 dark:border-indigo-700' : 'bg-white dark:bg-gray-800 border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700'">
                        <span class="min-w-0">
                            <span class="block text-sm font-bold text-gray-900 dark:text-white truncate" x-text="t.name"></span>
                            <span class="block text-[10px] font-mono text-gray-400 truncate" x-text="t.code"></span>
                        </span>
                        <svg x-show="terminalId === t.id" class="w-4 h-4 text-indigo-600 dark:text-indigo-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    </button>
                </template>
            </div>
            <div class="px-4 pb-4 pt-2 grid grid-cols-2 gap-2 border-t border-gray-100 dark:border-gray-800">
                <button type="button" @click="setTerminal(null)"
                        class="py-2.5 rounded-xl text-xs font-bold text-gray-700 dark:text-gray-200 bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 hover:bg-gray-200 dark:hover:bg-gray-700 transition">{{ __('pos.counter_none_option') }}</button>
                <button type="button" @click="showTerminalPicker = false"
                        class="py-2.5 rounded-xl text-xs font-bold text-white bg-indigo-600 hover:bg-indigo-700 transition">{{ __('pos.close') }}</button>
            </div>
        </div>
    </div>

    {{-- ═══ CANCEL-ORDER WARNING MODAL (ZFC, 2 Aug 2026) ═══
         Bare confirm() ki jagah: items ki list + KOT-kitchen warning, taake
         bana hua khana anjane mein cancel na ho. --}}
    <div x-show="boardCancelAsk" x-cloak x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="if (!boardBusy) boardCancelAsk = null" @keydown.escape.window="if (boardCancelAsk && !boardBusy) boardCancelAsk = null">
        <template x-if="boardCancelAsk">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden" x-transition.scale.90>
                <div class="p-5 text-center border-b border-gray-100 dark:border-gray-800">
                    <div class="w-12 h-12 mx-auto rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center mb-2">
                        <svg class="w-6 h-6 text-red-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.947-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126z"/></svg>
                    </div>
                    <p class="text-base font-black text-gray-900 dark:text-white">{{ __('pos.cancel_order_title') }}</p>
                    {{-- Task #643: table optional — claimed waiter takeaway/delivery has none;
                         show the order number instead. --}}
                    <p class="text-xl font-black text-gray-900 dark:text-white mt-0.5" x-text="(boardCancelAsk.table ? 'T-' + boardCancelAsk.table.table_number : (boardCancelAsk.order.order_number || '')) + ' • Rs ' + Math.round(boardCancelAsk.order.total_amount).toLocaleString()"></p>
                    {{-- Task #645: takeaway/delivery cancel — type badge (dine-in shows the table number above instead). --}}
                    <span x-show="!boardCancelAsk.table && boardCancelAsk.order.order_type && boardCancelAsk.order.order_type !== 'dine_in'" x-cloak class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 uppercase tracking-wide" x-text="({ takeaway: '{{ __('pos.takeaway') }}', delivery: '{{ __('pos.delivery') }}' })[boardCancelAsk.order.order_type] || boardCancelAsk.order.order_type"></span>
                </div>
                <div class="px-5 py-3 max-h-48 overflow-y-auto">
                    <template x-if="boardCancelAsk.items === null"><p class="text-xs text-gray-400 text-center py-2">…</p></template>
                    <template x-if="Array.isArray(boardCancelAsk.items)">
                        <div class="space-y-1">
                            {{-- Task #643: noTicks — claimed-cart cancel has no real item ids
                                 (Made/Not-Made marking = Task #645); KOT alert still shows. --}}
                            <p x-show="boardCancelAsk.order.kot_sent_at && boardCancelAsk.items.length && !boardCancelAsk.noTicks" class="text-[10px] font-bold text-gray-500 dark:text-gray-400 mb-1">{{ __('pos.prepared_quantity_help') }}</p>
                            <template x-for="it in boardCancelAsk.items" :key="it.id">
                                <div class="flex items-center justify-between gap-2 text-xs text-gray-700 dark:text-gray-300">
                                    <span class="flex-1" x-text="it.quantity + ' × ' + it.item_name"></span>
                                    <span class="text-gray-400" x-text="Math.round(it.subtotal).toLocaleString()"></span>
                                    <input x-show="!boardCancelAsk.noTicks" type="number" min="0" :max="it.quantity" step="0.001"
                                           x-model="boardCancelMade[it.id]" aria-label="{{ __('pos.prepared_quantity_label') }}" placeholder="Unknown"
                                           class="w-24 px-2 py-1 rounded border border-gray-300 bg-white dark:bg-gray-800 text-xs">

                                </div>
                            </template>
                        </div>
                    </template>
                    <div x-show="boardCancelAsk.order.kot_sent_at" class="mt-3 px-3 py-2 rounded-lg bg-orange-50 dark:bg-orange-900/20 border border-orange-300 dark:border-orange-700">
                        <p class="text-[11px] font-bold text-orange-700 dark:text-orange-300">&#9888;&#65039; {{ __('pos.cancel_kot_warning') }}</p>
                    </div>
                    <p x-show="!boardCancelAsk.order.kot_sent_at" class="mt-3 text-[11px] text-gray-400 text-center">{{ __('pos.cancel_no_kot_note') }}</p>
                </div>
                <div class="px-5 pt-2">
                    <label class="block text-xs font-bold text-gray-600 dark:text-gray-300" for="cancel-order-reason">{{ __('pos.cancellation_reason_label') }}</label>
                    <textarea id="cancel-order-reason" x-model="boardCancelAsk.reason" maxlength="500" rows="2" class="w-full mt-1 rounded border border-gray-300 bg-white dark:bg-gray-800 text-sm" placeholder="Why is this order being cancelled?"></textarea>
                    <p class="text-[10px] text-gray-500">{{ __('pos.cancellation_evidence_only_help') }}</p>
                </div>
                <div class="p-4 grid grid-cols-1 gap-2">
                    <button @click="boardCancelAsk = null" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-bold text-gray-700 dark:text-gray-200 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 transition">{{ __('pos.cancel_keep_order') }}</button>
                    <button @click="boardCancelConfirm()" :disabled="boardBusy" class="w-full py-2.5 rounded-xl text-sm font-extrabold text-white bg-red-600 hover:bg-red-700 disabled:opacity-40 transition"><span x-show="!boardBusy">{{ __('pos.cancel_yes_free') }}</span><span x-show="boardBusy">…</span></button>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══ TABLE SHIFT MODAL (owner batch, 26 Jul 2026) ═══
         Board menu "Table Badlein" → sirf KHALI (green) tables ki grid. Shift
         server-side race-safe hai (lockForUpdate); timer purana chalta rahta
         hai; KOT dobara print NAHI hota. Har POS role ke liye available. --}}
    <div x-show="boardShift" x-cloak x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="if (!boardBusy) boardShift = null">
        <template x-if="boardShift">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-md max-h-[70vh] overflow-hidden flex flex-col" x-transition.scale.90>
                <div class="p-4 border-b border-gray-100 dark:border-gray-800 flex items-start gap-3">
                    <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 bg-teal-100 dark:bg-teal-900/30 text-teal-700 dark:text-teal-300">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-black text-gray-900 dark:text-white" x-text="'T-' + boardShift.table.table_number + window.TXT.shift_order_suffix"></p>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('pos.pick_new_table_hint') }}</p>
                    </div>
                    <button @click="boardShift = null" :disabled="boardBusy" class="text-gray-400 hover:text-gray-600 flex-shrink-0"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                </div>
                <div class="p-4 overflow-y-auto">
                    <template x-if="boardShiftFree().length === 0">
                        <p class="text-center text-sm text-gray-400 py-6">{{ __('pos.no_empty_table_hint') }}</p>
                    </template>
                    <template x-for="floor in tableFloors" :key="'sh' + floor.name">
                        <div class="mb-3" x-show="floor.tables.some(t => t.status === 'available' && !t.order)">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 mb-1.5" x-text="floor.name"></p>
                            <div class="grid grid-cols-3 gap-2">
                                <template x-for="t in floor.tables.filter(t => t.status === 'available' && !t.order)" :key="'shift' + t.id">
                                    <button @click="doShiftTable(t)" :disabled="boardBusy" class="py-3 px-2 rounded-xl text-center border-2 border-green-200 dark:border-green-800 bg-green-50 dark:bg-green-900/20 hover:border-teal-500 hover:scale-105 disabled:opacity-40 transition">
                                        <p class="text-sm font-bold text-gray-900 dark:text-white" x-text="'T-' + t.table_number"></p>
                                        <p class="text-[10px] text-gray-400" x-text="(t.seats ? t.seats + window.TXT.sfx_seats : window.TXT.empty_word)"></p>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
                <div class="px-4 pb-4">
                    <button @click="boardShift = null" :disabled="boardBusy" class="w-full py-2 rounded-xl text-xs font-bold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 transition" x-text="boardBusy ? window.TXT.shifting_ellipsis : window.TXT.cancel_go_back"></button>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══ HELD ORDER ACTION MENU (bina-table board chip click, Jul 2026) ═══
         Wahi menu-pattern jaise table tiles: kabhi direct action nahi. Recall /
         PAY (pay-modal) / KOT / Delete — sab yahin; alag F3 window RETIRED. --}}
    <div x-show="heldMenu" x-cloak x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="heldMenu = null" @keydown.escape.window="if (heldMenu) heldMenu = null">
        <template x-if="heldMenu">
            <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-xs overflow-hidden" x-transition.scale.90>
                <div class="p-4 border-b border-gray-100 dark:border-gray-800 flex items-start gap-3">
                    <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 bg-amber-100 dark:bg-amber-900/30 text-amber-600">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-black text-gray-900 dark:text-white" x-text="heldMenu.order_number"></p>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate" x-text="(heldMenu.customer_name ? heldMenu.customer_name + ' • ' : '') + ((heldMenu.items || []).length) + ' items • Rs ' + Math.round(heldMenu.total_amount || 0).toLocaleString()"></p>
                    </div>
                    <button @click="heldMenu = null" class="text-gray-400 hover:text-gray-600 flex-shrink-0"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                </div>
                <div class="p-3 space-y-2">
                    <button @click="heldMenuRecall()" class="w-full py-2.5 rounded-xl text-sm font-bold text-purple-700 dark:text-purple-300 bg-purple-50 dark:bg-purple-900/20 border border-purple-200 dark:border-purple-800 hover:bg-purple-100 transition">{{ __('pos.open_edit_bill') }}</button>
                    <button @click="heldMenuPay()" class="w-full py-2.5 rounded-xl text-sm font-extrabold text-white bg-green-600 hover:bg-green-700 transition" x-text="window.TXT.pay_rs_prefix + Math.round(heldMenu.total_amount || 0).toLocaleString()"></button>
                    {{-- Task 1379: reprint gate. Re-send and Last Add-on are reprints
                         by definition → plain canKotReprint. The "KOT dekho" link is
                         NOT: on an order the kitchen has never seen (payment-first
                         hold) it renders the FIRST ticket, so it survives the block
                         exactly like the server does (kot_sent_at = already seen). --}}
                    @if($features->kot ?? false)
                    <div class="grid grid-cols-2 gap-2">
                        <a x-show="canKotReprint || !heldMenu.kot_sent_at" :href="'/pos/restaurant/orders/' + heldMenu.id + '/kitchen-ticket'" target="_blank" class="py-2 rounded-xl text-xs font-bold text-center text-orange-600 dark:text-orange-300 bg-orange-50 dark:bg-orange-900/20 border border-orange-200 dark:border-orange-800 hover:bg-orange-100 transition">{{ __('pos.kot_dekho') }}</a>
                        <button x-show="canKotReprint" @click="heldMenuResend()" class="py-2 rounded-xl text-xs font-bold text-orange-700 dark:text-orange-300 bg-orange-50 dark:bg-orange-900/20 border border-orange-300 dark:border-orange-700 hover:bg-orange-100 transition">{{ __('pos.kot_resend_btn') }}</button>
                    </div>
                    <button x-show="canKotLastAddon" @click="heldMenuLastKot()" title="{{ __('pos.ti_kot_last_addon') }}" class="w-full py-2 rounded-xl text-xs font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-300 dark:border-amber-700 hover:bg-amber-100 transition">{{ __('pos.kot_last_addon_btn') }}</button>
                    @endif
                    <button @click="heldMenuDelete()" class="w-full py-2 rounded-xl text-xs font-bold text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 hover:bg-red-100 transition">{{ __('pos.order_delete_btn') }}</button>
                </div>
            </div>
        </template>
    </div>
    @endif

    {{-- HELD ORDERS window — sirf NON-table companies (owner 26 Jul 2026: table
         companies ke held orders TABLE board mein merge; alag window RETIRED). --}}
    {{-- 25 Aug 2026 (shop ki shikayat, video): TABLE companies par yeh window
         @unless se bilkul render hi nahi hoti thi (26 Jul 2026: table shops ke
         held orders TABLE board mein merge kar diye gaye the). Ab jab takeaway/
         delivery bhi hold hote hain to un bina-table orders ka koi ghar nahi
         raha: chip nazar aata (badge 1) magar click par kuch na khulta — DOM
         mein window thi hi nahi. Ab window HAR shop par bani hai; table shops
         par sirf BINA-TABLE held orders dikhte hain (heldWindowList()), table
         wale orders apni tiles/board par hi rehte hain — na double-count, na
         dead click. --}}
    {{-- 26 Aug 2026 (owner voice note): jab 10-15 bill advance-payment ke intezar
         mein hold hon to yeh list padhi hi nahi jati thi — sirf number, amount aur
         item count. Ab har row poora ticket hai (items, customer, phone, address,
         notes, staff) aur upar SEARCH hai: phone/naam/bill number/table se seedha
         wohi order milta hai. --}}
    <div x-show="showHeldOrders" x-cloak x-transition.opacity class="fixed inset-0 bg-black/50 backdrop-blur-sm z-50 flex items-center justify-center p-4" @click.self="showHeldOrders = false">
        <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-2xl max-h-[86vh] overflow-hidden flex flex-col" x-transition.scale.90>
            <div class="p-4 border-b border-gray-200 dark:border-gray-700 flex-shrink-0">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('pos.held_orders') }}</h3>
                        <p class="text-[10px] text-gray-400 mt-0.5">{{ __('pos.recall_nav_hint') }}</p>
                    </div>
                    <button @click="showHeldOrders = false" class="text-gray-400 hover:text-gray-600"><svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                </div>
                {{-- SEARCH — phone number is the real key (advance-payment bills are
                     hunted by phone). Digits typed anywhere in this window land here
                     (see the keyboard branch); letters stay shortcuts. The nofill set
                     stops the browser autofilling the login email into it. --}}
                <div class="relative mt-3">
                    <svg class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    <input x-ref="heldSearchInput" type="text" x-model="heldSearch" @input="activeHeldIndex = 0"
                           {{-- Search box mein type karte hue bhi ↑↓ list par chalein aur
                                Enter WOHI row uthaye jo highlight hai (pehla nahi) — warna
                                do match hone par cashier ko mouse pakadna padta hai. --}}
                           @keydown.arrow-down.prevent="activeHeldIndex = Math.min(activeHeldIndex + 1, Math.max(heldWindowList().length - 1, 0))"
                           @keydown.arrow-up.prevent="activeHeldIndex = Math.max(activeHeldIndex - 1, 0)"
                           @keydown.enter.prevent="(() => { const _l = heldWindowList(); const _r = _l[activeHeldIndex] || _l[0]; if (_r) recallOrder(_r); })()"
                           @keydown.escape.prevent="heldSearch ? (heldSearch = '') : (showHeldOrders = false)"
                           placeholder="{{ __('pos.held_search_ph') }}"
                           autocomplete="off" name="held_search_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="w-full pl-9 pr-9 py-2.5 text-sm font-bold rounded-xl border-2 border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 text-gray-900 dark:text-white placeholder-gray-400 focus:border-purple-400 dark:focus:border-purple-500 outline-none transition">
                    <button x-show="heldSearch" @click="heldSearch = ''; activeHeldIndex = 0; $refs.heldSearchInput && $refs.heldSearchInput.focus()" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 text-lg font-black leading-none px-1">&times;</button>
                </div>
            </div>
            <div class="flex-1 overflow-y-auto">
                <template x-if="heldWindowList().length === 0">
                    <div class="p-8 text-center text-gray-400"><p class="text-sm font-semibold" x-text="(heldSearch || '').trim() ? {{ Js::from(__('pos.held_no_match')) }} : {{ Js::from(�my��$z{-���jםdresses();
            else { this.customerAddresses = []; this.selectedDeliveryAddress = ''; }
            this.showToast(window.TXT.customer_prefix + cr.name + (cr.stats && cr.stats.is_frequent ? ' (VIP)' : ''), 'success');
            this.$nextTick(() => { this.$refs.searchInput?.focus(); });
        },

        get orderCustomerName() {
            const customer = this.selectedCustomer;
            return customer?.name || '';
        },
        get orderCustomerPhone() {
            const customer = this.selectedCustomer;
            return customer?.phone || '';
        },
        openDeliveryContactEditor() {
            if (!this.selectedCustomer || !this.hasDeliveryPortion()) return;
            this.deliveryContactDraft = {
                customer: this.selectedCustomer,
                address: this.selectedDeliveryAddress || '',
            };
            this.$refs.deliveryContactEditor.showModal();
        },
        saveDeliveryContact() {
            const draft = this.deliveryContactDraft;
            this.$refs.deliveryContactEditor.close();
            if (!this.selectedCustomer || draft.customer !== this.selectedCustomer || !this.hasDeliveryPortion()) return;
            const address = draft.address.trim();
            if (address && !this.customerAddresses.some(row => row.address === address)) {
                this.customerAddresses.push({ id: null, label: null, address });
            }
            this._deliveryAddressChoiceVersion = (this._deliveryAddressChoiceVersion || 0) + 1;
            this.selectedDeliveryAddress = address;
        },

        async editCustomerContact(customer) {
            if (!customer || !customer.id || this.editingCustomerId) return;
            const entered = window.prompt(window.TXT.edit_customer_name, customer.name || '');
            if (entered === null) return;
            const phone = window.prompt(window.TXT.edit_customer_phone, customer.phone || '');
            if (phone === null) return;
            const name = entered.trim();
            if (!name) { this.showToast(window.TXT.customer_name_required, 'error'); return; }
            this.editingCustomerId = customer.id;
            try {
                const response = await fetch('/pos/api/customers/' + encodeURIComponent(customer.id) + '/contact', {
                    method: 'PATCH', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ name, phone: phone.trim(), expected_phone: customer.phone || null }),
                });
                const data = await response.json();
                if (!response.ok || !data.success) { this.showToast(data.message || window.TXT.failed_update_customer_name, 'error'); return; }
                const saved = data.customer;
                for (const rows of [this.allCustomers, this.customerPhoneResults]) {
                    if (Array.isArray(rows)) rows.filter(row => Number(row.id) === Number(saved.id)).forEach(row => Object.assign(row, saved));
                }
                Object.assign(customer, saved);
                if (this.selectedCustomer && Number(this.selectedCustomer.id) === Number(saved.id)) {
                    Object.assign(this.selectedCustomer, saved);
                    this.customerPhoneQuery = saved.name + (saved.phone ? ' · ' + saved.phone : '');
                }
                this.showToast(window.TXT.customer_name_updated, 'success');
            } catch (_) { this.showToast(window.TXT.network_error, 'error'); }
            finally { this.editingCustomerId = null; }
        },
        async editCustomerName(cr) {
            if (!cr || this.editingCustomerId) return;
            const entered = window.prompt(window.TXT.edit_customer_name, cr.name || '');
            if (entered === null) return;
            const name = entered.trim();
            if (!name) { this.showToast(window.TXT.customer_name_required, 'error'); return; }

            this.editingCustomerId = cr.id;
            try {
                const res = await fetch('/pos/api/customers/' + encodeURIComponent(cr.id) + '/name', {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ name })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    this.showToast(data.message || window.TXT.failed_update_customer_name, 'error');
                    return;
                }
                cr.name = data.customer.name;
                const baked = (this.allCustomers || []).find(c => Number(c.id) === Number(cr.id));
                if (baked) baked.name = data.customer.name;
                if (this.selectedCustomer && Number(this.selectedCustomer.id) === Number(cr.id)) {
                    this.selectedCustomer.name = data.customer.name;
                    this.customerPhoneQuery = data.customer.name + (data.customer.phone ? ' · ' + data.customer.phone : '');
                }
                this.showToast(window.TXT.customer_name_updated, 'success');
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            } finally {
                this.editingCustomerId = null;
            }
        },

        async saveNewCustomer() {
            if (this.savingCustomer) return;
            // Name is OPTIONAL (owner request, Jul 2026): phone is the real identifier —
            // blank name = backend stores the phone number as the display name.
            const name = this.newCustomerName.trim();
            const customer = this.selectedCustomer;
            const order = this.cart;
            this.savingCustomer = true;
            try {
                const res = await fetch('{{ route("pos.restaurant.customer-store") }}', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ name: name || null, phone: this.newCustomerPhone, address: this.newCustomerAddress.trim() || null })
                });
                const data = await res.json();
                if (data.success) {
                    if (this.cart !== order || this.selectedCustomer !== customer) return;
                    this.selectedCustomer = { id: data.customer.id, name: data.customer.name, phone: data.customer.phone, address: data.customer.address };
                    if (this.hasDeliveryPortion()) this.loadCustomerAddresses();
                    this.customerStats = { total_orders: 0, total_spent: 0, is_frequent: false, last_order_date: null };
                    this.customerPhoneQuery = data.customer.name + (data.customer.phone ? ' · ' + data.customer.phone : '');
                    if (this.guidedFlow) this.flowStep = 'items';
                    this.showNewCustomerInline = false;
                    this.showNewCustomerModal = false;
                    this.customerPhoneDropdown = false;
                    this.customerPhoneResults = [];
                    if (this.allCustomers) this.allCustomers.push(data.customer);
                    this.showToast(window.TXT.new_customer_prefix + data.customer.name, 'success');
                    this.$nextTick(() => { this.$refs.searchInput?.focus(); });
                } else { this.showToast(data.message || window.TXT.failed_save_customer, 'error'); }
            } catch(e) { this.showToast(window.TXT.network_error, 'error'); }
            finally { this.savingCustomer = false; }
        },

        // Task 1380: cart card ka ✕ — ek click mein caller/customer ka poora
        // nishan saaf. clearCustomerInput() customer, stats, search text, inline
        // new-customer fields aur saved addresses (+ chuna hua delivery address)
        // le jata hai; yahan uske sath wo delivery state bhi reset hoti hai jo
        // caller flow ne khadi ki thi — delivery-charge line (synthetic manual
        // fee row, koi bika hua item nahi). Cart ke asli items aur order type
        // ko haath nahi lagta.
        clearAttachedCustomer() {
            const had = !!this.selectedCustomer;
            this.clearCustomerInput();
            this.removeDeliveryCharge();
            if (had) { this.showToast(window.TXT.customer_removed, 'info'); }
        },

        clearCustomerInput() {
            this.customerPhoneQuery = '';
            this.customerPhoneResults = [];
            this.customerPhoneDropdown = false;
            this.showNewCustomerInline = false;
            this.newCustomerName = '';
            this.newCustomerAddress = '';
            this.newCustomerPhone = '';
            this.selectedCustomer = null;
            this.customerStats = null;
            // Item #1: addresses belong to the cleared customer — drop them.
            this.customerAddresses = []; this.selectedDeliveryAddress = ''; this.showAddrNew = false; this.newAddrText = ''; this.newAddrLabel = '';
            this.$refs.customerPhoneInput?.focus();
        },

        // ═══ BILL ROKEIN — retail park / recall (owner, 23 Aug 2026) ═════════
        // Ek adhoora bill (customer dair laga raha hai) rok kar agla customer
        // banaya ja sake. Restaurant hold se BILKUL alag: yahan koi order/KOT
        // nahi banta, sirf cart JSON mehfooz hoti hai — is liye manual lines
        // aur deals bhi ruk sakte hain, paisay ka hisaab payment par hi hota
        // hai. Line mar jaye to bill isi device par ruk jata hai aur line
        // wapas aate hi apne aap server par chala jata hai (uuid se dedupe).
        _retailLocalKey() { return 'pos_held_local_v1_{{ auth("pos")->id() ?? 0 }}_{{ app("currentCompanyId") ?? 0 }}'; },
        _retailLocalRead() {
            try { const raw = localStorage.getItem(this._retailLocalKey()); const arr = raw ? JSON.parse(raw) : []; return Array.isArray(arr) ? arr : []; } catch (e) { return []; }
        },
        _retailLocalWrite(rows) {
            try { localStorage.setItem(this._retailLocalKey(), JSON.stringify(rows || [])); } catch (e) {}
            this.retailHeldLocalRows = (rows || []).map(r => ({ uuid: r.uuid, name: r.name, total: r.total, items: r.items, at: r.at }));
        },
        // Offline rows sit ON TOP: they exist only here, so they must be the
        // most visible thing in the list until they reach the server.
        retailHeldAll() {
            const local = (this.retailHeldLocalRows || []).map(r => ({ key: 'L' + r.uuid, id: null, uuid: r.uuid, name: r.name, total: r.total, items: r.items, at: r.at, offline: true }));
            const server = (this.retailHeld || []).map(r => ({ key: 'S' + r.id, id: r.id, uuid: null, name: r.name, total: r.total, items: r.items, at: r.at, offline: false }));
            return local.concat(server);
        },
        _retailHoldCartData() {
            return {
                v: 1,
                items: JSON.parse(JSON.stringify(this.cart)),
                kitchen_notes: this.kitchenNotes || '',
                discount_type: this.discountType || 'percentage',
                discount_value: Number(this.discountValue) || 0,
                customer: this.selectedCustomer ? { id: this.selectedCustomer.id, name: this.selectedCustomer.name, phone: this.selectedCustomer.phone, deliveryOrderName: this.selectedCustomer.deliveryOrderName, deliveryOrderPhone: this.selectedCustomer.deliveryOrderPhone } : null,
            };
        },
        retailHoldStart() {
            if (this.editingBillId) { this.showToast(window.TXT.edit_mode_f9_save, 'error'); return; }
            if (!this.cart.length || this.submitting || this.retailHeldBusy) return;
            const now = Date.now();
            if (now - this.lastHoldTime < 1200) return;
            this.lastHoldTime = now;
            this.retailHeldError = '';
            this.retailHoldName = (this.selectedCustomer?.name || '').slice(0, 60);
            this.retailHoldNaming = true;
            this.$nextTick(() => { try { this.$refs.retailHoldNameInput?.focus(); this.$refs.retailHoldNameInput?.select(); } catch (e) {} });
        },
        async retailHoldConfirm() {
            if (this.retailHeldBusy || !this.cart.length) return;
            this.retailHeldBusy = true;
            const uuid = this._newOfflineUuid();
            const stamp = new Date();
            const fallbackName = window.TXT.hs_default_name + ' ' + stamp.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            const name = ((this.retailHoldName || '').trim() || (this.selectedCustomer?.name || '').trim() || fallbackName).slice(0, 60);
            const cartData = this._retailHoldCartData();
            const payload = {
                hold_uuid: uuid,
                hold_name: name,
                customer_id: this.selectedCustomer?.id || null,
                customer_name: this.orderCustomerName || null,
                customer_phone: this.orderCustomerPhone || null,
                total_amount: Number(this.roundedTotal || 0),
                cart_data: cartData,
            };
            try {
                const res = await fetch('{{ route("pos.held-sales.store", [], false) }}', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify(payload),
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data && data.success) {
                    if (data.held) this.retailHeld.unshift(data.held);
                    this._retailHoldDone(name);
                    return;
                }
                // A real server refusal (cap reached, validation) must NOT be
                // silently parked offline — the cashier has to see it.
                this.retailHeldBusy = false;
                this.retailHoldNaming = false;
                this.showToast((data && data.message) || window.TXT.hs_failed, 'error');
                return;
            } catch (e) {
                // Line dead → park on this device and sync on reconnect.
                const rows = this._retailLocalRead();
                rows.unshift({ uuid, name, total: Number(this.roundedTotal || 0), items: this.cart.length, at: stamp.toISOString(), payload });
                this._retailLocalWrite(rows);
                this._retailHoldDone(name, true);
            }
        },
        _retailHoldDone(name, offline) {
            this.retailHeldBusy = false;
            this.retailHoldNaming = false;
            this.retailHoldName = '';
            this.clearCart();
            this.showToast((offline ? window.TXT.hs_parked_offline : window.TXT.hs_parked) + ' — ' + name, 'success');
            this.$nextTick(() => { try { this.enterSearchMode(); } catch (e) {} });
        },
        openRetailHeld() {
            this.showRetailHeld = !this.showRetailHeld;
            if (!this.showRetailHeld) return;
            this.retailHeldIndex = 0;
            this.retailHeldError = '';
            this.retailHoldFetch();
        },
        async retailHoldFetch() {
            this.retailHeldLocalRows = this._retailLocalRead().map(r => ({ uuid: r.uuid, name: r.name, total: r.total, items: r.items, at: r.at }));
            this.retailHeldBusy = true;
            try {
                const res = await fetch('{{ route("pos.held-sales.index", [], false) }}', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data && data.success) {
                    this.retailHeld = Array.isArray(data.held) ? data.held : [];
                    this.retailHeldError = '';
                    this.retailHoldSync();
                }
            } catch (e) {
                // Offline: the device's own parked bills still show.
                this.retailHeldError = window.TXT.hs_offline_list;
            }
            this.retailHeldBusy = false;
            if (this.retailHeldIndex >= this.retailHeldAll().length) this.retailHeldIndex = 0;
        },
        // Push this device's offline parks to the server once the line is back.
        // Same uuid → the server returns the existing row instead of a twin.
        async retailHoldSync() {
            const rows = this._retailLocalRead();
            if (!rows.length) return;
            for (const row of rows) {
                try {
                    const res = await fetch('{{ route("pos.held-sales.store", [], false) }}', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                        body: JSON.stringify(row.payload),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data && data.success) {
                        this._retailLocalWrite(this._retailLocalRead().filter(r => r.uuid !== row.uuid));
                        if (data.held && !this.retailHeld.some(h => h.id === data.held.id)) this.retailHeld.unshift(data.held);
                    } else if (res.status === 422) {
                        // Server refuses it for good (cap/validation) — keep it on
                        // the device rather than dropping the cashier's bill.
                        break;
                    }
                } catch (e) { break; }
            }
        },
        async retailHoldRecall(h) {
            if (this.retailHeldBusy) return;
            if (this.cart.length > 0 && !confirm(window.TXT.hs_replace_cart_q)) return;
            this.retailHeldError = '';
            if (h.offline) {
                const rows = this._retailLocalRead();
                const row = rows.find(r => r.uuid === h.uuid);
                if (!row) { this.retailHoldFetch(); return; }
                this._retailLocalWrite(rows.filter(r => r.uuid !== h.uuid));
                this._retailApplyCart(row.payload?.cart_data);
                this.showRetailHeld = false;
                this.showToast(window.TXT.hs_recalled + ' — ' + h.name, 'success');
                return;
            }
            this.retailHeldBusy = true;
            try {
                const res = await fetch('/pos/api/held-sales/' + h.id + '/recall', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                const data = await res.json().catch(() => ({}));
                this.retailHeldBusy = false;
                if (res.ok && data && data.success) {
                    this.retailHeld = this.retailHeld.filter(r => r.id !== h.id);
                    this._retailApplyCart(data.cart);
                    this.showRetailHeld = false;
                    this.showToast(window.TXT.hs_recalled + ' — ' + h.name, 'success');
                    return;
                }
                // 404/409 = another counter already took it. Never leave the
                // cashier staring at a bill that no longer exists.
                this.retailHeld = this.retailHeld.filter(r => r.id !== h.id);
                this.retailHeldError = (data && data.message) || window.TXT.hs_already_taken;
                this.retailHoldFetch();
            } catch (e) {
                this.retailHeldBusy = false;
                this.retailHeldError = window.TXT.hs_offline_recall;
            }
        },
        _retailApplyCart(cart) {
            if (!cart || !Array.isArray(cart.items)) return false;
            this.clearCart();
            this.cart = cart.items;
            this.kitchenNotes = cart.kitchen_notes || '';
            this.discountType = cart.discount_type || 'percentage';
            this.discountValue = Number(cart.discount_value) || 0;
            if (cart.customer && cart.customer.id) {
                this.selectedCustomer = { id: cart.customer.id, name: cart.customer.name, phone: cart.customer.phone };
            }
            this.recalcDiscount();
            this.fixCartIndex();
            this.$nextTick(() => { try { this.enterSearchMode(); } catch (e) {} });
            return true;
        },
        async retailHoldDelete(h) {
            if (this.retailHeldBusy) return;
            if (!confirm(window.TXT.hs_delete_q)) return;
            if (h.offline) {
                this._retailLocalWrite(this._retailLocalRead().filter(r => r.uuid !== h.uuid));
                return;
            }
            this.retailHeldBusy = true;
            try {
                await fetch('/pos/api/held-sales/' + h.id, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                this.retailHeld = this.retailHeld.filter(r => r.id !== h.id);
            } catch (e) {
                this.retailHeldError = window.TXT.hs_offline_delete;
            }
            this.retailHeldBusy = false;
            if (this.retailHeldIndex >= this.retailHeldAll().length) this.retailHeldIndex = Math.max(0, this.retailHeldAll().length - 1);
        },

        async _localCoreHold() {
            if (this.cart.some(item => item.promotion_quote)) return { success: false, message: this.promotionOnlineMessage };
            if (this.hasMixedService()) return { success: false, message: window.TXT.fulfill_online_required };
            if (!window.NestPosLocal) return null;
            const orderId = String(this.recalledOrderId ||
                (this.holdAttemptUuid = this.holdAttemptUuid || this._newOfflineUuid()));
            const idempotency = String(this.holdAttemptUuid || orderId);
            const rate = Number(this.taxRules['cash'] ?? 16);
            const lines = this.cart.map((item, index) => {
                const quantity = Number(item.quantity || item.qty || 1);
                const unitPrice = Number(item.unit_price || item.price || 0);
                const itemDiscount = Number(this.getItemDiscount(item) || 0);
                const recipe = Array.isArray(item.recipe_snapshot)
                    ? item.recipe_snapshot.map(part => ({ stock_id: String(part.stock_id), quantity: Number(part.quantity) }))
                    : null;
                const deal = item.item_type === 'deal' && Array.isArray(item.deal_snapshot)
                    ? item.deal_snapshot.map(component => ({
                        ...component,
                        recipe_snapshot: Array.isArray(component.recipe_snapshot)
                            ? component.recipe_snapshot.map(part => ({ ...part })) : null,
                        tax_facts: component.tax_facts ? { ...component.tax_facts } : null,
                    })) : [];
                return {
                    line_id: String(item.line_id || item.cart_id || item.cart_uid || (orderId + '-line-' + index)),
                    item_type: item.item_type || 'product',
                    type: item.item_type || 'product',
                    product_id: item.item_id == null ? null : String(item.item_id),
                    item_id: item.item_id == null ? null : item.item_id,
                    name: String(item.name || item.item_name || '').trim(),
                    quantity,
                    unit_price_cents: Math.round(unitPrice * 100),
                    line_subtotal_cents: Math.round(quantity * unitPrice * 100),
                    item_discount: {
                        type: item.item_discount_type || 'percentage',
                        value: Number(item.item_discount_value || 0),
                        amount_cents: Math.round(itemDiscount * 100),
                    },
                    net_line_cents: Math.round((quantity * unitPrice - itemDiscount) * 100),
                    fulfillment: item.fulfillment || null, line_uid: item.line_uid || item.cart_uid, special_notes: item.special_notes || null,
                    has_recipe: !!item.has_recipe,
                    recipe_snapshot: recipe,
                    deal_snapshot: deal,
                    // Direct product stock exists locally ONLY when the shop runs the
                    // inventory module (product rows keyed by bare product id in the
                    // Local Core snapshot). A product without a stock row is retried
                    // below without consumption instead of killing the offline hold.
                    direct_consumption_snapshot: this._localCoreInventoryEnabled && item.item_type === 'product' &&
                        !item.has_recipe && item.item_id != null && !item.skip_kitchen
                        ? [{ stock_id: String(item.item_id), quantity: 1 }] : [],
                    skip_kitchen: !!item.skip_kitchen,
                    tax_snapshot: {
                        rate_basis_points: Math.round(rate * 100),
                        exempt: !!item.is_tax_exempt,
                        inclusive: !!this.taxInclusive,
                        menu_rate_basis_points: this.taxMenuRate == null ? null : Math.round(this.taxMenuRate * 100),
                    },
                    consumption_snapshot: item.item_type === 'deal'
                        ? { mode: 'deal', components: deal }
                        : (item.has_recipe ? { mode: 'recipe', recipe_snapshot: recipe }
                            : { mode: 'direct', product_id: item.item_id == null ? null : String(item.item_id) }),
                };
            });
            const invalid = !lines.length || lines.some(line =>
                !line.name || !Number.isInteger(line.quantity) || line.quantity < 1 ||
                !Number.isInteger(line.unit_price_cents) || line.unit_price_cents < 0 ||
                !Array.isArray(line.recipe_snapshot) ||
                (line.has_recipe && !line.recipe_snapshot.length) ||
                (line.type === 'deal' && (!Array.isArray(line.deal_snapshot) || !line.deal_snapshot.length))
            );
            if (invalid) return { ok: false, success: false, pending: false, state: 'rejected',
                error: 'invalid_hold_snapshot', message: 'Order was not held: an immutable line snapshot is incomplete.' };
            const snapshot = {
                order_id: orderId,
                idempotency_key: idempotency,
                // A Local Core hold owns an immutable business date. Reusing the
                // current screen date after midnight makes the atomic settlement
                // fail closed and strands an otherwise valid offline order.
                business_date: (heldOrd.local === true && heldOrd.business_date)
                    ? heldOrd.business_date
                    : (this.bizToday || new Date().toISOString().slice(0, 10)),
                order_type: this.orderType || 'takeaway',
                customer_ref: this.selectedCustomer ? {
                    id: this.selectedCustomer.id || null,
                    name: this.orderCustomerName || null,
                    phone: this.orderCustomerPhone || null,
                } : null,
                terminal_id: this.terminalId || null,
                table_id: this.selectedTable?.id ? String(this.selectedTable.id) : null,
                table_revision: this.selectedTable?.revision ?? this.selectedTable?.version ?? null,
                lines,
                totals: {
                    gross_subtotal_cents: Math.round(Number(this.subtotal || 0) * 100),
                    item_discount_cents: Math.round(Number(this.itemDiscountsTotal || 0) * 100),
                    subtotal_cents: Math.round(Number(this.subtotal || 0) * 100),
                    tax_cents: Math.round(Number(this.taxAmount || 0) * 100),
                    discount_cents: Math.round((Number(this.itemDiscountsTotal || 0) +
                        Number(this.discountAmount || 0)) * 100),
                    total_cents: Math.round(Number(this.grandTotal || 0) * 100),
                    tax_inclusive: !!this.taxInclusive,
                },
                immutable_metadata: {
                    occurred_at_ms: Date.now(),
                    kitchen_notes: this.kitchenNotes || null,
                },
            };
            const revision = Number(this.recalledOrderMeta?.local_revision || 0);
            // Offline KOT (Sep 2026): a FRESH offline hold carries its kitchen slip
            // inside the same command; the agent prints it from the shop PC's own
            // print_queue; the cloud replay records a local handoff and stamps the
            // lines only from the shop PC's printed ack, so the kitchen gets
            // exactly one ticket. Re-holds (recalled orders) keep the
            // cloud delta-KOT path — offline append is not designed yet.
            const kotDocument = (!this.recalledOrderId && this.silentKotPrint) ? this._localKotDocument(orderId, lines) : null;
            let answer = await window.NestPosLocal.heldOrder.hold(orderId, snapshot, revision, kotDocument);
            if (answer && !answer.success && answer.error === 'ingredient_not_found' &&
                lines.some(line => line.direct_consumption_snapshot.length)) {
                lines.forEach(line => { line.direct_consumption_snapshot = []; });
                answer = await window.NestPosLocal.heldOrder.hold(orderId, snapshot, revision, kotDocument);
            }
            if (!answer || !answer.success) return answer;
            this.loadKotAttention();
            return { success: true, local: true, pending: true, state: 'pending',
                message: 'Order saved locally — sync pending',
                kot_queued: !!kotDocument,
                order: { id: orderId, local: true, local_order_id: orderId, local_revision: revision + 1,
                    order_number: 'L-' + orderId.replace(/-/g, '').slice(-4).toUpperCase(), order_type: this.orderType,
                    status: 'held', source: 'shop_pc', created_at: new Date().toISOString(),
                    kot_sent_at: kotDocument ? new Date().toISOString() : null,
                    kitchen_notes: this.kitchenNotes || null, priority: !!this.priorityOrder,
                    customer_id: this.selectedCustomer?.id || null, customer_name: this.orderCustomerName || null,
                    customer_phone: this.orderCustomerPhone || null,
                    table: this.selectedTable || null, table_id: this.selectedTable?.id || null,
                    items: this.cart.map((item, index) => ({ ...item, id: lines[index] ? lines[index].line_id : String(index),
                        subtotal: Number(item.quantity || 0) * Number(item.unit_price || 0) })),
                    total_amount: this.grandTotal } };
        },
        _localKotDocument(orderId, lines) {
            const kitchen = lines.filter(line => !line.skip_kitchen && line.type !== 'manual');
            if (!kitchen.length) return null;
            const table = this.selectedTable ? ('T-' + (this.selectedTable.table_number || this.selectedTable.id)) : null;
            return {
                kind: 'kot', order_id: orderId, order_type: this.orderType || 'takeaway',
                table_label: table, token_label: null,
                order_label: 'L-' + orderId.replace(/-/g, '').slice(-4).toUpperCase(),
                waiter_name: null, customer_name: this.selectedCustomer ? (this.selectedCustomer.name || null) : null,
                kitchen_notes: this.kitchenNotes || null, priority: !!this.priorityOrder,
                lines: kitchen.map(line => ({ line_id: line.line_id, name: line.name, quantity: line.quantity,
                    special_notes: line.special_notes || null })),
            };
        },

        async holdOrder(opts) {
            // Hold/F5, Send to Kitchen and save before switching all update the
            // existing waiter order. Payment is a separate action.
            if (this.incomingOrderId) {
                if (!this.cart.length || this.submitting) return null;
                return this.saveIncomingOrder();
            }
            if (this.hasDeliveryPortion() && await this.waitForDeliveryAddress() === false) return;
            if (this.hasMixedService() && this.hasDeliveryPortion() && (!this.orderCustomerPhone || !this.selectedDeliveryAddress?.trim())) { this.showToast(window.TXT.fulfill_delivery_contact, 'error'); return; }
            // EDIT MODE: a provisional bill can't be turned into a held order —
            // F9 Update Bill is the only save path while editing.
            if (this.editingBillId) {
                this.showToast(window.TXT.edit_mode_f9_save, 'error');
                return;
            }
            opts = opts || {};
            if (this.cart.length === 0 || this.submitting) return null;
            // Table-required guard (owner, 9 Aug 2026): dine-in Hold/KOT without a
            // table must not punch — open the table picker instead. Server enforces
            // the same invariant (holdOrder 422s when tables feature is ON).
            if (this.tableBoardEnabled && this.orderType === 'dine_in' && !this.selectedTable) {
                this.showToast(window.TXT.dine_in_table_required, 'error');
                this.openTablePicker();
                return null;
            }
            // Defence-in-depth: backend hold endpoint validates item_id as required|integer
            // and item_type in product,service. Synthetic manual lines (item_id=null,
            // item_type='manual') would 422. Block the action client-side too so the
            // cashier doesn't lose the cart on a server reject.
            if (this.holdBlockedByManual() || this.hasDealItems()) {
                this.showToast(window.TXT.manual_deals_billing_only_hold, 'error');
                return null;
            }
            const now = Date.now();
            if (now - this.lastHoldTime < 2000) return null;
            this.lastHoldTime = now;
            this.submitting = true;
            // Task 1001: mint once per hold attempt, reuse on every retry so a
            // lost-response retry returns the original order instead of creating
            // a twin. Cleared to null on success (below) / clearCart().
            if (!this.holdAttemptUuid) this.holdAttemptUuid = this._newOfflineUuid();
            let result = null;
            try {
                const res = await fetch('{{ route("pos.restaurant.orders.hold") }}', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ items: this.cart, order_type: this.orderType, table_id: this.selectedTable?.id || null, customer_id: this.selectedCustomer?.id || null, customer_name: this.orderCustomerName || null, customer_phone: this.orderCustomerPhone || null, kitchen_notes: this.kitchenNotes, priority: this.priorityOrder, recalled_order_id: this.recalledOrderId, discount_type: this.discountAmount > 0 ? this.discountType : null, discount_value: this.discountAmount > 0 ? this.discountValue : 0, discount_amount: this.discountAmount, delivery_collection_mode: this.deliveryCollectionMode || (this.orderType === 'delivery' ? 'rider' : 'counter'), delivery_address: this.hasDeliveryPortion() ? ((this.selectedDeliveryAddress || '').trim() || null) : null, hold_uuid: this.holdAttemptUuid }),
                });
                const data = await res.json();
                if (data.success) {
                    // KOT delta (owner, Jul 2026): an UPDATED order (recall → re-hold)
                    // must print ONLY the new/changed lines — kitchen already has the
                    // rest. Capture before clearCart() nulls recalledOrderId.
                    const wasRecall = !!this.recalledOrderId;
                    // Pizza Master feedback (Jul 2026): dine-in KOT ke baad cashier
                    // ko WAPAS tables chart pe le aao — agla order wahin se banta hai.
                    const wasDineIn = this.orderType === 'dine_in';
                    const successMsg = opts.successMessage || data.message;
                    // Task 1001: hold succeeded — next hold is a fresh attempt.
                    this.holdAttemptUuid = null;
                    this.showToast(successMsg, 'success'); this.heldOrders.unshift(data.order); this.clearCart();
                    // Task 1028 save-first switch: caller khud agla qadam chalata
                    // hai (clicked table ka normal flow) — yahan ka tables-page/
                    // picker navigation + focus us raste mein fire na ho.
                    if (opts.stayOnScreen) {
                        // no-op — navigation suppressed
                    } else if (wasDineIn && this.tableBoardEnabled) {
                        // Task 779: Tables-first flow ON → chhota picker NAHI, seedha
                        // full-screen Tables page. $nextTick tak neeche wali KOT-print
                        // branch chal chuki hoti hai, is liye navigateToTablesWhenIdle
                        // ka busy-wait chalti KOT print kabhi nahi kaat'ta. Offline par
                        // purana picker flow (tables page SW-cache mein nahi hoti).
                        if (this.tablesFirstFlow) {
                            // Task 819: Tables-first flow — seedha big Tables screen,
                            // online AND offline (SW ka TABLES_CACHE serve karta hai).
                            this.$nextTick(() => this.navigateToTablesWhenIdle());
                        } else {
                            this.$nextTick(() => this.openTablePicker());
                        }
                    } else {
                        this.$nextTick(() => { this.$refs.customerPhoneInput?.focus(); });
                    }
                    // Auto-print KOT when print_on_hold is enabled, OR when the caller explicitly asked
                    // (e.g. "Send to Kitchen" button always prints a ticket).
                    // SKIPPED when KDS Auto-Print owns ticket printing (owner, Jul 2026) —
                    // the KDS station fires the same ticket, cashier-side = duplicate.
                    if ((this.kitchenSettings.print_on_hold || opts.forcePrintKot) && !this.kdsHandlesKot()) {
                        this.kotPrintOrPopup(data.order.id, wasRecall);
                    } else if (data.kot_delta_queued) {
                        // Task 753 (Pizza Master): server ne recall+append ki chhoti
                        // (delta) KOT khud queue kar di (KDS zinda ho ya band) —
                        // yahan sirf cashier ko confirm karo, dobara fire nahi.
                        this.showToast(window.TXT.kot_sent_to_printer, 'success');
                    } else if (wasRecall && this.kitchenSettings.kds_enabled && this.kitchenSettings.kds_auto_print
                        && (this.silentKotPrint || !this.kdsHandlesKot())) {
                        // Task 753 APPEND-DELTA GUARANTEE: KDS-auto-print config mein
                        // Print-on-Hold OFF + KDS band/idle = add-on delta kahin se
                        // nahi nikalti thi. Silent-print shops: hamesha fire (server
                        // enqueue + KDS fire 2-min dedupe mein jazb — printer routing
                        // server karta hai); non-silent shops: sirf jab KDS board
                        // band ho, warna KDS apne device par sahi printer se chapta hai.
                        this.kotPrintOrPopup(data.order.id, true);
                    }
                    // Task 794: VOID slip — cashier ne recall mein pehle-se-chhapi
                    // dish hatayi / qty ghatayi. Kitchen ko STOP bolna zaroori hai.
                    // Server ne agent job bana di ho (kot_void_queued) to sirf
                    // confirm toast; warna hidden iframe se void-ticket print.
                    // Normal KOT chain se ALAG frame id — dono aik saath fire ho
                    // sakte hain (delta add + void ek hi re-hold mein mumkin).
                    if (data.kot_void_queued) {
                        // Task 928: partial-dish void — signal any open KDS tab to refresh immediately.
                        try { localStorage.setItem('pos_kds_void_signal', Date.now()); } catch(e) {}
                        this.showToast(window.TXT.kot_void_sent, 'success');
                    } else if (data.kot_void_url) {
                        // Task 928: partial-dish void — signal any open KDS tab to refresh immediately.
                        try { localStorage.setItem('pos_kds_void_signal', Date.now()); } catch(e) {}
                        this._printViaIframe('print-kot-void-frame', data.kot_void_url + '&auto_print=1', 'width=380,height=620');
                    }
                    result = data;
                } else { this.showToast(data.message || window.TXT.failed_word, 'error'); }
            } catch (e) {
                const local = await this._localCoreHold();
                if (local && local.success) {
                    result = local; this.heldOrders.unshift(local.order); this.clearCart();
                    // Offline KOT already rides inside the local hold — the agent
                    // prints it from the shop PC; never ask the (unreachable) cloud.
                    this.showToast(local.kot_queued ? window.TXT.held_local_kot_queued : local.message, 'success');
                    if (opts.forcePrintKot && !local.kot_queued) this.trySilentPrint({ type: 'kot', restaurant_order_id: local.order.id });
                } else this.showToast((local && (local.message || local.error)) || window.TXT.network_error, 'error');
            }
            this.submitting = false;
            if (result && this.tableBoardEnabled) this.loadTableStatus(); // Table Board: held table goes red
            return result;
        },

        // Phase 5 — explicit "Send to Kitchen" action.
        // Same persistence as Hold, but always prints a KOT (no payment is taken).
        async sendToKitchen() {
            if (this.cart.length === 0) return;
            await this.holdOrder({ forcePrintKot: true, successMessage: 'Order sent to kitchen' });
        },

        // Phase 5 — re-send an existing held order. Server bumps kot_print_count
        // so the printed ticket is marked "*** UPDATED ***".
        async resendKitchen(order) {
            if (!order || !order.id) return;
            // Task 1379: same verdict as the (hidden) button — a cached/offline
            // copy of this screen must explain itself instead of failing mutely.
            if (!this.canKotReprint) { this.showToast(window.TXT.kot_reprint_not_allowed, 'error'); return; }
            try {
                const res = await fetch('/pos/restaurant/orders/' + order.id + '/resend-kitchen', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                const data = await res.json();
                if (data.success) {
                    this.showToast(window.TXT.resent_to_kitchen_prefix + data.kot_print_count + ')', 'success');
                    this.kotPrintOrPopup(order.id);
                } else {
                    this.showToast(data.message || window.TXT.resend_failed, 'error');
                }
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            }
        },

        // Task 753 MISSED-DELTA RECOVERY — "Akhri Add-on KOT": akhri chhapi KOT
        // batch (+ still-unprinted rows) ka clean delta-style reprint. Physical
        // print fail (spooler/printer) par stamp lag chuka hota tha aur delta
        // hamesha ke liye gum ho jati thi — yeh button use wapas nikalta hai.
        // Stamping server par whereNull-guarded hai: kabhi re-number nahi hota.
        reprintLastKot(order) {
            if (!order || !order.id) return;
            // Task 1379 — see resendKitchen(). Owner 25 Aug 2026: yeh "Aakhri
            // Add-on" hai, poora Re-send nahi — is ka apna alag switch hai.
            if (!this.canKotLastAddon) { this.showToast(window.TXT.kot_reprint_not_allowed, 'error'); return; }
            const url = '/pos/restaurant/orders/' + order.id + '/kitchen-ticket?auto_print=1&batch=last';
            const fallback = () => this._printViaIframe('print-kot-frame', url, 'width=380,height=620');
            if (!this.silentKotPrint) { fallback(); return; }
            this.trySilentPrint({ type: 'kot', restaurant_order_id: order.id, batch: 'last' }).then(ok => {
                if (ok) this.showToast(window.TXT.kot_sent_to_printer, 'success'); else fallback();
            });
        },
        heldMenuLastKot() { const o = this.heldMenu; this.heldMenu = null; if (o) this.reprintLastKot(o); },
        boardLastKot() {
            const t = this.boardMenuTable;
            if (!t || !t.order) return;
            this.reprintLastKot({ id: t.order.id });
            this.boardMenuTable = null;
        },

        // ─── SAVE PROVISIONAL DIRECT — fully isolated from Pay modal ─────
        // Sets provisional flag + uses default 'cash' method, then routes
        // through the existing processPayment pipeline. No modal opens, no
        // keyboard conflict, no checkbox confusion. User can later edit /
        // delete / promote-to-final from F10 (Local) shortcut.
        // ─── EDIT PROVISIONAL IN SALE SCREEN (Jul 2026) ────────────────────
        // ?edit_bill={id} → the server ships the provisional bill (editingBillData);
        // this loads it into the cart. F9 becomes "Update Bill" → PUT updateTransaction
        // (JSON) — the bill STAYS provisional and KEEPS its L-serial. Pay/Hold/KOT are
        // blocked in edit mode: update first, then F10 → Make Final as usual.
        _initEditMode() {
            const eb = this.editingBillData;
            if (!eb || !eb.id) return;
            this.editingBillId = eb.id;
            this.editingBillNumber = eb.invoice_number || '';
            this.deliveryCollectionMode = eb.rider_collection_amount == null ? null : (Number(eb.rider_collection_amount) > 0 ? 'rider' : 'counter');
            this.cart = (eb.items || []).map(i => ({
                cart_uid: 'c' + Date.now() + '_' + Math.random().toString(36).slice(2,9),
                item_id: i.item_id || null,
                item_type: i.item_type || 'product',
                item_name: i.item_name,
                quantity: parseFloat(i.quantity) || 1,
                unit_price: parseFloat(i.unit_price) || 0,
                fulfillment: i.fulfillment || null, line_uid: i.line_uid || null, kot_printed_at: i.kot_printed_at || null, special_notes: i.special_notes || '',
                skip_kitchen: !!i.skip_kitchen, _delivery: !!i.skip_kitchen,
                is_tax_exempt: !!i.is_tax_exempt,
                deal_snapshot: i.deal_snapshot || [], deal_choices: i.deal_choices || [],
                _dealChoiceKey: (i.deal_choices || []).map(c => c.group_id + ':' + c.product_id).join('|'),
                promotion_quote: i.promotion_quote || i.promotion_snapshot || null, item_discount_type: i.item_discount_type || 'percentage', item_discount_value: parseFloat(i.item_discount_value) || 0, showItemDiscount: false,
            }));
            this.orderType = eb.order_type || 'takeaway';
            if (eb.customer_name || eb.customer_phone) {
                this.selectedCustomer = { id: eb.customer_id || null, name: eb.customer_name || window.TXT.customer_word, phone: eb.customer_phone || '' };
            }
            this.discountType = eb.discount_type || 'percentage';
            this.discountValue = parseFloat(eb.discount_value) || 0;
            if (this.discountValue > 0) this.showDiscount = true;
            this.kitchenNotes = eb.notes || '';
            this.recalcDiscount();
            if (this.hasDeliveryPortion()) this.loadCustomerAddresses(eb.delivery_address || '');
        },
        cancelEditMode() {
            window.location.href = '{{ route('pos.invoice.create') }}';
        },
        async updateProvisionalBill() {
            if (this.hasDeliveryPortion() && await this.waitForDeliveryAddress() === false) return;
            if (this.submitting || !this.editingBillId) return;
            if (this.cart.length === 0) { this.showToast(window.TXT.cart_empty_add_or_delete, 'error'); return; }
            if (!navigator.onLine) { this.showToast(window.TXT.offline_update_online_only, 'error'); return; }
            this.submitting = true;
            try {
                const payload = {
                    items: this.cart.map(c => ({
                        name: c.item_name,
                        quantity: c.quantity,
                        unit_price: c.unit_price, promotion_quote: c.promotion_quote || null,
                        item_discount_type: c.item_discount_type || 'percentage', item_discount_value: parseFloat(c.item_discount_value) || 0,
                        type: c.item_type === 'service' ? 'service' : (c.item_type === 'deal' ? 'deal' : 'product'),
                        item_id: c.item_id || null,
                        is_tax_exempt: !!c.is_tax_exempt,
                        fulfillment: c.fulfillment || null, line_uid: c.line_uid || c.cart_uid, special_notes: c.special_notes || null,
                        _manual: (c.item_type === 'manual' || !c.item_id) ? true : false,
                        // KOT par na chhapne wali line (Delivery Charges).
                        skip_kitchen: !!c.skip_kitchen,
                        // Choice ids are display hints until the server resolves
                        // the locked deal configuration and freezes its snapshot.
                        deal_choices: c.item_type === 'deal' ? (c.deal_choices || []) : [],
                        deal_snapshot: c.item_type === 'deal' && Array.isArray(c.deal_snapshot)
                            ? c.deal_snapshot.map(component => ({
                                ...component,
                                recipe_snapshot: Array.isArray(component.recipe_snapshot)
                                    ? component.recipe_snapshot.map(part => ({ ...part }))
                                    : null,
                                tax_facts: component.tax_facts ? { ...component.tax_facts } : null,
                            }))
                            : null,
                    })),
                    // Payment method is chosen at Make Final time — keep the bill's own.
                    payment_method: (this.editingBillData && this.editingBillData.payment_method) || 'cash',
                    discount_type: this.discountType || 'percentage',
                    discount_value: this.discountAmount > 0 ? this.discountValue : 0,
                    customer_id: this.selectedCustomer?.id || null,
                    customer_name: this.orderCustomerName || null,
                    customer_phone: this.orderCustomerPhone || null,
                    delivery_collection_mode: this.deliveryCollectionMode || (this.orderType === 'delivery' ? 'rider' : 'counter'), delivery_address: this.hasDeliveryPortion() ? ((this.selectedDeliveryAddress || '').trim() || null) : null,
                    kitchen_notes: this.kitchenNotes,
                    terminal_id: (this.editingBillData && this.editingBillData.terminal_id) || null,
                };
                const res = await fetch('{{ url('/pos/transaction') }}/' + this.editingBillId, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(payload),
                });
                const data = await res.json().catch(() => null);
                if (res.ok && data && data.success) {
                    // Clean reload = guaranteed fresh state; toast rides the ?updated= param.
                    window.location.href = '{{ route('pos.invoice.create') }}?updated=' + encodeURIComponent(data.invoice_number || this.editingBillNumber);
                    return;
                }
                const msg = (data && (data.message || (data.errors && Object.values(data.errors)[0] && Object.values(data.errors)[0][0]))) || window.TXT.update_failed_try_again;
                this.showToast(msg, 'error');
            } catch (e) {
                console.error('[edit-bill] update failed', e);
                this.showToast(window.TXT.network_error_update_not_saved, 'error');
            } finally {
                this.submitting = false;
            }
        },

        async saveProvisionalDirect() {
            if (this.submitting) return;
            if (this.cart.length === 0) { this.showToast(window.TXT.cart_is_empty, 'error'); return; }
            // EDIT MODE: F9 = Update Bill (canProvisional gate skipped — the bill
            // already IS provisional, whatever its order type).
            if (this.editingBillId) return this.updateProvisionalBill();
            // Order-type flow rule: provisional bills are DELIVERY-only on restaurant
            // companies. Dine-In uses Hold/KOT/recall; Takeaway pays direct final.
            // Backend enforces the same rule (defence-in-depth).
            if (!this.canProvisional()) {
                this.showToast(this.orderType === 'dine_in' ? 'Dine-In uses Hold / KOT — provisional bills are for Delivery orders only.' : 'Takeaway is billed directly — provisional bills are for Delivery orders only.', 'error');
                return;
            }
            this.saveAsProvisional = true;
            this.showPayModal = false;
            // Task 514: direct provisional save = no checkbox surface — company
            // default use karo, stale per-bill untick inherit na ho.
            this.payPrintReceipt = this.billPrintDefault(this.orderType);
            await this.processPayment('cash');
        },

        // QUICK CASH PAY (owner, Aug 2026) — single init point for the prominent
        // on-screen CASH shortcut and the Alt+1 chord. Both start a FRESH normal
        // checkout (never a held/provisional/restaurant flow):
        //   • cashReceivedEnabled ON  → open the existing Pay modal preselected to
        //     Cash so the Cash Received / Change (Wapsi) fields are shown; the
        //     cashier confirms there. processPayment stays untouched.
        //   • cashReceivedEnabled OFF → preserve today's direct one-tap finalize.
        // Guards mirror the CASH button's :disabled (empty cart / submitting).
        async preparePayment() {
            if (this.incomingOrderId && this.recalledCartDirty()) {
                if (!await this.saveIncomingOrder()) return false;
            }
            this.showPayModal = true;
            return true;
        },

        async quickCashPay() {
            if (this.cart.length === 0 || this.submitting) return;
            if (this.incomingOrderId && this.recalledCartDirty() && !await this.saveIncomingOrder()) return;
            // Fresh normal checkout — clear any stale held/provisional routing so
            // processPayment (which checks payingHeldOrderId first) can never
            // divert this cart to a held-order pay.
            this.payingHeldOrderId = null;
            this.saveAsProvisional = false;
            this.payMethodIndex = 0;
            this.payPrintReceipt = this.billPrintDefault(this.orderType);
            if (this.cashReceivedEnabled) {
                // Ride the Cash preselect into the pay-modal x-effect (it resets
                // payMethodIndex to 0 unless payPreselect === 1), then open it so
                // the Cash Received / Change fields render before confirm.
                this.payPreselect = 0;
                this.submitting = false;
                this.showPayModal = true;
                return;
            }
            // Direct one-tap finalize (unchanged behaviour when the box is OFF).
            this.processPayment('cash');
        },

        confirmDeliveryWithoutContact() {
            if (!this.isRestaurantMode || this.orderType !== 'delivery' || this.payingHeldOrderId
                || this.hasMixedService() || !this.cart.length) return true;
            if (this.orderCustomerPhone?.trim() && this.selectedDeliveryAddress?.trim()) return true;
            return window.confirm(@json(__('pos-checkout.delivery_without_contact_confirm')));
        },

        async processPayment(method) {
            if (this.submitting) return;
            if (this.hasDeliveryPortion() && await this.waitForDeliveryAddress() === false) return;
            if (this.submitting || !this.confirmDeliveryWithoutContact()) return;
            if (this.staffDiscount) {
                if (!this.staffDiscount.employee_id || this.staffDiscount.reason.trim().length < 3 || this.saveAsProvisional) { this.showToast(window.TXT.sale_staff_payment_instructions, 'error'); return; }
                if (this.staffDiscountRequest && this.staffDiscountRequest.status !== 'approved') { this.showToast(window.TXT.sale_staff_check_before_payment, 'error'); return; }
                if (this.staffDiscountRequest?.status === 'approved') this.reserveWaWindow(this.orderCustomerPhone);
                return await this.processPaymentManual(method, false, !this.payPrintReceipt);
            }
            if (!this.confirmRecalledAdditions()) return;
            if (this.hasMixedService() && this.hasDeliveryPortion() && (!this.orderCustomerPhone || !this.selectedDeliveryAddress?.trim())) { this.showToast(window.TXT.fulfill_delivery_contact, 'error'); return; }
            if (this.submitting) return;
            if (this.incomingOrderId && this.recalledCartDirty() && !await this.saveIncomingOrder()) return;
            // A recalled/held online-marked order has already chosen its payment
            // state. Cash/Card shortcuts from an older tab must not recollect it.
            if (this.payingOrderAwaitingOnline()) method = 'qr_payment';
            // Cash Received / Wapsi: snapshot the entered cash for the success popup
            // (client-side display works for BOTH cart sales and held-order pays).
            this.lastCashReceived = (method === 'cash') ? (parseFloat(this.cashReceived) || 0) : 0;
            // EDIT MODE: payments are blocked — update the bill (F9), then use
            // F10 → Make Final (the promote path owns quota/serial/PRA rules).
            if (this.editingBillId) {
                this.showPayModal = false;
                this.showToast(window.TXT.edit_mode_f9_then_f10, 'error');
                return;
            }
            // Capture provisional flag once at submission start so a stray
            // re-render/checkbox toggle mid-flight cannot flip the path.
            const provisional = !!this.saveAsProvisional;
            // Task 514: per-bill receipt print choice snapshot (checkbox unticked =
            // skip SIRF is bill ki receipt auto-print; KOT/PRA/popup untouched).
            const skipReceipt = !this.payPrintReceipt;

            // Task 1036: reserve the WhatsApp auto-open tab INSIDE this gesture
            // (synchronously, before any await) — provisionals are never shared.
            if (!provisional) this.reserveWaWindow(this.orderCustomerPhone);

            if (this.payingHeldOrderId) {
                this.submitting = true; this.stockError = '';
                const paidHeld = await this.payHeldOrderDirect(this.payingHeldOrderId, method, null, provisional, null, skipReceipt);
                this.submitting = false;
                if (!paidHeld) {
                    // Pay failed (stock / already paid / quota) — the order is still
                    // held and payingHeldOrderId stays set, so the pay modal (with
                    // the stockError banner when applicable) remains open for retry
                    // or Escape. Do NOT force-close it here or the banner dies.
                    return;
                }
                this.payingHeldOrderId = null;
                this.showPayModal = false; this.saveAsProvisional = false;
                return;
            }

            if (this.cart.length === 0) return;

            // Manual-cart bypass — when cart contains "+ Manual" or Quick Type
            // manual entries (item_id=null, item_type='manual'), the restaurant
            // hold endpoint rejects them (validates item_id required|integer).
            // Route directly to pos.invoice.store which has lax per-item
            // validation and supports manual lines end-to-end. This path skips
            // restaurant_orders/KOT entirely — manual items are billing-only by
            // design and the "Send to Kitchen" button is already disabled when
            // hasManualItems() is true (see Pay button area).
            // Retail POS (non-restaurant) companies: restaurant hold endpoint
            // returns 403. Route ALL payments through processPaymentManual
            // which posts directly to pos.invoice.store (universal endpoint).
            // P7: incoming waiter carts ALWAYS bill via the manual path — their
            // restaurant order already exists; the hold endpoint would duplicate it.
            // Table-required guard (owner, 9 Aug 2026): a Dine-In sale — held OR
            // paid immediately — must not punch without a table when the company
            // manages tables. Incoming waiter orders are exempt (order already
            // exists; legacy tableless ones must stay settleable).
            if (this.tableBoardEnabled && this.orderType === 'dine_in' && !this.selectedTable && !this.incomingOrderId) {
                this.showToast(window.TXT.dine_in_table_required, 'error');
                this.openTablePicker();
                return;
            }
            if (!this.isRestaurantMode || this.hasManualItems() || this.hasDealItems() || this.incomingOrderId) {
                return await this.processPaymentManual(method, provisional, skipReceipt);
            }

            // Task 994: HARD double-submit guard — while a pay request is in
            // flight (button spinner showing), Enter / 1 / 2 / a second tap must
            // be a no-op, not a second request.
            if (this.submitting) return;
            const now = Date.now();
            // Debounce toast (architect, 26 Jul 2026): one-tap CASH/CARD made this
            // 3s guard easily reachable in fast shops — a SILENT return looked like
            // a dead button. Tell the cashier instead of ignoring the tap.
            if (now - this.lastPayTime < 3000) { this.showToast(window.TXT.wait_prev_bill_saved, 'error'); return; }
            this.lastPayTime = now;
            this.submitting = true; this.stockError = '';
            // Task 994: one idempotency uuid per SALE attempt — reused across
            // retries of this same cart so the server can dedupe a retry whose
            // first attempt succeeded but lost the response mid-flight.
            if (!this.payAttemptUuid) this.payAttemptUuid = this._newOfflineUuid();
            try {
                const holdRequest = () => this.fetchWithTimeout('{{ route("pos.restaurant.orders.hold") }}', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    // billing_flow — this is the INTERNAL hold-then-pay billing pass-through
                    // (normal final sale on restaurant companies), NOT an explicit Hold/KOT
                    // action. Backend skips the dine_in-only flow gate when this flag is set;
                    // the explicit Hold button / F5 (holdOrder fn above) sends no flag and
                    // stays gated client + server.
                    body: JSON.stringify({ items: this.cart, order_type: this.orderType, table_id: this.selectedTable?.id || null, customer_id: this.selectedCustomer?.id || null, customer_name: this.orderCustomerName || null, customer_phone: this.orderCustomerPhone || null, kitchen_notes: this.kitchenNotes, priority: this.priorityOrder, recalled_order_id: this.recalledOrderId, discount_type: this.discountAmount > 0 ? this.discountType : null, discount_value: this.discountAmount > 0 ? this.discountValue : 0, discount_amount: this.discountAmount, billing_flow: true, pay_uuid: this.payAttemptUuid, delivery_collection_mode: this.deliveryCollectionMode || (this.orderType === 'delivery' ? 'rider' : 'counter'), delivery_address: this.hasDeliveryPortion() ? ((this.selectedDeliveryAddress || '').trim() || null) : null }),
                });
                let holdRes;
                try {
                    holdRes = await holdRequest();
                } catch (firstNetworkError) {
                    // One automatic retry fixes brief Wi-Fi/proxy drops. The same
                    // pay_uuid rides both attempts, so a lost successful response
                    // replays the original bill instead of creating a duplicate.
                    if (this._isTimeoutError(firstNetworkError)) throw firstNetworkError;
                    console.warn('[processPayment] hold fetch failed once — retrying safely', firstNetworkError);
                    await new Promise(resolve => setTimeout(resolve, 700));
                    holdRes = await holdRequest();
                }
                if (!holdRes.ok) {
                    const bodyText = await holdRes.text().catch(() => '');
                    console.error('[holdOrder] HTTP', holdRes.status, holdRes.statusText, bodyText.slice(0, 500));
                    // Surface the backend's real reason (invalid table/customer, manual
                    // line, product not found) instead of a generic "Hold HTTP 400".
                    let holdErr = null;
                    try { holdErr = JSON.parse(bodyText); } catch (_) {}
                    throw new Error((holdErr && holdErr.message) || ('Hold HTTP ' + holdRes.status + ' ' + holdRes.statusText));
                }
                const holdData = await holdRes.json();
                if (!holdData.success) { this.showToast(holdData.message || window.TXT.failed_word, 'error'); this.submitting = false; return; }
                const savedTotal = this.totalAmount;
                // Task 994: REPLAY — the previous attempt's pay already succeeded
                // server-side (response was lost); the server returned the ORIGINAL
                // bill instead of re-holding. Jump straight to the pay-success
                // handling: receipt popup + auto-print chain fire now (they never
                // fired on the lost attempt), and NO duplicate bill/KOT exists.
                if (holdData.already_paid) {
                    this.payAttemptUuid = null;
                    this.recalledOrderId = null;
                    this.applyPaySuccess(holdData, holdData.order_id || null, method, savedTotal, this.orderType, skipReceipt, provisional, null);
                    this.clearCart();
                    this.$nextTick(() => { this.$refs.customerPhoneInput?.focus(); });
                    this.showPayModal = false; this.submitting = false; this.saveAsProvisional = false;
                    return;
                }
                const paid = await this.payHeldOrderDirect(holdData.order.id, method, savedTotal, provisional, null, skipReceipt, this.payAttemptUuid);
                if (!paid) {
                    // Pay failed — KEEP the cart for instant retry and remember the
                    // freshly-created held order so the next Pay REUSES it via
                    // recalled_order_id (hold endpoint cancels+replaces it) instead
                    // of minting a duplicate 'held' row per attempt (Frost & Brew
                    // live issue accumulated 4 orphan held orders this way).
                    // payAttemptUuid intentionally NOT cleared — the retry must ride
                    // the same uuid so the server can dedupe a lost-response success.
                    this.recalledOrderId = holdData.order.id;
                    // Task 1028: cart is waqt bilkul wahi hai jo abhi hold hua —
                    // baseline yahin le lo taake BAAD ki edits hi dirty ginein.
                    this._recallCartBaseline = this.cartEditFingerprint();
                    this.submitting = false;
                    return;
                }
                this.payAttemptUuid = null; // sale done — next sale mints a fresh key
                this.clearCart();
                // Auto-focus phone input → ready for next sale, NO dead focus.
                this.$nextTick(() => { this.$refs.customerPhoneInput?.focus(); });
            } catch (e) {
                console.error('[processPayment] FAIL', e);
                // Task 994: a TIMEOUT gets its own message — cashier must know the
                // retry is safe (same uuid = server replays, never duplicates).
                if (this._isTimeoutError(e)) {
                    this.showToast(window.TXT.pay_timeout_retry, 'error');
                } else {
                    this.showToast(window.TXT.pay_network_retry, 'error');
                }
                // Keep the payment sheet open with the complete cart intact. A
                // second Pay press reuses payAttemptUuid and is safe by design.
                this.showPayModal = true;
                this.submitting = false;
                return;
            }
            this.showPayModal = false; this.submitting = false; this.saveAsProvisional = false;
        },

        // Manual-cart payment path — POSTs cart directly to pos.invoice.store
        // (PosController::storeInvoice). That endpoint has lax per-item
        // validation (only name/qty/unit_price required) and supports manual
        // lines via the `_manual: true` flag (which suppresses auto-create-as-
        // master-product in resolveItemExemptions). Returns JSON when
        // wantsJson() — same shape used by payHeldOrderDirect for receipt
        // modal rendering.
        async processPaymentManual(method, provisional = false, skipReceipt = false) {
            const wasStaffDiscount = !!this.staffDiscount;
            const staffNeedsTransactionKot = wasStaffDiscount && this.isRestaurantMode && !this.incomingOrderId && !this.recalledOrderId && !this.payingHeldOrderId && this.cart.some(item => item.item_id && !item.skip_kitchen);
            if (!window.PosDealAllocation && this.cart.some(i => i.item_type === 'deal')) { this.showToast(window.TXT.deal_calculation_unavailable, 'error'); return; }
            if (!this.confirmRecalledAdditions()) return;
            if (this.hasDeliveryPortion() && await this.waitForDeliveryAddress() === false) return;
            // Task 994: hard double-submit guard (mirrors processPayment).
            if (this.submitting) return;
            const now = Date.now();
            // Same debounce toast as processPayment — one-tap must never look dead.
            if (now - this.lastPayTime < 3000) { this.showToast(window.TXT.wait_prev_bill_saved, 'error'); return; }
            this.lastPayTime = now;
            this.submitting = true; this.stockError = '';
            const savedTotal = this.totalAmount;
            if (!this.payAttemptUuid) this.payAttemptUuid = this._newOfflineUuid();
            try {
                // storeInvoice expects: items[].{name, quantity, unit_price, type?, item_id?, is_tax_exempt?, _manual?}
                // and discount_type/value/payment_method at top level.
                const payload = {
                    items: this.cart.map(c => ({
                        name: c.item_name,
                        quantity: c.quantity,
                        unit_price: c.unit_price, promotion_quote: c.promotion_quote || null,
                        item_discount_type: c.item_discount_type || 'percentage', item_discount_value: parseFloat(c.item_discount_value) || 0,
                        type: c.item_type === 'service' ? 'service' : (c.item_type === 'deal' ? 'deal' : 'product'),
                        item_id: c.item_id || null,
                        is_tax_exempt: !!c.is_tax_exempt,
                        fulfillment: c.fulfillment || null, line_uid: c.line_uid || c.cart_uid, special_notes: c.special_notes || null,
                        // Flag manual cart lines so the backend doesn't auto-
                        // create a permanent product for them.
                        _manual: (c.item_type === 'manual' || !c.item_id) ? true : false,
                        // KOT par na chhapne wali line (Delivery Charges) — server
                        // isay sirf manual lines par manta hai.
                        skip_kitchen: !!c.skip_kitchen,
                        // Deal choice ids plus the rich browser snapshot must ride
                        // every online/offline attempt. The server still rebuilds
                        // and locks authoritative facts; these fields preserve the
                        // selected required options and detect stale/tampered carts.
                        deal_choices: c.item_type === 'deal' ? (c.deal_choices || []) : [],
                        deal_snapshot: c.item_type === 'deal' && Array.isArray(c.deal_snapshot)
                            ? c.deal_snapshot.map(component => ({
                                ...component,
                                recipe_snapshot: Array.isArray(component.recipe_snapshot)
                                    ? component.recipe_snapshot.map(part => ({ ...part }))
                                    : null,
                                tax_facts: component.tax_facts ? { ...component.tax_facts } : null,
                            }))
                            : null,
                    })),
                    payment_method: method,
                    fbr_service_charge: this.imsFee,
                    // Cash Received / Wapsi — server stores cash_received + change_due
                    // so the printed receipt (agent silent print incl.) carries them.
                    cash_received: (method === 'cash' && parseFloat(this.cashReceived) > 0) ? parseFloat(this.cashReceived) : null,
                    // Order-type flow rules (owner, Jul 2026): backend gates
                    // provisional saves to Delivery-only for restaurant companies.
                    order_type: this.orderType,
                    discount_type: this.discountType || 'percentage',
                    discount_value: this.discountAmount > 0 ? this.discountValue : 0,
                    customer_id: this.selectedCustomer?.id || null,
                    customer_name: this.orderCustomerName || null,
                    customer_phone: this.orderCustomerPhone || null,
                    // Item #1: delivery-address snapshot — only rides on Delivery orders.
                    delivery_collection_mode: this.deliveryCollectionMode || (this.orderType === 'delivery' ? 'rider' : 'counter'), delivery_address: this.hasDeliveryPortion() ? ((this.selectedDeliveryAddress || '').trim() || null) : null,
                    kitchen_notes: this.kitchenNotes,
                    // Dine-In picker — backend auto-frees this reserved table once the
                    // bill is stored (reserved → available; occupied untouched).
                    table_id: this.selectedTable?.id || null,
                    // PROVISIONAL BILL FLOW — when true, storeInvoice forces
                    // pra_status='local' regardless of company.pra_reporting_enabled
                    // and skips PRA submission. Bill stays editable / deletable.
                    save_as_provisional: !!provisional,
                    // Task 646: waiter order loaded in the cart — FINAL bills carry
                    // its id so storeInvoice settles it (links pos_transaction_id)
                    // BEFORE responding: the very first receipt print can then show
                    // the "Waiter:" line. Provisionals never consume the order.
                    incoming_order_id: (!provisional && this.incomingOrderId) ? this.incomingOrderId : null,
                    expected_incoming_revision: (!provisional && this.incomingOrderId) ? this.incomingEditRevision : null,
                    // Parked (recalled) restaurant order — ab delivery order bhi
                    // hold ho sakta hai, aur delivery fee ki wajah se uski adaigi
                    // ISI manual raste se aati hai. Bina is id ke woh parked order
                    // khula reh jata aur roz ka day-close block kar deta.
                    // Provisionals kabhi settle nahi karte (bill final hi nahi).
                    recalled_order_id: (!provisional && (this.recalledOrderId || (this.staffDiscount && this.payingHeldOrderId))) ? (this.recalledOrderId || this.payingHeldOrderId) : null,
                    // Online-adaigi ki tasdeeq isi waiter order ke saath jati hai,
                    // warna server (jaiz taur par) dobara rok deta hai.
                    online_payment_confirmed: (() => { const oid = this.incomingOrderId || this.recalledOrderId; return !!(oid && this._onlineOkByOrder[oid]); })(),
                    // OFFLINE-FIRST dedupe key rides on EVERY attempt (online too).
                    // If the response is lost mid-flight (flaky WiFi: server saved
                    // the bill but the reply never arrived), the queued replay
                    // carries the SAME uuid → server's replay guard returns the
                    // existing bill instead of creating a duplicate.
                    offline_uuid: this.payAttemptUuid,
                    // Task 1349: COUNTER attribution — the device's remembered
                    // counter. Inside the payload on purpose: an offline-queued
                    // bill then replays with its ORIGINAL counter. Server
                    // re-validates (company-scoped + active) and stamps NULL if
                    // the counter is gone — a sale is never blocked over it.
                    terminal_id: this.terminalId || null,
                };
                if (this.staffDiscount) {
                    if (!navigator.onLine) throw new Error('Staff discount approval and payment require an online connection.');
                    payload.offline_uuid = this.staffDiscount.request_uuid;
                    this.payAttemptUuid = payload.offline_uuid;
                    if (this.staffDiscountRequest) {
                        payload.staff_discount_request_id = this.staffDiscountRequest.id;
                        payload.staff_discount_revision = this.staffDiscountRequest.revision;
                    } else payload.staff_discount = {...this.staffDiscount, employee_id:Number(this.staffDiscount.employee_id)};
                }
                // OFFLINE-FIRST (Jul 2026): no internet → queue the bill on this
                // device (IndexedDB) and keep billing. Sync engine replays it.
                // Task 117: NEW offline queueing is plan-gated (Business+). Cart
                // stays intact so the cashier can retry when internet returns.
                if (!navigator.onLine && !this.offlineAllowed) {
                    this.showToast(window.TXT.offline_plan_locked, 'error');
                    this.submitting = false;
                    return;
                }
                if (!navigator.onLine) {
                    if (await this.queueOfflineBill(payload, method, savedTotal, skipReceipt) === false) {
                        this.submitting = false; this.showPayModal = true; return;
                    }
                    this.showPayModal = false;
                    this.submitting = false;
                    this.saveAsProvisional = false;
                    return;
                }
                let res;
                try {
                    // Task 994: hard 20s timeout — a HUNG server (reachable but not
                    // answering) must not freeze the pay button for minutes. An
                    // aborted request falls into the same offline-queue path below;
                    // the payload's offline_uuid dedupes server-side if the hung
                    // attempt actually succeeded, so no duplicate bill either way.
                    res = await this.fetchWithTimeout('{{ route("pos.invoice.store") }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify(payload),
                    });
                } catch (netErr) {
                    if (this.staffDiscount) throw new Error('Connection interrupted. Keep this cart and retry with the same request key.');
                    // fetch threw = server unreachable (WiFi says "connected" but
                    // internet is dead) OR timed out. Same offline path — HTTP
                    // errors from a REACHABLE server never land here.
                    console.warn('[storeInvoice] network unreachable/timeout — queueing offline', netErr);
                    // Preserve the established plan eligibility boundary before
                    // trying the optional Desktop lane.
                    if (!this.offlineAllowed) {
                        this.showToast(window.TXT.offline_plan_locked, 'error');
                        this.submitting = false;
                        return;
                    }
                    if (await this.acceptLocalCoreSale(payload, method, savedTotal, skipReceipt)) {
                        this.showPayModal = false;
                        this.submitting = false;
                        this.saveAsProvisional = false;
                        return;
                    }
                    if (await this.queueOfflineBill(payload, method, savedTotal, skipReceipt) === false) {
                        this.submitting = false; this.showPayModal = true; return;
                    }
                    this.showPayModal = false;
                    this.submitting = false;
                    this.saveAsProvisional = false;
                    return;
                }
                let data = null;
                let rawBody = '';
                try { rawBody = await res.text(); data = JSON.parse(rawBody); } catch(_) {}
                if (res.ok && data?.approval_pending) {
                    this.staffDiscountRequest = {id:data.request_id,revision:data.revision,status:'pending'};
                    this.showToast(data.message, 'success'); this.submitting = false; return;
                }
                if (!res.ok || !data || !data.success) {
                    console.error('[storeInvoice] HTTP', res.status, res.statusText, rawBody.slice(0, 500));
                    const msg = (data && (data.message || data.error)) || ('Failed (HTTP ' + res.status + ') — F12 console');
                    // Task 216: quota-full 403 where the backend says a provisional retry
                    // would pass the flow rules → offer a one-click provisional save
                    // instead of a dead-end error. confirm() cancel = keep the plain error.
                    if (res.status === 403 && data && data.quota_full && data.provisional_allowed && !provisional) {
                        this.submitting = false;
                        if (confirm(window.TXT.quota_provisional_prompt || msg)) {
                            this.lastPayTime = 0; // bypass the 3s double-tap debounce for this deliberate retry
                            return await this.processPaymentManual(method, true, skipReceipt);
                        }
                    }
                    // ONLINE ADAIGI: server ne is waiter order ko bina tasdeeq final
                    // karne se roka. Wohi modal khole jo held-row ki pay par khulta
                    // hai; HAAN par yehi pay dobara chalti hai — gate transaction se
                    // PEHLE lagta hai, is liye koi adhoora bill peeche nahi rehta.
                    if (res.status === 422 && data && data.code === 'online_payment_awaited') {
                        this.submitting = false;
                        this.onlineConfirm = {
                            // Parked order bhi isi gate se rukta hai (delivery fee
                            // wala cart yahin se pay hota hai) — HAAN wale nishan ko
                            // usi order par lagao jo asal mein settle hoga.
                            orderId: this.incomingOrderId || this.recalledOrderId,
                            total: Number(data.online_total_amount ?? savedTotal ?? 0),
                            retry: async () => {
                                this.lastPayTime = 0; // deliberate retry — 3s debounce bypass
                                await this.processPaymentManual(method, provisional, skipReceipt);
                            },
                        };
                        return;
                    }
                    this.showToast(msg, 'error');
                    this.submitting = false;
                    return;
                }
                if (data.receipt_unavailable) {
                    // Accepted before cleanup: acknowledge without KOT, receipt,
                    // WhatsApp, waiter mutation or another payment attempt.
                    this.setWaBill({});
                    this.clearCart();
                    this.showPayModal = false;
                    this.submitting = false;
                    this.saveAsProvisional = false;
                    this.showToast(data.message, 'success');
                    return;
                }
                // Mirror payHeldOrderDirect success path so receipt modal works.
                console.log('[storeInvoice] OK response:', data);
                this.staffDiscount = null; this.staffDiscountRequest = null;
                console.log('[storeInvoice] isRestaurantMode=', this.isRestaurantMode, 'transaction_id=', data.transaction_id);
                this.lastIsOffline = false;
                this.lastOfflineRec = null;
                this.lastInvoiceNumber = data.invoice_number || '';
                this.lastTransactionId = data.transaction_id || null;
                // P7: waiter-origin sales DO have a restaurant order — keep its id so
                // the receipt popup's KOT button can reprint the full kitchen ticket.
                this.lastOrderId = this.incomingOrderId || null;
                this.lastTxnKotId = null; // fresh sale — purani promoted-KOT id clear
                // Task 1379: server-confirmed "kitchen ne ye lines abhi tak nahi dekhin".
                // Same flag the auto-print chain uses below, so the popup's KOT button
                // knows whether pressing it would be a first send or a reprint.
                this.lastKotPending = !!data.kot_pending;
                // Task 1025: paid bill ki order type ka snapshot — clearCart/reset ke
                // baad tables-first wapsi isi se faisla karti hai (live widget se nahi).
                this.lastOrderType = this.orderType || null;
                // The server's settled bill is authoritative; the pre-pay quote
                // can be stale when discount/tax/payment method changed.
                this.lastTotal = Number(data.total_amount ?? savedTotal ?? 0);
                this.lastPaymentMethod = data.payment_method || method;
                this.lastChangeDue = Number(data.change_due ?? (this.lastPaymentMethod === 'cash' ? Math.max(0, this.lastCashReceived - this.lastTotal) : 0));
                this.lastPraNumber = data.pra_invoice_number || '';
                this.lastPraStatus = data.pra_status || '';
                this.lastWaiterName = (this.incomingOrderInfo && this.incomingOrderInfo.waiter) ? this.incomingOrderInfo.waiter : '';
                this.lastItemsCount = (this.cart || []).reduce((s, i) => s + (parseFloat(i.quantity) || 0), 0);
                this.lastSaleAt = Date.now();
                this.setWaBill(data); // Task 1036: WhatsApp Bill button/auto-open
                this.showReceipt = true;
                this.scheduleReceiptAutoClose();
                this.startPraPoll(); // Task 655: agent-mode 'pending' → badge + receipt auto-flip
                this.$nextTick(() => { setTimeout(() => this.triggerConfetti(), 300); });
                // Auto-print receipt for manual-cart bills too (parity with held-order pay).
                // DELIVERY bills saved here (provisional rider khata + manual-cart finals)
                // have NO restaurant order — KOT prints from the TRANSACTION (ZFC 28 Jul 2026).
                // "Payment pehle, KOT baad" (1 Aug 2026): toggle ON ho to PROVISIONAL
                // delivery bills (pra_status 'local') par KOT ruk jati hai — promote
                // (payment confirm) par nikalti hai. Final bills = payment ho chuki → KOT abhi.
                const kotHeldForPayment = !!this.kitchenSettings.delivery_kot_after_payment
                    && this.orderType === 'delivery' && (data.pra_status === 'local');
                const txnKotId = ((this.isRestaurantMode && this.orderType === 'delivery' && !this.incomingOrderId || staffNeedsTransactionKot) && !kotHeldForPayment)
                    ? (data.transaction_id || null) : null;
                if (kotHeldForPayment) this.showToast(window.TXT.kot_held_until_payment, 'info');
                // Task 1356: waiter-origin final bills DO have a restaurant order.
                // The server tells us when that order still has never-printed lines
                // (waiter's own KOT never reached a printer) — only THEN do we pass
                // its id so the safety net can fire. A normally-printed waiter order
                // reports kot_pending=false, so settling it prints nothing (unchanged).
                const rescueKotOrderId = (data.kot_pending && data.kot_order_id) ? data.kot_order_id : null;
                if (!data.replayed) { this.runAutoPrintChain(rescueKotOrderId, this.orderType, txnKotId, skipReceipt, false, !!data.kot_pending); }
                // P7: settle the linked waiter order (atomic server-side claim) —
                // frees the table and clears it from every cashier's Incoming list.
                // FINAL bills only: a provisional is editable/deletable, so it must
                // NOT consume the waiter order — the order stays in Incoming until
                // a final settles it (conscious decision per review).
                if (this.incomingOrderId && data.transaction_id && !provisional) {
                    // Task 880 moved settleWaiterOrder inside the DB transaction, so
                    // storeInvoice always returns waiter_order_settled:true for final
                    // waiter bills. The client-side completeIncomingOrder fallback
                    // (Task 646) is removed. If the flag is ever missing or false, we
                    // surface a visible error immediately — no silent paper-over.
                    if (data.waiter_order_settled !== true) {
                        console.error('[processPaymentManual] waiter_order_settled missing/false', data);
                        this.showToast((window.TXT.waiter_settle_failed || 'Waiter order settle failed — please refresh and check Incoming Orders.'), 'error');
                    }
                    this.loadIncoming();
                }
                this.clearCart();
                this.$nextTick(() => { this.$refs.customerPhoneInput?.focus(); });
                // Refresh provisional badge count if this save was provisional.
                if (provisional) { this.loadLocalBills(); }
                // Refresh failed badge — successful sales might leave a previous fail intact.
                this.loadFailedBills();
                this.loadReprintBills(); // Akhri Bills strip stays current
                if (this.tableBoardEnabled) this.loadTableStatus(); // Table Board: settled table frees up
                // This sale reached the server → we're online. Drain any bills
                // still queued from an earlier outage.
                if (this.offlineQueueCount > 0) this.syncOfflineBills();
            } catch (e) {
                console.error('[processPaymentManual] FAIL', e);
                this.showToast(window.TXT.manual_pay_failed + (e?.message || e?.name || 'unknown') + ' — F12 console', 'error');
            }
            this.showPayModal = false;
            this.submitting = false;
            this.saveAsProvisional = false;
        },

        payingHeldOrderId: null,

        async payHeldOrder(orderId) {
            if (this.submitting) return;
            const order = this.heldOrders.find(o => Number(o.id) === Number(orderId));
            if (order && order.online_payment_awaited_at) {
                this.showHeldOrders = false;
                await this.payHeldOrderDirect(orderId, 'qr_payment', order.total_amount || 0, false, order.order_type || null, false);
                return;
            }
            this.payingHeldOrderId = orderId;
            this.showHeldOrders = false;
            this.stockError = '';
            this.showPayModal = true;
        },

        // Item #8 — method-aware total estimate for a HELD order shown in the Pay modal.
        // Mirrors RestaurantPosController::payOrder math: subtotal − order discount;
        // tax on non-exempt subtotal scaled by the discount ratio; whole-rupee round.
        // Server total from payOrder JSON remains authoritative for the receipt popup.
        heldOrderEstimate(method) {
            const o = this.heldOrders.find(x => x.id === this.payingHeldOrderId);
            if (!o) return 0;
            const items = o.items || [];
            const sub = items.reduce((s, i) => s + (parseFloat(i.subtotal) || 0), 0);
            const disc = parseFloat(o.discount_amount) || 0;
            const ratio = sub > 0 ? Math.max(0, (sub - disc) / sub) : 1;
            const taxable = items.reduce((sum, item) => {
                const lineTotal = Number(item.subtotal) || 0;
                return sum + (globalThis.PosDealAllocation
                    ? globalThis.PosDealAllocation.taxable(item.deal_snapshot, lineTotal, !!item.is_tax_exempt)
                    : (item.is_tax_exempt ? 0 : lineTotal));
            }, 0);
            const rate = method === 'card'
                ? (this.taxRules['debit_card'] ?? this.taxRules['card'] ?? 8)
                : (this.taxRules['cash'] ?? this.taxRate ?? 16);
            // Inclusive mode: menu total is method-independent (tax already inside) —
            // EXCEPT card-save mode, where a non-menu rate makes the total cheaper.
            if (this.taxInclusive) {
                if (this.taxMenuRate !== null && this.taxMenuRate > 0 && Math.abs(this.taxMenuRate - rate) >= 0.005) {
                    const after = Math.max(0, sub - disc);
                    const taxableAfter = this.r2(taxable * ratio);
                    const exemptShare = this.r2(after - taxableAfter);
                    const base = this.r2(taxableAfter * 100 / (100 + this.taxMenuRate));
                    const tax = this.r2(taxableAfter * rate / (100 + this.taxMenuRate));
                    return Math.round(exemptShare + base + tax) + Number(this.imsFee || 0);
                }
                return Math.round(sub - disc) + Number(this.imsFee || 0);
            }
            const tax = Math.round(this.r2(taxable * ratio) * rate / 100);
            return Math.round(sub - disc + tax) + Number(this.imsFee || 0);
        },
        payingOrderAwaitingOnline() {
            if (this.boardConfirm?.table?.order?.online_payment_awaited_at) return true;
            if (this.payingHeldOrderId) {
                const held = this.heldOrders.find(o => Number(o.id) === Number(this.payingHeldOrderId));
                return !!(held && held.online_payment_awaited_at);
            }
            return !!(this.recalledOrderMeta && this.recalledOrderMeta.online_payment_awaited_at);
        },
        checkoutOnlineQuote: null,
        checkoutOnlineOrderId() {
            return this.payingHeldOrderId || this.incomingOrderId || this.recalledOrderId;
        },
        async loadCheckoutOnlineQuote(orderId) {
            const quote = orderId ? { orderId, amount: null, error: false, request: Symbol() } : null;
            this.checkoutOnlineQuote = quote;
            if (!quote) return;

            try {
                const res = await this.fetchWithTimeout('/pos/restaurant/orders/' + encodeURIComponent(orderId) + '/payment-quote?payment_method=qr_payment', {
                    headers: { 'Accept': 'application/json' },
                    cache: 'no-store',
                });
                if (!res.ok) throw new Error('quote_failed');
                const data = await res.json();
                const amount = Number(data.total_amount);
                if (data.success !== true || Number(data.order_id) !== Number(orderId) || data.total_amount == null || !Number.isFinite(amount)) {
                    throw new Error('quote_invalid');
                }
                quote.amount = amount;
            } catch {
                quote.error = true;
            }
            if (this.showPayModal && this.checkoutOnlineOrderId() === orderId && this.checkoutOnlineQuote?.request === quote.request) {
                this.checkoutOnlineQuote = { ...quote };
            }
        },
        get checkoutOnlineAmount() {
            const quote = this.checkoutOnlineQuote;
            return quote && quote.orderId === this.checkoutOnlineOrderId() ? quote.amount : null;
        },
        get checkoutOnlineAmountText() {
            if (this.checkoutOnlineAmount !== null) return 'Rs. ' + this.checkoutOnlineAmount.toLocaleString();
            return this.checkoutOnlineQuote?.error
                ? {{ Js::from(__('pos.online_quote_unavailable')) }}
                : {{ Js::from(__('pos.online_quote_loading')) }};
        },
        confirmAwaitedPayment() {
            const orderId = this.checkoutOnlineOrderId();
            if (this.submitting || !orderId || this.checkoutOnlineAmount === null) return;
            this._onlineOkByOrder[orderId] = true;
            this.processPayment('qr_payment');
        },
        orderTypeName(type) {
            return type === 'delivery' ? window.TXT.delivery
                : (type === 'dine_in' ? window.TXT.dine_in : window.TXT.takeaway);
        },
        get payModalHasDelivery() {
            const held = this.payingHeldOrderId ? this.heldOrders.find(o => o.id === this.payingHeldOrderId) : null;
            return held ? (held.order_type === 'delivery' || held.items?.some(i => i.fulfillment === 'delivery')) : this.hasDeliveryPortion();
        },
        get payModalRiderCash() {
            const held = this.payingHeldOrderId ? this.heldOrders.find(o => o.id === this.payingHeldOrderId) : null;
            const items = held ? held.items : this.cart;
            const orderType = held?.order_type || this.orderType;
            const mode = this.deliveryCollectionMode || held?.delivery_collection_mode || (orderType === 'delivery' ? 'rider' : 'counter');
            if (this.payingOrderAwaitingOnline() || this.payMethodIndex === 1 || mode !== 'rider' || !items?.some(i => i.fulfillment === 'delivery')) return 0;
            const inclusive = !!this.taxInclusive;
            const rate = Number(this.taxRules?.cash ?? this.taxRate ?? 0);
            const sub = items.reduce((sum, item) => sum + (held ? Number(item.subtotal || 0) : this.getItemTotal(item)), 0);
            const discount = Number(held ? held.discount_amount : this.discountAmount) || 0;
            const ratio = sub > 0 ? Math.max(0, 1 - discount / sub) : 1;
            const r2 = amount => Math.round((amount + Number.EPSILON) * 100) / 100;
            let all = 0, delivery = 0;
            for (const item of items) {
                const base = held ? Number(item.subtotal || 0) : this.getItemTotal(item);
                const net = Math.max(0, r2(base * ratio));
                const weight = Math.round((net + (inclusive || item.is_tax_exempt ? 0 : r2(net * rate / 100))) * 100);
                all += weight;
                if (item.fulfillment === 'delivery' || item.skip_kitchen) delivery += weight;
            }
            return all > 0 ? Math.round(this.payModalTotal * delivery / all * 100) / 100 : 0;
        },
        get payModalCounterCash() { return Math.round((this.payModalTotal - this.payModalRiderCash) * 100) / 100; },
        paymentAmountFor(method) {
            if (this.payingHeldOrderId) return this.heldOrderEstimate(method);
            // Method-aware for the live cart in EVERY tax mode (Jul 2026 redesign):
            // exclusive = card's own (lower) rate, card-save = cheaper card total,
            // plain inclusive = method-independent menu total. Matches the amounts
            // shown on the one-tap CASH/CARD buttons AND what the backend charges.
            return this.cartTotalForMethod(method);
        },
        get payModalTotal() {
            return this.paymentAmountFor(this.payMethodIndex === 1 ? 'card' : 'cash');
        },

        startNewAfterPayment() {
            // Task 779: Tables-first flow ON → "New" bhi bari Tables screen par le jata hai.
            if (this.returnToTablesAfterReceipt()) return;
            this.showReceipt = false;
            this.clearCart();
            this.$nextTick(() => { this.$refs.customerPhoneInput?.focus(); this.$refs.customerPhoneInput?.select(); });
        },

        // ── Task 779: TABLES-FIRST FLOW (return to the big Tables screen) ──────
        // printChainBusy(): TRUE jab tak koi print kaam chal raha hai — queued
        // chain timers, iframe postMessage handlers, ya async print work (silent
        // enqueue fetch / printReceipt ki PRA-grace). Navigation kabhi chalti
        // print nahi kaat'ti; _printViaIframe ka 30s hard ceiling guarantee karta
        // hai ke intezar kabhi hamesha ke liye nahi atakta.
        printChainBusy() {
            return !!((this.pendingPrintTimers && this.pendingPrintTimers.length)
                || (this.printMessageHandlers && this.printMessageHandlers.length)
                || this.printWorkInFlight > 0);
        },
        // Dine-in Hold/KOT ke baad (receipt popup nahi hota) — prints mukammal
        // hote hi full-screen Tables page par chalo.
        navigateToTablesWhenIdle() {
            if (this.tablesReturnPending) return;
            this.tablesReturnPending = true;
            const go = () => { window.location.assign('/pos/restaurant/tables'); };
            if (!this.printChainBusy()) { go(); return; }
            const iv = setInterval(() => {
                if (this.printChainBusy()) return;
                clearInterval(iv);
                go();
            }, 400);
        },
        // Receipt-close gateway: TRUE lautaye to caller kuch na kare (hum popup
        // ko print-chain khatam hone par khud band karke Tables par le jate hain).
        // Task 819: navigator.onLine guard HATA diya — Tables page ab TABLES_CACHE
        // mein hai; offline par bhi cached snapshot milta hai.
        returnToTablesAfterReceipt() {
            if (!this.tablesFirstFlow || !this.tableBoardEnabled) return false;
            // Task 1025 (owner video): Tables par wapsi SIRF dine-in bill ke baad —
            // takeaway/delivery counter sale ka cashier sale screen par hi rehta
            // hai (agla order lena hai, Tables board ka kaam nahi). lastOrderType
            // payment-success par frozen snapshot hai (live widget kabhi nahi).
            // Dine-in Hold/KOT wali navigateToTablesWhenIdle is gate se AZAAD hai.
            if (this.lastOrderType !== 'dine_in') return false;
            if (this.tablesReturnPending) return true; // pehle se raste mein
            this.tablesReturnPending = true;
            const finish = () => { this.showReceipt = false; window.location.assign('/pos/restaurant/tables'); };
            if (!this.printChainBusy()) { finish(); return true; }
            // Prints abhi chal rahi hain → popup khula rehta hai (auto-close ka
            // wahi "wait" usool) — chain drain hote hi band + navigate.
            const iv = setInterval(() => {
                if (this.printChainBusy()) return;
                clearInterval(iv);
                finish();
            }, 400);
            return true;
        },
        // X / Close / Esc — single gateway so tables-first shops return to the board.
        closeReceiptPopup() {
            if (this.returnToTablesAfterReceipt()) return;
            this.showReceipt = false;
        },

        // Track print work so POS navigation can wait for it to drain.
        queuePrintTimer(fn, delay) {
            const id = setTimeout(() => {
                this.pendingPrintTimers = this.pendingPrintTimers.filter(t => t !== id);
                fn();
            }, delay);
            this.pendingPrintTimers.push(id);
            return id;
        },

        // Hidden-iframe print engine — postMessage-based chain.
        // Receipt template (`/pos/restaurant/receipt/...?auto_print=1&_signal=...`) calls
        // window.print() in its own onload then postMessage('pos_print_done') to parent.
        // Parent waits for the signal before chaining the next print, so KOT NEVER fires
        // before the receipt dialog is dismissed (Chrome blocks parent JS during print).
        _printViaIframe(frameId, url, popupSpec, onAfterPrint) {
            const signal = frameId + '_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
            // A later print of the same type must not replace an in-flight document.
            const frame = document.createElement('iframe');
            frame.id = signal;
            frame.style.cssText = 'position:fixed;width:0;height:0;border:none;left:-9999px;top:-9999px;';
            document.body.appendChild(frame);
            const removeHandler = () => {
                window.removeEventListener('message', messageHandler);
                this.printMessageHandlers = this.printMessageHandlers.filter(h => h !== messageHandler);
            };
            let ceilingTimerId = null; // Task 779: 30s hard-fallback timer id (cleared on success)
            const fireOnce = (() => {
                let invoked = false;
                return (result = {accepted: false}) => {
                    if (invoked) return;
                    invoked = true;
                    removeHandler();
                    // Task 779: success par 30s ceiling timer bhi saaf karo — warna woh
                    // pendingPrintTimers mein 30s tak para rehta aur receipt auto-close /
                    // tables-first navigation bila wajah "print chal rahi hai" samajh kar rukti.
                    if (ceilingTimerId) {
                        clearTimeout(ceilingTimerId);
                        this.pendingPrintTimers = this.pendingPrintTimers.filter(t => t !== ceilingTimerId);
                        ceilingTimerId = null;
                    }
                    // FOCUS RECOVERY (customer report Jul 2026 — "direct print shortcut
                    // not working properly"): after the print dialog closes, focus can
                    // stay INSIDE the hidden print iframe. Our shortcuts live on the
                    // PARENT document's keydown listener, so P (reprint) / Enter / Esc
                    // all go dead until the cashier clicks the page. Pull focus back.
                    try {
                        const ae = document.activeElement;
                        if (ae && ae.tagName === 'IFRAME') ae.blur();
                        window.focus();
                    } catch (err) {}
                    frame.remove();
                    if (typeof onAfterPrint === 'function') onAfterPrint(result);
                };
            })();
            const messageHandler = (e) => {
                if (!e.data || e.data.type !== 'pos_print_done' || e.data.signal !== signal) return;
                if (e.source !== frame.contentWindow || e.origin !== window.location.origin) return;
                this.queuePrintTimer(() => fireOnce({accepted: e.data.reason === 'afterprint'}), 50);
            };
            window.addEventListener('message', messageHandler);
            this.printMessageHandlers.push(messageHandler);
            // Hard ceiling — if iframe never signals (load failure / exotic printer driver),
            // advance the chain after 30s so the cashier isn't stuck.
            ceilingTimerId = this.queuePrintTimer(fireOnce, 30000);
            const cacheBustedUrl = url
                + (url.includes('?') ? '&' : '?')
                + '_t=' + Date.now()
                + '&_signal=' + encodeURIComponent(signal);
            frame.src = cacheBustedUrl;
        },

        // ── SILENT PRINTING via Desktop Sync Agent ──────────────────────
        // Enqueue a print job on the server; the agent picks it up and prints
        // directly on the configured printer (no dialog, no popup). Resolves
        // true ONLY on a 2xx {success:true} — anything else (agent offline,
        // feature off server-side, network error) returns false and the caller
        // falls back to the classic popup/iframe print path.
        // Print telemetry beacon (Task #63 — 30 Jul vanished-bill case): report
        // WHY a print didn't fire. sendBeacon survives page unload/navigation
        // (the prime suspect for the lost delivery bill); fetch keepalive is the
        // fallback. Fire-and-forget — never blocks or throws into the sale flow.
        printBeacon(stage, info = {}) {
            try {
                const body = JSON.stringify({
                    stage, ...info,
                    online: navigator.onLine,
                    flags: 'auto=' + (this.autoPrintEnabled ? 1 : 0) + ',silentBill=' + (this.silentBillPrint ? 1 : 0) + ',silentKot=' + (this.silentKotPrint ? 1 : 0) + ',kds=' + (this.kdsHandlesKot() ? 1 : 0),
                    at: new Date().toISOString(),
                });
                const url = '/pos/api/print-telemetry';
                if (navigator.sendBeacon && navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }))) return;
                fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => {});
            } catch (_) {}
        },

        async trySilentPrint(payload, _retry = true) {
            // Task 779: enqueue fetch in flight = print WORK busy — tables-first
            // navigation intezar karti hai (warna fetch page-change par kat jata).
            this.printWorkInFlight++;
            try {
                return await this._trySilentPrintInner(payload, _retry);
            } finally {
                this.printWorkInFlight--;
            }
        },
        async _trySilentPrintInner(payload, _retry = true) {
            if (payload && payload.type === 'bill' && payload.print_attempt_uuid && window.NestPosPrintAttempt) {
                if (!window.NestPosPrintAttempt.canDispatch(navigator.onLine)) {
                    const local = window.NestPosLocal && await window.NestPosLocal.printQueue.enqueue(
                        String(payload.transaction_id),
                        { document: payload }
                    );
                    return (local && local.success)
                        ? { success: true, local: true, pending: true }
                        : false;
                }

                const decision = await window.NestPosPrintAttempt.run({
                    payload,
                    retryDelay: 1200,
                    send: async (samePayload) => {
                        const res = await fetch('/pos/api/print-jobs', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                            body: JSON.stringify(samePayload),
                        });
                        if (!res.ok) {
                            // 5xx may be an upstream failure after the DB commit;
                            // only a semantic 4xx proves this attempt was rejected.
                            return res.status >= 500
                                ? {}
                                : { definitiveFailure: true, retryable: false };
                        }
                        const data = await res.json().catch(() => null);
                        return (data && data.success)
                            ? { accepted: true, data: data }
                            : {};
                    }
                });
                if (decision.state === 'accepted') return decision.data;
                if (decision.state === 'accepted_unknown') {
                    const local = window.NestPosLocal && await window.NestPosLocal.printQueue.enqueue(
                        String(payload.transaction_id),
                        { document: payload }
                    );
                    this.printBeacon('silent-print-accepted-unknown', {
                        type: payload.type,
                        transaction_id: payload.transaction_id,
                    });
                    return (local && local.success)
                        ? { success: true, local: true, pending: true, accepted_unknown: true }
                        : { success: true, accepted_unknown: true };
                }
                return false;
            }

            try {
                const res = await fetch('/pos/api/print-jobs', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify(payload),
                });
                if (!res.ok) {
                    // One retry on server hiccups (5xx) — a lost print job means a
                    // bill that never comes out of the printer (30 Jul 2026 incident).
                    if (_retry && res.status >= 500) { await new Promise(r => setTimeout(r, 1200)); return this.trySilentPrint(payload, false); }
                    // 4xx or exhausted retry: the job did NOT reach the queue.
                    const rejected = await res.json().catch(() => null);
                    const reasons = {
                        disabled: @json(__('pos.print_reject_disabled')),
                        agent_offline: @json(__('pos.print_reject_agent_offline')),
                        counter_unavailable: @json(__('pos.print_reject_counter_unavailable')),
                        no_printer: @json(__('pos.print_reject_no_printer')),
                    };
                    const reason = Object.hasOwn(reasons, rejected?.reason || '') ? rejected.reason : null;
                    this.printBeacon('silent-print-http-fail', { type: payload.type, transaction_id: payload.transaction_id, order_id: payload.restaurant_order_id, http_status: res.status, reason, request_id: rejected?.request_id });
                    if (reason) this.showToast(reasons[reason], 'warning');
                    return false;
                }
                const d = await res.json().catch(() => null);
                // Return the payload (truthy) so callers can read flags like
                // `deduped` (double-press guard) — false keeps the fallback path.
                return (d && d.success) ? d : false;
            } catch (e) {
                // Network blip — retry once before giving up to the popup fallback.
                if (_retry) { await new Promise(r => setTimeout(r, 1200)); return this.trySilentPrint(payload, false); }
                const local = window.NestPosLocal && await window.NestPosLocal.printQueue.enqueue(
                    String(payload.job_id || payload.transaction_id || payload.restaurant_order_id || this._newOfflineUuid()),
                    { document: payload }
                );
                if (local && local.success) return { success: true, local: true, pending: true };
                this.printBeacon('silent-print-network-fail', { type: payload.type, transaction_id: payload.transaction_id, order_id: payload.restaurant_order_id, error: (e && (e.name + ': ' + e.message)) || 'unknown' });
                return false;
            }
        },

        // TRUE when the KDS station auto-prints tickets itself — cashier-side
        // AUTOMATIC KOT fires (hold-time + pay-time chain) are duplicates and
        // must be skipped. Explicit reprints (Resend, receipt-popup KOT button)
        // intentionally bypass this.
        // KDS Auto Print only owns ticket printing while a KDS board is actually
        // OPEN (heartbeat within 90s) — otherwise cashier-side auto-KOT resumes.
        // Pizza Master incident (30 Jul 2026): KDS closed + toggle ON = no KOT anywhere.
        kdsHandlesKot() { return !!(this.kitchenSettings.kds_enabled && this.kitchenSettings.kds_auto_print && this.kitchenSettings.kds_alive); },

        // KOT gateway for the popup-window call sites (hold / resend-kitchen):
        // silent first, hidden-iframe fallback. delta=true prints ONLY
        // not-yet-printed rows (updated orders — kitchen has the rest).
        // Aug 2026 (edit-path KOT reliability): fallback was window.open — after
        // the awaited hold/resend fetches the user-gesture is GONE, so popup
        // blockers silently killed the slip. The hidden print-kot-frame iframe
        // (same path as printKitchenTicket) is immune and gives focus back.
        kotPrintOrPopup(orderId, delta = false) {
            const url = '/pos/restaurant/orders/' + orderId + '/kitchen-ticket?auto_print=1' + (delta ? '&delta=1' : '');
            const fallback = () => this._printViaIframe('print-kot-frame', url, 'width=380,height=620');
            if (!this.silentKotPrint) { fallback(); return; }
            this.trySilentPrint({ type: 'kot', restaurant_order_id: orderId, delta: delta }).then(ok => {
                if (ok) this.showToast(window.TXT.kot_sent_to_printer, 'success'); else fallback();
            });
        },

        receiptPrintTarget() {
            return { transactionId: this.lastTransactionId, offline: this.lastIsOffline, restaurant: this.isRestaurantMode };
        },
        async printReceipt(onAfterPrint, target = this.receiptPrintTarget()) {
            if (!target.transactionId) { if (typeof onAfterPrint === 'function') onAfterPrint(); return; }
            // One invocation = one intentional print attempt. trySilentPrint's
            // internal network/5xx retries reuse this exact payload and UUID.
            const printAttemptUuid = this._newPrintAttemptUuid();
            // Task 779: poore printReceipt ko print-WORK ginti mein rakho — praPrintGrace
            // ke intezar ke doran na timers hote hain na handlers, aur tables-first
            // navigation us khali gap mein page badal kar print kaat sakti thi.
            this.printWorkInFlight++;
            try {
                const printedTxnId = target.transactionId;
                return await this._printReceiptInner((result) => {
                    if (typeof onAfterPrint === 'function') onAfterPrint(result);
                    if (result?.accepted) this.closeReceiptAfterAcceptedPrint(printedTxnId);
                }, printAttemptUuid, target);
            } finally {
                this.printWorkInFlight--;
            }
        },
        async _printReceiptInner(onAfterPrint, printAttemptUuid, target) {
            // Keep the PRA badge/receipt iframe refresh running, but never hold the
            // physical receipt behind it. A pending receipt already carries the
            // explicit "being reported to PRA" clarifier; fiscal submission remains
            // unchanged and the exact finalized transaction is still what the
            // server renders when the agent fetches this job.
            const { transactionId: txnId, offline, restaurant } = target;
            if (this.lastTransactionId === txnId && this.showReceipt) this.praPrintGrace().catch(() => {});
            if (!offline) await this.waitForFbrPosReceipt(txnId);
            const url = restaurant
                ? '/pos/restaurant/receipt/' + txnId + '?auto_print=1'
                : '/pos/transaction/' + txnId + '/receipt?auto_print=1';
            const fallback = () => {
                // Silent path failed → bill now depends on the popup/iframe route
                // (invisible when blocked). Leave a trail (Task #63).
                if (this.silentBillPrint) this.printBeacon('bill-popup-fallback', { type: 'bill', transaction_id: txnId });
                this._printViaIframe('print-receipt-frame', url, 'width=400,height=700', onAfterPrint);
            };
            if (this.silentBillPrint) {
                const ok = await this.trySilentPrint({
                    type: 'bill',
                    transaction_id: txnId,
                    print_attempt_uuid: printAttemptUuid,
                });
                if (ok) {
                    // deduped = this bill is ALREADY on its way to the printer
                    // (double-press guard) — tell the cashier to wait, no 2nd copy.
                    if (ok.deduped) this.showToast(window.TXT.receipt_already_printing, 'info');
                    else this.showToast(window.TXT.receipt_sent_to_printer, 'success');
                    if (typeof onAfterPrint === 'function') onAfterPrint({accepted: true});
                } else { fallback(); }
                return;
            }
            fallback();
        },

        // Silent KOT print via hidden iframe — no popup window blocks the cashier screen.
        // delta=true (auto-print chain on recalled orders) prints ONLY unprinted rows.
        printKitchenTicket(orderId, onAfterPrint, delta = false) {
            const id = orderId || this.lastOrderId;
            if (!id) { if (typeof onAfterPrint === 'function') onAfterPrint(); return; }
            const url = '/pos/restaurant/orders/' + id + '/kitchen-ticket?auto_print=1' + (delta ? '&delta=1' : '');
            const fallback = () => this._printViaIframe('print-kot-frame', url, 'width=350,height=600', onAfterPrint);
            if (this.silentKotPrint) {
                return this.trySilentPrint({ type: 'kot', restaurant_order_id: id, delta: delta }).then(ok => {
                    if (ok) {
                        this.showToast(window.TXT.kot_sent_to_printer, 'success');
                        if (typeof onAfterPrint === 'function') onAfterPrint();
                    } else { fallback(); }
                });
            }
            fallback();
        },

        // KOT for ORDER-LESS bills (ZFC 28 Jul 2026): delivery provisionals /
        // manual-cart finals have no restaurant order — the kitchen ticket is
        // rendered from the TRANSACTION. Silent-first, iframe fallback.
        printTxnKitchenTicket(txnId, onAfterPrint) {
            if (!txnId) { if (typeof onAfterPrint === 'function') onAfterPrint(); return; }
            const url = '/pos/transactions/' + txnId + '/kitchen-ticket?auto_print=1';
            const fallback = () => this._printViaIframe('print-kot-frame', url, 'width=350,height=600', onAfterPrint);
            if (this.silentKotPrint) {
                return this.trySilentPrint({ type: 'kot', transaction_id: txnId }).then(ok => {
                    if (ok) {
                        this.showToast(window.TXT.kot_sent_to_printer, 'success');
                        if (typeof onAfterPrint === 'function') onAfterPrint();
                    } else { fallback(); }
                });
            }
            fallback();
        },

        async saveIncomingOrder(opts = {}) {
            if (!this.incomingOrderId || this.incomingEditBusy) return false;
            this.incomingEditBusy = true;
            const editUuid = this.incomingEditUuid || (crypto.randomUUID ? crypto.randomUUID() : ('edit-' + Date.now()));
            this.incomingEditUuid = editUuid;
            try {
                const res = await this._fetchWithTimeout('/pos/restaurant/orders/' + this.incomingOrderId + '/edit', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''},
                    body: JSON.stringify({
                        revision: this.incomingEditRevision,
                        edit_uuid: editUuid,
                        items: this.cart.map(i => ({
                            item_id: i.item_id, item_type: i.item_type, line_id: i.line_id || null, name: i.item_name,
                            quantity: i.quantity, unit_price: i.unit_price, fulfillment: i.fulfillment || null, line_uid: i.line_uid || i.cart_uid, special_notes: i.special_notes || ''
                        }))
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    if (data.conflict) this.showToast(data.message || @json(__('pos.waiter_edit_conflict')), 'error');
                    else this.showToast(data.message || @json(__('pos.waiter_edit_error')), 'error');
                    return false;
                }
                if (data.order && Array.isArray(data.order.items)) {
                    const old = this.cart;
                    this.cart = data.order.items.map((it, idx) => ({
                        ...(old[idx] || {}),
                        cart_uid: old[idx]?.cart_uid || ('inc' + data.order.id + '_' + idx),
                        item_id: it.item_id || null, item_type: it.item_type || (it.item_id ? 'product' : 'manual'), line_id: it.line_id || it.id || null,
                        item_name: it.name, quantity: Number(it.quantity) || 1,
                        unit_price: Number(it.unit_price) || 0, fulfillment: it.fulfillment || null, line_uid: it.line_uid || null, kot_printed_at: it.kot_printed_at || null, special_notes: it.special_notes || '',
                        is_tax_exempt: !!it.is_tax_exempt,
                    }));
                    this.incomingOrderInfo = data.order;
                }
                this.incomingEditRevision = Number(data.revision || this.incomingEditRevision + 1);
                this.incomingEditUuid = null;
                this._recallCartBaseline = this.cartEditFingerprint();
                this.showToast(['error', 'action_required'].includes(data.kot_status)
                    ? (data.message || @json(__('pos.waiter_edit_error')))
                    : @json(__('pos.waiter_edit_saved')),
                    data.kot_status === 'action_required' ? 'warning' : 'success');
                this.loadIncoming();
                if (this.tableBoardEnabled) this.loadTableStatus();
                return true;
            } catch (e) {
                this.showToast(@json(__('pos.waiter_edit_error')), 'error');
                return false;
            } finally {
                this.incomingEditBusy = false;
            }
        },

        // ── P7 (F6): INCOMING WAITER ORDERS ───────────────────────────
        // Task 1097: If-None-Match ETag fast-path — 304 means list unchanged;
        // still read X-KDS-Alive from the 304 so the KDS flag stays fresh.
        async loadIncoming() {
            if (!this.isRestaurantMode) return;
            try {
                const hdrs = { 'Accept': 'application/json' };
                if (this._incomingEtag) hdrs['If-None-Match'] = this._incomingEtag;
                const res = await this._fetchWithTimeout('/pos/api/incoming-orders', { headers: hdrs });
                // Always capture KDS liveness — it's present on both 200 and 304.
                const kdsAlive = res.headers.get('X-KDS-Alive');
                if (kdsAlive !== null) this.kitchenSettings.kds_alive = (kdsAlive === '1');
                if (res.status === 304) return;
                if (!res.ok) return;
                const etag = res.headers.get('ETag');
                if (etag) this._incomingEtag = etag;
                this.incomingOrders = await res.json();
                // ZFC (3 Aug 2026): pehli KAMYAB fetch = baseline — jo orders pehle
                // se pending the woh boot par chime/"NAYA order" toast na bajayen
                // (2 din purana order har screen-load par chillata tha); bas EK
                // summary. Baseline khali poll par bhi set ho — warna baad mein
                // aane wala pehla ASLI naya order chupke se absorb ho jata.
                if (!this._incomingBaselined) {
                    this._incomingBaselined = true;
                    this.incomingOrders.forEach(o => {
                        if (!this.chimedIncoming.includes(o.id)) this.chimedIncoming.push(o.id);
                        if (!this.notifiedIncoming.includes(o.id)) this.notifiedIncoming.push(o.id);
                    });
                    if (this.incomingOrders.length && !document.hidden) this.showToast(this.incomingOrders.length + window.TXT.waiter_orders_pending_summary, 'info');
                    return;
                }
                this.maybeAutoLoadIncoming();
            } catch (e) { /* silent — badge just goes stale until next poll */ }
        },
        // Table-se-Bill (Jul 2026): AUTO-LOAD RETIRED — orders no longer land in
        // the cart on their own (owner: auto-appearing carts confused cashiers).
        // The cashier now clicks the purple "Order Tayyar" table in the table picker / TABLE board.
        // This is just the one-time toast nudge per new order.
        maybeAutoLoadIncoming() {
            if (!this.isRestaurantMode || !this.incomingOrders.length) return;
            // ZFC (3 Aug 2026): baseline loadIncoming() ki pehli kamyab fetch par
            // set hota hai. Us se PEHLE (visibilitychange boot se aage nikal jaye)
            // kuch na bajao — warna purane pending orders "NAYA" ban kar chillate.
            if (!this._incomingBaselined) return;
            // Task 106: chime fires even when the tab is HIDDEN — that's the whole
            // point of an audible alert. Separate dedupe list (chimedIncoming) so a
            // hidden-tab chime doesn't swallow the toast shown on return.
            // Order Sound (Aug 2026): ONE chime per poll batch, not per order —
            // three orders at once must not turn the counter into an alarm clock.
            let freshChime = 0;
            this.incomingOrders.forEach(o => {
                if (this.chimedIncoming.includes(o.id)) return;
                this.chimedIncoming.push(o.id);
                freshChime++;
            });
            if (freshChime > 0 && this.orderSound) this.playOrderChime();
            // Toast only when visible (unchanged behavior); pending toasts fire on
            // the visibilitychange hook / next poll once the cashier returns.
            if (document.hidden) return;
            this.incomingOrders.forEach(o => {
                if (this.notifiedIncoming.includes(o.id)) return;
                this.notifiedIncoming.push(o.id);
                this.showToast(window.TXT.new_waiter_order_prefix + o.order_number + (o.table ? ' (T-' + o.table + ')' : '') + window.TXT.sfx_open_table_board, 'success');
            });
        },
        // Two-tone WebAudio chime — no audio file, works offline, ~0.35s. Browsers
        // block audio before the first user gesture; the try/catch swallows that
        // (cashier screens always get a click/keypress long before an order lands).
        playOrderChime() {
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return;
                if (!this._chimeCtx) this._chimeCtx = new Ctx();
                const ctx = this._chimeCtx;
                if (ctx.state === 'suspended') ctx.resume().catch(() => {});
                const t0 = ctx.currentTime;
                [[880, 0], [1174.66, 0.16]].forEach(([freq, dt]) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine'; osc.frequency.value = freq;
                    gain.gain.setValueAtTime(0.0001, t0 + dt);
                    gain.gain.exponentialRampToValueAtTime(0.25, t0 + dt + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, t0 + dt + 0.30);
                    osc.connect(gain); gain.connect(ctx.destination);
                    osc.start(t0 + dt); osc.stop(t0 + dt + 0.32);
                });
            } catch (e) { /* silent — sound is best-effort */ }
        },
        openIncoming() {
            this.showIncoming = true;
            this.incomingLoading = true;
            this.loadIncoming().finally(() => { this.incomingLoading = false; });
        },
        loadIncomingToCart(o) {
            if (this.cart.length && !confirm(window.TXT.replace_cart_with_waiter + o.order_number + '?')) return;
            this.cart = (o.items || []).map(it => ({
                cart_uid: 'inc' + Date.now() + '_' + Math.random().toString(36).slice(2, 9),
                line_id: it.line_id || it.id || null,
                item_id: it.item_id || null,
                item_type: it.item_id ? (it.item_type || 'product') : 'manual',
                item_name: it.name,
                quantity: parseFloat(it.quantity) || 1,
                unit_price: parseFloat(it.unit_price) || 0,
                fulfillment: it.fulfillment || null, line_uid: it.line_uid || null, kot_printed_at: it.kot_printed_at || null, special_notes: it.special_notes || '',
                is_tax_exempt: !!(it.is_tax_exempt || it.is_third_schedule),
                is_third_schedule: !!it.is_third_schedule,
                item_discount_type: 'percentage', item_discount_value: 0, showItemDiscount: false,
            }));
            this.incomingOrderId = o.id;
            this.incomingEditRevision = Number(o.edit_revision || o.revision || 0);
            this.incomingEditUuid = null;
            this.incomingOrderInfo = o; // Task #643: waiter/order badge + cart-cancel modal data
            // Table stays attached to the RESTAURANT order — settlement frees it.
            // Carry the same table snapshot onto the billing cart as well. The
            // universal final-sale payload uses selectedTable for its Dine-In
            // guard and table linkage; without this, a claimed waiter order
            // reaches payment looking table-less and is rejected.
            if (o.table_id && o.table) {
                this.selectedTable = {
                    id: o.table_id,
                    table_number: o.table,
                    seats: o.table_seats || null,
                };
            }
            // Carry the waiter order's type onto the bill: pos_transactions.order_type
            // snapshot drives the DINE-IN / TAKE AWAY / DELIVERY receipt badge, so a
            // claimed dine-in must NOT bill as the default 'takeaway'. (Direct final
            // pay is allowed for every type; only Hold/Provisional are type-gated.)
            this.orderType = o.order_type || 'takeaway';
            this.selectedCustomer = (o.customer_name || o.customer_phone)
                ? { id: null, name: o.customer_name || 'Walk-in', phone: o.customer_phone || '' }
                : null;
            this.kitchenNotes = o.kitchen_notes || '';
            // Task 1028: claim ke foran baad ka fingerprint — table-switch par
            // edited claimed carts ko bhi explicit choice (discard/cancel) milti hai.
            this._recallCartBaseline = this.cartEditFingerprint();
            this.showIncoming = false;
            this.activeCartIndex = this.cart.length ? 0 : -1;
            this.flowStep = 'cart';
            this.showToast(window.TXT.waiter_order_edit_opened.replace(':order', o.order_number), 'success');
        },
        // Full KOT reprint (all items) or delta print (only newly-added items).
        printIncomingKot(o, delta = false) {
            // Task 1379: mirrors the button's x-show AND the server's rule — a full
            // ticket is a reprint only once every line is already printed. Delta
            // ("Added") prints are always a first fire for those rows.
            if (!delta && !this.canKotReprint && ((o && o.items) || []).every(i => i.printed)) { this.showToast(window.TXT.kot_reprint_not_allowed, 'error'); return; }
            const url = '/pos/restaurant/orders/' + o.id + '/kitchen-ticket?auto_print=1' + (delta ? '&delta=1' : '');
            const done = () => this.loadIncoming();
            const fallback = () => this._printViaIframe('print-kot-frame', url, 'width=350,height=600', done);
            if (this.silentKotPrint) {
                this.trySilentPrint({ type: 'kot', restaurant_order_id: o.id, delta: delta }).then(ok => {
                    if (ok) { this.showToast(window.TXT.kot_sent_to_printer, 'success'); done(); } else { fallback(); }
                });
                return;
            }
            fallback();
        },
        // Automatic printing starts after a saved sale. Browser dialogs run one
        // after another. With two silent routes, KOT can go straight to the queue.
        //
        // ✅ FIX (May-07): MASTER SWITCH — `autoPrintEnabled` now gates EVERYTHING.
        // Previously KOT could auto-print even when receipt auto-print was OFF (because
        // `autoKotEnabled` was an independent gate). Cashier complaint: turned auto-print
        // off, KOT still fired. Now both require master `autoPrintEnabled = true`.
        //
        // ✅ FIX (May-07): Tightened gap between receipt-finish → KOT-start (300ms → 80ms)
        // and initial chain start (400ms → 150ms) to feel snappier on thermal printers.
        // ═══ Task 565: opt-in Yes/No print-confirm dialog ═══
        // openPrintConfirm: dialog foran dikhao (koi artificial delay nahi) aur
        // Yes-action pending rakho. Focus Yes button par setTimeout se jata hai
        // ($nextTick nahi): post-sale code customerPhoneInput ko $nextTick par
        // focus karta hai — dialog ka Yes USKE BAAD jeetna chahiye.
        openPrintConfirm(onYes, onNo = null) {
            this.printConfirmAction = onYes;
            // Task 1025: optional "No" action — auto-print chain isse KOT-only
            // re-entry deta hai (No = sirf customer bill skip, KOT phir bhi chale).
            this.printConfirmNoAction = onNo;
            this.printConfirmChoice = 'yes';
            this.showPrintConfirm = true;
            setTimeout(() => { try { if (this.showPrintConfirm) this.$refs.printConfirmYes?.focus(); } catch (err) {} }, 50);
        },
        // resolvePrintConfirm: Yes → pending action (confirmed auto-print chain /
        // offline receipt) bilkul mojooda timings ke saath. No → sirf CUSTOMER
        // RECEIPT skip: agar caller ne onNo diya hai (auto-print chain deta hai)
        // to wahi chalta hai — KOT apne mojooda gates se phir bhi nikalti hai
        // (Task 1025: takeaway/delivery counter sale par kitchen ko ticket chahiye,
        // khana abhi paka nahi). onNo ke baghair (offline receipt path) No = kuch
        // nahi khulta. Dono surat mein focus sale screen par wapas — shortcuts
        // zinda rahen (iframe focus-recovery pattern).
        resolvePrintConfirm(yes) {
            if (!this.showPrintConfirm) return;
            const action = this.printConfirmAction;
            const noAction = this.printConfirmNoAction;
            this.showPrintConfirm = false;
            this.printConfirmAction = null;
            this.printConfirmNoAction = null;
            this.$nextTick(() => {
                try {
                    const ae = document.activeElement;
                    if (ae && typeof ae.blur === 'function') ae.blur();
                    window.focus();
                    this.$refs.customerPhoneInput?.focus();
                } catch (err) {}
            });
            if (yes && typeof action === 'function') {
                action();
                return;
            }
            if (!yes) {
                if (this.silentBillPrint || this.silentKotPrint) {
                    // Silent-print shops expect paper on every sale — record the
                    // deliberate "No" so a "bill never printed" report is diagnosable.
                    // (KOT may STILL print via noAction below — the beacon means
                    // "cashier declined the customer bill", not "nothing printed".)
                    this.printBeacon('print-confirm-no', { transaction_id: this.lastTransactionId || '', order_id: this.lastOrderId || '' });
                }
                if (typeof noAction === 'function') noAction();
            }
        },
        // Task 514: per-bill checkbox ka default — company setting ka mirror
        // (dine-in par print_on_pay_dinein, warna print_on_pay).
        billPrintDefault(orderType = null) {
            return !!this.autoPrintEnabled && !((orderType === 'dine_in') && !this.dineinAutoPrint);
        },
        // Pay modal ke checkbox ka default order-type: held-order pay par us order
        // ki apni type (widget se nahi), warna current order-type widget.
        payModalOrderType() {
            const held = this.payingHeldOrderId ? this.heldOrders.find(o => o.id === this.payingHeldOrderId) : null;
            return (held && held.order_type) || this.orderType || null;
        },
        // skipReceiptOverride (Task 514): cashier ne per-bill "Receipt print karein"
        // checkbox UNTICK kiya — SIRF is bill ki receipt auto-print skip; KOT gate
        // (wantsKot) aur baaki chain waise hi chalti hai.
        // kotPending (Task 1356): server ne bataya ke is bill ki kuch lines
        // kitchen ne KABHI nahi dekhin (line-level kot_printed_at se — hold ka
        // kot_sent_at jhooth bol sakta hai). Aisi surat mein dine-in ki blanket
        // bandish hat jati hai aur SIRF un-dekhi lines ki delta parchi nikalti hai.
        runAutoPrintChain(orderId, orderType = null, txnKotId = null, skipReceiptOverride = false, askConfirmed = false, kotPending = false, receipt = this.receiptPrintTarget()) {
            // MASTER GATE — auto-print OFF means NOTHING fires automatically.
            // Telemetry (Task #63): silent-print shops expect paper on every sale —
            // record WHY the chain did nothing so a "bill never printed" report is
            // diagnosable from server logs (beacon is gated on silent print being
            // configured, so non-silent shops add no noise).
            if (!this.autoPrintEnabled) {
                if (this.silentBillPrint) this.printBeacon('auto-chain-off', { transaction_id: receipt.transactionId, order_id: orderId, type: orderType || '' });
                return;
            }
            const hasReceipt = !!receipt.transactionId;
            // Pizza Master (11 Aug 2026): dine-in FINAL receipt auto-print is company-
            // optional — proof bill table par pehle diya ja chuka hota hai, final ka
            // auto-print kaghaz zaya karta tha. Receipt popup / manual print bahaal.
            const dineinSkipReceipt = (orderType === 'dine_in') && !this.dineinAutoPrint;
            // KDS Auto-Print owns ticket printing → cashier auto-KOT suppressed
            // (owner, Jul 2026). Manual Resend / receipt-popup KOT button stay.
            // DINE-IN finals NEVER auto-KOT (owner, Jul 2026): the kitchen got its
            // ticket at hold — by final the food is already served, the receipt
            // carries the items. Takeaway/Delivery counter sales keep Auto-KOT
            // (kitchen cooks AFTER payment there).
            // txnKotId (ZFC 28 Jul 2026): order-less delivery bills (provisional
            // rider khata / manual-cart finals) KOT from the TRANSACTION instead.
            //
            // TASK 1356 SAFETY NET (owner video, dine-in Table 02 — cashier pressed
            // CASH without "Send to Kitchen": receipt printed, kitchen got NOTHING).
            // The dine-in blanket block above assumes the ticket already went at
            // hold — true for a held/recalled order, FALSE for a cart settled
            // straight to pay. So the block now yields to a server-confirmed fact:
            // kotPending = this order still has lines the kitchen has NEVER seen
            // (line-level kot_printed_at). Then, and only then, dine-in fires too —
            // as a DELTA, so a fully-printed bill still prints nothing (no second
            // slip on held / waiter settles) and an empty ticket is impossible.
            // Server-side gates (restaurant mode + KOT feature + the shop's
            // kot_on_final_if_unsent switch) mean plain retail never sees this.
            // kdsHandlesKot: a live auto-printing KDS owns the slip — the order is
            // surfaced on the KDS board instead (RestaurantKdsController rescue).
            const kotRescue = !!kotPending
                && !!orderId
                && this.kitchenSettings.kot_on_final_if_unsent !== false
                && !this.kdsHandlesKot();
            const wantsKot = (!!this.autoKotEnabled && (!!orderId || !!txnKotId) && orderType !== 'dine_in' && !this.kdsHandlesKot())
                || kotRescue;
            const wantsReceipt = hasReceipt && !dineinSkipReceipt && !skipReceiptOverride;
            // KOT delta = ALWAYS in the auto chain (owner, Jul 2026): the kitchen
            // already has every line that printed at hold / waiter-send / recall —
            // auto-KOT at pay must fire ONLY still-unprinted rows (fresh takeaway
            // pass-through orders have no stamps, so delta prints the full ticket
            // there; a fully-printed order prints NOTHING — no duplicate KOT when
            // the cashier settles a waiter/held bill).
            const kotDelta = true;
            if (!wantsReceipt && !wantsKot) {
                // Nothing to print at pay-success = the 30 Jul failure signature
                // (lastTransactionId missing → no receipt job was ever attempted).
                // dineinSkipReceipt = intentional feature-off for this company
                // (print_on_pay_dinein false): don't beacon — it would fire on
                // EVERY dine-in pay and bury real print failures in log noise.
                // skipReceiptOverride = cashier deliberately unticked the per-bill
                // receipt checkbox (Task 514): intentional skip, same as dineinSkipReceipt
                // — don't beacon or every manual skip floods the telemetry log.
                if (!dineinSkipReceipt && !skipReceiptOverride && (this.silentBillPrint || this.silentKotPrint)) this.printBeacon('auto-chain-nothing', { order_id: orderId || txnKotId, type: orderType || '' });
                return;
            }
            // Task 565: opt-in Yes/No confirm — kuch print hone WALA hai aur flag
            // ON hai to pehle poocho (dialog foran, koi delay nahi). Yes = YEHI
            // chain confirmed re-entry se chale — silent-first / iframe fallback /
            // 150ms-80ms timings sab waisa ka waisa.
            // Task 1025 (owner video, live shop): sawaal SIRF customer receipt ka
            // hai — "No" par KOT apne mojooda gates (auto-KOT ON, not dine-in,
            // KDS-suppress, order/txn id) se phir bhi fire hoti hai (skip-receipt
            // re-entry), warna takeaway/delivery par kitchen ko ticket hi nahi
            // milta tha. Receipt print honi hi nahi (wantsReceipt false — dine-in
            // suppress / per-bill skip) to poochte bhi nahi: KOT-only chain seedha
            // chalti hai, callbacks/idle signal kabhi stall nahi hote.
            if (this.printConfirmAsk && !askConfirmed && wantsReceipt) {
                this.openPrintConfirm(
                    () => this.runAutoPrintChain(orderId, orderType, txnKotId, skipReceiptOverride, true, kotPending, receipt),
                    () => this.runAutoPrintChain(orderId, orderType, txnKotId, true, true, kotPending, receipt),
                );
                return;
            }
            // Task 1356: cashier ko batao ke kitchen tak parchi chali gayi — warna
            // usay pata hi nahi chalta ke us ne "Send to Kitchen" dabaya hi nahi
            // tha. Yahan (chain ke faisle par) toast dete hain, printKitchenTicket
            // ke andar nahi: silent aur popup dono raaste cover ho jate hain.
            if (kotRescue) this.showToast(window.TXT.kot_auto_sent_on_final, 'success');
            // Blind-spot beacon (review catch): KOT will print but NO receipt is
            // possible (lastTransactionId missing) — the bill itself vanishes.
            if (wantsKot && !wantsReceipt && (this.silentBillPrint || this.silentKotPrint)) {
                this.printBeacon('kot-without-receipt', { order_id: orderId || txnKotId, type: orderType || '' });
            }
            // Task 1379: the moment the chain sends the ticket, the popup's KOT
            // button stops being a first send and becomes a reprint — so a blocked
            // cashier loses it exactly when the server would start refusing it.
            const fireKot = async () => {
                if (this.lastTransactionId === receipt.transactionId) this.lastKotPending = false;
                this.printWorkInFlight++;
                try {
                    if (orderId) await this.printKitchenTicket(orderId, null, kotDelta);
                    else await this.printTxnKitchenTicket(txnKotId);
                } finally {
                    this.printWorkInFlight--;
                }
            };
            this.$nextTick(() => {
                if (wantsReceipt && wantsKot) {
                    // FAST PATH (ZFC 28 Jul 2026 — "KOT 15-20 sec late"): when BOTH
                    // prints go through the silent agent queue there is no print
                    // dialog to serialize around — enqueue receipt and KOT jobs
                    // IMMEDIATELY (agent prints them in order anyway) instead of
                    // waiting for the receipt roundtrip before creating the KOT job.
                    if (this.silentBillPrint && this.silentKotPrint) {
                        // Task 994 (owner voice note 16 Aug 2026 — "KOT der se
                        // nikli"): the Task 655 receipt-first sequencing made the
                        // KOT job wait behind praPrintGrace() (up to ~5s fiscal
                        // wait) PLUS the receipt-enqueue roundtrip — on a slow
                        // shop link that pushed the kitchen slip a full poll
                        // cycle later. The KOT needs NO fiscal number, so enqueue
                        // it IMMEDIATELY, in parallel: fireKot() first (its job
                        // POST leaves right away), receipt keeps its own bounded
                        // grace. Different printers make ordering moot; on a
                        // shared printer the agent still prints jobs in queue
                        // order. Silent-print stamping/dedupe rules unchanged.
                        this.queuePrintTimer(() => { fireKot(); this.printReceipt(null, receipt); }, 150);
                        return;
                    }
                    this.queuePrintTimer(() => {
                        this.printReceipt(() => {
                            this.queuePrintTimer(fireKot, 80);
                        }, receipt);
                    }, 150);
                } else if (wantsReceipt) {
                    this.queuePrintTimer(() => this.printReceipt(null, receipt), 150);
                } else if (wantsKot) {
                    // Pathological case: no transaction (so no receipt possible) but KOT requested.
                    this.queuePrintTimer(fireKot, 150);
                }
            });
        },

        // ─── PROVISIONAL BILLS API helpers ──────────────────────────────────
        // Lightweight fetch + inline action methods. All errors degrade to a
        // toast — modal stays open so cashier doesn't lose context.
        async loadLocalBills() {
            const requestId = ++this.localBillsRequestId;
            this.localBillsLoading = true;
            try {
                const res = await this.fetchWithTimeout('{{ route('pos.api.provisional-bills') }}', {
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    cache: 'no-store',
                });
                if (!res.ok) return;
                const data = await res.json();
                if (requestId === this.localBillsRequestId && data && data.success) {
                    this.localBills = data.bills || [];
                    this.finalDeliveryBills = data.final_deliveries || [];
                    this.deliveryBefore = data.next_delivery_before || null;
                    this.deliveryReview = false;
                    this.deliveryPage = 0;
                    this.bulkDeliveryIds = [];
                    this.deliveryRiders = data.riders || [];
                    this.canAssignRider = !!data.can_assign_rider;
                    if (data.business_today) this.bizToday = data.business_today;
                    if (this.activeLocalIndex >= this.filteredLocalBills().length) {
                        this.activeLocalIndex = Math.max(0, this.filteredLocalBills().length - 1);
                    }
                }
            } catch (e) { console.warn('loadLocalBills error', e); }
            finally { if (requestId === this.localBillsRequestId) this.localBillsLoading = false; }
        },
        openLocalBills() {
            this.activeLocalIndex = 0;
            this.localSearch = '';
            this.showLocalBills = true;
            this.loadLocalBills();
            this.$nextTick(() => { const el = this.$refs.localSearchInput; if (el) el.focus(); });
        },
        // Filtered view of localBills — matches invoice number, customer name,
        // phone, or delivery address. ALL list rendering + keyboard nav MUST go
        // through this (never raw localBills) or index-based actions hit the wrong bill.
        // "Payment First, Then KOT" v2 (Aug 2026): payment confirm hote hi cashier
        // F10 se KOT bhej deta hai — raat ke Make Final ka intezar nahi. Render
        // par server stamp laga deta hai, is liye promote dobara nahi bhejta.
        // Task 1368: jis provisional ka restaurant order hai (hold → pay wala
        // andaruni raasta) us ki DELTA parchi nikalti hai — sirf wo lines jo
        // kitchen ne dekhi hi nahi, poora reprint kabhi nahi. Order-less bill
        // (manual cart) purani tarah TRANSACTION se chhapti hai.
        sendProvisionalKot(bill) {
            if (!bill || !bill.kot_pending) return;
            bill.kot_pending = false; // optimistic — the render stamps what it printed
            if (bill.kot_order_id) { this.printKitchenTicket(bill.kot_order_id, null, true); return; }
            this.printTxnKitchenTicket(bill.id);
        },
        // Per-item note toggle (owner, 3 Aug 2026). Focus via document.querySelector —
        // x-for row scope mein component-root $refs undefined hote hain (Alpine rule).
        toggleItemNote(index) {
            const item = this.cart[index];
            if (!item) return;
            if (Number(item.kot_sent_quantity || 0) > 0 || item.kot_printed_at) {
                this.showToast(window.TXT.item_note_sent_locked, 'error'); return;
            }
            item._showNote = !item._showNote;
            if (item._showNote) {
                this.$nextTick(() => {
                    const el = document.querySelector('[data-item-note="' + index + '"]');
                    if (el) el.focus();
                });
            }
        },
        // ─── PENDING DELIVERIES panel (Task 114) ────────────────────────────
        // TODAY's business-day delivery provisionals only. Bills without a
        // business_date (pre-migration window) are included rather than hidden.
        pendingDeliveryBills() {
            const isToday = b => (!this.bizToday || !b.business_date || b.business_date === this.bizToday);
            const prov = this.localBills.filter(b => (b.order_type === 'delivery' || b.has_delivery_items) && isToday(b));
            // FINAL delivery bills bhi (3 Aug 2026): jo abhi deliver nahi hue ya
            // cash rider ke khaate par hai — popup ki ginti ab rider app se milti hai.
            // Task 513: UNASSIGNED bills (rider NULL + status NULL) ride the 7-din
            // server window like the Deliveries board — today-filter unpar nahi lagta,
            // warna kal ka bina-rider bill popup se ghayab ho jata.
            // Task 524: purani (pichhle business days ki) unassigned bills MAIN
            // list/badge se bahar — woh neeche staleDeliveryBills() ke collapsed
            // group mein hain. Flag SERVER par banta hai (business_date < aaj ka
            // business day); yahan sirf parha jata hai.
            const finals = (this.finalDeliveryBills || []).filter(b => !b.is_stale_unassigned && (isToday(b) || (!b.rider_id && !b.delivery_status)));
            return [...prov, ...finals];
        },
        // Task 524: purane (day-close ho chuke dinon ke) UNASSIGNED delivery
        // bills — popup mein alag collapsed "Purani deliveries" group, badge ki
        // ginti mein KABHI shamil nahi.
        staleDeliveryBills() {
            return (this.finalDeliveryBills || []).filter(b => b.is_stale_unassigned);
        },
        openPendingDeliveries() {
            this.showPendingDeliveries = true;
            this.pdSearch = '';
            this.loadLocalBills();
        },
        // Popup search (owner video, 25 Aug 2026) — same haystack as the
        // Deliveries board row filter: bill number, customer, phone, address,
        // rider. Filtering only; nothing is hidden from the badge counts.
        // Customer-facing calling number (daily L003 / token / serial) — same
        // authority as the printed receipt. invoice_number stays for audit search.
        billDisplayNumber(b) {
            if (!b) return '';
            return b.display_number || b.bill_token || b.pra_invoice_number || b.invoice_number || ('#' + b.id);
        },
        pdFiltered(list) {
            const q = (this.pdSearch || '').trim().toLowerCase();
            if (!q) return list;
            // Match contact numbers independently of spaces/dashes, without
            // treating digits in a mixed customer-name query as a phone query.
            const digits = /^[+\d\s().-]+$/.test(q) ? q.replace(/\D/g, '') : '';
            return list.filter(b => [
                b.display_number, b.bill_token, b.invoice_number, b.customer_name, b.customer_phone,
                b.delivery_address, b.rider_name, b.delivery_status,
            ].some(v => v && String(v).toLowerCase().includes(q)) ||
                ((typeof window !== 'undefined' && window.TNPosPhone) ? window.TNPosPhone.matches(b.customer_phone, q) : (digits.length >= 3 && String(b.customer_phone || '').replace(/\D/g, '').includes(digits))));
        },
        // Prepaid ⇄ Back to Cash from the popup — reuses the SAME endpoints as
        // the Deliveries board (pos.deliveries.mark-prepaid / unmark-prepaid);
        // no new write path. The server re-enforces every guard (admin/manager,
        // delivery+rider, cash-only, unsettled, not returned).
        async togglePrepaid(bill, toPrepaid) {
            if (!bill || this.prepaidBusyId) return;
            const ask = toPrepaid
                ? @json(__('pos.confirm_mark_prepaid'))
                : @json(__('pos.confirm_unmark_prepaid'));
            if (!window.confirm(ask)) return;
            this.prepaidBusyId = bill.id;
            try {
                const path = toPrepaid ? '/mark-prepaid' : '/unmark-prepaid';
                const res = await fetch('{{ url('/pos/deliveries') }}/' + bill.id + path, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: '{}',
                });
                const data = await res.json().catch(() => null);
                if (res.ok && data && data.success) {
                    this.showToast(data.message || @json(__('pos.saved_word')), 'success');
                    this.loadLocalBills();
                } else {
                    this.showToast((data && data.message) || @json(__('pos.status_update_failed')), 'error');
                }
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            }
            this.prepaidBusyId = null;
        },
        // One-click final — reuses the EXACT promote path (quota gate, PRA
        // submit/offline fallback, whole-rupee rounding). Receipt print follows
        // the panel's own opt-in checkbox (default NO — delivery customer is
        // not at the counter); KOT release inside promote is never skipped.
        async finalizeDelivery(bill, method) {
            if (!bill || this.deliveryFinalBusyId || this.promoteSubmitting) return;
            this.deliveryFinalBusyId = bill.id;
            try {
                await this.promoteProvisional(bill, method, true, !this.deliveryPrintReceipt);
            } finally {
                this.deliveryFinalBusyId = null;
            }
            // Task 984: promote localBills se bill hata deta hai par lists refresh
            // NAHI karta tha — freshly-final unassigned bill kabhi apne rider
            // dropdown / "Delivered (bina rider)" ke saath wapas nahi aata tha
            // aur popup chupchaap band ho jata tha. Pehle refresh, PHIR empty-check.
            await this.loadLocalBills();
            if (this.pendingDeliveryBills().length === 0 && this.staleDeliveryBills().length === 0) this.showPendingDeliveries = false;
        },
        // FINAL delivery bill ko panel se Delivered mark karna (3 Aug 2026) —
        // reuses POST /pos/deliveries/{id}/status (JSON). Promote yahan kabhi
        // nahi chalta: bill pehle se final hai, sirf delivery status badalta hai.
        async markFinalDelivered(bill) {
            if (!bill || !bill.is_final || this.deliveryFinalBusyId) return;
            this.deliveryFinalBusyId = bill.id;
            try {
                const res = await fetch('{{ url('/pos/deliveries') }}/' + bill.id + '/status', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ delivery_status: 'delivered' }),
                });
                const data = await res.json().catch(() => null);
                if (res.ok && data && data.success) {
                    bill.delivery_status = 'delivered';
                    this.showToast(@json(__('pos.marked_delivered_ok')), 'success');
                    // Card bill delivered = khata par nahi → refresh par list se nikal jata hai.
                    this.loadLocalBills();
                } else {
                    this.showToast((data && data.message) || @json(__('pos.status_update_failed')), 'error');
                }
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            }
            this.deliveryFinalBusyId = null;
        },
        // ─── Rider assign from the panel (Task 513) ─────────────────────────
        // UNASSIGNED delivery bill par dropdown se rider chuno — reuses POST
        // /pos/deliveries/{id}/assign (same backend as the Deliveries board;
        // koi naya path nahi). Success = list refresh (bill assigned-section
        // mein chala jata hai, khata rider_id follow karta hai).
        canBulkAssign(bill) {
            return !bill.rider_settlement_id && !Number(bill.rider_partial_paid || 0)
                && !['delivered', 'returned'].includes(bill.delivery_status);
        },
        deliveryCashReason(bill) {
            if (!bill.is_final) return 'Provisional delivery';
            if (bill.rider_settlement_id) return 'Already settled';
            if (bill.payment_method !== 'cash') return 'Non-cash or other payment';
            if (bill.delivery_due_cents == null) return 'Refresh to check cash';
            if (bill.delivery_due_cents <= 0) return 'No cash remaining';
            if (bill.rider_id) return 'Assigned rider cash';
            if (bill.dashboard_unassigned === true) return 'Included in dashboard unassigned cash';
            if (bill.dashboard_unassigned === false) return 'Outside dashboard unassigned alert filters';
            return 'Unassigned cash';
        },
        deliveryCashGroups() {
            const groups = new Map();
            for (const bill of this.pdFiltered(this.pendingDeliveryBills())) {
                const label = this.deliveryCashReason(bill);
                const group = groups.get(label) || { label, count: 0, cents: 0 };
                group.count++;
                group.cents += Number(bill.delivery_due_cents || 0);
                groups.set(label, group);
            }
            return [...groups.values()];
        },
        async reviewDeliveryPages() {
            if (!this.deliveryBefore || this.localBillsLoading || this.riderAssignBusyId) return;
            const generation = ++this.localBillsRequestId;
            let before = this.deliveryBefore;
            const rows = [...this.finalDeliveryBills];
            const seen = new Set(rows.map(b => String(b.id)));
            this.localBillsLoading = true;
            this.bulkDeliveryIds = [];
            try {
                while (before && rows.length < 2000) {
                    const url = new URL(@json(route('pos.api.provisional-bills')), window.location.href);
                    url.searchParams.set('delivery_before', before);
                    const response = await this.fetchWithTimeout(url.href, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) throw new Error();
                    const data = await response.json();
                    if (generation !== this.localBillsRequestId || !this.showPendingDeliveries) return;
                    if (!data.success || !Array.isArray(data.final_deliveries) || !('next_delivery_before' in data)) throw new Error();
                    for (const bill of data.final_deliveries) {
                        if (seen.has(String(bill.id)) || !(Number(bill.id) < Number(before))) throw new Error();
                        seen.add(String(bill.id));
                        rows.push(bill);
                    }
                    const next = data.next_delivery_before;
                    if (next !== null && !(Number(next) > 0 && Number(next) < Number(before))) throw new Error();
                    before = next;
                }
                this.finalDeliveryBills = rows;
                this.deliveryBefore = before;
                this.deliveryReview = true;
                this.deliveryPage = 0;
                this.bulkDeliveryIds = [];
                if (before) this.showToast('Review limit reached. More final deliveries remain. Assign a reviewed group and refresh.');
            } catch {
                if (generation === this.localBillsRequestId) this.showToast('Could not complete review. Refresh and try again.');
            } finally {
                if (generation === this.localBillsRequestId) this.localBillsLoading = false;
            }
        },
        bulkAssignableBills() {
            return this.pdFiltered(this.pendingDeliveryBills()).filter(b => this.canBulkAssign(b));
        },
        bulkSelectedBills() {
            const selected = new Set(this.bulkDeliveryIds);
            return this.bulkAssignableBills().filter(b => selected.has(String(b.id)));
        },
        toggleAllDeliveryBills() {
            const ids = this.bulkAssignableBills().map(b => String(b.id));
            this.bulkDeliveryIds = this.bulkSelectedBills().length === ids.length ? [] : ids;
        },
        async assignSelectedDeliveries() {
            const bills = this.bulkSelectedBills();
            const riderId = this.bulkDeliveryRider;
            if (!bills.length || !riderId || this.riderAssignBusyId || this.localBillsLoading) return;
            if (bills.length > 2000) return this.showToast('Select at most 2,000 deliveries per assignment.');
            const rider = this.deliveryRiders.find(r => String(r.id) === String(riderId));
            if (!rider || !window.confirm('Assign ' + bills.length + ' deliveries to ' + rider.name + '?')) return;
            this.riderAssignBusyId = 'bulk';
            try {
                const response = await fetch(@json(route('pos.deliveries.bulk-assign')), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ rider_id: riderId, bills: bills.map(b => ({
                        id: b.id, expected_rider_id: b.rider_id || null, assignment_revision: b.assignment_revision || null
                    })) }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || !data?.success) {
                    this.showToast(data?.message || @json(__('pos.rider_assign_failed')), 'error');
                } else {
                    this.bulkDeliveryIds = [];
                    this.showToast(@json(__('pos.rider_assign_ok')), 'success');
                }
                await this.loadLocalBills();
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            } finally {
                this.riderAssignBusyId = null;
            }
        },
        async assignRider(bill, riderId) {
            if (!bill || !riderId || this.riderAssignBusyId) return;
            if (bill.rider_id && Number(bill.rider_id) !== Number(riderId)
                && !window.confirm(@json(__('pos.rider_word')) + ': ' + (bill.rider_name || '') + ' → '
                    + ((this.deliveryRiders.find(r => Number(r.id) === Number(riderId)) || {}).name || '') + '?')) return;
            this.riderAssignBusyId = bill.id;
            try {
                const res = await fetch('{{ url('/pos/deliveries') }}/' + bill.id + '/assign', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    // A rider may be pre-assigned while the bill is still
                    // provisional. Only ask the server to print an already
                    // final bill; the controller re-checks both conditions.
                    body: JSON.stringify({
                        rider_id: riderId,
                        expected_rider_id: bill.rider_id || null,
                        assignment_revision: bill.assignment_revision || null,
                        print_receipt: !!(bill.is_final && this.deliveryPrintReceipt)
                    }),
                });
                const data = await res.json().catch(() => null);
                if (res.ok && data && data.success) {
                    this.showToast(@json(__('pos.rider_assign_ok')), 'success');
                    if (data.print_receipt) this.printAssignedDeliveryReceipt(bill);
                    await this.loadLocalBills();
                } else {
                    this.showToast((data && data.message) || @json(__('pos.rider_assign_failed')), 'error');
                }
            } catch (e) {
                this.showToast(window.TXT.network_error, 'error');
            }
            this.riderAssignBusyId = null;
        },
        // The Pending Deliveries checkbox deliberately covers BOTH finalization
        // and rider assignment. This route is the same silent-agent-first,
        // hidden-iframe-fallback path used by a normal bill receipt.
        printAssignedDeliveryReceipt(bill) {
            if (!bill || !bill.id) return;
            const txnId = bill.id;
            const url = (this.isRestaurantMode ? '/pos/restaurant/receipt/' : '/pos/transaction/') + txnId
                + (this.isRestaurantMode ? '?auto_print=1' : '/receipt?auto_print=1');
            const fallback = () => this._printViaIframe('print-receipt-frame', url, 'width=400,height=700');
            if (this.silentBillPrint) {
                const printAttemptUuid = this._newPrintAttemptUuid();
                this.trySilentPrint({ type: 'bill', transaction_id: txnId, print_attempt_uuid: printAttemptUuid }).then(ok => {
                    if (ok) {
                        this.showToast(ok.deduped ? window.TXT.bill_already_printing : window.TXT.receipt_sent_to_printer, ok.deduped ? 'info' : 'success');
                    } else {
                        fallback();
                    }
                });
                return;
            }
            fallback();
        },
        // ─── Rider WHOLE-khata settle from the panel (Task 123) ─────────────
        // Reuses POST /pos/riders/{id}/settle with settle_all — settles EVERY
        // unsettled cash bill on the rider's khata (all dates), not just this
        // bill. Riders never touch invoice_mode/serials; Final stays separate.
        txtRiderSettleScope(bill) {
            if (!bill || !bill.rider_open_count) return '';
            return @json(__('pos.rider_settle_scope'))
                .replace(':count', bill.rider_open_count)
                .replace(':amount', Number(bill.rider_open_amount || 0).toLocaleString());
        },
        settleRider(bill) {
            if (!bill || !bill.rider_id || this.riderSettleBusyId) return;
            // Task 543 (upgrades Task 532's window.prompt): styled inline modal —
            // deliveries.blade.php parity: default = whole baqaya, live "Baqaya:"
            // line, over-amount disables confirm. Backend re-validates everything.
            this.riderSettleOutstanding = Math.round(Number(bill.rider_open_amount || 0) * 100) / 100;
            this.riderSettleAmount = this.riderSettleOutstanding > 0 ? String(this.riderSettleOutstanding) : '';
            this.riderSettleBill = bill;
            // Root-level modal input — focus via document (x-for row $refs scope trap)
            this.$nextTick(() => { const el = document.getElementById('rider-settle-amount'); if (el) { el.focus(); el.select(); } });
        },
        async submitRiderSettle() {
            const bill = this.riderSettleBill;
            if (!bill || this.riderSettleBusyId) return;
            const outstanding = this.riderSettleOutstanding;
            const received = parseFloat(String(this.riderSettleAmount).replace(/,/g, ''));
            if (!isFinite(received) || received <= 0) {
                this.showToast(@json(__('pos.settle_amount_min_err')), 'error');
                return;
            }
            if (received > outstanding + 0.009) {
                this.showToast(@json(__('pos.settle_amount_over_err')).replace(':max', outstanding.toLocaleString()), 'error');
                return;
            }
            this.riderSettleBusyId = bill.rider_id;
            try {
                const res = await fetch('{{ url('/pos/riders') }}/' + bill.rider_id + '/settle', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    body: JSON.stringify({ settle_all: 1, received_amount: received, expected_outstanding: outstanding }),
                });
                const data = await res.json().catch(() => null);
                if (res.ok && data && data.success) {
                    this.showToast(data.message || @json(__('pos.rider_settled_ok')), 'success');
                    this.riderSettleBill = null;
                    await this.loadLocalBills();
                } else {
                    this.showToast((data && data.message) || @json(__('pos.rider_settle_failed')), 'error');
                }
            } catch (e) {
                this.showToast(@json(__('pos.rider_settle_failed')), 'error');
            }
            this.riderSettleBusyId = null;
        },
        filteredLocalBills() {
            const q = (this.localSearch || '').toLowerCase().trim();
            if (!q) return this.localBills;
            return this.localBills.filter(b =>
                (b.display_number || '').toLowerCase().includes(q) ||
                (b.bill_token || '').toString().toLowerCase().includes(q) ||
                (b.invoice_number || '').toLowerCase().includes(q) ||
                (b.customer_name || '').toLowerCase().includes(q) ||
                ((typeof window !== 'undefined' && window.TNPosPhone) ? window.TNPosPhone.matches(b.customer_phone, q) : (b.customer_phone || '').toLowerCase().includes(q)) ||
                (b.delivery_address || '').toLowerCase().includes(q)
            );
        },
        // ─── REPRINT (Alt+R) — today's bills, read-only, click = print ─────────
        // ── QUICK RETURN (Task 681) ───────────────────────────────────────
        // Bill/serial number (P036, L012, legacy POS-2026-00012, bare digits, PRA fiscal
        // number, ya receipt order code) → server lookup → return form.
        // Permission + stream lock + returnable rules sab SERVER par
        // (PosReturnController::quickLookup) — yeh sirf navigate karta hai.
        openQuickReturn() {
            if (this.showPayModal || this.showReceipt || this.showHeldOrders || this.showRetailHeld || this.retailHoldNaming || this.showQuickType || this.showManualItem || this.showCustomerPicker || this.showShortcuts || this.showManagerPinModal || this.showLocalBills || this.showFailedBills || this.showPendingDeliveries || this.showTablePicker || this.showReprint || this.boardMenuTable || this.boardConfirm || this.boardCancelAsk || this.boardShift || this.heldMenu || this.tableSwitchPrompt) return;
            this.quickReturnQ = '';
            this.quickReturnErr = '';
            this.quickReturnBusy = false;
            this.quickReturnOpen = true;
            this.$nextTick(() => { document.getElementById('tn-quick-return-input')?.focus(); });
        },
        submitQuickReturn() {
            const q = (this.quickReturnQ || '').trim();
            if (!q || this.quickReturnBusy) return;
            this.quickReturnBusy = true;
            this.quickReturnErr = '';
            // Relative URL (memory: route absolute-https trap on plain-http dev).
            fetch('{{ route('pos.return.lookup', [], false) }}?q=' + encodeURIComponent(q), {
                headers: { 'Accept': 'application/json' }
            }).then(r => r.json().then(d => ({ ok: r.ok, d })))
              .then(({ ok, d }) => {
                if (ok && d && d.url) {
                    window.location.href = d.url;
                    return; // busy stays true — page is navigating
                }
                this.quickReturnBusy = false;
                this.quickReturnErr = (d && d.error) ? d.error : window.TXT.network_error;
            }).catch(() => {
                this.quickReturnBusy = false;
                this.quickReturnErr = window.TXT.network_error;
            });
        },
        openReprint() {
            this.activeReprintIndex = 0;
            this.reprintSearch = '';
            this.reprintOrderType = '';
            this.reprintPayment = '';
            this.reprintBusyId = null;
            this.showReprint = true;
            this.loadReprintBills();
            this.$nextTick(() => { const el = this.$refs.reprintSearchInput; if (el) el.focus(); });
        },
        scheduleReprintLoad() {
            clearTimeout(this._reprintSearchTimer);
            this._reprintSearchTimer=setTimeout(() => this.loadReprintBills(), 250);
        },
        async loadReprintBills() {
            const version = ++this._reprintLoadVersion;
            this.reprintLoading = true;
            this.reprintLoadError = false;
            this.reprintLimited = false;
            this.reprintBills = [];
            this.reprintPreviewBill = null;
            try {
                const filters=[['date',this.reprintDate],['search',this.reprintSearch],['order_type',this.reprintOrderType],['payment_method',this.reprintPayment]].filter(([,value]) => value).map(([key,value]) => key+'='+encodeURIComponent(value));
                const query=filters.length ? '?'+filters.join('&') : '';
                const res = await fetch('{{ url('/pos/api/todays-bills') }}' + query, { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Bill list unavailable');
                const data = await res.json();
                if (!data || !data.success) throw new Error('Bill list unavailable');
                if (version !== this._reprintLoadVersion) return;
                this.reprintBills = data.bills || [];
                this.reprintLimited = !!data.has_more;
                this.reprintDate = data.business_date || this.reprintDate;
                this.activeReprintIndex = 0;
            } catch (e) {
                if (version === this._reprintLoadVersion) this.reprintLoadError = true;
            } finally {
                if (version === this._reprintLoadVersion) this.reprintLoading = false;
            }
        },
        filteredReprintBills() {
            const q = (this.reprintSearch || '').toLowerCase().trim();
            return this.reprintBills.filter(b => {
                if (this.reprintOrderType && b.order_type !== this.reprintOrderType) return false;
                const payment = String(b.payment_method || '').trim().toLowerCase();
                if (this.reprintPayment === 'cash' && payment !== 'cash') return false;
                if (this.reprintPayment === 'card' && !['card', 'debit_card', 'credit_card'].includes(payment)) return false;
                return !q || (typeof window !== 'undefined' && window.TNPosPhone && window.TNPosPhone.matches(b.customer_phone, q))
                    || (b.display_number || '').toLowerCase().includes(q)
                    || (b.bill_token || '').toString().toLowerCase().includes(q)
                    || (b.invoice_number || '').toLowerCase().includes(q)
                    || (b.pra_invoice_number || '').toLowerCase().includes(q)
                    || (b.customer_name || '').toLowerCase().includes(q)
                    || (b.delivery_address || '').toLowerCase().includes(q)
                    || String(b.total_amount || '').includes(q);
            });
        },
        // Print the ORIGINAL receipt of any of today's bills — no COPY label
        // (owner rule 23 Jul 2026). Mirrors printReceipt() for an arbitrary
        // transaction id: silent print via Desktop Agent first, hidden-iframe
        // fallback. `deduped` = the double-press guard says this bill is
        // ALREADY queued/printing — tell the cashier to wait, no 2nd copy.
        // Order-type label for reprint rows/preview (ZFC 30 Jul 2026):
        // Dine-in + table number when we have it.
        orderTypeLabel(bill) {
            if (!bill || !bill.order_type) return '';
            if (bill.order_type === 'dine_in') return 'Dine-in' + (bill.table_number ? ' • ' + bill.table_number : '');
            if (bill.order_type === 'takeaway') return window.TXT.takeaway;
            if (bill.order_type === 'delivery') return window.TXT.delivery;
            return String(bill.order_type).replace('_', ' ');
        },
        // Receipt VIEW url (no auto_print) — same route family reprintBill() prints.
        receiptViewUrl(bill) {
            if (!bill) return 'about:blank';
            return this.isRestaurantMode ? ('/pos/restaurant/receipt/' + bill.id) : ('/pos/transaction/' + bill.id + '/receipt');
        },
        openReprintPreview(bill) {
            if (!bill) return;
            this.reprintPreviewBill = bill;
            this.$nextTick(() => this.$refs.reprintPreviewDialog?.focus());
        },
        reprintPreviewOwnsKey(e) {
            if (!this.reprintPreviewBill) return false;
            // Recent-bill previews can open without the Reprint list. They
            // still own the keyboard, so checkout shortcuts cannot reach the
            // sale underneath. A focused preview button keeps native Enter.
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                this.reprintPreviewBill = null;
            } else if (e.key === 'Enter' && !e.target?.closest?.('[data-reprint-preview] button')) {
                e.preventDefault();
            }
            return true;
        },
        reprintBill(bill) {
            if (!bill || this.reprintBusyId) return;
            this.reprintBusyId = bill.id;
            const url = (this.isRestaurantMode ? '/pos/restaurant/receipt/' : '/pos/transaction/') + bill.id + (this.isRestaurantMode ? '?auto_print=1' : '/receipt?auto_print=1');
            const done = () => { setTimeout(() => { this.reprintBusyId = null; }, 800); };
            const fallback = () => this._printViaIframe('print-receipt-frame', url, 'width=400,height=700', done);
            if (this.silentBillPrint) {
                const printAttemptUuid = this._newPrintAttemptUuid();
                this.trySilentPrint({ type: 'bill', transaction_id: bill.id, print_attempt_uuid: printAttemptUuid }).then(ok => {
                    if (ok) {
                        if (ok.deduped) this.showToast(window.TXT.bill_already_printing, 'info');
                        else this.showToast(window.TXT.receipt_sent_prefix + (bill.pra_invoice_number || bill.invoice_number), 'success');
                        done();
                    } else { fallback(); }
                });
                return;
            }
            fallback();
        },
        async deleteProvisional(bill) {
            if (!bill) return;
            if (!confirm(window.TXT.delete_provisional_bill_q + (bill.invoice_number || '#' + bill.id) + '?\nThis cannot be undone.')) return;
            try {
                const res = await fetch('{{ url('/pos/api/provisional-bills') }}/' + bill.id + '/delete', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                const data = await res.json();
                if (data && data.success) {
                    this.localBills = this.localBills.filter(b => b.id !== bill.id);
                    if (this.activeLocalIndex >= this.filteredLocalBills().length) this.activeLocalIndex = Math.max(0, this.filteredLocalBills().length - 1);
                    if (this.localBills.length === 0) { this.showLocalBills = false; this.activeLocalIndex = 0; }
                    this.showToast(window.TXT.provisional_bill_deleted, 'success');
                } else {
                    this.showToast((data && data.message) || window.TXT.delete_failed, 'error');
                }
            } catch (e) { console.error('deleteProvisional', e); this.showToast(window.TXT.network_error, 'error'); }
        },
        // Open the cash/card picker for a provisional before finalizing. Cash vs card
        // carry different PRA tax rates, so the method is chosen at promote time and
        // the bill is re-taxed + given a real POS serial server-side.
        askPromoteMethod(bill) {
            if (!bill) return;
            this.promoteTarget = bill;
            // Preselect the method the bill was saved with (card family → index 1).
            this.promoteMethodIndex = (bill.payment_method && bill.payment_method !== 'cash') ? 1 : 0;
            this.showPromoteMethod = true;
        },
        // noPrintOverride (Task 114): Pending Deliveries panel passes its own
        // receipt-print choice; null = honor the F10 promoteNoPrint toggle.
        async promoteProvisional(bill, method, sendToPra = true, noPrintOverride = null) {
            if (!bill) return;
            if (this.promoteSubmitting) return;
            this.promoteSubmitting = true;
            // Task 1036: promote = bill becomes FINAL — reserve the auto-open tab
            // inside this click/keydown gesture (list rows carry customer_phone).
            this.reserveWaWindow(bill.customer_phone);
            try {
                const res = await fetch('{{ url('/pos/api/provisional-bills') }}/' + bill.id + '/promote', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ payment_method: method || bill.payment_method || 'cash', send_to_pra: !!sendToPra }),
                });
                const data = await res.json();
                if (data && data.success) {
                    // Remove from list (no longer provisional) regardless of submitted vs queued.
                    this.localBills = this.localBills.filter(b => b.id !== bill.id);
                    if (this.activeLocalIndex >= this.filteredLocalBills().length) this.activeLocalIndex = Math.max(0, this.filteredLocalBills().length - 1);
                    if (this.localBills.length === 0) { this.activeLocalIndex = 0; }
                    this.showPromoteMethod = false;
                    this.promoteTarget = null;
                    this.showToast(data.message || ('Finalized' + (data.invoice_number ? ' — ' + data.invoice_number : '')), 'success');
                    // Finalized provisional = a completed sale → show the SAME persistent receipt
                    // popup as a normal sale finish. Auto-print honors the header toggle via
                    // runAutoPrintChain (no-op when Auto-Print is OFF).
                    this.showLocalBills = false;
                    this.lastInvoiceNumber = data.invoice_number || bill.invoice_number || '';
                    this.lastTransactionId = data.id || bill.id;
                    // Task 1368: set below with the KOT release — a delivery
                    // provisional CAN have a restaurant order behind it.
                    this.lastOrderId = null;
                    this.lastOrderType = bill.order_type || null; // Task 1025: promote popup bhi bill ki apni type par

                    this.lastTotal = Math.round(parseFloat(data.total_amount ?? bill.total_amount) || 0);
                    this.lastPaymentMethod = method || bill.payment_method || 'cash';
                    this.lastPraNumber = data.pra_number || '';
                    this.lastWaiterName = '';
                    // Task 655: 'submitted' (not 'completed') — the popup badge only
                    // understands submitted/pending/offline/failed; 'completed' fell
                    // through to the grey LOCAL BILL label on a real fiscal submit.
                    this.lastPraStatus = data.submitted ? 'submitted' : (data.queued ? 'pending' : '');
                    this.lastItemsCount = parseFloat(bill.items_count) || 0;
                    this.lastSaleAt = Date.now();
                    this.setWaBill(data); // Task 1036: promoted bill is final — WhatsApp Bill available
                    this.showReceipt = true;
                    this.scheduleReceiptAutoClose();
                    this.startPraPoll(); // Task 655: agent-queued promote → badge + receipt auto-flip
                    // "Payment pehle, KOT baad" (1 Aug 2026): held KOT ab release —
                    // promote = payment confirm, isi waqt kitchen ticket fire hoti hai.
                    // DIRECT fire (review catch): auto-print/auto-KOT master switches se
                    // AZAAD — warna un shops par KOT kabhi na nikalti jahan auto-print OFF hai.
                    // Dono print helpers silent-first hain, warna print popup fallback.
                    // v2: agar cashier ne F10 se pehle hi KOT bhej di thi (kot_pending=false),
                    // promote par dobara NA bheji jaye — kitchen ke paas ticket already hai.
                    // Task 1368: kot_pending ab LINE stamps se banta hai (server —
                    // KotPrintService::deliveryPromoteKot), order-level kot_sent_at se nahi
                    // jo hold par yun hi lag jata hai. Jis bill ka restaurant order hai us
                    // par sirf ANDEKHI lines ki DELTA parchi jati hai (poora reprint kabhi
                    // nahi); order-less bill purani tarah TRANSACTION se chhapti hai.
                    const kotLaneOpen = !!this.kitchenSettings.delivery_kot_after_payment
                        && bill.order_type === 'delivery' && bill.kot_pending !== false;
                    const promoKotOrderId = kotLaneOpen ? (bill.kot_order_id || null) : null;
                    const promoKotId = (kotLaneOpen && !promoKotOrderId) ? (data.id || bill.id) : null;
                    this.lastTxnKotId = promoKotId; // receipt popup ka K button bhi isi se chalega
                    this.lastOrderId = promoKotOrderId; // …ya us bill ke apne order se
                    // Task 1379: either id only exists when the ticket is still UNSENT,
                    // so the popup button is a first send — until the direct fire below
                    // actually sends it (KDS-handled shops skip that fire, so there the
                    // popup stays the first-send release even for a blocked cashier).
                    this.lastKotPending = !!(promoKotId || promoKotOrderId);
                    if ((promoKotId || promoKotOrderId) && !this.kdsHandlesKot()) {
                        if (promoKotOrderId) this.printKitchenTicket(promoKotOrderId, null, true);
                        else this.printTxnKitchenTicket(promoKotId);
                        this.lastKotPending = false;
                    }
                    // "No receipt print" (Aug 2026): skip the receipt auto-print chain when the
                    // cashier ticked the box — delivery customer isn't present, paper saved.
                    // KOT release above is NEVER skipped (kitchen must still cook).
                    const skipReceiptPrint = (noPrintOverride === null) ? this.promoteNoPrint : noPrintOverride;
                    if (!skipReceiptPrint) this.runAutoPrintChain(null, bill.order_type || null);
                } else {
                    // Failed — refresh list so cashier sees current state.
                    this.showToast((data && data.message) || window.TXT.submit_failed, 'error');
                    this.showPromoteMethod = false;
                    this.promoteTarget = null;
                    this.loadLocalBills();
                    // Promote failure usually means the bill is now final-but-offline/failed —
                    // refresh the F11 badge so the cashier sees it immediately.
                    this.loadFailedBills();
                }
            } catch (e) {
                console.error('promoteProvisional', e);
                this.showToast(window.TXT.network_error, 'error');
                this.showPromoteMethod = false;
                this.promoteTarget = null;
                this.loadLocalBills();
                this.loadFailedBills();
            } finally {
                this.promoteSubmitting = false;
            }
        },

        // ─── FAILED BILLS API helpers (F11 modal) ───────────────────────────
        async loadFailedBills() {
            this.failedBillsLoading = true;
            // Sequence guard: overlapping fetches (auto-sync tick + post-sale refresh
            // + manual modal refresh) must never let an OLDER response overwrite a
            // NEWER list — that's how the badge "jumped back" to a stale count.
            const seq = (this._failedBillsSeq = (this._failedBillsSeq || 0) + 1);
            try {
                const res = await fetch('{{ route('pos.api.failed-bills') }}', {
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                if (!res.ok) { this.failedBillsLoading = false; return; }
                const data = await res.json();
                if (data && data.success && seq === this._failedBillsSeq) {
                    // Carry over in-flight flags so a refresh mid-retry can't make
                    // the tick loop pick the same bill twice.
                    const prev = {};
                    (this.failedBills || []).forEach(b => { if (b._retrying || b._queued) prev[b.id] = b; });
                    this.failedBills = (data.bills || []).map(b => {
                        const p = prev[b.id];
                        if (p) { b._retrying = p._retrying; b._queued = p._queued; }
                        return b;
                    });
                    if (this.activeFailedIndex >= this.failedBills.length) {
                        this.activeFailedIndex = Math.max(0, this.failedBills.length - 1);
                    }
                }
            } catch (e) { console.warn('loadFailedBills error', e); }
            this.failedBillsLoading = false;
        },
        openFailedBills() {
            this.activeFailedIndex = 0;
            this.showFailedBills = true;
            this.loadFailedBills();
        },
        async retryFailed(bill) {
            if (!bill) return;
            if (!this.praEnabled) { this.showToast(window.TXT.pra_reporting_disabled, 'error'); return; }
            if (bill._retrying) return;
            bill._retrying = true;
            try {
                const res = await fetch('{{ url('/pos/api/failed-bills') }}/' + bill.id + '/retry', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                });
                const data = await res.json();
                if (data && data.success && data.queued) {
                    // Desktop-Agent mode: only RE-QUEUED, not synced — keep the bill
                    // in the list (badge stays honest) and mark it queued.
                    bill._retrying = false;
                    bill._queued = true;
                    this.showToast(data.message || window.TXT.submitted_to_pra, 'success');
                } else if (data && data.success) {
                    this.failedBills = this.failedBills.filter(b => b.id !== bill.id);
                    if (this.activeFailedIndex >= this.failedBills.length) this.activeFailedIndex = Math.max(0, this.failedBills.length - 1);
                    if (this.failedBills.length === 0) { this.showFailedBills = false; this.activeFailedIndex = 0; }
                    this.showToast(data.message || window.TXT.submitted_to_pra, 'success');
                    this.loadFailedBills();
                } else {
                    bill._retrying = false;
                    this.showToast((data && data.message) || window.TXT.retry_failed, 'error');
                    this.loadFailedBills();
                }
            } catch (e) { bill._retrying = false; console.error('retryFailed', e); this.showToast(window.TXT.network_error, 'error'); this.loadFailedBills(); }
        },
        async deleteFailed(bill) {
            if (!bill) return;
            if (!confirm(window.TXT.delete_failed_bill + (bill.invoice_number || '#' + bill.id) + '?\n\nThis will permanently remove it. Use only if the bill should NOT be sent to PRA.')) return;
            // Only 'pending' status can be safely deleted via provisional API after flipping.
            // For 'failed'/'offline' we use the regular delete route which expects form post.
            try {
                const fd = new FormData();
                fd.append('_token', '{{ csrf_token() }}');
                fd.append('_method', 'DELETE');
                const res = await fetch('{{ url('/pos/transaction') }}/' + bill.id, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd,
                });
                if (res.ok || res.status === 302) {
                    this.failedBills = this.failedBills.filter(b => b.id !== bill.id);
                    if (this.activeFailedIndex >= this.failedBills.length) this.activeFailedIndex = Math.max(0, this.failedBills.length - 1);
                    if (this.failedBills.length === 0) { this.showFailedBills = false; this.activeFailedIndex = 0; }
                    this.showToast(window.TXT.failed_bill_deleted, 'success');
                } else {
                    this.showToast(window.TXT.delete_failed_error + res.status + ')', 'error');
                }
            } catch (e) { console.error('deleteFailed', e); this.showToast(window.TXT.network_error, 'error'); }
        },

        async deleteHeldOrder(orderId) {
            // Find order for friendlier confirm prompt
            const ord = this.heldOrders.find(o => o.id === orderId);
            const label = ord ? (ord.order_number || '#' + orderId) : '#' + orderId;
            // SAFETY: prevent accidental clicks / stray "D" key from blowing away a held order.
            // Without this, after delete the modal stayed open and the next Enter would recall
            // the neighbouring order — looked exactly like "delete pe order aa gaya".
            if (!confirm(window.TXT.delete_held_order_q + label + '?\nThis cannot be undone.')) return;
            try {
                const res = await fetch(`/pos/restaurant/orders/${orderId}/delete`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });
                if (!res.ok) { this.showToast(window.TXT.failed_delete_order_error + res.status + ')', 'error'); return; }
                const data = await res.json();
                if (data.success) {
                    // Task 928: signal any open KDS tab on this device to refresh immediately.
                    try { localStorage.setItem('pos_kds_void_signal', Date.now()); } catch(e) {}
                    this.heldOrders = this.heldOrders.filter(o => o.id !== orderId);
                    if (this.activeHeldIndex >= this.heldOrders.length) this.activeHeldIndex = Math.max(0, this.heldOrders.length - 1);
                    // Auto-close the modal once the list is empty, otherwise the next
                    // Enter keystroke would land on a phantom selection.
                    if (this.heldOrders.length === 0) { this.showHeldOrders = false; this.activeHeldIndex = 0; }
                    this.showToast(window.TXT.order_deleted, 'success');
                    if (this.tableBoardEnabled) this.loadTableStatus(); // Table Board: table freed
                    // Task 899: refresh from server so any OTHER open tab also drops this order.
                    this.loadHeldOrders();
                    // Task 840: whole-order cancel void slip — kitchen must STOP all
                    // printed dishes. Same iframe/agent path as the per-dish void in holdOrder.
                    if (data.kot_void_queued) {
                        this.showToast(window.TXT.kot_void_sent || 'Void slip sent to kitchen', 'success');
                    } else if (data.kot_void_url) {
                        this._printViaIframe('print-kot-void-frame', data.kot_void_url + '&auto_print=1', 'width=380,height=620');
                    }
                } else { this.showToast(data.message || window.TXT.failed_word, 'error'); }
            } catch (e) {
                console.error('Delete held order error:', e);
                const local = window.NestPosLocal && await window.NestPosLocal.heldOrder.cancel(String(orderId), {});
                if (local && local.success) {
                    if (ord && ord.table_id) await window.NestPosLocal.table.release(String(ord.table_id), { order_id: String(orderId) });
                    this.heldOrders = this.heldOrders.filter(o => o.id !== orderId);
                    this.showToast(window.TXT.order_cancelled_pending, 'success');
                } else this.showToast((local && (local.message || local.error)) || window.TXT.error_deleting_order, 'error');
            }
        },

        // Task 994: shared pay-success handler — used by payHeldOrderDirect AND
        // the hold-time `already_paid` replay branch (retry after a lost pay
        // response). data.order_id (replay responses) overrides orderId so the
        // print chain KOTs the ORIGINAL order, never a cancelled retry-ghost.
        applyPaySuccess(data, orderId, method, savedTotal, payOrderType, skipReceipt, provisional, heldOrd) {
            orderId = (data && data.order_id) || orderId;
            this.heldOrders = this.heldOrders.filter(o => o.id !== orderId);
            if (data.receipt_unavailable) {
                this.setWaBill({});
                this.showToast(data.message, 'success');
                this.loadReprintBills();
                return true;
            }
            this.lastInvoiceNumber = data.invoice_number || ''; this.lastTransactionId = data.transaction_id || null;
            this.lastOrderId = orderId || null;
            // Task 1025: paid bill ki order type ka snapshot (payOrderType pehle hi
            // held-order/override se capture ho chuka) — tables-first wapsi ka gate.
            this.lastOrderType = payOrderType || null;
            this.lastTotal = Number(data.total_amount ?? savedTotal ?? 0); this.lastPaymentMethod = data.payment_method || method;
            if (this.lastCashReceived > 0 || Number(data.change_due) > 0) {
                this.lastCashReceived = Number(data.cash_received ?? this.lastCashReceived);
            }
            this.lastChangeDue = Number(data.change_due ?? (this.lastPaymentMethod === 'cash' ? Math.max(0, this.lastCashReceived - this.lastTotal) : 0));
            this.lastPraNumber = data.pra_invoice_number || ''; this.lastPraStatus = data.pra_status || '';
            this.lastWaiterName = (this.incomingOrderInfo && this.incomingOrderInfo.waiter) ? this.incomingOrderInfo.waiter : ((heldOrd && heldOrd.waiter) ? heldOrd.waiter : '');
            // Task 921: clear the claimed-waiter state once its order is paid so the NEXT
            // non-waiter sale does not inherit a stale incomingOrderInfo.waiter.
            // (payHeldOrderDirect never calls clearCart(), so without this the global
            //  incomingOrderInfo stays set and bleeds the waiter name into the popup.)
            if (this.incomingOrderId && this.incomingOrderId === orderId) {
                this.incomingOrderId = null;
                this.incomingOrderInfo = null;
            }
            this.lastItemsCount = (this.cart || []).reduce((s, i) => s + (parseFloat(i.quantity) || 0), 0);
            this.lastSaleAt = Date.now();
            this.setWaBill(data); // Task 1036: WhatsApp Bill button/auto-open
            this.showReceipt = true;
            this.scheduleReceiptAutoClose();
            this.startPraPoll(); // Task 655: agent-mode 'pending' → badge + receipt auto-flip
            this.$nextTick(() => { setTimeout(() => this.triggerConfetti(), 300); });
            // Print order: INVOICE FIRST → KOT AFTER. Cashier-requested sequence.
            // Uses postMessage-chained engine — KOT never fires before the receipt
            // print dialog is dismissed (was a race in the old setTimeout(200/1800) impl
            // on slow networks where KOT iframe loaded before receipt iframe).
            // Replay edge (no order_id in the response): KOT from the transaction.
            // Task 1356: data.kot_pending = server-confirmed "kitchen ne ye lines
            // dekhi hi nahi" — dine-in finals par safety-net KOT isi se chalti hai.
            // Task 1379: same flag drives the popup's KOT button (first send vs reprint).
            this.lastKotPending = !!(data && data.kot_pending);
            if (!data.replayed) { this.runAutoPrintChain(orderId, payOrderType, orderId ? null : (data.transaction_id || null), skipReceipt, false, !!(data && data.kot_pending)); }
            // Refresh provisional badge count when this save was provisional.
            if (provisional || payOrderType === 'delivery') { this.loadLocalBills(); }
            // Refresh failed badge so cashier sees pending/failed state in real time.
            this.loadFailedBills();
            this.loadReprintBills(); // Akhri Bills strip stays current
            if (this.tableBoardEnabled) this.loadTableStatus(); // Table Board: paid table frees up
            return true;
        },

        // ── Task 1036: WhatsApp Bill (owner voice note 17 Aug 2026) ─────────
        // Success-response hook: stores the wa extras for the receipt popup
        // button and (auto-open mode) tries to open the chat right away.
        // Popup-blocked auto-open = pulse-highlight fallback on the button —
        // an empty wa.me can NEVER open (server sends nulls when unroutable).
        setWaBill(data) {
            this.lastWaPhone = (data && data.wa_phone) || null;
            this.lastWaCustomerName = data?.wa_customer_name ?? null;
            this.lastShareUrl = (data && data.share_url) || null;
            this.waHighlight = false;
            // Consume the gesture-reserved tab (see reserveWaWindow). Kept on
            // window (NOT Alpine state) — proxying a Window object is unsafe.
            clearTimeout(window.__waReserveTimer);
            const w = (window.__waReservedWin && !window.__waReservedWin.closed) ? window.__waReservedWin : null;
            window.__waReservedWin = null;
            if (this.waBillEnabled && this.waBillAutoOpen && this.lastWaPhone && this.lastShareUrl) {
                if (w) {
                    // Reserved inside the pay click/Enter gesture — navigating it
                    // is never popup-blocked, so auto-open reliably works here.
                    try { w.location = this.waBillLinkFromLast(); return; } catch (e) { try { w.close(); } catch (e2) {} }
                }
                // No reserved tab (promote/settle paths without a known phone at
                // click time): best-effort open — popup-block par button pulse
                // fallback (customize sub-label says exactly this).
                setTimeout(() => this.openWaBill(true), 150);
            } else if (w) {
                // Bill turned out not WhatsApp-able (no phone / provisional /
                // feature off server-side) — never leave a stray blank tab.
                try { w.close(); } catch (e) {}
            }
        },
        // Auto-open must be BORN inside the cashier's pay click/Enter gesture or
        // the browser popup-blocks it (a fetch callback is not a gesture): reserve
        // a blank tab now; setWaBill() navigates it to wa.me when the server
        // confirms the extras, or closes it otherwise. A watchdog closes it on
        // pay failure paths that never reach setWaBill.
        reserveWaWindow(phone) {
            if (!this.waBillEnabled || !this.waBillAutoOpen) return;
            if (window.__waReservedWin && !window.__waReservedWin.closed) { try { window.__waReservedWin.close(); } catch (e) {} }
            window.__waReservedWin = null;
            const digits = String(phone || '').replace(/\D/g, '');
            if (digits.length < 10) return; // no routable-looking number → no blank-tab flash
            try { window.__waReservedWin = window.open('about:blank', '_blank'); } catch (e) { window.__waReservedWin = null; }
            if (window.__waReservedWin) {
                clearTimeout(window.__waReserveTimer);
                window.__waReserveTimer = setTimeout(() => {
                    if (window.__waReservedWin && !window.__waReservedWin.closed) { try { window.__waReservedWin.close(); } catch (e) {} }
                    window.__waReservedWin = null;
                }, 12000);
            }
        },
        waBillMessage(number, total, url) {
            return '*' + (this.waShopName || '') + '*\n'
                + window.TXT.invoice_word + ': ' + (number || '') + '\n'
                + window.TXT.total_word + ': Rs ' + Number(total || 0).toLocaleString() + '\n'
                + window.TXT.wa_msg_receipt + ': ' + url + '\n'
                + window.TXT.wa_msg_thanks;
        },
        waBillSummary(name, total) {
            const customer = String(name || '').replace(/\s+/g, ' ').trim() || window.TXT.walk_in_customer;
            return customer + '\n' + window.TXT.total_word + ': Rs ' + Number(total || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
        },
        waBillLinkFromLast(summary = false) {
            if (!this.lastWaPhone || !this.lastShareUrl) return null;
            const msg = summary
                ? this.waBillSummary(this.lastWaCustomerName, this.lastTotal)
                : this.waBillMessage(this.lastPraNumber || this.lastInvoiceNumber, this.lastTotal, this.lastShareUrl);
            return 'https://wa.me/' + this.lastWaPhone + '?text=' + encodeURIComponent(msg);
        },
        openWaBill(auto = false, summary = false) {
            const link = this.waBillLinkFromLast(summary);
            if (!link) return;
            const w = window.open(link, '_blank');
            if (!w) {
                // Popup blocked (auto-open from a fetch callback usually is) —
                // highlight the button; the cashier's own click always works.
                this.waHighlight = true;
                if (!auto) this.showToast(window.TXT.wa_popup_blocked, 'error');
                return;
            }
            this.waHighlight = false;
        },
        // Recipe applicability for a held item the cloud poll delivered without
        // its recipe facts: the baked product catalogue is the same frozen truth
        // the cart uses (stock ids 'ingredient-N'). Explicit facts on the item win.
        _heldItemRecipeFacts(item) {
            if (Array.isArray(item.recipe_snapshot)) {
                return { has_recipe: item.has_recipe == null ? item.recipe_snapshot.length > 0 : !!item.has_recipe,
                    recipe_snapshot: item.recipe_snapshot.map(part => ({ stock_id: String(part.stock_id), quantity: Number(part.quantity) })) };
            }
            const product = (item.item_type || 'product') === 'product' && item.item_id != null
                ? (this.allProducts || []).find(p => String(p.id) === String(item.item_id)) : null;
            const recipe = product && Array.isArray(product.recipe_snapshot)
                ? product.recipe_snapshot.map(part => ({ stock_id: String(part.stock_id), quantity: Number(part.quantity) })) : [];
            return { has_recipe: recipe.length > 0, recipe_snapshot: recipe };
        },
        localHeldSaleSnapshot(orderId, heldOrd, method, savedTotal, payUuid, payOrderType, cashTender = Number(this.cashReceived)) {
            if (heldOrd?.items?.some(i => i.promotion_snapshot || i.promotion_quote)) return null;
            if (!['cash', 'card'].includes(method)) return null;
            if (!heldOrd || !Array.isArray(heldOrd.items) || !heldOrd.items.length) return null;
            // Shop-PC held order (Offline Mode): lines + totals come VERBATIM from
            // the frozen hold (hold-time tax rates) via the shared pure helper.
            const localFrozen = heldOrd.local === true && window.NestPosLocal && window.NestPosLocal.offlineHeld
                ? window.NestPosLocal.offlineHeld.settlementFromRow(heldOrd, {
                    discount_cents: Math.round(Number(heldOrd.discount_amount || 0) * 100) })
                : null;
            if (heldOrd.local === true && !localFrozen) return null;
            const rate = localFrozen ? localFrozen.tax_pricing.rate_basis_points / 100 : (method === 'card'
                ? (this.taxRules['debit_card'] || this.taxRules['card'] || 8)
                : (this.taxRules['cash'] || 16));
            const items = localFrozen ? localFrozen.items : heldOrd.items.map(item => {
                const quantity = Number(item.quantity);
                const unitPrice = Number(item.unit_price);
                const recipeFacts = this._heldItemRecipeFacts(item);
                return {
                    line_id: String(item.id),
                    product_id: item.item_id == null ? null : String(item.item_id),
                    name: String(item.item_name || '').trim(),
                    quantity,
                    unit_price: this.r2(unitPrice),
                    line_total: this.r2(quantity * unitPrice),
                    type: item.item_type || 'product',
                    item_id: item.item_id || null,
                    is_tax_exempt: !!item.is_tax_exempt,
                    _manual: item.item_id == null,
                    fulfillment: item.fulfillment || null, line_uid: item.line_uid || item.cart_uid, special_notes: item.special_notes || null,
                    promotion_quote: item.promotion_quote || null,
                    item_discount_type: item.item_discount_type || 'percentage',
                    item_discount_value: Number(item.item_discount_value || 0),
                    deal_snapshot: item.item_type === 'deal' && Array.isArray(item.deal_snapshot)
                        ? item.deal_snapshot.map(component => ({
                            ...component,
                            recipe_snapshot: Array.isArray(component.recipe_snapshot)
                                ? component.recipe_snapshot.map(part => ({ ...part }))
                                : null,
                            tax_facts: component.tax_facts ? { ...component.tax_facts } : null,
                        }))
                        : null,
                    has_recipe: recipeFacts.has_recipe,
                    tax_snapshot: {
                        rate_basis_points: Math.round(rate * 100),
                        exempt: !!item.is_tax_exempt,
                        inclusive: !!this.taxInclusive,
                        menu_rate_basis_points: this.taxMenuRate == null ? null : Math.round(this.taxMenuRate * 100),
                    },
                    recipe_snapshot: recipeFacts.recipe_snapshot,
                };
            });
            if (items.some(item => !item.name || !Number.isInteger(item.quantity) || item.quantity < 1 ||
                !Number.isFinite(item.unit_price) || item.unit_price < 0)) return null;
            if (items.some(item => item.type === 'deal' &&
                (!Array.isArray(item.deal_snapshot) || !item.deal_snapshot.length))) return null;
            const subtotal = localFrozen ? localFrozen.totals.subtotal : this.r2(items.reduce((sum, item) => sum + item.line_total, 0));
            const discount = localFrozen ? localFrozen.totals.discount_amount : this.r2(Number(heldOrd.discount_amount || 0));
            const total = localFrozen ? localFrozen.totals.total_amount : this.r2(Number(savedTotal || heldOrd.total_amount || 0));
            const ratio = subtotal > 0 ? Math.max(0, (subtotal - discount) / subtotal) : 1;
            const taxable = heldOrd.items.filter(item => !item.is_tax_exempt)
                .reduce((sum, item) => sum + Number(item.subtotal || 0), 0) * ratio;
            const includedBaseRate = this.taxMenuRate !== null && this.taxMenuRate > 0 ? this.taxMenuRate : rate;
            const taxInclusive = localFrozen ? localFrozen.totals.tax_inclusive : !!this.taxInclusive;
            const tax = localFrozen ? localFrozen.totals.tax_amount : (this.taxInclusive
                ? this.r2(taxable * rate / (100 + includedBaseRate))
                : Math.max(0, this.r2(total - subtotal + discount)));
            return {
                scope: {
                    company_id: String(this._offlineCompanyId),
                    branch_id: String(this._localCoreBranchId),
                    user_id: String(this._localCoreUserId),
                },
                offline_uuid: payUuid,
                occurred_at_ms: Date.now(),
                business_date: this.bizToday || new Date().toISOString().slice(0, 10),
                payment_method: method === 'cash' ? 'cash' : 'card',
                provisional: false,
                pra_reporting_enabled: !!this.praEnabled,
                inventory_enabled: !!this._localCoreInventoryEnabled,
                order_type: payOrderType || heldOrd.order_type || null,
                customer_credit: false,
                incoming_order_id: null,
                recalled_order_id: Number.isFinite(Number(orderId)) ? Number(orderId) : null,
                table_id: heldOrd.table ? heldOrd.table.id : null,
                online_payment_confirmed: !!this._onlineOkByOrder[orderId],
                order_ref: {
                    id: String(orderId),
                    order_number: heldOrd.order_number || null,
                    order_type: payOrderType || heldOrd.order_type || null,
                    table_id: heldOrd.table ? heldOrd.table.id : null,
                },
                customer_ref: {
                    id: heldOrd.customer_id || null,
                    name: heldOrd.customer_name || null,
                    phone: heldOrd.customer_phone || null,
                },
                customer_id: heldOrd.customer_id || null,
                delivery_address: heldOrd.delivery_address || null,
                discount_type: heldOrd.discount_type || 'amount',
                discount_value: Number(heldOrd.discount_value || 0),
                cash_received: method === 'cash' && cashTender > 0 ? cashTender : total,
                terminal_id: this.terminalId || null,
                customer_name: heldOrd.customer_name || null,
                customer_phone: heldOrd.customer_phone || null,
                items,
                totals: {
                    subtotal, discount_amount: discount, tax_amount: tax,
                    total_amount: total, tax_inclusive: taxInclusive,
                },
                tax_pricing: localFrozen ? localFrozen.tax_pricing : {
                    inclusive: !!this.taxInclusive,
                    rate_basis_points: Math.round(rate * 100),
                    menu_rate_basis_points: this.taxMenuRate == null ? null : Math.round(this.taxMenuRate * 100),
                },
            };
        },
        // Reprint list / preview: purane bill ka share token on-demand mint hota
        // hai. The blank tab opens SYNCHRONOUSLY (inside the click gesture) and
        // navigates after the fetch — window.open after an await would be
        // popup-blocked on Chrome.
        async waShareReprint(bill, summary = false) {
            if (!bill || !bill.wa_phone || this.waReprintBusyId) return;
            if (summary) {
                const message = this.waBillSummary(bill.customer_name, bill.total_amount);
                if (!window.open('https://wa.me/' + bill.wa_phone + '?text=' + encodeURIComponent(message), '_blank')) {
                    this.showToast(window.TXT.wa_popup_blocked, 'error');
                }
                return;
            }
            this.waReprintBusyId = bill.id;
            const w = window.open('', '_blank');
            try {
                const res = await fetch('/pos/transaction/' + bill.id + '/share-link', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });
                const data = await res.json();
                if (!data || !data.url) throw new Error('no share url');
                const msg = this.waBillMessage(bill.pra_invoice_number || bill.invoice_number, bill.total_amount, data.url);
                const link = 'https://wa.me/' + bill.wa_phone + '?text=' + encodeURIComponent(msg);
                if (w) {
                    w.location = link;
                } else if (!window.open(link, '_blank')) {
                    this.showToast(window.TXT.wa_popup_blocked, 'error');
                }
            } catch (e) {
                console.error('waShareReprint', e);
                if (w) { try { w.close(); } catch (e2) {} }
                this.showToast(window.TXT.wa_link_failed, 'error');
            }
            this.waReprintBusyId = null;
        },

        async payHeldOrderDirect(orderId, method, savedTotal, provisional = false, orderTypeOverride = null, skipReceipt = false, payUuid = null, boardCash = null) {
            // Order type captured NOW (owner, Jul 2026): held-modal pays read it from
            // the heldOrders entry (removed from the list on success below); billing
            // pass-through orders are never in heldOrders → falls back to the current
            // order-type widget. Drives the dine-in no-KOT-at-final rule in the chain.
            // Table Board pays pass an explicit orderTypeOverride (the tile's own
            // order_type) — foreign-terminal orders are NOT in this.heldOrders, and
            // falling back to the widget could mislabel a dine_in as takeaway and
            // wrongly re-trigger the auto-KOT chain.
            const heldOrd = this.heldOrders.find(o => o.id === orderId);
            const payOrderType = orderTypeOverride || (heldOrd && heldOrd.order_type) || this.orderType || null;
            const cashTender = boardCash ? boardCash.tender : parseFloat(this.cashReceived);
            const deliveryMode = boardCash
                ? (boardCash.deliveryCollectionMode ?? null)
                : this.deliveryCollectionMode || heldOrd?.delivery_collection_mode || (payOrderType === 'delivery' ? 'rider' : 'counter');
            // Task 994: idempotency key — billing pass-through passes the sale-level
            // uuid in; DIRECT held-order pays (held modal / table board) mint one
            // per order id and REUSE it on retry, so a lost-response retry replays
            // the original bill (with receipt data) instead of dead-ending on 409.
            const effPayUuid = payUuid || (this._payUuidByOrder[orderId] = this._payUuidByOrder[orderId] || this._newOfflineUuid());
            try {
                // A shop-PC (Local Core) order has no cloud id yet → settle it where it
                // lives; once the cloud copy arrives the poll swaps it for the cloud row.
                if (heldOrd && heldOrd.local === true) throw new Error('local_core_order');
                // PROVISIONAL BILL FLOW — when true, RestaurantPosController::payOrder
                // forces pra_status='local' and skips PRA submission. Bill remains
                // editable / deletable until promoted via "Submit to PRA — Make Final".
                const res = await this.fetchWithTimeout(`/pos/restaurant/orders/${orderId}/pay`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }, body: JSON.stringify({ payment_method: method, save_as_provisional: !!provisional, pay_uuid: effPayUuid, cash_received: method === 'cash' && cashTender > 0 ? cashTender : null, delivery_collection_mode: deliveryMode, delivery_address: (payOrderType === 'delivery' || heldOrd?.items?.some(i => i.fulfillment === 'delivery')) ? (((heldOrd && (heldOrd.delivery_address || '').trim()) || (this.selectedDeliveryAddress || '').trim()) || null) : null, terminal_id: this.terminalId || null, online_payment_confirmed: !!this._onlineOkByOrder[orderId] }) });
                if (!res.ok) {
                    const bodyText = await res.text().catch(() => '');
                    console.error('[payOrder] HTTP', res.status, res.statusText, bodyText.slice(0, 500));
                    // Backend sends the REAL reason (insufficient stock / already paid /
                    // quota) as JSON with a 4xx status — surface data.message instead of
                    // a useless "Pay HTTP 400" (Frost & Brew live issue, Jul 2026). The
                    // held order is untouched on failure, so the cashier can fix stock
                    // and Recall → Pay again.
                    let errData = null;
                    try { errData = JSON.parse(bodyText); } catch (_) {}
                    if (errData && errData.stock_error) { this.stockError = errData.message; this.showPayModal = true; }
                    // Task 216: quota-full 403 where the backend says a provisional retry
                    // would pass the flow rules (delivery-only on restaurant-ish shops) →
                    // offer a one-click provisional settle instead of a dead-end error.
                    if (res.status === 403 && errData && errData.quota_full && errData.provisional_allowed && !provisional) {
                        if (confirm(window.TXT.quota_provisional_prompt || errData.message)) {
                            return await this.payHeldOrderDirect(orderId, method, savedTotal, true, orderTypeOverride, skipReceipt, effPayUuid, boardCash);
                        }
                    }
                    // ONLINE ADAIGI GATE (owner, 26 Aug 2026): jis bill par "paise
                    // online aayenge" ka nishan laga hai woh server par tab tak final
                    // nahi hota jab tak counter tasdeeq na kare. Server 422 bhejta
                    // hai → yahan tasdeeq wala modal khulta hai aur HAAN par WOHI
                    // pay dobara chalti hai (same pay_uuid = duplicate bill nahi).
                    // Gate server par hai, is liye har pay raasta — held row, table
                    // tile, panel final — apne aap isi se guzarta hai.
                    if (res.status === 422 && errData && errData.code === 'online_payment_awaited') {
                        this.onlineConfirm = {
                            orderId: orderId,
                            args: [orderId, method, savedTotal, provisional, orderTypeOverride, skipReceipt, effPayUuid, boardCash],
                            total: Number(errData.online_total_amount ?? savedTotal ?? ((heldOrd && heldOrd.total_amount) || 0)),
                        };
                        return false;
                    }
                    this.showToast((errData && errData.message) || ('Payment failed (HTTP ' + res.status + ') — F12 console'), 'error');
                    return false;
                }
                const data = await res.json();
                if (data.success) {
                    // Sale done — retire this order's retry key (next pay of any
                    // other order mints its own). Success body handled centrally.
                    delete this._payUuidByOrder[orderId];
                    // Online-adaigi ki tasdeeq bhi isi bill tak mehdood thi.
                    delete this._onlineOkByOrder[orderId];
                    if (boardCash) this.lastCashReceived = boardCash.tender;
                    if ((data.payment_method || method) !== 'cash') this.lastCashReceived = 0;
                    return this.applyPaySuccess(data, orderId, method, savedTotal, payOrderType, skipReceipt, provisional, heldOrd);
                } else { if (data.stock_error) { this.stockError = data.message; this.showPayModal = true; } this.showToast(data.message || window.TXT.payment_failed, 'error'); if (res.status === 409 && this.tableBoardEnabled) this.loadTableStatus(); return false; }
            } catch (e) {
                console.error('[payHeldOrderDirect] FAIL', e);
                const snapshot = this.localHeldSaleSnapshot(orderId, heldOrd, method, savedTotal, effPayUuid, payOrderType, boardCash?.tender);
                const totalCents = Math.round(Number(snapshot ? snapshot.totals.total_amount : (savedTotal || (heldOrd && heldOrd.total_amount) || 0)) * 100);
                const local = window.NestPosLocal && snapshot && await window.NestPosLocal.heldOrder.settleWithSale(
                    String(orderId), snapshot, {
                        business_date: snapshot.business_date,
                        total_cents: totalCents,
                        tax_cents: Math.round(snapshot.totals.tax_amount * 100),
                        discount_cents: Math.round(snapshot.totals.discount_amount * 100),
                        payment: {
                            method: snapshot.payment_method,
                            cash_received: snapshot.cash_received,
                            terminal_id: snapshot.terminal_id,
                        },
                        customer_ref: snapshot.customer_ref,
                        order_ref: snapshot.order_ref,
                        offline_uuid: snapshot.offline_uuid,
                        online_payment_confirmed: !!this._onlineOkByOrder[orderId],
                    }
                );
                if (local && local.success) {
                    this.heldOrders = this.heldOrders.filter(o => o.id !== orderId);
                    delete this._payUuidByOrder[orderId];
                    delete this._onlineOkByOrder[orderId];
                    this.showToast(window.TXT.payment_saved_pending, 'success');
                    return true;
                }
                this.showToast((local && (local.message || local.error)) ||
                    'Payment was not saved locally. The held order remains open.', 'error');
                return false;
            }
        },

        closeReceiptAfterAcceptedPrint(transactionId) {
            // Wait for the entire receipt/KOT chain; never cancel an active job.
            // Timeout or a newer sale leaves the current dialog untouched.
            const started = Date.now();
            const finish = () => {
                if (!this.showReceipt || this.lastTransactionId !== transactionId) return;
                if (this.printChainBusy()) {
                    if (Date.now() - started < 45000) setTimeout(finish, 100);
                    return;
                }
                this.cancelReceiptAutoClose();
                this.closeReceiptPopup();
            };
            setTimeout(finish, 100);
        },

        // Receipt popup auto-close countdown (owner, 23 Jul 2026). Rules:
        // - 0 / missing setting on old tabs = persistent popup (old behavior).
        // - Hover pauses (receiptClosePaused), any click/keypress cancels outright.
        // - Let the print chain finish before automatically closing the preview.
        scheduleReceiptAutoClose() {
            this.cancelReceiptAutoClose();
            const secs = parseInt(this.receiptAutoCloseSecs, 10) || 0;
            if (secs <= 0) return; // 0 = never auto-close
            this.receiptCloseLeft = secs;
            this.receiptAutoCloseTimer = setInterval(() => {
                if (!this.showReceipt) { this.cancelReceiptAutoClose(); return; }
                if (this.receiptClosePaused) return; // mouse is on the popup — hold
                if (this.receiptCloseLeft > 1) { this.receiptCloseLeft--; return; }
                // Reached zero — if popup-print iframes/timers are still in flight,
                // wait 2 more seconds instead of cancelling their prints.
                if (this.printWorkInFlight > 0 || (this.pendingPrintTimers && this.pendingPrintTimers.length) || (this.printMessageHandlers && this.printMessageHandlers.length)) {
                    this.receiptCloseLeft = 2;
                    return;
                }
                this.cancelReceiptAutoClose();
                // Task 779: Tables-first flow ON → auto-close bhi Tables screen par
                // wapas le jata hai (print chain yahan tak pehle hi drain ho chuki).
                if (this.returnToTablesAfterReceipt()) return;
                this.showReceipt = false;
            }, 1000);
        },

        // ── Task 655: AGENT-MODE PRA STATUS POLL ────────────────────────────
        // Agent-handled companies (Company::agentHandlesPra) save the bill as
        // pra_status='pending'; the Desktop Agent submits it from the shop PC
        // within seconds. The popup used to sit on "REPORTING TO PRA…" forever.
        // Poll the tiny status endpoint (~2.5s interval, bounded 30s) so the
        // badge flips to PRA VERIFIED + fiscal number and the receipt iframe
        // reloads with the fiscal box + QR. Popup band → stopPraPoll (x-effect).
        async waitForFbrPosReceipt(txnId) {
            const deadline = Date.now() + 18000;
            do {
                const status = await this._fetchPraStatus(txnId, Math.min(2000, Math.max(1, deadline - Date.now())));
                if (status?.fbr_pos_ready && this.lastTransactionId === txnId && this.showReceipt) {
                    this.refreshReceiptIframe();
                }
                if (!status?.fbr_pos_pending) return;
                await new Promise(resolve => setTimeout(resolve, Math.min(750, Math.max(0, deadline - Date.now()))));
            } while (Date.now() < deadline);
        },
        praPollTimer: null,
        startPraPoll() {
            this.stopPraPoll();
            if (this.lastPraStatus !== 'pending' || !this.lastTransactionId || this.lastIsOffline) return;
            const txnId = this.lastTransactionId;
            const deadline = Date.now() + 30000;
            let inflight = false;
            this.praPollTimer = setInterval(async () => {
                if (this.lastTransactionId !== txnId || Date.now() > deadline) { this.stopPraPoll(); return; }
                if (inflight) return; // slow response must not stack requests
                inflight = true;
                const st = await this._fetchPraStatus(txnId);
                inflight = false;
                if (!st || this.lastTransactionId !== txnId) return;
                if (st.pra_status && st.pra_status !== 'pending') {
                    this._applyPraStatus(txnId, st);
                    // submitted = terminal. failed/offline: badge update ho chuka,
                    // lekin agent retry kar sakta hai — deadline tak poll jaari.
                    if (st.pra_status === 'submitted') this.stopPraPoll();
                }
            }, 2500);
        },
        stopPraPoll() {
            if (this.praPollTimer) { clearInterval(this.praPollTimer); this.praPollTimer = null; }
        },
        async _fetchPraStatus(txnId, timeoutMs = 5000) {
            try {
                const res = await fetch('/pos/transaction/' + txnId + '/pra-status', { headers: { 'Accept': 'application/json' }, signal: AbortSignal.timeout(timeoutMs) });
                if (!res.ok) return null;
                return await res.json();
            } catch (e) { return null; } // network blip — next tick retries
        },
        // Apply a status flip to the popup's shared state: badge + PRA number +
        // fresh receipt iframe; failed/offline flips refresh the F11 badge too.
        _applyPraStatus(txnId, st) {
            if (this.lastTransactionId !== txnId) return; // a new sale took over
            const prev = this.lastPraStatus;
            this.lastPraStatus = st.pra_status || '';
            if (st.pra_invoice_number) this.lastPraNumber = st.pra_invoice_number;
            if (prev !== this.lastPraStatus) {
                this.refreshReceiptIframe();
                if (this.lastPraStatus === 'failed' || this.lastPraStatus === 'offline') this.loadFailedBills();
            }
        },
        // Receipt iframe reload (cache-bust) — pending→submitted flip ke baad
        // popup ke andar receipt PRA fiscal box + QR ke saath taaza dikhe.
        refreshReceiptIframe() {
            if (!this.showReceipt || this.lastIsOffline || !this.lastTransactionId) return;
            try {
                const el = this.$refs.receiptIframe;
                if (!el) return;
                el.src = (this.isRestaurantMode ? '/pos/restaurant/receipt/' : '/pos/transaction/') + this.lastTransactionId + (this.isRestaurantMode ? '' : '/receipt') + '?_pra=' + Date.now();
            } catch (e) { /* best-effort — popup badge is already correct */ }
        },
        // Bounded background fiscal refresh (max ~4.8s): bill abhi 'pending' ho
        // to status/receipt popup ko fresh rakho, magar physical print-job enqueue
        // ko kabhi is poll ke peeche mat roko. Pending receipt par localized
        // "being reported to PRA" clarifier pehle se maujood hai. Errors silent.
        async praPrintGrace() {
            if (this.lastPraStatus !== 'pending' || !this.lastTransactionId || this.lastIsOffline) return;
            const txnId = this.lastTransactionId;
            for (let i = 0; i < 4; i++) {
                await new Promise(r => setTimeout(r, 1200));
                if (this.lastTransactionId !== txnId) return; // new sale took over
                if (this.lastPraStatus !== 'pending') return; // badge poll flipped it already
                const st = await this._fetchPraStatus(txnId);
                if (st && st.pra_status && st.pra_status !== 'pending') {
                    this._applyPraStatus(txnId, st);
                    return;
                }
            }
        },

        cancelReceiptAutoClose() {
            if (this.receiptAutoCloseTimer) { clearInterval(this.receiptAutoCloseTimer); this.receiptAutoCloseTimer = null; }
            this.receiptCloseLeft = 0;
            this.receiptClosePaused = false;
        },

        recallOrder(order) {
            if (this.cart.length > 0 && !confirm(window.TXT.replace_cart_with_recalled)) return;
            // skip_kitchen wapas cart par: yehi nishan Delivery Charges line ko
            // dobara "_delivery" banata hai, warna recall ke baad woh aam manual
            // line ban kar re-hold rok deti aur KOT par chhap jati.
            this.cart = this.restoreFulfillmentCart(order.items).map(i => ({ cart_uid: i.cart_uid, kot_sent_quantity: i.kot_sent_quantity, item_id: i.item_id, item_type: i.item_type, item_name: i.item_name, quantity: parseFloat(i.quantity), unit_price: parseFloat(i.unit_price), fulfillment: i.fulfillment || null, line_uid: i.line_uid || null, kot_printed_at: i.kot_printed_at || null, special_notes: i.special_notes || '', is_tax_exempt: i.is_tax_exempt || false, promotion_quote: i.promotion_quote || i.promotion_snapshot || null, item_discount_type: i.item_discount_type || 'percentage', item_discount_value: parseFloat(i.item_discount_value) || 0, showItemDiscount: parseFloat(i.item_discount_value) > 0, skip_kitchen: !!i.skip_kitchen, _delivery: !!i.skip_kitchen }));
            // Delivery-fee input bhi bhar do, warna cashier ko lagta hai fee gayab
            // hai aur dobara type karne par doosri line ban jati.
            const recalledFee = this.cart.find(c => c && c._delivery);
            this.deliveryChargeInput = recalledFee ? recalledFee.unit_price : '';
            this.deliveryCollectionMode = order.delivery_collection_mode || null;
            this.kitchenNotes = order.kitchen_notes || '';
            this.recalledOrderId = order.id;
            this.priorityOrder = order.priority || false;
            if (order.discount_type && parseFloat(order.discount_value) > 0) { this.discountType = order.discount_type; this.discountValue = parseFloat(order.discount_value) || 0; this.showDiscount = true; } else { this.discountType = 'percentage'; this.discountValue = 0; this.discountAmount = 0; this.showDiscount = false; }
            if (order.table) { this.selectedTable = { id: order.table.id, table_number: order.table.table_number }; this.orderType = 'dine_in'; }
            // Task 183 (FBR Task 170 parity): restore the held order's type too —
            // a held DELIVERY order must not recall as the default 'takeaway'.
            else if (order.order_type) { this.orderType = order.order_type; }
            this.selectedCustomer = (order.customer_id || order.customer_phone || order.customer_name) ? { id: order.customer_id || null, name: order.customer_name || window.TXT.customer_word, phone: order.customer_phone || '' } : null;
            this.customerPhoneQuery = this.selectedCustomer ? (this.selectedCustomer.phone || this.selectedCustomer.name) : '';
            // Task 183: restore the delivery-address snapshot. Same pin-then-merge
            // pattern as enterEditMode: the snapshot shows instantly; the saved
            // address book merges in behind it (loadCustomerAddresses resets the
            // list + auto-selects the default, so re-pin after it finishes).
            if (this.hasDeliveryPortion()) this.loadCustomerAddresses(order.delivery_address || '');
            // Task 781: meta snapshot for the in-panel table actions — the order
            // leaves heldOrders on the next line, so KOT gating + the cancel
            // modal would otherwise lose kot_sent_at / order_number.
            this.recalledOrderMeta = { order_number: order.order_number || null, kot_sent_at: order.kot_sent_at || null, source: order.source || null, online_payment_awaited_at: order.online_payment_awaited_at || null, local: order.local === true, local_revision: order.local_revision || 0 };
            // Task 1028: recall ke foran baad ka fingerprint — table-switch par
            // isi se compare ho kar dirty (edited) carts ko explicit choice milti hai.
            this._recallCartBaseline = this.cartEditFingerprint();
            this.heldOrders = this.heldOrders.filter(o => o.id !== order.id); this.showHeldOrders = false; this.showToast(window.TXT.order_recalled_for_editing, 'success');
        },

        async addQuickCustomer() {
            // Name is OPTIONAL (owner request, Jul 2026) — phone is the identifier.
            if (!this.quickCustomerPhone.trim()) {
                this.showToast(window.TXT.phone_required, 'error'); return;
            }
            const name = this.quickCustomerName.trim();
            const phone = this.quickCustomerPhone.trim();
            const address = this.quickCustomerAddress.trim();
            try {
                const res = await this.fetchWithTimeout('{{ route("pos.restaurant.customer-store", [], false) }}', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ name: name || null, phone: phone, address: address || null }),
                }, 12000);
                const data = await res.json();
                if (data.customer || data.success) {
                    const cust = data.customer || { id: Date.now(), name: name || phone, phone: phone, address: address };
                    if (!data.existing) this.allCustomers.push(cust);
                    this._selectQuickCustomer(cust, data.existing ? window.TXT.customer_found_prefix + cust.name : window.TXT.customer_added_prefix + cust.name, 'success');
                } else { this.showToast(data.message || window.TXT.failed_word, 'error'); }
            } catch (e) {
                // No line (or the request timed out). The number the cashier just
                // typed is real work — queue it instead of throwing it away, and
                // let the bill go out with the same name/phone right now.
                const queued = await this._queueOfflineCustomer(name, phone, address);
                if (!queued) { this.showToast(window.TXT.error_adding_customer, 'error'); return; }
                this._selectQuickCustomer(queued, window.TXT.customer_saved_offline, 'success');
            }
        },
        _selectQuickCustomer(cust, msg, tone) {
            this.selectedCustomer = cust; this.showQuickAdd = false;
            if (this.hasDeliveryPortion()) this.loadCustomerAddresses();
            this.customerPhoneQuery = cust.phone || cust.name;
            this.quickCustomerName = ''; this.quickCustomerPhone = ''; this.quickCustomerAddress = ''; this.showCustomerPicker = false;
            this.showToast(msg, tone);
        },
        async _queueOfflineCustomer(name, phone, address) {
            const rec = {
                uuid: this._custQueueKey(phone),
                company_id: this._offlineCompanyId,
                name: name || phone,
                phone: phone,
                address: address || null,
                queued_at: Date.now(),
                tries: 0,
            };
            try { await this.idbCustPut(rec); } catch (e) { return null; }
            this._markConnectivity(false);
            await this.refreshOfflineCustomerCount();
            const cust = { id: null, name: rec.name, phone: rec.phone, address: rec.address, _offlineCustomerUuid: rec.uuid };
            if (!Array.isArray(this.allCustomers)) this.allCustomers = [];
            const digits = String(phone || '').replace(/\D/g, '');
            if (!this.allCustomers.some(c => String(c.phone || '').replace(/\D/g, '') === digits)) {
                this.allCustomers.push(cust);
            }
            return cust;
        },

        get effectiveDiscountLimit() {
            if (this.posRole === 'pos_admin') return 100;
            return this.managerOverrideActive ? {{ (float) ($hasManagerPin ? ($company->manager_discount_limit ?? 50) : 100) }} : this.discountLimit;
        },
        get maxAmountDiscount() {
            // Rs cap for amount-type discounts = limit% of the subtotal (owner rule, Jul 2026:
            // discount capped at the SAME percentage limit on BOTH types). pos_admin has
            // limit=100 → cap equals the full subtotal (unchanged behavior for admins).
            return Math.min(this.effectiveSubtotal, Math.round(this.effectiveSubtotal * this.effectiveDiscountLimit) / 100);
        },
        checkDiscountLimit(val, type) {
            // BOTH discount types respect the role-based cap (owner rule, Jul 2026):
            // percentage capped at limit%, amount capped at limit% of the subtotal.
            // Use 2-dp integer comparison to dodge JS float precision (0.1 + 0.2 = 0.30000…04).
            const valCents = Math.round((Number(val) || 0) * 100);
            if (type === 'percentage' && valCents > Math.round(this.effectiveDiscountLimit * 100)) return false;
            if (type === 'amount' && this.effectiveSubtotal > 0 && valCents > Math.round(this.maxAmountDiscount * 100)) return false;
            return true;
        },
        async requestManagerOverride() {
            if (!this.hasManagerPin) { this.showToast(window.TXT.manager_pin_not_configured, 'error'); return; }
            this.showManagerPinModal = true; this.managerPin = ''; this.managerPinError = '';
        },
        async submitManagerPin() {
            try {
                const res = await fetch('{{ route("pos.restaurant.verify-manager-pin") }}', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ pin: this.managerPin }),
                });
                const data = await res.json();
                if (data.success) {
                    this.managerOverrideActive = true; this.showManagerPinModal = false;
                    this.showToast(window.TXT.manager_override_granted, 'success');
                } else { this.managerPinError = data.message || 'Invalid PIN'; }
            } catch (e) { this.managerPinError = 'Connection error'; }
        },
        async loadCustomerHistory(customerId) {
            this.loadingCustomerHistory = true; this.customerHistory = null;
            try {
                const res = await fetch(`/pos/restaurant/api/customer-history/${customerId}`);
                if (res.ok) { this.customerHistory = await res.json(); this.showCustomerHistory = true; }
            } catch (e) {}
            this.loadingCustomerHistory = false;
        },
        reorderItems(order) {
            for (const item of order.items) {
                const existing = this.cart.find(c => c.item_id === item.item_id && c.item_type === item.item_type);
                if (existing) { existing.quantity += item.qty; } else {
                    this.cart.push({ cart_uid: 'c' + Date.now() + '_' + Math.random().toString(36).slice(2,9), item_id: item.item_id, item_type: item.item_type, item_name: item.name, quantity: item.qty, unit_price: item.price, special_notes: '', is_tax_exempt: item.is_tax_exempt || false, is_third_schedule: item.is_third_schedule || false, item_discount_type: 'percentage', item_discount_value: 0, showItemDiscount: false });
                }
            }
            this.showCustomerHistory = false; this.showToast(window.TXT.items_added_to_cart, 'success');
        },
        getCartCost() {
            let total = 0;
            for (const item of this.cart) {
                if (item.item_type === 'service') continue;
                if (item.item_type === 'deal') {
                    const parts = item.deal_snapshot || [];
                    if (!parts.length || parts.some(p => p.unit_cost == null)) return null;
                    total += parts.reduce((sum,p) => sum + Number(p.unit_cost) * Number(p.qty || 1),0) * item.quantity;
                    continue;
                }
                if (item.item_type !== 'product') return null;
                let cost;
                if (Object.prototype.hasOwnProperty.call(this.ingredientCosts, item.item_id)) cost = this.ingredientCosts[item.item_id];
                else { const product = (this.allProducts || []).find(p => Number(p.id) === Number(item.item_id)); cost = Number(product?.cost_price) > 0 ? Number(product.cost_price) : null; }
                if (cost == null) return null;
                total += Number(cost) * item.quantity;
            }
            return this.r2(total);
        },
        // ─── Caller ID popup (Task 1039) ───────────────────────────────────
        // Non-blocking: silent while payment / receipt / manager-PIN / table-
        // switch prompts are up — deferred rings surface right after (queue).
        callerOverlayEpoch: 0,
        callerOverlayStyle(width) {
            // Epoch makes window resize/fullscreen changes reactive.
            this.callerOverlayEpoch;
            const header = document.querySelector('[data-tn-topnav="pra"]');
            const height = window.innerHeight;
            const bottom = header ? header.getBoundingClientRect().bottom : 64;
            const top = Math.min(Math.max(8, bottom + 8), Math.max(8, height - 120));
            // Alpine merges object style properties; a string replaces cssText
            // and removes the display:none owned by x-show on hidden overlays.
            return { top: top + 'px', maxHeight: Math.max(100, height - top - 8) + 'px',
                maxWidth: 'calc(100vw - 32px)', overflowY: 'auto', width: width ? width + 'px' : 'auto' };
        },
        callerBlocked() {
            return this.showPayModal || this.showReceipt || this.showManagerPinModal
                || !!this.tableSwitchPrompt || this.submitting;
        },
        async pollCallerEvents() {
            // Self-scheduling chain: EVERY exit path must re-arm, otherwise one
            // stuck request silently ends caller polling for the whole shift.
            if (this._callerBusy) {
                // In-flight for over 20 s = dead request; release the lock so
                // the chain heals instead of going quiet forever.
                if (Date.now() - (this._callerBusyAt || 0) > 20000) { this._callerBusy = false; }
                else { this.scheduleCallerPoll(); return; }
            }
            this._callerBusy = true;
            this._callerBusyAt = Date.now();
            // Hard deadline: a request that never settles would leave NO timer
            // behind (the 20 s busy release only fires if something calls us
            // again), so the chain would die for the whole shift. Abort at 20 s.
            const _ac = (typeof AbortController !== 'undefined') ? new AbortController() : null;
            const _acKill = setTimeout(() => { try { if (_ac) _ac.abort(); } catch (e) {} }, 20000);
            try {
                const res = await fetch('/pos/api/caller-events?after=' + (this.callerLastId || 0), { headers: { 'Accept': 'application/json' }, signal: _ac ? _ac.signal : undefined });
                if (res.ok) {
                    const data = await res.json();
                    if (data && data.enabled) {
                        if (Array.isArray(data.events) && data.events.length) {
                            // LAN Mode: a ring this counter already popped from
                            // the shop's own PC comes back through the cloud
                            // once the line recovers — same call, one popup.
                            const fresh = data.events.filter(ev => !(ev.uuid && this._callerSeenKeys.indexOf(ev.uuid) !== -1));
                            fresh.forEach(ev => this.rememberCallerKey(ev.uuid));
                            this.callerQueue.push(...fresh);
                            // v2: unseen badge — new rings count until the log is opened.
                            fresh.forEach(ev => { if ((parseInt(ev.id, 10) || 0) > this.callerSeenId) this.callerUnseen++; });
                        }
                        // Task 1397: badge ki ginti HAR tick par server se —
                        // counter apne taur par jama-nafi nahi karta. Warna
                        // teen soortein ghalat ho jatin: doosray counter ne
                        // call back kar li, screen aadhi raat paar kar gai
                        // (ginti nai din se shuru honi chahiye), ya tab kuch
                        // der chupi rahi aur ring miss ho gai. Yeh usi response
                        // ka hissa hai jo pehle se aa raha hai — nayi request nahi.
                        this.applyCallerPending(data.pending);
                        const lid = parseInt(data.last_id, 10) || 0; // live-pdo-string-ints
                        if (lid > this.callerLastId) {
                            this.callerLastId = lid;
                            try { localStorage.setItem('tn_caller_last_id', String(lid)); } catch (e) {}
                        }
                        // Cadence follows the phone: online → 1.5 s ticks so the
                        // popup is near-instant, offline → back to 7 s.
                        this._callerFast = (data.online !== false);
                        // v2: one-time offline warning — feature ON but no paired
                        // phone has contacted the server recently.
                        if (data.online === false && !this._callerWarnedOffline) {
                            this._callerWarnedOffline = true;
                            this.showToast(window.TXT.caller_phone_offline_warn, 'error');
                        }
                    } else if (data && data.enabled === false) {
                        // Task 1397: feature beech shift mein band ya plan lock
                        // ho jaye to badge bhi ghayab — purani ginti chipki na reh jaye.
                        this.callerPending = 0;
                        this._callerFast = false;
                    }
                } else {
                    // Cloud answered, but not with a usable payload.
                    await this.pollCallerLan();
                }
            } catch (e) {
                // Cloud unreachable = exactly the case LAN Mode exists for.
                await this.pollCallerLan();
            } finally {
                // Single owner of the re-arm: runs on success, error AND abort.
                clearTimeout(_acKill);
                this._callerBusy = false;
                this.scheduleCallerPoll();
            }
            this.maybeShowCallerPopup();
        },
        // LAN Mode: ask the shop's OWN PC for rings the phone could not get to
        // the cloud. Loopback counts as a secure origin, so the https sale
        // screen is allowed to call it, and the agent answers this PC only.
        // Runs ONLY after the cloud poll failed — a healthy shop never pays for it.
        async pollCallerLan() {
            if (!this.callerIdOn) { return false; }
            if (Date.now() < (this._callerLanNextTry || 0)) { return false; }
            for (const port of this.callerLanPorts()) {
                const data = await this.callerLanFetch(port);
                if (!data) { continue; }
                // Found the agent — remember where, so the next offline spell
                // costs exactly one request.
                try { localStorage.setItem('tn_lan_port', String(port)); } catch (e) {}
                this._callerLanFails = 0;
                this._callerLanNextTry = 0;
                (Array.isArray(data.events) ? data.events : []).forEach(ev => {
                    const key = ev.uuid || ('lan-' + ev.id);
                    if (this._callerSeenKeys.indexOf(key) !== -1) { return; }
                    this.rememberCallerKey(key);
                    // Own id space ('L…') so a local ring can never be confused
                    // with a cloud one by the cursor or the beep guard.
                    this.callerQueue.push({
                        id: 'L' + ev.id,
                        uuid: key,
                        phone: ev.number || '',
                        name: ev.name || null,
                        source: ev.source === 'whatsapp' ? 'whatsapp' : 'sim',
                        at: this.callerLocalTime(ev.at),
                        match: null,   // customer history lives in the cloud
                        local: true,
                    });
                    this.callerUnseen++;
                });
                const lid = parseInt(data.last_id, 10) || 0;
                if (lid > this._callerLanLastId) { this._callerLanLastId = lid; }
                // Rings ARE arriving, just locally — keep the fast cadence so
                // the popup still feels instant while the line is down.
                this._callerFast = true;
                return true;
            }
            // No agent on this PC (the normal case) — back off, or an offline
            // counter knocks on 127.0.0.1 every single tick.
            this._callerLanFails = (this._callerLanFails || 0) + 1;
            if (this._callerLanFails >= 3) {
                this._callerLanNextTry = Date.now() + 60000;
                this._callerLanFails = 0;
            }
            return false;
        },
        // Where the agent might be listening. Its own default first, then the
        // neighbours it offers when 8531 is already taken on that PC.
        callerLanPorts() {
            let saved = 0;
            try { saved = parseInt(localStorage.getItem('tn_lan_port') || '0', 10) || 0; } catch (e) {}
            const list = [saved, 8531, 8532, 8533].filter(p => p > 0 && p < 65536);
            return list.filter((p, i) => list.indexOf(p) === i);
        },
        async callerLanFetch(port) {
            const ac = (typeof AbortController !== 'undefined') ? new AbortController() : null;
            const kill = setTimeout(() => { try { if (ac) ac.abort(); } catch (e) {} }, 1200);
            try {
                const res = await fetch('http://127.0.0.1:' + port + '/lan/caller/events?after=' + (this._callerLanLastId || 0),
                    { headers: { 'Accept': 'application/json' }, signal: ac ? ac.signal : undefined });
                if (!res.ok) { return null; }
                return await res.json();
            } catch (e) {
                return null;
            } finally {
                clearTimeout(kill);
            }
        },
        rememberCallerKey(key) {
            if (!key) { return; }
            this._callerSeenKeys.push(key);
            if (this._callerSeenKeys.length > 60) { this._callerSeenKeys.splice(0, 30); }
        },
        callerLocalTime(iso) {
            try {
                const d = new Date(iso);
                if (isNaN(d.getTime())) { return ''; }
                return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            } catch (e) { return ''; }
        },
        // Arms the next caller poll: 1.5 s while a paired phone is online, 7 s
        // otherwise. clearTimeout first — a manual call must never leave two
        // chains ticking. A hidden tab skips the fetch but keeps the chain alive.
        scheduleCallerPoll() {
            clearTimeout(this._callerPollTimer);
            this._callerPollTimer = setTimeout(() => {
                if (document.hidden) { this.scheduleCallerPoll(); return; }
                this.pollCallerEvents();
            }, this._callerFast ? 1500 : 7000);
        },
        // Ek number = ek popup, CALLER_MUTE_MS tak.
        //
        // Server ab ek ring ki copies jorh deta hai, magar counter ki taraf bhi
        // ek pehra chahiye: cashier popup band kare aur wohi number thori der
        // baad phir khul jaye to yeh "band hi nahi hota" mehsoos hota hai
        // (24 Aug 2026, ZFC ki shikayat — do dafa cancel kiya, teesri dafa phir
        // aa gaya). Ring phir bhi ginti (bell) aur "Haaliya calls" list mein
        // jati hai — sirf popup dobara nahi kholta.
        //
        // 25 Aug 2026 — khamoshi ki HADD (ZFC: "SIM wali call ab dikhti hi
        // nahi, WhatsApp theek hai"). Sarakti khamoshi bay-hadd thi: SIM ki ek
        // call ke DO detector hain (telephony foran, dialer notification 30-60s
        // baad — server ke 20s merge window se bahar) aur Android notification
        // ko baar baar repost karta hai. Har dabai gai copy khamoshi ko 5 minute
        // aage dhakel deti thi, is liye jo number bar bar bajta hai (rider,
        // regular grahak — pizza shop par yehi hota hai) uska popup poori shift
        // dobara khulta hi nahi tha. WhatsApp ek call = ek row deta hai, is liye
        // wo saaf bach gaya — bilkul wohi farq jo shop ne bataya.
        //
        // Ab: sarakne ka window chhota (SLIDE), aur pehle popup se ginti hui ek
        // sakht hadd (CAP) jise koi copy paar nahi kar sakti. Repost toofan
        // khamosh rehta hai, magar asli dobara call CAP ke baad zaroor dikhti
        // hai — ring kabhi poori tarah gumti nahi.
        //
        // 25 Aug 2026 (dobara, shop ke test ke baad) — do cheezen theek ki gain:
        //
        // 1) KEY mein ab SOURCE bhi shamil hai. Pehle key sirf number thi, is
        //    liye SIM call ki khamoshi USI number ki WhatsApp call ko bhi kha
        //    jati thi — shop ne yehi pakra ("WhatsApp bhi nahi dikhti"). SIM aur
        //    WhatsApp do alag lanes hain: ek ki khamoshi doosri par lagni hi
        //    nahi chahiye.
        //
        // 2) CAP 10 minute se 4 minute. Pizza shop par grahak 2-3 minute baad
        //    hi dobara call karta hai (ek cheez aur add karni hai) — 10 minute
        //    ki hadd us asli call ko kha rahi thi. SLIDE 90s rakha hai kyunki
        //    SIM ke doosre detector (dialer notification) ko aane mein 30-60s
        //    lagte hain; usay zaroor dabana hai. Nateeja: repost toofan dabta
        //    hai, magar asli dobara call zyada se zyada 4 minute mein dikh jati
        //    hai. Ek extra popup miss hui call se behtar hai.
        callerMuteKey(ev) {
            const k = ev && (ev.phone || ev.name);
            if (!k) { return ''; }
            // SIM aur WhatsApp alag lanes — ek ki khamoshi doosri par na lage.
            const src = (ev && ev.source === 'whatsapp') ? 'wa' : 'sim';
            return src + '|' + String(k);
        },
        callerMuted(ev) {
            const k = this.callerMuteKey(ev);
            if (!k) { return false; }
            return Date.now() < ((this._callerMuted || {})[k] || 0);
        },
        // firstPopup = yeh ring counter par DIKHAI gai hai (nai khamoshi shuru).
        // Warna yeh sirf dabai gai copy hai — window sarkao, magar CAP ke andar.
        muteCaller(ev, firstPopup) {
            const k = this.callerMuteKey(ev);
            if (!k) { return; }
            if (!this._callerMuted) { this._callerMuted = {}; }
            if (!this._callerMutedFrom) { this._callerMutedFrom = {}; }
            const t = Date.now();
            // Naya popup = khamoshi ka nishan yahin se. Copy ke liye purana
            // nishan hi chalta hai (na mile to abhi se — cap phir bhi lagta hai).
            if (firstPopup || !this._callerMutedFrom[k]) { this._callerMutedFrom[k] = t; }
            const cap = this._callerMutedFrom[k] + 240000;      // 4 min: sakht hadd
            this._callerMuted[k] = Math.min(t + 90000, cap);    // 90s: sarakta window
            // Purani entries saaf — warna poori shift ka object banta jata hai.
            Object.keys(this._callerMuted).forEach(x => {
                if (this._callerMuted[x] < t) {
                    delete this._callerMuted[x];
                    delete this._callerMutedFrom[x];
                }
            });
        },
        maybeShowCallerPopup() {
            if (this.callerPopup || this.callerBlocked()) { return; }
            // Muted callers queue se nikaal do (unhen dikhana nahi hai), pehla
            // baqi bacha event dikhao.
            let next = null;
            while (this.callerQueue.length) {
                const cand = this.callerQueue.shift();
                // Khamoshi sarakti hai: har dabai gai copy usay aur aage
                // dhakel deti hai, warna 12 minute ke repost toofan mein har
                // 5 minute baad ek naya popup nikalta rehta.
                if (this.callerMuted(cand)) { this.muteCaller(cand); continue; }
                next = cand; break;
            }
            if (!next) { return; }
            this.callerPopup = next;
            this.muteCaller(next, true);
            // v2: soft beep, ONCE per event id (KDS-beep guard pattern —
            // re-polls / requeues must never re-fire the same ring's beep).
            const bid = this.callerPopup && this.callerPopup.id;
            if (bid && !this._callerBeeped.includes(bid)) {
                this._callerBeeped.push(bid);
                if (this._callerBeeped.length > 50) this._callerBeeped.splice(0, 25);
                this.playCallerBeep();
            }
            clearTimeout(this._callerHideTimer);
            this._callerHideTimer = setTimeout(() => { this.callerPopup = null; this.maybeShowCallerPopup(); }, 45000);
        },
        // Single soft high tone (~0.25s) — gentler than the two-tone order chime.
        playCallerBeep() {
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return;
                if (!this._chimeCtx) this._chimeCtx = new Ctx();
                const ctx = this._chimeCtx;
                if (ctx.state === 'suspended') ctx.resume().catch(() => {});
                const t0 = ctx.currentTime;
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine'; osc.frequency.value = 1046.5;
                gain.gain.setValueAtTime(0.0001, t0);
                gain.gain.exponentialRampToValueAtTime(0.18, t0 + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.25);
                osc.connect(gain); gain.connect(ctx.destination);
                osc.start(t0); osc.stop(t0 + 0.27);
            } catch (e) { /* silent — sound is best-effort */ }
        },
        dismissCallerPopup() {
            clearTimeout(this._callerHideTimer);
            this.callerPopup = null;
            this.maybeShowCallerPopup();
        },
        callerStartBill() {
            const ev = this.callerPopup;
            if (!ev) { return; }
            this.callerBillFrom(ev);
            this.dismissCallerPopup();
        },
        // v2 (Task 1101): shared by the popup AND the recent-calls panel rows.
        callerBillFrom(ev) {
            const phone = this.callerNumberOf(ev);
            if (!phone) return false;
            const active = this.selectedCustomer;
            const match = window.TNPosPhone.verifiedCallerMatch(ev);
            const key = window.TNPosPhone.canonical(phone);
            const sameNumber = active && key && window.TNPosPhone.canonical(active.phone) === key;
            if (sameNumber && (active.id || !match?.customer_id)) return true;
            if (active && !sameNumber && !confirm(window.TXT.replace_order_customer)) return false;
            const name = match?.name || ev?.name || '';
            if (match?.customer_id) {
                this.selectCustomerWithStats({ id: match.customer_id, name, phone, address: match.address || '' });
            } else {
                this.selectedCustomer = { id: null, name: name || phone, phone };
                this.customerStats = null;
                this.customerPhoneQuery = name ? name + ' · ' + phone : phone;
                this.customerPhoneResults = [];
                this.customerPhoneDropdown = false;
                this.customerAddresses = [];
                this.selectedDeliveryAddress = '';
                this.showToast(window.TXT.customer_prefix + (name || phone), 'success');
                const selected = this.selectedCustomer;
                if (!ev.match) {
                    void window.TNPosPhone.lookupCaller('/pos/restaurant/api/customer-lookup', phone).then(data => {
                        if (data && this.selectedCustomer === selected) {
                            this.selectCustomerWithStats({ ...data.customer, phone }, data.stats ?? null);
                        }
                    });
                }
                if (this.hasDeliveryPortion()) this.loadCustomerAddresses();
            }
            return true;
        },
        callerNumberOf(ev) {
            return String(ev?.phone || '').trim();
        },
        callerVerifiedMatch(ev) {
            return window.TNPosPhone.verifiedCallerMatch(ev);
        },
        /**
         * Counter ke paired phone ko tap-to-dial request bhejta hai. Auto-dial
         * kabhi nahi — phone par ek tap hamesha lagta hai (out of scope by design).
         *
         * opts.attach     → wohi customer bill par attach (Bill button jaisa)
         * opts.closePopup → incoming-call popup band kar do
         *
         * Koi phone na mile (ya app purani ho) to dead end nahi: number bara
         * kar ke copy button ke saath dikha dete hain.
         */
        callerDialBack(ev, opts) {
            const o = opts || {};
            const phone = this.callerNumberOf(ev);
            if (!phone) { this.showToast(window.TXT.caller_dial_no_number, 'error'); return; }
            if (this.callerDialBusy) { return; }
            this.callerDialBusy = true;

            const evId = parseInt((ev && ev.id) || 0, 10) || 0;
            const name = this.callerVerifiedMatch(ev)?.name || ev?.name || '';
            // Attach pehle: server jawab ka intezar kiye baghair order likhna
            // shuru ho sake (Bill button jaisa foran).
            if (o.attach) { this.callerBillFrom(ev); }
            if (o.closePopup) { this.dismissCallerPopup(); }

            fetch('{{ route('pos.api.caller-dial', [], false) }}', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({ phone: phone, event_id: evId || null, name: name })
            })
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.ok) { this.showToast(window.TXT.caller_dial_failed, 'error'); return; }
                    // "Call back kiya" ka nishan foran list par (server ne bhi stamp kiya).
                    if (evId) {
                        const row = this.callerLog.find(c => (parseInt(c.id, 10) || 0) === evId);
                        if (row) { row.called_back = true; row.called_back_at = data.called_back_at || ''; }
                    }
                    // Task 1397: bell ka badge usi jawab se — reload ka intezar nahi.
                    this.applyCallerPending(data.pending);
                    if (data.sent) {
                        this.callerDialFallback = null;
                        this.showToast(window.TXT.caller_dial_sent, 'success');
                    } else {
                        // Log panel band: fallback card usi jagah (top-right) khulta hai.
                        this.showCallerLog = false;
                        this.callerDialFallback = {
                            phone: data.phone || phone,
                            dial: data.dial || phone,
                            name: name,
                            // Sirf wohi reasons jin ke liye text mojood hai —
                            // warna card khali wajah ke saath khul jata.
                            reason: ['old_app', 'notif_off'].includes(data.reason) ? data.reason : 'no_device'
                        };
                    }
                })
                .catch(() => { this.showToast(window.TXT.caller_dial_failed, 'error'); })
                .finally(() => { this.callerDialBusy = false; });
        },
        // Fallback card ka copy button — clipboard API https/localhost ke bahar
        // nahi chalti, is liye purana execCommand rasta bhi rakha hai.
        copyCallerNumber() {
            const num = this.callerDialFallback ? (this.callerDialFallback.dial || this.callerDialFallback.phone || '') : '';
            if (!num) { return; }
            const done = () => this.showToast(window.TXT.caller_dial_copied, 'success');
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(num).then(done).catch(() => this.copyCallerNumberLegacy(num, done));
                    return;
                }
            } catch (e) { /* fall through */ }
            this.copyCallerNumberLegacy(num, done);
        },
        copyCallerNumberLegacy(num, done) {
            try {
                const ta = document.createElement('textarea');
                ta.value = num;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            } catch (e) { this.showToast(window.TXT.caller_dial_failed, 'error'); }
        },
        // v2: unknown caller → open the existing quick-add customer panel with
        // the phone (and WhatsApp display name) prefilled so the address gets
        // saved right there.
        saveAttachedCallerCustomer() {
            const customer = this.selectedCustomer;
            if (!customer || customer.id || !customer.phone) return;
            // The existing inline name form lives in the menu pane on phones.
            this.mobileView = 'menu';
            this.callerSaveCustomer({
                phone: customer.phone,
                name: customer.name === customer.phone ? '' : (customer.name || ''),
            });
        },
        callerSaveCustomer(ev) {
            if (!ev || !ev.phone) { return; }
            const digits = String(ev.phone).replace(/[^0-9+]/g, '');
            this.newCustomerPhone = digits;
            this.newCustomerName = ev.name || '';
            this.newCustomerAddress = '';
            this.showNewCustomerInline = true;
            this.customerPhoneDropdown = true;
            this.dismissCallerPopup();
            this.$nextTick(() => { const el = this.$refs.newCustomerNameInput; if (el) el.focus(); });
        },
        // v2: repeat last order — fetch the caller's last bill lines, re-add at
        // CURRENT prices via addToCart (baked catalog lookup). Deleted/inactive
        // products (and deal/manual lines the server marks skipped) are skipped
        // with a toast. Quantities stay editable in the cart as usual.
        callerRepeatOrder(ev) {
            const m = this.callerVerifiedMatch(ev);
            if (!m || !m.customer_id) { return; }
            const active = this.selectedCustomer;
            const cart = this.cart;
            fetch('{{ route('pos.api.caller-last-order', [], false) }}?customer_id=' + m.customer_id, { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.ok) { this.showToast(window.TXT.caller_repeat_none, 'error'); return; }
                    if (this.selectedCustomer !== active || this.cart !== cart || !this.callerBillFrom(ev)) return;
                    const skipped = Array.isArray(data.skipped) ? [...data.skipped] : [];
                    let added = 0;
                    (data.items || []).forEach(li => {
                        const pool = li.item_type === 'service' ? this.allServices : this.allProducts;
                        const it = pool.find(p => p.id === (parseInt(li.item_id, 10) || 0) && parseFloat(p.price) > 0);
                        if (!it) { skipped.push(li.name); return; }
                        if (this.isInventoryEnabled() && it.stockStatus === 'out' && this.blockOutOfStock) { skipped.push(li.name); return; }
                        // MERGE, never overwrite: the cashier may already have this
                        // item in the ACTIVE cart (qty 5 + repeat qty 2 = 7, not 2).
                        // addToCart() increments an existing row by 1; correct that
                        // +1 to the historical line qty by ADDING (qty - 1) more.
                        const qty = Math.max(1, parseFloat(li.quantity) || 1);
                        this.addToCart(it);
                        const row = this.cart.find(c => c.item_id === it.id && c.item_type === it.type);
                        if (row) { row.quantity = row.quantity + qty - 1; }
                        added++;
                    });
                    if (added === 0 && skipped.length === 0) { this.showToast(window.TXT.caller_repeat_none, 'info'); }
                    else if (skipped.length) { this.showToast(window.TXT.caller_repeat_skipped + skipped.join(', '), 'info'); }
                    else { this.showToast(window.TXT.caller_repeat_done, 'success'); }
                    this.dismissCallerPopup();
                    this.showCallerLog = false;
                })
                .catch(() => this.showToast(window.TXT.network_error, 'error'));
        },
        // v2: recent-calls panel — opening it clears the unseen badge (cursor).
        openCallerLog() {
            this.showCallerLog = true;
            this.loadCallerLog();
        },
        loadCallerLog() {
            this.callerLogLoading = true;
            this.callerLog = [];
            fetch('{{ route('pos.api.caller-recent', [], false) }}', { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    this.callerLog = (data && Array.isArray(data.calls)) ? data.calls : [];
                    const maxId = this.callerLog.reduce((mx, c) => Math.max(mx, parseInt(c.id, 10) || 0), this.callerSeenId);
                    this.callerSeenId = Math.max(maxId, this.callerLastId);
                    this.callerUnseen = 0;
                    // Task 1397: list dekh lene se baqi ka number KAM nahi hota —
                    // sirf call back ya clear se girta hai. Wahi server ki ginti.
                    this.applyCallerPending(data && data.pending);
                    try { localStorage.setItem('tn_caller_seen_id', String(this.callerSeenId)); } catch (e) {}
                })
                .catch(() => {})
                .finally(() => { this.callerLogLoading = false; });
        },
        // ── Task 1380: handled call ko list se hatana ─────────────────────────
        // Row foran ghayab (optimistic) + server par cleared_at stamp, taake
        // refresh par aur usi shop ke doosre counter par bhi na dikhe. Rings ka
        // poll/cursor waise ka waisa — nai call pehle ki tarah popup + list mein.
        clearCallerEvent(ev) {
            const id = ev && (parseInt(ev.id, 10) || 0);
            if (!id) { return; }
            const wasPending = !(ev && ev.called_back);
            this.callerLog = this.callerLog.filter(c => (parseInt(c.id, 10) || 0) !== id);
            // Wohi ring agar abhi popup/queue mein hai to wahan se bhi jaye.
            this.callerQueue = this.callerQueue.filter(c => (parseInt(c.id, 10) || 0) !== id);
            if (this.callerPopup && (parseInt(this.callerPopup.id, 10) || 0) === id) { this.dismissCallerPopup(); }
            this.callerUnseen = this.callerLog.filter(c => (parseInt(c.id, 10) || 0) > this.callerSeenId).length;
            // Task 1397: badge foran girta hai (row list se bhi foran ghayab hoti
            // hai); server ka asli number jawab aate hi is par set ho jata hai —
            // kal ki row hatai gai ho to wahin theek ho jayega.
            if (wasPending) { this.callerPending = Math.max(0, this.callerPending - 1); }
            this.postCallerClear({ id: id });
        },
        clearAllCallerEvents() {
            if (this.callerLog.length === 0) { return; }
            if (!confirm(window.TXT.caller_clear_all_q)) { return; }
            this.callerLog = [];
            this.callerQueue = [];
            if (this.callerPopup) { this.dismissCallerPopup(); }
            this.callerUnseen = 0;
            // "Sab hatayen" shop ki HAR un-cleared ring hata deta hai — baqi sifar.
            this.callerPending = 0;
            this.postCallerClear({ all: true }, true);
        },
        // Server hi sach hai: clear fail ho to list dobara load kar ke asli
        // haalat dikhao (warna cashier ko lagta hai call hat gayi).
        postCallerClear(body, toastOnSuccess) {
            fetch('{{ route('pos.api.caller-clear', [], false) }}', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify(body),
            })
                .then(r => r.json())
                .then(data => {
                    if (data && data.ok) {
                        // Task 1397: server ki asli ginti — optimistic number theek.
                        this.applyCallerPending(data.pending);
                        if (toastOnSuccess) { this.showToast(window.TXT.caller_cleared, 'success'); }
                        return;
                    }
                    this.showToast(window.TXT.caller_clear_failed, 'error');
                    this.loadCallerLog();
                })
                .catch(() => {
                    this.showToast(window.TXT.caller_clear_failed, 'error');
                    this.loadCallerLog();
                });
        },
        // Task 1397: server hi baqi-calls ka sach hai. Poora number sirf tab
        // set hota hai jab jawab mein aaya ho — purana server/jawab (pending
        // ghayab) badge ko chupke se sifar na kar de.
        applyCallerPending(value) {
            const n = parseInt(value, 10);   // live-pdo-string-ints
            if (!isNaN(n) && n >= 0) { this.callerPending = n; }
        },
        // v2: boot-time unseen count (badge survives reloads without waiting
        // for fresh rings) — one cheap fetch, then the poll increments.
        // Task 1397: wohi ek fetch baqi-calls ka badge bhi bhar deta hai.
        refreshCallerUnseen() {
            fetch('{{ route('pos.api.caller-recent', [], false) }}', { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    if (!data) return;
                    this.applyCallerPending(data.pending);
                    if (!Array.isArray(data.calls)) return;
                    this.callerUnseen = data.calls.filter(c => (parseInt(c.id, 10) || 0) > this.callerSeenId).length;
                })
                .catch(() => {});
        },
        showToast(msg, type) { this.toast = { show: true, message: msg, type }; setTimeout(() => this.toast.show = false, 2500); },
        triggerConfetti() {
            const container = document.getElementById('confettiContainer');
            if (!container) return;
            const colors = ['#22c55e', '#7c3aed', '#f59e0b', '#3b82f6', '#ef4444', '#ec4899', '#14b8a6'];
            for (let i = 0; i < 30; i++) {
                const piece = document.createElement('div');
                piece.className = 'confetti-piece';
                piece.style.backgroundColor = colors[Math.floor(Math.random() * colors.length)];
                piece.style.left = Math.random() * 100 + '%';
                piece.style.top = '-10px';
                piece.style.animationDelay = Math.random() * 0.5 + 's';
                piece.style.animationDuration = (1 + Math.random() * 1) + 's';
                if (Math.random() > 0.5) { piece.style.borderRadius = '50%'; piece.style.width = '6px'; piece.style.height = '6px'; }
                container.appendChild(piece);
                setTimeout(() => piece.remove(), 2000);
            }
        },
    };
}
</script>

@if($showDeliveriesBoardBtn)
{{-- ── Delivery Board modal (Task 431, 10 Aug 2026) ─────────────────────────
     Full /pos/deliveries board in a LAZY iframe overlay — iframe src is set on
     first open only (zero sale-screen boot cost; pos-boot-splash-perf.md).
     Vanilla JS + inline styles on purpose: outside the restaurantPos() Alpine
     state, and no arbitrary Tailwind classes (vite-arbitrary-classes.md).
     The board page detects window.self !== window.top and hides its own top
     nav + back button (see pos/deliveries.blade.php) — so tab/filter/POST
     navigation INSIDE the iframe keeps the embedded look. All gating stays
     server-side on the route (PosAuth + plan/feature gates + stream scope). --}}
<div id="tn-delivery-board" style="display:none; position:fixed; inset:0; z-index:150;">
    <div onclick="tnCloseDeliveryBoard()" style="position:absolute; inset:0; background:rgba(15,23,42,.55); backdrop-filter:blur(4px);"></div>
    <div style="position:absolute; inset:16px; display:flex; flex-direction:column; background:#f9fafb; border-radius:16px; overflow:hidden; box-shadow:0 24px 64px rgba(0,0,0,.35);" class="dark:bg-gray-900">
        <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; padding:10px 16px; background:#064e3b; color:#fff; flex-shrink:0;">
            <div style="display:flex; align-items:center; gap:8px; min-width:0;">
                <svg style="width:18px;height:18px;flex-shrink:0;" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/></svg>
                <span style="font-weight:800; font-size:14px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">{{ __('pos.deliveries_board') }}</span>
            </div>
            <button type="button" onclick="tnDeliveryNewSale()" data-b03-delivery-new-sale style="padding:8px 12px;border-radius:8px;border:1px solid #fff;color:#fff;background:transparent;font-weight:bold;">{{ __('pos.new_sale') }}</button>
            <button type="button" onclick="tnCloseDeliveryBoard()" style="display:flex; align-items:center; gap:6px; padding:6px 14px; border-radius:10px; background:rgba(255,255,255,.14); color:#fff; font-weight:800; font-size:12px; border:1px solid rgba(255,255,255,.25); cursor:pointer;">
                {{ __('pos.close') }}
                <svg style="width:14px;height:14px;" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="tn-delivery-board-error" hidden role="alert" style="padding:12px;background:#fff7ed;color:#7c2d12;">
            {{ __('pos.delivery_board_load_failed') }}
            <button type="button" onclick="tnRetryDeliveryBoard()" style="padding:8px;text-decoration:underline;font-weight:bold;">{{ __('pos.delivery_board_retry') }}</button>
        </div>
        <iframe id="tn-delivery-board-frame" title="{{ __('pos.deliveries_board') }}" style="flex:1 1 0%; width:100%; border:0; background:#f9fafb;"></iframe>
    </div>
</div>
<script>
function tnDeliverySaleState() {
    var root = document.querySelector('[data-tn-sale-root]');
    return root && window.Alpine ? window.Alpine.$data(root) : null;
}
function tnDeliveryBoardError(failed) {
    var hint = document.getElementById('tn-delivery-board-error');
    if (hint) hint.hidden = !failed;
}
function tnOpenDeliveryBoard() {
    var wrap = document.getElementById('tn-delivery-board');
    var frame = document.getElementById('tn-delivery-board-frame');
    if (!wrap || !frame) return;
    // Escape sale zoom/scroll containment and the 140-layer top navigation.
    if (wrap.parentElement !== document.body) document.body.appendChild(wrap);
    wrap.style.display = 'block';
    tnDeliveryBoardError(false);
    if (!frame.getAttribute('src')) {
        clearTimeout(window._tnDeliveryBoardTimer);
        window._tnDeliveryBoardTimer = setTimeout(function () { tnDeliveryBoardError(true); }, 15000);
        frame.setAttribute('src', '{{ route('pos.deliveries', [], false) }}');
    }
}
function tnCloseDeliveryBoard() {
    var wrap = document.getElementById('tn-delivery-board');
    if (wrap) wrap.style.display = 'none';
    clearTimeout(window._tnDeliveryBoardTimer);
    var frame = document.getElementById('tn-delivery-board-frame');
    if (frame) frame.removeAttribute('src');
    var state = tnDeliverySaleState();
    if (state) state.$nextTick(function () { state.$refs.searchInput?.focus(); });
}
function tnDeliveryNewSale() {
    var state = tnDeliverySaleState();
    if (state && state.newSale() === true) tnCloseDeliveryBoard();
}
function tnRetryDeliveryBoard() {
    var frame = document.getElementById('tn-delivery-board-frame');
    if (frame) frame.removeAttribute('src');
    tnOpenDeliveryBoard();
}
(function () {
    var frame = document.getElementById('tn-delivery-board-frame');
    if (!frame) return;
    function refreshDeliveryList(event) {
        if (event && (!frame.getAttribute('src') || event.currentTarget !== frame.contentDocument)) return;
        tnDeliverySaleState()?.loadLocalBills();
    }
    frame.addEventListener('error', function () { clearTimeout(window._tnDeliveryBoardTimer); tnDeliveryBoardError(true); });
    frame.addEventListener('load', function () {
        if (!frame.getAttribute('src')) return;
        clearTimeout(window._tnDeliveryBoardTimer);
        try {
            var doc = frame.contentDocument;
            if (!doc || !doc.querySelector('[data-tn-delivery-page]')) { tnDeliveryBoardError(true); return; }
            tnDeliveryBoardError(false);
            if (doc.querySelector('[data-tn-delivery-updated]')) refreshDeliveryList();
            doc.addEventListener('tn-delivery-updated', refreshDeliveryList);
            doc.addEventListener('click', function (event) {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                var link = event.target.closest ? event.target.closest('a[href]') : null;
                if (!link || link.hasAttribute('download') || link.target) return;
                var next = new URL(link.href, window.location.origin);
                var sale = new URL('{{ route('pos.invoice.create') }}', window.location.origin);
                if (next.origin === sale.origin && next.pathname.replace(/\/$/,'') === sale.pathname.replace(/\/$/,'') && !next.search && !next.hash) {
                    event.preventDefault(); event.stopImmediatePropagation(); tnDeliveryNewSale();
                }
            }, true);
        } catch (_) { tnDeliveryBoardError(true); }
    });
})();
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        var wrap = document.getElementById('tn-delivery-board');
        if (wrap && wrap.style.display !== 'none') { tnCloseDeliveryBoard(); e.stopPropagation(); }
    }
}, true);
</script>
@endif
{{-- Unclosed prior day: the shop lands straight here every morning, so the
     warning has to live on the sale screen too (owner request, 23 Aug 2026). --}}
@include('pos.partials.day-close-pending-popup')

</x-pos-layout>
