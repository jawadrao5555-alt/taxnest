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
    @if(($pagination = data_get($report, 'data.detail_pagination')) && $pagination['page_count'] > 1)
        <nav aria-label="Billing company pages" class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <p>Company detail page {{ $pagination['page'] }} of {{ $pagination['page_count'] }}.
                Totals cover the full report. Each page is a fresh reading.</p>
            <form method="post" action="{{ route('saas.admin.live-ops.diagnose') }}" class="flex gap-3">
                @csrf
                <input type="hidden" name="operation" value="{{ $report['operation'] }}">
                <input type="hidden" name="date_from" value="{{ $report['scope']['date_from'] }}">
                <input type="hidden" name="date_to" value="{{ $report['scope']['date_to'] }}">
                @if($report['scope']['company_id'])
                    <input type="hidden" name="company_id" value="{{ $report['scope']['company_id'] }}">
                @endif
                @if($pagination['previous_page'])
                    <button class="tn-ops-link underline" type="submit" name="detail_page" value="{{ $pagination['previous_page'] }}">Previous companies</button>
                @endif
                @if($pagination['next_page'])
                    <button class="tn-ops-link underline" type="submit" name="detail_page" value="{{ $pagination['next_page'] }}">Next companies</button>
                @endif
            </form>
        </nav>
    @endif
    <p class="text-xs tn-ops-muted mb-2">digest {{ $report['artifact_digest'] ?? '' }} · results {{ $report['result_count'] ?? 0 }}</p>
    <pre class="tn-ops-inset border tn-ops-line rounded-xl p-4 text-xs  overflow-auto max-h-[70vh]">{{ json_encode($report['data'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
</div>
</x-admin-layout>
