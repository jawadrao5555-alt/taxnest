<x-admin-layout>
<div class="tn-ops-report rounded-xl p-4 sm:p-6 max-w-5xl mx-auto">
    <div class="mb-4 flex items-center justify-between gap-2">
        <div>
            <h1 class="text-2xl font-bold ">Diagnostic report</h1>
            <p class="text-sm tn-ops-muted">{{ $report['operation'] ?? '' }} · {{ $report['report_id'] ?? '' }}</p>
        </div>
        <a href="{{ route('saas.admin.live-ops') }}" class="text-sm tn-ops-link hover:underline">Back</a>
    </div>
    @include('saas-admin.live-ops.plain-daily')
    @include('saas-admin.live-ops.daily-overview')
    @include('saas-admin.live-ops.sales-evidence')
    @isset($agentHealthReport)
        <p class="text-sm mb-2">
            Overall:
            <span class="font-semibold {{ match ($agentHealthReport['overall']) {
                'GREEN' => 'tn-ops-good',
                'ATTENTION' => 'tn-ops-warn',
                default => '',
            } }}">{{ $agentHealthReport['overall'] }}</span>
        </p>
        <p class="whitespace-pre-line text-sm  mb-4">{{ $agentHealthReport['text'] }}</p>
    @else
        <p class="text-sm  mb-4">{{ $report['summary_text'] ?? '' }}</p>
    @endisset
    @if(!empty($report['data']['overall']['status']))
        <p class="text-sm mb-4">
            Overall:
            <span class="font-semibold {{ $report['data']['overall']['status'] === 'CRITICAL' ? 'tn-ops-bad' : ($report['data']['overall']['status'] === 'GREEN' ? 'tn-ops-good' : 'tn-ops-warn') }}">{{ $report['data']['overall']['status'] }}</span>
        </p>
    @endif
    <p class="text-xs tn-ops-muted mb-2">digest {{ $report['artifact_digest'] ?? '' }} · results {{ $report['result_count'] ?? 0 }}</p>
    <pre class="tn-ops-inset border tn-ops-line rounded-xl p-4 text-xs  overflow-auto max-h-[70vh]">{{ json_encode($report['data'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
</div>
</x-admin-layout>
