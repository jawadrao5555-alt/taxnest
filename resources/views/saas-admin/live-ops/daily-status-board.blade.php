@php
    $opsData = $report['data'];
    $reportAt = \Illuminate\Support\Carbon::parse($report['timestamp'])->timezone('Asia/Karachi');
    $verifiedAt = $reportAt->format('Y-m-d H:i').' PKT';
    $sampleDays = collect($dailyEvidence['samples'] ?? []);
    $observed = $sampleDays->sum('observed');
    $expected = $sampleDays->sum('expected');
    $missing = $sampleDays->sum('missing');
    $unknownDays = $sampleDays->filter(fn ($day) => ($day['coverage_status'] ?? 'No Data') === 'No Data')->count();
    $coverageStatus = match (true) {
        $missing > 0 || $sampleDays->contains('coverage_status', 'Attention') => 'Attention',
        $sampleDays->isEmpty() || $unknownDays > 0 => 'No Data',
        $expected === 0 => 'Not Applicable',
        $observed === $expected => 'Healthy',
        default => 'Attention',
    };
    $probeDays = collect(data_get($dailyEvidence, 'history.days', []));
    $probeFailed = $probeDays->sum(fn ($day) => (int) ($day['failed'] ?? 0));
    $probeMissing = $probeDays->sum(fn ($day) => (int) ($day['missing'] ?? 0));
    $statusClass = static fn (string $status) => match ($status) {
        'Healthy' => 'border-emerald-700 bg-emerald-950/30 text-emerald-200',
        'Down' => 'border-red-700 bg-red-950/30 text-red-200',
        'Attention', 'Stale' => 'border-amber-700 bg-amber-950/30 text-amber-200',
        'Reporting OFF' => 'border-slate-600 bg-slate-900 text-slate-200',
        default => 'border-gray-700 bg-gray-950/40 text-gray-200',
    };
    $state = static function ($value, string $bad = 'Down') {
        return $value === true ? 'Healthy' : ($value === false ? $bad : 'No Data');
    };
    $heartbeat = static function ($reading) use ($reportAt) {
        $unknown = [
            'status' => 'No Data',
            'detail' => 'No reliable heartbeat was available for this report.',
            'verified' => 'Not verified',
        ];
        $raw = $reading['heartbeat_at'] ?? null;
        $stale = $reading['heartbeat_stale'] ?? null;
        if (!is_string($raw) || !is_bool($stale) || ($reading['heartbeat_availability'] ?? null) !== 'measured') {
            return $unknown;
        }
        // The collector emits ISO timestamps with offsets. Do not infer a
        // heartbeat from the report time or normalize an invalid calendar date.
        $iso = str_ends_with($raw, 'Z') ? substr($raw, 0, -1).'+00:00' : $raw;
        if (str_contains($iso, "\0")) {
            return $unknown;
        }
        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $iso);
        if (!$at || $at->format(\DateTimeInterface::ATOM) !== $iso || $at > $reportAt) {
            return $unknown;
        }
        return [
            'status' => $stale ? 'Stale' : 'Healthy',
            'detail' => $stale ? 'Heartbeat needs review.' : 'Heartbeat was current at report time.',
            'verified' => $at->setTimezone($reportAt->getTimezone())->format('Y-m-d H:i').' PKT',
        ];
    };
    $systemChecks = [
        [
            'name' => 'Database',
            'status' => $state(data_get($opsData, 'database_health.connection_ok')),
            'detail' => data_get($opsData, 'database_health.connection_ok') === true ? 'Connection responded.' : 'No healthy connection was established.',
            'source' => 'Live database probe',
            'verified' => $verifiedAt,
            'link' => '#system-snapshot',
        ],
        [
            'name' => 'Queue worker',
            ...$heartbeat($opsData['queue_worker_health'] ?? []),
            'source' => 'Queue heartbeat',
            'link' => '#system-snapshot',
        ],
        [
            'name' => 'Scheduler',
            ...$heartbeat($opsData['scheduler_health'] ?? []),
            'source' => 'Scheduler heartbeat',
            'link' => '#system-snapshot',
        ],
        [
            'name' => 'Five-minute coverage',
            'status' => $coverageStatus,
            'detail' => $sampleDays->isEmpty()
                ? 'No retained collector coverage.'
                : "Selected dates: $observed/$expected completed post-start slots, $missing missing. Earlier unavailable slots excluded."
                    .($unknownDays ? " $unknownDays ".($unknownDays === 1 ? 'day' : 'days').' without coverage data.' : ''),
            'source' => 'Scheduled platform collector',
            'verified' => $sampleDays->max('last_verified_at') ?? 'Not verified',
            'link' => '#availability-history',
        ],
    ];
    $probeOk = $probeDays->sum(fn ($day) => (int) ($day['ok'] ?? 0));
    $probePartial = (bool) data_get($dailyEvidence, 'history.partial', false);
    $probeStatus = match (true) {
        $probeFailed > 0 => 'Attention',
        $probePartial || $probeMissing > 0 || $probeOk === 0 => 'No Data',
        default => 'Healthy',
    };
    $systemChecks[] = [
        'name' => 'Public website/API probe history',
        'status' => $probeStatus,
        'detail' => "$probeOk successful readings, $probeFailed failed readings and $probeMissing unobserved finished two-minute intervals."
            .($probePartial ? ' Only part of the history was available.' : '')
            .($probeStatus === 'Healthy' ? '' : ' A gap does not prove downtime.'),
        'source' => 'Retained uptime probe log',
        'verified' => $probeOk + $probeFailed > 0 ? $verifiedAt.' (report time)' : 'Not verified',
        'link' => '#availability-history',
    ];
    $healthy = collect($systemChecks)->where('status', 'Healthy')->values()->all();
    $issues = collect($systemChecks)->reject(fn ($item) => $item['status'] === 'Healthy')->values()->all();
    foreach (data_get($opsData, 'overall.reasons.critical', []) as $message) {
        $issues[] = ['name' => 'Critical finding', 'status' => 'Down', 'detail' => $message, 'source' => 'Daily Ops diagnostic', 'verified' => $verifiedAt, 'link' => '#daily-details'];
    }
    foreach (data_get($opsData, 'overall.reasons.attention', []) as $message) {
        $issues[] = ['name' => 'Needs review', 'status' => 'Attention', 'detail' => $message, 'source' => 'Daily Ops diagnostic', 'verified' => $verifiedAt, 'link' => '#daily-details'];
    }
    foreach (data_get($opsData, 'overall.unknown', []) as $message) {
        $issues[] = ['name' => 'Evidence gap', 'status' => 'No Data', 'detail' => $message, 'source' => 'Daily Ops coverage assessment', 'verified' => $verifiedAt, 'link' => '#daily-details'];
    }
    $issues[] = [
        'name' => 'Independent host-down alert',
        'status' => 'No Data',
        'detail' => 'Off-host alert delivery proof was not available to this report. Keep Unverified until a staged alert and recovery are observed.',
        'source' => 'Independent monitor',
        'verified' => 'Unverified',
        'link' => '#verification-blockers',
    ];
    $issues[] = [
        'name' => 'Backup success',
        'status' => 'No Data',
        'detail' => 'A successful backup event is separate from restore proof and is not inferred from server health.',
        'source' => 'Backup evidence',
        'verified' => 'Unverified',
        'link' => '#verification-blockers',
    ];
    $issues[] = [
        'name' => 'Isolated restore',
        'status' => 'No Data',
        'detail' => 'No isolated restore rehearsal proof was available to this report.',
        'source' => 'Restore rehearsal evidence',
        'verified' => 'Unverified',
        'link' => '#verification-blockers',
    ];
    $actions = collect(data_get($opsData, 'overall.recommended_owner_actions', []))
        ->map(fn ($message) => [
            'name' => 'Owner next check',
            'status' => 'Attention',
            'detail' => $message,
            'source' => 'Daily Ops recommendation',
            'verified' => $verifiedAt,
            'link' => '#daily-details',
        ])->values()->all();
    $actions[] = [
        'name' => 'Company-level fiscal checks',
        'status' => 'Not Applicable',
        'detail' => 'Select the authorized company report for unchecked FBR POS or DI evidence. Unchecked does not mean fiscal failure.',
        'source' => 'Product evidence directory',
        'verified' => $verifiedAt,
        'link' => '#product-evidence',
    ];
    $groups = [
        ['title' => 'What is working', 'items' => $healthy],
        ['title' => 'What needs attention', 'items' => $issues],
        ['title' => 'What to do next', 'items' => $actions],
    ];
