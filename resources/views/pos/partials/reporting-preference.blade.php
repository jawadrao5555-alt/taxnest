@php
    $report = \App\Services\PosReportingPreference::state($company, $channel);
    $label = $channel === 'pra' ? 'PRA reporting · company default' : 'FBR POS / IMS reporting';
@endphp
<section class="card rounded border p-4 space-y-2" data-reporting="{{ $channel }}">
    <h2 class="font-semibold">{{ $label }}</h2>
    <p><strong>{{ $report['enabled'] ? 'On' : 'Off' }}</strong> · {{ ucfirst($report['environment']) }} · POS {{ $report['pos'] ?: 'not configured' }}</p>
    @if($channel === 'pra')
        <p>Applies to new sales by accounts that inherit this default. Explicit cashier reporting and billing scopes stay unchanged.</p>
    @else
        <p>Uses the configured connection and mapping. Unclaimed IMS sales stay queued while Off. Work already in flight can still complete. Check unresolved results against the FBR Live report before taking further action.</p>
        @unless($superAdmin)
            <a class="underline" href="{{ route('pos.tax-integrations.ims.report') }}">Reconcile FBR Live report</a>
        @endunless
    @endif
    @if($report['reason'])
        <p role="status">{{ $report['reason'] }}</p>
    @elseif(!session()->has('impersonation'))
        <form method="POST" action="{{ $superAdmin ? route('saas.admin.companies.reporting', [$company->id, $channel]) : route('pos.reporting.preference', $channel) }}">
            @csrf
            <input type="hidden" name="company_id" value="{{ $company->id }}">
            <input type="hidden" name="revision" value="{{ $report['revision'] }}">
            <input type="hidden" name="enabled" value="{{ $report['enabled'] ? 0 : 1 }}">
            <label class="block"><input name="confirm_reporting" type="checkbox" required> I confirm this change is authorized for {{ $company->name }} and meets its reporting obligations.</label>
            <button type="submit" class="button underline" data-change="{{ $channel }}">Turn {{ $report['enabled'] ? 'Off' : 'On' }} {{ $label }}</button>
        </form>
    @endif
    <p class="text-sm">Reload connected counters after saving. Offline counters keep their last configuration until they reconnect. Saved invoices are unchanged.</p>
</section>
