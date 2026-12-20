<x-admin-layout>
<div class="tn-content-rail mx-auto max-w-3xl space-y-4 p-4 sm:p-6">
    <a href="{{ route('saas.admin.companies.show', $company->id) }}" class="underline">Back to company</a>
    <h1 class="text-2xl font-bold">FBR POS fee review</h1>
    <p>{{ $company->name }} · Retail invoices</p>
    <p>This is a fee evidence review. An approved finding can affect future online fees only when checkout activation is enabled. IMS reporting and existing invoices stay unchanged.</p>
    @if(session('success'))<p role="status">{{ session('success') }}</p>@endif
    @if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    @if($outlet['operating'] !== null)
        <p>Operating outlets: {{ $outlet['operating'] }} · Additional branches: {{ $outlet['additional'] }}</p>
    @endif
    @if($activationAvailable)
        <section class="rounded border p-4 space-y-2">
            <h2 class="font-semibold">Single-outlet checkout activation</h2>
            <p>Applies to future cloud-finalized online retail sales only. Offline settlement, IMS reporting, PRA tax and existing invoices remain unchanged.</p>
            @if(config('pra_di_sandbox.reviewed_online_fee') === true)
                <p>Global review is enabled independently. Removing an outlet activation cannot override it.</p>
            @endif
            @if($activation)
                <p>Saved for production POS {{ $activation->production_pos_id }} · finding #{{ $activation->fact_id }}.</p>
                @if(!$finding || $finding['applicable'] || $finding['fact_id'] !== (int) $activation->fact_id || $scope !== $activation->scope_hash)
                    <p>Inactive for this route. Remove the previous activation before choosing a new finding.</p>
                @endif
                <form method="POST" action="{{ route('saas.admin.companies.ims-fee-review.activation', [$company->id, $activation->branch_id, $activation->fact_id]) }}">
                    @csrf
                    <input type="hidden" name="expected_scope_hash" value="{{ $activation->scope_hash }}">
                    <input type="hidden" name="production_pos_id" value="{{ $activation->production_pos_id }}">
                    <label><input type="checkbox" name="confirm_outlet" required> Confirm removal of this outlet activation</label>
                    <button class="block underline" name="action" value="stop">Remove activation</button>
                </form>
            @elseif($finding && !$finding['applicable'] && config('pra_di_sandbox.reviewed_online_fee') !== true)
                <form method="POST" action="{{ route('saas.admin.companies.ims-fee-review.activation', [$company->id, $outlet['key'], $finding['fact_id']]) }}">
                    @csrf
                    <input type="hidden" name="expected_scope_hash" value="{{ $scope }}">
                    <label class="block"><input type="radio" name="production_pos_id" value="{{ $posId }}" required>
                        {{ $company->name }} · {{ $outlet['label'] }} · Production POS {{ $posId }}</label>
                    <label class="block"><input type="checkbox" name="confirm_outlet" required> Confirm authorized activation of reviewed finding #{{ $finding['fact_id'] }} for this registration only</label>
                    <button class="block underline" name="action" value="activate">Activate reviewed Rs 0 fee at this outlet</button>
                </form>
            @else
                <p>No single-outlet activation. A current verified fee non-applicability finding is required.</p>
            @endif
        </section>
    @endif
    @if(!$scope)
        <p>Not verified. A confirmed production IMS registration and one unambiguous active outlet are required for this review. Mixed outlets require independent outlet-level routing.</p>
    @else
        <p>Outlet: {{ $outlet['label'] }} · Production POS ID {{ $posId }}</p>
        <p>Review state: <strong>{{ $finding === null ? 'Not verified' : ($finding['applicable'] ? 'On · verified applicable' : 'Off · verified not applicable') }}</strong></p>
        <form method="POST" action="{{ route('saas.admin.companies.ims-fee-review.record', [$company->id, $outlet['key']]) }}" class="space-y-3 rounded border p-4">
            <h2 class="font-semibold">Record an On/Off decision</h2>
            @csrf
<input type="hidden" name="expected_scope_hash" value="{{ $scope }}">
<label class="block">Reviewed evidence reference <input class="block w-full rounded border" name="evidence_reference" required maxlength="191"></label>
<label class="block">Reviewed evidence SHA-256 <input class="block w-full rounded border" name="evidence_sha256" required pattern="[a-f0-9]{64}" maxlength="64"></label>
<label class="block">Review note <textarea class="block w-full rounded border" name="review_note" required minlength="10" maxlength="400"></textarea></label>
<label class="block"><input name="independent_evidence_reviewed" type="checkbox" value="1" required> I reviewed independent evidence for this exact outlet and POS registration.</label>
            <label class="block">Fee applicability
                <select class="block w-full rounded border" name="finding" required>
                    <option value="">Choose the verified finding</option>
                    <option value="applicable">On · Tier-1 fee applies</option>
                    <option value="not_applicable">Off · Fee does not apply</option>
                </select>
            </label>
            <label class="block">Authority reference <input class="block w-full rounded border" name="authority_reference" required maxlength="191"></label>
            <label class="block">Effective from (UTC, e.g. 2027-01-01T00:00:00Z) <input class="block w-full rounded border" name="effective_from_utc" required></label>
            <label class="block">Effective until (UTC, same format) <input class="block w-full rounded border" name="effective_until_utc" required></label>
            <button type="submit" class="tn-admin-action rounded border px-3 py-2">Save reviewed finding</button>
        </form>
    @endif
    @foreach($withdrawable as $review)
        <form method="POST" action="{{ route('saas.admin.companies.ims-fee-review.withdraw', [$company->id, $review->branch_id, $review->binding_id, $review->fact_id]) }}" class="space-y-3 rounded border p-4">
            <h2 class="font-semibold">Withdraw {{ $review->effective_from_utc > $utcNow ? 'scheduled' : 'effective' }} finding</h2>
            <p>{{ (int) $review->branch_id === 0 ? 'Company default (head office)' : 'Outlet #'.$review->branch_id }} · Registration binding #{{ $review->binding_id }} · Finding #{{ $review->fact_id }}</p>
            @if($review->scope_hash !== $scope)
                <p>Retained registration. This is not the current review scope.</p>
            @endif
            <p>{{ $review->applicable ? 'On' : 'Off' }} · From {{ $review->effective_from_utc }} UTC @if($review->effective_until_utc) until {{ $review->effective_until_utc }} UTC @endif</p>
            <p>Authority: {{ $review->authority_reference }} · Evidence: {{ $review->evidence_reference }}</p>
            @csrf
<input type="hidden" name="expected_scope_hash" value="{{ $review->scope_hash }}">
<label class="block">Reviewed evidence reference <input class="block w-full rounded border" name="evidence_reference" required maxlength="191"></label>
<label class="block">Reviewed evidence SHA-256 <input class="block w-full rounded border" name="evidence_sha256" required pattern="[a-f0-9]{64}" maxlength="64"></label>
<label class="block">Review note <textarea class="block w-full rounded border" name="review_note" required minlength="10" maxlength="400"></textarea></label>
<label class="block"><input name="independent_evidence_reviewed" type="checkbox" value="1" required> I reviewed independent evidence for this exact outlet and POS registration.</label>
            <label class="block">Effective withdrawal (UTC, e.g. 2027-01-01T00:00:00Z) <input class="block w-full rounded border" name="effective_at_utc" required></label>
            <button type="submit" class="tn-admin-action rounded border px-3 py-2">Record withdrawal</button>
        </form>
    @endforeach
    @if($withdrawable->hasPages())
        {{ $withdrawable->links() }}
    @endif
</div>
</x-admin-layout>
