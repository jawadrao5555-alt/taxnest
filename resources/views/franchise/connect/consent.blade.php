<x-fbr-pos-layout>
    <main class="mx-auto max-w-4xl space-y-4 px-4 py-6 text-slate-900 dark:text-slate-100 sm:px-6">
        <a class="underline" href="{{ route('fbrpos.settings') }}">Back to settings</a>
        <h1 class="text-2xl font-bold">TaxNest Connect partner consent</h1>
        <p>Record or revoke permission to share the name of an active branch with your assigned partner. Partner visibility stays off until the sandbox access policy and reassignment safeguards are verified. This does not enable reporting or share invoices, payment details or credentials.</p>
        @if($partner)
            <p>Assigned partner: <strong>{{ $partner->name }}</strong></p>
        @else
            <p>No active partner is assigned. You can still revoke a previous share.</p>
        @endif
        @if(session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif

        <ul class="divide-y rounded border">
            @forelse($branches as $branch)
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <span>{{ $branch->name }} @unless($branch->is_active) · Inactive @endunless</span>
                    <div class="flex flex-wrap items-center gap-3">
                        @if($shares->has($branch->id))
                            <form method="POST" action="{{ route('fbrpos.connect-partner.revoke', $branch->id) }}">
                                @csrf
                                <button class="rounded border px-3 py-1 font-semibold" type="submit">Revoke branch consent</button>
                            </form>
                        @endif
                        @if($branch->is_active && $partner && (int) $shares->get($branch->id) !== (int) $partner->id)
                            <form method="POST" action="{{ route('fbrpos.connect-partner.share', $branch->id) }}">
                                @csrf
                                <input type="hidden" name="partner_id" value="{{ $partner->id }}">
                                <button class="rounded border px-3 py-1 font-semibold" type="submit">Record consent for {{ $partner->name }}</button>
                            </form>
                        @endif
                    </div>
                </li>
            @empty
                <li class="px-4 py-3">No branches exist for this company.</li>
            @endforelse
        </ul>
    </main>
</x-fbr-pos-layout>
