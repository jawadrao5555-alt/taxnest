<x-admin-layout>
<main class="mx-auto max-w-4xl space-y-5 p-6">
    <h1 class="text-2xl font-semibold">{{ app()->isProduction() ? 'Connect resellers' : 'Connect sandbox resellers' }}</h1>
    <p>Invite an existing franchise. The franchise must accept its invitation before a super administrator can approve it.</p>
    @if(\App\Services\TaxNestConnect\ResellerAccess::enabled())
        <section class="space-y-2 rounded border p-4">
            <h2 class="text-lg font-semibold">External reseller without a login</h2>
            <p>Review the native franchise privileges and commission settings before creating an account. Then return here to invite the franchise. Company permission and owner consent are separate steps.</p>
            <a class="font-semibold underline" href="{{ route('saas.admin.franchises') }}#create-franchise">Open native franchise account setup</a>
        </section>
    @endif
    <ul class="divide-y">
        @forelse($rows as $r)
            <li class="flex items-center justify-between gap-4 py-3"><a class="underline" href="{{ route('connect.reseller.manage',$r->id) }}">{{ $r->name }}</a>
                <span>{{ ucfirst($r->state ?? 'not invited') }} · {{ ucfirst($r->status) }}</span></li>
        @empty <li>No reseller records are available.</li> @endforelse
    </ul>
    {{ $rows->links() }}
</main>
</x-admin-layout>
