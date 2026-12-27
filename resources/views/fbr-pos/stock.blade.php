<x-fbr-pos-layout>
<div class="max-w-6xl mx-auto" x-data="stockPage()">
    @include('fbr-pos.partials.back-link')
    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('pos.stock_page_title') }}</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('pos.stock_page_sub') }}</p>
        </div>
        <div class="flex items-center gap-3">
            {{-- Stock tracking toggle --}}
            <form method="POST" action="{{ route('fbrpos.stock.toggle') }}">
                @csrf
                <input type="hidden" name="enabled" value="{{ $stockEnabled ? 0 : 1 }}">
                <button type="submit"
                        onclick="return confirm(@js($stockEnabled ? __('pos.stock_toggle_off_confirm') : __('pos.stock_toggle_on_confirm')))"
                        class="flex items-center gap-2 px-4 py-2 rounded-xl border-2 text-sm font-bold transition {{ $stockEnabled ? 'bg-green-50 border-green-400 text-green-700 dark:bg-green-900/20 dark:text-green-400' : 'bg-gray-50 border-gray-300 text-gray-500 dark:bg-gray-800 dark:border-gray-600' }}">
                    <span class="w-2.5 h-2.5 rounded-full {{ $stockEnabled ? 'bg-green-500' : 'bg-gray-400' }}"></span>
                    {{ $stockEnabled ? __('pos.stock_tracking_on') : __('pos.stock_tracking_off') }}
                </button>
            </form>
            @if($ledgerReady ?? false)
            <a href="{{ route('fbrpos.stock.returns') }}" class="flex items-center gap-1.5 px-4 py-2 rounded-xl border-2 border-gray-200 dark:border-gray-600 text-sm font-bold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700">
                ↩ {{ __('pos.sl_returns_link') }} <x-new-badge feature="fbr_purchase_returns" />
            </a>
            @endif
            <a href="{{ route('fbrpos.create') }}" class="text-sm text-blue-600 hover:underline">← {{ __('pos.stock_back_sale_screen') }}</a>
        </div>
    </div>

    @if(session('success'))<div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg mb-4">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg mb-4">{{ session('error') }}</div>@endif

    {{-- Per-branch stock (Task 1365): whose maal is on screen + the switcher.
         Renders nothing for a single-shop company. --}}
    @include('fbr-pos.partials.branch-bar')

    @if(!$stockEnabled)
    <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 text-amber-800 dark:text-amber-300 px-4 py-3 rounded-lg mb-5 text-sm">
        {{ __('pos.stock_off_notice') }}
    </div>
    @endif

    <section class="mb-5 rounded-xl border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-900/15 p-4">
        <h2 class="text-sm font-bold text-blue-900 dark:text-blue-200">{{ __('pos.fbr_stock_check_title') }}</h2>
        <p class="mt-1 text-sm leading-relaxed text-blue-800 dark:text-blue-300">{{ __('pos.fbr_stock_check_notice') }}</p>
    </section>

    {{-- Stat tiles --}}
    <div class="grid grid-cols-3 {{ ($ledgerReady ?? false) ? 'lg:grid-cols-4' : '' }} gap-3 mb-6">
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow p-4">
            <p class="text-xs font-bold uppercase tracking-wider text-gray-400">{{ __('pos.stock_tile_products') }}</p>
            <p class="text-2xl font-extrabold text-gray-900 dark:text-white mt-1">{{ $rows->count() }}</p>
        </div>
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow p-4 border-l-4 {{ $lowStock->count() > 0 ? 'border-amber-500' : 'border-gray-200 dark:border-gray-700' }}">
            <p class="text-xs font-bold uppercase tracking-wider text-gray-400">{{ __('pos.stock_tile_low') }}</p>
            <p class="text-2xl font-extrabold {{ $lowStock->count() > 0 ? 'text-amber-600' : 'text-gray-900 dark:text-white' }} mt-1">{{ $lowStock->count() }}</p>
        </div>
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow p-4 border-l-4 {{ $negative->count() > 0 ? 'border-red-500' : 'border-gray-200 dark:border-gray-700' }}">
            <p class="text-xs font-bold uppercase tracking-wider text-gray-400">{{ __('pos.stock_tile_minus') }}</p>
            <p class="text-2xl font-extrabold {{ $negative->count() > 0 ? 'text-red-600' : 'text-gray-900 dark:text-white' }} mt-1">{{ $negative->count() }}</p>
        </div>
        @if($ledgerReady ?? false)
        {{-- Distributor payable (Task 1580) — the ONE number the owner asks for:
             sum of every supplier's positive balance (advances shown apart). --}}
        <a href="#suppliers" class="col-span-3 lg:col-span-1 bg-white dark:bg-gray-800 rounded-xl shadow p-4 border-l-4 {{ $ledgerTotals['payable'] > 0 ? 'border-purple-500' : 'border-gray-200 dark:border-gray-700' }} block">
            <p class="text-xs font-bold uppercase tracking-wider text-gray-400 flex items-center gap-1.5">{{ __('pos.sl_tile_payable') }} <x-new-badge feature="fbr_supplier_ledger" /></p>
            <p class="text-2xl font-extrabold {{ $ledgerTotals['payable'] > 0 ? 'text-purple-700 dark:text-purple-300' : 'text-gray-900 dark:text-white' }} mt-1">Rs {{ number_format($ledgerTotals['payable'], 0) }}</p>
            <p class="text-[11px] text-gray-400 mt-0.5">
                {{ __('pos.sl_tile_suppliers_due', ['n' => $ledgerTotals['suppliers_due']]) }}
                @if($ledgerTotals['advance'] > 0) · {{ __('pos.sl_tile_advance', ['amount' => number_format($ledgerTotals['advance'], 0)]) }} @endif
            </p>
        </a>
        @endif
    </div>

    {{-- Low stock alert list --}}
    @if($lowStock->isNotEmpty())
    <div class="bg-amber-50 dark:bg-amber-900/10 border border-amber-200 dark:border-amber-800 rounded-xl p-4 mb-6">
        <h3 class="font-bold text-amber-800 dark:text-amber-300 mb-2 flex items-center gap-2">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.74-2.991l-7-12a2 2 0 00-3.48 0l-7 12A2 2 0 005 19z"/></svg>
            {{ __('pos.stock_low_title') }}
        </h3>
        <div class="flex flex-wrap gap-2">
            @foreach($lowStock as $r)
            <span class="px-3 py-1.5 rounded-lg bg-white dark:bg-gray-800 border border-amber-300 dark:border-amber-700 text-sm">
                <strong class="text-gray-900 dark:text-white">{{ $r->name }}</strong>
                <span class="text-amber-700 dark:text-amber-400 font-bold ml-1">{{ rtrim(rtrim(number_format($r->quantity, 3), '0'), '.') }} {{ $r->uom }}</span>
                <span class="text-gray-400 text-xs">({{ __('pos.stock_min_prefix') }} {{ rtrim(rtrim(number_format($r->min_stock_level, 3), '0'), '.') }})</span>
            </span>
            @endforeach
        </div>
    </div>
    @endif

    <div class="grid lg:grid-cols-2 gap-6 mb-6">
        {{-- Purchase entry --}}
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow p-5">
            <h3 class="font-bold text-gray-900 dark:text-white mb-3">{{ __('pos.stock_purchase_heading') }}</h3>
            <form method="POST" action="{{ route('fbrpos.stock.purchase') }}" @submit="if (!purchaseRows.length) $event.preventDefault()">
                @csrf
                <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_supplier_optional_lbl') }}</label>
                <div class="grid grid-cols-5 gap-2 mb-3">
                <select name="supplier_id" x-model="purSupplier" class="col-span-3 w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    <option value="">{{ __('pos.stock_no_supplier_option') }}</option>
                    @foreach($suppliers as $s)
                    @if($s->is_active)
                    <option value="{{ $s->id }}">{{ $s->name }}{{ $s->city ? ' (' . $s->city . ')' : '' }}</option>
                    @endif
                    @endforeach
                </select>
                @if($ledgerReady ?? false)
                {{-- Distributor's own bill number (Task 1580) — the reference the
                     rep quotes when reconciling; free text, printed on the statement. --}}
                <input type="text" name="supplier_invoice_no" maxlength="60" placeholder="{{ __('pos.sl_invoice_no_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="col-span-2 w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                @endif
                </div>

                @if($multiBranch ?? false)
                {{-- Per-branch stock (Task 1365): received maal has to land in ONE
                     shop, so a multi-branch company must say which. Defaults to the
                     branch being viewed; on the "sab branches" view nothing is
                     pre-picked and the controller refuses a blank choice. --}}
                <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_lands_in_branch') }}</label>
                <select name="branch_id" required class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 mb-3">
                    <option value="">{{ __('pos.branch_select') }}</option>
                    @foreach($branches as $b)
                    <option value="{{ $b->id }}" {{ (int) ($activeBranchId ?? 0) === (int) $b->id ? 'selected' : '' }}>{{ $b->name }}</option>
                    @endforeach
                </select>
                @endif

                <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_add_product_lbl') }}</label>
                <div class="relative mb-3">
                    <input type="text" x-model="prodSearch" @input="searchProducts()" @keydown.enter.prevent="pickFirst()"
                           placeholder="{{ __('pos.ph_stock_search') }}" autocomplete="off" name="stock_prod_search_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    <div x-show="prodResults.length > 0" x-cloak class="absolute z-20 mt-1 w-full bg-white dark:bg-gray-800 border dark:border-gray-600 rounded-lg shadow-lg max-h-52 overflow-y-auto">
                        <template x-for="p in prodResults" :key="p.id">
                            <button type="button" @click="addRow(p)" class="w-full text-left px-3 py-2 text-sm hover:bg-blue-50 dark:hover:bg-gray-700 dark:text-white border-b dark:border-gray-700 last:border-0">
                                <span x-text="p.name" class="font-semibold"></span>
                                <span class="text-xs text-gray-400 ml-1" x-text="p.sku ? '· ' + p.sku : ''"></span>
                                <span class="text-xs text-gray-400 ml-1" x-text="'· ' + p.uom"></span>
                            </button>
                        </template>
                    </div>
                </div>

                <template x-for="(row, i) in purchaseRows" :key="row.product_id">
                    <div class="mb-2 bg-gray-50 dark:bg-gray-700/50 rounded-lg px-3 py-2">
                    <div class="flex items-center gap-2">
                        <input type="hidden" :name="`items[${i}][product_id]`" :value="row.product_id">
                        <span class="flex-1 text-sm font-semibold text-gray-900 dark:text-white truncate" x-text="row.name"></span>
                        <input type="number" :name="`items[${i}][quantity]`" x-model="row.quantity" step="0.001" min="0.001" required
                               :placeholder="@js(__('pos.stock_qty_ph')) + ' (' + row.uom + ')'" class="w-24 border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <input type="number" :name="`items[${i}][unit_price]`" x-model="row.unit_price" step="0.01" min="0" required
                               placeholder="{{ __('pos.stock_kharid_rate_ph') }}" class="w-28 border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <button type="button" @click="purchaseRows.splice(i, 1)" class="text-red-500 hover:text-red-700 font-bold px-1">&times;</button>
                    </div>
                    @if($ledgerReady ?? false)
                    {{-- Scheme / bonus + trade discount (Task 1580). "10+1" = qty 10,
                         bonus 1: the free strip enters stock at zero cost and the
                         line's net cost is spread across all 11 units. --}}
                    <div class="flex items-center gap-2 mt-2 pt-2 border-t border-gray-200 dark:border-gray-600 text-xs">
                        <label class="flex items-center gap-1 text-gray-500 dark:text-gray-400">
                            <span class="font-bold uppercase tracking-wider text-[10px]">{{ __('pos.sl_bonus_lbl') }}</span>
                            <input type="number" :name="`items[${i}][bonus_qty]`" x-model="row.bonus_qty" step="0.001" min="0" placeholder="0"
                                   class="w-16 border rounded px-2 py-1 text-xs dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        </label>
                        <label class="flex items-center gap-1 text-gray-500 dark:text-gray-400">
                            <span class="font-bold uppercase tracking-wider text-[10px]">{{ __('pos.sl_disc_pct_lbl') }}</span>
                            <input type="number" :name="`items[${i}][discount_pct]`" x-model="row.discount_pct" step="0.01" min="0" max="100" placeholder="0"
                                   class="w-16 border rounded px-2 py-1 text-xs dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        </label>
                        <span class="ml-auto text-gray-500 dark:text-gray-400 whitespace-nowrap">
                            <span x-show="rowUnits(row) > 0 && rowNet(row) > 0" x-cloak>
                                {{ __('pos.sl_row_net_cost') }} <strong class="text-gray-800 dark:text-gray-100" x-text="'Rs ' + fmt2(rowUnitCost(row))"></strong> /<span x-text="row.uom"></span>
                            </span>
                        </span>
                    </div>
                    @endif
                    @if($batchTracking ?? false)
                    {{-- 💊 Pharmacy Mode (Task 1558): batch identity rides along
                         with the goods. Leaving all three blank still receives
                         the maal — it just lands on the untracked remainder and
                         gets no expiry control, which is a real pharmacy case
                         (loose items, non-medicine sundries). --}}
                    <div class="flex items-center gap-2 mt-2 pt-2 border-t border-gray-200 dark:border-gray-600">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400 shrink-0">💊</span>
                        <input type="text" :name="`items[${i}][batch_number]`" x-model="row.batch_number" maxlength="60" autocomplete="off"
                               placeholder="{{ __('pos.ph_col_batch') }}" class="flex-1 min-w-0 border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <input type="text" :name="`items[${i}][expiry_date]`" x-model="row.expiry_date" maxlength="20" autocomplete="off"
                               placeholder="{{ __('pos.ph_expiry_ph') }}" class="w-32 border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <input type="number" :name="`items[${i}][retail_price]`" x-model="row.retail_price" step="0.01" min="0"
                               placeholder="{{ __('pos.ph_col_retail') }}" class="w-28 border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    </div>
                    @endif
                    </div>
                </template>
                @if($batchTracking ?? false)
                <p class="text-[11px] text-gray-400 mb-2">{{ __('pos.ph_expiry_hint') }}</p>
                @endif

                @if($ledgerReady ?? false)
                <div x-show="purchaseRows.length > 0" x-cloak class="mt-3 rounded-lg border border-purple-200 dark:border-purple-800 bg-purple-50/60 dark:bg-purple-900/10 p-3 text-sm space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-gray-600 dark:text-gray-300">{{ __('pos.sl_gross_total') }}</span>
                        <span class="font-semibold text-gray-900 dark:text-white" x-text="'Rs ' + fmt2(purchaseGross())"></span>
                    </div>
                    <div class="flex items-center justify-between gap-2" x-show="purchaseLineDisc() > 0">
                        <span class="text-gray-600 dark:text-gray-300">{{ __('pos.sl_line_discounts') }}</span>
                        <span class="font-semibold text-red-600" x-text="'- Rs ' + fmt2(purchaseLineDisc())"></span>
                    </div>
                    <label class="flex items-center justify-between gap-2">
                        <span class="text-gray-600 dark:text-gray-300">{{ __('pos.sl_invoice_discount_lbl') }}</span>
                        <input type="number" name="invoice_discount" x-model="invDiscount" step="0.01" min="0" placeholder="0"
                               class="w-28 border rounded px-2 py-1 text-sm text-right dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    </label>
                    <div class="flex items-center justify-between gap-2 border-t border-purple-200 dark:border-purple-800 pt-2">
                        <span class="font-bold text-gray-800 dark:text-gray-100">{{ __('pos.sl_net_payable') }}</span>
                        <span class="font-extrabold text-lg text-purple-700 dark:text-purple-300" x-text="'Rs ' + fmt2(purchaseNet())"></span>
                    </div>
                    {{-- Paid now: only meaningful against a named distributor; the
                         remainder is booked to that supplier's khata. --}}
                    <div x-show="purSupplier !== ''" x-cloak class="border-t border-purple-200 dark:border-purple-800 pt-2 space-y-2">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500 flex items-center gap-1.5">{{ __('pos.sl_paid_now_lbl') }} <x-new-badge feature="fbr_supplier_ledger" /></p>
                        <div class="grid grid-cols-3 gap-2">
                            <input type="number" name="paid_amount" x-model="paidAmount" step="0.01" min="0" :max="purchaseNet()" placeholder="{{ __('pos.sl_paid_amount_ph') }}"
                                   class="border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                            <select name="paid_method" class="border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                                <option value="cash">{{ __('pos.sl_method_cash') }}</option>
                                <option value="bank">{{ __('pos.sl_method_bank') }}</option>
                                <option value="online">{{ __('pos.sl_method_online') }}</option>
                                <option value="cheque">{{ __('pos.sl_method_cheque') }}</option>
                            </select>
                            <input type="text" name="paid_reference" maxlength="64" placeholder="{{ __('pos.sl_paid_ref_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                                   class="border rounded px-2 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        </div>
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <button type="button" @click="paidAmount = fmt2(purchaseNet())" class="text-blue-600 dark:text-blue-400 font-bold hover:underline">{{ __('pos.sl_pay_full') }}</button>
                            <span class="text-gray-600 dark:text-gray-300">{{ __('pos.sl_udhaar_remaining') }} <strong :class="purchaseDue() > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-green-700 dark:text-green-400'" x-text="'Rs ' + fmt2(purchaseDue())"></strong></span>
                        </div>
                    </div>
                </div>
                @endif

                <input type="text" name="notes" maxlength="300" placeholder="{{ __('pos.stock_note_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 mt-2 mb-3">

                <button type="submit" :disabled="purchaseRows.length === 0"
                        class="w-full py-2.5 rounded-lg bg-blue-600 text-white font-bold hover:bg-blue-700 disabled:opacity-40 disabled:cursor-not-allowed">
                    {{ __('pos.stock_receive_btn') }}
                </button>
            </form>
        </div>

        {{-- Suppliers --}}
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow p-5" id="suppliers">
            <h3 class="font-bold text-gray-900 dark:text-white mb-3 flex items-center gap-2">{{ __('pos.stock_suppliers_heading') }}
                @if($ledgerReady ?? false)<span class="text-xs font-normal text-gray-400">· {{ __('pos.sl_balances_hint') }}</span>@endif
            </h3>
            <form method="POST" action="{{ route('fbrpos.stock.supplier') }}" class="grid grid-cols-2 gap-2 mb-4">
                @csrf
                <input type="text" name="name" required maxlength="150" placeholder="{{ __('pos.stock_sup_name_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="col-span-2 border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <input type="text" name="phone" maxlength="30" placeholder="{{ __('pos.stock_sup_phone_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <input type="text" name="city" maxlength="80" placeholder="{{ __('pos.stock_sup_city_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <button type="submit" class="col-span-2 py-2 rounded-lg bg-gray-800 dark:bg-gray-600 text-white text-sm font-bold hover:bg-gray-900">{{ __('pos.stock_sup_add_btn') }}</button>
            </form>
            @if($suppliers->isEmpty())
                <p class="text-sm text-gray-400 text-center py-4">{{ __('pos.stock_no_suppliers') }}</p>
            @else
            <div class="max-h-64 overflow-y-auto divide-y dark:divide-gray-700">
                @foreach($suppliers as $s)
                <div class="py-2 text-sm" x-data="{ editSup: false }">
                    <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1" x-show="!editSup">
                        <div class="min-w-0 {{ $s->is_active ? '' : 'opacity-60' }}">
                            <p class="font-semibold text-gray-900 dark:text-white truncate">
                                {{ $s->name }}
                                @unless($s->is_active)
                                <span class="ml-1 align-middle text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-gray-200 dark:bg-gray-600 text-gray-600 dark:text-gray-300">{{ __('pos.stock_sup_inactive') }}</span>
                                @endunless
                            </p>
                            <p class="text-xs text-gray-400">{{ $s->phone ?: '' }}{{ $s->city ? ($s->phone ? ' · ' : '') . $s->city : '' }}</p>
                            @if($ledgerReady ?? false)
                            @php $sb = $supplierBalances->get($s->id); $sbal = $sb ? (float) $sb->balance : 0.0; @endphp
                            <p class="text-xs mt-0.5">
                                @if($sbal > 0.004)
                                <span class="font-bold text-amber-700 dark:text-amber-400">{{ __('pos.sl_baqaya') }} Rs {{ number_format($sbal, 2) }}</span>
                                @elseif($sbal < -0.004)
                                <span class="font-bold text-green-700 dark:text-green-400">{{ __('pos.sl_advance') }} Rs {{ number_format(abs($sbal), 2) }}</span>
                                @else
                                <span class="text-gray-400">{{ __('pos.sl_settled') }}</span>
                                @endif
                                @if($sb && $sb->billed > 0)
                                <span class="text-gray-400"> · {{ __('pos.sl_billed_short') }} {{ number_format($sb->billed, 0) }} · {{ __('pos.sl_paid_short') }} {{ number_format($sb->paid, 0) }}@if($sb->returned + $sb->credited > 0) · {{ __('pos.sl_credit_short') }} {{ number_format($sb->returned + $sb->credited, 0) }}@endif</span>
                                @endif
                            </p>
                            @endif
                        </div>
                        <div class="flex items-center gap-1 shrink-0">
                            @if($ledgerReady ?? false)
                            <a href="{{ route('fbrpos.stock.supplier.statement', $s->id) }}"
                               class="px-2.5 py-1.5 rounded-lg text-xs font-bold text-purple-700 dark:text-purple-300 hover:bg-purple-50 dark:hover:bg-gray-700">{{ __('pos.sl_statement_btn') }}</a>
                            @if($s->is_active)
                            <button type="button" @click="openPay({{ (int) $s->id }}, @js($s->name), {{ json_encode(round($sbal, 2)) }})"
                                    class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-purple-600 text-white hover:bg-purple-700">{{ __('pos.sl_pay_btn') }}</button>
                            @endif
                            @endif
                            @if($s->is_active)
                            <button type="button" @click="editSup = true"
                                    class="px-2.5 py-1.5 rounded-lg text-xs font-bold text-blue-600 dark:text-blue-400 hover:bg-blue-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_edit') }}</button>
                            @if($s->purchase_orders_count > 0 || ($supplierLedgerCounts[$s->id] ?? 0) > 0)
                            <form method="POST" action="{{ route('fbrpos.stock.supplier.delete', $s->id) }}"
                                  onsubmit="return confirm(@js(__('pos.stock_sup_deact_confirm')))">
                                @csrf
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold text-amber-600 dark:text-amber-400 hover:bg-amber-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_deactivate') }}</button>
                            </form>
                            @else
                            <form method="POST" action="{{ route('fbrpos.stock.supplier.delete', $s->id) }}"
                                  onsubmit="return confirm(@js(__('pos.stock_sup_del_confirm')))">
                                @csrf
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_delete') }}</button>
                            </form>
                            @endif
                            @else
                            <form method="POST" action="{{ route('fbrpos.stock.supplier.reactivate', $s->id) }}">
                                @csrf
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-bold text-green-600 dark:text-green-400 hover:bg-green-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_reactivate') }}</button>
                            </form>
                            @endif
                        </div>
                    </div>
                    <form method="POST" action="{{ route('fbrpos.stock.supplier.update', $s->id) }}" x-show="editSup" x-cloak class="grid grid-cols-2 gap-2 mt-1">
                        @csrf
                        <input type="text" name="name" value="{{ $s->name }}" required maxlength="150" placeholder="{{ __('pos.stock_sup_name_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               class="col-span-2 border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <input type="text" name="phone" value="{{ $s->phone }}" maxlength="30" placeholder="{{ __('pos.stock_sup_phone_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               class="border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <input type="text" name="city" value="{{ $s->city }}" maxlength="80" placeholder="{{ __('pos.stock_sup_city_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               class="border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        <div class="col-span-2 flex gap-2">
                            <button type="submit" class="flex-1 py-2 rounded-lg bg-blue-600 text-white text-xs font-bold hover:bg-blue-700">{{ __('pos.stock_sup_save') }}</button>
                            <button type="button" @click="editSup = false" class="flex-1 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_cancel') }}</button>
                        </div>
                    </form>
                </div>
                @endforeach
            </div>
            @endif
        </div>
    </div>

    {{-- Stock list --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow overflow-hidden mb-6">
        <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between gap-2 flex-wrap">
            <h3 class="font-bold text-gray-900 dark:text-white">{{ __('pos.stock_list_heading') }}</h3>
            <div class="relative w-full sm:w-64">
                <input type="text" x-model.debounce.200ms="stockFilter" placeholder="{{ __('pos.stock_list_search_ph') }}" autocomplete="off" name="stock_list_search_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="border rounded-lg px-3 py-1.5 pr-8 text-sm w-full dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <button type="button" x-show="stockFilter !== ''" x-cloak @click="stockFilter = ''; $el.previousElementSibling.value = ''"
                        class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 font-bold px-1 leading-none" aria-label="Clear">&times;</button>
            </div>
        </div>
        <div class="max-h-[480px] overflow-y-auto">
            <table class="w-full text-sm table-cards">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left sticky top-0">
                    <tr>
                        <th class="px-4 py-2">{{ __('pos.stock_col_product') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('pos.stock_col_stock') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('pos.stock_col_min_level') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('pos.stock_col_last_kharid') }}</th>
                        <th class="px-4 py-2 text-right"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $r)
                    <tr class="border-t dark:border-gray-700"
                        x-show="stockRowMatch('{{ strtolower(addslashes($r->name . ' ' . ($r->sku ?? '') . ' ' . ($r->barcode ?? ''))) }}')">
                        <td class="px-4 py-2">
                            <span class="font-semibold text-gray-900 dark:text-white">{{ $r->name }}</span>
                            <span class="text-xs text-gray-400 ml-1">{{ $r->sku ? '· ' . $r->sku : '' }}</span>
                        </td>
                        <td class="px-4 py-2 text-right font-bold {{ $r->quantity < 0 ? 'text-red-600' : ($r->min_stock_level > 0 && $r->quantity <= $r->min_stock_level ? 'text-amber-600' : 'text-gray-900 dark:text-white') }}">
                            {{ rtrim(rtrim(number_format($r->quantity, 3), '0'), '.') }} <span class="text-xs font-normal text-gray-400">{{ $r->uom }}</span>
                        </td>
                        <td class="px-4 py-2 text-right">
                            {{-- Task 1365: the alert level belongs to ONE shop's shelf.
                                 The all-branches view is a total, so editing here would
                                 have no single row to write — greyed out until a branch
                                 is picked (the controller refuses it too). --}}
                            <input type="number" value="{{ $r->min_stock_level > 0 ? rtrim(rtrim(number_format($r->min_stock_level, 3, '.', ''), '0'), '.') : '' }}"
                                   step="0.001" min="0" placeholder="—"
                                   @change="saveMinLevel({{ $r->product_id }}, $event.target)"
                                   @if($allBranches ?? false) disabled title="{{ __('pos.stock_edit_pick_branch') }}" @endif
                                   class="w-20 border rounded px-2 py-1 text-right text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 disabled:opacity-50 disabled:cursor-not-allowed">
                        </td>
                        <td class="px-4 py-2 text-right text-gray-500 dark:text-gray-400">{{ $r->last_purchase_price > 0 ? 'Rs ' . number_format($r->last_purchase_price, 2) : '—' }}</td>
                        <td class="px-4 py-2 text-right">
                            <span class="inline-flex items-center gap-1">
                                <button type="button" @click="openMov({{ $r->product_id }})"
                                        class="px-2.5 py-1 rounded-lg border border-gray-200 dark:border-gray-600 text-gray-600 dark:text-gray-300 text-xs font-bold hover:bg-gray-50 dark:hover:bg-gray-700">
                                    {{ __('pos.stock_mov_btn') }}
                                </button>
                                <button type="button" @click="openEdit({{ $r->product_id }})"
                                        class="px-2.5 py-1 rounded-lg border border-blue-200 dark:border-blue-800 text-blue-600 dark:text-blue-400 text-xs font-bold hover:bg-blue-50 dark:hover:bg-blue-900/20">
                                    {{ __('pos.stock_edit_btn') }}
                                </button>
                            </span>
                        </td>
                    </tr>
                    @endforeach
                    <tr x-show="stockNoMatch()" x-cloak>
                        <td colspan="5" class="px-4 py-8 text-center text-gray-400">{{ __('pos.stock_no_match') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    {{-- Stock item quick-edit modal (Task 416). Plain form POST → redirect
         back with flash, so the row, stat tiles and low-stock alerts all
         refresh from fresh server data after save. --}}
    <div x-show="editOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="editOpen = false">
        <div class="absolute inset-0 bg-black/50" @click="editOpen = false"></div>
        <div class="relative bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-md max-h-[90vh] overflow-y-auto">
            <form method="POST" action="{{ route('fbrpos.stock.item') }}" @submit="if (!confirmEditSubmit()) $event.preventDefault()">
                @csrf
                <input type="hidden" name="product_id" :value="edit.id">
                <input type="hidden" name="kharid_rate_orig" :value="edit.kharid_orig">
                <input type="hidden" name="quantity_orig" :value="edit.qty_orig">
                <div class="px-5 py-4 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between gap-2">
                    <div class="min-w-0">
                        <h3 class="font-bold text-gray-900 dark:text-white truncate" x-text="edit.name"></h3>
                        <p class="text-xs text-gray-400" x-text="edit.sku ? 'SKU: ' + edit.sku : ''"></p>
                    </div>
                    <button type="button" @click="editOpen = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-2xl leading-none font-bold px-1">&times;</button>
                </div>
                <div class="p-5 space-y-4">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_edit_sale_price') }}</label>
                            <input type="number" name="default_price" x-model="edit.price" step="0.01" min="0" required
                                   autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                                   class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.uom_label') }}</label>
                            @php
                                // One unit catalogue (PosUnitCatalog): business-category
                                // units first, "Baqi units" second. Passed by the controller;
                                // guard keeps any other render path alive.
                                $uomGroups = $uomGroups ?? \App\Services\PosUnitCatalog::groupsFor($company ?? null);
                                $uomKnown = array_merge(array_column($uomGroups['recommended'], 'code'), array_column($uomGroups['rest'], 'code'));
                            @endphp
                            <select name="uom" x-model="edit.uom"
                                    class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                                {{-- A stored unit the catalogue never listed stays selectable verbatim. --}}
                                <template x-if="edit.uom && !{{ \Illuminate\Support\Js::from($uomKnown) }}.includes(String(edit.uom).toUpperCase())"><option :value="edit.uom" x-text="edit.uom"></option></template>
                                @include('partials.pos-uom-options', ['uomGroups' => $uomGroups, 'uomSelected' => $uomGroups['default']])
                            </select>
                        </div>
                    </div>
                    {{-- Task 1365: sale price + unit are the same item everywhere, so
                         they stay editable on the all-branches view. Kharid rate and
                         the quantity correction sit on ONE branch's shelf — locked
                         until a branch is picked. --}}
                    @if($allBranches ?? false)
                    <div class="rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                        {{ __('pos.stock_edit_pick_branch') }}
                    </div>
                    @endif
                    <div>
                        <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_edit_kharid') }}</label>
                        <input type="number" name="kharid_rate" x-model="edit.kharid" step="0.01" min="0"
                               autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               @if($allBranches ?? false) disabled title="{{ __('pos.stock_edit_pick_branch') }}" @endif
                               class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 disabled:opacity-50 disabled:cursor-not-allowed">
                        <p class="text-xs text-amber-600 dark:text-amber-400 mt-1">{{ __('pos.stock_edit_kharid_note') }}</p>
                    </div>
                    <div class="rounded-lg bg-gray-50 dark:bg-gray-700/50 p-3">
                        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">{{ __('pos.stock_edit_current_qty') }}:
                            <strong class="text-gray-900 dark:text-white" x-text="edit.qty_orig + ' ' + edit.uom"></strong></p>
                        <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.stock_edit_correct_qty') }}</label>
                        <input type="number" name="new_quantity" x-model="edit.qty" step="0.001"
                               autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               @if($allBranches ?? false) disabled title="{{ __('pos.stock_edit_pick_branch') }}" @endif
                               class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 disabled:opacity-50 disabled:cursor-not-allowed mb-2">
                        <input type="text" name="qty_reason" maxlength="200" placeholder="{{ __('pos.stock_edit_qty_reason') }}"
                               autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                               @if($allBranches ?? false) disabled @endif
                               class="w-full border rounded-lg px-3 py-2 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600 disabled:opacity-50 disabled:cursor-not-allowed">
                        <p class="text-xs text-gray-400 mt-1">{{ __('pos.stock_edit_qty_note') }}</p>
                    </div>
                    <a :href="'{{ url('/fbr-pos/products') }}/' + edit.id + '/edit'" class="inline-block text-xs text-blue-600 dark:text-blue-400 hover:underline">{{ __('pos.stock_edit_full_link') }} →</a>
                </div>
                <div class="px-5 py-4 border-t border-gray-100 dark:border-gray-700 flex gap-2 justify-end">
                    <button type="button" @click="editOpen = false"
                            class="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-bold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_edit_cancel') }}</button>
                    <button type="submit"
                            class="px-5 py-2 rounded-lg bg-blue-600 text-white text-sm font-bold hover:bg-blue-700">{{ __('pos.stock_edit_save') }}</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Per-product stock movement history modal (Task 425). Read-only audit
         trail: purchases, sales, corrections (adjustment in/out) with the
         reason note, running balance and who did it. --}}
    <div x-show="movOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="movOpen = false">
        <div class="absolute inset-0 bg-black/50" @click="movOpen = false"></div>
        <div class="relative bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-2xl max-h-[90vh] flex flex-col">
            <div class="px-5 py-4 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <h3 class="font-bold text-gray-900 dark:text-white truncate">{{ __('pos.stock_mov_title') }} — <span x-text="movName"></span></h3>
                </div>
                <button type="button" @click="movOpen = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-2xl leading-none font-bold px-1">&times;</button>
            </div>
            {{-- Single-day filter (Task 465) — server-side, page 1 reload on change --}}
            <div class="px-5 py-2.5 border-b border-gray-100 dark:border-gray-700 flex items-center gap-2">
                <input type="date" x-model="movDate" @change="searchMovements()"
                       class="border rounded-lg px-3 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <button type="button" x-show="movDate !== ''" x-cloak
                        @click="movDate = ''; searchMovements()"
                        class="px-3 py-1.5 rounded-lg border border-gray-300 dark:border-gray-600 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_corr_clear_filters') }}</button>
            </div>
            <div class="overflow-y-auto flex-1">
                <p x-show="movLoading && movRows.length === 0" class="text-sm text-gray-400 text-center py-8">{{ __('pos.stock_mov_loading') }}</p>
                <p x-show="!movLoading && movRows.length === 0 && movDate === ''" x-cloak class="text-sm text-gray-400 text-center py-8 px-4">{{ __('pos.stock_mov_empty') }}</p>
                <p x-show="!movLoading && movRows.length === 0 && movDate !== ''" x-cloak class="text-sm text-gray-400 text-center py-8 px-4">{{ __('pos.stock_corr_no_results') }}</p>
                <table class="w-full text-sm" x-show="movRows.length > 0" x-cloak>
                    <thead class="bg-gray-50 dark:bg-gray-700 text-left sticky top-0">
                        <tr>
                            <th class="px-4 py-2">{{ __('pos.stock_mov_col_date') }}</th>
                            <th class="px-4 py-2">{{ __('pos.stock_mov_col_type') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('pos.stock_mov_col_qty') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('pos.stock_mov_col_balance') }}</th>
                            <th class="px-4 py-2">{{ __('pos.stock_mov_col_note') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="m in movRows" :key="m.id">
                            <tr class="border-t dark:border-gray-700 align-top">
                                <td class="px-4 py-2 whitespace-nowrap text-gray-700 dark:text-gray-300">
                                    <span x-text="m.date"></span>
                                    <span class="block text-xs text-gray-400" x-text="m.time"></span>
                                </td>
                                <td class="px-4 py-2">
                                    <span class="inline-block px-2 py-0.5 rounded text-xs font-bold"
                                          :class="m.in ? 'bg-green-50 text-green-700 dark:bg-green-900/20 dark:text-green-400' : 'bg-red-50 text-red-700 dark:bg-red-900/20 dark:text-red-400'"
                                          x-text="movTypeLabel(m.type)"></span>
                                    <span class="block text-xs text-gray-400 mt-0.5" x-show="m.ref" x-text="m.ref"></span>
                                </td>
                                <td class="px-4 py-2 text-right font-bold whitespace-nowrap"
                                    :class="m.in ? 'text-green-600' : 'text-red-600'"
                                    x-text="(m.in ? '+' : '\u2212') + m.qty"></td>
                                <td class="px-4 py-2 text-right text-gray-700 dark:text-gray-300 whitespace-nowrap" x-text="m.balance !== null ? m.balance : '\u2014'"></td>
                                <td class="px-4 py-2 text-gray-600 dark:text-gray-300">
                                    <span x-text="m.notes || ''"></span>
                                    <span class="block text-xs text-gray-400" x-show="m.by" x-text="m.by"></span>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3 border-t border-gray-100 dark:border-gray-700 text-center" x-show="movHasMore" x-cloak>
                <button type="button" @click="loadMoreMovements()" :disabled="movLoading"
                        class="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-bold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-50">
                    <span x-show="!movLoading">{{ __('pos.stock_mov_load_more') }}</span>
                    <span x-show="movLoading" x-cloak>{{ __('pos.stock_mov_loading') }}</span>
                </button>
            </div>
        </div>
    </div>

    {{-- Recent Corrections (Task 447) — company-wide adjustment_in/out
         movements across ALL products, newest first, so the shopkeeper can
         audit every manual stock change without opening products one by one. --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow overflow-hidden mb-6">
        <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-700 flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
                <h3 class="font-bold text-gray-900 dark:text-white">{{ __('pos.stock_corr_title') }}</h3>
                <p class="text-xs text-gray-400 mt-0.5">{{ __('pos.stock_corr_sub') }}</p>
            </div>
            {{-- Server-side filters (Task 459): product-name search + one calendar day --}}
            <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <input type="search" x-model="corrQ" @input.debounce.400ms="searchCorrections()"
                       placeholder="{{ __('pos.stock_corr_search_ph') }}" autocomplete="off" name="corr_search_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="border rounded-lg px-3 py-1.5 text-sm w-full sm:w-56 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <input type="date" x-model="corrDate" @change="searchCorrections()"
                       class="border rounded-lg px-3 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <button type="button" x-show="corrQ.trim() !== '' || corrDate !== ''" x-cloak
                        @click="corrQ = ''; corrDate = ''; searchCorrections()"
                        class="px-3 py-1.5 rounded-lg border border-gray-300 dark:border-gray-600 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_corr_clear_filters') }}</button>
            </div>
        </div>
        <p x-show="corrFailed && corrMatches()" role="alert" x-cloak class="text-sm text-center py-3">
            {{ __('pos.error_word') }}
            <button type="button" class="underline" @click="fetchCorrections(corrPage === 0)">{{ __('pos.retry_word') }}</button>
        </p>
        <p x-show="corrLoading && corrPage === 0" role="status" x-cloak class="text-sm text-center py-3">{{ __('pos.stock_mov_loading') }}</p>
        <p x-show="corrMatches() && !corrFailed && !corrLoading && corrections.length === 0 && !corrFiltering()" x-cloak class="text-sm text-gray-400 text-center py-6 px-4">{{ __('pos.stock_corr_empty') }}</p>
        <p x-show="corrMatches() && !corrFailed && !corrLoading && corrections.length === 0 && corrFiltering()" x-cloak class="text-sm text-gray-400 text-center py-6 px-4">{{ __('pos.stock_corr_no_results') }}</p>
        <table class="w-full text-sm table-cards" x-show="corrMatches() && corrections.length > 0">
            <thead class="bg-gray-50 dark:bg-gray-700 text-left">
                <tr>
                    <th class="px-4 py-2">{{ __('pos.stock_mov_col_date') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_corr_col_product') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_mov_col_type') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('pos.stock_mov_col_qty') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('pos.stock_mov_col_balance') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_mov_col_note') }}</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="c in corrections" :key="c.id">
                    <tr class="border-t dark:border-gray-700 align-top">
                        <td data-label="{{ __('pos.stock_mov_col_date') }}" class="px-4 py-2 whitespace-nowrap text-gray-700 dark:text-gray-300">
                            <span x-text="c.date"></span>
                            <span class="block text-xs text-gray-400" x-text="c.time"></span>
                        </td>
                        <td data-label="{{ __('pos.stock_corr_col_product') }}" class="px-4 py-2 font-semibold text-gray-900 dark:text-white" x-text="c.product"></td>
                        <td data-label="{{ __('pos.stock_mov_col_type') }}" class="px-4 py-2">
                            <span class="inline-block px-2 py-0.5 rounded text-xs font-bold"
                                  :class="c.in ? 'bg-green-50 text-green-700 dark:bg-green-900/20 dark:text-green-400' : 'bg-red-50 text-red-700 dark:bg-red-900/20 dark:text-red-400'"
                                  x-text="movTypeLabel(c.type)"></span>
                        </td>
                        <td data-label="{{ __('pos.stock_mov_col_qty') }}" class="px-4 py-2 text-right font-bold whitespace-nowrap"
                            :class="c.in ? 'text-green-600' : 'text-red-600'"
                            x-text="(c.in ? '+' : '\u2212') + c.qty"></td>
                        <td data-label="{{ __('pos.stock_mov_col_balance') }}" class="px-4 py-2 text-right text-gray-700 dark:text-gray-300 whitespace-nowrap" x-text="c.balance !== null ? c.balance : '\u2014'"></td>
                        <td data-label="{{ __('pos.stock_mov_col_note') }}" class="px-4 py-2 text-gray-600 dark:text-gray-300">
                            <span x-text="c.notes || ''"></span>
                            <span class="block text-xs text-gray-400" x-show="c.by" x-text="c.by"></span>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <div class="px-4 py-3 border-t border-gray-100 dark:border-gray-700 text-center" x-show="corrMatches() && !corrFailed && corrHasMore" x-cloak>
            <button type="button" @click="loadMoreCorrections()" :disabled="corrLoading"
                    class="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-bold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-50">
                <span x-show="!corrLoading">{{ __('pos.stock_mov_load_more') }}</span>
                <span x-show="corrLoading" x-cloak>{{ __('pos.stock_mov_loading') }}</span>
            </button>
        </div>
    </div>

    {{-- Recent purchases — Alpine-rendered: server-side search + load-more over the full history --}}
    <div class="bg-white dark:bg-gray-800 rounded-xl shadow overflow-hidden">
        <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-700 flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-bold text-gray-900 dark:text-white">{{ __('pos.stock_recent_purchases') }}</h3>
            <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                <input type="search" x-model="purchQ" @input.debounce.400ms="searchPurchases()"
                       placeholder="{{ __('pos.stock_purch_search_ph') }}" autocomplete="off" name="purch_search_nofill" data-lpignore="true" data-form-type="other" data-1p-ignore
                       class="border rounded-lg px-3 py-1.5 text-sm w-full sm:w-72 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                {{-- Supplier filter (Task 488) — server-side exact match, page 1 reload on change.
                     Inactive suppliers included on purpose: old purchases keep their supplier. --}}
                <select x-model="purchSupplier" @change="searchPurchases()"
                        class="border rounded-lg px-3 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    <option value="">{{ __('pos.stock_purch_all_suppliers') }}</option>
                    @foreach($suppliers as $s)
                    <option value="{{ $s->id }}">{{ $s->name }}{{ $s->is_active ? '' : ' (' . __('pos.stock_sup_inactive') . ')' }}</option>
                    @endforeach
                </select>
                {{-- Single-day filter (Task 469) — server-side, page 1 reload on change --}}
                <input type="date" x-model="purchDate" @change="searchPurchases()"
                       class="border rounded-lg px-3 py-1.5 text-sm dark:bg-gray-700 dark:text-white dark:border-gray-600">
                <button type="button" x-show="purchDate !== '' || purchSupplier !== ''" x-cloak
                        @click="purchDate = ''; purchSupplier = ''; searchPurchases()"
                        class="px-3 py-1.5 rounded-lg border border-gray-300 dark:border-gray-600 text-xs font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_corr_clear_filters') }}</button>
            </div>
        </div>
        <p x-show="purchases.length === 0 && purchQ.trim() === '' && purchDate === '' && purchSupplier === ''" x-cloak class="text-sm text-gray-400 text-center py-6">{{ __('pos.stock_no_purchases') }}</p>
        <p x-show="purchases.length === 0 && (purchQ.trim() !== '' || purchDate !== '' || purchSupplier !== '')" x-cloak class="text-sm text-gray-400 text-center py-6">{{ __('pos.stock_purch_no_results') }}</p>
        <table class="w-full text-sm table-cards" x-show="purchases.length > 0">
            <thead class="bg-gray-50 dark:bg-gray-700 text-left">
                <tr>
                    <th class="px-4 py-2">{{ __('pos.stock_purch_col_number') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_purch_col_date') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_purch_col_supplier') }}</th>
                    <th class="px-4 py-2">{{ __('pos.stock_purch_items_col') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('pos.stock_purch_col_total') }}</th>
                    <th class="px-4 py-2 text-right"></th>
                </tr>
            </thead>
            <tbody>
                <template x-for="po in purchases" :key="po.id">
                    <tr class="border-t dark:border-gray-700 align-top">
                        <td data-label="{{ __('pos.stock_purch_col_number') }}" class="px-4 py-2 font-semibold text-gray-900 dark:text-white">
                            <span x-text="po.po_number"></span>
                            <span x-show="po.invoice_no" x-cloak class="block text-[11px] font-normal text-gray-400" x-text="'#' + po.invoice_no"></span>
                        </td>
                        <td data-label="{{ __('pos.stock_purch_col_date') }}" class="px-4 py-2 text-gray-500" x-text="po.date"></td>
                        <td data-label="{{ __('pos.stock_purch_col_supplier') }}" class="px-4 py-2 text-gray-500" x-text="po.supplier || '—'"></td>
                        <td data-label="{{ __('pos.stock_purch_items_col') }}" class="px-4 py-2 text-gray-600 dark:text-gray-300">
                            <span class="inline-flex flex-wrap gap-x-1 gap-y-0.5 justify-end sm:justify-start">
                                <template x-for="(it, ix) in visiblePurchItems(po)" :key="po.id + '-' + ix">
                                    <span class="whitespace-nowrap"><span x-text="it.name"></span><span class="text-gray-400 font-semibold" x-text="'\u00d7' + it.qty + (it.bonus ? '+' + it.bonus : '')"></span><span x-show="it.disc" class="text-[10px] text-green-600 dark:text-green-400 font-bold" x-text="' -' + it.disc + '%'"></span><span x-show="ix < visiblePurchItems(po).length - 1">,</span></span>
                                </template>
                                <button type="button" x-show="po.items.length > 3 && !purchExpanded.includes(po.id)"
                                        @click="purchExpanded.push(po.id)"
                                        class="text-blue-600 dark:text-blue-400 text-xs font-bold hover:underline whitespace-nowrap"
                                        x-text="purchMoreLabel(po.items.length - 3)"></button>
                                <button type="button" x-show="po.items.length > 3 && purchExpanded.includes(po.id)"
                                        @click="purchExpanded = purchExpanded.filter(id => id !== po.id)"
                                        class="text-blue-600 dark:text-blue-400 text-xs font-bold hover:underline whitespace-nowrap">{{ __('pos.stock_purch_less') }}</button>
                            </span>
                        </td>
                        <td data-label="{{ __('pos.stock_purch_col_total') }}" class="px-4 py-2 text-right font-bold text-gray-900 dark:text-white"
                            :class="po.voided ? 'line-through opacity-60' : ''">
                            <span x-text="'Rs ' + po.total"></span>
                            <span x-show="po.discount && po.discount !== '0.00'" x-cloak class="block text-[11px] font-normal text-green-600 dark:text-green-400" x-text="'{{ __('pos.sl_disc_short') }} ' + po.discount"></span>
                        </td>
                        <td class="px-4 py-2 text-right whitespace-nowrap">
                            <span x-show="po.voided" x-cloak
                                  class="inline-block px-2 py-0.5 rounded text-xs font-bold bg-red-50 text-red-700 dark:bg-red-900/20 dark:text-red-400">{{ __('pos.stock_pur_voided') }}</span>
                            <button type="button" x-show="po.can_void" @click="voidPurchase(po)"
                                    class="px-2.5 py-1 rounded-lg border border-red-200 dark:border-red-800 text-red-600 dark:text-red-400 text-xs font-bold hover:bg-red-50 dark:hover:bg-red-900/20">{{ __('pos.stock_pur_void_btn') }}</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <div class="px-4 py-3 border-t border-gray-100 dark:border-gray-700 text-center" x-show="purchHasMore" x-cloak>
            <button type="button" @click="loadMorePurchases()" :disabled="purchLoading"
                    class="px-4 py-2 rounded-lg border border-gray-300 dark:border-gray-600 text-sm font-bold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-50">
                <span x-show="!purchLoading">{{ __('pos.stock_purch_load_more') }}</span>
                <span x-show="purchLoading" x-cloak>{{ __('pos.stock_purch_loading') }}</span>
            </button>
        </div>
    </div>

    @if($ledgerReady ?? false)
    {{-- Payment darj karein (Task 1580) — money handed to a distributor at any
         time. Plain form POST; the ledger recomputes server-side on redirect.
         A payment is never edited: void + re-enter from the statement page. --}}
    <div x-show="payOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
         @keydown.escape.window="payOpen = false">
        <div class="absolute inset-0 bg-black/50" @click="payOpen = false"></div>
        <div class="relative bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-md max-h-[90vh] overflow-y-auto">
            <form method="POST" action="{{ route('fbrpos.stock.payment.store') }}">
                @csrf
                <input type="hidden" name="supplier_id" :value="pay.supplier_id">
                <div class="px-5 py-4 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between gap-2">
                    <div class="min-w-0">
                        <h3 class="font-bold text-gray-900 dark:text-white truncate">{{ __('pos.sl_pay_modal_title') }}</h3>
                        <p class="text-xs text-gray-500 truncate" x-text="pay.name"></p>
                    </div>
                    <button type="button" @click="payOpen = false" class="text-gray-400 hover:text-gray-600 text-2xl leading-none px-1">&times;</button>
                </div>
                <div class="px-5 py-4 space-y-3 text-sm">
                    <div class="rounded-lg px-3 py-2 text-xs" :class="pay.balance > 0 ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-800 dark:text-amber-300' : 'bg-gray-50 dark:bg-gray-700 text-gray-600 dark:text-gray-300'">
                        <span x-text="pay.balance < 0 ? @js(__('pos.sl_advance')) : @js(__('pos.sl_baqaya'))"></span> <strong x-text="'Rs ' + fmt2(Math.abs(pay.balance))"></strong>
                    </div>
                    <div>
                        <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.sl_pay_amount_lbl') }}</label>
                        <input type="number" name="amount" x-model="pay.amount" step="0.01" min="0.01" required
                               class="w-full border rounded-lg px-3 py-2 text-lg font-bold dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.sl_pay_method_lbl') }}</label>
                            <select name="method" class="w-full border rounded-lg px-3 py-2 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                                <option value="cash">{{ __('pos.sl_method_cash') }}</option>
                                <option value="bank">{{ __('pos.sl_method_bank') }}</option>
                                <option value="online">{{ __('pos.sl_method_online') }}</option>
                                <option value="cheque">{{ __('pos.sl_method_cheque') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.sl_pay_date_lbl') }}</label>
                            <input type="date" name="paid_on" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}"
                                   class="w-full border rounded-lg px-3 py-2 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                        </div>
                    </div>
                    <input type="text" name="reference" maxlength="64" placeholder="{{ __('pos.sl_paid_ref_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="w-full border rounded-lg px-3 py-2 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    <input type="text" name="notes" maxlength="500" placeholder="{{ __('pos.stock_note_ph') }}" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore
                           class="w-full border rounded-lg px-3 py-2 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                    @if($multiBranch ?? false)
                    <div>
                        <label class="block text-xs font-bold uppercase tracking-wider text-gray-400 mb-1">{{ __('pos.sl_branch_lbl') }}</label>
                        <select name="branch_id" class="w-full border rounded-lg px-3 py-2 dark:bg-gray-700 dark:text-white dark:border-gray-600">
                            @foreach($branches as $b)
                            <option value="{{ $b->id }}" {{ (int) ($activeBranchId ?? 0) === (int) $b->id ? 'selected' : '' }}>{{ $b->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                </div>
                <div class="px-5 py-4 border-t border-gray-100 dark:border-gray-700 flex gap-2">
                    <button type="submit" class="flex-1 py-2.5 rounded-lg bg-purple-600 text-white font-bold hover:bg-purple-700">{{ __('pos.sl_pay_save_btn') }}</button>
                    <button type="button" @click="payOpen = false" class="px-4 py-2.5 rounded-lg border border-gray-300 dark:border-gray-600 font-bold text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('pos.stock_sup_cancel') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endif
</div>

<script>
function stockPage() {
    return {
        stockFilter: '',
        prodSearch: '',
        prodResults: [],
        purchaseRows: [],
        // ── Distributor ledger (Task 1580): purchase form money state ──
        purSupplier: '',
        invDiscount: '',
        paidAmount: '',
        num(v) { const n = parseFloat(v); return isNaN(n) ? 0 : n; },
        fmt2(v) { return (Math.round((this.num(v) + Number.EPSILON) * 100) / 100).toFixed(2); },
        rowUnits(row) { return this.num(row.quantity) + this.num(row.bonus_qty); },
        rowGross(row) { return this.num(row.quantity) * this.num(row.unit_price); },
        rowNet(row) { const g = this.rowGross(row); return Math.max(0, g - g * Math.min(100, this.num(row.discount_pct)) / 100); },
        purchaseGross() { return this.purchaseRows.reduce((s, r) => s + this.rowGross(r), 0); },
        purchaseLineDisc() { return this.purchaseRows.reduce((s, r) => s + (this.rowGross(r) - this.rowNet(r)), 0); },
        purchaseNet() { return Math.max(0, this.purchaseRows.reduce((s, r) => s + this.rowNet(r), 0) - this.num(this.invDiscount)); },
        // Same spread the server books: the invoice discount is shared across
        // lines pro-rata to their net, then divided over paid + bonus units.
        rowUnitCost(row) {
            const units = this.rowUnits(row); if (units <= 0) return 0;
            const netSum = this.purchaseRows.reduce((s, r) => s + this.rowNet(r), 0);
            const share = netSum > 0 ? Math.min(this.num(this.invDiscount), netSum) * (this.rowNet(row) / netSum) : 0;
            return Math.max(0, this.rowNet(row) - share) / units;
        },
        purchaseDue() { return Math.max(0, this.purchaseNet() - this.num(this.paidAmount)); },
        // Payment modal (supplier cards)
        payOpen: false,
        pay: { supplier_id: 0, name: '', balance: 0, amount: '' },
        openPay(id, name, balance) {
            this.pay = { supplier_id: id, name: name, balance: balance, amount: balance > 0 ? this.fmt2(balance) : '' };
            this.payOpen = true;
        },
        editOpen: false,
        // Category default unit (PosUnitCatalog) — what the modal shows for a
        // product whose unit is blank.
        uomDefault: @js((string) ($uomGroups['default'] ?? 'U')),
        edit: { id: 0, name: '', sku: '', uom: @js((string) ($uomGroups['default'] ?? 'U')), price: '', kharid: '', kharid_orig: '', qty: '', qty_orig: '' },
        // Baked product list for instant client-side search (name/sku/barcode)
        // AND the quick-edit modal prefill (price/qty/kharid per row).
        // NOTE: complex expressions inside the json Blade directive break its
        // paren matcher (nested fn arrows) — the compiled view got truncated.
        // So: build the collection in a php block, UTF-8-safe encode + fallback.
        @php
            $trimQty3 = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
            $bakedStockProducts = $rows->map(fn ($r) => [
                'id' => $r->product_id,
                'name' => $r->name,
                'sku' => $r->sku,
                'barcode' => $r->barcode,
                'uom' => $r->uom,
                'price' => number_format((float) $r->default_price, 2, '.', ''),
                'qty' => $trimQty3($r->quantity),
                'kharid' => $r->last_purchase_price > 0 ? number_format((float) $r->last_purchase_price, 2, '.', '') : '',
            ])->values();
            $bakedStockJson = json_encode($bakedStockProducts, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: '[]';
            $bakedPurchJson = json_encode($recentPurchasesData, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: '[]';
            $bakedCorrJson = json_encode($recentCorrectionsData, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: '[]';
            $purchMoreTpl = json_encode(__('pos.stock_purch_more_n'), JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: '"+:n"';
        @endphp
        allProducts: {!! $bakedStockJson !!},
        // ── Recent Purchases: server-side search + load-more ──
        purchases: {!! $bakedPurchJson !!},
        purchHasMore: {{ $purchasesHasMore ? 'true' : 'false' }},
        purchQ: '',
        purchDate: '',
        purchSupplier: '',
        purchPage: 1,
        purchLoading: false,
        purchSeq: 0,
        purchExpanded: [],
        purchMoreTpl: {!! $purchMoreTpl !!},
        purchMoreLabel(n) { return this.purchMoreTpl.replace(':n', n); },
        visiblePurchItems(po) { return this.purchExpanded.includes(po.id) ? po.items : po.items.slice(0, 3); },
        // Void a purchase (Task 419) — confirm, then a plain form POST so the
        // whole page refreshes from server data (stock list, tiles, history).
        voidPurchase(po) {
            if (!confirm(@js(__('pos.stock_pur_void_confirm')).replace(':number', po.po_number))) return;
            const f = document.createElement('form');
            f.method = 'POST';
            f.action = '{{ url('/fbr-pos/stock/purchase') }}/' + po.id + '/void';
            f.innerHTML = '<input type="hidden" name="_token" value="{{ csrf_token() }}">';
            document.body.appendChild(f);
            f.submit();
        },
        searchPurchases() { this.fetchPurchases(true); },
        loadMorePurchases() { this.fetchPurchases(false); },
        async fetchPurchases(reset) {
            const seq = ++this.purchSeq;
            this.purchLoading = true;
            const page = reset ? 1 : this.purchPage + 1;
            try {
                const params = new URLSearchParams({ q: this.purchQ.trim(), page: page });
                if (this.purchDate) params.set('date', this.purchDate);
                if (this.purchSupplier) params.set('supplier_id', this.purchSupplier);
                const res = await fetch(`{{ route('fbrpos.stock.purchases', [], false) }}?` + params.toString(), {
                    headers: { 'Accept': 'application/json' },
                });
                if (!res.ok || seq !== this.purchSeq) return;
                const data = await res.json();
                if (seq !== this.purchSeq) return; // stale response — a newer search superseded it
                if (reset) { this.purchases = data.purchases; this.purchExpanded = []; }
                else { this.purchases = this.purchases.concat(data.purchases); }
                this.purchPage = page;
                this.purchHasMore = data.has_more;
            } catch (e) {
            } finally {
                if (seq === this.purchSeq) this.purchLoading = false;
            }
        },
        searchProducts() {
            const q = this.prodSearch.trim().toLowerCase();
            if (q.length < 1) { this.prodResults = []; return; }
            this.prodResults = this.allProducts.filter(p =>
                (p.name || '').toLowerCase().includes(q) || (p.sku || '').toLowerCase().includes(q) || (p.barcode || '').toLowerCase().includes(q)
            ).slice(0, 12);
        },
        // ── Stock List filter (name / SKU / barcode) ──
        stockRowMatch(hay) {
            const q = this.stockFilter.trim().toLowerCase();
            return q === '' || hay.includes(q);
        },
        stockNoMatch() {
            const q = this.stockFilter.trim().toLowerCase();
            if (q === '') return false;
            return !this.allProducts.some(p =>
                ((p.name || '') + ' ' + (p.sku || '') + ' ' + (p.barcode || '')).toLowerCase().includes(q)
            );
        },
        // ── Quick-edit modal ──
        openEdit(id) {
            const p = this.allProducts.find(x => x.id === id);
            if (!p) return;
            this.edit = {
                id: p.id, name: p.name, sku: p.sku || '', uom: p.uom || this.uomDefault,
                price: p.price, kharid: p.kharid, kharid_orig: p.kharid,
                qty: p.qty, qty_orig: p.qty,
            };
            this.editOpen = true;
        },
        confirmEditSubmit() {
            const from = parseFloat(this.edit.qty_orig || '0') || 0;
            const to = parseFloat(this.edit.qty === '' ? this.edit.qty_orig : this.edit.qty) || 0;
            if (Math.abs(to - from) > 0.0005) {
                return confirm(@js(__('pos.stock_edit_qty_confirm')).replace(':from', from).replace(':to', to));
            }
            return true;
        },
        // ── Per-product movement history modal (Task 425) ──
        movOpen: false,
        movName: '',
        movProductId: 0,
        movRows: [],
        movHasMore: false,
        movPage: 1,
        movLoading: false,
        movSeq: 0,
        movDate: '',
        movTypeLabels: @php echo json_encode([
            'purchase' => __('pos.stock_mov_type_purchase'),
            'sale' => __('pos.stock_mov_type_sale'),
            'adjustment_in' => __('pos.stock_mov_type_adjustment_in'),
            'adjustment_out' => __('pos.stock_mov_type_adjustment_out'),
            'return_in' => __('pos.stock_mov_type_return_in'),
            'return_out' => __('pos.stock_mov_type_return_out'),
            'transfer_in' => __('pos.stock_mov_type_transfer_in'),
            'transfer_out' => __('pos.stock_mov_type_transfer_out'),
            'opening' => __('pos.stock_mov_type_opening'),
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?: '{}'; @endphp,
        movTypeLabel(t) { return this.movTypeLabels[t] || t; },
        openMov(id) {
            const p = this.allProducts.find(x => x.id === id);
            this.movProductId = id;
            this.movName = p ? p.name : '';
            this.movRows = [];
            this.movHasMore = false;
            this.movPage = 1;
            this.movDate = '';
            this.movOpen = true;
            this.fetchMovements(true);
        },
        searchMovements() { this.fetchMovements(true); },
        loadMoreMovements() { this.fetchMovements(false); },
        async fetchMovements(reset) {
            const seq = ++this.movSeq;
            this.movLoading = true;
            const page = reset ? 1 : this.movPage + 1;
            try {
                const params = new URLSearchParams({ product_id: this.movProductId, page: page });
                if (this.movDate) params.set('date', this.movDate);
                const res = await fetch(`{{ route('fbrpos.stock.movements', [], false) }}?` + params.toString(), {
                    headers: { 'Accept': 'application/json' },
                });
                if (!res.ok || seq !== this.movSeq) return;
                const data = await res.json();
                if (seq !== this.movSeq) return; // stale — another product was opened
                if (reset) { this.movRows = data.movements; }
                else { this.movRows = this.movRows.concat(data.movements); }
                this.movPage = page;
                this.movHasMore = data.has_more;
            } catch (e) {
            } finally {
                if (seq === this.movSeq) this.movLoading = false;
            }
        },
        // ── Recent Corrections: company-wide adjustments, load-more (Task 447) ──
        corrections: {!! $bakedCorrJson !!},
        corrHasMore: {{ $correctionsHasMore ? 'true' : 'false' }},
        corrPage: 1,
        corrLoading: false,
        corrQ: '',
        corrDate: '',
        corrSeq: 0,
        corrFailed: false,
        corrAppliedQ: '',
        corrAppliedDate: '',
        corrMatches() { return this.corrQ.trim() === this.corrAppliedQ && this.corrDate === this.corrAppliedDate; },
        corrFiltering() { return this.corrQ.trim() !== '' || this.corrDate !== ''; },
        searchCorrections() { this.fetchCorrections(true); },
        loadMoreCorrections() { this.fetchCorrections(false); },
        async fetchCorrections(reset) {
            if (!reset && (this.corrLoading || !this.corrMatches() || !this.corrHasMore)) return;
            const seq = ++this.corrSeq;
            this.corrFailed = false;
            if (reset) {
                this.corrAppliedQ = this.corrQ.trim();
                this.corrAppliedDate = this.corrDate;
                this.corrections = [];
                this.corrPage = 0;
                this.corrHasMore = false;
            }
            this.corrLoading = true;
            const page = reset ? 1 : this.corrPage + 1;
            try {
                const params = new URLSearchParams({ q: this.corrQ.trim(), page: page });
                if (this.corrDate) params.set('date', this.corrDate);
                const res = await fetch(`{{ route('fbrpos.stock.corrections', [], false) }}?` + params.toString(), {
                    headers: { 'Accept': 'application/json' },
                });
                if (seq !== this.corrSeq) return;
                if (!res.ok) throw new Error('Corrections request failed');
                const data = await res.json();
                if (seq !== this.corrSeq) return; // stale response — a newer filter superseded it
                if (data.page !== page || !Array.isArray(data.corrections) || typeof data.has_more !== 'boolean') {
                    throw new Error('Invalid corrections page');
                }
                if (reset) { this.corrections = data.corrections; }
                else { this.corrections = this.corrections.concat(data.corrections); }
                this.corrPage = page;
                this.corrHasMore = data.has_more;
            } catch (e) {
                if (seq === this.corrSeq) this.corrFailed = true;
            } finally {
                if (seq === this.corrSeq) this.corrLoading = false;
            }
        },
        pickFirst() { if (this.prodResults.length > 0) this.addRow(this.prodResults[0]); },
        addRow(p) {
            if (!this.purchaseRows.find(r => r.product_id === p.id)) {
                this.purchaseRows.push({ product_id: p.id, name: p.name, uom: p.uom || 'U', quantity: '', unit_price: '', bonus_qty: '', discount_pct: '', batch_number: '', expiry_date: '', retail_price: '' });
            }
            this.prodSearch = '';
            this.prodResults = [];
        },
        async saveMinLevel(productId, el) {
            const val = parseFloat(el.value || '0') || 0;
            try {
                const res = await fetch(`{{ route('fbrpos.stock.minlevel') }}`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({ product_id: productId, min_stock_level: val }),
                });
                if (res.ok) {
                    el.classList.add('ring-2', 'ring-green-400');
                    setTimeout(() => el.classList.remove('ring-2', 'ring-green-400'), 900);
                }
            } catch (e) {}
        },
    };
}
</script>
</x-fbr-pos-layout>
