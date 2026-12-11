@isset($dailyEvidence)
<section id="availability-history" class="space-y-3 rounded border border-gray-700 p-4">
    <div data-history-search hidden>
        <label class="block">Search history by Pakistan date, time or words
            <input type="search" autocomplete="off" maxlength="120" class="block w-full rounded bg-gray-950 p-2 text-white">
        </label>
        <button type="button" class="mt-2 rounded border px-3 py-2">Clear search</button>
        <span role="status" aria-live="polite"></span>
        <p>Search covers only the history loaded here. Missing or omitted records cannot be searched. Clear the search to review all coverage gaps. Product checks below stay unchanged.</p>
    </div>
    <h3 class="font-semibold">Availability history · Pakistan time</h3>
    <p>Local probes run every two minutes. Only finished intervals are shown. Gaps may mean missing logs or a stopped monitor. Neither a gap nor a probe classification proves the cause. An independent external check is still needed during host outages.</p>
    @if($dailyEvidence['history']['partial'])
        <p class="text-amber-300">Partial scan. A file, record or read limit prevented full inspection.</p>
    @endif
    @foreach($dailyEvidence['history']['days'] as $day)
        <details data-history-group>
            <summary class="cursor-pointer {{ $day['failed'] || $day['missing'] ? 'text-amber-300' : '' }}">
                {{ $day['day'] }} · {{ $day['ok'] }} successful probes · {{ $day['failed'] }} failed · {{ $day['missing'] }} of {{ $day['end'] }} intervals unobserved
            </summary>
            <p>Changes by interval start. {{ $day['omitted'] }} earlier changes omitted.</p>
            @foreach($day['changes'] as $change)
                <p data-history-entry>{{ $change['at'] }} · {{ $change['state'] }}</p>
            @endforeach
        </details>
    @endforeach
    <h3 class="font-semibold">Five-minute server history</h3>
    <p>Coverage begins at the collector's first retained slot and that start marker survives deployments. Earlier unavailable history is shown separately and is never counted as a post-start miss. Cache retention is up to 14 days and can end earlier. Missing samples cannot confirm downtime. Mail reflects the last recorded send state, not inbox delivery. Peaks use completed, retained slots only.</p>
    @foreach($dailyEvidence['samples'] as $sample)
        <details data-history-group>
            <summary class="cursor-pointer {{ $sample['missing'] ? 'text-amber-300' : '' }}">
                {{ $sample['date'] }} · {{ $sample['coverage_status'] }} · {{ $sample['observed'] }}/{{ $sample['expected'] }} post-start finished slots recorded · {{ $sample['missing'] }} missing
            </summary>
            <p data-history-entry>Collector started · {{ $sample['collector_started_at'] ?? 'Unknown' }}</p>
            <p data-history-entry>Unavailable finished slots · {{ $sample['unavailable'] }} · excluded from expected and missing{{ $sample['retention_expired'] ? ' · selected day is older than retained cache coverage' : '' }}</p>
            <p data-history-entry>Last verified · {{ $sample['last_verified_at'] ?? 'No retained completed reading' }}</p>
            @foreach($sample['peaks'] as $label => $value)<p data-history-entry>{{ $label }} peak · {{ $value }}</p>@endforeach
            @if($sample['omitted'])<p>{{ $sample['omitted'] }} earlier changes omitted</p>@endif
            @foreach($sample['events'] as $event)<p data-history-entry>{{ $event }}</p>@endforeach
        </details>
    @endforeach
    <h3 class="font-semibold">Recorded events</h3>
    <p>Snapshot time is when someone ran a report. Release time is the last record update. A saved SHA does not verify the current production build. Removed jobs and unsampled periods cannot be reconstructed here.</p>
    @foreach($dailyEvidence['timeline'] as $label => $group)
        <details data-history-group>
            <summary class="cursor-pointer">{{ $label }} · {{ $group === null ? 'Unavailable' : count($group['events']).($group['limited'] ? ' latest shown, older entries omitted' : ' retained') }}</summary>
            @foreach($group['events'] ?? [] as $event)<p data-history-entry class="break-words">{{ $event }}</p>@endforeach
        </details>
    @endforeach
    <h3 id="product-evidence" class="font-semibold">Automatic product activity checks</h3>
    <p>Admin-wide event counts use stored event dates across the product directory, including inactive companies. They can differ from POS business dates. A record alone cannot verify fiscal acceptance, delivery, printing or backup recovery. Limited means over 5,000 rows. “Company check” requires an authorized company selection and is not a fiscal failure.</p>
    @foreach(collect($dailyEvidence['sources'])->groupBy(fn ($row, $key) => explode('.', $key)[0], true) as $product => $rows)
        <details>
            <summary class="cursor-pointer">{{ $product === 'health' ? 'ERP and healthcare' : strtoupper($product) }} · {{ $rows->whereIn('state',['Unavailable','No Data'])->count() }} no-data sources · {{ $rows->where('state','Company check')->count() }} company checks</summary>
            <div class="overflow-x-auto"><table class="w-full text-left">
                <thead><tr><th>Source</th><th>Coverage</th><th>Why</th><th>Rows</th><th>Latest verified event</th><th>Authorized detail</th></tr></thead>
                <tbody>
                @foreach($rows as $key => $row)
                    <tr>
                        <td>{{ str_replace(['.', '_'], ' ', $key) }}</td>
                        <td>{{ $row['state'] }}</td>
                        <td>{{ $row['reason'] }}</td>
                        <td>{{ $row['count'] ?? '—' }}</td>
                        <td>{{ $row['latest'] ?? '—' }}</td>
                        <td><a class="text-indigo-300 hover:underline" href="{{ $row['report_url'] }}">Choose company report</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </details>
    @endforeach
</section>
<script>
(() => {
    const section = document.currentScript.previousElementSibling;
    const controls = section.querySelector('[data-history-search]');
    const input = controls.querySelector('input');
    const status = controls.querySelector('[role=status]');
    const groups = Array.from(section.querySelectorAll('[data-history-group]'), node => ({
        node,
        heading: node.querySelector('summary').textContent.toLowerCase(),
        entries: Array.from(node.querySelectorAll('[data-history-entry]'), row => ({
            row, text: row.textContent.toLowerCase()
        }))
    }));
    let filtering = false;
    function search() {
        const words = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        const active = words.length > 0;
        const matches = text => words.every(word => text.includes(word));
        let shown = 0;
        for (const group of groups) {
            const {node, heading, entries} = group;
            if (active && !filtering) group.wasOpen = node.open;
            let found = matches(heading);
            for (const {row, text} of entries) {
                row.hidden = !matches(heading + ' ' + text);
                if (!row.hidden) found = true;
            }
            node.hidden = !found;
            if (active) node.open = found;
            else if (filtering) node.open = group.wasOpen;
            if (found) shown++;
        }
        filtering = active;
        status.textContent = active ? shown + ' of ' + groups.length + ' loaded history groups match.' : '';
    }
    input.addEventListener('input', search);
    controls.querySelector('button').addEventListener('click', () => {
        input.value = '';
        search();
        input.focus();
    });
    controls.hidden = false;
    search();
})();
</script>
@endisset
