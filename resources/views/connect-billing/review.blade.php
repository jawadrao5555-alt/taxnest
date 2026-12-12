<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Review Connect purchase</title><main><h1>Review Connect purchase</h1>
<p>Quote {{ $reference }} · {{ $terms['service'] }} · PKR {{ number_format($terms['quoted_total_minor'] / 100, 2) }}</p>
@if($terms['service'] === \App\Services\TaxNestConnect\BillingQuoteSnapshot::WHITE_LABEL)
<p>White-label branding only. This purchase grants no fiscal service, credentials or invoice allowance.</p>
@endif
@if($proof)
<p>Payment status <strong>{{ $proof->status }}</strong>. Claimed bank reference {{ $proof->reference }}.</p>
<a href="{{ route('admin.connect.billing.proof.download', [$company, $reference]) }}">Download original proof</a>
@if($proof->status === 'pending')
<p>Verify the transfer against the bank statement before approving the term.</p>
<form method="post" action="{{ route('admin.connect.billing.proof.review', [$company, $reference]) }}">@csrf
<input type="hidden" name="decision" value="approve">
<p><label>Verified bank reference <input name="verified_bank_reference" required></label></p>
<p><label>Received amount in paisa <input type="number" min="1" name="verified_amount_minor" required></label></p>
@if ($active->count() === 1)
<p><label><input type="checkbox" name="renew_from_term" value="{{ $active->first()->id }}">
Apply as a renewal when the current term ends on {{ gmdate('Y-m-d H:i', $active->first()->ends_at_epoch) }} UTC.</label></p>
@endif
<button>Approve verified payment and activate term</button></form>
<form method="post" action="{{ route('admin.connect.billing.proof.review', [$company, $reference]) }}">@csrf
<input type="hidden" name="decision" value="reject">
<p><label>Reason for rejection <input name="reason" maxlength="255" required></label></p><button>Reject payment proof</button></form>
@endif
@else<p>No payment proof has been submitted.</p>@endif
@include('connect-billing.finance', ['reviewing' => true])
@if($errors->any())<ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
</main></html>
