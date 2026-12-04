@extends('hr.layout')
@section('title', 'Request attendance correction')
@section('content')
    <h1>Request attendance correction</h1>
    <p>Shift: {{ $assignment->localTime($assignment->starts_at_utc) }} to {{ $assignment->localTime($assignment->ends_at_utc) }}</p>
    <section>
        <form method="POST" action="{{ route('hr.attendance-corrections.store', ['organization' => $organization, 'shift' => $assignment->id]) }}">
            @csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">
            <div class="fields">
                <label>Time to correct
                    <select name="action" required>
                        <option value="check_in" @selected(old('action') === 'check_in')>Check-in</option>
                        <option value="check_out" @selected(old('action') === 'check_out')>Check-out</option>
                    </select>
                </label>
                <label>Actual time ({{ $assignment->timezone }})
                    <input name="corrected_at" type="datetime-local" value="{{ old('corrected_at') }}" required>
                </label>
                <label>Reason <input name="reason" maxlength="500" value="{{ old('reason') }}" required></label>
            </div>
            <button type="submit">Request correction</button>
        </form>
    </section>
    <a href="{{ route('hr.organizations.show', compact('organization')) }}">Back to attendance</a>
@endsection
