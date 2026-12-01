<x-admin-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold">TaxNest Connect overview</h2>
    </x-slot>

    <div class="mx-auto max-w-6xl space-y-6 px-4 py-6">
        <p>Sandbox records only. Counts reflect the Connect inbox, not verified fiscal acceptance. This page cannot issue credentials, submit invoices, or change settings.</p>
        @if (!$ready)
            <p role="status">Connect foundation migrations are not available.</p>
        @else
            <form method="get" action="{{ route('saas.admin.connect-overview') }}" class="flex flex-wrap items-end gap-4">
                <label class="block">Company ID
                    <input type="number" name="company" min="1" value="{{ $input['company'] ?? '' }}" class="block rounded border-gray-300 text-gray-900">
                </label>
                <label class="block">Branch ID (requires company ID)
                    <input type="number" name="branch" min="1" value="{{ $input['branch'] ?? '' }}" class="block rounded border-gray-300 text-gray-900">
                </label>
                <button type="submit" class="rounded bg-indigo-700 px-4 py-2 text-white">Filter</button>
                <a href="{{ route('saas.admin.connect-overview') }}" class="underline">Reset</a>
            </form>
            @if ($errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif

            <section>
                <h3 class="text-lg font-semibold">Credential records</h3>
                <ul class="list-disc ps-5">
                    @forelse ($grantCounts as $row)
                        <li>{{ $row->service }}: {{ $row->active_count }} with a current key / {{ $row->grant_count }} recorded grants</li>
                    @empty
                        <li>No sandbox credentials in this scope.</li>
                    @endforelse
                </ul>
            </section>

            <section>
                <h3 class="text-lg font-semibold">Invoice inbox</h3>
                <ul class="list-disc ps-5">
                    @forelse ($inboxCounts as $row)
                        <li>{{ $row->service }} / {{ $row->status }}: {{ $row->invoice_count }}</li>
                    @empty
                        <li>No sandbox invoices in this scope.</li>
                    @endforelse
                </ul>
            </section>
        @endif
    </div>
</x-admin-layout>
