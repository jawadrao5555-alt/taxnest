<x-admin-layout>
    <x-slot name="header"><h2 class="text-xl font-semibold">TaxNest Connect</h2></x-slot>
    <div class="mx-auto max-w-5xl space-y-5 px-4 py-6">
        <h3 class="text-lg font-semibold">Production enrollment</h3>
        <p>Check the company and active branch before reviewing a key request. This screen cannot submit invoices.</p>
        <form method="get" action="{{ route('saas.admin.connect-overview') }}" class="flex flex-wrap items-end gap-4">
            <label>Company ID<input class="block rounded text-gray-900" type="number" min="1" required name="company" value="{{ $input['company'] ?? '' }}"></label>
            <label>Branch ID<input class="block rounded text-gray-900" type="number" min="1" name="branch" value="{{ $input['branch'] ?? '' }}"></label>
            <button class="rounded bg-indigo-700 px-4 py-2 text-white">Check enrollment</button>
        </form>
        @if($company)
            <h4 class="font-semibold">{{ $company->name }}</h4>
            @if($summary)
                <p>{{ \App\Services\TaxNestConnect\ProductionGrant::LABELS[$summary['service']] }} · Branch {{ $input['branch'] }}</p>
                @include('connect-developer.production-pairing', ['service' => $summary['service'], 'pairing' => $summary['pairing']])
                <p>{{ $summary['active'] ? 'Active credential' : 'No active credential' }} · {{ $summary['eligible'] ? 'Paid term verified' : 'Paid term unverified' }}</p>
            @endif
        @endif
        <nav class="flex flex-wrap gap-4">
            <a class="underline" href="{{ route('connect.developer.production.admin.queue') }}">Review production key requests</a>
            @foreach($workspaces as $label => $url)
                <a class="underline" href="{{ $url }}">{{ $label }}</a>
            @endforeach
        </nav>
    </div>
</x-admin-layout>
