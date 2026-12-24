@extends('hr.layout')
@section('title', $period->month->format('F Y').' payroll')
@section('content')
    <h1>{{ $period->month->format('F Y') }} payroll</h1>
    <p><a href="{{ route('hr.payroll.index', $workspace->id) }}">{{ $workspace->name }} payroll</a></p>
    @if ($dastak)
        <section aria-labelledby="dastak-payroll">
            <h2 id="dastak-payroll">Dastak salary review</h2>
            @if ($period->isApproved())
                <p>Payroll is locked. Review any later changes separately. Payslips keep their approved values.</p>
            @else
                <p>Compare the office sign-off in PKR with the draft below. Check leave, unpaid time and corrections before approval.</p>
            @endif
            <div class="table">
                <table>
                    <thead><tr>
                        <th scope="col">Employee</th>
                        @foreach (\App\Models\HrPayrollLine::INPUTS as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                        <th scope="col">Office net (PKR)</th>
                        <th scope="col">Review</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($dastak['result'] as $employeeId => $record)
                            @php($salary = $record['salary'])
                            <tr>
                                <th scope="row">{{ $salary->employee_number }}<br>
                                    <small>{{ $record['shifts'] }} shifts · {{ $record['trips'] }} requests</small>
                                </th>
                                @foreach ([...array_keys(\App\Models\HrPayrollLine::INPUTS), 'net'] as $field)
                                    <td>{{ $salary->state === 'withdrawn' ? '—' : number_format($record['amounts'][$field]) }}</td>
                                @endforeach
                                <td>
                                    <strong>{{ $salary->state === 'withdrawn' ? 'Office sign-off withdrawn' : 'Office signed off' }}</strong>
                                    <br><small>Revision {{ $salary->revision }}</small>
                                    @if ($period->isApproved())
                                        @if ($record['outcome'] === 'locked' || $record['conflict'])
                                            <p>Check changes after approval.</p>
                                        @endif
                                    @elseif ($record['recipientChanged'])
                                        <p>Check the employee link and payroll recipient.</p>
                                    @elseif ($record['pending'])
                                        <p>Awaiting attendance or an office decision.</p>
                                    @elseif ($record['conflict'])
                                        <p>Review the {{ $record['flag'] ? 'attendance and ' : '' }}draft.</p>
                                        @if ($canEdit)
                                            @if ($salary->state === 'withdrawn' && $record['hasLine'])
                                                <p>Remove the draft line below or wait for a new sign-off.</p>
                                            @else
                                                <form action="{{ route('hr.payroll.dastak.resolve', [$workspace->id, $period->id, $employeeId]) }}" method="POST">
                                                    @csrf
                                                    <input type="hidden" name="version" value="{{ $period->version }}">
                                                    <input type="hidden" name="dastak_token" value="{{ $dastak['token'] }}">
                                                    <label>Reason for decision
                                                        <input name="reason" required maxlength="500">
                                                    </label>
                                                    @if ($salary->state === 'approved')
                                                        <button type="submit" name="decision" value="apply">Use office amounts</button>
                                                    @endif
                                                    @if ($record['hasLine'])
                                                        <button type="submit" name="decision" value="keep">Keep HR amounts</button>
                                                    @else
                                                        <button type="submit" name="decision" value="omit">Exclude from this payroll</button>
                                                    @endif
                                                </form>
                                            @endif
                                        @endif
                                    @else
                                        <p>{{ match ($record['outcome']) {
                                            'imported' => 'Imported into draft',
                                            'apply' => 'Office amounts accepted',
                                            'keep' => 'HR amounts retained',
                                            default => 'Excluded from payroll',
                                        } }}</p>
                                    @endif
                                    @if ($record['choice'])
                                        <small>{{ $record['choice']->reason }}</small>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    @if ($employees->isNotEmpty())
        <section aria-labelledby="attendance-bonus-review">
            <h2 id="attendance-bonus-review">Annual perfect-attendance bonus review</h2>
            <p>This is a read-only evidence review for {{ $period->month->format('Y') }}. It makes no automatic payroll change. This only checks recorded shifts. An authorized reviewer must confirm the schedule is complete, apply policy and enter any approved bonus.</p>
            <div class="table">
                <table>
                    <thead><tr>
                        <th scope="col">Employee</th>
                        <th scope="col">Verified shifts</th>
                        <th scope="col">Late</th>
                        <th scope="col">Absent</th>
                        <th scope="col">Approved leave</th>
                        <th scope="col">Missing/early checkout</th>
                        <th scope="col">Pending evidence</th>
                        <th scope="col">Result</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($employees as $employee)
                            @php($review = $bonusReviews->get($employee->id))
                            <tr>
                                <th scope="row">{{ $employee->full_name }}<br><small>{{ $employee->employee_number }}</small></th>
                                <td>{{ $review['verified_days'] }} / {{ $review['expected_days'] }}</td>
                                <td>{{ $review['late'] }}</td>
                                <td>{{ $review['absent'] }}</td>
                                <td>{{ $review['leave_used'] }}</td>
                                <td>{{ $review['unauthorized_exits'] }}</td>
                                <td>{{ $review['pending_requests'] }}</td>
                                <td>
                                    <strong>{{ $review['eligible'] ? 'Passes recorded checks' : 'Does not pass recorded checks' }}</strong>
                                    @if ($review['reasons'])<br><small>{{ implode('; ', $review['reasons']) }}</small>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
    @if ($canEdit && $employees->isNotEmpty())
        <section aria-labelledby="payroll-entry">
            <h2 id="payroll-entry">Salary inputs</h2>
            <p>Enter the approved earnings and deductions for this month in PKR. Saving an employee replaces their draft line.</p>
            <form action="{{ route('hr.payroll.lines.store', [$workspace->id, $period->id]) }}" method="POST">
                @csrf
                <input type="hidden" name="version" value="{{ $period->version }}">
                <div class="fields">
                    <label>Employee
                        <select name="employee_id" required>
                            <option value="">Choose employee</option>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}" @selected(old('employee_id') == $employee->id)>
                                    {{ $employee->full_name }} ({{ $employee->employee_number }}){{ $employee->status === 'inactive' ? ' · Inactive' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                    @include('hr.payroll-inputs', ['line' => null])
                </div>
                <button type="submit">Save payroll line</button>
            </form>
        </section>
    @endif

    <section aria-labelledby="payroll-lines">
        <h2 id="payroll-lines">{{ $period->isApproved() ? 'Approved payroll' : 'Draft payroll' }}</h2>
        <div class="table">
            <table>
                <thead><tr>
                    <th scope="col">Employee</th>
                    @foreach (\App\Models\HrPayrollLine::INPUTS as $label)
                        <th scope="col">{{ $label }}</th>
                    @endforeach
                    <th scope="col">Net pay (PKR)</th>
                    @if ($canEdit || $period->isApproved()) <th scope="col">Actions</th> @endif
                </tr></thead>
                <tbody>
                    @forelse ($lines as $line)
                        <tr>
                            <th scope="row">{{ $line->employee_name }}<br><small>{{ $line->employee_number }}</small></th>
                            @foreach (array_keys(\App\Models\HrPayrollLine::INPUTS) as $field)
                                <td>{{ \App\Models\HrPayrollLine::amount($line->{$field.'_minor'}) }}</td>
                            @endforeach
                            <td>{{ \App\Models\HrPayrollLine::amount($line->net_minor) }}</td>
                            @if ($canEdit)
                                <td>
                                    <details>
                                        <summary>Edit</summary>
                                        <form action="{{ route('hr.payroll.lines.store', [$workspace->id, $period->id]) }}" method="POST">
                                            @csrf
                                            <input type="hidden" name="version" value="{{ $period->version }}">
                                            <input type="hidden" name="employee_id" value="{{ $line->employee_id }}">
                                            @include('hr.payroll-inputs', compact('line'))
                                            <button type="submit">Save changes</button>
                                        </form>
                                    </details>
                                    <form action="{{ route('hr.payroll.lines.remove', [$workspace->id, $period->id, $line->id]) }}" method="POST">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="version" value="{{ $period->version }}">
                                        <button type="submit">Remove draft line</button>
                                    </form>
                                </td>
                            @elseif ($period->isApproved())
                                <td><a href="{{ route('hr.payroll.payslip', [$workspace->id, $period->id, $line->id]) }}">Payslip</a></td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canEdit || $period->isApproved() ? 8 : 7 }}">No payroll lines yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p><strong>Total net pay (PKR)</strong> {{ \App\Models\HrPayrollLine::amount($lines->sum('net_minor')) }}</p>
        @if ($period->isApproved())
            <p>Approved {{ \Carbon\CarbonImmutable::parse($period->approved_at_utc, 'UTC')->setTimezone($workspace->timezone)->format('j M Y, H:i T') }}</p>
            <a href="{{ route('hr.payroll.export', [$workspace->id, $period->id]) }}">Download approved payroll CSV</a>
        @elseif ($canApprove && $lines->isNotEmpty())
            <form action="{{ route('hr.payroll.approve', [$workspace->id, $period->id]) }}" method="POST">
                @csrf
                <input type="hidden" name="version" value="{{ $period->version }}">
                @if ($dastak)
                    <input type="hidden" name="dastak_token" value="{{ $dastak['token'] }}">
                    @if (!$dastak['ready'])
                        <p>Resolve the Dastak exceptions above before approving this payroll.</p>
                    @else
                        <label><input type="checkbox" name="dastak_checked" value="1" required>
                            I checked attendance, adjustments and exclusions against the latest office sign-offs.
                        </label>
                    @endif
                @endif
                <button type="submit" @disabled($dastak && !$dastak['ready'])>Approve and lock this payroll</button>
            </form>
        @endif
    </section>
@endsection
