<x-admin-layout>
<div class="mx-auto max-w-4xl space-y-5 px-4 py-6">
    <h1 class="text-2xl font-semibold">TaxNest Connect</h1>
    <p>Public developer documentation and request intake are available. Production key management is off; company records, credentials and fiscal actions remain unavailable here.</p>
    <div class="flex flex-wrap gap-4">
        <a class="font-medium underline underline-offset-4" href="{{ route('connect.public.admin.queue') }}">Review developer requests</a>
        <a class="font-medium underline underline-offset-4" href="{{ route('connect.public.index') }}">Visit public Developer Portal</a>
    </div>
</div>
</x-admin-layout>
