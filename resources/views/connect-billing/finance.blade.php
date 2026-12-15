@if($finance)
<section aria-label="Billing documents"><h2>Billing documents</h2>
@if(\App\Services\TaxNestConnect\CommercialRehearsal::finance())
<p>Staging rehearsal. Use fictional bank evidence only. This screen cannot move money.</p>
@endif
@foreach($finance['documents'] as $document)
<article><h3>{{ $document['number'] }}</h3>
<p>{{ $document['kind'] === 'connect_usage' ? 'Accepted invoice overage' : 'Connect purchase' }} · PKR {{ $document['amount'] }}
@if($document['receipt']) · Receipt {{ $document['receipt'] }} @else · No receipt recorded · Due {{ $document['due_on'] }} @endif</p>
@php
    $documentRoute = explode('.', request()->route()->getName())[0].'.connect.purchase.document';
    $invoiceUrl = $reviewing ? route('saas.admin.billing.documents.invoice', [$company, $document['invoice_id']])
        : route($documentRoute, ['invoice', $document['invoice_id']]);
    $receiptUrl = ! $document['receipt_id'] ? null : ($reviewing ? route('saas.admin.billing.documents.receipt', [$company, $document['receipt_id']])
        : route($documentRoute, ['receipt', $document['receipt_id']]));
@endphp
<p><a href="{{ $invoiceUrl }}">Download invoice PDF</a>
@if($receiptUrl) · <a href="{{ $receiptUrl }}">Download receipt PDF</a>@endif</p>
@if($document['lines'])<details><summary>Priced original invoices</summary><table>
<thead><tr><th>Ordinal</th><th>Connect reference</th><th>Accepted (UTC)</th><th>Price (paisa)</th></tr></thead>
<tbody>@foreach($document['lines'] as $line)<tr><td>{{ $line['ordinal'] }}</td><td>{{ $line['reference'] }}</td>
<td>{{ gmdate('Y-m-d H:i:s', $line['accepted_epoch']) }}</td><td>{{ $line['charge_minor'] }}</td></tr>@endforeach</tbody></table></details>@endif
@foreach($document['adjustments'] as $adjustment)
<p>Adjustment #{{ $adjustment['id'] }} · {{ $adjustment['kind'] }} · PKR {{ $adjustment['amount'] }}
@if($adjustment['reverses']) · Reverses #{{ $adjustment['reverses'] }} @endif</p>
@endforeach
@if($reviewing && \App\Services\TaxNestConnect\CommercialRehearsal::finance())
@if($document['kind'] === 'connect_usage')
@if($document['receipt'])<p><a href="{{ route('admin.connect.billing.usage.evidence', [$company, $reference, $document['number']]) }}">Download original reviewed bank evidence</a></p>
@else
<details><summary>Record completed external transfer</summary>
<form method="post" enctype="multipart/form-data" action="{{ route('admin.connect.billing.usage.settle', [$company, $reference]) }}">@csrf
<input type="hidden" name="document_number" value="{{ $document['number'] }}"><input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
<p><label>Verified transfer amount in paisa <input type="number" name="amount_minor" min="1" required></label></p>
<p><label>Original bank reference <input name="bank_reference" maxlength="80" required></label></p>
<p><label>Transfer date <input type="date" name="transfer_on" max="{{ today()->toDateString() }}" required></label></p>
<p><label>Reviewed bank evidence (PDF, PNG or JPG, up to 2 MB) <input type="file" name="proof" accept=".pdf,.png,.jpg,.jpeg" required></label></p>
<button>Record settlement and issue receipt</button></form></details>
@endif
@endif
<details><summary>Record reviewed adjustment</summary>
<form method="post" action="{{ route('admin.connect.billing.adjustments.store', [$company, $reference]) }}">@csrf
<input type="hidden" name="document_number" value="{{ $document['number'] }}"><input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
<p><label>Kind <select name="kind"><option value="credit_note">Credit note</option>
@if($document['receipt'])<option value="refund_record">Externally completed refund</option>@endif<option value="reversal">Reverse a recorded adjustment</option></select></label></p>
<p><label>Amount in paisa <input type="number" name="amount_minor" required min="1"></label></p>
<p><label>Review reason <input name="reason" required maxlength="500"></label></p>
<p><label>External reference for completed refund <input name="external_reference" maxlength="120"></label></p>
<p><label>Original adjustment ID for reversal <input type="number" min="1" name="reverses_adjustment_id"></label></p>
<button>Record adjustment evidence</button></form></details>
@endif
</article>@endforeach
@if($reviewing && $finance['through_ordinal'] !== null && (\App\Services\TaxNestConnect\CommercialRehearsal::finance() || \App\Services\TaxNestConnect\ProductionPurchaseAdmission::usageEnabled((int) $company)))
<h3>Issue an overage invoice</h3><p>The additional original acceptances from {{ $finance['next_ordinal'] }} to {{ $finance['through_ordinal'] }} are available for review.</p>
<form method="post" action="{{ route('admin.connect.billing.usage.issue', [$company, $reference]) }}">@csrf
<input type="hidden" name="request_id" value="{{ \Illuminate\Support\Str::uuid() }}">
<p><label>Last ordinal to include <input name="through_ordinal" type="number" min="{{ $finance['next_ordinal'] }}" max="{{ $finance['through_ordinal'] }}" value="{{ $finance['through_ordinal'] }}" required></label></p>
<p><label>Due date <input name="due_on" type="date" min="{{ today()->toDateString() }}" required></label></p>
<button>Issue invoice for verified overage</button></form>
@endif</section>@endif
