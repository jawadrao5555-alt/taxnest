@if(isset($connectEvidence))
    <section class="space-y-3 rounded-lg border p-4" aria-labelledby="connect-inbox-heading">
        <h2 id="connect-inbox-heading" class="text-lg font-semibold">Connect invoice intake evidence</h2>
        <p>This read-only view shows stored inbox states. A queued request is not a confirmed failure. A bare inbox state does not establish provider acknowledgement, fiscal number, QR, printing, readiness or an outage.</p>
        @if($connectEvidence['state'] === 'unavailable')
            <p>Connect inbox evidence is unavailable for the selected scope.</p>
        @else
            <p>Counts cover at most the latest 100 arrivals per route and environment within the selected branch and dates. An inbox queue marker may remain after an acknowledgement. Central provider acceptance, last fiscal success, and counter attribution are Unknown here; the selected counter does not filter these branch records.</p>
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
                        @if($row['backlog_sample']['checked'])
                            <p>Separate stored queue sample: {{ $row['backlog_sample']['checked'] }} checked in insertion order; {{ $row['backlog_sample']['outside_visible_sample'] }} did not appear in the date/capped sample ({{ $row['backlog_sample']['before_period'] }} before selected dates). This is not a complete backlog count.</p>
                        @endif
                        @if(isset($row['connect_lab_proof']))
                            @if(array_sum($row['connect_lab_proof']) === 0)
                                <p>Sandbox IMS: No retained queued arrivals sampled. Central acceptance: Unknown.</p>
                            @else
                                <p>Sandbox IMS queue markers checked for Lab proof ({{ array_sum($row['connect_lab_proof']) }}): {{ $row['connect_lab_proof']['local_accepted'] }} locally accepted · {{ $row['connect_lab_proof']['local_rejected'] }} locally rejected · {{ $row['connect_lab_proof']['unverified'] }} unverified. Central acceptance: Unknown.</p>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
            @if(isset($connectEvidence['native_lab_proof']))
                <h3 class="font-semibold">Native Lab vendor originals (separate from Connect)</h3>
                @foreach($connectEvidence['native_lab_proof'] as $environment => $proof)
                    <p>{{ ucfirst($environment) }} · {{ $proof['local_accepted'] }} locally accepted · {{ $proof['local_rejected'] }} locally rejected · {{ $proof['unverified'] }} unverified. Central acceptance: Unknown. At most five retained originals sampled.</p>
                @endforeach
            @endif
        @endif
    </section>
@endif
