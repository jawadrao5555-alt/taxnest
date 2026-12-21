<?php

namespace App\Http\Controllers\Health;

use App\Models\HealthLabCollectionCentre;
use App\Models\HealthLabOrder;
use App\Models\HealthLabOrderItem;
use App\Models\HealthLabSpecimen;
use App\Models\HealthLabTest;
use App\Models\HealthLabTestPanel;
use App\Models\HealthPatient;
use App\Services\HealthAccessService;
use App\Services\HealthAudit\HealthAuditRecorder;
use App\Services\HealthLabWorkflow;
use App\Services\HealthLabReportPresets;
use App\Services\HealthPatientService;
use App\Services\HealthPlatformService;
use App\Services\HealthScopeService;
use App\Support\HealthLabPdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class HealthLabOrderController extends HealthPanelController
{
    public function create(Request $request, HealthLabWorkflow $workflow)
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'visit_id' => ['nullable', 'integer', 'min:1'],
            'patient_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $this->user();
        $visit = isset($input['visit_id']) ? $workflow->visitForIntake($user, (int) $input['visit_id']) : null;
        $patients = HealthScopeService::applyBranchScope(HealthPatient::query(), $user)
            ->where('company_id', $user->company_id)->where('is_active', true);
        if (!HealthAccessService::isAdministrative($user)) {
            $patients->where('is_confidential', false);
        }
        $intakePatient = $visit?->patient;
        if (!$visit && isset($input['patient_id'])) {
            $intakePatient = $patients->findOrFail($input['patient_id'], ['id', 'name', 'mrn']);
        }
        HealthPatientService::applySearch($patients, $input['q'] ?? null);

        $collectionCentres = HealthLabCollectionCentre::visibleTo($user)->where('is_active', true)
            ->where(fn ($centres) => $centres->whereNull('branch_id')->orWhereHas('branch', fn ($branches) => $branches->where('is_active', true)))
            ->with('branch:id,name')->orderBy('code');
        if ($visit) {
            $collectionCentres->where('branch_id', $visit->branch_id);
        }

        return view('health.lab.create', [
            'patients' => $intakePatient ? collect([$intakePatient]) : $patients->latest('id')->limit(30)->get(['id', 'name', 'mrn']),
            'selectedPatientId' => $intakePatient?->id,
            'visit' => $visit,
            'tests' => HealthLabTest::query()->where('company_id', $user->company_id)
                ->where('is_active', true)->orderBy('name')->get(),
            'panels' => HealthLabTestPanel::query()->where('company_id', $user->company_id)
                ->where('is_active', true)->withCount('tests')
                ->with(['tests' => fn ($tests) => $tests->where('health_lab_tests.company_id', $user->company_id)
                    ->where('health_lab_tests.is_active', true)])
                ->orderBy('code')->get()
                ->filter(fn ($panel) => $panel->tests_count > 0 && $panel->tests_count === $panel->tests->count()),
            'collectionCentres' => $collectionCentres->get(),
            'branches' => $this->branches(),
            'departments' => HealthScopeService::selectableDepartments($user),
            'defaultBranchId' => HealthPlatformService::activeBranchId() ?? HealthPlatformService::defaultBranchId($this->company()),
            'requestKey' => (string) Str::uuid(),
            'search' => $input['q'] ?? '',
        ]);
    }

    public function store(Request $request, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'patient_id' => ['required', 'integer', 'min:1'],
            'visit_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'panel_id' => ['nullable', 'integer', 'min:1'],
            'collection_centre_id' => ['nullable', 'integer', 'min:1'],
            'test_ids' => ['required_without:panel_id', 'array', 'list', 'min:1', 'max:30'],
            'test_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'request_key' => ['required', 'uuid'],
        ]);
        $order = $workflow->intake($this->user(), $data);

        return redirect()->route('health.lab.orders.show', $order)
            ->with('success', __('lab_workflow.order_saved'));
    }

    public function show(int $order, HealthLabReportPresets $presets)
    {
        $record = $this->findOrder($order);

        return response()->view('health.lab.show', [
            'order' => $record,
            'canOpenVisit' => $this->can('clinical.view') || $this->can('nursing.record'),
            'reportPresets' => $this->can('lab.report') ? $presets->recent($record) : collect(),
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function sendFeesToBilling(int $order, HealthLabWorkflow $workflow)
    {
        $workflow->sendFeesToBilling($this->user(), $order);

        return redirect()->route('health.lab.orders.show', $order)->with('success', __('lab_workflow.fees_sent'));
    }

    public function collect(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate(['specimen_id' => ['required', 'integer', 'min:1']]);
        $workflow->collect($this->user(), $order, $item, (int) $data['specimen_id']);

        return redirect()->route('health.lab.orders.show', $order)->with('success', __('lab_workflow.collected'));
    }

    public function transport(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'specimen_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'in:dispatch,receive'],
            'destination' => ['required_if:operation,dispatch', 'nullable', 'string', 'max:120'],
        ]);
        $workflow->transport($this->user(), $order, $item, $data);

        return redirect()->route('health.lab.orders.show', $order);
    }

    public function reject(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'specimen_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:300'],
        ]);
        $workflow->reject($this->user(), $order, $item, (int) $data['specimen_id'], $data['reason']);

        return redirect()->route('health.lab.orders.show', $order)->with('success', __('lab_workflow.recollected'));
    }

    public function result(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'specimen_id' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'value' => ['required', 'string', 'max:2000'],
            'unit' => ['nullable', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:140'],
            'amendment_reason' => ['nullable', 'string', 'max:300'],
        ]);
        $workflow->enterResult($this->user(), $order, $item, $data);

        return redirect()->route('health.lab.orders.show', $order)->with('success', __('lab_workflow.result_saved'));
    }

    public function verify(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'result_id' => ['required', 'integer', 'min:1'],
            'result_version' => ['required', 'integer', 'min:1'],
        ]);
        $workflow->verifyResult($this->user(), $order, $item, (int) $data['result_id'], (int) $data['result_version']);

        return redirect()->route('health.lab.orders.show', $order)->with('success', __('lab_workflow.result_verified'));
    }

    public function calculateFormula(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'specimen_id' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'amendment_reason' => ['nullable', 'string', 'max:300'],
        ]);
        $workflow->calculateFormulaResult($this->user(), $order, $item, $data);

        return redirect()->route('health.lab.orders.show', $order)
            ->with('success', __('lab_workflow.formula_calculated'));
    }

    public function acknowledgeCritical(Request $request, int $order, int $item, HealthLabWorkflow $workflow)
    {
        $data = $request->validate([
            'result_id' => ['required', 'integer', 'min:1'],
            'result_version' => ['required', 'integer', 'min:1'],
        ]);
        $workflow->acknowledgeCriticalResult(
            $this->user(), $order, $item, (int) $data['result_id'], (int) $data['result_version']
        );

        return redirect()->route('health.lab.orders.show', $order)
            ->with('success', __('lab_workflow.critical_acknowledged'));
    }

    public function label(int $order, int $item, int $specimen)
    {
        $record = $this->findOrder($order);
        $requested = $record->items->firstWhere('id', $item)?->specimens->firstWhere('id', $specimen);
        abort_if(!$requested || $requested->status === HealthLabSpecimen::REJECTED, 404);

        return HealthLabPdfRenderer::label([
            'specimen' => $requested,
            'order' => $record,
        ], $requested->barcode)->header('Cache-Control', 'private, no-store');
    }

    public function saveReportPreset(Request $request, int $order, HealthLabReportPresets $presets)
    {
        $record = $this->findOrder($order);
        $this->requireBranch($record->branch_id);
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'layout' => ['required', Rule::in(HealthLabReportPresets::LAYOUTS)],
            'accent' => ['required', Rule::in(HealthLabReportPresets::ACCENTS)],
        ]);
        $presets->save($record, $this->user(), (int) $input['expected_version'], $input['layout'], $input['accent']);

        return redirect()->route('health.lab.orders.show', $record);
    }

    public function report(Request $request, int $order, HealthLabWorkflow $workflow, HealthLabReportPresets $presets)
    {
        $record = $this->findOrder($order);
        $lines = $record->items->map(fn (HealthLabOrderItem $item) => [
            'item' => $item,
            'result' => $item->results->first(fn ($result) => $result->verified_at !== null),
        ]);
        // A stored verification timestamp cannot establish specimen identity.
        // Mirror the existing verification constraints before auditing an export.
        // A newer draft on the same specimen leaves the last verified result printable.
        abort_if($lines->isEmpty() || $lines->contains(function (array $line): bool {
            $specimen = $line['item']->specimens->first();

            return !$line['result'] || !$specimen
                || (int) $line['result']->health_lab_specimen_id !== (int) $specimen->id
                || $specimen->status !== HealthLabSpecimen::COLLECTED || $specimen->inTransit();
        }), 404);
        abort_if($lines->contains(fn (array $line): bool => !$workflow->formulaResultIsCurrent(
            $record, $line['item'], $line['result']
        )), 409, __('lab_workflow.formula_stale'));

        $design = $request->validate([
            'layout' => ['sometimes', 'string', 'in:standard,compact,large'],
            'accent' => ['sometimes', 'string', 'in:plain,teal,navy'],
            'preset_version_id' => ['sometimes', 'required', 'integer', 'min:1', 'prohibits:layout,accent'],
        ]);
        $preset = isset($design['preset_version_id']) ? $presets->resolve($record, (int) $design['preset_version_id']) : null;
        if ($preset) {
            $design = ['layout' => $preset->layout, 'accent' => $preset->accent];
        }

        HealthAuditRecorder::record('lab.report_opened', [
            'actor' => $this->user(),
            'company_id' => $record->company_id,
            'branch_id' => $record->branch_id,
            'health_department_id' => $record->health_department_id,
            'health_patient_id' => $record->health_patient_id,
            'category' => 'export',
            'action' => 'exported',
            'entity_type' => 'health_lab_orders',
            'entity_id' => $record->id,
            'entity_label' => $record->order_no,
            'new' => $preset ? ['report_preset_version_id' => (int) $preset->id] : [],
            'sensitive' => true,
        ]);

        return HealthLabPdfRenderer::report([
            'order' => $record,
            'company' => $this->company(),
            'lines' => $lines,
            'design' => $design,
        ], $record->order_no)->header('Cache-Control', 'private, no-store');
    }

    private function findOrder(int $order): HealthLabOrder
    {
        $user = $this->user();
        $results = $this->can('lab.result') || $this->can('lab.verify');
        $relations = [
            'patient' => fn ($patients) => $patients->where('company_id', $user->company_id)
                ->select(['id', 'company_id', 'name', 'mrn']),
            'items' => fn ($items) => $items->where('company_id', $user->company_id)->withExists('results'),
            'items.specimens' => fn ($specimens) => $specimens->where('company_id', $user->company_id),
        ];
        if ($results || $this->can('lab.report')) {
            $relations['items.results'] = fn ($query) => $query->where('company_id', $user->company_id)
                ->when(!$results, fn ($results) => $results->whereNotNull('verified_at'));
        }

        $record = HealthLabOrder::visibleTo($user)->with($relations)
            ->withCount(['items', 'items as verified_items_count' => fn ($items) => $items->whereHas(
                'results', fn ($results) => $results->whereNotNull('verified_at')
            )])->findOrFail($order);
        abort_unless($record->patient, 404);

        return $record;
    }
}
