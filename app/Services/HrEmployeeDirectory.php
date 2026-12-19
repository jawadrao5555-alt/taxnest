<?php

namespace App\Services;

use App\Models\HrEmployee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class HrEmployeeDirectory
{
    public function __construct(private HrWorkspaceAccess $access)
    {
    }

    public function list(int $organizationId, int $actorUserId, int $perPage = 25)
    {
        $this->access->membership($organizationId, $actorUserId, 'employee.read');
        return HrEmployee::query()->where('organization_id', $organizationId)
            ->orderBy('employee_number')->paginate(min(100, max(1, $perPage)), pageName: 'employees_page');
    }

    public function find(int $organizationId, int $actorUserId, int $employeeId): HrEmployee
    {
        $this->access->membership($organizationId, $actorUserId, 'employee.read');
        return HrEmployee::query()->where('organization_id', $organizationId)->findOrFail($employeeId);
    }

    public function create(int $organizationId, int $actorUserId, array $attributes): HrEmployee
    {
        $this->access->membership($organizationId, $actorUserId, 'employee.write');
        $data = validator($attributes, [
            'employee_number' => ['required','string','max:64'],
            'full_name' => ['required','string','max:200'],
            'father_name' => ['nullable','string','max:200'],
            'cnic' => $this->cnicRules(),
            'email' => ['nullable','email','max:255'],
            'phone' => ['nullable','string','max:40'],
            'designation' => ['nullable','string','max:150'],
            'joined_on' => ['nullable','date'],
            'user_id' => ['nullable','integer','min:1'],
        ])->validate();

        return DB::transaction(function () use ($organizationId, $actorUserId, $data) {
            $this->access->membership($organizationId, $actorUserId, 'employee.write', lock: true);
            if (HrEmployee::query()->where('organization_id', $organizationId)->where('employee_number', $data['employee_number'])->exists()) {
                throw ValidationException::withMessages(['employee_number' => 'Employee number already exists in this organization.']);
            }
            $this->validateLinkedUser($organizationId, $data['user_id'] ?? null);
            $data = $this->applyCnic($organizationId, $data);
            return HrEmployee::create($data + ['organization_id' => $organizationId]);
        }, 3);
    }

    public function update(int $organizationId, int $actorUserId, int $employeeId, array $attributes): HrEmployee
    {
        $this->access->membership($organizationId, $actorUserId, 'employee.write');
        $data = validator($attributes, [
            'full_name' => ['sometimes','required','string','max:200'],
            'father_name' => ['nullable','string','max:200'],
            'cnic' => $this->cnicRules(),
            'email' => ['nullable','email','max:255'],
            'phone' => ['nullable','string','max:40'],
            'designation' => ['nullable','string','max:150'],
            'status' => ['sometimes','in:active,inactive'],
            'user_id' => ['nullable','integer','min:1'],
        ])->validate();
        return DB::transaction(function () use ($organizationId, $actorUserId, $employeeId, $data) {
            $this->access->membership($organizationId, $actorUserId, 'employee.write', lock: true);
            $employee = HrEmployee::query()->where('organization_id', $organizationId)->lockForUpdate()->findOrFail($employeeId);
            if (array_key_exists('user_id', $data) && (int) $data['user_id'] !== (int) $employee->user_id) {
                if ($employee->user_id && (
                    DB::table('hr_shift_assignments')->where('organization_id', $organizationId)
                        ->where('employee_id', $employeeId)->exists()
                    || DB::table('hr_leave_requests')->where('organization_id', $organizationId)
                        ->where('employee_id', $employeeId)->exists()
                    || DB::table('hr_payroll_lines')->join('hr_payroll_periods', 'hr_payroll_periods.id', '=', 'hr_payroll_lines.period_id')
                        ->where('hr_payroll_periods.organization_id', $organizationId)
                        ->where('hr_payroll_lines.employee_id', $employeeId)->exists()
                    || $this->hasTerminalHistory($organizationId, $employeeId)
                )) {
                    throw ValidationException::withMessages(['user_id' => 'An account linked to attendance, leave or payroll history cannot be replaced.']);
                }
                $this->validateLinkedUser($organizationId, $data['user_id']);
            }
            $employee->update($this->applyCnic($organizationId, $data, $employee->id));

            return $employee->refresh();
        }, 3);
    }

    private function hasTerminalHistory(int $organizationId, int $employeeId): bool
    {
        // Old workspaces may predate the optional terminal tables. Retain
        // identity even for a disabled binding or standalone evidence row.
        foreach (['hr_terminal_employee_bindings', 'hr_terminal_attendance_evidence'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)
                ->where('organization_id', $organizationId)->where('employee_id', $employeeId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function validateLinkedUser(int $organizationId, mixed $userId): void
    {
        if ($userId === null) {
            return;
        }

        try {
            $membership = $this->access->membership($organizationId, (int) $userId, 'workspace.read');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            throw ValidationException::withMessages(['user_id' => 'Choose an active workspace member.']);
        }

        if (HrEmployee::query()->where('organization_id', $organizationId)->where('user_id', $membership->user_id)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'This workspace member already has an employee profile.']);
        }
    }

    private function cnicRules(): array
    {
        return ['bail', 'nullable', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || trim((string) $value) === '') {
                return;
            }

            $compact = preg_replace('/[\s-]+/', '', trim((string) $value));
            if (!is_string($compact) || !preg_match('/^[0-9]{13}$/D', $compact)) {
                $fail('Enter a 13-digit CNIC. Dashes and spaces are allowed.');
            }
        }];
    }

    /**
     * Store the private identifier encrypted and retain only a keyed,
     * workspace-scoped digest for exact duplicate checks. A blank edit keeps
     * the existing CNIC so an empty browser field cannot erase it by accident.
     */
    private function applyCnic(int $organizationId, array $data, ?int $exceptEmployeeId = null): array
    {
        if (!array_key_exists('cnic', $data)) {
            return $data;
        }

        $cnic = preg_replace('/[\s-]+/', '', trim((string) $data['cnic']));
        unset($data['cnic']);

        if ($cnic === '') {
            return $data;
        }

        $hash = hash_hmac('sha256', 'hr-employee-cnic-v1|'.$organizationId.'|'.$cnic, app('encrypter')->getKey());
        $duplicate = HrEmployee::query()
            ->where('organization_id', $organizationId)
            ->where('cnic_lookup_hash', $hash)
            ->when($exceptEmployeeId, fn ($query) => $query->whereKeyNot($exceptEmployeeId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['cnic' => 'This CNIC is already assigned in this workspace.']);
        }

        $data['cnic_encrypted'] = $cnic;
        $data['cnic_lookup_hash'] = $hash;

        return $data;
    }
}
