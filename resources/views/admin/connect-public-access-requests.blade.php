<x-admin-layout>
<div class="mx-auto max-w-5xl space-y-5 px-4 py-6">
    <a class="underline underline-offset-4" href="{{ route('saas.admin.connect-overview') }}">Back to Connect</a>
    <h1 class="text-2xl font-semibold">Connect developer requests</h1>
    <p>These are unverified requests. Confirm the requester and company owner independently. Marking a request reviewed does not grant branch access, issue a key or send an email.</p>
    @if(\App\Services\TaxNestConnect\ProductionGrant::enabled())
        <a class="underline underline-offset-4" href="{{ route('connect.developer.production.admin.queue') }}">Open separate production key review</a>
    @endif
    @if(session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    <ul class="space-y-4" aria-label="Developer requests">
        @forelse($requests as $row)
            <li class="space-y-2 rounded-lg border border-slate-500 p-4">
                <h2 class="break-all font-semibold">{{ $row->email }}</h2>
                <p>{{ $services[$row->service] ?? 'Unknown service' }} · {{ ucfirst($row->status) }}</p>
                <p>Received {{ $row->created_at }}@if($row->reviewed_at) · Reviewed {{ $row->reviewed_at }} @endif</p>
                @if($row->status === 'pending')
                    <div class="flex flex-wrap gap-3">
                        @foreach(['reviewed' => 'Mark reviewed', 'declined' => 'Decline request'] as $decision => $label)
                            <form method="post" action="{{ route('connect.public.admin.review', ['id' => $row->id, 'decision' => $decision]) }}">
                                @csrf
                                <button type="submit" aria-label="{{ $label }} for {{ $row->email }}" class="rounded border border-slate-500 px-3 py-2 focus-visible:ring-2">{{ $label }}</button>
                            </form>
                        @endforeach
                    </div>
                @endif
            </li>
        @empty
            <li>No developer requests yet.</li>
        @endforelse
    </ul>
    {{ $requests->links() }}
</div>
</x-admin-layout>
