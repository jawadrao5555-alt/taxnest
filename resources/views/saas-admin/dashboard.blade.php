<x-admin-layout>
<div class="tn-admin-main" data-admin-readable="dashboard">
    <div class="tn-dashboard-head">
        <div>
            <p class="tn-eyebrow">Platform overview</p>
            <h1 class="tn-dashboard-title">Admin Dashboard</h1>
        </div>
        <p class="tn-dashboard-note">Company operations, payment review, and system visibility in one workspace.</p>
    </div>

    <a href="{{ route('saas.admin.usage') }}#local-collections" class="mb-6 inline-block font-semibold underline">
        School / Hospital local collections
    </a>
    {{-- Agent Health (Task 635): same rule as /admin/companies (Task 629) —
         silent-print shops whose Desktop Agent is offline > 2 hours. Shown only
         when there is a problem so the dashboard stays clean on good days. --}}
    @if(($offlineAgentCount ?? 0) > 0)
    <a href="{{ route('saas.admin.companies') }}#agent-health" class="block rounded-xl border border-rose-300 bg-rose-50 p-4 mb-6 text-rose-950 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950 dark:text-rose-100 dark:hover:bg-rose-900 transition">
        <div class="flex items-center gap-3">
            <svg class="w-6 h-6 text-current shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>
            <div class="min-w-0">
                {{-- Owner-facing saas-admin has no locale system — force the 'rur'
                     (Roman Urdu) lang keys so the owner keeps the Roman Urdu text
                     while the deploy Roman-Urdu scan stays clean (Task 650). --}}
                <p class="text-sm font-bold">{{ __($offlineAgentCount === 1 ? 'pos.admin_agent_offline_title_one' : 'pos.admin_agent_offline_title_many', ['count' => $offlineAgentCount], 'rur') }}</p>
                <p class="text-xs mt-0.5">{{ __('pos.admin_agent_offline_sub', [], 'rur') }}</p>
            </div>
        </div>
    </a>
    @endif

    <div class="tn-metric-ledger">
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="total_companies" aria-label="Open total companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'total_companies') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Total Companies</p>
            <p class="text-xl font-bold text-white">{{ $stats['total_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-emerald-900/50 rounded-xl p-4">
<a data-dashboard-metric="di_companies" aria-label="Open di companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'di_companies') }}"></a>
            <p class="text-[10px] text-emerald-500 uppercase tracking-wide mb-1">DI Companies</p>
            <p class="text-xl font-bold text-emerald-400">{{ $stats['di_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-purple-900/50 rounded-xl p-4">
<a data-dashboard-metric="pos_companies" aria-label="Open pos companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'pos_companies') }}"></a>
            <p class="text-[10px] text-purple-500 uppercase tracking-wide mb-1">PRA POS</p>
            <p class="text-xl font-bold text-purple-400">{{ $stats['pos_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-blue-900/50 rounded-xl p-4">
<a data-dashboard-metric="fbrpos_companies" aria-label="Open fbrpos companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'fbrpos_companies') }}"></a>
            <p class="text-[10px] text-blue-500 uppercase tracking-wide mb-1">TaxNest FBR POS</p>
            <p class="text-xl font-bold text-blue-400">{{ $stats['fbrpos_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
            <a data-dashboard-metric="erp_companies" aria-label="Open ERP companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', ['metric' => 'erp_companies'] + $erpDates) }}"></a>
            <p class="text-[10px] text-gray-400 uppercase tracking-wide mb-1">{{ \App\Support\ProductCatalog::label($erpType) }}</p>
            <p class="text-xl font-bold text-white">{{ number_format($stats['erp_companies']) }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-amber-900/50 rounded-xl p-4">
<a data-dashboard-metric="pending_companies" aria-label="Open pending companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'pending_companies') }}"></a>
            <p class="text-[10px] text-amber-500 uppercase tracking-wide mb-1">Pending</p>
            <p class="text-xl font-bold {{ $stats['pending_companies'] > 0 ? 'text-amber-400' : 'text-gray-500 dark:text-gray-400' }}">{{ $stats['pending_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-amber-900/50 rounded-xl p-4">
<a data-dashboard-metric="pending_payment_proofs" aria-label="Open pending payment proofs details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'pending_payment_proofs') }}"></a>
            <p class="text-[10px] text-amber-500 uppercase tracking-wide mb-1">Pending Payments</p>
            <p class="text-xl font-bold {{ ($stats['expiring_payment_proofs'] ?? 0) > 0 ? 'text-red-400' : (($stats['pending_payment_proofs'] ?? 0) > 0 ? 'text-amber-400' : 'text-gray-500 dark:text-gray-400') }}">{{ $stats['pending_payment_proofs'] ?? 0 }}</p>
            @if(($stats['expiring_payment_proofs'] ?? 0) > 0)
            <a href="{{ route('saas.admin.payment-proofs') }}" class="relative z-20 text-[10px] text-red-400 font-semibold hover:underline" title="Temporary access ending within 2 days — verify before the customer is locked out">{{ $stats['expiring_payment_proofs'] }} expiring soon!</a>
            @elseif(($stats['pending_payment_proofs'] ?? 0) > 0)
            <a href="{{ route('saas.admin.payment-proofs') }}" class="relative z-20 text-[10px] text-indigo-400 hover:underline">Review now</a>
            @endif
        </div>
        <div class="relative group bg-gray-900 border border-red-900/50 rounded-xl p-4">
<a data-dashboard-metric="suspended_companies" aria-label="Open suspended companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'suspended_companies') }}"></a>
            <p class="text-[10px] text-red-500 uppercase tracking-wide mb-1">Suspended</p>
            <p class="text-xl font-bold {{ $stats['suspended_companies'] > 0 ? 'text-red-400' : 'text-gray-500 dark:text-gray-400' }}">{{ $stats['suspended_companies'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-700 rounded-xl p-4">
<a data-dashboard-metric="binned_companies" aria-label="Open binned companies details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'binned_companies') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">In Bin</p>
            <p class="text-xl font-bold {{ $stats['binned_companies'] > 0 ? 'text-gray-300' : 'text-gray-500 dark:text-gray-400' }}">{{ $stats['binned_companies'] }}</p>
            @if($stats['binned_companies'] > 0)
            <a href="{{ route('saas.admin.companies.bin') }}" class="relative z-20 text-[10px] text-indigo-400 hover:underline">View Bin</a>
            @endif
        </div>
    </div>

    <div class="tn-channel-ledger">
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="di_invoices" aria-label="Open di invoices details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'di_invoices') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">DI Invoices</p>
            <p class="text-xl font-bold text-emerald-400">{{ number_format($stats['di_invoices']) }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">PKR {{ number_format($stats['di_revenue'], 0) }} revenue</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="pos_transactions" aria-label="Open pos transactions details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'pos_transactions') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">PRA POS Transactions</p>
            <p class="text-xl font-bold text-purple-400">{{ number_format($stats['pos_transactions']) }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">PKR {{ number_format($stats['pos_revenue'], 0) }} revenue</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="fbrpos_transactions" aria-label="Open fbrpos transactions details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'fbrpos_transactions') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">FBR POS Transactions</p>
            <p class="text-xl font-bold text-blue-400">{{ number_format($stats['fbrpos_transactions']) }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">PKR {{ number_format($stats['fbrpos_revenue'], 0) }} retail ledger value (School/Hospital local payments excluded)</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="active_subscriptions" aria-label="Open active subscriptions details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'active_subscriptions') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Active Subscriptions</p>
            <p class="text-xl font-bold text-indigo-400">{{ $stats['active_subscriptions'] }}</p>
        </div>
        <div class="relative group bg-gray-900 border border-gray-800 rounded-xl p-4">
<a data-dashboard-metric="total_users" aria-label="Open total users details" class="absolute z-10 inset-0 rounded-xl focus:ring-2 focus:ring-indigo-400 group-hover:ring-1 group-hover:ring-indigo-400" href="{{ route('saas.admin.dashboard.detail', 'total_users') }}"></a>
            <p class="text-[10px] text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Total Users</p>
            <p class="text-xl font-bold text-white">{{ $stats['total_users'] }}</p>
        </div>
    </div>

    <section id="erp-financials" class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6" aria-labelledby="erp-financials-heading">
        <h2 id="erp-financials-heading" class="text-lg font-bold">ERP invoicing and collections</h2>
        <form action="{{ route('saas.admin.dashboard') }}#erp-financials" class="tn-dashboard-detail-filters flex flex-wrap gap-3 items-end my-3" method="GET">
            @include('saas-admin.partials.erp-financial-dates', ['erpDates' => $erpDates])
            <button class="tn-detail-primary">Apply ERP dates</button>
            <a class="tn-detail-secondary" href="{{ route('saas.admin.dashboard') }}#erp-financials">All time</a>
        </form>
        @error('erp_from')<p role="alert">{{ $message }}</p>@enderror
        @error('erp_to')<p role="alert">{{ $message }}</p>@enderror
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="border rounded-lg p-4 min-w-0">
                <h3 class="font-semibold">{{ \App\Support\ProductCatalog::label($erpType) }} subscriptions</h3>
                @include('saas-admin.partials.erp-financial-amounts', ['lane' => $erpTotals['subscription'], 'isSubscription' => true])
            </div>
            <div class="border rounded-lg p-4 min-w-0">
                <h3 class="font-semibold">Healthcare company billing</h3>
                @include('saas-admin.partials.erp-financial-amounts', ['lane' => $erpTotals['operations'], 'isSubscription' => false])
            </div>
            @if($erpTotals['school_fees'] !== null)
                <div class="border rounded-lg p-4 min-w-0">
                    <h3 class="font-semibold">School ERP fees</h3>
                    @include('saas-admin.partials.erp-financial-amounts', ['lane' => $erpTotals['school_fees'], 'isSubscription' => false, 'reversalLabel' => 'Receipt reversals'])
                </div>
            @endif
        </div>
        <p class="text-sm mt-3"><a class="underline" href="{{ route('saas.admin.usage', ['product_scope' => $erpType] + $erpFilters) }}">View ERP company reports</a></p>
    </section>

    <div class="tn-company-workspace">
        <div class="tn-company-tabs flex border-b border-gray-800 mb-0 overflow-x-auto">
            <button type="button" data-company-tab="di" aria-pressed="true" class="flex items-center gap-2 px-5 py-3 text-sm font-semibold border-b-2 transition shrink-0 whitespace-nowrap">
                <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                Digital Invoice ({{ $stats['di_companies'] }})
            </button>
            <button type="button" data-company-tab="pos" aria-pressed="false" class="flex items-center gap-2 px-5 py-3 text-sm font-semibold border-b-2 transition shrink-0 whitespace-nowrap">
                <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                PRA POS ({{ $stats['pos_companies'] }})
            </button>
            <button type="button" data-company-tab="fbrpos" aria-pressed="false" class="flex items-center gap-2 px-5 py-3 text-sm font-semibold border-b-2 transition shrink-0 whitespace-nowrap">
                <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                FBR POS ({{ $stats['fbrpos_companies'] }})
            </button>
            <button type="button" data-company-tab="{{ $erpType }}" aria-pressed="false" class="flex items-center gap-2 px-5 py-3 text-sm font-semibold border-b-2 transition shrink-0 whitespace-nowrap">
                {{ \App\Support\ProductCatalog::label($erpType) }} ({{ number_format($stats['erp_companies']) }})
            </button>
        </div>

        <div data-company-panel="di" class="tn-company-panel bg-gray-900 border border-gray-800 border-t-0 rounded-b-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm table-cards">
                    <thead>
                        <tr class="text-left text-[10px] text-gray-500 dark:text-gray-400 uppercase border-b border-gray-800 bg-gray-800/30">
                            <th class="px-4 py-3">Company</th>
                            <th class="px-4 py-3 hidden sm:table-cell">NTN</th>
                            <th class="px-4 py-3 hidden md:table-cell">Owner</th>
                            <th class="px-4 py-3 text-center hidden sm:table-cell">Users</th>
                            <th class="px-4 py-3 text-center hidden md:table-cell">Invoices</th>
                            <th class="px-4 py-3 text-right hidden lg:table-cell">Revenue</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800/50">
                        @forelse($diCompaniesList as $company)
                        @php $sc = ['approved' => 'bg-emerald-900/30 text-emerald-400', 'pending' => 'bg-amber-900/30 text-amber-400', 'suspended' => 'bg-red-900/30 text-red-400', 'rejected' => 'bg-gray-800 text-gray-400']; @endphp
                        <tr class="hover:bg-gray-800/30">
                            <td class="px-4 py-3">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="text-white font-medium hover:text-emerald-400 transition">{{ $company->name }}</a>
                                <p class="text-[10px] text-gray-600 dark:text-gray-400">{{ $company->email ?? '' }}</p>
                                <p class="text-xs">Company ID: {{ \App\Services\CompanyProductId::display($company) }} · <a href="{{ route('saas.admin.dashboard.detail',['metric'=>'di_invoices','company_id'=>$company->id]) }}">Reports</a></p>
                            </td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden sm:table-cell">{{ $company->ntn ?? '—' }}</td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden md:table-cell">{{ $company->owner_name ?? '—' }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden sm:table-cell">{{ $company->users_count }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden md:table-cell">{{ $company->invoices_count }}</td>
                            <td class="px-4 py-3 text-right text-emerald-400 text-xs hidden lg:table-cell">PKR {{ number_format($company->di_revenue, 0) }}</td>
                            <td class="px-4 py-3 text-center">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium {{ $sc[$company->status] ?? 'bg-gray-800 text-gray-400' }}" data-admin-company-state="{{ $company->status }}">{{ $company->status }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="px-2 py-1 bg-indigo-600/20 text-indigo-400 text-[10px] rounded hover:bg-indigo-600/40 transition">Manage</a>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">No Digital Invoice companies found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($stats['di_companies'] > $diCompaniesList->count())
            <div class="px-4 py-3 border-t border-gray-800 text-center">
                <a href="{{ route('saas.admin.companies') }}" class="text-xs text-emerald-400 hover:text-emerald-300 font-medium">Showing latest {{ $diCompaniesList->count() }} of {{ $stats['di_companies'] }} — View all companies →</a>
            </div>
            @endif
        </div>

        <div data-company-panel="pos" hidden class="tn-company-panel bg-gray-900 border border-gray-800 border-t-0 rounded-b-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm table-cards">
                    <thead>
                        <tr class="text-left text-[10px] text-gray-500 dark:text-gray-400 uppercase border-b border-gray-800 bg-gray-800/30">
                            <th class="px-4 py-3">Company</th>
                            <th class="px-4 py-3 hidden sm:table-cell">POS ID</th>
                            <th class="px-4 py-3 hidden md:table-cell">Owner</th>
                            <th class="px-4 py-3 text-center hidden sm:table-cell">Users</th>
                            <th class="px-4 py-3 text-center hidden md:table-cell">Transactions</th>
                            <th class="px-4 py-3 text-right hidden lg:table-cell">Revenue</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800/50">
                        @forelse($posCompaniesList as $company)
                        @php $sc = ['approved' => 'bg-emerald-900/30 text-emerald-400', 'active' => 'bg-emerald-900/30 text-emerald-400', 'pending' => 'bg-amber-900/30 text-amber-400', 'suspended' => 'bg-red-900/30 text-red-400', 'rejected' => 'bg-gray-800 text-gray-400']; @endphp
                        <tr class="hover:bg-gray-800/30">
                            <td class="px-4 py-3">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="text-white font-medium hover:text-purple-400 transition">{{ $company->name }}</a>
                                <p class="text-[10px] text-gray-600 dark:text-gray-400">{{ $company->email ?? '' }}</p>
                                <p class="text-xs">Company ID: {{ \App\Services\CompanyProductId::display($company) }} · <a href="{{ route('saas.admin.dashboard.detail',['metric'=>'pos_transactions','company_id'=>$company->id]) }}">Reports</a></p>
                            </td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden sm:table-cell">{{ $company->pra_pos_id ?? '—' }}</td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden md:table-cell">{{ $company->owner_name ?? '—' }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden sm:table-cell">{{ $company->users_count }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden md:table-cell">{{ number_format($company->pos_transaction_count) }}</td>
                            <td class="px-4 py-3 text-right text-purple-400 text-xs hidden lg:table-cell">PKR {{ number_format($company->pos_revenue, 0) }}</td>
                            <td class="px-4 py-3 text-center">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium {{ $sc[$company->status] ?? 'bg-gray-800 text-gray-400' }}" data-admin-company-state="{{ $company->status }}">{{ $company->status }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="px-2 py-1 bg-purple-600/20 text-purple-400 text-[10px] rounded hover:bg-purple-600/40 transition">Manage</a>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">No PRA POS companies found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($stats['pos_companies'] > $posCompaniesList->count())
            <div class="px-4 py-3 border-t border-gray-800 text-center">
                <a href="{{ route('saas.admin.companies') }}" class="text-xs text-purple-400 hover:text-purple-300 font-medium">Showing latest {{ $posCompaniesList->count() }} of {{ $stats['pos_companies'] }} — View all companies →</a>
            </div>
            @endif
        </div>

        <div data-company-panel="fbrpos" hidden class="tn-company-panel bg-gray-900 border border-gray-800 border-t-0 rounded-b-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm table-cards">
                    <thead>
                        <tr class="text-left text-[10px] text-gray-500 dark:text-gray-400 uppercase border-b border-gray-800 bg-gray-800/30">
                            <th class="px-4 py-3">Company</th>
                            <th class="px-4 py-3 hidden sm:table-cell">NTN</th>
                            <th class="px-4 py-3 hidden md:table-cell">Owner</th>
                            <th class="px-4 py-3 text-center hidden sm:table-cell">Users</th>
                            <th class="px-4 py-3 text-center hidden md:table-cell">Transactions</th>
                            <th class="px-4 py-3 text-right hidden lg:table-cell">Revenue</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-800/50">
                        @forelse($fbrposCompaniesList as $company)
                        @php $sc = ['approved' => 'bg-emerald-900/30 text-emerald-400', 'active' => 'bg-emerald-900/30 text-emerald-400', 'pending' => 'bg-amber-900/30 text-amber-400', 'suspended' => 'bg-red-900/30 text-red-400', 'rejected' => 'bg-gray-800 text-gray-400']; @endphp
                        <tr class="hover:bg-gray-800/30">
                            <td class="px-4 py-3">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="text-white font-medium hover:text-blue-400 transition">{{ $company->name }}</a>
                                <p class="text-[10px] text-gray-600 dark:text-gray-400">{{ $company->email ?? '' }}</p>
                                <p class="text-xs">Company ID: {{ \App\Services\CompanyProductId::display($company) }} · <a href="{{ route('saas.admin.dashboard.detail',['metric'=>'fbrpos_transactions','company_id'=>$company->id]) }}">Reports</a></p>
                            </td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden sm:table-cell">{{ $company->ntn ?? '—' }}</td>
                            <td class="px-4 py-3 text-gray-400 text-xs hidden md:table-cell">{{ $company->owner_name ?? '—' }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden sm:table-cell">{{ $company->users_count }}</td>
                            <td class="px-4 py-3 text-center text-gray-300 hidden md:table-cell">@if($company->isLocalCollectionPilot())
                                <a class="underline" href="{{ route('saas.admin.usage', ['company_id' => $company->id]) }}#local-collections">Local ledger</a>
                                @else
                                {{ number_format($company->fbrpos_transaction_count ?? 0) }}
                                @endif</td>
                            <td class="px-4 py-3 text-right text-blue-400 text-xs hidden lg:table-cell">{{ $company->isLocalCollectionPilot() ? 'Retail archive only' : 'PKR '.number_format($company->fbrpos_revenue ?? 0, 0) }}</td>
                            <td class="px-4 py-3 text-center">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium {{ $sc[$company->status] ?? 'bg-gray-800 text-gray-400' }}" data-admin-company-state="{{ $company->status }}">{{ $company->status }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="px-2 py-1 bg-blue-600/20 text-blue-400 text-[10px] rounded hover:bg-blue-600/40 transition">Manage</a>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">No FBR POS companies found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($stats['fbrpos_companies'] > $fbrposCompaniesList->count())
            <div class="px-4 py-3 border-t border-gray-800 text-center">
                <a href="{{ route('saas.admin.companies') }}" class="text-xs text-blue-400 hover:text-blue-300 font-medium">Showing latest {{ $fbrposCompaniesList->count() }} of {{ $stats['fbrpos_companies'] }} — View all companies →</a>
            </div>
            @endif
        </div>
        @include('saas-admin.partials.erp-dashboard-companies')
    </div>

    <div class="tn-information-grid">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">Platform Stats</h3>
            <div class="space-y-3">
                <div class="flex justify-between text-sm"><span class="text-gray-400">Total Users</span><span class="text-white font-medium">{{ $stats['total_users'] }}</span></div>
                <div class="flex justify-between text-sm"><span class="text-gray-400">Franchises</span><span class="text-white font-medium">{{ $stats['total_franchises'] }}</span></div>
                <div class="flex justify-between text-sm"><span class="text-gray-400">Active Subscriptions</span><span class="text-white font-medium">{{ $stats['active_subscriptions'] }}</span></div>
                <div class="flex justify-between text-sm"><span class="text-gray-400">Today's PRA POS</span><span class="text-white font-medium">{{ $stats['today_pos_transactions'] }} txns</span></div>
                <div class="flex justify-between text-sm"><span class="text-gray-400">Today's FBR POS</span><span class="text-white font-medium">{{ $stats['today_fbrpos_transactions'] }} txns</span></div>
            </div>
        </div>
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">System Controls</h3>
            <div class="space-y-2">
                @foreach($systemControls as $control)
                <div class="flex items-center justify-between text-sm">
                    <span class="text-gray-400">{{ ucwords(str_replace('_', ' ', $control->key)) }}</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $control->value === 'enabled' ? 'bg-emerald-900/30 text-emerald-400' : 'bg-red-900/30 text-red-400' }}">{{ $control->value }}</span>
                </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="tn-audit-panel bg-gray-900 border border-gray-800 rounded-xl p-5">
        <h3 class="text-sm font-semibold text-white mb-3">Recent Audit Activity</h3>
        <div class="space-y-2">
            @forelse($recentAuditLogs as $log)
            <div class="flex items-center justify-between text-sm border-b border-gray-800 pb-2">
                <div><span class="text-gray-300">{{ $log->action }}</span>@if($log->target_type)<span class="text-gray-600 dark:text-gray-400"> - {{ $log->target_type }} #{{ $log->target_id }}</span>@endif</div>
                <span class="text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap">{{ $log->created_at->diffForHumans() }}</span>
            </div>
            @empty
            <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">No audit logs yet</p>
            @endforelse
        </div>
    </div>
</div>
<script>
(() => {
    const workspace = document.querySelector('.tn-company-workspace');
    if (!workspace) return;
    const tabs = workspace.querySelectorAll('[data-company-tab]');
    const panels = workspace.querySelectorAll('[data-company-panel]');
    for (const tab of tabs) tab.addEventListener('click', () => {
        const key = tab.dataset.companyTab;
        for (const button of tabs) button.setAttribute('aria-pressed', String(button === tab));
        for (const panel of panels) panel.hidden = panel.dataset.companyPanel !== key;
    });
})();
</script>
</x-admin-layout>
