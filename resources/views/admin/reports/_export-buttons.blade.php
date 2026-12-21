@php
    $qs = http_build_query(array_filter([
        'date_from' => $from, 'date_to' => $to,
        'company_id' => $companyId, 'branch_id' => $branchId,
        'period' => isset($comparison) ? 'two_year' : null,
        'comparison_as_of' => isset($comparison) ? $to : null,
    ]));
@endphp
<div class="flex flex-wrap items-center gap-2">
    <a href="{{ $route }}?{{ $qs }}&export=pdf" class="tn-admin-report-action tn-admin-report-pdf text-xs font-bold px-3 py-2 rounded">📄 PDF</a>
    <a href="{{ $route }}?{{ $qs }}&export=excel" class="tn-admin-report-action tn-admin-report-apply text-xs font-bold px-3 py-2 rounded">📊 Excel</a>
    <a href="{{ $route }}?{{ $qs }}&export=json" class="tn-admin-report-action tn-admin-report-json text-xs font-bold px-3 py-2 rounded">{ } JSON</a>
</div>
