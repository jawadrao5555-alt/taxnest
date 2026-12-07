<?php

namespace App\Http\Controllers\Health;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HealthLabCollectionCentre;
use App\Services\HealthAudit\HealthAuditRecorder;
use App\Services\HealthScopeService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HealthLabCollectionCentreController extends HealthPanelController
{
    public function index()
    {
        return $this->page();
    }

    public function edit(int $centre)
    {
        return $this->page(HealthLabCollectionCentre::visibleTo($this->user())->findOrFail($centre));
    }

    public function store(Request $request)
    {
        return $this->save($request);
    }

    public function update(Request $request, int $centre)
    {
        HealthLabCollectionCentre::visibleTo($this->user())->findOrFail($centre);

        return $this->save($request, $centre);
    }

    private function page(?HealthLabCollectionCentre $centre = null)
    {
        return response()->view('health.lab.collection-centres', [
            'centres' => HealthLabCollectionCentre::visibleTo($this->user())->with('branch:id,name')->orderBy('code')->paginate(25),
            'editCentre' => $centre,
            'branches' => $this->branches(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function save(Request $request, ?int $centreId = null)
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $user = $this->user();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Z0-9][A-Z0-9._-]*\z/',
                Rule::unique('health_lab_collection_centres', 'code')->where('company_id', $user->company_id)->ignore($centreId)],
            'name' => ['required', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],
        ]);
        try {
            DB::transaction(function () use ($user, $data, $centreId): void {
                Company::whereKey($user->company_id)->lockForUpdate()->firstOrFail();
                $centre = $centreId ? HealthLabCollectionCentre::visibleTo($user)->lockForUpdate()->findOrFail($centreId)
                    : new HealthLabCollectionCentre(['company_id' => $user->company_id]);
                $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
                $activeBranches = Branch::withoutGlobalScopes()->where('company_id', $user->company_id)->where('is_active', true);
                $branchAvailable = $branchId === null ? !$activeBranches->exists()
                    : HealthScopeService::canAccessBranch($user, $branchId) && $activeBranches->whereKey($branchId)->exists();
                if (!$branchAvailable) {
                    throw ValidationException::withMessages(['branch_id' => __('lab_workflow.unavailable_branch')]);
                }
                $centre->fill(array_replace($data, ['branch_id' => $branchId]))->save();
                HealthAuditRecorder::record('lab.collection_centre_saved', [
                    'actor' => $user,
                    'company_id' => $user->company_id,
                    'branch_id' => $branchId,
                    'category' => 'clinical',
                    'action' => $centreId ? 'updated' : 'created',
                    'entity_type' => 'health_lab_collection_centres',
                    'entity_id' => $centre->id,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('lab_centres.code_taken')]);
        }

        return redirect()->route('health.lab.collection-centres')->with('success', __('lab_centres.saved'));
    }
}
