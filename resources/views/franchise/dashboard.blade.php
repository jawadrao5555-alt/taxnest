<x-franchise-layout>
<div class="p-6 max-w-7xl mx-auto">
    <h1 class="text-2xl font-bold text-gray-900 dark:text-white mb-6">Franchise Dashboard</h1>

    @if(\App\Services\TaxNestConnect\PartnerBranchConsent::enabled())
        <p class="mb-6"><a class="font-semibold underline" href="{{ route('franchise.connect.customers') }}">TaxNest Connect partner workspace</a></p>
    @elseif(app()->isProduction() && \App\Services\TaxNestConnect\ResellerAccess::enabled() && !session()->has('impersonation') && app(\App\Services\TaxNestConnect\ResellerAccess::class)->profile((int) auth('franchise')->id()))
        <p class="mb-6"><a class="font-semibold underline" href="{{ route('connect.reseller.portal') }}">TaxNest Connect reseller workspace</a></p>
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-8">
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 p-5">
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">My Companies</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ number_format($stats['total_companies']) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 p-5">
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">Pending Company Reviews</p>
            <p class="text-2xl font-bold text-emerald-600">{{ number_format($stats['pending_approvals']) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 p-5">
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">Commission Balance</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white">PKR {{ number_format($stats['commission_balance'], 2) }}</p>
        </div>
    </div>

    <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 p-5">
        <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Recent Companies</h3>
        <div class="space-y-2">
            @forelse($recentCompanies as $company)
            <div class="flex items-center justify-between text-sm border-b border-gray-100 dark:border-gray-800 pb-2">
                <span class="text-gray-900 dark:text-white font-medium">{{ $company->name }}</span>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $company->created_at->diffForHumans() }}</span>
            </div>
            @empty
            <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">No companies yet</p>
            @endforelse
        </div>
    </div>
</div>
</x-franchise-layout>
