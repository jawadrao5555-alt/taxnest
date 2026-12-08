<x-franchise-layout>
    <main class="mx-auto max-w-4xl space-y-4 px-4 py-6 text-slate-900 dark:text-slate-100 sm:px-6">
        <h1 class="text-2xl font-bold">TaxNest Connect · Partner &amp; Reseller</h1>
        <p>View registration status for companies already assigned to your franchise. An assignment does not authorize fiscal reporting or access to invoice data.</p>

        @if(\Illuminate\Support\Facades\Route::has('connect.reseller.portal') && \App\Services\TaxNestConnect\ResellerAccess::enabled()
            && !session()->has('impersonation') && app(\App\Services\TaxNestConnect\ResellerAccess::class)->profile((int) auth('franchise')->id()))
            <a class="underline" href="{{ route('connect.reseller.portal') }}">Open reseller workspace</a>
        @endif
        <form method="GET" action="{{ route('franchise.connect.customers') }}" class="flex flex-wrap items-end gap-3">
            <label for="connect-review" class="grid gap-1">Registration status
                <select id="connect-review" name="review" class="rounded border bg-white px-2 py-1 dark:bg-slate-900">
                    <option value="">All assigned companies</option>
                    <option value="pending" @selected($review === 'pending')>Pending</option>
                    <option value="approved" @selected($review === 'approved')>Approved</option>
                </select>
            </label>
            <button type="submit" class="rounded border px-3 py-1 font-semibold">Apply filter</button>
        </form>
        @error('review')
            <p role="alert">{{ $message }}</p>
        @enderror

        <ul class="divide-y rounded border">
            @forelse($companies as $company)
                <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <a class="font-semibold underline" href="{{ route('franchise.connect.customers.show', $company->id) }}">{{ $company->name }}</a>
                    <span>{{ $company->status }}</span>
                </li>
            @empty
                <li class="px-4 py-3">No assigned companies match this view.</li>
            @endforelse
        </ul>
        {{ $companies->links() }}
    </main>
</x-franchise-layout>
