<?php

namespace App\Services\LiveOps;

use App\Models\Company;
use App\Services\Reporting\DiagnosticSourceEvidence;
use App\Support\NestErps;
use App\Support\ProductCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AdminDailyEvidence
{
    // Daily Ops-only specialist signals. These are retained activity counts,
    // not the clinical or payroll detail exposed by company-scoped readers.
    private const SPECIALIST_SOURCES = [
        'health.lab_orders' => ['erps', 'health_lab_orders', 'created_at'],
        'health.hr_punches' => ['erps', 'health_attendance_punches', 'punched_at'],
    ];

    // Admin only. No tenant identities, exception text, credentials or fiscal payloads.
    public function read(array $scope): array
    {
        $from = Carbon::parse($scope['date_from'])->startOfDay();
        $to = Carbon::parse($scope['date_to'])->startOfDay();
        $until = $to->copy()->addDay();
        $history = app(ProbeHistory::class)->read($from, $to, storage_path('logs'));
        $sources = [];
        $columnChecks = [];
        $deadline = microtime(true) + 2;
        foreach (self::SPECIALIST_SOURCES + DiagnosticSourceEvidence::SOURCES as $key => $def) {
            [$product,$table,$stamp] = $def;
            $sources[$key] = $this->sourceRow(
                'No Data', $product, $scope,
                'This source was not evaluated. Open an authorized company report before deciding service health.'
            );
            // Special ledger allocations and pilot sources require their dedicated company adapters.
            if (str_starts_with($key, 'fbrpos.school.') || str_starts_with($key, 'fbrpos.hospital.') ||
                in_array($key, ['fbrpos.projected_refund_events', 'fbrpos.payment_allocations', 'di.payment_events'], true) || isset($def[4])) {
                $sources[$key] = $this->sourceRow(
                    'Company check', $product, $scope,
                    'Company-level evidence requires an authorized company selection. This unchecked row is not a fiscal failure.'
                );

                continue;
            }
            if (microtime(true) > $deadline) {
                $sources[$key] = $this->sourceRow(
                    'No Data', $product, $scope,
                    'The report time budget expired before this source was evaluated. No failure is inferred.'
                );

                continue;
            }
            try {
                $sources[$key] = $this->sourceRow(
                    'No Data', $product, $scope,
                    'The retained source schema is unavailable. No service state is inferred.'
                );
                $di = $key === 'di.fiscal';
                $required = [$di ? 'invoice_id' : 'company_id', $stamp, ...array_keys($def[3] ?? [])];
                $signature = implode('|', $required);
                $columnChecks[$table][$signature] ??= Schema::hasColumns($table, $required);
                if (! $columnChecks[$table][$signature]) {
                    continue;
                }
                $companies = Company::query()->whereIn('product_type', NestErps::storedTypesFor($product))->select('id');
                // Shared tables (audit, notifications, support and backups) also
                // contain other ERP verticals. A healthcare source must never
                // count a school or future vertical as healthcare activity.
                if ($product === 'erps' && str_starts_with($key, 'health.')) {
                    $hasVertical ??= Schema::hasColumn('companies', NestErps::VERTICAL_COLUMN);
                    if (! $hasVertical) {
                        continue;
                    }
                    $companies->where(fn ($q) => $q->whereNull(NestErps::VERTICAL_COLUMN)->orWhere(NestErps::VERTICAL_COLUMN, NestErps::HEALTH));
                }
                $q = DB::table($table.' as e')->where('e.'.$stamp, '>=', $from)->where('e.'.$stamp, '<', $until);
                if ($di) {
                    $q->join('invoices as i', 'i.id', '=', 'e.invoice_id');
                }
                foreach ($def[3] ?? [] as $column => $value) {
                    $q->where('e.'.$column, $value);
                }
                $q->whereIn($di ? 'i.company_id' : 'e.company_id', $companies)->select('e.'.$stamp.' as observed')->limit(5001);
                $row = DB::query()->fromSub($q, 'sample')->selectRaw('COUNT(*) as n, MAX(observed) as latest')->first();
                $state = $row->n > 5000 ? 'Limited' : ($row->n ? 'Recorded' : 'No retained rows');
                $reason = match ($state) {
                    'Limited' => 'More than 5,000 retained rows matched. Use the authorized company report for exact detail.',
                    'Recorded' => 'Stored activity exists in the selected range; activity alone does not prove fiscal acceptance or delivery.',
                    default => 'No retained activity matched the selected range. This is not proof that the product was required or down.',
                };
                $sources[$key] = $this->sourceRow($state, $product, $scope, $reason) + [
                    'count' => min(5000, $row->n),
                    'latest' => $row->n > 5000 ? null : $row->latest,
                ];
            } catch (QueryException) {
                $sources[$key] = $this->sourceRow(
                    'No Data', $product, $scope,
                    'The retained source could not be read. Other Daily Ops sections remain available; no failure is inferred.'
                );
            }
        }
        $timeline = [];
        foreach (['Failed job' => ['failed_jobs', 'failed_at', []], 'Release record updated' => ['owner_deployment_approval_requests', 'updated_at', ['pull_request_number', 'status', 'deployed_sha']], 'Daily snapshot' => ['live_ops_diagnostic_reports', 'created_at', ['payload->overall->status as status', 'payload->queue_worker_health->heartbeat_stale as stale']]] as $label => [$table,$stamp,$columns]) {
            try {
                $q = DB::table($table)->where($stamp, '>=', $from)->where($stamp, '<', $until);
                if ($label === 'Daily snapshot') {
                    $q->where('operation', 'DAILY_OPS')->whereNull('company_id');
                }
                $rows = $q->orderByDesc($stamp)->limit(51)->get([$stamp, ...$columns]);
                $events = [];
                foreach ($rows->take(50) as $row) {
                    $status = in_array($row->status ?? null, ['GREEN', 'PARTIAL', 'ATTENTION', 'CRITICAL', 'UNKNOWN', 'pending', 'approved', 'dispatching', 'claimed', 'merged', 'deploy_registered', 'deploying', 'succeeded', 'failed', 'expired', 'rejected'], true) ? $row->status : '';
                    $sha = preg_match('/^[a-f0-9]{40}$/D', $row->deployed_sha ?? '') ? $row->deployed_sha : '';
                    $pr = isset($row->pull_request_number) ? '#'.(int) $row->pull_request_number : '';
                    $worker = $label === 'Daily snapshot' ? match ((string) ($row->stale ?? '')) {
                        'true','1' => 'worker stale','false','0' => 'worker heartbeat current',default => 'worker unknown'
                    } : '';
                    $events[] = $row->$stamp." $pr $status $sha $worker";
                }
                $timeline[$label] = ['events' => $events, 'limited' => $rows->count() > 50];
            } catch (QueryException) {
                $timeline[$label] = null;
            }
        }

        $samples = app(PlatformSamples::class)->history($from, $to);

        return compact('history', 'sources', 'timeline', 'samples');
    }

    private function sourceRow(string $state, string $product, array $scope, string $reason): array
    {
        $normalized = ProductCatalog::normalize($product) ?? $product;

        return [
            'state' => $state,
            'reason' => $reason,
            'report_url' => route('saas.admin.live-ops', [
                'product' => $normalized,
                'date_from' => $scope['date_from'],
                'date_to' => $scope['date_to'],
            ]),
        ];
    }
}
