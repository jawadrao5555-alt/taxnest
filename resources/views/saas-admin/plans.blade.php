<x-admin-layout>
@php
    $canManageBilling = auth('admin')->user() instanceof \App\Models\AdminUser && auth('admin')->user()->canManageBilling();
    $initialTab = \App\Support\ProductCatalog::normalize(request()->string('product')->toString()) ?? \App\Support\ProductCatalog::DI;
@endphp
<div class="p-4 sm:p-6 max-w-7xl mx-auto" x-data="{ activeTab: '{{ $initialTab }}' }">
    <div class="flex items-center justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-white">Subscription Plans</h1>
            <p class="text-sm text-gray-400 mt-1">Changes auto-reflect on all landing & billing pages</p>
        </div>
    </div>

    {{-- Task 1455: a ladder that is already broken must not be invisible. The
         editor only refuses NEW breakage, so anything standing is shown here. --}}
    @if(!empty($ladderWarnings))
    <div role="alert" class="tn-admin-notice tn-admin-notice--warning rounded-lg p-4 mb-6">
        <div class="flex items-center gap-2 mb-2">
            <svg class="w-4 h-4 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
            <h3 class="text-sm font-semibold text-amber-200">Package ladder needs attention</h3>
        </div>
        <p class="text-xs text-amber-300/80 mb-2">These packages already contradict each other, so the public cards and the comparison table are quietly dropping claims. Fix them here — the deploy gate checks the same thing.</p>
        <ul class="space-y-1 text-xs text-amber-100/90">
            @foreach($ladderWarnings as $productType => $problems)
                @foreach($problems as $problem)
                <li class="flex gap-1.5">
                    <span class="text-amber-400 font-semibold shrink-0">{{ \App\Services\PlanLadderGuard::LABELS[$productType] ?? $productType }}:</span>
                    <span>{{ $problem }}</span>
                </li>
                @endforeach
            @endforeach
        </ul>
    </div>
    @endif

    @if($canManageBilling)
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6">
        <div class="flex items-start justify-between gap-4 mb-4">
            <div>
                <h2 class="text-sm font-semibold text-white">PRA POS Paid Add-ons</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Set each add-on's annual price.</p>
            </div>
            <span class="text-[10px] uppercase tracking-wide text-amber-300 bg-amber-900/30 border border-amber-700/50 rounded px-2 py-1 whitespace-nowrap">Admin editable</span>
        </div>

        <form method="POST" action="{{ route('saas.admin.plans.addons.update') }}" class="space-y-4">
            @csrf
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                @foreach($posAddons as $code => $addon)
                <div class="rounded-lg border border-gray-800 bg-gray-800/40 p-3">
                    <div class="mb-2">
                        <p class="text-sm font-semibold text-white">{{ $addon['label'] }}</p>
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ $addon['description'] }}</p>
                    </div>
                    {{-- One box per sellable cycle. --}}
                    <div>
                        <label class="text-[10px] text-gray-500 uppercase">
                            Annual (PKR)
                            <input type="number" name="addons[{{ $code }}][annual]" value="{{ old("addons.{$code}.annual", $addon['annual_price']) }}" aria-label="{{ $addon['label'] }} annual price (PKR)" min="0" max="999999999" step="1" required class="mt-1 w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                        </label>
                        @if(\App\Services\PosFederalAddonAccess::isFederalCode($code))
                        <p class="mt-1 text-xs text-gray-400">Enter 0 to stop new purchases.</p>
                        @endif
                        @error("addons.{$code}.annual")
                        <p class="mt-1 text-xs text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                @endforeach
            </div>

            <div class="flex items-start gap-2 rounded-lg border border-indigo-800/50 bg-indigo-900/20 px-3 py-2 text-[11px] text-indigo-200">
                <span class="font-semibold shrink-0">Included features:</span>
                <span>Custom Access, Delivery Riders and QR Menu are included from Business upward. Staff Attendance is included in Pro and Unlimited. They are not paid add-ons.</span>
            </div>
            <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-lg transition">Save Add-on Rates</button>
        </form>
    </div>

    @endif
    <div class="tn-admin-plan-tabs flex flex-wrap items-center gap-2 mb-6">
        <button :aria-pressed="activeTab === 'di'" @click="activeTab = 'di'" class="tn-admin-action px-4 py-2 rounded-lg text-sm font-semibold transition">Digital Invoice Plans</button>
        <button :aria-pressed="activeTab === 'pos'" @click="activeTab = 'pos'" class="tn-admin-action px-4 py-2 rounded-lg text-sm font-semibold transition">PRA POS Plans</button>
        <button :aria-pressed="activeTab === 'fbrpos'" @click="activeTab = 'fbrpos'" class="tn-admin-action px-4 py-2 rounded-lg text-sm font-semibold transition">FBR POS Plans</button>
        <button :aria-pressed="activeTab === 'erps'" @click="activeTab = 'erps'" class="tn-admin-action px-4 py-2 rounded-lg text-sm font-semibold transition">{{ \App\Support\NestErps::LABEL }} Plans</button>
    </div>

    @if($canManageBilling)
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6" x-data="{ showForm: false, planProduct: 'di' }">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-white">Create New Plan</h3>
            <button @click="showForm = !showForm" class="text-xs text-indigo-400 hover:underline" x-text="showForm ? 'Hide' : 'Show Form'"></button>
        </div>
        <form x-show="showForm" method="POST" action="{{ route('saas.admin.plans.store') }}" class="space-y-4">
            @csrf
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <input type="text" name="name" placeholder="Plan Name" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <div>
                    <select name="product_type" x-model="planProduct" required class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                        <option value="di">TaxNest Digital Invoice</option>
                        <option value="pos">PRA POS</option>
                        <option value="fbrpos">TaxNest FBR POS</option>
                        <option value="{{ \App\Support\NestErps::PRODUCT_TYPE }}">{{ \App\Support\NestErps::LABEL }}</option>
                    </select>
                </div>
                {{-- Which vertical of the umbrella a Nest ERPS package belongs
                     to. Ignored for the other three products (the controller
                     nulls it), so it never needs to be hidden or wired up. --}}
                <div>
                    <select name="erps_vertical" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                        @foreach($erpsVerticals as $key => $meta)
                        <option value="{{ $key }}">{{ \App\Support\NestErps::LABEL }} vertical: {{ $meta['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <input type="number" name="price" aria-label="Base price in PKR" :placeholder="planProduct === 'di' ? 'Stored monthly base (PKR)' : 'Annual package price (PKR)'" step="0.01" min="0" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <label class="block text-xs text-gray-400"><input type="checkbox" name="configure_shared_cycle_rates" value="1"> Set configured period rates, including the DI monthly checkout rate</label>
                @foreach(['price_monthly' => 'Monthly total', 'price_quarterly' => 'Quarterly total', 'price_semi_annual' => 'Six-month total'] as $field => $label)
                    <input type="number" name="{{ $field }}" aria-label="{{ $label }}" placeholder="{{ $label }} (blank = unavailable)" step="0.01" min="0" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                @endforeach
                <input type="number" name="price_yearly" min="0" placeholder="Annual price override (PKR)" aria-label="Annual price override in PKR" step="1" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <input type="number" name="invoice_limit" min="-1" placeholder="Invoice Limit (-1=unlimited)" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <input type="number" name="max_terminals" min="-1" placeholder="Max Terminals (-1=unlimited)" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <input type="number" name="max_users" min="-1" placeholder="Max Users (-1=unlimited)" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <input type="number" name="max_products" min="-1" placeholder="Max Products (-1=unlimited)" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500">
                <div class="flex items-center gap-4">
                    <label class="flex items-center gap-1.5 text-sm text-gray-400"><input type="checkbox" name="inventory_enabled" value="1" checked class="rounded bg-gray-800 border-gray-600 text-indigo-500"> Inventory</label>
                    <label class="flex items-center gap-1.5 text-sm text-gray-400"><input type="checkbox" name="reports_enabled" value="1" checked class="rounded bg-gray-800 border-gray-600 text-indigo-500"> Reports</label>
                </div>
            </div>
            <fieldset x-show="planProduct === 'erps'" :disabled="planProduct !== 'erps'" x-cloak class="space-y-3 rounded-lg border border-gray-700 p-3">
                <legend class="px-1 text-sm font-semibold text-white">ERP package and website pricing</legend>
                <p class="text-xs text-gray-400">Enter the annual price above. Publish it for online selection, or keep it for custom quotes.</p>
                <label class="text-sm text-gray-300"><input type="checkbox" name="is_public" value="1"> On sale in ERP signup and checkout</label>
                @include('saas-admin.partials.erp-pricing-fields')
            </fieldset>
            <div>
                <label class="text-[10px] text-gray-500 dark:text-gray-400 uppercase mb-1 block">Features (one per line — shown on landing page)</label>
                <textarea name="features_text" rows="4" placeholder="e.g. POS Billing&#10;Thermal Receipt&#10;PRA Integration" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500"></textarea>
            </div>
            <label class="flex items-start gap-1.5 text-[11px] text-amber-300/90">
                <input type="checkbox" name="ladder_override" value="1" class="mt-0.5 rounded bg-gray-800 border-gray-600 text-amber-500">
                <span>Save anyway (breaks the ladder) — only tick this if the warning is expected.</span>
            </label>
            <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-lg transition">Create Plan</button>
        </form>
    </div>

    @endif
    <div x-show="activeTab === 'di'">
        <div class="flex items-center gap-2 mb-4">
            <div class="w-2 h-2 rounded-full bg-emerald-500"></div>
            <h2 class="text-lg font-bold text-white">Digital Invoice Plans</h2>
            <span class="text-xs text-gray-500 dark:text-gray-400">({{ $diPlans->count() }} plans — configured DI billing periods; existing prices are preserved)</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($diPlans as $plan)
            @include('saas-admin.partials.plan-card', ['plan' => $plan, 'color' => 'emerald'])
            @endforeach
        </div>
    </div>

    <div x-show="activeTab === 'pos'" x-cloak>
        <div class="flex items-center gap-2 mb-4">
            <div class="w-2 h-2 rounded-full bg-purple-500"></div>
            <h2 class="text-lg font-bold text-white">PRA POS Plans</h2>
            <span class="text-xs text-gray-500 dark:text-gray-400">({{ $posPlans->count() }} plans — prices are annual)</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($posPlans as $plan)
            @include('saas-admin.partials.plan-card', ['plan' => $plan, 'color' => 'purple'])
            @endforeach
        </div>
    </div>

    <div x-show="activeTab === 'fbrpos'" x-cloak>
        <div class="flex items-center gap-2 mb-4">
            <div class="w-2 h-2 rounded-full bg-blue-500"></div>
            <h2 class="text-lg font-bold text-white">FBR POS Plans</h2>
            <span class="text-xs text-gray-500 dark:text-gray-400">({{ $fbrposPlans->count() }} plans — prices are annual)</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($fbrposPlans as $plan)
            @include('saas-admin.partials.plan-card', ['plan' => $plan, 'color' => 'blue'])
            @endforeach
        </div>
    </div>

    {{-- Nest ERPS (Task 1568) — every vertical of the umbrella on one shelf.
         Which MODULES a package sells lives in its own column and is not
         editable from this generic form: a module set is a product decision,
         not a price. --}}
    <div x-show="activeTab === 'erps'" x-cloak>
        <div class="flex items-center gap-2 mb-4">
            <div class="w-2 h-2 rounded-full bg-teal-500"></div>
            <h2 class="text-lg font-bold text-white">{{ \App\Support\NestErps::LABEL }} Plans</h2>
            <span class="text-xs text-gray-500 dark:text-gray-400">({{ $erpsPlans->count() }} plans · website prices are optional)</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($erpsPlans as $plan)
            @include('saas-admin.partials.plan-card', ['plan' => $plan, 'color' => 'teal'])
            @endforeach
        </div>
        @if($erpsPlans->isEmpty())
        <p class="text-sm text-gray-500">No {{ \App\Support\NestErps::LABEL }} packages yet.</p>
        @endif
    </div>

</div>
</x-admin-layout>
