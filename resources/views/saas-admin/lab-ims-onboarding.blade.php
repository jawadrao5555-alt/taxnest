<x-admin-layout>
<section class="p-4 sm:p-6 max-w-3xl mx-auto space-y-4">
    <h1 class="text-2xl font-bold">Lab IMS-only onboarding</h1>
    <p>{{ $company->name }}</p>
    <p class="font-bold" data-lab-ims-status>Fiscal OFF: vendor invoices cannot be submitted to IMS.</p>
    <p>Record a sandbox setup case for a branch. This does not change subscriptions, grant Lab ERP access, enable reporting or send historical invoices.</p>
    <p>Before activation: confirm the Lab billing event and tax mapping in writing, obtain a sandbox POS ID and authorized transport, and verify acknowledgement and timeout recovery.</p>
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
    @forelse($branches as $branch)
        <form method="post" action="{{ route('saas.admin.lab-ims-onboarding.store', $company) }}" class="space-y-2 border rounded p-3">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
            <label class="block" for="ims-case-{{ $branch->id }}">{{ $branch->name }} sandbox case</label>
            <input id="ims-case-{{ $branch->id }}" class="border rounded px-2 py-1" type="text" name="setup_case" value="{{ $branch->setup_case }}" placeholder="LAB-123" required maxlength="20">
            <button class="border rounded px-3 py-1" type="submit">Save sandbox setup request</button>
            <p>Use an internal case number only. Do not enter credentials or patient data.</p>
        </form>
    @empty
        <p>No active branches. Configure a branch in the company account first.</p>
    @endforelse
</section>
</x-admin-layout>
