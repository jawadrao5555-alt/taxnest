<x-pos-layout>
{{-- Deliveries board (Jul 2026) — open to admins, managers AND cashiers
     (the cashier is who receives the rider's cash). Rider CRUD lives on
     /pos/riders (admin-only). --}}
{{-- Embedded mode (Task 431, 10 Aug 2026): the sale screen opens this board in
     a modal IFRAME. Frame detection (window.self !== window.top) — not a query
     param — so tab links / date filter / POST-redirects inside the iframe keep
     the embedded look with zero param plumbing. Hides the app top-nav and the
     history-back button (back inside a frame would strand the modal). --}}
<script src="/js/pos-phone-identity.js?v=20261031-b03"></script>
<script>if (window.self !== window.top) { document.documentElement.classList.add('tn-embedded'); }</script>
<style>
    .tn-embedded .topnav-bar { display: none !important; }
    .tn-embedded .tn-embed-hide { display: none !important; }
    /* Dashboard ke "Rider settlement pending" alert se aane wala rider card
       do sekind ke liye numaya ho jata hai, warna char cards ke darmiyan
       cashier ko dhoondna parta hai. (25 Aug 2026) */
    .tn-rider-card:target {
        border-color: #9333ea !important;
        box-shadow: 0 0 0 3px rgba(147, 51, 234, .35);
        animation: tnRiderFlash 2s ease-out 1;
    }
    @keyframes tnRiderFlash {
        0%, 60% { background-color: rgba(147, 51, 234, .10); }
        100%    { background-color: transparent; }
    }
</style>
@if(!empty($custLocReady))
{{-- Task 1105: customer pin mini-map (self-hosted Leaflet — same vendor copy
     as the rider tracking page; no external CDN from PK). --}}
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1">
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1"></script>
@endif
<script src="{{ asset('js/rider-settlement-selection.js') }}?v=2"></script>
<div data-tn-delivery-page class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6"
     x-data="{ settleSelectionVersion: 0, settleSelection(form) { this.settleSelectionVersion; return window.TnRiderSettlement.selection(form); }, selectSettlementBills(form, checked) { window.TnRiderSettlement.selectAll(form, checked); this.recalcSettle(form); }, confirmSettlement(form) { return window.TnRiderSettlement.confirmSelection(form, this.settleAmount, this.settleTotal, this.settlePrepaidPending(), message => window.confirm(message), {{ Js::from(__('pos.settle_selection_confirm')) }}); }, settleRider: null, settleTotal: 0, settleAmount: '', settlePrepaid: {}, settlePrepaidBusy: {}, retBill: null, retBulk: null, retCount: 0, recalcSettle(form) {
         let t = 0;
         form.querySelectorAll('input[name=\'bill_ids[]\']:checked').forEach(cb => t += parseFloat(cb.dataset.amount || 0));
         this.settleSelectionVersion++;
         this.settleTotal = t;
         this.settleAmount = t > 0 ? t : '';
      }, settlePrepaidPending() {
          return Object.values(this.settlePrepaidBusy).some(Boolean);
      }, async toggleSettlePrepaid(event, form, billId) {
          const wanted = !!event.target.checked;
          if (this.settlePrepaidBusy[billId]) return;
          this.settlePrepaidBusy[billId] = true;
          try {
              const res = await fetch(wanted ? event.target.dataset.markUrl : event.target.dataset.unmarkUrl, {
                  method: 'POST',
                  headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }} },
              });
              const data = await res.json().catch(() => null);
              if (!res.ok || !data || !data.success) {
                  throw new Error((data && data.message) || {{ Js::from(__('pos.settle_already_paid_failed')) }});
              }
              this.settlePrepaid[billId] = wanted;
              const cashBox = form.querySelector('[data-settle-bill=\'' + billId + '\']');
              if (cashBox) cashBox.checked = !wanted;
              this.recalcSettle(form);
              document.dispatchEvent(new Event('tn-delivery-updated'));
          } catch (e) {
              event.target.checked = !wanted;
              window.alert(e.message || {{ Js::from(__('pos.settle_already_paid_failed')) }});
          } finally {
              this.settlePrepaidBusy[billId] = false;
          }
      } }">

    {{-- Return / credit-note prompt (Task 570): a PRA-reported bill just came
         back with the rider — nudge the admin/manager straight into the
         return-bill form so tax/stock/cash reconcile (khata drop alone is not
         a credit note). Flash-driven, shows once after the status change. --}}
    @if(session('return_prompt_url'))
    <div class="mb-4 bg-rose-50 dark:bg-rose-900/20 border border-rose-200 dark:border-rose-700 rounded-xl p-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="text-sm text-rose-800 dark:text-rose-300">
                <span class="font-bold">{{ __('pos.return_prompt_title', ['invoice' => session('return_prompt_invoice')]) }}</span>
                <span class="block text-xs mt-0.5">{{ __('pos.return_prompt_body') }}</span>
                @if((float) session('return_prompt_partial', 0) > 0)
                <span class="block text-xs mt-0.5 font-semibold text-amber-700 dark:text-amber-400">{{ __('pos.return_rider_partial_notice', ['amount' => number_format((float) session('return_prompt_partial'))]) }}</span>
                @endif
            </div>
            <a href="{{ session('return_prompt_url') }}" class="shrink-0 inline-flex items-center gap-2 px-4 py-2 bg-rose-600 text-white text-sm font-semibold rounded-lg hover:bg-rose-700 transition">
                {{ __('pos.return_create_bill_btn') }}
            </a>
        </div>
    </div>
    @endif

    <div class="flex flex-col sm:flex-row flex-wrap sm:items-center sm:justify-between gap-3 mb-2">
        <div class="flex items-center gap-3">
            {{-- Back (owner request Jul 2026): return to whatever screen the user came from;
                 direct-open fallback = POS dashboard. --}}
            <button type="button"
                    onclick="if (history.length > 1) { history.back(); } else { window.location = '{{ route('pos.dashboard') }}'; }"
                    class="tn-embed-hide inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300 text-sm font-semibold hover:bg-gray-200 dark:hover:bg-gray-700 transition"
                    title="{{ __('pos.ti_go_back') }}">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                {{ __('pos.back_word') }}
            </button>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('pos.deliveries') }}</h1>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @include('pos.partials.shop-cash-link')
            @if($trackingHints && $isAdminOrManager && \Illuminate\Support\Facades\Schema::hasTable('pos_customer_places'))
            <a href="{{ route('pos.riders.tracking.places') }}" class="px-3 py-2 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-200 text-xs font-semibold hover:bg-gray-200 dark:hover:bg-gray-700">
                📍 {{ __('pos.places_manage_link') }}
            </a>
            @endif
            <form method="GET" action="{{ route('pos.deliveries') }}" class="flex items-center gap-2">
                <input type="hidden" name="tab" value="{{ $activeTab }}">
                <input type="date" name="date" value="{{ $day->format('Y-m-d') }}" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-purple-500 focus:border-purple-500">
                <button type="submit" class="px-3 py-2 rounded-lg bg-purple-600 text-white text-xs font-semibold shadow-sm hover:bg-purple-700 transition">{{ __('pos.go_btn') }}</button>
            </form>
        </div>
    </div>
    <p class="text-sm text-gray-500 dark:text-gray-400 mb-6">{{ __('pos.deliveries_page_intro') }}</p>

    @if(session('success'))
    <div data-tn-delivery-updated class="mb-4 p-3 rounded-lg bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
    <div class="mb-4 p-3 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 text-sm">{{ session('error') }}</div>
    @endif
    @if($errors->any())
    <div class="mb-4 p-3 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 text-sm">
        <ul class="list-disc pl-4">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
    @endif

    {{-- Rider khata cards --}}
    @if($riders->count())
    {{-- Task 1104: shop pin missing → distance hints can't render; one-line
         nudge to the tracking page (admin/manager only — that page is
         PosAdminOnly). No nag beyond this. --}}
    @if($trackingHints && !$hasShopLocation && $isAdminOrManager)
    <div class="mb-2 text-[11px] text-gray-400 dark:text-gray-500">
        {{ __('pos.rider_shop_loc_hint') }}
        <a href="{{ route('pos.riders.tracking') }}" class="font-semibold text-purple-600 dark:text-purple-400 underline">{{ __('pos.rider_shop_loc_hint_link') }}</a>
    </div>
    @endif
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        @foreach($riders as $rider)
        @php
            $open = $khataBills[$rider->id] ?? collect();
            // Khata remaining — partial receipts (Task 525) already handed over are deducted.
            $owed = (float) $open->sum(fn ($b) => \App\Models\PosRider::remainingAmount($b));
        @endphp
        {{-- id= dashboard ke "Rider settlement pending" alert ka nishana hai
             (25 Aug 2026): wahan se click seedha isi rider ke card par utarta
             hai. scroll-margin sticky header ko card dhaknay nahi deta. --}}
        <div id="rider-{{ $rider->id }}" style="scroll-margin-top:96px"
             class="tn-rider-card bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm p-4">
            @php $openDel = (int) ($openDeliveryCounts[$rider->id] ?? 0); @endphp
            <div class="flex items-center justify-between gap-2 mb-1">
                <div class="font-bold text-gray-900 dark:text-white text-sm truncate">
                    {{ $rider->name }}
                    @unless($rider->is_active)<span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400 align-middle">{{ __('pos.inactive_word') }}</span>@endunless
                </div>
                {{-- Owner (3 Aug 2026): "pehle se kitne order bahar" numaya ho —
                     assign karte waqt cashier ko ek nazar mein dikhe. --}}
                @php $oldestDays = (int) ($openDeliveryOldest[$rider->id] ?? 0); @endphp
                @if($openDel > 0)
                {{-- Purana atka bill = LAAL pill (owner, 7 Aug 2026 — Touseef case) --}}
                <span class="flex-shrink-0 px-2 py-0.5 rounded-full text-[11px] font-extrabold {{ $oldestDays >= 1 ? 'bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400' : 'bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-300' }}">{{ __('pos.rider_out_pill', ['count' => $openDel]) }}</span>
                @endif
            </div>
            @if($openDel > 0 && $oldestDays >= 1)
            <div class="text-[11px] font-bold text-red-600 dark:text-red-400 mb-1">{{ __('pos.del_oldest_days', ['days' => $oldestDays]) }}</div>
            @endif
            {{-- Task 1104: duty / free / distance hints — Unlimited tracking
                 plans only ($trackingHints); other plans see the plain card. --}}
            @if($trackingHints)
            @php $hint = $riderHints[$rider->id] ?? null; @endphp
            <div class="flex items-center gap-1 flex-wrap mb-1.5">
                @if($suggestedRiderId !== null && (int) $suggestedRiderId === (int) $rider->id)
                <span class="px-1.5 py-0.5 rounded text-[10px] font-extrabold bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300">★ {{ __('pos.rider_suggested_badge') }}</span>
                @endif
                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold {{ ($hint['on_duty'] ?? false) ? 'bg-emerald-100 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400' : 'bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400' }}">{{ ($hint['on_duty'] ?? false) ? __('pos.rider_duty_on_chip') : __('pos.rider_duty_off_chip') }}</span>
                @if($openDel === 0)
                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-sky-100 dark:bg-sky-900/20 text-sky-700 dark:text-sky-400">{{ __('pos.rider_free_chip') }}</span>
                @endif
                @if(($hint['distance_km'] ?? null) !== null)
                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300">{{ __('pos.rider_km_away', ['km' => number_format($hint['distance_km'], 1)]) }}</span>
                @endif
            </div>
            @endif
            @if($rider->phone)<div class="text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">{{ $rider->phone }}</div>@endif
            @if($owed > 0)
                <div class="text-lg font-bold text-amber-600 dark:text-amber-400">Rs. {{ number_format($owed) }}</div>
                <div class="text-[11px] text-gray-400 mb-3">{{ __('pos.unsettled_cash_bills', ['count' => $open->count()]) }}</div>
                <button type="button" data-rider-settlement-open="{{ $rider->id }}" class="w-full px-3 py-1.5 rounded-lg bg-purple-600 text-white text-xs font-semibold shadow-sm hover:bg-purple-700 transition"
                        @click="settleRider = {{ $rider->id }}; settleTotal = {{ $owed }}; settleAmount = {{ $owed }}">{{ __('pos.settle_cash') }}</button>
            @else
                <div class="text-lg font-bold text-emerald-600 dark:text-emerald-400">{{ __('pos.clear') }}</div>
                <div class="text-[11px] text-gray-400">{{ __('pos.no_cash_pending') }}</div>
            @endif
            {{-- Bulk update: mark ALL of this rider's open (assigned/dispatched)
                 deliveries in one go. Delivered/returned bills stay untouched.
                 ($openDel is computed at the card header above.) --}}
            @if($openDel > 0)
            <div class="mt-2 pt-2 border-t border-gray-100 dark:border-gray-800">
                <div class="text-[11px] text-gray-400 mb-1.5">{{ __('pos.orders_out_for_delivery', ['count' => $openDel]) }}</div>
                <div class="flex gap-1.5">
                    <form method="POST" action="{{ route('pos.deliveries.bulk', $rider->id) }}" class="flex-1"
                          onsubmit="return confirm({{ Js::from(__('pos.confirm_all_delivered', ['count' => $openDel])) }});">
                        @csrf
                        <input type="hidden" name="delivery_status" value="delivered">
                        <button type="submit" class="w-full px-2 py-1.5 rounded-lg bg-emerald-600 text-white text-[11px] font-semibold hover:bg-emerald-700 transition">{{ __('pos.all_delivered') }}</button>
                    </form>
                    {{-- Task 586: bulk returned goes through the wastage-choice
                         modal — the choice applies to ALL of this rider's open
                         deliveries, and each gets its auto return bill. --}}
                    <button type="button" class="flex-1 px-2 py-1.5 rounded-lg bg-red-600 text-white text-[11px] font-semibold hover:bg-red-700 transition"
                            @click="retBulk = {{ $rider->id }}; retBill = null; retCount = {{ $openDel }}">{{ __('pos.all_returned') }}</button>
                </div>
            </div>
            @endif
        </div>

        {{-- Settle modal (one per rider with open bills) --}}
        @if($owed > 0)
        <template x-teleport="body">
            <div data-rider-settlement-dialog="{{ $rider->id }}" style="z-index:80;" x-show="settleRider === {{ $rider->id }}" x-cloak @keydown.escape.window="if (settleRider === {{ $rider->id }}) settleRider = null" @keydown.escape.prevent.stop="settleRider = null" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-black/50" @click="settleRider = null"></div>
                <div class="relative bg-white dark:bg-gray-900 rounded-xl shadow-xl border border-gray-200 dark:border-gray-700 w-full max-w-lg p-5 max-h-[85vh] overflow-y-auto">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">{{ __('pos.settle_cash') }} — {{ $rider->name }}</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">{{ __('pos.settle_cash_hint') }}</p>
                    @if($isAdminOrManager)
                    <p class="text-[11px] text-blue-600 dark:text-blue-300 mb-4">{{ __('pos.settle_already_paid_hint') }}</p>
                    @else
                    <div class="mb-4"></div>
                    @endif
                    <form method="POST" action="{{ route('pos.riders.settle', $rider->id) }}" @submit="if (!confirmSettlement($event.target)) $event.preventDefault()" @formdata="window.TnRiderSettlement.packSelection($el, $event.formData, settleTotal)" x-init="recalcSettle($el)" @change="if ($event.target.name === 'bill_ids[]') recalcSettle($event.target.closest('form'))">
                        @csrf
                        <label class="flex items-center gap-2 mb-3 px-3 py-2 rounded-lg bg-purple-50 dark:bg-purple-900/30 text-sm font-semibold text-purple-900 dark:text-purple-100">
                            <input type="checkbox" data-settle-select-all
                                   @change="selectSettlementBills($event.target.closest('form'), $event.target.checked)"
                                   x-effect="const state = settleSelection($el.closest('form')); $el.checked = state.count > 0 && state.selected === state.count; $el.indeterminate = state.selected > 0 && state.selected < state.count"
                                   class="rounded border-purple-400 text-purple-600 focus:ring-purple-500">
                            {{ __('pos.settle_select_all_cash') }}
                        </label>
                        <p class="mb-3 text-xs text-gray-800 dark:text-gray-200">{{ __('pos.settle_selected_delivery_hint') }}</p>
                        <div class="space-y-1.5 mb-4">
                            @foreach($open as $b)
                            @php $rem = \App\Models\PosRider::remainingAmount($b); @endphp
                            <div class="flex items-center gap-3 p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800/60"
                                 :class="settlePrepaid[{{ $b->id }}] ? 'bg-blue-50 dark:bg-blue-900/20 border-blue-200 dark:border-blue-700' : ''">
                                <input type="checkbox" name="bill_ids[]" value="{{ $b->id }}" data-amount="{{ $rem }}" data-settle-bill="{{ $b->id }}" checked
                                       :disabled="settlePrepaid[{{ $b->id }}] || settlePrepaidBusy[{{ $b->id }}]"
                                       class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 disabled:opacity-40">
                                <span class="flex-1 min-w-0">
                                    <span class="flex items-center gap-1.5 min-w-0">
                                        <span class="block text-xs font-semibold text-gray-900 dark:text-white truncate">{{ $b->invoice_number ?: ('#' . $b->id) }}</span>
                                        <span class="inline-flex flex-shrink-0 px-1.5 py-0.5 rounded text-[10px] font-bold {{ $b->isLocalBill() ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400' }}">{{ $b->isLocalBill() ? __('pos.local_word') : __('pos.pra_word') }}</span>
                                    </span>
                                    <span class="block text-[11px] text-gray-400">{{ $b->created_at->format('d/m h:i A') }}@if($b->customer_name) · {{ $b->customer_name }}@endif</span>
                                    @if((float) ($b->rider_partial_paid ?? 0) > 0)
                                    <span class="block text-[11px] font-semibold text-amber-600 dark:text-amber-400">{{ __('pos.partial_paid_note', ['paid' => number_format((float) $b->rider_partial_paid)]) }}</span>
                                    @endif
                                </span>
                                <span class="text-right flex-shrink-0">
                                    <span class="block text-xs font-bold text-gray-900 dark:text-white">Rs. {{ number_format($rem) }}</span>
                                    @if($isAdminOrManager)
                                    <span class="inline-flex items-center gap-1 mt-1 text-[10px] font-semibold text-blue-700 dark:text-blue-300">
                                        <input type="checkbox"
                                               data-mark-url="{{ route('pos.deliveries.mark-prepaid', $b->id) }}"
                                               data-unmark-url="{{ route('pos.deliveries.unmark-prepaid', $b->id) }}"
                                               :disabled="settlePrepaidBusy[{{ $b->id }}]"
                                               @change.stop="toggleSettlePrepaid($event, $event.target.closest('form'), {{ $b->id }})"
                                               class="rounded border-blue-300 text-blue-600 focus:ring-blue-500 disabled:opacity-40">
                                        <span x-show="!settlePrepaidBusy[{{ $b->id }}]">{{ __('pos.settle_already_paid_label') }}</span>
                                        <span x-show="settlePrepaidBusy[{{ $b->id }}]" x-cloak>{{ __('pos.settle_already_paid_saving') }}</span>
                                    </span>
                                    @endif
                                </span>
                            </div>
                            @endforeach
                        </div>
                        {{-- Partial receive (Task 525): "aadha cash abhi, baqi baad" — cashier
                             enters what actually came; the rest stays on the rider's khata. --}}
                        <div class="mb-3">
                            <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.cash_received_now') }}</label>
                            <input type="number" name="received_amount" x-model="settleAmount" min="1" step="0.01" inputmode="decimal"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm font-bold focus:ring-purple-500 focus:border-purple-500">
                            <p class="text-[11px] text-gray-400 mt-1">{{ __('pos.settle_partial_hint') }}</p>
                            <p class="text-[11px] font-semibold text-red-600 dark:text-red-400 mt-1" x-show="parseFloat(settleAmount || 0) > settleTotal + 0.009" x-cloak>{{ __('pos.settle_amount_over_live') }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.notes_optional') }}</label>
                            <input type="text" name="notes" maxlength="500" placeholder="{{ __('pos.ph_eg_evening_handover') }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-purple-500 focus:border-purple-500">
                        </div>
                        <div class="flex items-center justify-between mt-5">
                            <div class="text-xs text-gray-600 dark:text-gray-300">
                                <div>{{ __('pos.selected_total_colon') }} <b class="text-gray-900 dark:text-white">Rs. <span x-text="settleTotal.toLocaleString()"></span></b></div>
                                <div class="font-bold" :class="(settleTotal - (parseFloat(settleAmount) || 0)) > 0.009 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400'">{{ __('pos.baqaya_colon') }} Rs. <span x-text="Math.max(0, settleTotal - (parseFloat(settleAmount) || 0)).toLocaleString()"></span></div>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" class="px-4 py-2 rounded-lg text-sm font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 transition" @click="settleRider = null">{{ __('pos.cancel') }}</button>
                                <button type="submit" class="px-4 py-2 rounded-lg bg-purple-600 text-white text-sm font-semibold shadow-sm hover:bg-purple-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                        x-show="settleTotal > 0.009"
                                        :disabled="settlePrepaidPending() || !(parseFloat(settleAmount) > 0) || parseFloat(settleAmount) > settleTotal + 0.009">{{ __('pos.confirm_settlement') }}</button>
                                <button type="button" class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-semibold shadow-sm hover:bg-emerald-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                        x-show="settleTotal <= 0.009" x-cloak :disabled="settlePrepaidPending()" @click="window.location.reload()">{{ __('pos.settle_already_paid_done') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </template>
        @endif
        @endforeach
    </div>
    @else
    <div class="mb-6 p-4 rounded-xl border border-dashed border-gray-300 dark:border-gray-700 text-sm text-gray-500 dark:text-gray-400">
        {{ __('pos.no_active_riders_yet') }} <a href="{{ route('pos.riders') }}" class="font-semibold text-purple-600 dark:text-purple-400 underline">{{ __('pos.add_riders_link') }}</a> {{ __('pos.to_start_assigning') }}
    </div>
    @endif

    {{-- Per-rider day summary (compact read-only strip — zero extra DB queries,
         derived from the same $allBills collection as the tab counts above). --}}
    @if($riderDaySummary->count())
    <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm overflow-hidden mb-4">
        <div class="px-4 py-2.5 border-b border-gray-100 dark:border-gray-800">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('pos.rider_day_summary_title') }} — {{ $day->format('d M Y') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead class="bg-gray-50 dark:bg-gray-800/60">
                    <tr class="text-left text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-2">{{ __('pos.rider_label') }}</th>
                        <th class="px-4 py-2 text-center">{{ __('pos.pending_word') }}</th>
                        <th class="px-4 py-2 text-center">{{ __('pos.delivered_word') }}</th>
                        <th class="px-4 py-2 text-center">{{ __('pos.returned_word') }}</th>
                        <th class="px-4 py-2 text-center">{{ __('pos.rider_day_summary_total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach($riderDaySummary as $rs)
                    <tr>
                        <td class="px-4 py-2 font-semibold text-gray-900 dark:text-white">{{ $rs['name'] }}</td>
                        <td class="px-4 py-2 text-center">
                            @if($rs['pending'] > 0)
                                <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[11px] font-bold bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300">{{ $rs['pending'] }}</span>
                            @else
                                <span class="text-gray-300 dark:text-gray-600">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center">
                            @if($rs['delivered'] > 0)
                                <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[11px] font-bold bg-emerald-100 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400">{{ $rs['delivered'] }}</span>
                            @else
                                <span class="text-gray-300 dark:text-gray-600">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center">
                            @if($rs['returned'] > 0)
                                <span class="inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full text-[11px] font-bold bg-red-100 dark:bg-red-900/20 text-red-700 dark:text-red-400">{{ $rs['returned'] }}</span>
                            @else
                                <span class="text-gray-300 dark:text-gray-600">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center font-semibold text-gray-700 dark:text-gray-300">{{ $rs['pending'] + $rs['delivered'] + $rs['returned'] }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Day's delivery bills with status tabs (owner, 4 Aug 2026) --}}
    <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm overflow-hidden">

        {{-- Tab bar --}}
        <div class="border-b border-gray-100 dark:border-gray-800 flex items-center gap-0 px-4 pt-3 overflow-x-auto">
            @php
                $tabs = [
                    'pending'   => ['label' => __('pos.pending_word'),   'sub' => __('pos.del_tab_pending_sub'), 'count' => $tabCounts['pending']],
                    'delivered' => ['label' => __('pos.delivered_word'), 'sub' => null,                          'count' => $tabCounts['delivered']],
                    'returned'  => ['label' => __('pos.returned_word'),  'sub' => null,                          'count' => $tabCounts['returned']],
                ];
            @endphp
            @foreach($tabs as $tabKey => $tabMeta)
            <a href="{{ route('pos.deliveries', array_filter(['date' => request('date'), 'tab' => $tabKey])) }}"
               class="flex items-center gap-1.5 px-4 py-2 text-sm font-semibold border-b-2 whitespace-nowrap transition
                      {{ $activeTab === $tabKey
                          ? 'border-purple-600 text-purple-700 dark:text-purple-300'
                          : 'border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:border-gray-300 dark:hover:border-gray-600' }}">
                {{ $tabMeta['label'] }}
                @if($tabMeta['sub'])
                    <span class="hidden sm:inline text-[10px] font-normal text-gray-400 dark:text-gray-500">({{ $tabMeta['sub'] }})</span>
                @endif
                <span class="px-1.5 py-0.5 rounded-full text-[11px] font-extrabold
                             {{ $activeTab === $tabKey
                                 ? 'bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300'
                                 : 'bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400' }}">{{ $tabMeta['count'] }}</span>
            </a>
            @endforeach
        </div>

        <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-800 flex flex-col sm:flex-row sm:items-center gap-2 sm:justify-between">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white flex-shrink-0">{{ __('pos.delivery_bills') }} — {{ $day->format('d M Y') }}</h3>
            <div class="flex items-center gap-2">
                {{-- Owner (3 Aug 2026): bill/customer/rider/address search — list lambi
                     ho to dhoondna aasan. Client-side filter, koi request nahi. --}}
                <input type="text" id="del-search" name="delsearch_nofill" autocomplete="off"
                       data-lpignore="true" data-form-type="other" data-1p-ignore
                       aria-label="{{ __('Search by order, customer, mobile, email or address') }}"
                       placeholder="{{ __('pos.del_search_ph') }}"
                       class="w-full sm:w-64 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1.5 focus:ring-purple-500 focus:border-purple-500">
                <span class="text-[11px] text-gray-400 flex-shrink-0"><span id="del-count">{{ $bills->count() }}</span>{{ __('pos.sfx_bills') }}</span>
            </div>
        </div>
        <div class="px-4 py-2">
            <label for="delivery-detail-mode" class="text-xs font-semibold">{{ __('Show orders as') }}</label>
            <select id="delivery-detail-mode" class="rounded-lg border-gray-300 dark:bg-gray-800 text-xs">
                <option value="full">{{ __('Full detail') }}</option>
                <option value="brief">{{ __('Brief detail') }}</option>
            </select>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800/60">
                    <tr class="text-left text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-3">{{ __('pos.bill_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.customer_word') }}</th>
                        <th class="px-4 py-3">{{ __('pos.amount_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.payment_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.rider_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.status_label') }}</th>
                        @if($activeTab === 'pending' || ($activeTab === 'delivered' && $isAdminOrManager))
                        <th class="px-4 py-3 text-right">{{ __('pos.update_label') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse($bills as $b)
                    <tr data-delrow data-phone="{{ $b->customer_phone ?? '' }}" data-search="{{ Str::lower(($b->invoice_number ?: ('#' . $b->id)) . ' ' . ($b->customer_name ?? '') . ' ' . ($b->customer_phone ?? '') . ' ' . ($b->delivery_address ?? '') . ' ' . ($b->customer_email ?? $deliveryEmails->get($b->customer_id, '')) . ' ' . ($b->rider->name ?? '') . ' ' . ($b->delivery_status ?? '') . ' ' . ($b->isLocalBill() ? 'local' : 'pra') . ' ' . (!$b->rider_id && !empty($b->delivered_by) && !empty($deliveredByUsers[$b->delivered_by]) ? $deliveredByUsers[$b->delivered_by] : '')) }}">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-gray-900 dark:text-white flex items-center gap-1.5 flex-wrap">
                                <span>{{ $b->invoice_number ?: ('#' . $b->id) }}</span>
                                {{-- Task 353 (ZFC): Local vs PRA stream chip — same colors as
                                     customer-history (amber = local/provisional, blue = PRA). --}}
                                <span class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-bold {{ $b->isLocalBill() ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400' }}">{{ $b->isLocalBill() ? __('pos.local_word') : __('pos.pra_word') }}</span>
                            </div>
                            {{-- Pending tab ab HAR tareekh ke khule bills dikhata hai (7 Aug 2026) —
                                 purane bill par tareekh + "X din se pending" ka laal chip. --}}
                            @php $billAgeDays = (int) floor(abs(now()->diffInHours(\Carbon\Carbon::parse($b->rider_assigned_at ?: $b->created_at))) / 24); @endphp
                            <div class="text-[11px] text-gray-400">{{ $billAgeDays >= 1 ? $b->created_at->format('d M · h:i A') : $b->created_at->format('h:i A') }}</div>
                            @if($activeTab === 'pending' && $billAgeDays >= 1)
                                <span class="inline-flex mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold {{ $billAgeDays >= 2 ? 'bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400' : 'bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-400' }}">{{ __('pos.del_age_days', ['days' => $billAgeDays]) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="text-gray-700 dark:text-gray-300">{{ $b->customer_name ?: __('pos.walk_in') }}</div>
                            @if($b->customer_phone)<div class="text-xs">{{ $b->customer_phone }}</div>@endif
                            <div data-del-detail class="min-w-44 max-w-sm break-words text-xs text-gray-600 dark:text-gray-300">
                                @if($email = $b->customer_email ?? $deliveryEmails->get($b->customer_id))<div>{{ $email }}</div>@endif
                                @if($b->delivery_address)<div>{{ $b->delivery_address }}</div>@endif
                                @if($b->items->isNotEmpty())
                                    <ul class="mt-2 space-y-1">
                                        @foreach($b->items as $item)
                                            <li>{{ (float) $item->quantity }} × {{ $item->item_name }} · Rs. {{ number_format((float) $item->unit_price, 2) }} · <strong>Rs. {{ number_format((float) $item->subtotal, 2) }}</strong></li>
                                        @endforeach
                                    </ul>
                                @endif
                                @if((float) ($b->rider_partial_paid ?? 0) > 0)
                                    <div class="mt-2">{{ __('Cash received') }}: Rs. {{ number_format((float) $b->rider_partial_paid, 2) }}</div>
                                @endif
                                @if((float) ($b->delivery_credit_amount ?? 0) > 0)
                                    <div>{{ __('Remaining Udhaar') }}: Rs. {{ number_format((float) $b->delivery_credit_amount, 2) }}</div>
                                @endif
                            </div>
                            {{-- Task 1105: customer pin + ETA chip + public track link (Unlimited tracking, open bills only) --}}
                            @if(!empty($custLocReady) && $activeTab === 'pending' && !in_array($b->delivery_status, ['delivered', 'returned']))
                            @php $hasPin = $b->customer_lat !== null && $b->customer_lng !== null; @endphp
                            <div class="mt-1 flex items-center gap-1 flex-wrap">
                                <button type="button"
                                        class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-[10px] font-semibold {{ $hasPin ? 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400' : 'bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300' }} hover:opacity-75 transition"
                                        @click="$dispatch('tn-loc-open', { id: {{ (int) $b->id }}, invoice: {{ Js::from($b->invoice_number ?: ('#' . $b->id)) }}, lat: {{ $hasPin ? (float) $b->customer_lat : 'null' }}, lng: {{ $hasPin ? (float) $b->customer_lng : 'null' }}, rlat: {{ isset($rememberedLoc[$b->id]) ? (float) $rememberedLoc[$b->id]['lat'] : 'null' }}, rlng: {{ isset($rememberedLoc[$b->id]) ? (float) $rememberedLoc[$b->id]['lng'] : 'null' }}, places: {{ Js::from($savedPlacesByBill[$b->id] ?? []) }} })">📍 {{ $hasPin ? __('pos.cl_located_chip') : __('pos.cl_locate_btn') }}</button>
                                @if($hasPin)
                                <span data-eta-bill="{{ $b->id }}" class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-bold bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300 {{ isset($billEtas[$b->id]) ? '' : 'hidden' }}">{{ isset($billEtas[$b->id]) ? __('pos.cl_eta_chip', ['km' => $billEtas[$b->id]['km'], 'min' => $billEtas[$b->id]['min']]) : '' }}</span>
                                <button type="button"
                                        class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300 hover:opacity-75 transition"
                                        @click="$dispatch('tn-share-open', { id: {{ (int) $b->id }} })">🔗 {{ __('pos.cl_track_btn') }}</button>
                                @endif
                            </div>
                            @endif
                        </td>
                        <td class="px-4 py-3 font-semibold text-gray-900 dark:text-white">Rs. {{ number_format((float) $b->total_amount) }}
                            @if($b->rider_collection_amount !== null)
                                <p class="mt-1 text-xs text-teal-700 dark:text-teal-300">{{ __('pos.fulfill_rider_cash') }}: Rs. {{ number_format(\App\Models\PosRider::remainingAmount($b), 2) }}</p>
                                @foreach($b->items->where('fulfillment', 'delivery')->where('skip_kitchen', false) as $deliveryItem)
                                    <p class="text-xs text-gray-600 dark:text-gray-300">{{ (float) $deliveryItem->quantity }} × {{ $deliveryItem->item_name }}</p>
                                @endforeach
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if($b->payment_method === 'cash')
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400">{{ __('pos.cash_word') }}</span>
                            @else
                                {{-- Prepaid / non-cash chip (Task 285): blue for digital payment, gray for others --}}
                                @if($b->payment_method === 'qr_payment')
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300">
                                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        {{ __('pos.prepaid_chip') }}
                                    </span>
                                @else
                                    <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300">{{ \App\Support\PosPaymentLabels::label($b->payment_method) }}</span>
                                @endif
                            @endif
                            @if($b->rider_settlement_id)
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400">{{ __('pos.settled_word') }}</span>
                            @endif
                            @if(!empty($b->prepaid_converted_at))
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300" title="{{ __('pos.settle_already_paid_audit_title', ['date' => $b->prepaid_converted_at->format('d/m/Y h:i A'), 'تاریخ' => $b->prepaid_converted_at->format('d/m/Y h:i A')]) }}">{{ __('pos.settle_already_paid_chip') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            {{-- Rider LOCKS once settled OR delivered/returned (terminal states) —
                                 reassign stays open only while assigned/dispatched so a rider who
                                 suddenly leaves can be swapped (khata follows rider_id). --}}
                            @if($b->rider_settlement_id || in_array($b->delivery_status, ['delivered', 'returned']))
                                @if($b->rider_id)
                                    <span class="text-xs text-gray-600 dark:text-gray-300">{{ $b->rider->name ?? '—' }}</span>
                                @else
                                    {{-- Task 774/786: unassigned bill was marked delivered directly —
                                         show who closed it and when for audit trail. --}}
                                    <span class="text-xs text-gray-400 dark:text-gray-500 italic">{{ __('pos.del_no_rider_direct') }}</span>
                                    @if(!empty($b->delivered_at))
                                        <div class="text-[10px] text-gray-400 mt-0.5">{{ \Carbon\Carbon::parse($b->delivered_at)->format('h:i A') }}</div>
                                    @endif
                                    @if(!empty($b->delivered_by) && !empty($deliveredByUsers[$b->delivered_by]))
                                        <div class="text-[10px] text-gray-500 dark:text-gray-400">{{ __('pos.del_closed_by', ['name' => $deliveredByUsers[$b->delivered_by]]) }}</div>
                                    @endif
                                @endif
                            @else
                            <form method="POST" action="{{ route('pos.deliveries.assign', $b->id) }}" class="space-y-1">
                                @csrf
                                <select name="rider_id" onchange="this.form.submit()" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1 focus:ring-purple-500 focus:border-purple-500">
                                    <option value="">{{ __('pos.no_rider_opt') }}</option>
                                    {{-- Int-cast compare: PDO can return rider_id as a STRING on the
                                         cPanel host — strict === then never matches and the dropdown
                                         falls back to "— no rider —" even though the rider is saved. --}}
                                    {{-- Task 1104: $ridersPicker = suggestion-sorted (on-duty →
                                         free → nearest) on tracking plans; identical name order
                                         otherwise. Suffix ($riderOptionSuffix) carries the old
                                         ":count out" label plus duty/free/distance hints. --}}
                                    @foreach($ridersPicker as $r)
                                    @if($r->is_active || (int) $b->rider_id === (int) $r->id)
                                    {{-- Owner (3 Aug 2026): dropdown mein bhi dikhe kis rider ke
                                         kitne order pehle se bahar hain — barabar batwara aasan. --}}
                                    <option value="{{ $r->id }}" {{ (int) $b->rider_id === (int) $r->id ? 'selected' : '' }}>{{ $r->name }}{{ $riderOptionSuffix[$r->id] ?? '' }}{{ $r->is_active ? '' : __('pos.sfx_inactive_paren') }}</option>
                                    @endif
                                    @endforeach
                                </select>
                                <label class="flex items-center gap-1 text-[10px] text-gray-500 dark:text-gray-400 cursor-pointer select-none">
                                    <input type="checkbox" name="print_receipt" value="1" {{ ($company->delivery_receipt_print_on_assign ?? false) ? 'checked' : '' }} class="w-3.5 h-3.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                                    <span>{{ __('pos.receipt_print') }}</span>
                                </label>
                            </form>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @php
                                $st = $b->delivery_status;
                                $stClass = [
                                    'assigned' => 'bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300',
                                    'dispatched' => 'bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300',
                                    'delivered' => 'bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400',
                                    'returned' => 'bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400',
                                ][$st] ?? 'bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400';
                            @endphp
                            @if(!$st && $activeTab === 'pending')
                                {{-- Task 512: unassigned delivery bill now surfaces on Pending —
                                     amber chip nudges the admin/manager to pick a rider in the
                                     dropdown on this same row (no delivery-manager login needed). --}}
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-400">{{ __('pos.del_status_unassigned') }}</span>
                            @else
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $stClass }}">{{ $st ? (Lang::has('pos.delivery_status_' . $st) ? __('pos.delivery_status_' . $st) : ucfirst($st)) : '—' }}</span>
                            @endif
                            {{-- Return / credit-note CTA (Task 570): returned PRA-stream bill →
                                 admin/manager can jump straight to the return-bill form. Shows
                                 existing-return state instead once a credit note exists. Cheap
                                 per-row exists() runs ONLY on returned rows. --}}
                            @if($st === 'returned' && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'transaction_type'))
                                @php
                                    // Task 586: status/link now visible to EVERY board role
                                    // (cashier bhi auto return banata hai); create-CTA link
                                    // stays admin/manager-only (manual form is gated).
                                    $returnRow = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                                        ->where('company_id', $b->company_id)
                                        ->where('parent_transaction_id', $b->id)
                                        ->orderByDesc('id')
                                        ->first();
                                    $canMakeReturn = !$returnRow && $isAdminOrManager && \App\Http\Controllers\PosReturnController::returnableReason($b) === null;
                                @endphp
                                @if($returnRow)
                                    <div class="text-[10px] font-semibold text-emerald-600 dark:text-emerald-400 mt-0.5">
                                        @if($isAdminOrManager)
                                            <a href="{{ route('pos.transaction.show', $returnRow->id) }}" class="underline hover:text-emerald-700 dark:hover:text-emerald-300">{{ __('pos.return_already_made') }} — {{ $returnRow->invoice_number }}</a>
                                        @else
                                            {{ __('pos.return_already_made') }} — {{ $returnRow->invoice_number }}
                                        @endif
                                        @if(!empty($returnRow->is_wastage))
                                            <span class="inline-flex ml-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400">{{ __('pos.return_wastage_chip') }}</span>
                                        @endif
                                    </div>
                                @elseif($canMakeReturn)
                                    <a href="{{ route('pos.transaction.return-form', $b->id) }}" class="inline-flex mt-1 px-2 py-0.5 rounded-lg text-[11px] font-semibold bg-rose-600 text-white hover:bg-rose-700 transition">{{ __('pos.return_create_bill_btn') }}</a>
                                    @if((float) ($b->rider_partial_paid ?? 0) > 0)
                                    <div class="text-[10px] font-semibold text-amber-600 dark:text-amber-400 mt-0.5">{{ __('pos.return_rider_partial_notice', ['amount' => number_format((float) $b->rider_partial_paid)]) }}</div>
                                    @endif
                                @endif
                            @endif
                            {{-- Delivery duration (owner, 3 Aug 2026): rider assign se
                                 delivered tak kitne minute lage. --}}
                            @if($st === 'delivered' && $b->delivered_at && $b->rider_assigned_at)
                                @php $delMins = (int) \Carbon\Carbon::parse($b->rider_assigned_at)->diffInMinutes(\Carbon\Carbon::parse($b->delivered_at)); @endphp
                                <div class="text-[10px] text-gray-400 mt-0.5">{{ __('pos.delivery_took_mins', ['mins' => $delMins]) }}</div>
                            @endif
                        </td>
                        @if($activeTab === 'pending' || ($activeTab === 'delivered' && $isAdminOrManager))
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if($activeTab === 'pending' && $b->rider_id && !$b->rider_settlement_id)
                                @if(in_array($st, ['assigned']))
                                <form method="POST" action="{{ route('pos.deliveries.status', $b->id) }}" class="inline">
                                    @csrf<input type="hidden" name="delivery_status" value="dispatched">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-purple-700 dark:text-purple-300 bg-purple-50 dark:bg-purple-900/20 hover:bg-purple-100 dark:hover:bg-purple-900/40 transition">{{ __('pos.dispatch_btn') }}</button>
                                </form>
                                @endif
                                @if(in_array($st, ['assigned', 'dispatched']))
                                <form method="POST" action="{{ route('pos.deliveries.status', $b->id) }}" class="inline">
                                    @csrf<input type="hidden" name="delivery_status" value="delivered">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-900/20 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition">{{ __('pos.delivered_word') }}</button>
                                </form>
                                @endif
                                @if($st !== 'returned')
                                {{-- Task 586: returned goes through the wastage-choice modal —
                                     the auto return bill (credit note) is created right there. --}}
                                <button type="button" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-red-700 dark:text-red-400 bg-red-50 dark:bg-red-900/20 hover:bg-red-100 dark:hover:bg-red-900/40 transition"
                                        @click="retBill = {{ $b->id }}; retBulk = null">{{ __('pos.returned_word') }}</button>
                                @endif
                            @elseif($activeTab === 'pending' && !$b->rider_id && !$st)
                                {{-- Task 774: unassigned pending delivery — Delivered button only
                                     (no dispatch, no returned; rider cash/khata not involved). --}}
                                <form method="POST" action="{{ route('pos.deliveries.status', $b->id) }}" class="inline"
                                      onsubmit="return confirm({{ Js::from(__('pos.del_mark_delivered_confirm')) }});">
                                    @csrf<input type="hidden" name="delivery_status" value="delivered">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-900/20 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition">{{ __('pos.delivered_word') }}</button>
                                </form>
                            @endif
                            {{-- Task 773: settled bill still stuck at assigned/dispatched —
                                 forward move to Delivered only (Dispatch/Returned stay locked). --}}
                            @if($activeTab === 'pending' && $b->rider_id && $b->rider_settlement_id && in_array($st, ['assigned', 'dispatched']))
                            <form method="POST" action="{{ route('pos.deliveries.status', $b->id) }}" class="inline">
                                @csrf<input type="hidden" name="delivery_status" value="delivered">
                                <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-900/20 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition">{{ __('pos.delivered_word') }}</button>
                            </form>
                            @endif
                            {{-- Prepaid conversion button (Task 285, Aug 2026): admin/manager only,
                                 cash + unsettled + not returned — any tab (pending OR delivered).
                                 PRA-submitted bills get a different confirm dialog noting the PRA record is unchanged. --}}
                            @if($isAdminOrManager && $b->payment_method === 'cash' && $b->rider_id && !$b->rider_settlement_id && $b->delivery_status !== 'returned')
                            @php
                                $praNote = !empty($b->pra_invoice_number);
                                $confirmMsg = $praNote
                                    ? __('pos.confirm_mark_prepaid_pra', ['invoice' => $b->pra_invoice_number])
                                    : __('pos.confirm_mark_prepaid');
                            @endphp
                            <form method="POST" action="{{ route('pos.deliveries.mark-prepaid', $b->id) }}" class="inline"
                                  onsubmit="return confirm({{ Js::from($confirmMsg) }});">
                                @csrf
                                <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-blue-700 dark:text-blue-300 bg-blue-50 dark:bg-blue-900/20 hover:bg-blue-100 dark:hover:bg-blue-900/40 transition">{{ __('pos.mark_prepaid_online') }}</button>
                            </form>
                            @endif
                            {{-- Prepaid undo / revert (Task 288, Aug 2026): admin/manager only.
                                 Visible when bill was converted via markPrepaid (prepaid_converted_at set)
                                 AND still unsettled AND not returned — same window as the forward action. --}}
                            @if($isAdminOrManager && !empty($b->prepaid_converted_at) && !$b->rider_settlement_id && $b->rider_id && $b->delivery_status !== 'returned')
                            <form method="POST" action="{{ route('pos.deliveries.unmark-prepaid', $b->id) }}" class="inline"
                                  onsubmit="return confirm({{ Js::from(__('pos.confirm_unmark_prepaid')) }});">
                                @csrf
                                <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 hover:bg-amber-100 dark:hover:bg-amber-900/40 transition">{{ __('pos.unmark_prepaid_btn') }}</button>
                            </form>
                            @endif
                        </td>
                        @endif
                    </tr>
                    @empty
                    @php $colSpan = ($activeTab === 'pending' || ($activeTab === 'delivered' && $isAdminOrManager)) ? 7 : 6; @endphp
                    <tr><td colspan="{{ $colSpan }}" class="px-4 py-8 text-center text-sm text-gray-400">{{ __('pos.no_delivery_bills_day') }}</td></tr>
                    @endforelse
                    @php $colSpan = $colSpan ?? (($activeTab === 'pending' || ($activeTab === 'delivered' && $isAdminOrManager)) ? 7 : 6); @endphp
                    <tr id="del-search-empty" style="display:none"><td colspan="{{ $colSpan }}" class="px-4 py-8 text-center text-sm text-gray-400">{{ __('pos.del_no_match') }}</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    {{-- Task 524 (customer voice note, 12 Aug 2026): purane (pichhle business
         days ke) UNASSIGNED delivery bills — collapsed section, pending tab ke
         badge/count mein shamil NAHIN. Assign yahin se ho sakta hai (same
         pos.deliveries.assign form as the main table; koi naya path nahi). --}}
    @if($activeTab === 'pending' && ($oldUnassigned ?? collect())->count())
    {{-- Task 536: search se auto-expand — script neeche CustomEvent bhejta hai. --}}
    <div class="mt-4 bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-sm overflow-hidden" x-data="{ showOldDel: false }" @tn-open-olddel.window="showOldDel = true">
        <button type="button" @click="showOldDel = !showOldDel"
                class="w-full flex items-center justify-between gap-2 px-4 py-3 text-left hover:bg-gray-50 dark:hover:bg-gray-800/60 transition">
            <span class="flex items-center gap-2 text-sm font-semibold text-gray-700 dark:text-gray-300">
                <svg class="w-4 h-4 text-gray-400 transition-transform flex-shrink-0" :class="showOldDel ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                {{ __('pos.old_del_section') }}
                <span class="px-1.5 py-0.5 rounded-full text-[11px] font-extrabold bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400">{{ $oldUnassigned->count() }}</span>
                {{-- Task 536: search hone par yahan match ginti dikhti hai (main #del-count
                     ko inflate kiye baghair). --}}
                <span id="del-old-hits" style="display:none" class="px-1.5 py-0.5 rounded-full text-[11px] font-extrabold bg-purple-100 dark:bg-purple-900/30 text-purple-700 dark:text-purple-300"></span>
            </span>
            <span class="hidden sm:inline text-[11px] text-gray-400 truncate">{{ __('pos.old_del_hint') }}</span>
        </button>
        <div x-show="showOldDel" x-cloak class="border-t border-gray-100 dark:border-gray-800 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800/60">
                    <tr class="text-left text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-3">{{ __('pos.bill_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.customer_word') }}</th>
                        <th class="px-4 py-3">{{ __('pos.amount_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.payment_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.rider_label') }}</th>
                        <th class="px-4 py-3">{{ __('pos.status_label') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('pos.update_label') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach($oldUnassigned as $b)
                    {{-- Task 536: data-oldrow (data-delrow NAHIN — main count alag rahe) + same
                         data-search recipe as the main table so the one search box filters both. --}}
                    <tr data-oldrow data-phone="{{ $b->customer_phone ?? '' }}" data-search="{{ Str::lower(($b->invoice_number ?: ('#' . $b->id)) . ' ' . ($b->customer_name ?? '') . ' ' . ($b->customer_phone ?? '') . ' ' . ($b->delivery_address ?? '') . ' ' . ($b->customer_email ?? $deliveryEmails->get($b->customer_id, '')) . ' ' . ($b->isLocalBill() ? 'local' : 'pra')) }}">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-gray-700 dark:text-gray-300 flex items-center gap-1.5 flex-wrap">
                                <span>{{ $b->invoice_number ?: ('#' . $b->id) }}</span>
                                <span class="inline-flex px-1.5 py-0.5 rounded text-[10px] font-bold {{ $b->isLocalBill() ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400' }}">{{ $b->isLocalBill() ? __('pos.local_word') : __('pos.pra_word') }}</span>
                            </div>
                            <div class="text-[11px] text-gray-400">{{ $b->created_at->format('d M · h:i A') }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="text-gray-700 dark:text-gray-300">{{ $b->customer_name ?: __('pos.walk_in') }}</div>
                            @if($b->customer_phone)<div class="text-xs">{{ $b->customer_phone }}</div>@endif
                            <div data-del-detail class="min-w-44 max-w-sm break-words text-xs text-gray-600 dark:text-gray-300">
                                @if($email = $b->customer_email ?? $deliveryEmails->get($b->customer_id))<div>{{ $email }}</div>@endif
                                @if($b->delivery_address)<div>{{ $b->delivery_address }}</div>@endif
                                @if($b->items->isNotEmpty())
                                    <ul class="mt-2 space-y-1">
                                        @foreach($b->items as $item)
                                            <li>{{ (float) $item->quantity }} × {{ $item->item_name }} · Rs. {{ number_format((float) $item->unit_price, 2) }} · <strong>Rs. {{ number_format((float) $item->subtotal, 2) }}</strong></li>
                                        @endforeach
                                    </ul>
                                @endif
                                @if((float) ($b->rider_partial_paid ?? 0) > 0)
                                    <div class="mt-2">{{ __('Cash received') }}: Rs. {{ number_format((float) $b->rider_partial_paid, 2) }}</div>
                                @endif
                                @if((float) ($b->delivery_credit_amount ?? 0) > 0)
                                    <div>{{ __('Remaining Udhaar') }}: Rs. {{ number_format((float) $b->delivery_credit_amount, 2) }}</div>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 font-semibold text-gray-900 dark:text-white">Rs. {{ number_format((float) $b->total_amount) }}
                            @if($b->rider_collection_amount !== null)
                                <p class="mt-1 text-xs text-teal-700 dark:text-teal-300">{{ __('pos.fulfill_rider_cash') }}: Rs. {{ number_format(\App\Models\PosRider::remainingAmount($b), 2) }}</p>
                                @foreach($b->items->where('fulfillment', 'delivery')->where('skip_kitchen', false) as $deliveryItem)
                                    <p class="text-xs text-gray-600 dark:text-gray-300">{{ (float) $deliveryItem->quantity }} × {{ $deliveryItem->item_name }}</p>
                                @endforeach
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if($b->payment_method === 'cash')
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400">{{ __('pos.cash_word') }}</span>
                            @else
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300">{{ \App\Support\PosPaymentLabels::label($b->payment_method) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <form method="POST" action="{{ route('pos.deliveries.assign', $b->id) }}" class="space-y-1">
                                @csrf
                                <select name="rider_id" onchange="this.form.submit()" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1 focus:ring-purple-500 focus:border-purple-500">
                                    <option value="">{{ __('pos.no_rider_opt') }}</option>
                                    {{-- Task 1104: same suggestion order + hint suffix as the main table. --}}
                                    @foreach($ridersPicker as $r)
                                    @if($r->is_active)
                                    <option value="{{ $r->id }}">{{ $r->name }}{{ $riderOptionSuffix[$r->id] ?? '' }}</option>
                                    @endif
                                    @endforeach
                                </select>
                                <label class="flex items-center gap-1 text-[10px] text-gray-500 dark:text-gray-400 cursor-pointer select-none">
                                    <input type="checkbox" name="print_receipt" value="1" {{ ($company->delivery_receipt_print_on_assign ?? false) ? 'checked' : '' }} class="w-3.5 h-3.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500">
                                    <span>{{ __('pos.receipt_print') }}</span>
                                </label>
                            </form>
                        </td>
                        <td class="px-4 py-3">
                            {{-- Halka (gray) chip — purana bill koi demand nahi kar raha (Task 524). --}}
                            <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400">{{ __('pos.del_status_unassigned') }}</span>
                        </td>
                        {{-- Task 774: Delivered button for old unassigned bills too --}}
                        <td class="px-4 py-3 text-right">
                            <form method="POST" action="{{ route('pos.deliveries.status', $b->id) }}" class="inline"
                                  onsubmit="return confirm({{ Js::from(__('pos.del_mark_delivered_confirm')) }});">
                                @csrf<input type="hidden" name="delivery_status" value="delivered">
                                <button type="submit" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-900/20 hover:bg-emerald-100 dark:hover:bg-emerald-900/40 transition">{{ __('pos.delivered_word') }}</button>
                            </form>
                        </td>
                    </tr>
                    @endforeach
                    <tr id="del-old-search-empty" style="display:none"><td colspan="7" class="px-4 py-6 text-center text-sm text-gray-400">{{ __('pos.del_no_match') }}</td></tr>
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- ── Returned + wastage choice modal (Task 586) ─────────────────────────
         One shared modal for single-bill Returned AND bulk All Returned.
         Marking returned auto-creates the FULL return bill (credit note); the
         wastage choice decides whether stock goes back into inventory. --}}
    <template x-teleport="body">
        <div x-show="retBill !== null || retBulk !== null" x-cloak
             @keydown.escape.window="retBill = null; retBulk = null"
             class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/50" @click="retBill = null; retBulk = null"></div>
            <div class="relative bg-white dark:bg-gray-900 rounded-xl shadow-xl border border-gray-200 dark:border-gray-700 w-full max-w-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">{{ __('pos.return_mark_title') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">
                    <span x-show="retBill !== null">{{ __('pos.confirm_mark_returned') }}</span>
                    <span x-show="retBulk !== null" x-text="{{ Js::from(__('pos.confirm_all_returned', ['count' => ':count'])) }}.replace(':count', retCount)"></span>
                </p>
                <form method="POST"
                      :action="retBulk !== null
                          ? '{{ url('/pos/deliveries/rider') }}/' + retBulk + '/bulk-status'
                          : '{{ url('/pos/deliveries') }}/' + retBill + '/status'">
                    @csrf
                    <input type="hidden" name="delivery_status" value="returned">
                    <p class="text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('pos.return_wastage_q') }}</p>
                    <div class="space-y-1.5 mb-3">
                        <label class="flex items-start gap-2.5 p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800/60 cursor-pointer">
                            <input type="radio" name="wastage" value="0" checked class="mt-0.5 border-gray-300 text-purple-600 focus:ring-purple-500">
                            <span class="text-xs text-gray-700 dark:text-gray-300">{{ __('pos.return_opt_restock') }}</span>
                        </label>
                        <label class="flex items-start gap-2.5 p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800/60 cursor-pointer">
                            <input type="radio" name="wastage" value="1" class="mt-0.5 border-gray-300 text-amber-600 focus:ring-amber-500">
                            <span class="text-xs text-gray-700 dark:text-gray-300">{{ __('pos.return_opt_wastage') }}</span>
                        </label>
                    </div>
                    <p class="text-[11px] text-gray-400 mb-4">{{ __('pos.return_auto_note') }}</p>
                    <div class="flex gap-2 justify-end">
                        <button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 transition"
                                @click="retBill = null; retBulk = null">{{ __('pos.cancel') }}</button>
                        <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-red-600 text-white hover:bg-red-700 transition">{{ __('pos.return_mark_btn') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    {{-- ── Task 1105: customer pin + public track link modals ─────────────────
         One nested Alpine component; row buttons talk to it via window events
         ($dispatch('tn-loc-open' / 'tn-share-open')). Mini map = same Carto
         Voyager tiles + PK maxBounds conventions as the rider tracking page. --}}
    @if(!empty($custLocReady))
    <div x-data="tnCustLoc()" @tn-loc-open.window="openLoc($event.detail)" @tn-share-open.window="openShare($event.detail)">
        {{-- Locate modal --}}
        <div x-show="locOpen" x-cloak @keydown.escape.window="locOpen = false" class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/50" @click="locOpen = false"></div>
            <div class="relative bg-white dark:bg-gray-900 rounded-xl shadow-xl border border-gray-200 dark:border-gray-700 w-full max-w-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1" x-text="{{ Js::from(__('pos.cl_modal_title', ['invoice' => ':invoice'])) }}.replace(':invoice', locInvoice)"></h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">{{ __('pos.cl_paste_hint') }}</p>
                <p x-show="remembered" x-cloak class="text-[11px] font-semibold text-emerald-600 dark:text-emerald-400 mb-2">{{ __('pos.cl_remembered_note') }}</p>
                <div x-show="savedPlaces.length" x-cloak class="mb-2">
                    <div class="text-[11px] font-semibold text-gray-600 dark:text-gray-300 mb-1">{{ __('pos.cl_saved_places') }}</div>
                    <div class="flex gap-1.5 overflow-x-auto pb-1">
                        <template x-for="place in savedPlaces" :key="place.id">
                            <button type="button" @click="chooseSavedPlace(place)"
                                    class="flex-shrink-0 px-2 py-1 rounded-lg border text-[11px] font-semibold"
                                    :class="selectedPlaceId === place.id ? 'border-purple-500 bg-purple-50 dark:bg-purple-900/20 text-purple-700 dark:text-purple-300' : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300'"
                                    x-text="place.label || placeTypeLabel(place.type)"></button>
                        </template>
                    </div>
                </div>
                <div class="flex gap-2 mb-2">
                    <input type="text" x-model="pasteText" @keydown.enter.prevent="resolvePaste()"
                           placeholder="{{ __('pos.cl_paste_ph') }}"
                           autocomplete="off" name="cl_paste_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1.5 focus:ring-purple-500 focus:border-purple-500">
                    <button type="button" @click="resolvePaste()"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-purple-600 text-white hover:bg-purple-700 transition"
                            x-text="resolving ? '…' : {{ Js::from(__('pos.cl_resolve_btn')) }}"></button>
                </div>
                <div id="cl-map" style="height: 260px;" class="rounded-lg border border-gray-200 dark:border-gray-700 mb-2 z-0"></div>
                <div class="grid grid-cols-2 gap-2 mb-2">
                    <select x-model="placeType" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1.5">
                        <option value="home">{{ __('pos.place_type_home') }}</option>
                        <option value="business">{{ __('pos.place_type_business') }}</option>
                        <option value="other">{{ __('pos.place_type_other') }}</option>
                    </select>
                    <input type="text" x-model="placeLabel" maxlength="80" placeholder="{{ __('pos.place_label') }}"
                           autocomplete="off" name="cl_label_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1.5">
                </div>
                <p class="text-[11px] mb-3 min-h-[14px]" :class="msgErr ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400'" x-text="msg"></p>
                <div class="flex gap-2 justify-end">
                    <button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 transition" @click="locOpen = false">{{ __('pos.cancel') }}</button>
                    <button type="button" :disabled="!pin || saving"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-emerald-600 text-white hover:bg-emerald-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                            @click="saveLoc()">{{ __('pos.cl_save_btn') }}</button>
                </div>
            </div>
        </div>
        {{-- Track-link share modal --}}
        <div x-show="shareOpen" x-cloak @keydown.escape.window="closeShare()" class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/50" @click="closeShare()"></div>
            <div class="relative bg-white dark:bg-gray-900 rounded-xl shadow-xl border border-gray-200 dark:border-gray-700 w-full max-w-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">{{ __('pos.cl_share_title') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.cl_share_hint') }}</p>
                <template x-if="shareLoading"><p class="text-xs text-gray-400 mb-3">…</p></template>
                <template x-if="!shareLoading && shareUrl">
                    <div>
                        <input type="text" readonly :value="shareUrl" @click="$event.target.select()"
                               class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs py-1.5 mb-3">
                        <div class="flex gap-2 justify-end">
                            <button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 transition" @click="copyShare()">{{ __('pos.cl_copy_btn') }}</button>
                            <button type="button" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-emerald-600 text-white hover:bg-emerald-700 transition" @click="waShare()">{{ __('pos.cl_whatsapp_btn') }}</button>
                        </div>
                    </div>
                </template>
                <p class="text-[11px] mt-2 min-h-[14px]" :class="shareErr ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400'" x-text="shareMsg"></p>
            </div>
        </div>
    </div>
    @endif
</div>
<script>
(function () {
    var inp = document.getElementById('del-search');
    if (!inp) return;
    var emptyRow = document.getElementById('del-search-empty');
    var cnt = document.getElementById('del-count');
    var oldHits = document.getElementById('del-old-hits');
    var oldEmpty = document.getElementById('del-old-search-empty');
    inp.addEventListener('input', function () {
        var q = inp.value.trim().toLowerCase(), shown = 0;
        var digits = /^[+\d\s().-]+$/.test(q) ? q.replace(/\D/g, '') : '';
        function matches(tr) {
            return !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1 ||
                (window.TNPosPhone ? window.TNPosPhone.matches(tr.getAttribute('data-phone'), q) : (digits.length >= 3 && (tr.getAttribute('data-phone') || '').replace(/\D/g, '').indexOf(digits) !== -1));
        }
        document.querySelectorAll('tr[data-delrow]').forEach(function (tr) {
            var hit = matches(tr);
            tr.style.display = hit ? '' : 'none';
            if (hit) shown++;
        });
        if (emptyRow) emptyRow.style.display = shown === 0 ? '' : 'none';
        if (cnt) cnt.textContent = shown;
        // Task 536: purani-deliveries section ke rows bhi filter hon. Alag counter —
        // main #del-count purane matches se inflate NAHIN hota. Match milne par
        // section Alpine event se auto-khul jata hai aur header par match-ginti chip.
        var oldRows = document.querySelectorAll('tr[data-oldrow]'), oldShown = 0;
        oldRows.forEach(function (tr) {
            var hit = matches(tr);
            tr.style.display = hit ? '' : 'none';
            if (hit) oldShown++;
        });
        if (oldRows.length) {
            if (oldHits) {
                oldHits.style.display = q ? '' : 'none';
                oldHits.textContent = q ? ('\u2192 ' + oldShown) : '';
            }
            if (oldEmpty) oldEmpty.style.display = (q && oldShown === 0) ? '' : 'none';
            if (q && oldShown > 0) window.dispatchEvent(new CustomEvent('tn-open-olddel'));
        }
    });
})();
</script>
@if(!empty($custLocReady))
<script>
// ── Task 1105: customer pin + track link component ──────────────────────────
// Relative fetch URLs only — route() would bake https into plain-http dev.
window.tnShopPin = @js(!empty($shopPin) ? [(float) $shopPin['lat'], (float) $shopPin['lng']] : null);
function tnCustLoc() {
    return {
        locOpen: false, shareOpen: false, billId: null, locInvoice: '',
        pasteText: '', resolving: false, saving: false, msg: '', msgErr: false,
        remembered: false, pin: null, map: null, marker: null,
        savedPlaces: [], selectedPlaceId: null, placeType: 'home', placeLabel: '',
        shareVersion: 0, shareUrl: '', shareWaText: '', sharePhone: '', shareLoading: false, shareMsg: '', shareErr: false,

        csrf() {
            var m = document.querySelector('meta[name="csrf-token"]');
            return m ? m.content : '';
        },

        openLoc(d) {
            this.billId = d.id;
            this.locInvoice = d.invoice || ('#' + d.id);
            this.pasteText = '';
            this.msg = ''; this.msgErr = false;
            this.remembered = (d.lat == null && d.rlat != null);
            this.savedPlaces = Array.isArray(d.places) ? d.places : [];
            this.selectedPlaceId = null;
            this.placeType = 'home';
            this.placeLabel = '';
            this.locOpen = true;
            this.$nextTick(() => this.initMap(d));
        },

        placeTypeLabel(type) {
            if (type === 'home') return @js(__('pos.place_type_home'));
            if (type === 'business') return @js(__('pos.place_type_business'));
            return @js(__('pos.place_type_other'));
        },

        chooseSavedPlace(place) {
            this.selectedPlaceId = place.id;
            this.placeType = place.type || 'other';
            this.placeLabel = place.label || '';
            this.setPin(place.lat, place.lng, true);
            this.map.setView([place.lat, place.lng], 17);
        },

        initMap(d) {
            var shopPin = window.tnShopPin || null;
            var start = (d.lat != null) ? [d.lat, d.lng]
                : (d.rlat != null) ? [d.rlat, d.rlng]
                : (shopPin || [31.5204, 74.3587]);
            if (!this.map) {
                this.map = L.map('cl-map', {
                    // The map is inside a scrollable delivery workflow; wheel
                    // scrolling must not be captured as map zoom.
                    scrollWheelZoom: false,
                    maxBounds: [[22.8, 60.4], [37.5, 77.6]],
                    maxBoundsViscosity: 1.0,
                    minZoom: 5
                });
                L.tileLayer('https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap &middot; &copy; CARTO'
                }).addTo(this.map);
                this.map.on('click', (e) => this.setPin(e.latlng.lat, e.latlng.lng, false));
            }
            if (this.marker) { this.map.removeLayer(this.marker); this.marker = null; }
            this.pin = null;
            this.map.setView(start, (d.lat != null || d.rlat != null) ? 16 : (shopPin ? 14 : 12));
            // Modal was display:none at L.map() time — recalc tiles once visible.
            setTimeout(() => this.map.invalidateSize(), 150);
            if (d.lat != null) this.setPin(d.lat, d.lng, false);
            else if (d.rlat != null) this.setPin(d.rlat, d.rlng, false);
        },

        setPin(lat, lng, fromSaved) {
            if (!fromSaved) this.selectedPlaceId = null;
            this.pin = { lat: lat, lng: lng };
            if (!this.marker) {
                this.marker = L.marker([lat, lng], { draggable: true }).addTo(this.map);
                this.marker.on('dragend', () => {
                    var p = this.marker.getLatLng();
                    this.pin = { lat: p.lat, lng: p.lng };
                    this.selectedPlaceId = null;
                });
            } else {
                this.marker.setLatLng([lat, lng]);
            }
        },

        // "31.5204, 74.3587" style pasted coordinates (PK bounds).
        parseLatLng(text) {
            var m = (text || '').trim().match(/^(-?\d{1,2}(?:\.\d+)?)[,\s]+(-?\d{1,3}(?:\.\d+)?)$/);
            if (!m) return null;
            var lat = parseFloat(m[1]), lng = parseFloat(m[2]);
            if (lat < 22.8 || lat > 37.5 || lng < 60.4 || lng > 77.6) return null;
            return { lat: lat, lng: lng };
        },

        async resolvePaste() {
            var t = this.pasteText.trim();
            if (!t || this.resolving) return;
            this.msg = ''; this.msgErr = false;
            var ll = this.parseLatLng(t);
            if (ll) {
                this.setPin(ll.lat, ll.lng, false);
                this.map.setView([ll.lat, ll.lng], 16);
                return;
            }
            this.resolving = true;
            try {
                var resp = await fetch('/pos/deliveries/' + this.billId + '/customer-location', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': this.csrf(), 'Accept': 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ url: t, resolve_only: 1 })
                });
                var data = await resp.json().catch(() => ({}));
                if (resp.ok && data.ok) {
                    this.setPin(data.lat, data.lng, false);
                    this.map.setView([data.lat, data.lng], 16);
                } else {
                    this.msg = data.message || @js(__('pos.cl_resolve_fail'));
                    this.msgErr = true;
                }
            } catch (e) {
                this.msg = @js(__('pos.cl_resolve_fail'));
                this.msgErr = true;
            }
            this.resolving = false;
        },

        async saveLoc() {
            if (!this.pin || this.saving) return;
            this.saving = true;
            this.msg = ''; this.msgErr = false;
            try {
                var resp = await fetch('/pos/deliveries/' + this.billId + '/customer-location', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': this.csrf(), 'Accept': 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        lat: this.pin.lat,
                        lng: this.pin.lng,
                        saved_place_id: this.selectedPlaceId,
                        place_type: this.placeType,
                        place_label: this.placeLabel
                    })
                });
                var data = await resp.json().catch(() => ({}));
                if (resp.ok && data.ok) {
                    this.msg = @js(__('pos.cl_saved'));
                    // Server-rendered chips/buttons need a fresh render — same
                    // page-reload rhythm as every other board action (forms).
                    setTimeout(() => window.location.reload(), 600);
                    return;
                }
                this.msg = data.message || @js(__('pos.cl_save_fail'));
                this.msgErr = true;
            } catch (e) {
                this.msg = @js(__('pos.cl_save_fail'));
                this.msgErr = true;
            }
            this.saving = false;
        },

        closeShare() {
            ++this.shareVersion;
            this.shareOpen = false;
            this.shareLoading = false;
            this.shareUrl = ''; this.shareWaText = ''; this.sharePhone = '';
            this.shareMsg = ''; this.shareErr = false;
        },

        async openShare(d) {
            const version = ++this.shareVersion;
            this.shareOpen = true;
            this.shareLoading = true;
            this.shareUrl = ''; this.shareWaText = ''; this.sharePhone = '';
            this.shareMsg = ''; this.shareErr = false;
            try {
                var resp = await fetch('/pos/deliveries/' + d.id + '/track-link', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': this.csrf(), 'Accept': 'application/json' }
                });
                var data = await resp.json().catch(() => ({}));
                if (version !== this.shareVersion) return;
                if (resp.ok && data.ok && typeof data.url === 'string' && data.url.trim()) {
                    this.shareUrl = data.url;
                    this.shareWaText = data.wa_text || data.url;
                    this.sharePhone = data.phone || '';
                } else {
                    this.shareMsg = data.message || @js(__('pos.cl_link_fail'));
                    this.shareErr = true;
                }
            } catch (e) {
                if (version !== this.shareVersion) return;
                this.shareMsg = @js(__('pos.cl_link_fail'));
                this.shareErr = true;
            }
            this.shareLoading = false;
        },

        copyShare() {
            if (!this.shareUrl) return;
            const version = this.shareVersion;
            navigator.clipboard.writeText(this.shareUrl).then(() => {
                if (version !== this.shareVersion) return;
                this.shareMsg = @js(__('pos.cl_copied'));
                this.shareErr = false;
            });
        },

        waShare() {
            if (!this.shareUrl) return;
            // PK phone → wa.me digits: 0300… → 92300…; already-92 stays.
            var ph = (this.sharePhone || '').replace(/\D/g, '');
            if (ph.startsWith('0')) ph = '92' + ph.slice(1);
            else if (ph.length === 10 && ph.startsWith('3')) ph = '92' + ph;
            var base = ph.length >= 11 ? ('https://wa.me/' + ph) : 'https://wa.me/';
            window.open(base + '?text=' + encodeURIComponent(this.shareWaText), '_blank');
        }
    };
}

// ── ETA chip refresh poll (30s) — only while located bills are on screen ────
(function () {
    if (!document.querySelector('[data-eta-bill]')) return;
    var tpl = @js(__('pos.cl_eta_chip', ['km' => ':km', 'min' => ':min']));
    async function tick() {
        try {
            var r = await fetch('/pos/deliveries/eta/data', { headers: { 'Accept': 'application/json' } });
            if (!r.ok) return;
            var j = await r.json();
            if (!j.ok || !j.etas) return;
            document.querySelectorAll('[data-eta-bill]').forEach(function (el) {
                var e = j.etas[el.getAttribute('data-eta-bill')];
                if (e) {
                    el.textContent = tpl.replace(':km', e.km).replace(':min', e.min);
                    el.classList.remove('hidden');
                } else {
                    el.classList.add('hidden');
                }
            });
        } catch (e) { /* poll must never break the board */ }
    }
    setInterval(tick, 30000);
})();
</script>
@endif
@if($deliveryReceiptId = session('delivery_receipt_to_print'))
<script src="/js/pos-print-attempt.js?v=20260909"></script>
<script>
// Form submissions reload the board, so queue the requested receipt after the
// redirect. Match the sale screen: Desktop Agent first, auto-print iframe only
// when silent printing is unavailable.
(function () {
    var txnId = {{ (int) $deliveryReceiptId }};
    // One redirect-triggered print attempt owns one UUID. A network/5xx retry
    // reuses this payload; a later intentional action gets a fresh page/script.
    var payload = window.NestPosPrintAttempt.billPayload(txnId);
    var fallback = function () {
        var frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;width:1px;height:1px;opacity:0;pointer-events:none;border:0;left:-9999px;top:-9999px';
        frame.src = '/pos/transaction/' + txnId + '/receipt?auto_print=1';
        document.body.appendChild(frame);
        window.setTimeout(function () { frame.remove(); }, 180000);
    };
    if (!window.NestPosPrintAttempt.canDispatch(navigator.onLine)) {
        fallback();
        return;
    }
    window.NestPosPrintAttempt.run({
        payload: payload,
        retryDelay: 1200,
        send: function (samePayload) {
            return fetch('{{ route('pos.api.print-jobs') }}', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }}
                },
                body: JSON.stringify(samePayload)
            }).then(function (response) {
                if (!response.ok) {
                    return response.status >= 500
                        ? {}
                        : { definitiveFailure: true, retryable: false };
                }
                return response.json().catch(function () { return null; }).then(function (data) {
                    return (data && data.success) ? { accepted: true, data: data } : {};
                });
            });
        }
    }).then(function (decision) {
        if (decision.fallbackAllowed) fallback();
    });
})();
</script>
@endif
<script>
(() => {
    const mode = document.getElementById('delivery-detail-mode');
    if (!mode) return;

    const apply = () => {
        document.querySelectorAll('[data-del-detail]').forEach(section => {
            section.hidden = mode.value === 'brief';
        });
    };
    mode.addEventListener('change', apply);
    apply();
})();
</script>
</x-pos-layout>
