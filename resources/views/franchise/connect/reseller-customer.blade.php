<x-franchise-layout>
<main class="mx-auto max-w-3xl space-y-4 p-6">
    <a class="underline" href="{{ route('connect.reseller.portal') }}">Reseller workspace</a>
    <h1 class="text-2xl font-semibold">{{ $companyName }}</h1>
    <h2 class="text-lg font-semibold">Branches shared by the owner</h2>
    <ul class="divide-y">@forelse($branches as $name)<li class="py-2">{{ $name }}</li>
        @empty<li>No active branches are currently shared.</li>@endforelse</ul>
</main>
</x-franchise-layout>
