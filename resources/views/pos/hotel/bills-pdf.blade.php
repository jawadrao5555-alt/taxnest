<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:9px}table{width:100%;border-collapse:collapse}th,td{overflow-wrap:break-word;word-wrap:break-word;padding:5px;border-bottom:1px solid #ddd;text-align:left}th{background:#eee}a{color:#123}span{display:block;font-size:8px}</style></head><body>
<h2>{{ $company->name }} · {{ __('hotel_billing.title') }}</h2>
<p>{{ $dateLabel }} · {{ $stream }} · {{ $taxRateLabel }}</p>
@include('pos.partials.tax-report-summary')
@if($printPart ?? null)
<p>{{ __('pos.tr_print_part', ['part' => $printPart['part'], 'first' => $printPart['first'], 'last' => $printPart['last'], 'total' => $printPart['total']]) }}<br>
{{ __('pos.tr_print_live_scope') }}
@if($printPart['next'])<br><a href="{{ $printPart['next'] }}">{{ __('pos.tr_print_next') }}</a>@endif</p>
@endif
@unless($summaryOnly ?? false)
@include('pos.hotel._billing-table', ['billingPdf' => true])
<p>{{ __('hotel_billing.balance_help') }}</p>
@endunless
</body></html>
