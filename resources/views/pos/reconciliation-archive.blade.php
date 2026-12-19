@php($isDi = in_array($report->source, ['di-wht', 'di-annual'], true))
<x-dynamic-component :component="$isDi ? 'app-layout' : (in_array($report->source, ['fbr-sales', 'fbr-tax'], true) ? 'fbr-pos-layout' : 'pos-layout')">
    <main class="max-w-3xl mx-auto p-6 space-y-4">
        <h1 class="text-xl font-bold">{{ match ($report->source) { 'sales', 'fbr-sales' => __('pos.sales_summary'), 'pra-tax', 'fbr-tax' => __('pos.tax_reports'), 'hotel-folio' => __('pos.sales_reports'), 'di-wht' => 'DI withholding report', 'di-annual' => 'DI annual tax summary', default => __('pos_history.archive_title') } }}</h1>
        <p>{{ $report->date_from }} → {{ $report->date_to }} · {{ strtoupper($report->tab) }}</p>
        <p>{{ __('pos_history.archive_expiry', ['at' => $report->expires_at]) }}</p>
        @if(!$report->source_complete)
            <p role="status" class="rounded-lg bg-amber-50 text-amber-900 p-3">{{ __('pos_history.archive_partial', ['count' => $report->gap_count]) }}</p>
        @endif
        @if($report->status === 'ready')
            <p>{{ __('pos_history.archive_ready') }}</p>
            <div class="flex flex-wrap gap-3">
                <a class="rounded-lg bg-emerald-700 text-white px-4 py-2" href="{{ route($archivePrefix.'.download', $report->id) }}">{{ __('pos_history.csv') }}</a>
                <a class="rounded-lg bg-indigo-700 text-white px-4 py-2" href="{{ route($archivePrefix.'.manifest', $report->id) }}">{{ __('pos_history.archive_manifest') }}</a>
            </div>

            @if($report->package_status === 'ready')
                <div class="flex gap-3">
                    <a class="underline" href="{{ route($archivePrefix.'.package.download', [$report->id, 'xlsx']) }}">Excel · XLSX</a>
                    <a class="underline" href="{{ route($archivePrefix.'.package.download', [$report->id, 'zip']) }}">ZIP</a>
                </div>
            @elseif(config('queue.default') === 'sync')
                <p role="status">{{ __('pos_history.archive_package_no_worker') }}</p>
            @elseif($report->package_status === 'revoked')
                <p role="status">{{ __('pos_history.archive_package_failed') }}</p>
            @else
                @if($report->package_status === 'failed')
                    <p role="alert">{{ __('pos_history.archive_package_failed') }}</p>
                @else
                    <p>{{ __('pos_history.archive_package_pending') }}</p>
                @endif
                <form method="POST" action="{{ route($archivePrefix.'.package.prepare', $report->id) }}">
                    @csrf
                    <button class="rounded-lg bg-indigo-700 text-white px-4 py-2">{{ __('pos_history.archive_package_prepare') }}</button>
                </form>
            @endif
            <details>
                <summary>{{ __('pos_history.archive_parts') }}</summary>
                <p>{{ __('pos_history.archive_part_help') }}</p>
                <ul>
                    @foreach(json_decode($report->parts ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $part)
                    <li><a class="underline" href="{{ route($archivePrefix.'.download', [$report->id, $part['part']]) }}">{{ __('pos_history.archive_part', ['number' => $part['part'], 'count' => $part['records']]) }}</a></li>
                    @endforeach
                </ul>
            </details>
        @elseif(in_array($report->status, ['failed', 'revoked'], true))
            <p role="alert">{{ __('pos_history.archive_failed') }}</p>
        @else
            @if($report->status === 'queued')
                <p role="status">{{ __('pos_history.archive_capture_queued') }}</p>
            @else
                <p role="status">{{ __('pos_history.archive_progress', ['done' => $report->completed_rows, 'total' => $report->expected_rows]) }}</p>
            @endif
            @if($report->status === 'building')
            <form method="POST" action="{{ route($archivePrefix.'.advance', $report->id) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-indigo-700 text-white px-4 py-2">{{ __('pos_history.archive_continue') }}</button>
            </form>
            @endif
            <a class="underline" href="{{ route($archivePrefix.'.status', $report->id) }}">{{ __('pos_history.archive_refresh') }}</a>
        @endif
        <a class="underline" href="{{ route($isDi ? ($report->source === 'di-wht' ? 'reports.wht' : 'reports.tax-summary') : (in_array($report->source, ['fbr-sales', 'fbr-tax'], true) ? ($report->source === 'fbr-tax' ? 'fbrpos.tax-reports' : 'fbrpos.reports') : ($report->source === 'hotel-folio' ? 'pos.hotel.folios' : 'pos.reports'))) }}">{{ __('pos_history.title') }}</a>
    </main>
</x-dynamic-component>
