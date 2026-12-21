<x-fbr-pos-layout>
    <main class="mx-auto max-w-4xl space-y-4 px-4 py-6 text-slate-900 dark:text-slate-100 sm:px-6">
        <a class="underline" href="{{ route('fbrpos.settings') }}">Back to settings</a>
        <h1 class="text-2xl font-bold">TaxNest Connect partner consent</h1>
        @if($assignmentKey)
            <p>You can share selected branch names with your approved reseller. Your invoices, credentials, addresses and payment details stay private. Revoke consent here at any time.</p>
        @elseif(app()->isProduction())
            <p>Branch names become available after an administrator authorizes your reseller for this company and you confirm the individual branches.</p>
        @else
            <p>Record or revoke consent for the assigned partner. No branch names are disclosed until there is an active sandbox reseller assignment and you confirm the individual branches again.</p>
        @endif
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
                        @if(\App\Services\TaxNestConnect\PartnerBranchConsent::disclosureEnabled() && $branch->is_active && $partner && ($assignmentKey ? !$effective->contains($branch->id) : !app()->isProduction() && (int) $shares->get($branch->id) !== (int) $partner->id))
                            <form method="POST" action="{{ route('fbrpos.connect-partner.share', $branch->id) }}">
                                @csrf
                                @if($assignmentKey)<input type="hidden" name="assignment_key" value="{{ $assignmentKey }}">@endif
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
        <section aria-labelledby="connect-consent-activity" class="space-y-2">
            <h2 id="connect-consent-activity" class="text-lg font-semibold">Recent consent activity</h2>
            <p>The last 25 consent changes for this company.</p>
            @php($branchNames = $branches->pluck('name', 'id'))
            <ol class="divide-y rounded border">
                @forelse($activity as $event)
                    <li class="flex flex-wrap justify-between gap-2 px-4 py-3">
                        <span>{{ $event['recorded'] ? 'Consent recorded' : 'Consent revoked' }}
                            @if($event['branch_id'] > 0)
                                · {{ $branchNames->get($event['branch_id']) ?? ('Branch #'.$event['branch_id']) }}
                            @endif
                            @if($event['partner_id'] > 0)
                                · Partner #{{ $event['partner_id'] }}
                            @endif
                        </span>
                        @if($event['at'])
                            <time datetime="{{ $event['at']->toIso8601String() }}">{{ $event['at']->format('Y-m-d H:i T') }}</time>
                        @endif
                    </li>
                @empty
                    <li class="px-4 py-3">No consent activity has been recorded.</li>
                @endforelse
            </ol>
        </section>
    </main>
</x-fbr-pos-layout>
