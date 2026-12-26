<section class="panel outings" aria-labelledby="dk-requests">
    <div class="bar pad">
        <h2 id="dk-requests">Out requests and extensions</h2>
        <small>{{ count($requests) }} {{ count($requests) === 1 ? 'request' : 'requests' }} &middot; {{ $day }}</small>
    </div>
    @forelse ($requests as $trip)
        @php($person = $rows[$trip->employee_id])
        <div class="outing pad">
            <div>
                <small>{{ $person['number'] }} · {{ $trip->requested }} · {{ $trip->purpose }}</small>
                <p><strong>{{ $person['name'] }}</strong> · {{ $trip->kind === 'exit' ? 'Out for ' : 'Extend by ' }}{{ $trip->minutes }} min</p>
                <p>{{ $trip->reason }}</p>
                <span class="pill {{ $trip->status === 'Approved' ? 'ok' : ($trip->status === 'Rejected' || str_contains($trip->status, 'Review') ? 'warn' : 'neutral') }}">{{ $trip->status }}</span>
            </div>
            @if ($trip->canDecide)
                <form method="POST" class="tools" action="{{ route('hr.dastak.decide', ['organization' => $organization, 'outing' => $trip->id]) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $trip->request_hash }}">
                    <label>Note for {{ $person['number'] }}
                        <input name="note" id="dk-note-{{ $trip->id }}" autocomplete="off" maxlength="180" placeholder="Required to reject">
                    </label>
                    <button type="submit" name="decision" value="approved" id="dk-yes-{{ $trip->id }}">Approve</button>
                    <button type="submit" name="decision" value="rejected" class="reject" id="dk-no-{{ $trip->id }}">Reject</button>
                </form>
            @else
                <div>
                    @if ($trip->decision)
                        <p>HR · {{ ucfirst($trip->decision) }} {{ $trip->decision_note }}</p>
                    @endif
                    @if ($trip->confirmed_at_utc)
                        <p>Office · {{ ucfirst($trip->state) }} {{ $trip->decided_clock }} {{ $trip->local_note }}</p>
                    @elseif ($trip->status === 'Pending')
                        <small>Another approver must review this request.</small>
                    @endif
                </div>
            @endif
        </div>
    @empty
        <p class="pad sub">No requests for this day.</p>
    @endforelse
</section>
