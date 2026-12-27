<div class="bg-gray-900 border border-gray-800 rounded-xl p-5" x-data="{ editing: false }">
    <div class="flex items-center justify-between mb-3">
        <div class="flex items-center gap-2">
            <h3 class="text-lg font-bold text-white">{{ $plan->name }}</h3>
            @if($plan->is_trial)<span class="text-[10px] px-1.5 py-0.5 bg-blue-900/50 text-blue-300 rounded font-bold">TRIAL</span>@endif
            @if(!$plan->is_trial && \Illuminate\Support\Facades\Schema::hasColumn('pricing_plans', 'is_public') && !$plan->is_public)
                <span class="text-[10px] px-1.5 py-0.5 bg-amber-900/50 text-amber-300 rounded font-bold" title="Kept for existing subscriptions, hidden from every buying surface">RETIRED</span>
            @endif
            {{-- Badge colour + text come from the catalogue, so a product line
                 can never render here grey and unnamed. --}}
            <span class="text-[10px] px-1.5 py-0.5 rounded font-bold {{ \App\Support\ProductCatalog::badgeClass($plan->product_type ?? 'di') }}">{{ \App\Support\ProductCatalog::shortLabel($plan->product_type ?? 'di') }}</span>
            @if(\App\Support\NestErps::isProductType($plan->product_type ?? null))
            <span class="text-[10px] px-1.5 py-0.5 rounded font-semibold bg-teal-900/30 text-teal-400">{{ \App\Support\NestErps::verticalLabel(\App\Support\NestErps::verticalOf($plan)) }}</span>
            @endif
        </div>
        @if($canManageBilling ?? false)
        <button type="button" @click="editing = !editing" :aria-expanded="editing" class="tn-admin-action text-xs px-2 py-1 rounded transition" x-text="editing ? 'Cancel' : 'Edit'">Edit</button>
        @endif
    </div>

    <div x-show="!editing">
        <div class="mb-3">
            @php
                $annualRate = \App\Services\SubscriptionAssignmentService::computePrice($plan, 'annual');
                $annualDecimals = \App\Support\NestErps::isProductType($plan->product_type) ? 2 : 0;
            @endphp
            <div class="text-2xl font-bold text-{{ $color }}-400">PKR {{ number_format($annualRate['final_price'], $annualDecimals) }}<span class="text-sm text-gray-500 dark:text-gray-400 font-normal">/yr</span></div>
        </div>

        @if($plan->product_type === 'di')
        <div class="mb-3 pb-3 border-b border-gray-800">
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase mb-1.5">Configured DI billing totals</p>
            @foreach(\App\Services\SubscriptionAssignmentService::cyclesForPlan($plan) as $cycleKey)
                @if($cycleKey !== 'annual')
                    @php $configuredRate = \App\Services\SubscriptionAssignmentService::computePrice($plan, $cycleKey); @endphp
                    <div class="flex justify-between gap-2 text-[11px]"><span class="text-gray-400">{{ \App\Models\Subscription::getCycleLabel($cycleKey) }}</span><span class="text-gray-200">{{ number_format($configuredRate['final_price'], 2) }}</span></div>
                @endif
            @endforeach
            <div class="flex justify-between gap-2 text-[11px]">
                <span class="text-gray-400">Annual rate</span>
                <span class="text-gray-200 font-medium whitespace-nowrap">{{ number_format($annualRate['final_price']) }}</span>
            </div>
            @if($plan->explicitCyclePrice('annual') === null)
            <p class="text-[10px] text-amber-400/80 mt-1.5">Worked out from the stored monthly base: 12 months less the 6% annual discount.</p>
            @endif
        </div>
        @elseif(in_array($plan->product_type, ['pos', 'fbrpos']) || \App\Support\NestErps::isProductType($plan->product_type ?? null))
        <div class="mb-3 pb-3 border-b border-gray-800">
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase mb-1.5">Configured payable totals</p>
            @foreach(\App\Services\SubscriptionAssignmentService::cyclesForPlan($plan) as $cycleKey)
                @if($cycleKey !== 'annual')
                <div class="flex justify-between text-[11px]"><span>{{ \App\Models\Subscription::getCycleLabel($cycleKey) }}</span><span>PKR {{ number_format(\App\Services\SubscriptionAssignmentService::computePrice($plan, $cycleKey)['final_price'], 2) }}</span></div>
                @endif
            @endforeach
            <div class="flex justify-between gap-2 text-[11px]"><span class="text-gray-400">Annual rate</span><span class="text-gray-200 font-medium">{{ number_format($annualRate['final_price'], $annualDecimals) }}</span></div>
        </div>
        @endif

        <div class="space-y-1.5 text-sm">
            <div class="flex justify-between"><span class="text-gray-400">Invoices{{ $plan->product_type === 'pos' ? '' : '/mo' }}</span><span class="text-white">{{ $plan->invoice_limit > 0 ? number_format($plan->invoice_limit) : ($plan->invoice_limit == -1 ? 'Unlimited' : '0') }}</span></div>
            @if($plan->product_type === 'di')
            <div class="flex justify-between"><span class="text-gray-400">AI pages/mo</span><span class="text-white">{{ $plan->getAiPageLimitDisplay() }}</span></div>
            @endif
            <div class="flex justify-between"><span class="text-gray-400">Users</span><span class="text-white">{{ ($plan->max_users ?? 0) == -1 ? 'Unlimited' : ($plan->max_users ?? ($plan->user_limit ?? 'N/A')) }}</span></div>
            <div class="flex justify-between"><span class="text-gray-400">Terminals</span><span class="text-white">{{ ($plan->max_terminals ?? 0) == -1 ? 'Unlimited' : ($plan->max_terminals ?? 'N/A') }}</span></div>
            <div class="flex justify-between"><span class="text-gray-400">Products</span><span class="text-white">{{ ($plan->max_products ?? 0) == -1 ? 'Unlimited' : ($plan->max_products ?? 'N/A') }}</span></div>
            <div class="flex justify-between"><span class="text-gray-400">Inventory</span><span class="{{ $plan->inventory_enabled ? 'text-emerald-400' : 'text-red-400' }}">{{ $plan->inventory_enabled ? 'Yes' : 'No' }}</span></div>
            <div class="flex justify-between"><span class="text-gray-400">Reports</span><span class="{{ $plan->reports_enabled ? 'text-emerald-400' : 'text-red-400' }}">{{ $plan->reports_enabled ? 'Yes' : 'No' }}</span></div>
        </div>
        @if($plan->features && is_array($plan->features) && count($plan->features))
        <div class="mt-3 pt-3 border-t border-gray-800">
            {{-- Task 1384: PRA POS cards are GENERATED from the plan's own gate
                 columns (PosPlanComparisonService), so this list is dead copy
                 there — say so instead of letting an admin edit a no-op. --}}
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase mb-1.5">
                Landing Page Features
                @if($plan->product_type === 'pos')
                    <span class="text-amber-400 normal-case">— not shown on PRA POS cards</span>
                @endif
            </p>
            <div class="space-y-1">
                @foreach($plan->features as $feature)
                <div class="flex items-center gap-1.5 text-xs text-gray-300">
                    <svg class="w-3 h-3 text-{{ $color }}-500 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    {{ $feature }}
                </div>
                @endforeach
            </div>
        </div>
        @endif
    </div>

    @if($canManageBilling ?? false)
    <form x-show="editing" method="POST" action="{{ route('saas.admin.plans.update', $plan->id) }}" class="space-y-3">
        @csrf
        @method('PUT')
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Name</label>
                <input type="text" name="name" value="{{ $plan->name }}" required class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Product Type</label>
                <select name="product_type" required class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
                    <option value="di" {{ $plan->product_type === 'di' ? 'selected' : '' }}>TaxNest Digital Invoice</option>
                    <option value="pos" {{ $plan->product_type === 'pos' ? 'selected' : '' }}>PRA POS</option>
                    <option value="fbrpos" {{ $plan->product_type === 'fbrpos' ? 'selected' : '' }}>TaxNest FBR POS</option>
                    <option value="{{ \App\Support\NestErps::PRODUCT_TYPE }}" {{ \App\Support\NestErps::isProductType($plan->product_type ?? null) ? 'selected' : '' }}>{{ \App\Support\NestErps::LABEL }}</option>
                </select>
            </div>
            @if(\App\Support\NestErps::isProductType($plan->product_type ?? null))
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">{{ \App\Support\NestErps::LABEL }} vertical</label>
                <select name="erps_vertical" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
                    @foreach(\App\Support\NestErps::verticals() as $vKey => $vMeta)
                    <option value="{{ $vKey }}" {{ \App\Support\NestErps::verticalOf($plan) === $vKey ? 'selected' : '' }}>{{ $vMeta['label'] }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Price (PKR{{ (in_array($plan->product_type, ['pos', 'fbrpos', 'standalone']) || \App\Support\NestErps::isProductType($plan->product_type ?? null)) ? '/yr' : '/mo' }})</label>
                <input type="number" name="price" value="{{ $plan->price }}" step="0.01" min="0" required class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <label class="block text-xs text-gray-400"><input type="checkbox" name="configure_shared_cycle_rates" value="1"> Update configured period rates. For DI, tick this to change the monthly checkout rate.</label>
                @foreach(['price_monthly' => 'Monthly total', 'price_quarterly' => 'Quarterly total', 'price_semi_annual' => 'Six-month total'] as $cycleField => $cycleLabel)
                <div><label class="text-[10px] text-gray-500 uppercase">{{ $cycleLabel }} (PKR; blank = unavailable)</label>
                    <input type="number" name="{{ $cycleField }}" value="{{ $plan->getAttribute($cycleField) }}" min="0" step="0.01" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5">
                    @if($cycleField === 'price_semi_annual' && ($sixMonthRate = $plan->explicitCyclePrice('semi_annual')) !== null)
                        @php($raisedRate = number_format(round($sixMonthRate * 1.05, 2), 2, '.', ''))
                        <button type="button" class="mt-1 text-xs text-indigo-400 underline"
                            @click="$el.form.elements.price_semi_annual.value = '{{ $raisedRate }}'; $el.form.elements.configure_shared_cycle_rates.checked = true">
                            Use six-month rate +5% (PKR {{ number_format((float) $raisedRate, 2) }})
                        </button>
                    @endif
                </div>
            @endforeach
            @if($plan->product_type === 'di')
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Annual Price (PKR / 12 mo — leave blank to keep the current annual setting)</label>
                <input type="number" name="price_yearly" min="0" value="{{ $plan->price_yearly ?? '' }}" step="0.01" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            @endif
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Invoice Limit</label>
                <input type="number" name="invoice_limit" min="-1" value="{{ $plan->invoice_limit }}" required class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            @if($plan->product_type === 'di')
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">AI Pages / month (-1 = unlimited)</label>
                <input type="number" name="ai_page_limit" min="-1" value="{{ (int) ($plan->ai_page_limit ?? 0) }}" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Fair-Use Cap (unlimited plans only — blank = none)</label>
                <input type="number" name="fair_use_limit" min="0" value="{{ $plan->fair_use_limit !== null ? intval($plan->fair_use_limit) : '' }}" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            @endif
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Max Terminals</label>
                <input type="number" name="max_terminals" min="-1" value="{{ $plan->max_terminals }}" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Max Users</label>
                <input type="number" name="max_users" min="-1" value="{{ $plan->max_users }}" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase">Max Products</label>
                <input type="number" name="max_products" min="-1" value="{{ $plan->max_products }}" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-1.5 focus:ring-2 focus:ring-indigo-500">
            </div>
            <div class="flex flex-wrap items-center gap-4 pt-4">
                <label class="flex items-center gap-1.5 text-sm text-gray-400"><input type="checkbox" name="inventory_enabled" value="1" {{ $plan->inventory_enabled ? 'checked' : '' }} class="rounded bg-gray-800 border-gray-600 text-indigo-500"> Inventory</label>
                <label class="flex items-center gap-1.5 text-sm text-gray-400"><input type="checkbox" name="reports_enabled" value="1" {{ $plan->reports_enabled ? 'checked' : '' }} class="rounded bg-gray-800 border-gray-600 text-indigo-500"> Reports</label>
                {{-- Unticking this retires the package: existing subscriptions keep
                     working, but it disappears from the landing, the billing page
                     and signup. --}}
                <label class="flex items-center gap-1.5 text-sm text-gray-400" title="Show this package on the landing page, billing page and signup"><input type="checkbox" name="is_public" value="1" {{ $plan->is_public ? 'checked' : '' }} class="rounded bg-gray-800 border-gray-600 text-indigo-500"> On sale</label>
            </div>
        </div>
        @if(\App\Support\NestErps::isProductType($plan->product_type ?? null) && !$plan->is_trial)
        <fieldset class="rounded-lg border border-gray-700 p-3">
            <legend class="px-1 text-sm font-semibold text-white">ERP package and website pricing</legend>
            @include('saas-admin.partials.erp-pricing-fields', ['erpPlan' => $plan])
        </fieldset>
        @endif
        <div>
            <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase mb-1 block">
                Features (one per line — shown on landing page)
                @if($plan->product_type === 'pos')
                    <span class="text-amber-400 normal-case block mt-0.5">PRA POS ignores this: those cards are built from the plan's own limits &amp; feature switches, so a card can never promise more than the package gives.</span>
                @endif
            </label>
            <textarea name="features_text" rows="4" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">{{ $plan->features && is_array($plan->features) ? implode("\n", $plan->features) : '' }}</textarea>
        </div>
        {{-- Task 1455: the save is refused when it would break the package
             ladder (a costlier package losing a tick, a tightened cap, a
             reprice that reorders it). This is the deliberate way past it. --}}
        <label class="flex items-start gap-1.5 text-[11px] text-amber-300/90">
            <input type="checkbox" name="ladder_override" value="1" class="mt-0.5 rounded bg-gray-800 border-gray-600 text-amber-500">
            <span>Save anyway (breaks the ladder) — only tick this if the warning is expected.</span>
        </label>
        <button type="submit" class="w-full px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-lg transition">Save Changes</button>
    </form>
    @endif
</div>
