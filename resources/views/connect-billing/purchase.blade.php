<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Connect purchase</title><main><h1>Connect purchase</h1>
<p>{{ $terms['service'] }} · {{ $terms['term_months'] }} month(s) · PKR {{ number_format($terms['quoted_total_minor'] / 100, 2) }}</p>
@if($terms['service'] === \App\Services\TaxNestConnect\BillingQuoteSnapshot::WHITE_LABEL)
<p>White-label branding add-on. This term covers branding only and includes no fiscal submissions or usage charges.</p>
@else<p>Included invoices {{ number_format($terms['invoice_allowance']) }}. Price per additional accepted invoice PKR {{ number_format($terms['overage_unit_minor'] / 100, 2) }}.</p>@endif
<p>Quote {{ $quote }} expires on {{ $terms['expires_on'] }}.</p>
@if($usage !== null)<p>Accepted invoices {{ $usage['accepted_count'] }}. Accrued overage PKR {{ number_format($usage['accrued_minor'] / 100, 2) }}.</p>@endif
@if ($payment_status)
<p>Payment status <strong>{{ $payment_status }}</strong></p>
@if ($starts_at_epoch)<p>Term status <strong>{{ $term_status }}</strong>. Purchased period {{ gmdate('Y-m-d H:i', $starts_at_epoch) }} to {{ gmdate('Y-m-d H:i', $ends_at_epoch) }} UTC.</p>@endif
@if ($revoked_at_epoch)<p>This term was revoked.</p>@endif
@elseif($terms['expires_on'] >= today()->toDateString())
<form method="post" enctype="multipart/form-data" action="{{ $submitUrl }}">@csrf
<input type="hidden" name="amount_minor" value="{{ $terms['quoted_total_minor'] }}">
<p><label>Original bank transfer reference <input name="bank_reference" required maxlength="80"></label></p>
<p><label>Transfer date <input name="payment_date" required type="date" max="{{ today()->toDateString() }}"></label></p>
<p><label>Bank payment proof (PDF, JPG or PNG, up to 5 MB) <input name="proof" type="file" required accept=".pdf,.jpg,.jpeg,.png"></label></p>
<button>Submit proof for review</button>
</form>
@endif
@include('connect-billing.finance', ['reviewing' => false])
@if($errors->any())<ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
</main></html>