@endphp
<section aria-labelledby="daily-ops-at-a-glance" class="space-y-4 rounded-xl border border-gray-700 bg-gray-900/60 p-4">
    <div>
        <h2 id="daily-ops-at-a-glance" class="text-xl font-semibold">Daily Ops at a glance</h2>
        <p class="text-gray-400">Read-only · Pakistan time · opening this report does not retry, restart, print or submit anything.</p>
    </div>
    <div class="flex flex-wrap gap-2 text-xs" aria-label="Status meanings">
        @foreach(['Healthy','Attention','Down','Stale','No Data','Not Applicable','Reporting OFF'] as $label)
            <span class="rounded border px-2 py-1 {{ $statusClass($label) }}">{{ $label }}</span>
        @endforeach
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        @foreach($groups as $group)
            <div class="space-y-2">
                <h3 class="font-semibold">{{ $group['title'] }}</h3>
                @forelse($group['items'] as $item)
                    <article class="rounded border p-3 {{ $statusClass($item['status']) }}">
                        <div class="flex items-start justify-between gap-2">
                            <strong>{{ $item['name'] }}</strong>
                            <span class="whitespace-nowrap rounded border px-2 py-0.5 text-xs">{{ $item['status'] }}</span>
                        </div>
                        <p class="mt-1 text-sm">{{ $item['detail'] }}</p>
                        <p class="mt-2 text-xs opacity-80">Verified: {{ $item['verified'] }} · Source: {{ $item['source'] }}</p>
                        <a class="mt-1 inline-block text-xs underline" href="{{ $item['link'] }}">Open detail</a>
                    </article>
                @empty
                    <p class="rounded border border-gray-700 p-3 text-gray-400">No item was produced for this group.</p>
                @endforelse
            </div>
        @endforeach
    </div>
</section>
