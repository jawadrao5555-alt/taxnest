@extends('hr.layout')
@section('title', 'Terminal evidence review')
@section('content')
    <h1>Terminal evidence review</h1>
    <a href="{{ route('hr.attendance-corrections.index', compact('organization')) }}">Back to attendance corrections</a>
    <p>Not recorded as attendance. These read-only events do not update punches or payroll.</p>
    @if ($terminal !== null)
        <p>Showing Terminal #{{ $terminal }}. <a href="{{ route('hr.terminal-evidence.index', compact('organization')) }}">Show all terminals</a></p>
    @endif
    <section aria-label="Retained terminal events">
        <div class="table">
            <table>
                <thead><tr><th scope="col">Terminal</th><th scope="col">Employee record</th><th scope="col">Action</th><th scope="col">Occurred (UTC)</th><th scope="col">Recorded (UTC)</th></tr></thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td><a href="{{ route('hr.terminal-evidence.index', ['organization' => $organization, 'terminal' => $row['terminal_id']]) }}">Terminal #{{ $row['terminal_id'] }}</a></td>
                            <td>#{{ $row['employee_id'] }}</td>
                            <td>{{ match ($row['action']) {
                                'check_in' => 'Check-in',
                                'check_out' => 'Check-out',
                                default => 'Unknown action',
                            } }}</td>
                            <td>{{ $row['occurred_at_utc'] }}</td>
                            <td>{{ $row['recorded_at_utc'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No terminal evidence on this page.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($nextBefore !== null)
            <p><a href="{{ route('hr.terminal-evidence.index', ['organization' => $organization, 'terminal' => $terminal, 'before' => $nextBefore]) }}">Older events</a></p>
        @endif
    </section>
@endsection
