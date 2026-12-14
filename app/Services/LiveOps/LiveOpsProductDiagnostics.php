<?php

namespace App\Services\LiveOps;

use App\Models\Company;
use App\Models\PosAgentDevice;
use App\Services\Reporting\DiagnosticSourceEvidence;
use App\Services\Reporting\ErpAdminFinancialSummary;
use App\Services\Reporting\LocalCollectionReports;
use App\Support\NestErps;
use App\Support\ProductCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LiveOpsProductDiagnostics
{
    private const PRODUCT_SOURCES = [
        ProductCatalog::POS => [
            'pos.sales' => 'PRA sales records',
            'pra.fiscal' => 'PRA fiscal attempts',
            'pos.print_receipts' => 'Recorded print evidence',
        ],
        ProductCatalog::FBRPOS => [
            'fbrpos.sales' => 'FBR POS sales records',
            'fbrpos.fiscal' => 'FBR POS fiscal attempts',
            'fbrpos.callbacks' => 'FBR IMS callback evidence',
        ],
        ProductCatalog::DI => [
            'di.sales' => 'Digital invoices',
            'di.fiscal' => 'Digital invoicing fiscal attempts',
            'di.stock_postings' => 'Digital invoicing stock postings',
        ],
    ];

    public function __construct(
        private readonly DiagnosticSourceEvidence $sources,
        private readonly LocalCollectionReports $collections,
        private readonly CollectionReceiptDiagnostics $receiptFiscal,
        private readonly ErpAdminFinancialSummary $erpFinancials,
    ) {}

    public function vertical(Company $company): ?string
    {
        if (! NestErps::isProductType($company->product_type)) {
            return null;
        }

        // Legacy rows without a discriminator are Healthcare. Unknown explicit
        // values must never be evaluated using another vertical's adapters.
        return $company->getAttribute(NestErps::VERTICAL_COLUMN) ?: NestErps::DEFAULT_VERTICAL;
    }

    public function read(Company $company, array $scope): array
    {
        $product = ProductCatalog::normalize($company->product_type);
        $vertical = $this->vertical($company);
        $sourcePrefix = $product === ProductCatalog::ERPS ? 'health' : $product;
        $sourceScope = $scope;
        unset($sourceScope['counter_id']);

        $definitions = $this->sourceDefinitions($company, $product, $vertical);
        $definitions[$sourcePrefix.'.platform_audit'] = 'Platform audit records';

        $measurements = [];
        foreach ($definitions as $source => $label) {
            $measurements[] = $this->measure($company, $sourceScope, $source, $label);
        }

        $local = null;
        $fiscal = null;
        if ($product === ProductCatalog::FBRPOS && $company->isLocalCollectionPilot()) {
            try {
                $local = $this->collections->read($company, $sourceScope);
            } catch (QueryException) {
                $local = ['coverage' => ['status' => 'UNAVAILABLE', 'reason' => 'Stored collection records could not be read.']];
            }
            $fiscal = $this->receiptFiscal->read($company, $sourceScope);
        }

        $erp = null;
        if ($product === ProductCatalog::ERPS && $vertical !== NestErps::HEALTH) {
            $erp = ['state' => 'Unsupported', 'message' => 'Module-specific diagnostics are unavailable for this ERP vertical. Shared checks are shown above.'];
            if ($vertical === NestErps::SCHOOL) {
                try {
                    $finance = $this->erpFinancials->forCompanies(collect([$company]), $sourceScope)->get($company->id);
                    $fees = $finance['school_fees'] ?? null;
                    $erp = [
                        'state' => $fees === null ? 'Missing' : 'Measured',
                        'message' => 'School ERP fee activity uses the selected calendar dates and campus. Healthcare checks do not apply.',
                        'fees' => $fees,
                    ];
                } catch (QueryException) {
                    $erp = ['state' => 'Missing', 'message' => 'School ERP fee records could not be read.'];
                }
            }
        }

        return [
            'measurements' => $measurements,
            'local' => $local,
            'fiscal' => $fiscal,
            'erp' => $erp,
            'counter' => isset($scope['counter_id'])
                ? $this->counterEvidence($company, (int) $scope['counter_id'], $scope)
                : null,
            'measured_at' => now()->toIso8601String(),
        ];
    }

    private function counterEvidence(Company $company, int $counterId, array $scope): array
    {
        $counter = PosAgentDevice::query()
            ->where('company_id', $company->id)
            ->whereKey($counterId)
            ->first();
        if (! $counter) {
            return ['state' => 'No Data', 'reason' => 'The selected counter is not available in this company scope.'];
        }

        $lastSeen = $counter->last_seen_at;
        $state = match (true) {
            $lastSeen === null => 'No Data',
            $lastSeen->gt(now()->subMinutes(2)) => 'Healthy',
            $lastSeen->gt(now()->subHours(2)) => 'Attention',
            default => 'Down',
        };
        $print = null;
        if (Schema::hasTable('pos_print_jobs') && Schema::hasColumns('pos_print_jobs', [
            'company_id', 'device_uid', 'status', 'attempts', 'target_printer', 'created_at',
        ])) {
            $print = DB::table('pos_print_jobs')
                ->where('company_id', $company->id)
                ->where('device_uid', $counter->device_uid)
                ->where('created_at', '>=', Carbon::parse($scope['date_from'])->startOfDay())
                ->where('created_at', '<', Carbon::parse($scope['date_to'])->addDay()->startOfDay())
                ->orderByDesc('id')
                ->first(['status', 'attempts', 'target_printer', 'created_at']);
        }

        return [
            'state' => $state,
            'label' => $counter->label(),
            'agent_version' => $counter->agent_version,
            'last_signal_at' => optional($lastSeen)?->toIso8601String(),
            'assigned_receipt_printer' => $counter->receipt_printer,
            'reported_printer_count' => count($counter->printers ?? []),
            'printers_reported_at' => optional($counter->printers_reported_at)?->toIso8601String(),
            'last_print_attempt' => $print ? [
                'status' => $print->status,
                'attempts' => (int) $print->attempts,
                'target_printer' => $print->target_printer,
                'at' => Carbon::parse($print->created_at)->toIso8601String(),
            ] : null,
            'reason' => match ($state) {
                'Healthy' => 'Counter signal is within two minutes.',
                'Attention' => 'Recent signal is missing, but the counter has not yet crossed the two-hour offline threshold.',
                'Down' => 'The last retained signal is at least two hours old.',
                default => 'No counter signal is retained.',
            },
        ];
    }

    private function sourceDefinitions(Company $company, string $product, ?string $vertical): array
    {
        if ($product === ProductCatalog::ERPS) {
            return NestErps::hasVertical($vertical) ? NestErps::verticalValue($vertical, 'diagnostic_sources', []) : [];
        }
        if ($product === ProductCatalog::FBRPOS && $company->isLocalCollectionPilot()) {
            return $company->isSchoolFeePilot()
                ? ['fbrpos.school.receipts' => 'School fee receipts', 'fbrpos.school.closings' => 'School cash closings']
                : ['fbrpos.hospital.payments' => 'Hospital payment receipts', 'fbrpos.hospital.closings' => 'Hospital cash closings'];
        }

        return self::PRODUCT_SOURCES[$product] ?? [];
    }

    private function measure(Company $company, array $scope, string $source, string $label): array
    {
        $evidence = $this->sources->forCompany($company, $scope + ['source' => $source, 'limit' => 1]);
        $observation = $evidence['collection_observation'];
        $observedAt = $observation['collected_at'] ?? null;
        $count = $evidence['observed']['retained_rows_in_window'] ?? null;
        $state = match (true) {
            $evidence['status'] === 'BRANCH_SCOPE_UNAVAILABLE' => 'Unsupported',
            $count === null => 'Missing',
            $count === 0 => 'Measured zero',
            default => 'Measured',
        };

        return [
            'label' => $label,
            'state' => $state,
            'count' => $count,
            'latest_evidence' => $evidence['observed']['latest_in_window'] ?? null,
            'observed_at' => $observedAt,
            'observation_state' => $this->observationState($observation, $scope['date_to']),
        ];
    }

    private function observationState(array $observation, string $through): string
    {
        if ($observation['status'] === 'UNAVAILABLE_FOR_BRANCH_SCOPE') {
            return 'Unsupported at branch scope';
        }
        if (! in_array($observation['status'], ['OBSERVED', 'NO_RETAINED_EVENTS'], true)
            || ($observation['registry_version'] ?? null) !== DiagnosticSourceEvidence::REGISTRY_VERSION
            || empty($observation['collected_at'])) {
            return 'Missing';
        }

        // Historical reports show the observation for their selected dates.
        // The collector is scheduled daily. Two days allow for the first missed run.
        $last = Carbon::parse($observation['collected_at'], $observation['timestamp_storage_timezone']);

        return $through >= today(config('reporting_connector.timezone'))->toDateString() && $last->lt(now()->subDays(2))
            ? 'Stale'
            : 'Recorded';
    }
}
