<x-admin-layout>
<section class="p-4 sm:p-6 max-w-3xl mx-auto space-y-4">
    <h1 class="text-2xl font-bold">Lab IMS-only onboarding</h1>
    <p>{{ $company->name }}</p>
    @if($branches->contains(fn ($branch) => $branch->authorized_environment && \App\Services\LabImsOnboarding::canDispatch($company->id, (int) $branch->id, $branch->authorized_environment)))
    <p class="font-bold" data-lab-ims-status>IMS enabled for verified branches only.</p>
    @else
    <p class="font-bold" data-lab-ims-status>Fiscal OFF: vendor invoices cannot be submitted to IMS.</p>
    @endif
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
        @if($branch->setup_case)
            <form method="post" action="{{ route('saas.admin.lab-ims-onboarding.route', $company) }}" class="space-y-2 border rounded p-3">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                <p>Saved route: {{ $branch->authorized_environment ?? 'OFF' }}</p>
                <label class="block">New route
                    <select name="route" class="border rounded px-2 py-1">
                        <option value="off">OFF</option>
                        <option value="sandbox" @disabled(!config('lab-ims.sandbox_enabled'))>IMS sandbox</option>
                        <option value="production" @disabled(!config('lab-ims.production_enabled'))>IMS production</option>
                    </select>
                </label>
                <label class="block">Registered POS ID <input type="text" name="pos_id" class="border rounded px-2 py-1" inputmode="numeric" maxlength="10"></label>
                <label class="block">Reviewed device ID <input type="text" name="device_uid" class="border rounded px-2 py-1" maxlength="64"></label>
                <button type="submit" class="border rounded px-3 py-1">Save fiscal route</button>
                <p>Review the registered device for the branch and environment first. This cannot send historical invoices.</p>
            </form>
        @endif
    @empty
        <p>No active branches. Configure a branch in the company account first.</p>
    @endforelse
</section>
</x-admin-layout>
