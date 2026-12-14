<x-admin-layout>
@php
    $canManageBilling = auth('admin')->user() instanceof \App\Models\AdminUser && auth('admin')->user()->canManageBilling();
@endphp
<div class="p-4 sm:p-6 max-w-7xl mx-auto" data-admin-readable="payment-proofs">
    <div class="flex items-center justify-between mb-6">
        <h1 class="text-2xl font-bold text-white">Payment Proofs</h1>
    </div>

    @if(!empty($tableMissing) && $tableMissing)
        <div class="bg-amber-900/30 border border-amber-700 text-amber-300 rounded-lg px-4 py-3 text-sm">
            The payment_proofs table is not present yet. Run <code class="font-mono">php artisan migrate --force</code> to enable this feature.
        </div>
    @else
        @php
            $tabs = ['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected', 'all' => 'All'];
            $activeTab = in_array($status ?? 'pending', array_keys($tabs), true) ? ($status ?? 'pending') : 'pending';
            $productFilter = $product === null ? [] : ['product' => $product];
            $companyFilter = $companyReference === '' ? [] : ['company_id' => $companyReference];
        @endphp

        <form method="GET" action="{{ route('saas.admin.payment-proofs') }}" class="mb-4 flex flex-wrap gap-3 items-end">
            <input type="hidden" name="status" value="{{ $status }}">
            <label class="block text-sm font-semibold text-gray-900 dark:text-gray-100">Company ID or account code
                <input type="text" name="company_id" maxlength="32" value="{{ $companyReference }}" class="block mt-1 rounded-lg bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border border-gray-400">
            </label>
            <label class="block text-sm font-semibold text-gray-900 dark:text-gray-100">Product
                <select name="product" class="block mt-1 rounded-lg bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border border-gray-400">
                    <option value="">All products</option>
                    @foreach(\App\Support\ProductCatalog::options() as $key => $name)
                        <option value="{{ $key }}" @selected($product === $key)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="px-3 py-2 rounded-lg bg-indigo-700 text-white font-semibold">Filter proofs</button>
            <a class="underline text-sm text-gray-900 dark:text-gray-100" href="{{ route('saas.admin.payment-proofs', ['status' => $status] + $productFilter) }}">All companies</a>
        </form>
        <div class="flex flex-wrap gap-2 mb-5">
            @foreach($tabs as $key => $label)
                <a href="{{ route('saas.admin.payment-proofs', ['status' => $key] + $companyFilter + $productFilter) }}"
                   class="px-3 py-1.5 rounded-lg text-xs font-semibold transition {{ $activeTab === $key ? 'admin-btn text-white' : 'bg-gray-800 text-gray-400 hover:text-gray-200' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>

        <div class="bg-gray-900 border border-gray-800 rounded-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm table-cards">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 dark:text-gray-400 uppercase border-b border-gray-800 bg-gray-800/50">
                            <th class="px-4 py-3">Company</th>
                            <th class="px-4 py-3">Requested Plan</th>
                            <th class="px-4 py-3">Amount</th>
                            <th class="px-4 py-3 hidden md:table-cell">Reference</th>
                            <th class="px-4 py-3 hidden lg:table-cell">Paid On</th>
                            <th class="px-4 py-3 hidden sm:table-cell">Submitted</th>
                            <th class="px-4 py-3 text-center">Proof</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800">
                        @forelse($proofs as $proof)
                        @php
                            $reqCycle = \App\Services\SubscriptionAssignmentService::normalizeCycle($proof->billing_cycle);
                            $frozenQuote = $proof->distributor_quote_snapshot;
                            $validFrozenQuote = is_array($frozenQuote) && $proof->company && $proof->pricingPlan
                                && !\App\Services\DistributorDiscountService::validateSnapshot($frozenQuote, $proof->company, $proof->pricingPlan, $reqCycle)
                                ? $frozenQuote : null;
                            $rowPlans = $plansByProof->get($proof->id, collect());
                            $canAssignPackage = $rowPlans->isNotEmpty() && (!$frozenQuote || $validFrozenQuote);
                        @endphp
                        <tr class="hover:bg-gray-800/50 align-top" x-data="{ panel: null }">
                            <td class="px-4 py-3 text-white font-medium">
                                {{ $proof->company->name ?? ('#' . $proof->company_id) }}
                                @if($proof->company)
                                    <span class="block text-xs font-mono">{{ \App\Services\CompanyProductId::display($proof->company) }}</span>
                                    @php
                                        $companyProduct = \App\Services\PlanCompanyCompatibility::productKey($proof->company->product_type);
                                    @endphp
                                    @if(\App\Support\ProductCatalog::isKnown($companyProduct))
                                        <span class="block text-xs text-gray-400">{{ \App\Support\ProductCatalog::label($companyProduct, \App\Support\NestErps::verticalOf($proof->company)) }}</span>
                                    @endif
                                @endif
                                @if($proof->notes)
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 max-w-[220px]">{{ $proof->notes }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-gray-300">
                                @if($proof->isPosAddon())
                                    {{-- Paid feature add-on request — no package, no cycle change. --}}
                                    @php
                                        $paSnapshot = $proof->addonQuoteSnapshot();
                                        $paCodes = $paSnapshot['codes'] ?? $proof->addonCodeList();
                                        $paCycle = $paSnapshot['cycle'] ?? (\App\Services\PosAddonService::cycleForProof($proof) ?? 'annual');
                                        $paCatalog = \App\Services\PosAddonPricingService::definitions();
                                        $paQuote = $paSnapshot ?? \App\Services\PosAddonService::quote($paCodes, $paCycle, $proof->company);
                                    @endphp
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] font-bold bg-violet-900/40 text-violet-300 border border-violet-700/60">Feature add-on &times; {{ count($paCodes) }}</span>
                                    <span class="block text-[11px] text-gray-500 dark:text-gray-400 mt-1">
                                        {{ ucfirst($paCycle) }} · quoted PKR {{ number_format($paQuote['total']) }}
                                        @if($proof->pricingPlan)
                                            · on {{ $proof->pricingPlan->name }}
                                        @endif
                                    </span>
                                    <span class="block text-[11px] text-gray-400 mt-1 max-w-[240px]">
                                        {{ implode(', ', array_map(fn ($c) => $paCatalog[$c]['label'] ?? $c, $paCodes)) ?: '—' }}
                                    </span>
                                @elseif($proof->isAiPages())
                                    {{-- AI Reader page top-up — no package, no cycle. --}}
                                    @php $aiPagesQty = $proof->aiPagesRequested(); @endphp
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] font-bold bg-fuchsia-900/40 text-fuchsia-300 border border-fuchsia-700/60">AI pages &times; {{ number_format($aiPagesQty) }}</span>
                                    <span class="block text-[11px] text-gray-500 dark:text-gray-400 mt-1">
                                        Top-up only · never expires
                                        @if($proof->pricingPlan)
                                            · on {{ $proof->pricingPlan->name }}
                                        @endif
                                    </span>
                                @elseif($proof->isExtraBranch())
                                    {{-- Extra-branch add-on request — no package, no cycle. --}}
                                    @php $ebQty = max(1, (int) ($proof->extra_branch_qty ?? 1)); @endphp
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] font-bold bg-sky-900/40 text-sky-300 border border-sky-700/60">Extra branch &times; {{ $ebQty }}</span>
                                    <span class="block text-[11px] text-gray-500 dark:text-gray-400 mt-1">
                                        Add-on only · Rs {{ number_format(\App\Services\BranchAddonService::PRICE_PER_YEAR) }}/branch/year
                                        @if($proof->pricingPlan)
                                            · on {{ $proof->pricingPlan->name }}
                                        @endif
                                    </span>
                                @elseif($proof->pricingPlan)
                                    @php
                                        $reqPriced = null;
                                        if (!is_array($frozenQuote)) {
                                            try { $reqPriced = \App\Services\SubscriptionAssignmentService::computePrice($proof->pricingPlan, $reqCycle, $proof->company); }
                                            catch (\Illuminate\Validation\ValidationException $exception) { /* Retain an unavailable historical period for review. */ }
                                        }
                                    @endphp
                                    <span class="text-white font-medium">{{ $proof->pricingPlan->name }}</span>
                                    <span class="block text-[11px] text-gray-500 dark:text-gray-400">
                                        {{ \App\Models\Subscription::getCycleLabel($reqCycle) }}
                                        @if($validFrozenQuote)
                                            · Saved quote PKR {{ number_format((float) $validFrozenQuote['net_quote'], 2) }}
                                            @include('billing._pra-signup-bundle', ['bundle' => $validFrozenQuote[\App\Services\PosSignupBundle::KEY] ?? null])
                                        @elseif(is_array($frozenQuote))
                                            · Review the original payment proof
                                        @elseif($reqPriced)
                                            · Current price PKR {{ number_format($reqPriced['final_price']) }}
                                        @else
                                            · Current price unavailable
                                        @endif
                                        @if(($reqPriced['extra_branch_price'] ?? 0) > 0)
                                            <span class="block">= PKR {{ number_format($reqPriced['base_price']) }} package + PKR {{ number_format($reqPriced['extra_branch_price']) }} for {{ $reqPriced['extra_branch_slots'] }} extra branch(es)</span>
                                        @endif
                                    </span>
                                @else
                                    <span class="text-gray-500 dark:text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-gray-300">
                                {{ $proof->amount !== null ? 'PKR ' . number_format((float) $proof->amount) : '—' }}
                                @php $pmLabels = ['bank' => 'Bank Transfer', 'jazzcash' => 'JazzCash', 'easypaisa' => 'EasyPaisa', 'other' => 'Other']; @endphp
                                @if($proof->payment_method)
                                    <span class="block text-[11px] text-gray-500 dark:text-gray-400">{{ $pmLabels[$proof->payment_method] ?? ucfirst($proof->payment_method) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-gray-400 hidden md:table-cell">{{ $proof->reference ?: '—' }}</td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden lg:table-cell">{{ optional($proof->payment_date)->format('d M Y') ?? '—' }}</td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden sm:table-cell">{{ $proof->created_at->format('d M Y, H:i') }}</td>
                            <td class="px-4 py-3 text-center">
                                @if($proof->admin_settlement_origin)
                                    <span class="text-xs">{{ $proof->admin_settlement_origin === 'allocated' ? 'Existing payment reviewed' : 'Admin collection' }} · {{ ucfirst($proof->payment_method) }}</span>
                                @elseif($proof->file_pruned_at)
                                    <span class="text-[11px] text-gray-500 dark:text-gray-400" title="File deleted by retention cleanup on {{ $proof->file_pruned_at->format('d M Y') }} — record kept for audit">File removed</span>
                                @else
                                    <a href="{{ route('saas.admin.payment-proofs.download', $proof->id) }}"
                                       class="inline-flex items-center gap-1 text-xs text-indigo-400 hover:text-indigo-300">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                        View
                                    </a>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-center">
                                @php
                                    $badge = [
                                        'pending' => 'bg-amber-900/30 text-amber-400',
                                        'verified' => 'bg-emerald-900/30 text-emerald-400',
                                        'rejected' => 'bg-red-900/30 text-red-400',
                                    ][$proof->status] ?? 'bg-gray-800 text-gray-400';
                                @endphp
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $badge }}">{{ ucfirst($proof->status) }}</span>
                                @if($proof->status === 'pending' && $proof->auto_access_until)
                                    @php $expSoon = $proof->auto_access_until->isFuture() && $proof->auto_access_until->lte(now()->addDays(2)->endOfDay()); @endphp
                                    @if($expSoon)
                                        <span class="mt-1 inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] font-bold bg-red-900/40 text-red-300 border border-red-700/60"
                                              title="Temporary access ends {{ $proof->auto_access_until->format('d M Y') }} — verify NOW or the customer gets locked out automatically">
                                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M12 3l9.196 15.9A1 1 0 0120.33 20H3.67a1 1 0 01-.866-1.5L12 3z"/></svg>
                                            Access ends {{ $proof->auto_access_until->isToday() ? 'TODAY' : $proof->auto_access_until->format('d M') }}
                                        </span>
                                    @else
                                        <p class="text-[11px] mt-1 {{ $proof->auto_access_until->isFuture() ? 'text-emerald-400' : 'text-red-400' }}"
                                           title="10-day access auto-granted on upload — expires if not verified">
                                            Temp access {{ $proof->auto_access_until->isFuture() ? 'until ' . $proof->auto_access_until->format('d M Y') : 'EXPIRED ' . $proof->auto_access_until->format('d M Y') }}
                                        </p>
                                    @endif
                                @endif
                                @if($proof->status === 'rejected' && $proof->reject_reason)
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-1 max-w-[180px] mx-auto">{{ $proof->reject_reason }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-center whitespace-nowrap">
                                @if($proof->status === 'pending' && $canManageBilling)
                                    @if($proof->kind() !== 'subscription' || $canAssignPackage)
                                        <button @click="panel = (panel === 'approve' ? null : 'approve')" class="text-xs text-emerald-400 hover:text-emerald-300 mr-2">Approve</button>
                                    @else
                                        <p class="mb-1 whitespace-normal text-xs text-gray-400">No compatible package can be assigned to this proof.</p>
                                    @endif
                                    <button @click="panel = (panel === 'reject' ? null : 'reject')" class="text-xs text-red-400 hover:text-red-300">Reject</button>

                                    @if($proof->isPosAddon())
                                    {{-- Feature add-on approval: SIRF chune hue features khulte
                                         hain. Koi plan/cycle select nahi — subscription row,
                                         miyaad aur qeemat bilkul waise hi rehte hain. Admin
                                         sirf ghata sakta hai (shop ne kam paisa bheja ho). --}}
                                    <div x-show="panel === 'approve'" x-cloak class="mt-3 text-left bg-gray-800/60 border border-gray-700 rounded-lg p-3 space-y-2 min-w-[260px] max-w-[300px]">
                                        @php
                                            $paSnapshotSel = $proof->addonQuoteSnapshot();
                                            $paCodesSel = $paSnapshotSel['codes'] ?? $proof->addonCodeList();
                                            $paCycleSel = $paSnapshotSel['cycle'] ?? (\App\Services\PosAddonService::cycleForProof($proof) ?? 'annual');
                                            $paQuoteSel = $paSnapshotSel ?? \App\Services\PosAddonService::quote($paCodesSel, $paCycleSel, $proof->company);
                                            $paPaid = $proof->amount !== null ? (float) $proof->amount : null;
                                            $paShort = $paPaid !== null ? max(0, $paQuoteSel['total'] - $paPaid) : 0;
                                        @endphp
                                        <p class="text-[11px] text-gray-400 mb-1">Feature add-on. Approving switches ON <span class="text-gray-200 font-medium">only the ticked features</span> — the package, its expiry and the subscription row are not touched.</p>
                                        <div class="rounded-lg border px-2.5 py-2 text-[11px] leading-relaxed {{ $paShort > 0 ? 'border-red-700/70 bg-red-900/25' : 'border-emerald-800/60 bg-emerald-900/15' }}">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-gray-400">Quoted total</span>
                                                <span class="text-white font-semibold">PKR {{ number_format($paQuoteSel['total']) }}</span>
                                            </div>
                                            <div class="flex items-center justify-between gap-2 mt-1 pt-1 border-t border-gray-700/60">
                                                <span class="text-gray-400">Shop says paid</span>
                                                <span class="font-semibold {{ $paShort > 0 ? 'text-red-300' : 'text-emerald-300' }}">
                                                    {{ $paPaid !== null ? 'PKR ' . number_format($paPaid) : 'Not stated' }}
                                                </span>
                                            </div>
                                            @if($paShort > 0)
                                                <p class="mt-1 font-bold text-red-300">SHORT by PKR {{ number_format($paShort) }} — untick a feature or reject.</p>
                                            @endif
                                        </div>
                                        <form method="POST" action="{{ route('saas.admin.payment-proofs.approve', $proof->id) }}" class="space-y-2">
                                            @csrf
                                            <label class="block text-[11px] text-gray-400">Features to activate</label>
                                            <div class="space-y-1.5">
                                                @foreach($paCodesSel as $paCode)
                                                <label class="flex items-start gap-2 text-[11px] text-gray-300">
                                                    <input type="checkbox" name="addon_codes[]" value="{{ $paCode }}" checked class="mt-0.5 rounded bg-gray-900 border-gray-700">
                                                    <span>
                                                        {{ $paCatalog[$paCode]['label'] ?? $paCode }}
                                                        <span class="block text-gray-500">PKR {{ number_format($paQuoteSel['lines'][$paCode] ?? 0) }}</span>
                                                    </span>
                                                </label>
                                                @endforeach
                                            </div>
                                            <p class="text-[11px] text-gray-500 pt-1">
                                                Billing: {{ ucfirst($paCycleSel) }} — kept exactly as the shop requested and paid for.
                                            </p>
                                            <div>
                                                <label class="block text-[11px] text-gray-400 mb-1">Amount verified in bank/receipt (PKR)</label>
                                                <input type="number" name="verified_received_amount" value="{{ old('verified_received_amount', $proof->amount) }}" step="0.01" min="0.01" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                                <p class="text-[11px] text-gray-500 mt-1">Independent reviewer amount; the company-entered claim is not used as receipt evidence.</p>
                                            </div>
                                            <button type="submit" class="w-full px-3 py-2 tn-admin-action tn-admin-action--confirm text-xs font-semibold rounded-lg transition">Approve Add-on</button>
                                        </form>
                                    </div>
                                    @elseif($proof->isAiPages())
                                    {{-- AI page top-up: SIRF pages ka balance barhta hai. Pack
                                         shop ne chuna tha — admin sirf haan/na karta hai. --}}
                                    <div x-show="panel === 'approve'" x-cloak class="mt-3 text-left bg-gray-800/60 border border-gray-700 rounded-lg p-3 space-y-2 min-w-[240px] max-w-[300px]">
                                        @php
                                            $aiQty = $proof->aiPagesRequested();
                                            $aiQuoted = $proof->aiPagesQuotedPrice();
                                            $aiPaid = $proof->amount !== null ? (float) $proof->amount : null;
                                            $aiShort = $aiPaid !== null ? max(0, $aiQuoted - $aiPaid) : 0;
                                            $aiBalance = \App\Services\AiPageCreditService::purchasedBalance($proof->company_id);
                                        @endphp
                                        <p class="text-[11px] text-gray-400 mb-1">AI Reader top-up. Approving adds <span class="text-gray-200 font-medium">purchased pages only</span> — the package, its expiry and the subscription row are not touched.</p>
                                        <div class="rounded-lg border px-2.5 py-2 text-[11px] leading-relaxed {{ $aiShort > 0 ? 'border-red-700/70 bg-red-900/25' : 'border-emerald-800/60 bg-emerald-900/15' }}">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-gray-400">Pack</span>
                                                <span class="text-white font-semibold">{{ number_format($aiQty) }} pages · PKR {{ number_format($aiQuoted) }}</span>
                                            </div>
                                            <div class="flex items-center justify-between gap-2 mt-1 pt-1 border-t border-gray-700/60">
                                                <span class="text-gray-400">Company says paid</span>
                                                <span class="font-semibold {{ $aiShort > 0 ? 'text-red-300' : 'text-emerald-300' }}">
                                                    {{ $aiPaid !== null ? 'PKR ' . number_format($aiPaid) : 'Not stated' }}
                                                </span>
                                            </div>
                                            @if($aiShort > 0)
                                                <p class="mt-1 font-bold text-red-300">SHORT by PKR {{ number_format($aiShort) }} — reject and ask for the balance.</p>
                                            @endif
                                        </div>
                                        <p class="text-[11px] text-gray-500">Current purchased balance: {{ number_format($aiBalance) }} pages</p>
                                        <form method="POST" action="{{ route('saas.admin.payment-proofs.approve', $proof->id) }}" class="space-y-2">
                                            @csrf
                                            <label class="block text-[11px] text-gray-400">Amount verified in bank/receipt (PKR)</label>
                                            <input type="number" name="verified_received_amount" value="{{ old('verified_received_amount', $proof->amount) }}" step="0.01" min="0.01" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                            <button type="submit" class="w-full px-3 py-2 tn-admin-action tn-admin-action--confirm text-xs font-semibold rounded-lg transition">Add {{ number_format($aiQty) }} Pages</button>
                                        </form>
                                    </div>
                                    @elseif($proof->isExtraBranch())
                                    {{-- Add-on approval: SIRF slots barhte hain. Koi plan/cycle
                                         select nahi — subscription row, miyaad aur qeemat
                                         bilkul waise hi rehte hain. --}}
                                    <div x-show="panel === 'approve'" x-cloak class="mt-3 text-left bg-gray-800/60 border border-gray-700 rounded-lg p-3 space-y-2 min-w-[240px]">
                                        @php $ebQtySel = max(1, (int) ($proof->extra_branch_qty ?? 1)); @endphp
                                        <p class="text-[11px] text-gray-400 mb-1">Extra branch request. Approving adds <span class="text-gray-200 font-medium">branch slots only</span> — the package, its expiry and the subscription row are not touched.</p>
                                        <p class="text-[11px] text-gray-500">Current paid slots: {{ (int) ($proof->company->extra_branch_slots ?? 0) }}</p>
                                        <form method="POST" action="{{ route('saas.admin.payment-proofs.approve', $proof->id) }}" class="space-y-2">
                                            @csrf
                                            <label class="block text-[11px] text-gray-400">Branch slots to add</label>
                                            <input type="number" name="extra_branch_qty" value="{{ $ebQtySel }}" min="1" max="{{ \App\Services\BranchAddonService::MAX_QTY }}" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                            <label class="block text-[11px] text-gray-400">Amount verified in bank/receipt (PKR)</label>
                                            <input type="number" name="verified_received_amount" value="{{ old('verified_received_amount', $proof->amount) }}" step="0.01" min="0.01" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                            <button type="submit" class="w-full px-3 py-2 tn-admin-action tn-admin-action--confirm text-xs font-semibold rounded-lg transition">Approve Extra Branch</button>
                                        </form>
                                    </div>
                                    @elseif($canAssignPackage)
                                    <div x-show="panel === 'approve'" x-cloak class="mt-3 text-left bg-gray-800/60 border border-gray-700 rounded-lg p-3 space-y-2 min-w-[240px] max-w-[280px]">
                                        @php
                                            $reqCycleSel = $reqCycle;

                                            // Renewal review (Aug 2026): jis shop ne paid extra-branch slots
                                            // le rakhe hain, uska renewal total = base package + (slots ×
                                            // 10,000). Ab tak koi nahi dekhta tha ke shop ne wo BARHA HUA
                                            // total bheja bhi hai — is liye mutawaqqa total aur shop ki likhi
                                            // raqam saath saath dikhti hai, aur slots isi qadam mein rakhe ya
                                            // kam kiye ja sakte hain.
                                            $reviewPlan = $proof->pricingPlan;
                                            if (is_array($validFrozenQuote['plan_snapshot'] ?? null)) {
                                                $reviewPlan = new \App\Models\PricingPlan;
                                                $reviewPlan->forceFill($validFrozenQuote['plan_snapshot']);
                                            }
                                            $ebReview = \App\Services\BranchAddonService::renewalReview(
                                                $proof->company, $reviewPlan, $reqCycleSel, $proof->amount, $validFrozenQuote
                                            );
                                            $frozenPraBundle = isset($validFrozenQuote[\App\Services\PosSignupBundle::KEY]);
                                            $frozenRenewal = !$frozenPraBundle && $validFrozenQuote && ($ebReview['applies'] || $ebReview['addon_price'] > 0);
                                            if ($frozenPraBundle || $frozenRenewal) {
                                                $ebReview['applies'] = false;
                                            }

                                            // Har qabil-e-intikhab package ka base aur har slot-ginti ka
                                            // add-on SERVER par — screen wahi raqam dikhaye jo approve hone
                                            // par charge hogi, chahe admin package ya cycle badal de.
                                            $ebPlanRows = [];
                                            if ($ebReview['applies']) {
                                                foreach ($rowPlans as $ebPlan) {
                                                    if (!\App\Services\BranchAddonService::supportsPlan($ebPlan)) {
                                                        continue;
                                                    }
                                                    $ebMin = \App\Services\BranchAddonService::minimumSlotsForBranches($proof->company, $ebPlan);
                                                    $ebRow = [
                                                        'min' => $ebMin,
                                                        'included' => ($ebPlan->branch_limit === null || (int) $ebPlan->branch_limit === -1) ? null : (int) $ebPlan->branch_limit,
                                                        'base' => [],
                                                        'addon' => [],
                                                    ];
                                                    foreach (\App\Services\SubscriptionAssignmentService::cyclesForPlan($ebPlan) as $ebCycle) {
                                                        $ebPriced = \App\Services\SubscriptionAssignmentService::computePrice($ebPlan, $ebCycle);
                                                        $ebMonths = \App\Services\BranchAddonService::monthsForCycle($ebPriced['cycle']);
                                                        $ebRow['base'][$ebCycle] = (float) $ebPriced['final_price'];
                                                        $ebRow['addon'][$ebCycle] = [];
                                                        // (Task 1441) An unlimited-branch package (included null) already
                                                        // grants every branch free, so its slots bill nothing — the JS box
                                                        // must not quote slots x 10,000 when the admin switches to it.
                                                        for ($ebS = $ebMin; $ebS <= $ebReview['slots']; $ebS++) {
                                                            $ebRow['addon'][$ebCycle][$ebS] = $ebRow['included'] === null
                                                                ? 0.0
                                                                : \App\Services\BranchAddonService::priceForMonths($ebS, $ebMonths);
                                                        }
                                                        // 0..N ki lagatar keys warna JS array ban jati hain — object hi rehne dein.
                                                        $ebRow['addon'][$ebCycle] = (object) $ebRow['addon'][$ebCycle];
                                                    }
                                                    $ebPlanRows[(string) $ebPlan->id] = $ebRow;
                                                }
                                            }
                                        @endphp
                                        @if($proof->pricingPlan)
                                            <p class="text-[11px] text-gray-400 mb-1">Requested: <span class="text-gray-200 font-medium">{{ $proof->pricingPlan->name }}</span> · {{ \App\Models\Subscription::getCycleLabel($reqCycleSel) }}.</p>
                                        @else
                                            <p class="text-[11px] text-gray-400 mb-1">No package requested — choose one to assign.</p>
                                        @endif
                                        <div x-data="{
                                                slots: {{ $ebReview['slots'] }},
                                                maxSlots: {{ $ebReview['slots'] }},
                                                cycle: @js($reqCycleSel),
                                                plan: @js((string) $proof->pricing_plan_id),
                                                rows: @js($ebPlanRows),
                                                paid: @js($ebReview['paid']),
                                                num(v) { return Number(v || 0); },
                                                row() { return this.rows[String(this.plan)] || null; },
                                                applies() { return this.row() !== null; },
                                                minSlots() { const r = this.row(); return r ? r.min : 0; },
                                                included() { const r = this.row(); return r ? r.included : null; },
                                                baseNow() { const r = this.row(); if (!r) { return 0; } const v = r.base[this.cycle]; return v === undefined ? 0 : v; },
                                                addonNow() { const r = this.row(); if (!r) { return 0; } const t = r.addon[this.cycle] || {}; const v = t[String(this.num(this.slots))]; return v === undefined ? 0 : v; },
                                                expected() { return this.baseNow() + this.addonNow(); },
                                                shortBy() { return this.paid === null ? 0 : Math.max(0, this.expected() - this.paid); },
                                                fmt(v) { return 'PKR ' + Number(v || 0).toLocaleString('en-US'); }
                                             }"
                                             x-effect="if (applies()) { const n = num(slots); if (n < minSlots()) { slots = minSlots(); } else if (n > maxSlots) { slots = maxSlots; } }">
                                        @if($ebReview['applies'])
                                        {{-- Mutawaqqa total bmuqabla adayegi — kam paisa approve hone se pehle saamne. --}}
                                        <div x-show="applies()" x-cloak class="rounded-lg border px-2.5 py-2 mb-2 text-[11px] leading-relaxed"
                                             :class="shortBy() > 0 ? 'border-red-700/70 bg-red-900/25' : 'border-emerald-800/60 bg-emerald-900/15'">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-gray-400">Expected total</span>
                                                <span class="text-white font-semibold" x-text="fmt(expected())"></span>
                                            </div>
                                            <p class="text-gray-500" x-text="'= ' + fmt(baseNow()) + ' package + ' + fmt(addonNow()) + ' for ' + num(slots) + ' extra branch(es)'"></p>
                                            <div class="flex items-center justify-between gap-2 mt-1 pt-1 border-t border-gray-700/60">
                                                <span class="text-gray-400">Shop says paid</span>
                                                <span class="font-semibold" :class="shortBy() > 0 ? 'text-red-300' : 'text-emerald-300'">
                                                    {{ $proof->amount !== null ? 'PKR ' . number_format((float) $proof->amount) : 'Not stated' }}
                                                </span>
                                            </div>
                                            <template x-if="shortBy() > 0">
                                                <p class="mt-1 font-bold text-red-300" x-text="'SHORT by ' + fmt(shortBy()) + ' — this payment does not cover the extra branch slots.'"></p>
                                            </template>
                                            @if($proof->amount === null)
                                                <p class="mt-1 text-amber-400">The shop did not state an amount — check the receipt before approving.</p>
                                            @endif
                                        </div>
                                        @endif
                                        <form method="POST" action="{{ route('saas.admin.payment-proofs.approve', $proof->id) }}" class="space-y-2">
                                            @csrf
                                            @if($frozenPraBundle || $frozenRenewal)
                                                <input type="hidden" name="pricing_plan_id" value="{{ $proof->pricing_plan_id }}">
                                                <input type="hidden" name="billing_cycle" value="{{ $reqCycleSel }}">
                                                <p class="text-xs text-white">{{ $validFrozenQuote['plan_snapshot']['name'] ?? $proof->pricingPlan->name }} · {{ \App\Models\Subscription::getCycleLabel($reqCycleSel) }} · PKR {{ number_format($validFrozenQuote['net_quote'], 2) }}</p>
                                                @if($frozenPraBundle)
                                                    <p class="text-[11px] text-gray-400">Original signup package and add-ons</p>
                                                @else
                                                    <div class="text-xs text-gray-300">
                                                        <p>Expected total PKR {{ number_format($validFrozenQuote['net_quote'], 2) }}</p>
                                                        <p>Package after discounts PKR {{ number_format($ebReview['base_price'], 2) }}</p>
                                                        <p>Extra branches PKR {{ number_format($ebReview['addon_price'], 2) }}</p>
                                                        @if(isset($validFrozenQuote['pricing_snapshot']['extra_branch_slots']))
                                                            <p>Quoted slots {{ (int) $validFrozenQuote['pricing_snapshot']['extra_branch_slots'] }}</p>
                                                        @endif
                                                        @if($proof->amount === null)
                                                            <p>Shop payment not stated. Check the receipt.</p>
                                                        @else
                                                            <p>Shop says paid PKR {{ number_format($proof->amount, 2) }}</p>
                                                            @php
                                                                $difference = round($validFrozenQuote['net_quote'] - $proof->amount, 2);
                                                            @endphp
                                                            @if($difference > 0)
                                                                <p class="text-amber-400">Short by PKR {{ number_format($difference, 2) }}</p>
                                                            @elseif($difference < 0)
                                                                <p class="text-amber-400">Above quote by PKR {{ number_format(-$difference, 2) }}</p>
                                                            @endif
                                                        @endif
                                                        <p>Request a fresh quote to change the period or branch slots.</p>
                                                    </div>
                                                @endif
                                            @else
                                            <select name="pricing_plan_id" x-model="plan" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                                <option value="">Select Plan</option>
                                                @foreach($rowPlans as $p)
                                                    @php
                                                        $productKey = \App\Services\PlanCompanyCompatibility::productKey($p->product_type);
                                                        $packageProduct = \App\Support\ProductCatalog::isKnown($productKey)
                                                            ? \App\Support\ProductCatalog::label($productKey, \App\Support\NestErps::verticalOf($p))
                                                            : ucfirst($productKey);
                                                        $packageName = $validFrozenQuote['plan_snapshot']['name'] ?? $p->name;
                                                        $packageAmount = $validFrozenQuote['net_quote'] ?? $p->price;
                                                    @endphp
                                                    <option value="{{ $p->id }}" @selected($proof->pricing_plan_id == $p->id)>{{ $packageName }} — {{ $packageProduct }} (PKR {{ number_format($packageAmount, $validFrozenQuote ? 2 : 0) }})</option>
                                                @endforeach
                                            </select>
                                            <select name="billing_cycle" x-model="cycle" required class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                                <option value="annual" @selected($reqCycleSel === 'annual')>Annual</option>
                                                @if($proof->pricingPlan)
                                                    @foreach(\App\Services\SubscriptionAssignmentService::cyclesForPlan($proof->pricingPlan) as $cycleKey)
                                                        @if($cycleKey !== 'annual')<option value="{{ $cycleKey }}" @selected($reqCycleSel === $cycleKey)>{{ \App\Models\Subscription::getCycleLabel($cycleKey) }}</option>@endif
                                                    @endforeach
                                                @endif
                                                @if($validFrozenQuote && !in_array($reqCycleSel, \App\Services\SubscriptionAssignmentService::cyclesForPlan($proof->pricingPlan), true))
                                                    <option value="{{ $reqCycleSel }}" selected>{{ \App\Models\Subscription::getCycleLabel($reqCycleSel) }} (frozen quote)</option>
                                                @endif
                                            </select>
                                            @endif
                                            <div>
                                                <label class="block text-[11px] text-gray-400 mb-1">Amount verified in bank/receipt (PKR)</label>
                                                <input type="number" name="verified_received_amount"
                                                       value="{{ old('verified_received_amount', $proof->amount) }}"
                                                       step="0.01" min="0.01" required
                                                       class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                                <p class="text-[11px] text-gray-500 mt-1">Enter the amount you independently confirmed as received. It must match the server quote before approval.</p>
                                            </div>
                                            @if($ebReview['applies'])
                                            {{-- Slots isi qadam mein: rakhein ya kam karein. Barhane ka
                                                 raasta shop ki apni extra-branch request hai. --}}
                                            <div x-show="applies()" x-cloak>
                                                <label class="block text-[11px] text-gray-400 mb-1">Paid extra branch slots after this renewal</label>
                                                <input type="number" name="extra_branch_slots" x-model="slots" step="1"
                                                       :min="minSlots()" :max="maxSlots" :required="applies()" :disabled="!applies()"
                                                       class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                                <p class="text-[11px] text-gray-500 mt-1">
                                                    Now {{ $ebReview['slots'] }} paid slot(s). This shop has {{ $ebReview['branches'] }} branch(es); the package includes <span x-text="included() === null ? 'unlimited' : included()"></span>.
                                                    <span class="text-amber-400" x-show="minSlots() > 0" x-cloak x-text="'Cannot go below ' + minSlots() + ' — a branch would be left above the limit.'"></span>
                                                    Keep or reduce only; no refund is issued.
                                                </p>
                                            </div>
                                            @endif
                                            <button type="submit" class="w-full px-3 py-2 tn-admin-action tn-admin-action--confirm text-xs font-semibold rounded-lg transition">Approve &amp; Unlock</button>
                                        </form>
                                        </div>
                                    </div>
                                    @endif

                                    <div x-show="panel === 'reject'" x-cloak class="mt-3 text-left bg-gray-800/60 border border-gray-700 rounded-lg p-3 space-y-2 min-w-[240px]">
                                        <form method="POST" action="{{ route('saas.admin.payment-proofs.reject', $proof->id) }}" class="space-y-2">
                                            @csrf
                                            <input type="text" name="reject_reason" maxlength="255" placeholder="Reason (optional)" class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                                            <button type="submit" class="w-full px-3 py-2 tn-admin-action tn-admin-action--danger text-xs font-semibold rounded-lg transition">Confirm Reject</button>
                                        </form>
                                    </div>
                                @else
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ optional($proof->verified_at)->format('d M Y') ?? '—' }}</span>
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="9" class="px-4 py-12 text-center text-gray-500 dark:text-gray-400">No payment proofs found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if($proofs->hasPages())<div class="mt-4">{{ $proofs->links() }}</div>@endif
    @endif
</div>
</x-admin-layout>
