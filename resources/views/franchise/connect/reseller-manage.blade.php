<x-admin-layout>
<main class="mx-auto max-w-4xl space-y-5 p-6">
    <a class="underline" href="{{ route('connect.reseller.admin') }}">All resellers</a>
    <h1 class="text-2xl font-semibold">{{ $partner->name }}</h1>
    <p>{{ app()->isProduction() ? 'Production' : 'Sandbox' }} reseller status <strong>{{ ucfirst($profile?->state ?? 'not invited') }}</strong></p>
    @php($on = \App\Services\TaxNestConnect\ResellerAccess::enabled())
    @unless($on)<p>Reseller access is paused. Existing permissions can still be revoked.</p>@endunless
    <div class="flex flex-wrap gap-3">
        @foreach(['invite'=>'Invite franchise','approve'=>'Approve accepted invitation','revoke'=>'Revoke reseller access'] as $action=>$label)
            @if(($action==='invite' && $on && $partner->isActive() && in_array($profile?->state,[null,'revoked'],true))
                || ($action==='approve' && $on && $partner->isActive() && $profile?->state==='accepted')
                || ($action==='revoke' && in_array($profile?->state,['invited','accepted','approved'],true)))
            <form method="post" action="{{ route('connect.reseller.transition',[$partner->id,$action]) }}">
                @csrf <input type="hidden" name="generation" value="{{ $profile?->generation ?? 0 }}">
                <button class="rounded border px-4 py-2">{{ $label }}</button>
            </form>
            @endif
        @endforeach
    </div>
    @if($profile?->state==='approved')
        <h2 class="text-lg font-semibold">Company permissions</h2>
        <p>Grant access to owner-approved branch names for an assigned FBR POS company. Owners must then select the branches they want to share.</p>
        <ul class="divide-y">@forelse($companies as $c)
            <li class="flex justify-between gap-3 py-3"><span>{{ $c->name }}</span>
            @if($c->assignment_key || $on)
            <form method="post" action="{{ route('connect.reseller.permission',[$partner->id,$c->id,$c->assignment_key?'revoke':'grant']) }}">
                @csrf <input type="hidden" name="generation" value="{{ $profile->generation }}">
                @if($c->assignment_key)<input type="hidden" name="assignment_key" value="{{ $c->assignment_key }}">@endif
                <button class="underline">{{ $c->assignment_key?'Revoke branch-name access':'Grant branch-name access' }}</button>
            </form>@endif
            </li>
        @empty <li>No eligible assigned companies.</li>@endforelse</ul>
        {{ $companies->links() }}
    @endif
    <h2 class="text-lg font-semibold">Reseller history</h2>
    <ol>@forelse($events as $event)
        <li>{{ $event->created_at }} · {{ ucfirst(str_replace('_',' ',$event->event)) }} · {{ $event->actor_type }} @if($event->company_id) · Company #{{ $event->company_id }} @endif</li>
    @empty<li>No events recorded.</li>@endforelse</ol>
</main>
</x-admin-layout>
