<section class="mx-6 my-4 space-y-4" aria-label="Reporting and fee controls">
    <h2 class="text-lg font-semibold">Reporting and fees · {{ $company->name }} (#{{ $company->id }})</h2>
    @include('pos.partials.reporting-preference', ['channel' => 'pra', 'superAdmin' => true])
    @include('pos.partials.reporting-preference', ['channel' => 'ims', 'superAdmin' => true])
    @if(\Illuminate\Support\Facades\Schema::hasTable('pos_ims_profiles'))
        @include('pos.ims.fee-preference', ['superAdmin' => true, 'fromCompanyDetails' => true] + \App\Services\PosImsFeePreference::describe($company))
    @else
        <p>FBR POS Rs 1 fee · Not verified. IMS setup is unavailable.</p>
    @endif
</section>
