@extends('hr.layout')
@section('title', 'Attendance corrections')
@section('content')
    <h1>{{ $team ? 'Team attendance corrections' : 'My attendance corrections' }}</h1>
    <a href="{{ route('hr.organizations.show', compact('organization')) }}">Back to attendance</a>
    @if ($team)
        <p><a href="{{ route('hr.terminal-evidence.index', compact('organization')) }}">Review terminal evidence</a></p>
    @endif
    <section>
        <div class="table">
            <table>
                <thead><tr><th scope="col">Employee and shift</th><th scope="col">Requested time</th><th scope="col">Reason</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td>{{ $row->shift->employee?->full_name ?? 'Employee' }}<br>{{ $row->shift->work_date }}</td>
                            <td>{{ $row->action === 'check_in' ? 'Check-in' : 'Check-out' }}<br>{{ $row->shift->localTime($row->corrected_at_utc) }}</td>
                            <td>{{ $row->reason }}</td>
                            <td>
                                {{ ucfirst($row->status) }}
                                @if ($team && $row->status === 'requested' && (int) $row->requested_by !== $actor)
                                    <form method="POST" action="{{ route('hr.attendance-corrections.review', ['organization' => $organization, 'correction' => $row->id]) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" name="decision" value="approved">Approve correction</button>
                                        <button type="submit" name="decision" value="rejected">Reject correction</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        @if ($rows->total() > 0)
                            <tr><td colspan="4">
                                No attendance corrections on this page.
                                <a href="{{ $rows->url(1) }}">Go to first page</a>
                            </td></tr>
                        @else
                            <tr><td colspan="4">No attendance corrections.</td></tr>
                        @endif
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination">{{ $rows->links() }}</div>
    </section>
@endsection
