<?php

namespace App\Http\Controllers\Health;

use App\Models\Company;
use App\Models\HealthLabTest;
use App\Models\HealthLabTestPanel;
use App\Services\HealthAudit\HealthAuditRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HealthLabPanelController extends HealthPanelController
{
    public function index()
    {
        return $this->page();
    }

    public function edit(int $panel)
    {
        return $this->page($this->panels()->findOrFail($panel));
    }

    public function store(Request $request)
    {
        return $this->save($request);
    }

    public function update(Request $request, int $panel)
    {
        $this->panels()->findOrFail($panel);

        return $this->save($request, $panel);
    }

    private function panels()
    {
        return HealthLabTestPanel::query()->where('company_id', $this->user()->company_id);
    }

    private function page(?HealthLabTestPanel $panel = null)
    {
        return response()->view('health.lab.panels', [
            'panels' => $this->panels()->withCount('tests')->orderBy('code')->paginate(25),
            'editPanel' => $panel,
            'members' => $panel?->tests()->where('health_lab_tests.company_id', $this->user()->company_id)
                ->pluck('health_lab_tests.id')->all() ?? [],
            'tests' => HealthLabTest::query()->where('company_id', $this->user()->company_id)
                ->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function save(Request $request, ?int $panelId = null)
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $user = $this->user();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Z0-9][A-Z0-9._-]*\z/',
                Rule::unique('health_lab_test_panels', 'code')->where('company_id', $user->company_id)->ignore($panelId)],
            'name' => ['required', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
            'test_ids' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'test_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $ids = array_map('intval', $data['test_ids']);
        try {
            DB::transaction(function () use ($user, $data, $ids, $panelId): void {
                Company::whereKey($user->company_id)->lockForUpdate()->firstOrFail();
                $panel = $panelId ? $this->panels()->lockForUpdate()->findOrFail($panelId)
                    : new HealthLabTestPanel(['company_id' => $user->company_id]);
                $tests = HealthLabTest::query()->where('company_id', $user->company_id)
                    ->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                if ($tests->count() !== count($ids) || ($data['is_active'] && $tests->contains(fn ($test) => !$test->is_active))) {
                    throw ValidationException::withMessages(['test_ids' => __('lab_panels.unavailable')]);
                }
                $panel->fill(collect($data)->only(['code', 'name', 'is_active'])->all())->save();
                $panel->tests()->sync($ids);
                HealthAuditRecorder::record('lab.test_panel_saved', [
                    'actor' => $user,
                    'company_id' => $user->company_id,
                    'category' => 'clinical',
                    'action' => $panelId ? 'updated' : 'created',
                    'entity_type' => 'health_lab_test_panels',
                    'entity_id' => $panel->id,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('lab_panels.code_taken')]);
        }

        return redirect()->route('health.lab.panels')->with('success', __('lab_panels.saved'));
    }
}
