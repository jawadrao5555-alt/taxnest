<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Services\HrDastakDashboard;
use App\Services\HrDastakOutings;
use App\Services\HrDastakProfile;
use App\Services\HrWorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class DastakController extends Controller
{
    public function __construct(private HrWorkspaceAccess $access, private HrDastakProfile $profiles)
    {
    }

    private function context(int $organization): array
    {
        $actor = (int) auth('hr')->id();
        $member = $this->access->membership($organization, $actor, 'attendance.approve');
        $this->access->membership($organization, $actor, 'leave.approve');
        $cfg = $this->profiles->get($organization);
        abort_unless($cfg, 404);
        abort_unless($this->profiles->matches($member->organization, $cfg), 403);
        return [$member, $cfg];
    }

    public function index(Request $request, int $organization, HrDastakDashboard $dashboard, HrDastakOutings $outings)
    {
        [$membership, $profile] = $this->context($organization);
        $day = $request->query('day', min(now('Asia/Karachi')->toDateString(), $profile['until']));
        abort_unless(HrDastakProfile::day($day), 422);
        $data = DB::transaction(function () use ($dashboard, $outings, $organization, $day, $profile) {
            $data = $dashboard->build($organization, $day, $profile);
            return $data + [
                'automatic' => $profile['automation'] ?? false,
                'linkedPay' => $profile['payroll'] ?? false,
                'acceptRequests' => $profile['approvals'] ?? false,
                'requests' => $outings->listing($profile, $data, (int) auth('hr')->id()),
            ];
        });

        return view('hr.dastak', $data + compact('membership', 'organization'));
    }

    public function decide(Request $request, int $organization, int $outing, HrDastakOutings $outings)
    {
        $this->context($organization);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'version' => ['required', 'string', 'size:64'],
            'note' => ['nullable', 'string', 'max:180', 'required_if:decision,rejected'],
        ]);
        $outings->review($organization, (int) auth('hr')->id(), $outing, $data);
        return redirect()->route('hr.dastak.index', compact('organization'))
            ->with('status', 'Decision queued. Dastak will confirm after checking the current trip.');
    }

    public function export(Request $request, int $organization): Response
    {
        [, $cfg] = $this->context($organization);
        $company = $cfg['linked_company_id'];
        $date = $request->input('day');
        abort_unless(HrDastakProfile::day($date) && $cfg['from'] <= $date && $date <= $cfg['until']
            && $date < now('Asia/Karachi')->toDateString(), 422, 'Choose a past date within the mapping.');
        $map = array_column($cfg['bindings'], 'number', 'employee_id');
        $sql = file_get_contents(resource_path('dastak/shifts.sql'));
        abort_unless(is_string($sql) && substr_count($sql, '/*ids*/') === 1, 500);
        $sql = str_replace('/*ids*/', implode(',', array_fill(0, count($map), '?')), $sql);
        $rows = DB::select($sql, [$organization, $date, $company, $company, ...array_keys($map)]);
        abort_if(!$rows, 422, 'No assigned shifts in the configured scope.');
        $shifts = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = (int) $row->employee_id;
            abort_unless(($map[$id] ?? null) === $row->binding_number && !isset($seen[$id])
                && $row->timezone === 'Asia/Karachi' && (int) $row->id > 0
                && (int) $row->id <= 9007199254740991, 409, 'Review the mapping and shift history.');
            $seen[$id] = true;
            $shifts[] = [
                'id' => (int) $row->id, 'employee_id' => $id, 'work_date' => $row->work_date,
                'starts_at_utc' => $row->starts_at_utc, 'ends_at_utc' => $row->ends_at_utc,
                'timezone' => $row->timezone, 'grace_minutes' => (int) $row->grace_minutes,
                'absent_after_minutes' => (int) $row->absent_after_minutes,
                'check_in' => $row->check_in, 'check_out' => $row->check_out,
                'corrected' => (bool) $row->corrected, 'review_pending' => (bool) $row->review_pending,
                'field_duty' => (bool) $row->field_duty, 'leave' => (bool) $row->on_leave,
            ];
        }
        $body = json_encode([
            'format' => 'dastak.shift-check.v1', 'organization_id' => $organization,
            'linked_company_id' => $company, 'site' => $cfg['site'], 'date' => $date, 'shifts' => $shifts,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        abort_if(strlen($body) > 2097152, 413, 'File exceeds the Dastak comparison limit.');
        return response($body, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="shifts-'.$date.'.json"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
