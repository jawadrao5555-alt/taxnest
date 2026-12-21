<?php

namespace App\Http\Controllers\Health;

use App\Models\HealthLabTest;
use App\Services\HealthAccessService;
use App\Services\HealthAudit\HealthAuditRecorder;
use App\Services\HealthLabFormula;
use App\Services\HealthLabReferenceRange;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HealthLabCatalogueController extends HealthPanelController
{
    public function index()
    {
        return response()->view('health.lab.catalogue', [
            'tests' => $this->catalogue()->orderBy('code')->paginate(25),
            'editTest' => null,
            'canEditCost' => HealthAccessService::isOwner($this->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function edit(int $test)
    {
        return response()->view('health.lab.catalogue', [
            'tests' => $this->catalogue()->orderBy('code')->paginate(25),
            'editTest' => $this->catalogue()->findOrFail($test),
            'canEditCost' => HealthAccessService::isOwner($this->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $this->save($request, new HealthLabTest(['company_id' => $this->user()->company_id]));

        return redirect()->route('health.lab.catalogue')->with('success', __('lab_workflow.test_saved'));
    }

    public function update(Request $request, int $test)
    {
        $this->save($request, $this->catalogue()->findOrFail($test));

        return redirect()->route('health.lab.catalogue')->with('success', __('lab_workflow.test_saved'));
    }

    private function catalogue()
    {
        return HealthLabTest::query()->where('company_id', $this->user()->company_id);
    }

    private function save(Request $request, HealthLabTest $test): void
    {
        if ($request->has('unit_cost')) {
            abort_unless(HealthAccessService::isOwner($this->user()), 403);
        }
        $code = $request->input('code');
        if (is_string($code)) {
            $request->merge(['code' => strtoupper(trim($code))]);
        }
        $rangeProvided = collect(['range_low', 'range_high', 'critical_low', 'critical_high', 'range_unit', 'demographic_rules'])
            ->contains(fn (string $field): bool => $request->exists($field));
        $formulaProvided = collect(['formula_expression', 'formula_scale', 'formula_unit'])
            ->contains(fn (string $field): bool => $request->exists($field));
        $decimal = ['nullable', 'regex:/^-?\d{1,12}(?:\.\d{1,6})?$/'];
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/',
                Rule::unique('health_lab_tests', 'code')->where('company_id', $this->user()->company_id)
                    ->ignore($test->id)],
            'name' => ['required', 'string', 'max:120'],
            'price' => ['required', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/'],
            'unit_cost' => ['sometimes', 'nullable', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/'],
            'range_low' => ['sometimes', ...$decimal],
            'range_high' => ['sometimes', ...$decimal],
            'critical_low' => ['sometimes', ...$decimal],
            'critical_high' => ['sometimes', ...$decimal],
            'range_unit' => ['sometimes', 'nullable', 'string', 'max:50'],
            'demographic_rules' => ['sometimes', 'array', 'max:20'],
            'demographic_rules.*.sex' => ['nullable', Rule::in(['male', 'female'])],
            'demographic_rules.*.min_age_years' => ['nullable', 'integer', 'min:0', 'max:130'],
            'demographic_rules.*.max_age_years' => ['nullable', 'integer', 'min:0', 'max:130'],
            'demographic_rules.*.low' => $decimal,
            'demographic_rules.*.high' => $decimal,
            'demographic_rules.*.critical_low' => $decimal,
            'demographic_rules.*.critical_high' => $decimal,
            'formula_expression' => ['sometimes', 'nullable', 'string', 'max:500'],
            'formula_scale' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:6'],
            'formula_unit' => ['sometimes', 'nullable', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
        ]);
        try {
            $formula = $test->formula_definition;
            if ($formulaProvided) {
                $expression = trim((string) ($data['formula_expression'] ?? ''));
                $dependencies = collect();
                if ($expression !== '') {
                    $codes = HealthLabFormula::referencedCodes($expression);
                    if (in_array($data['code'], $codes, true)) {
                        throw ValidationException::withMessages([
                            'formula_expression' => __('lab_workflow.formula_invalid'),
                        ]);
                    }
                    $dependencies = HealthLabTest::query()
                        ->where('company_id', $this->user()->company_id)
                        ->whereIn('code', $codes)->get(['id', 'code', 'formula_definition']);
                    if ($dependencies->count() !== count($codes)) {
                        throw ValidationException::withMessages([
                            'formula_expression' => __('lab_workflow.formula_dependency_missing'),
                        ]);
                    }
                    if ($dependencies->contains(fn (HealthLabTest $dependency): bool => $dependency->formula_definition !== null)) {
                        throw ValidationException::withMessages([
                            'formula_expression' => __('lab_workflow.formula_nested_unsupported'),
                        ]);
                    }
                }
                $formula = HealthLabFormula::definition(
                    $expression,
                    $data['formula_scale'] ?? 2,
                    $data['formula_unit'] ?? null,
                    $data['code'],
                    $dependencies->mapWithKeys(fn (HealthLabTest $dependency): array => [
                        $dependency->code => (int) $dependency->id,
                    ])->all()
                );
            }
            $test->fill([
                'code' => $data['code'],
                'name' => $data['name'],
                'price_paisa' => $this->paisa($data['price']),
                'formula_definition' => $formula,
                'is_active' => $data['is_active'],
            ]);
            if ($rangeProvided) {
                $test->reference_range = HealthLabReferenceRange::fromInput($data);
            }
            $costChanged = false;
            if (array_key_exists('unit_cost', $data)) {
                $cost = $data['unit_cost'] === null ? null : $this->paisa($data['unit_cost']);
                $costChanged = $test->unit_cost_paisa !== $cost;
                $test->unit_cost_paisa = $cost;
            }
            $test->save();
            if ($costChanged) {
                HealthAuditRecorder::record('lab.catalogue_cost_changed', [
                    'actor' => $this->user(),
                    'company_id' => $test->company_id,
                    'category' => 'accounts',
                    'action' => 'updated',
                    'entity_type' => 'health_lab_tests',
                    'entity_id' => $test->id,
                ]);
            }
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('lab_workflow.test_code_taken')]);
        }
    }

    private function paisa(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
