<!DOCTYPE html>
<html lang="{{ ($pdfUrdu ?? false) ? 'ur' : 'en' }}" dir="{{ ($pdfUrdu ?? false) ? 'rtl' : 'ltr' }}">
<head>
<meta charset="UTF-8">
<style>
body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111827; }
table { width: 100%; border-collapse: collapse; }
thead { display: table-header-group; }
th, td { padding: 4px; border: 1px solid #cbd5e1; overflow-wrap: break-word; word-wrap: break-word; }
th { background: #eef2ff; text-align: left; }
.amount, .r { text-align: right; }
a { color: #1e3a8a; }
@if($pdfUrdu ?? false)
body { font-family: 'Jameel Noori Nastaleeq', 'XB Riyaz', 'DejaVu Sans', sans-serif; direction: rtl; }
@endif
</style>
</head>
<body>
<h2>{{ $company->name }} · {{ __('hotel_billing.title') }}</h2>
<p>{{ $manifest['date_label'] }} · {{ strtoupper($manifest['stream']) }} · {{ __('hotel_billing.'.$manifest['payment_state']) }} · {{ $taxRateLabel }}</p>
<p>{{ __('pos.hotel_print_snapshot', ['part' => $part, 'parts' => $parts, 'time' => $manifest['captured_at'], 'count' => $manifest['matched_rows']]) }}
@if($next)<br><a href="{{ $next }}">{{ __('pos.tr_print_next') }}</a>@endif</p>
@include('pos.partials.tax-report-summary')
<table>
<thead><tr>
<th>{{ __('pos.th_pos_invoice_no') }}</th><th>{{ __('pos.th_date') }}</th><th>{{ __('pos.hotel_guest') }} / {{ __('pos.hotel_room') }}</th>
<th>{{ __('pos.th_payment') }}</th><th>{{ __('pos.tr_col_taxable') }}</th><th>{{ __('pos.th_tax_amt') }}</th><th>{{ __('pos.total_word') }}</th>
<th>{{ __('hotel_billing.stay_paid') }}</th><th>{{ __('hotel_billing.stay_due') }}</th><th>{{ __('pos.pra_word') }}</th>
</tr></thead>
<tbody>
@forelse($rows as $row)
<tr>
<td>{{ $row['invoice'] }} @if($row['credit']) {{ __('pos.credit_note_badge') }} @endif</td>
<td>{{ $row['date'] }}</td><td>{{ $row['guest'] }} / {{ $row['room'] }}<br>{{ $row['stay'] }}</td><td>{{ $row['payment'] }}</td>
@foreach(['base', 'tax', 'total', 'stay_paid', 'stay_due'] as $key)
<td class="amount">{{ number_format($row[$key], 2) }}</td>
@endforeach
<td>{{ $row['pra_status'] }}<br>{{ $row['fiscal'] }}</td>
</tr>
@empty
<tr><td colspan="10">{{ __('pos.no_transactions_for_filters') }}</td></tr>
@endforelse
</tbody></table>
<p>{{ __('hotel_billing.balance_help') }}</p>
</body>
</html>
