<x-fbr-pos-layout>
<div class="max-w-7xl mx-auto">
    @include('fbr-pos.partials.back-link')
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6 gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('pos.tax_reports') }}</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ $reportPeriod['from'] }} → {{ $reportPeriod['to'] }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
        {{-- CSV/PDF export (Task 698 — PRA parity): carries the bill_type filter. --}}
        @if(\Illuminate\Support\Facades\Schema::hasTable(\App\Services\PosReconciliationArchive::TABLE))
            <form method="POST" action="{{ route('fbrpos.sales-archive.create') }}">
                @csrf
                <input type="hidden" name="source" value="fbr-tax">
                <input type="hidden" name="from" value="{{ $reportPeriod['from'] }}">
                <input type="hidden" name="to" value="{{ $reportPeriod['to'] }}">
                @foreach(['branch_id', 'bill_type'] as $key)
                    @if(request()->filled($key))
                        <input type="hidden" name="{{ $key }}" value="{{ request($key) }}">
                    @endif
                @endforeach
                <button class="px-4 py-2 border border-teal-600 rounded-lg text-sm font-semibold">{{ __('pos_history.archive_create') }}</button>
            </form>
        @endif
        <a href="{{ route('fbrpos.tax-reports.csv', request()->all()) }}" class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-lg transition shadow-sm">
            <svg class="w-4 h-4 mr-1.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            {{ __('pos.download_csv') }}
        </a>
        <a href="{{ route('fbrpos.tax-reports.pdf', request()->all()) }}" class="inline-flex items-center px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-semibold rounded-lg transition shadow-sm">
            <svg class="w-4 h-4 mr-1.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
            {{ __('pos.download_pdf') }}
        </a>
        {{-- Bill-type filter (Task 695): all / sales-only / credit-notes-only --}}
        <form method="GET" action="{{ route('fbrpos.tax-reports') }}" class="flex flex-wrap items-center gap-2">
            @if(request()->filled('branch_id'))<input type="hidden" name="branch_id" value="{{ (int) request('branch_id') }}">@endif
            <label for="fbr-tax-date-from">{{ __('From date') }}</label>
            <input id="fbr-tax-date-from" type="date" name="date_from" value="{{ $reportPeriod['from'] }}" required>
            <label for="fbr-tax-date-to">{{ __('To date') }}</label>
            <input id="fbr-tax-date-to" type="date" name="date_to" value="{{ $reportPeriod['to'] }}" required>
            @if($billTypeReady ?? false)
            <label class="text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap">{{ __('pos.lbl_bill_type') }}</label>
            <select name="bill_type" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm px-3 py-2 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition">
                <option value="">{{ __('pos.opt_all_bills') }}</option>
                <option value="sales" {{ ($billTypeFilter ?? '') === 'sales' ? 'selected' : '' }}>{{ __('pos.opt_sales_only') }}</option>
                <option value="returns" {{ ($billTypeFilter ?? '') === 'returns' ? 'selected' : '' }}>{{ __('pos.opt_credit_notes_only') }}</option>
            </select>
            @endif
            <button type="submit" class="rounded bg-blue-700 text-white px-3 py-2">{{ __('Apply filters') }}</button>
        </form>
        </div>
    </div>

    {{-- Credit-note summary line (Task 695): refunds are never hidden — the
         netted monthly figures below already subtract them. --}}
    @if(($billTypeReady ?? false) && ((($billTypeFilter ?? '') === 'returns') || ($monthlyTax->return_count ?? 0) > 0))
    <div class="mb-6 rounded-xl border border-rose-200 dark:border-rose-800 bg-rose-50 dark:bg-rose-900/20 px-4 py-3 flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
        <span class="font-semibold text-rose-700 dark:text-rose-300">{{ __('pos.tr_credit_notes') }}: {{ number_format($monthlyTax->return_count ?? 0) }}</span>
        <span class="text-rose-700 dark:text-rose-300">{{ __('pos.tr_refunded_amount') }}: PKR {{ number_format($monthlyTax->return_amount ?? 0, 2) }}</span>
        <span class="text-rose-700 dark:text-rose-300">{{ __('pos.tr_tax_reversed') }}: PKR {{ number_format($monthlyTax->return_tax ?? 0, 2) }}</span>
        <span class="text-xs text-rose-600/80 dark:text-rose-400/80 basis-full sm:basis-auto">{{ ($billTypeFilter ?? '') === 'returns' ? __('pos.tr_cn_only_note') : __('pos.tr_cn_netted_note') }}</span>
    </div>
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.total_sales_excl_tax') }}</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white mt-1">PKR {{ number_format($monthlyTax->total_sales ?? 0, 2) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.total_tax_collected') }}</p>
            <p class="text-2xl font-bold text-blue-600 mt-1">PKR {{ number_format($monthlyTax->total_tax ?? 0, 2) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.fbr_pos_fee_collected') }}</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white mt-1">PKR {{ number_format($monthlyTax->total_pos_fee ?? 0, 2) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.total_amount_label') }}</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white mt-1">PKR {{ number_format($monthlyTax->billed_total ?? 0, 2) }}</p>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.total_invoices') }}</p>
            <p class="text-2xl font-bold text-gray-900 dark:text-white mt-1">{{ $monthlyTax->invoice_count ?? 0 }}</p>
        </div>
    </div>

    <p class="mb-4">
        {{ __('Cart discounts') }}: PKR {{ number_format($monthlyTax->cart_discount, 2) }} ·
        {{ __('Loyalty redemption') }}: PKR {{ number_format($monthlyTax->loyalty_discount, 2) }}
        @if($monthlyTax->unallocated_adjustment != 0)
            · {{ __('Unallocated bill difference') }}: PKR {{ number_format($monthlyTax->unallocated_adjustment, 2) }}
        @endif
    </p>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <h3 class="font-semibold text-gray-900 dark:text-white mb-4">{{ __('pos.fbr_submission_status') }}</h3>
            <div class="space-y-3">
                <div class="flex items-center justify-between p-3 bg-green-50 dark:bg-green-900/20 rounded-lg">
                    <span class="text-sm font-medium text-green-800 dark:text-green-300">{{ __('pos.fbr_submitted') }}</span>
                    <span class="text-lg font-bold text-green-700 dark:text-green-400">{{ $fbrStats->submitted ?? 0 }}</span>
                </div>
                <div class="flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                    <span class="text-sm font-medium text-amber-800 dark:text-amber-300">{{ __('pos.pending_word') }}</span>
                    <span class="text-lg font-bold text-amber-700 dark:text-amber-400">{{ $fbrStats->pending ?? 0 }}</span>
                </div>
                <div class="flex items-center justify-between p-3 bg-red-50 dark:bg-red-900/20 rounded-lg">
                    <span class="text-sm font-medium text-red-800 dark:text-red-300">{{ __('pos.failed_word') }}</span>
                    <span class="text-lg font-bold text-red-700 dark:text-red-400">{{ $fbrStats->failed ?? 0 }}</span>
                </div>
                <div class="flex items-center justify-between p-3 bg-gray-50 dark:bg-gray-800 rounded-lg">
                    <span class="text-sm font-medium text-gray-800 dark:text-gray-300">{{ __('pos.local_offline') }}</span>
                    <span class="text-lg font-bold text-gray-700 dark:text-gray-400">{{ $fbrStats->local_count ?? 0 }}</span>
                </div>
            </div>
        </div>

        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
            <h3 class="font-semibold text-gray-900 dark:text-white mb-4">{{ __('pos.tax_breakdown_by_rate') }}</h3>
    <p>{{ __('A mixed-rate invoice is counted once in each applicable rate row. Value + tax excludes bill-level adjustments.') }}</p>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 table-cards">
                    <thead>
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.tax_rate_col') }}</th>
                            <th class="px-3 py-2 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.invoices_word') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.sales_word') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('pos.tax_word') }}</th>
                            <th>{{ __('Value + tax') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @forelse($taxByRate as $rate)
                        <tr>
                            <td class="px-3 py-2 text-sm font-semibold text-gray-900 dark:text-white">{{ __($rate->rate_label) }}</td>
                            <td class="px-3 py-2 text-sm text-center text-gray-700 dark:text-gray-300">{{ $rate->count }}</td>
                            <td class="px-3 py-2 text-sm text-right text-gray-700 dark:text-gray-300">PKR {{ number_format($rate->sales_total, 2) }}</td>
                            <td class="px-3 py-2 text-sm text-right font-semibold text-blue-600">PKR {{ number_format($rate->tax_total, 2) }}</td>
                            <td class="right text-right">PKR {{ number_format($rate->gross_total, 2) }}</td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="px-3 py-6 text-center text-gray-400">{{ __('pos.no_tax_data') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</x-fbr-pos-layout>
