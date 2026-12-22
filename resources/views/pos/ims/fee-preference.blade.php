<section class="card rounded border p-4 space-y-2" aria-labelledby="fee-preference-heading">
    <h2 id="fee-preference-heading" class="font-semibold">FBR POS Rs 1 fee · new online bills</h2>
    <p>The saved preference applies only to eligible new retail bills finalized in the cloud. Checkout rechecks the registration and evidence for each bill. Offline and Local Core settlement, PRA tax, IMS reporting and existing invoices stay unchanged.</p>
    @if(!$activationAvailable)
        <p>Fee settings are unavailable. Contact support.</p>
    @elseif(config('pra_di_sandbox.reviewed_online_fee') === true)
        <p>Global review is already enabled. Individual changes are unavailable.</p>
    @elseif(session()->has('impersonation'))
        <p>Sign in directly to change this preference.</p>
    @elseif(($available ?? false) && !$activation && !$superAdmin && $scope && (!$preference || $preference->fee_on || $preference->scope_hash === $scope))
        @php
            $control = \App\Services\PosImsFeePreference::toolbar($company, compact('activation', 'activationAvailable', 'available', 'scope', 'posId', 'outlet', 'preference'));
            $override = \App\Services\PosImsFeePreference::billingOverride($company, $posId, $finding);
        @endphp
        <p>Saved preference · {{ $control['on'] ? 'On' : 'Off' }} · {{ $outlet['label'] }} · Production POS {{ $posId }}</p>
        @if($override)<p>{{ ($finding['applicable'] ?? false) ? 'On · required. ' : '' }}{{ $override }}</p>@endif
        @include('pos.ims.owner-fee-toggle')
    @elseif(isset($preference) && !$preference->fee_on)
        <p>Saved preference · Off for production POS {{ $preference->production_pos_id }}. Manage this preference in company settings.</p>
        @if($preference->scope_hash !== $scope)
            <p>Inactive for this route.</p>
            @unless($superAdmin)
                @php
                    $control = \App\Services\PosImsFeePreference::toolbar($company, compact('activation', 'activationAvailable', 'available', 'scope', 'posId', 'outlet', 'preference'));
                @endphp
                @include('pos.ims.owner-fee-toggle')
            @endunless
        @endif
    @else
        @if(!$scope)
            <p>Not verified. Off requires one unambiguous outlet and confirmed production POS registration.</p>
        @elseif(!$finding)
            <p>Not verified. Off requires independent evidence and a current authority review for this production POS.</p>
        @elseif($finding['applicable'])
            <p>On · required. The current authority review requires the fee for this registration.</p>
        @endif
        @if($activation)
            <p>Saved preference · Off for production POS {{ $activation->production_pos_id }}</p>
            @if(!$finding || $finding['applicable'] || $finding['fact_id'] !== (int) $activation->fact_id || $scope !== $activation->scope_hash)
                <p>Inactive for this route. Remove the previous preference before choosing another registration.</p>
            @else
                <p>Eligible cloud checkout only · {{ $outlet['label'] }} · Production POS {{ $activation->production_pos_id }}</p>
            @endif
            <form method="POST" action="{{ $superAdmin ? route('saas.admin.companies.ims-fee-review.activation', [$company->id, $activation->branch_id, $activation->fact_id]) : route('pos.tax-integrations.ims.fee', [$activation->branch_id, $activation->fact_id]) }}">
                @csrf
                @if($fromCompanyDetails ?? false)<input type="hidden" name="from_details" value="1">@endif
                <input type="hidden" name="company_id" value="{{ $company->id }}">
                <input type="hidden" name="expected_scope_hash" value="{{ $activation->scope_hash }}">
                <input type="hidden" name="production_pos_id" value="{{ $activation->production_pos_id }}">
                <label><input type="checkbox" name="confirm_outlet" required> Remove Off for production POS {{ $activation->production_pos_id }}</label>
                <button class="button block underline" name="action" value="stop">On · restore standard fee policy</button>
            </form>
        @elseif($finding && !$finding['applicable'])
            <p>Saved preference · On · standard fee policy</p>
            <form method="POST" action="{{ $superAdmin ? route('saas.admin.companies.ims-fee-review.activation', [$company->id, $outlet['key'], $finding['fact_id']]) : route('pos.tax-integrations.ims.fee', [$outlet['key'], $finding['fact_id']]) }}">
                @csrf
                @if($fromCompanyDetails ?? false)<input type="hidden" name="from_details" value="1">@endif
                <input type="hidden" name="company_id" value="{{ $company->id }}">
                <input type="hidden" name="expected_scope_hash" value="{{ $scope }}">
                <label class="block"><input type="radio" name="production_pos_id" value="{{ $posId }}" required>
                    {{ $company->name }} · {{ $outlet['label'] }} · Production POS {{ $posId }}</label>
                <label class="block"><input type="checkbox" name="confirm_outlet" required> Confirm Off for this registration only</label>
                <button class="button block underline" name="action" value="activate">Off · Activate reviewed Rs 0 fee</button>
            </form>
        @endif
    @endif
</section>
