@if(isset($connectEvidence))
    <section class="space-y-3 rounded-lg border p-4" aria-labelledby="connect-inbox-heading">
        <h2 id="connect-inbox-heading" class="text-lg font-semibold">Connect invoice intake evidence</h2>
        <p>This read-only view shows stored inbox states. A queued request is not a confirmed failure. A bare inbox state does not establish provider acknowledgement, fiscal number, QR, printing, readiness or an outage.</p>
        @if($connectEvidence['state'] === 'unavailable')
            <p>Connect inbox evidence is unavailable for the selected scope.</p>
        @else
            <p>Counts cover at most the latest 100 arrivals per route and environment within the selected branch and dates. Older requests may still be waiting. Provider acceptance, last fiscal success and failure details: Unknown in this view.</p>
            <ul class="space-y-2">
                @foreach($connectEvidence['routes'] as $row)
                    <li class="rounded border p-2">
                        <span class="font-semibold">{{ $row['service'] }} · {{ ucfirst($row['environment']) }}</span>:
                        @if(array_sum($row['counts']) === 0)
                            No retained inbox arrivals in this period.
                        @else
                            Received {{ $row['counts']['received'] }} · Queued {{ $row['counts']['queued'] }} · Other unverified {{ $row['counts']['other_unverified'] }}.
                            @if($row['oldest_sampled_queue_entry_at'])
                                Oldest sampled queued arrival (stored time): {{ $row['oldest_sampled_queue_entry_at'] }}.
                            @endif
                            @if($row['truncated'])
                                Sample capped; these are not complete counts.
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
