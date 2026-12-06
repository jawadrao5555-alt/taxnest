@isset($dailyEvidence)
<section class="space-y-3 rounded border border-gray-700 p-4">
    <h3 class="font-semibold">Availability history · Pakistan time</h3>
    <p>Local probes run every two minutes. Only finished intervals are shown. Gaps may mean missing logs or a stopped monitor. Neither a gap nor a probe classification proves the cause. An independent external check is still needed during host outages.</p>
    @if($dailyEvidence['history']['partial'])
        <p class="text-amber-300">Partial scan. A file, record or read limit prevented full inspection.</p>
    @endif
    @foreach($dailyEvidence['history']['days'] as $day)
        <details>
            <summary class="cursor-pointer {{ $day['failed'] || $day['missing'] ? 'text-amber-300' : '' }}">
                {{ $day['day'] }} · {{ $day['ok'] }} successful probes · {{ $day['failed'] }} failed · {{ $day['missing'] }} of {{ $day['end'] }} intervals unobserved
            </summary>
            <p>Changes by interval start. {{ $day['omitted'] }} earlier changes omitted.</p>
            @foreach($day['changes'] as $change)
                <p>{{ $change['at'] }} · {{ $change['state'] }}</p>
            @endforeach
        </details>
    @endforeach
    <h3 class="font-semibold">Five-minute server history</h3>
    <p>Samples begin after deployment. Cache retention is up to 14 days and can end earlier. Missing samples cannot confirm downtime. Mail reflects the last recorded send state, not inbox delivery. Peaks use available readings only.</p>
    @foreach($dailyEvidence['samples'] as $sample)
        <details>
            <summary class="cursor-pointer">{{ $sample['date'] }} · {{ $sample['missing'] }} of {{ $sample['expected'] }} finished intervals missing</summary>
            @foreach($sample['peaks'] as $label => $value)<p>{{ $label }} peak · {{ $value }}</p>@endforeach
            @if($sample['omitted'])<p>{{ $sample['omitted'] }} earlier changes omitted</p>@endif
            @foreach($sample['events'] as $event)<p>{{ $event }}</p>@endforeach
        </details>
    @endforeach
    <h3 class="font-semibold">Recorded events</h3>
    <p>Snapshot time is when someone ran a report. Release time is the last record update. A saved SHA does not verify the current production build. Removed jobs and unsampled periods cannot be reconstructed here.</p>
    @foreach($dailyEvidence['timeline'] as $label => $group)
        <details>
            <summary class="cursor-pointer">{{ $label }} · {{ $group === null ? 'Unavailable' : count($group['events']).($group['limited'] ? ' latest shown, older entries omitted' : ' retained') }}</summary>
            @foreach($group['events'] ?? [] as $event)<p class="break-words">{{ $event }}</p>@endforeach
        </details>
    @endforeach
    <h3 class="font-semibold">Automatic product activity checks</h3>
    <p>Admin-wide event counts use stored event dates across the product directory, including inactive companies. They can differ from POS business dates. A record alone cannot verify fiscal acceptance, delivery, printing or backup recovery. Limited means over 5,000 rows. Not checked includes specialist sources and checks beyond the time budget.</p>
    @foreach(collect($dailyEvidence['sources'])->groupBy(fn ($row, $key) => explode('.', $key)[0], true) as $product => $rows)
        <details>
            <summary class="cursor-pointer">{{ $product === 'health' ? 'ERP and healthcare' : strtoupper($product) }} · {{ $rows->whereIn('state',['Unavailable','Not checked'])->count() }} of {{ $rows->count() }} sources unavailable or unchecked</summary>
            <div class="overflow-x-auto"><table class="w-full text-left">
                <thead><tr><th>Source</th><th>Coverage</th><th>Rows</th><th>Latest event in range</th></tr></thead>
                <tbody>
                @foreach($rows as $key => $row)
                    <tr><td>{{ str_replace(['.', '_'], ' ', $key) }}</td><td>{{ $row['state'] }}</td><td>{{ $row['count'] ?? '—' }}</td><td>{{ $row['latest'] ?? '—' }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </details>
    @endforeach
</section>
@endisset
