<form method="GET" action="{{ $action }}" class="tn-admin-report-filters bg-white dark:bg-gray-800 rounded-xl shadow-sm p-4 mb-6 flex flex-wrap items-end gap-3">
    <div>
        <label for="admin-report-period" class="block text-xs font-bold text-slate-700 dark:text-slate-200 mb-1">Period</label>
        <select id="admin-report-period" name="period" class="block rounded-lg tn-admin-report-field text-sm shadow-sm">
            @foreach(['custom' => 'Custom dates', 'daily' => 'Today', 'monthly' => 'Month to date', 'yearly' => 'Year to date', 'two_year' => 'Compare with last year'] as $value => $label)
                <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="report-date-from" class="block text-xs font-bold text-slate-700 dark:text-slate-200 mb-1 uppercase tracking-wide">Custom from</label>
        <input id="report-date-from" type="date" name="date_from" value="{{ old('date_from', $from) }}" class="rounded-lg tn-admin-report-field text-sm shadow-sm">
    </div>
    <div>
        <label for="report-date-to" class="block text-xs font-bold text-slate-700 dark:text-slate-200 mb-1 uppercase tracking-wide">Custom to</label>
        <input id="report-date-to" type="date" name="date_to" value="{{ old('date_to', $to) }}" class="rounded-lg tn-admin-report-field text-sm shadow-sm">
    </div>
    <div>
        <label for="report-company" class="block text-xs font-bold text-slate-700 dark:text-slate-200 mb-1 uppercase tracking-wide">Company</label>
        <input id="report-company" type="number" name="company_id" value="{{ $companyId }}" placeholder="all" class="rounded-lg tn-admin-report-field text-sm shadow-sm w-28">
    </div>
    <div>
        <label for="report-branch" class="block text-xs font-bold text-slate-700 dark:text-slate-200 mb-1 uppercase tracking-wide">Branch</label>
        <input id="report-branch" type="number" name="branch_id" value="{{ $branchId }}" placeholder="all" class="rounded-lg tn-admin-report-field text-sm shadow-sm w-28">
    </div>
    <button type="submit" class="tn-admin-report-action tn-admin-report-apply font-bold px-4 py-2 rounded-lg text-sm">Apply Filters</button>
    @if($errors->any())
        <p role="alert" class="w-full text-sm text-red-700 dark:text-red-300">{{ $errors->first() }}</p>
    @endif
</form>
@include('admin.reports._year-comparison')
