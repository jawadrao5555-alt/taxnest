<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\HrAttendanceCorrection;
use App\Services\HrAttendanceCorrections;
use App\Services\HrWorkspaceAccess;
use App\Support\Hr\TenantAccess;
use Illuminate\Http\Request;

final class HrAttendanceCorrectionController extends Controller
{
    public function __construct(private HrAttendanceCorrections $corrections, private HrWorkspaceAccess $access)
    {
    }

    public function index(int $organization)
    {
        $actor = (int) auth('hr')->id();
        $membership = $this->access->membership($organization, $actor, 'workspace.read');
        $team = TenantAccess::allows($organization, (int) $membership->organization_id, $membership->role, 'attendance.approve');
        if (!$team) {
            $this->access->membership($organization, $actor, 'self.attendance');
        }
        $rows = HrAttendanceCorrection::query()->where('organization_id', $organization)
            ->when(!$team, fn ($query) => $query->where('requested_by', $actor))
            ->whereHas('shift', fn ($query) => $query->where('organization_id', $organization))
            ->with(['shift.employee' => fn ($query) => $query->where('organization_id', $organization)])
            ->latest('id')->paginate(25);

        return view('hr.attendance-corrections', compact('organization', 'rows', 'team', 'actor'));
    }

    public function create(int $organization, int $shift)
    {
        $assignment = $this->corrections->ownShift($organization, (int) auth('hr')->id(), $shift);

        return view('hr.attendance-correction-request', compact('organization', 'assignment'));
    }

    public function store(Request $request, int $organization, int $shift)
    {
        $this->corrections->submit($organization, (int) auth('hr')->id(), $shift, $request->all());

        return redirect()->route('hr.attendance-corrections.index', compact('organization'))
            ->with('status', 'Attendance correction requested.');
    }

    public function review(Request $request, int $organization, int $correction)
    {
        $data = $request->validate(['decision' => ['required', 'string']]);
        $this->corrections->review($organization, (int) auth('hr')->id(), $correction, $data['decision']);

        return redirect()->route('hr.attendance-corrections.index', compact('organization'))
            ->with('status', 'Attendance correction decision recorded.');
    }
}
