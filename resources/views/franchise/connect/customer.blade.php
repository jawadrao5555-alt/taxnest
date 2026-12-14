<x-franchise-layout>
    <main class="mx-auto max-w-4xl space-y-4 px-4 py-6 text-slate-900 dark:text-slate-100 sm:px-6">
        <a class="underline" href="{{ route('franchise.connect.customers') }}">Back to assigned companies</a>
        <h1 class="text-2xl font-bold">{{ $company->name }}</h1>
        <dl class="grid gap-2 rounded border p-4">
            <dt class="font-semibold">TaxNest account reference</dt>
            <dd>{{ $company->account_code ?: 'Not assigned' }}</dd>
            <dt class="font-semibold">Company registration status</dt>
            <dd>{{ $company->status }}</dd>
        </dl>
        <p>This is a registration view only. It does not indicate fiscal enrolment, authority approval, or permission to act for this company.</p>
    </main>
</x-franchise-layout>
