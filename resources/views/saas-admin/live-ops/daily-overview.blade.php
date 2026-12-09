@isset($report['data']['fleet_scope'])
@php
    $data = $report['data'];
    $fleet = $data['fleet_scope'];
    $overall = $data['overall'];
    $show = static fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : ($v ?? 'Unknown');
@endphp
<section class="mb-6 space-y-4 text-sm text-gray-200">
    <h2 class="text-xl font-semibold">Daily Ops · {{ $overall['status'] }}</h2>
    <p>{{ $report['scope']['date_from'] }} through {{ $report['scope']['date_to'] }} · Pakistan time · {{ implode(', ', $report['scope']['product_types']) }}</p>
    @isset($dailyEvidence)
        @include('saas-admin.live-ops.daily-status-board')
    @endisset
    @isset($productCounts)
        <h3 class="font-semibold">All products · admin directory</h3>
        <p>Counts include inactive accounts. Choose a product and company for the same dates. Automatic shop checks below cover the configured POS scope only.</p>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach(\App\Support\ProductCatalog::TYPES as $type)
                <a class="rounded border border-gray-700 p-3 text-indigo-300" href="{{ route('saas.admin.live-ops', ['product'=>$type, 'date_from'=>$report['scope']['date_from'], 'date_to'=>$report['scope']['date_to']]) }}">{{ \App\Support\ProductCatalog::label($type) }} · {{ $productCounts[$type] ?? 0 }} companies · Open diagnostics</a>
            @endforeach
        </div>
        @if(!empty($productCounts['unknown']))<p>Unclassified companies · {{ $productCounts['unknown'] }}. Product checks unavailable.</p>@endif
    @endisset
    @include('saas-admin.live-ops.daily-history')
    <h3 id="daily-details" class="font-semibold">POS coverage</h3>
    <p>No retained completed rows · {{ $data['company_activity']['zero_billing_count'] ?? 'Unknown' }} approved shops. Check saved closes before concluding there were no sales. Ranked billing totals cover returned rows only.</p>
    <p>{{ $fleet['shown'] }} of {{ $fleet['eligible'] }} eligible companies shown · {{ $fleet['review'] }} need review. Missing evidence can hide other issues.</p>
    @foreach(['Critical' => $overall['reasons']['critical'], 'Review' => $overall['reasons']['attention'], 'Coverage gaps' => $overall['unknown'], 'Next checks' => $overall['recommended_owner_actions']] as $label => $items)
        @if($items)
            <div><strong>{{ $label }}</strong><ul class="list-disc pl-5">
                @foreach($items as $item)<li>{{ $item }}</li>@endforeach
            </ul></div>
        @endif
    @endforeach
    <h3 id="system-snapshot" class="font-semibold">System snapshot · {{ $report['timestamp'] }}</h3>
    <p>These readings cannot establish past uptime. A missing heartbeat or an unmeasured check needs investigation.</p>
    <dl class="grid gap-2 sm:grid-cols-3">
        @foreach([
            'CPU load (1 minute)' => 'server_health.cpu.load.1m',
            'Memory used (%)' => 'server_health.memory.used_pct',
            'Disk used (%)' => 'server_health.disk.used_pct',
            'Database connected' => 'database_health.connection_ok',
            'Database ping (ms)' => 'database_health.ping_ms',
            'Realtime probe OK' => 'websocket_agent_health.websocket.ok',
            'Worker heartbeat' => 'queue_worker_health.heartbeat_at',
            'Scheduler heartbeat' => 'scheduler_health.heartbeat_at',
            'Failed jobs (last 24 hours)' => 'queue_worker_health.failed_jobs_last_24h',
            'Stuck jobs' => 'queue_worker_health.stuck_jobs_count',
        ] as $label => $key)
            <div class="rounded border border-gray-700 p-3"><dt>{{ $label }}</dt><dd class="font-semibold break-words">{{ $show(data_get($data, $key)) }}</dd></div>
        @endforeach
    </dl>
    <h3 class="font-semibold">Slow requests by log date · whole server</h3>
    <p>Only requests logged above the configured threshold appear here. Print polling can include normal waiting. Gaps cannot establish uptime. Partial means a read limit, unreadable file or skipped record.</p>
    @foreach($data['slow_history'] as $day)
        <div><strong>{{ $day['day'] }}</strong> · {{ $day['coverage'] }}
            @foreach($day['groups'] as $name => $stats)
                <p>{{ $name }} · {{ $stats['count'] }} logged · longest {{ $stats['max_ms'] }} ms · {{ $stats['http_5xx'] }} HTTP 5xx</p>
            @endforeach
        </div>
    @endforeach
    <h3 class="font-semibold">Activity and diagnostics</h3>
    <p>Open a section for its recorded window and limits. Application logs and current device readings may cover different times. Failed logins in the selected period · {{ $show(data_get($data, 'security_auth.failed_login_count')) }}</p>
    @foreach(['company_activity'=>'Company activity', 'billing_by_company'=>'Retained billing', 'problematic_companies'=>'Company alerts', 'pra_transaction_health'=>'PRA reporting', 'errors'=>'Error summary', 'application_health'=>'Application logs', 'performance'=>'Performance probes', 'websocket_agent_health'=>'Agents and realtime', 'security_auth'=>'Sign-in and security', 'server_health'=>'Host and services', 'queue_worker_health'=>'Queue and email worker', 'scheduler_health'=>'Scheduler', 'database_health'=>'Database'] as $key => $label)
        <details><summary class="cursor-pointer">{{ $label }}</summary><pre class="overflow-auto max-h-64 text-xs">{{ json_encode($data[$key] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>
    @endforeach
    <div id="verification-blockers" class="rounded border border-amber-800 p-3">
        <h3 class="font-semibold">Verification blockers</h3>
        <p>Independent off-host alert delivery, isolated restore rehearsal and physical printer output remain Unverified until their own staged or device evidence is retained. Daily Ops never treats a database ping, Agent signal or saved print job as that proof.</p>
    </div>
</section>
@endisset
