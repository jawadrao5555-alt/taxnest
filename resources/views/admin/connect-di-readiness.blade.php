<x-admin-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold">Connect Digital Invoicing setup</h2>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-6">
        <a class="underline" href="{{ route('saas.admin.companies.show', $company->id) }}">Back to company</a>
        <h3 class="text-lg font-semibold">{{ $company->name }}</h3>
        <p>These checks use saved TaxNest settings. FBR credential validity and Connect submission require separate verification.</p>

        <section aria-labelledby="connect-purchase-scope-heading">
            <h4 id="connect-purchase-scope-heading" class="font-semibold">Production paid purchase scope</h4>
            <p>{{ $purchaseScopeEligible ? 'Eligible for controlled purchase rollout' : 'Not eligible for controlled purchase rollout' }}</p>
            <p>This is a configuration check only. Production purchases, subscription activation and invoice submission are not enabled here.</p>
        </section>

        <dl class="space-y-2">
            @foreach ($checks as $label => $passed)
                <div class="flex justify-between gap-4 border-b py-2">
                    <dt>{{ $label }}</dt>
                    <dd>{{ $passed ? 'Confirmed' : 'Needs review' }}</dd>
                </div>
            @endforeach
        </dl>

        @if ($branches->isNotEmpty())
            <section>
                <h4 class="font-semibold">Reviewed seller and item profiles by branch</h4>
                <ul class="list-disc ps-5">
                    @foreach ($branches as $branch)
                        <li>{{ $branch->name }} ({{ $branch->id }}) · {{ $profileReady[$branch->id] ? 'Saved profile matches' : 'Needs review' }}</li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-admin-layout>
