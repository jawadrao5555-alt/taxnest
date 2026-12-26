<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HealthCharge;
use App\Models\HealthDepartment;
use App\Models\HealthLabCollectionCentre;
use App\Models\HealthLabOrder;
use App\Models\HealthLabOrderItem;
use App\Models\HealthLabResult;
use App\Models\HealthLabSpecimen;
use App\Models\HealthLabTest;
use App\Models\HealthLabTestPanel;
use App\Models\HealthPatient;
use App\Models\Notification;
use App\Models\HealthVisit;
use App\Models\User;
use App\Services\HealthAudit\HealthAuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HealthLabWorkflow
{
    public function intake(User $user, array $data): HealthLabOrder
    {
        return DB::transaction(function () use ($user, $data): HealthLabOrder {
            // Lock the tenant first so two retries can never create separate orders.
            $company = Company::whereKey($user->company_id)->lockForUpdate()->firstOrFail();
            abort_unless(HealthAccessService::can($user, 'lab.orders.manage', $company), 403);

            $patientId = (int) $data['patient_id'];
            $visit = isset($data['visit_id']) ? $this->visitForIntake($user, (int) $data['visit_id'], true) : null;
            if ($visit && ($patientId !== $visit->health_patient_id
                || (isset($data['branch_id']) && (int) $data['branch_id'] !== $visit->branch_id)
                || (isset($data['department_id']) && (int) $data['department_id'] !== $visit->health_department_id))) {
                $this->invalid('visit_id', 'visit_mismatch');
            }
            $branchId = $visit ? $visit->branch_id : $this->postingBranch($user, $company, $data['branch_id'] ?? null);
            $departmentId = $visit ? $visit->health_department_id
                : $this->postingDepartment($user, $branchId, $data['department_id'] ?? null);
            $testIds = array_map('intval', $data['test_ids'] ?? []);
            $panelId = isset($data['panel_id']) ? (int) $data['panel_id'] : null;
            $collectionCentreId = isset($data['collection_centre_id']) ? (int) $data['collection_centre_id'] : null;
            sort($testIds, SORT_NUMERIC);
            $fingerprintData = [$patientId, $branchId, $departmentId, $testIds];
            if ($visit) {
                $fingerprintData[] = $visit->id;
            }
            if ($panelId !== null) {
                // Keep the original request compatible with old fingerprints; a
                // panel retry is keyed by selection, never by its current members.
                $fingerprintData['panel'] = $panelId;
            }
            if ($collectionCentreId !== null) {
                $fingerprintData['collection_centre'] = $collectionCentreId;
            }
            $fingerprint = hash('sha256', json_encode($fingerprintData, JSON_THROW_ON_ERROR));
            $previous = HealthLabOrder::query()
                ->where('company_id', $user->company_id)
                ->where('request_key', $data['request_key'])
                ->first();

            if ($previous) {
                $visible = HealthLabOrder::visibleTo($user)->findOrFail($previous->id);
                if ($visible->request_fingerprint !== $fingerprint) {
                    $this->invalid('request_key', 'request_changed');
                }

                return $visible;
            }

            $patient = HealthScopeService::applyBranchScope(HealthPatient::query(), $user)
                ->where('company_id', $user->company_id)->where('is_active', true)
                ->lockForUpdate()->findOrFail($patientId);
            abort_if($patient->is_confidential && !HealthAccessService::isAdministrative($user)
                && !HealthRecordAccessService::isTreatingClinician($user, $patient), 404);

            $collectionCentre = null;
            if ($collectionCentreId !== null) {
                $collectionCentre = HealthLabCollectionCentre::visibleTo($user)
                    ->where('is_active', true)->where('branch_id', $branchId)->lockForUpdate()->find($collectionCentreId);
                if (!$collectionCentre) {
                    throw ValidationException::withMessages(['collection_centre_id' => __('lab_centres.unavailable')]);
                }
            }

            $panel = null;
            if ($panelId !== null) {
                $panel = HealthLabTestPanel::query()->where('company_id', $user->company_id)
                    ->where('is_active', true)->lockForUpdate()->find($panelId);
                if (!$panel) {
                    throw ValidationException::withMessages(['panel_id' => __('lab_panels.unavailable')]);
                }
                $members = DB::table('health_lab_test_panel_members')->where('health_lab_test_panel_id', $panel->id)
                    ->orderBy('health_lab_test_id')->pluck('health_lab_test_id')->map(fn ($id) => (int) $id)->all();
                if ($members === []) {
                    throw ValidationException::withMessages(['panel_id' => __('lab_panels.unavailable')]);
                }
                $testIds = array_values(array_unique([...$members, ...$testIds]));
            }
            if ($testIds === [] || count($testIds) > 30) {
                throw ValidationException::withMessages(['test_ids' => __('lab_panels.order_limit')]);
            }

            $tests = HealthLabTest::query()->where('company_id', $user->company_id)
                ->where('is_active', true)->whereKey($testIds)->orderBy('id')->lockForUpdate()->get();
            if ($tests->count() !== count($testIds)) {
                $this->invalid('test_ids', 'unavailable_test');
            }
            $frozenRanges = [];
            $frozenFormulas = [];
            $rangeAsOf = now();
            $selectedTests = $tests->keyBy(fn (HealthLabTest $test): int => (int) $test->id);
            foreach ($tests as $test) {
                abort_unless((int) $test->company_id === (int) $patient->company_id, 404);
                $frozenRanges[$test->id] = $test->reference_range === null
                    ? null
                    : HealthLabReferenceRange::forPatient($test->reference_range, $patient, $rangeAsOf);
                $frozenFormulas[$test->id] = $test->formula_definition;
                if ($test->formula_definition !== null) {
                    foreach (HealthLabFormula::dependencies($test->formula_definition) as $dependency) {
                        $source = $selectedTests->get($dependency['test_id']);
                        if (!$source || (int) $source->company_id !== (int) $test->company_id
                            || $source->code !== $dependency['code']
                            || $source->formula_definition !== null) {
                            $this->invalid('test_ids', 'formula_dependency_missing');
                        }
                    }
                }
            }

            $order = HealthLabOrder::create([
                'company_id' => $user->company_id,
                'branch_id' => $branchId,
                'health_department_id' => $departmentId,
                'health_patient_id' => $patient->id,
                'health_visit_id' => $visit?->id,
                'order_no' => 'LAB-'.Str::ulid(),
                'request_key' => $data['request_key'],
                'request_fingerprint' => $fingerprint,
                'ordered_by' => $user->id,
                'panel_code' => $panel?->code,
                'panel_name' => $panel?->name,
                'health_lab_collection_centre_id' => $collectionCentre?->id,
                'collection_centre_code' => $collectionCentre?->code,
                'collection_centre_name' => $collectionCentre?->name,
            ]);
            foreach ($tests as $test) {
                $item = $order->items()->create([
                    'company_id' => $user->company_id,
                    'health_lab_test_id' => $test->id,
                    'test_code' => $test->code,
                    'test_name' => $test->name,
                    'price_paisa' => $test->price_paisa,
                    'unit_cost_paisa' => $test->unit_cost_paisa,
                    'reference_range' => $frozenRanges[$test->id],
                    'formula_definition' => $frozenFormulas[$test->id],
                ]);
                $this->newSpecimen($item, 1);
            }

            $this->record($user, $order, 'ordered');

            return $order;
        }, 3);
    }

    public function visitForIntake(User $user, int $visitId, bool $lock = false): HealthVisit
    {
        $query = HealthScopeService::apply(HealthVisit::query(), $user)
            ->where('company_id', $user->company_id)
            ->where('status', '!=', HealthVisit::STATUS_CANCELLED)
            ->with(['patient' => fn ($patient) => HealthScopeService::applyBranchScope($patient, $user)
                ->where('company_id', $user->company_id)->where('is_active', true)]);
        $visit = ($lock ? $query->lockForUpdate() : $query)->findOrFail($visitId);
        abort_unless(HealthRecordAccessService::canOpenClinical(
            $user, $visit->patient, Company::find($user->company_id)
        ), 404);

        return $visit;
    }

    public function sendFeesToBilling(User $user, int $orderId): void
    {
        DB::transaction(function () use ($user, $orderId): void {
            $company = Company::find($user->company_id);
            abort_unless(HealthAccessService::can($user, 'billing.charge', $company), 403);
            $order = HealthLabOrder::visibleTo($user)->lockForUpdate()->findOrFail($orderId);
            $items = $order->items()->where('company_id', $order->company_id)
                ->where('price_paisa', '>', 0)->orderBy('id')->get();

            if ($items->isEmpty()) {
                $this->invalid('billing', 'no_billable_fees');
            }

            $posted = false;
            foreach ($items as $item) {
                $charge = HealthChargeService::post([
                    'company_id' => $order->company_id,
                    'branch_id' => $order->branch_id,
                    'health_department_id' => $order->health_department_id,
                    'health_patient_id' => $order->health_patient_id,
                    'health_visit_id' => $order->health_visit_id,
                    'category' => HealthCharge::CAT_LAB,
                    'description' => __('lab_workflow.billing_description'),
                    'reference' => $order->order_no,
                    'source_type' => HealthCharge::SOURCE_LAB_ORDER,
                    'source_id' => $order->id,
                    'source_reference' => $order->order_no,
                    'unit_price' => $item->price_paisa / 100,
                    'dedupe_key' => 'lab_order:'.$order->id.':item:'.$item->id,
                ], $user);

                if (!$charge) {
                    $this->invalid('billing', 'billing_unavailable');
                }
                $posted = $posted || $charge->wasRecentlyCreated;
            }

            if ($posted) {
                $this->record($user, $order, 'fees_posted');
            }
        }, 3);
    }

    public function collect(User $user, int $orderId, int $itemId, int $specimenId): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $specimenId): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.collect');
            $specimen = $this->lockedSpecimen($item, $specimenId);
            if ($specimen->status === HealthLabSpecimen::COLLECTED) {
                return;
            }
            if ($specimen->status !== HealthLabSpecimen::PENDING) {
                $this->invalid('specimen', 'state_changed');
            }
            $specimen->update([
                'status' => HealthLabSpecimen::COLLECTED,
                'collected_at' => now(),
                'collected_by' => $user->id,
            ]);
            $this->record($user, $order, 'specimen_collected', $item->id);
        }, 3);
    }

    public function transport(User $user, int $orderId, int $itemId, array $data): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $data): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.collect');
            $sample = $this->lockedSpecimen($item, (int) $data['specimen_id']);
            if ($sample->status !== HealthLabSpecimen::COLLECTED || $item->results()->exists()) {
                $this->invalid('specimen', 'state_changed');
            }

            if ($data['operation'] === 'dispatch') {
                if ($sample->inTransit() && $sample->transport_destination === $data['destination']) {
                    return;
                }
                if ($sample->transport_sent_at !== null) {
                    $this->invalid('specimen', 'state_changed');
                }
                $sample->transport_destination = $data['destination'];
                $sample->transport_sent_at = now();
                $sample->transport_sent_by = $user->id;
                $action = 'specimen_dispatched';
            } elseif ($data['operation'] === 'receive' && $sample->transport_sent_at !== null) {
                if ($sample->transport_received_at !== null) {
                    return;
                }
                $sample->transport_received_at = now();
                $sample->transport_received_by = $user->id;
                $action = 'specimen_received';
            } else {
                $this->invalid('specimen', 'state_changed');
            }

            $sample->save();
            $this->record($user, $order, $action, $item->id);
        }, 3);
    }

    public function reject(User $user, int $orderId, int $itemId, int $specimenId, string $reason): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $specimenId, $reason): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.collect');
            $specimen = $this->lockedSpecimen($item, $specimenId);
            if ($specimen->inTransit() || $specimen->status !== HealthLabSpecimen::COLLECTED || $item->results()->exists()) {
                $this->invalid('specimen', 'cannot_reject');
            }
            $specimen->update([
                'status' => HealthLabSpecimen::REJECTED,
                'rejected_at' => now(),
                'rejected_by' => $user->id,
                'rejection_reason' => $reason,
            ]);
            $this->newSpecimen($item, $specimen->sequence + 1);
            $this->record($user, $order, 'specimen_rejected', $item->id);
        }, 3);
    }

    public function enterResult(User $user, int $orderId, int $itemId, array $data): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $data): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.result');
            if ($item->formula_definition !== null) {
                $this->invalid('value', 'formula_manual_entry_forbidden');
            }
            $specimen = $this->lockedSpecimen($item, (int) $data['specimen_id']);
            $this->requireReadySpecimen($specimen);
            $result = $item->results()->first();
            if ((int) $data['expected_revision'] !== ($result?->revision ?? 0)
                || (int) $data['expected_version'] !== ($result?->version ?? 0)) {
                $this->invalid('expected_revision', 'state_changed');
            }

            $attributes = [
                'value' => $data['value'],
                'unit' => $data['unit'] ?? null,
                'reference' => $data['reference'] ?? null,
                'interpretation' => null,
                'amendment_reason' => $data['amendment_reason'] ?? null,
            ];
            if ($item->reference_range !== null) {
                $interpreted = HealthLabReferenceRange::interpret($item->reference_range, $data['value']);
                $attributes['unit'] = $interpreted['unit'] ?? $attributes['unit'];
                $attributes['reference'] = $interpreted['reference'];
                $attributes['interpretation'] = $interpreted['interpretation'];
            }
            $isAmendment = ($result?->revision ?? 0) > 1 || $result?->verified_at !== null;
            if ($isAmendment && !$attributes['amendment_reason']) {
                $this->invalid('amendment_reason', 'amendment_required');
            }

            if ($result && !$result->verified_at) {
                abort_unless((int) $result->entered_by === (int) $user->id, 403);
                $result->update($attributes + ['version' => $result->version + 1]);
            } else {
                $item->results()->create($attributes + [
                    'company_id' => $user->company_id,
                    'health_lab_specimen_id' => $specimen->id,
                    'entered_by' => $user->id,
                    'revision' => ($result?->revision ?? 0) + 1,
                    'version' => 1,
                ]);
            }
            $this->record($user, $order, 'result_entered', $item->id);
        }, 3);
    }

    public function calculateFormulaResult(User $user, int $orderId, int $itemId, array $data): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $data): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.result');
            if ($item->formula_definition === null) {
                $this->invalid('formula', 'formula_not_configured');
            }
            $specimen = $this->lockedSpecimen($item, (int) $data['specimen_id']);
            $this->requireReadySpecimen($specimen);
            $result = $item->results()->first();
            if ((int) $data['expected_revision'] !== ($result?->revision ?? 0)
                || (int) $data['expected_version'] !== ($result?->version ?? 0)) {
                $this->invalid('expected_revision', 'state_changed');
            }

            $calculation = $this->formulaCalculation($order, $item, true);
            $attributes = [
                'value' => $calculation['value'],
                'unit' => $item->formula_definition['unit'] ?? null,
                'reference' => null,
                'interpretation' => null,
                'amendment_reason' => $data['amendment_reason'] ?? null,
                'formula_snapshot' => [
                    'version' => 1,
                    'fingerprint' => $calculation['fingerprint'],
                    'formula' => $item->formula_definition,
                    'dependencies' => $calculation['snapshot'],
                ],
            ];
            if ($item->reference_range !== null) {
                $interpreted = HealthLabReferenceRange::interpret($item->reference_range, $calculation['value']);
                $attributes['unit'] = $interpreted['unit'] ?? $attributes['unit'];
                $attributes['reference'] = $interpreted['reference'];
                $attributes['interpretation'] = $interpreted['interpretation'];
            }

            if ($result
                && data_get($result->formula_snapshot, 'fingerprint') === $calculation['fingerprint']
                && $result->value === $calculation['value']) {
                return;
            }
            $isAmendment = ($result?->revision ?? 0) > 1 || $result?->verified_at !== null;
            if ($isAmendment && !$attributes['amendment_reason']) {
                $this->invalid('amendment_reason', 'amendment_required');
            }

            if ($result && !$result->verified_at) {
                abort_unless((int) $result->entered_by === (int) $user->id, 403);
                $result->update($attributes + ['version' => $result->version + 1]);
            } else {
                $item->results()->create($attributes + [
                    'company_id' => $user->company_id,
                    'health_lab_specimen_id' => $specimen->id,
                    'entered_by' => $user->id,
                    'revision' => ($result?->revision ?? 0) + 1,
                    'version' => 1,
                ]);
            }
            $this->record($user, $order, 'formula_calculated', $item->id);
        }, 3);
    }

    public function verifyResult(User $user, int $orderId, int $itemId, int $resultId, int $version): void
    {
        DB::transaction(function () use ($user, $orderId, $itemId, $resultId, $version): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.verify');
            $result = $item->results()->first();
            if (!$result || (int) $result->id !== $resultId || $result->version !== $version) {
                $this->invalid('result', 'state_changed');
            }
            if ((int) $result->entered_by === (int) $user->id) {
                $this->invalid('result', 'independent_verifier');
            }
            if ($result->verified_at) {
                return;
            }
            if ($item->formula_definition !== null) {
                $calculation = $this->formulaCalculation($order, $item, true);
                if (data_get($result->formula_snapshot, 'fingerprint') !== $calculation['fingerprint']) {
                    $this->invalid('result', 'formula_stale');
                }
            }
            $specimen = $this->lockedSpecimen($item, (int) $result->health_lab_specimen_id);
            $this->requireReadySpecimen($specimen);
            $result->update([
                'verified_at' => now(),
                'verified_by' => $user->id,
                'verifier_name' => mb_substr((string) $user->name, 0, 150),
            ]);
            if (str_starts_with((string) $result->interpretation, 'critical_')) {
                Notification::firstOrCreate([
                    'company_id' => $order->company_id,
                    'type' => $this->criticalNotificationType($result),
                ], [
                    'title' => __('lab_workflow.critical_notification_title'),
                    'message' => __('lab_workflow.critical_notification_message', [
                        'order' => $order->order_no,
                        'test' => $item->test_code,
                    ]),
                    'read' => false,
                    'metadata' => [
                        'order_id' => $order->id,
                        'order_item_id' => $item->id,
                        'result_id' => $result->id,
                    ],
                ]);
            }
            $this->record($user, $order, 'result_verified', $item->id);
        }, 3);
    }

    public function formulaResultIsCurrent(
        HealthLabOrder $order,
        HealthLabOrderItem $item,
        HealthLabResult $result
    ): bool {
        if ($item->formula_definition === null) {
            return true;
        }
        if ((int) $order->company_id !== (int) $item->company_id
            || (int) $result->company_id !== (int) $item->company_id) {
            return false;
        }
        try {
            $calculation = $this->formulaCalculation($order, $item, false);
        } catch (\Throwable) {
            return false;
        }

        return data_get($result->formula_snapshot, 'fingerprint') === $calculation['fingerprint'];
    }

    public function acknowledgeCriticalResult(
        User $user,
        int $orderId,
        int $itemId,
        int $resultId,
        int $version
    ): void {
        DB::transaction(function () use ($user, $orderId, $itemId, $resultId, $version): void {
            [$order, $item] = $this->lockItem($user, $orderId, $itemId, 'lab.verify');
            $result = $item->results()->first();
            if (!$result || (int) $result->id !== $resultId || $result->version !== $version) {
                $this->invalid('result', 'state_changed');
            }
            if (!$result->verified_at || !str_starts_with((string) $result->interpretation, 'critical_')) {
                $this->invalid('result', 'critical_ack_unavailable');
            }
            if ((int) $result->entered_by === (int) $user->id) {
                $this->invalid('result', 'independent_verifier');
            }
            if ($result->critical_acknowledged_at) {
                return;
            }

            $result->update([
                'critical_acknowledged_at' => now(),
                'critical_acknowledged_by' => $user->id,
                'critical_acknowledger_name' => mb_substr((string) $user->name, 0, 150),
            ]);
            Notification::query()
                ->where('company_id', $order->company_id)
                ->where('type', $this->criticalNotificationType($result))
                ->update(['read' => true]);
            $this->record($user, $order, 'critical_acknowledged', $item->id);
        }, 3);
    }

    private function lockItem(User $user, int $orderId, int $itemId, string $capability): array
    {
        abort_unless(HealthAccessService::can($user, $capability, Company::find($user->company_id)), 403);
        $order = HealthLabOrder::visibleTo($user)->lockForUpdate()->findOrFail($orderId);
        $item = $order->items()->where('company_id', $user->company_id)->lockForUpdate()->findOrFail($itemId);

        return [$order, $item];
    }

    /** @return array{value:string,fingerprint:string,snapshot:array<int,array<string,int|string>>} */
    private function formulaCalculation(HealthLabOrder $order, HealthLabOrderItem $item, bool $lock): array
    {
        $definition = $item->formula_definition;
        if (!is_array($definition)) {
            $this->invalid('formula', 'formula_not_configured');
        }
        $dependencies = HealthLabFormula::dependencies($definition);
        $dependencyIds = array_column($dependencies, 'test_id');
        $query = $order->items()->where('company_id', $order->company_id)
            ->whereIn('health_lab_test_id', $dependencyIds)->orderBy('id');
        $sourceItems = ($lock ? $query->lockForUpdate() : $query)->get()
            ->keyBy(fn (HealthLabOrderItem $source): int => (int) $source->health_lab_test_id);
        if ($sourceItems->count() !== count($dependencies)) {
            $this->invalid('formula', 'formula_dependency_missing');
        }

        $values = [];
        $snapshot = [];
        foreach ($dependencies as $dependency) {
            $source = $sourceItems->get($dependency['test_id']);
            if (!$source || (int) $source->company_id !== (int) $item->company_id) {
                $this->invalid('formula', 'formula_dependency_missing');
            }
            $results = $source->results()->where('company_id', $order->company_id);
            $result = ($lock ? $results->lockForUpdate() : $results)->first();
            if (!$result || !$result->verified_at) {
                $this->invalid('formula', 'formula_dependency_unverified');
            }
            // A verified input must still belong to its own current, collected specimen.
            $specimens = $source->specimens()->where('company_id', $order->company_id);
            $specimen = ($lock ? $specimens->lockForUpdate() : $specimens)->first();
            if (!$specimen || (int) $result->health_lab_specimen_id !== (int) $specimen->id
                || $specimen->status !== HealthLabSpecimen::COLLECTED || $specimen->inTransit()) {
                $this->invalid('formula', 'formula_dependency_unverified');
            }
            $values[$dependency['code']] = $result->value;
            $snapshot[] = [
                'code' => $dependency['code'],
                'test_id' => (int) $dependency['test_id'],
                'item_id' => (int) $source->id,
                'result_id' => (int) $result->id,
                'revision' => (int) $result->revision,
                'version' => (int) $result->version,
                'value' => $result->value,
            ];
        }

        return HealthLabFormula::evaluate($definition, $values, $snapshot) + ['snapshot' => $snapshot];
    }

    private function requireReadySpecimen(HealthLabSpecimen $specimen): void
    {
        if ($specimen->status !== HealthLabSpecimen::COLLECTED || $specimen->inTransit()) {
            $this->invalid('specimen', 'collection_required');
        }
    }

    private function lockedSpecimen(HealthLabOrderItem $item, int $specimenId): HealthLabSpecimen
    {
        $specimen = $item->specimens()->where('company_id', $item->company_id)->lockForUpdate()->first();
        if (!$specimen || (int) $specimen->id !== $specimenId) {
            $this->invalid('specimen', 'state_changed');
        }

        return $specimen;
    }

    private function newSpecimen(HealthLabOrderItem $item, int $sequence): void
    {
        $item->specimens()->create([
            'company_id' => $item->company_id,
            'sequence' => $sequence,
            'barcode' => 'S-'.Str::ulid(),
            'status' => HealthLabSpecimen::PENDING,
        ]);
    }

    private function postingBranch(User $user, Company $company, mixed $requested): ?int
    {
        $branch = $requested ? (int) $requested : (HealthPlatformService::activeBranchId()
            ?? HealthPlatformService::defaultBranchId($company));
        if ($branch && (!HealthScopeService::canAccessBranch($user, $branch)
            || !Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('is_active', true)->whereKey($branch)->exists())) {
            $this->invalid('branch_id', 'unavailable_branch');
        }

        return $branch;
    }

    private function postingDepartment(User $user, ?int $branch, mixed $requested): ?int
    {
        $department = $requested ? (int) $requested : null;
        if ($department && !HealthScopeService::selectableDepartments($user)->contains(
            fn (HealthDepartment $row): bool => (int) $row->id === $department
                && (!$row->branch_id || (int) $row->branch_id === $branch)
        )) {
            $this->invalid('department_id', 'unavailable_department');
        }

        return $department;
    }

    private function record(User $user, HealthLabOrder $order, string $action, ?int $itemId = null): void
    {
        HealthAuditRecorder::record('lab.'.$action, [
            'company_id' => $order->company_id,
            'actor' => $user,
            'branch_id' => $order->branch_id,
            'health_department_id' => $order->health_department_id,
            'health_patient_id' => $order->health_patient_id,
            'category' => 'clinical',
            'action' => $action,
            'entity_type' => 'health_lab_orders',
            'entity_id' => $order->id,
            'entity_label' => $order->order_no,
            'meta' => ['order_item_id' => $itemId],
            'sensitive' => true,
        ]);
    }

    private function criticalNotificationType(HealthLabResult $result): string
    {
        return 'health_lab_critical_'.$result->id.'_revision_'.$result->revision;
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('lab_workflow.'.$message)]);
    }
}
