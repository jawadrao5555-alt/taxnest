<x-franchise-layout>
<main class="mx-auto max-w-3xl space-y-5 p-6">
    <h1 class="text-2xl font-semibold">Connect reseller workspace</h1>
    <p>Your {{ app()->isProduction() ? 'production' : 'sandbox' }} reseller status is <strong>{{ $profile->state }}</strong>.</p>
    @if($profile->state==='invited')
        <p>Your franchise has been invited. After you accept, a super administrator will review your request.</p>
        <form method="post" action="{{ route('connect.reseller.accept') }}">@csrf
            <input type="hidden" name="generation" value="{{ $profile->generation }}"><button class="rounded border px-4 py-2">{{ app()->isProduction() ? 'Accept reseller invitation' : 'Accept sandbox invitation' }}</button>
        </form>
    @elseif($profile->state==='accepted')
        <p>Your acceptance is recorded. Company access becomes available after approval and a separate assignment.</p>
    @elseif($profile->state==='approved')
        @if(\App\Services\TaxNestConnect\PartnerArt::enabled())<p><a href="{{ route('connect.reseller.art.index') }}">Branch artwork permissions</a></p>@endif
        <h2 class="text-lg font-semibold">Authorized companies</h2>
        <ul>@forelse($companies as $c)<li><a class="underline" href="{{ route('connect.reseller.customer',$c->id) }}">{{ $c->name }}</a></li>
            @empty<li>No companies have been authorized.</li>@endforelse</ul>
        {{ $companies->links() }}
    @endif
    <h2 class="text-lg font-semibold">Profile history</h2>
    <ol>@foreach($events as $event)<li>{{ $event->created_at }} · {{ ucfirst(str_replace('_',' ',$event->event)) }}</li>@endforeach</ol>
</main>
</x-franchise-layout>
