<?php

namespace App\Services\LiveOps;

use App\Models\Company;
use App\Models\LiveOpsAgentCommand;
use App\Models\LiveOpsDiagnosticReport;
use App\Models\PosAgentDevice;
use App\Models\PosPrintJob;
use App\Models\PosTransaction;
use App\Models\PraLog;
use App\Support\KotPrintState;
use App\Support\PrinterIdentity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Allow-listed, tenant-isolated, redacted Live Ops diagnostics reader.
 * Never accepts SQL. NestPOS PRA (product_type=pos) focus.
 */
class LiveOpsDiagnosticsService
{
    public function __construct(
        private LiveOpsRedactor $redactor,
        private LiveOpsAuditService $audit,
        private LiveOpsPlatformHealth $platform,
        private LiveOpsCompanyResolver $resolver,
        private LiveOpsInvoiceDiagnostic $invoiceDiagnostic,
    ) {
    }

    public function run(string $operation, array $input = []): array
    {
        $operation = strtoupper(trim($operation));
        $allowed = config('live_ops.diagnostic_operations', []);
        if (!in_array($operation, $allowed, true)) {
            throw new \InvalidArgumentException("Unknown or disallowed diagnostic operation: {$operation}");
        }

        [$dateFrom, $dateTo] = $this->resolveDateRange($input);
        $requester = isset($input['requester']) ? mb_substr((string) $input['requester'], 0, 120) : null;
        $companyId = isset($input['company_id']) ? (int) $input['company_id'] : null;
        $companyName = isset($input['company_name']) ? trim((string) $input['company_name']) : null;
        $invoiceReference = isset($input['invoice_reference']) ? trim((string) $input['invoice_reference']) : null;

        if ($companyName && !$companyId) {
            $resolved = $this->resolver->resolve($companyName);
            $companyId = $resolved['company_id'];
        }

        $detailPage = isset($input['detail_page']) ? max(1, (int) $input['detail_page']) : null;
        $payload = match ($operation) {
            'COMPANY_HEALTH' => $this->companyHealth($this->requireCompanyId($companyId)),
            'BILLING_SUMMARY' => $this->billingSummary($dateFrom, $dateTo, $companyId, detailPage: $detailPage),
            // This diagnostic is deliberately fleet-wide; do not present paged
            // fleet detail as though it were filtered to a selected company.
            'BILLING_BY_COMPANY' => $this->billingByCompany($dateFrom, $dateTo, $companyId ? null : $detailPage),
            'PRA_HEALTH' => $companyId
                ? $this->praHealth($this->requireCompanyId($companyId), $dateFrom, $dateTo)
                : $this->praHealthFleet($dateFrom, $dateTo),
            'AGENT_HEALTH' => $companyId
                ? $this->agentHealth($companyId)
                : $this->agentFleetHealth(),
            'PRINTER_HEALTH' => $this->printerHealth(
                $this->requireCompanyId($companyId),
                !empty($input['date_from']) || !empty($input['date_to']) ? $dateFrom : null,
                $dateTo,
            ),
            'ERROR_SUMMARY' => $companyId
                ? $this->errorSummary($this->requireCompanyId($companyId), $dateFrom, $dateTo)
                : $this->errorSummaryFleet($dateFrom, $dateTo),
            'COMPANY_DIAGNOSTIC' => $this->companyDiagnostic($this->requireCompanyId($companyId), $dateFrom, $dateTo),
            'INVOICE_DIAGNOSTIC' => $this->invoiceDiagnostic->run($this->requireCompanyId($companyId), $invoiceReference),
            'PROBLEMATIC_COMPANIES' => $this->problematicCompanies($dateFrom, $dateTo),
            'SERVER_HEALTH' => $this->serverHealth(),
            'DAILY_OPS' => $this->dailyOps($dateFrom, $dateTo),
            default => throw new \InvalidArgumentException("Unhandled operation: {$operation}"),
        };

        $reportId = (string) Str::ulid();
        $envelope = [
            'report_id' => $reportId,
            'operation' => $operation,
            'timestamp' => now()->toIso8601String(),
            'scope' => [
                'product_types' => config('live_ops.product_types', ['pos']),
                'company_id' => $companyId,
                'date_from' => $dateFrom->toDateString(),
                'date_to' => $dateTo->toDateString(),
                'invoice_reference' => $invoiceReference,
            ],
            'result_count' => $this->countResults($payload),
            'summary_text' => $this->humanSummary($operation, $payload),
            'data' => $this->redactor->redact($payload),
        ];
        $envelope['artifact_digest'] = $this->redactor->artifactDigest($envelope['data']);

        if (Schema::hasTable('live_ops_diagnostic_reports')) {
            LiveOpsDiagnosticReport::create([
                'report_id' => $reportId,
                'operation' => $operation,
                'company_id' => $companyId,
                'date_from' => $dateFrom->toDateString(),
                'date_to' => $dateTo->toDateString(),
                'requester' => $requester,
                'artifact_digest' => $envelope['artifact_digest'],
                'result_count' => $envelope['result_count'],
                'summary' => ['text' => $envelope['summary_text']],
                'payload' => $envelope['data'],
            ]);
        }

        $this->audit->record(
            eventType: 'diagnostic.request',
            requester: $requester,
            companyId: $companyId,
            operation: $operation,
            reportId: $reportId,
            params: [
                'company_id' => $companyId,
                'date_from' => $dateFrom->toDateString(),
                'date_to' => $dateTo->toDateString(),
                'invoice_reference' => $invoiceReference,
            ],
            artifactDigest: $envelope['artifact_digest'],
            resultStatus: 'ok',
            metadata: ['result_count' => $envelope['result_count']],
            adminId: isset($input['admin_id']) ? (int) $input['admin_id'] : null,
        );

        return $envelope;
    }

    private function requireCompanyId(?int $companyId): int
    {
        if (!$companyId || $companyId < 1) {
            throw new \InvalidArgumentException('company_id (or resolvable company_name) is required');
        }

        return $companyId;
    }

    private function resolveDateRange(array $input): array
    {
        $maxDays = (int) config('live_ops.limits.max_date_range_days', 31);
        $to = !empty($input['date_to'])
            ? Carbon::parse($input['date_to'])->startOfDay()
            : now()->startOfDay();
        $from = !empty($input['date_from'])
            ? Carbon::parse($input['date_from'])->startOfDay()
            : $to->copy();

        if ($from->gt($to)) {
            throw new \InvalidArgumentException('date_from must be <= date_to');
        }
        if ($from->diffInDays($to) > $maxDays) {
            throw new \InvalidArgumentException("date range exceeds max {$maxDays} days");
        }

        return [$from, $to];
    }

    private function posCompaniesQuery()
    {
        $suffix = config('live_ops.exclude_email_suffix', '@scaletest.pk');

        return Company::query()
            ->whereIn('product_type', config('live_ops.product_types', ['pos']))
            ->where(function ($q) use ($suffix) {
                $q->whereNull('email')->orWhere('email', 'not like', '%'.$suffix);
            });
    }

    private function loadCompany(int $companyId): Company
    {
        $company = $this->posCompaniesQuery()->where('id', $companyId)->first();
        if (!$company) {
            throw new \InvalidArgumentException("Company {$companyId} not found in NestPOS PRA scope");
        }

        return $company;
    }

    private function companyHealth(int $companyId): array
    {
        $c = $this->loadCompany($companyId);
        $devices = [];
        if (Schema::hasTable('pos_agent_devices')) {
            $devices = PosAgentDevice::where('company_id', $c->id)
                ->orderByDesc('last_seen_at')
                ->limit((int) config('live_ops.limits.max_devices', 20))
                ->get()
                ->map(fn (PosAgentDevice $d) => [
                    'device_uid' => $d->device_uid,
                    'hostname' => $d->hostname,
                    'name' => $d->name,
                    'agent_version' => $d->agent_version,
                    'last_seen_at' => optional($d->last_seen_at)?->toIso8601String(),
                    'online' => $d->isOnline(),
                    'receipt_printer' => $d->receipt_printer,
                    'printer_count' => is_array($d->printers) ? count($d->printers) : 0,
                ])->all();
        }

        return [
            'company' => [
                'id' => $c->id,
                'name' => $c->name,
                'account_code' => $c->account_code ?? null,
                'product_type' => $c->product_type,
                'status' => $c->status ?? null,
                'company_status' => $c->company_status ?? null,
                'pra_reporting_enabled' => (bool) ($c->pra_reporting_enabled ?? false),
                'pra_environment' => $c->pra_environment ?? null,
                'pra_pos_id' => $c->pra_pos_id ?? null,
                'pra_connection_mode' => $c->pra_connection_mode ?? null,
                'agent_enabled' => (bool) ($c->agent_enabled ?? false),
                'agent_submits_pra' => method_exists($c, 'agentHandlesPra') ? $c->agentHandlesPra() : null,
                'agent_online' => $c->agentOnline(),
                'agent_last_seen' => optional($c->agent_last_seen)?->toIso8601String(),
                'agent_version' => $c->agent_version,
                'silent_print_enabled' => $c->printerSettings()['silent_print_enabled'],
            ],
            'devices' => $devices,
        ];
    }

    private function billingDayExpr(string $alias = 't'): string
    {
        $prefix = $alias !== '' ? $alias.'.' : '';
        return Schema::hasColumn('pos_transactions', 'business_date')
            ? "COALESCE({$prefix}business_date, DATE({$prefix}created_at))"
            : "DATE({$prefix}created_at)";
    }

    /**
     * Authoritative NestPOS billing: completed rows, stored totals (PosTaxMath at sale time).
     * Excludes cancelled. Reporting-OFF finals (NULL pra_status) counted as local/reporting-off.
     */
    private function billingSummary(?Carbon $from, ?Carbon $to, ?int $companyId, ?array $ids = null, ?int $detailPage = null): array
    {
        if (!Schema::hasTable('pos_transactions')) {
            return [
                'companies' => [],
                'totals' => $this->emptyTotals(),
                'coverage' => ['total' => 0, 'returned' => 0, 'truncated' => false],
            ];
        }

        $dateExpr = $this->billingDayExpr();
        $hasTransactionType = Schema::hasColumn('pos_transactions', 'transaction_type');
        $salePredicate = $hasTransactionType
            ? "LOWER(COALESCE(t.transaction_type, 'sale')) <> 'return'"
            : '1 = 1';
        $returnPredicate = $hasTransactionType
            ? "LOWER(COALESCE(t.transaction_type, 'sale')) = 'return'"
            : '1 = 0';

        $q = DB::table('pos_transactions as t')
            ->join('companies as c', 'c.id', '=', 't.company_id')
            ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
            ->where(function ($w) {
                $suffix = config('live_ops.exclude_email_suffix', '@scaletest.pk');
                $w->whereNull('c.email')->orWhere('c.email', 'not like', '%'.$suffix);
            })
            ->where('t.status', 'completed')
            ->whereBetween(DB::raw($dateExpr), [$from->toDateString(), $to->toDateString()]);

        if ($companyId) {
            $this->loadCompany($companyId);
            $q->where('t.company_id', $companyId);
        }

        if ($ids !== null) {
            $q->whereIn('t.company_id', $ids);
        }

        // Soft-deleted companies
        if (Schema::hasColumn('companies', 'deleted_at')) {
            $q->whereNull('c.deleted_at');
        }

        // Company detail is intentionally bounded, but the figures labelled
        // as totals must cover the whole authorized query.  Aggregate before
        // applying the detail-row limit so a busy shop outside the ranked
        // slice cannot silently disappear from the fleet total.
        $aggregate = (clone $q)->selectRaw("
            COUNT(DISTINCT t.company_id) as company_count,
            SUM(CASE WHEN {$salePredicate} THEN 1 ELSE 0 END) as invoice_count,
            SUM(CASE WHEN {$returnPredicate} THEN 1 ELSE 0 END) as return_count,
            COALESCE(SUM(CASE WHEN {$salePredicate} THEN t.total_amount ELSE 0 END),0) as gross_total,
            COALESCE(SUM(CASE WHEN {$returnPredicate} THEN t.total_amount ELSE 0 END),0) as return_total,
            COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.total_amount ELSE t.total_amount END),0) as net_total,
            COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.subtotal ELSE t.subtotal END),0) as net_subtotal,
            COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.tax_amount ELSE t.tax_amount END),0) as tax_total,
            SUM(CASE WHEN t.pra_status = 'submitted' THEN 1 ELSE 0 END) as pra_submitted,
            SUM(CASE WHEN t.pra_status = 'failed' THEN 1 ELSE 0 END) as pra_failed
        ")->first();

        $companyCount = (int) ($aggregate->company_count ?? 0);
        $limit = (int) config('live_ops.limits.max_companies_in_report', 200);
        // Clamp against the already-authorized company count before deriving
        // an offset; large requested pages cannot generate unbounded offsets.
        $pageSize = $detailPage === null ? $limit : max(1, $limit);
        $lastPage = $detailPage === null ? 1 : max(1, intdiv(max(0, $companyCount - 1), $pageSize) + 1);
        $page = $detailPage === null ? 1 : min($detailPage, $lastPage);

        $rows = (clone $q)->select(
            't.company_id',
            'c.name as company_name',
            DB::raw("SUM(CASE WHEN {$salePredicate} THEN 1 ELSE 0 END) as invoice_count"),
            DB::raw("SUM(CASE WHEN {$returnPredicate} THEN 1 ELSE 0 END) as return_count"),
            DB::raw("COALESCE(SUM(CASE WHEN {$salePredicate} THEN t.total_amount ELSE 0 END),0) as gross_total"),
            DB::raw("COALESCE(SUM(CASE WHEN {$returnPredicate} THEN t.total_amount ELSE 0 END),0) as return_total"),
            DB::raw("COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.total_amount ELSE t.total_amount END),0) as net_total"),
            DB::raw("COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.subtotal ELSE t.subtotal END),0) as net_subtotal"),
            DB::raw("COALESCE(SUM(CASE WHEN {$returnPredicate} THEN -t.tax_amount ELSE t.tax_amount END),0) as tax_total"),
            DB::raw("SUM(CASE WHEN t.pra_status = 'submitted' THEN 1 ELSE 0 END) as pra_submitted"),
            DB::raw("SUM(CASE WHEN t.pra_status IN ('pending','failed','offline') THEN 1 ELSE 0 END) as pra_open"),
            DB::raw("SUM(CASE WHEN t.pra_status = 'local' OR t.pra_status IS NULL THEN 1 ELSE 0 END) as reporting_off_or_local"),
            DB::raw("SUM(CASE WHEN t.pra_status = 'failed' THEN 1 ELSE 0 END) as pra_failed"),
        )
            ->groupBy('t.company_id', 'c.name')
            ->orderByDesc('gross_total')
            ->orderBy('t.company_id')
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->get();

        $companies = $rows->map(fn ($r) => [
            'company_id' => (int) $r->company_id,
            'company_name' => $r->company_name,
            'invoice_count' => (int) $r->invoice_count,
            'return_count' => (int) $r->return_count,
            'gross_total' => round((float) $r->gross_total, 2),
            'return_total' => round((float) $r->return_total, 2),
            'net_total' => round((float) $r->net_total, 2),
            'net_subtotal' => round((float) $r->net_subtotal, 2),
            'tax_total' => round((float) $r->tax_total, 2),
            'pra_submitted' => (int) $r->pra_submitted,
            'pra_open' => (int) $r->pra_open,
            'pra_failed' => (int) $r->pra_failed,
            'reporting_off_or_local' => (int) $r->reporting_off_or_local,
        ])->all();

        return [
            'companies' => $companies,
            'totals' => [
                'company_count' => $companyCount,
                'invoice_count' => (int) ($aggregate->invoice_count ?? 0),
                'return_count' => (int) ($aggregate->return_count ?? 0),
                'gross_total' => round((float) ($aggregate->gross_total ?? 0), 2),
                'return_total' => round((float) ($aggregate->return_total ?? 0), 2),
                'net_total' => round((float) ($aggregate->net_total ?? 0), 2),
                'net_subtotal' => round((float) ($aggregate->net_subtotal ?? 0), 2),
                'tax_total' => round((float) ($aggregate->tax_total ?? 0), 2),
                'pra_submitted' => (int) ($aggregate->pra_submitted ?? 0),
                'pra_failed' => (int) ($aggregate->pra_failed ?? 0),
            ],
            'coverage' => [
                'total' => $companyCount,
                'returned' => count($companies),
                'truncated' => count($companies) < $companyCount,
            ],
            ...($detailPage === null ? [] : ['detail_pagination' => [
                'page' => $page,
                'page_count' => $lastPage,
                'previous_page' => $page > 1 ? $page - 1 : null,
                'next_page' => $page < $lastPage ? $page + 1 : null,
            ]]),
            'zero_billing_note' => $companyId ? null : 'Use PROBLEMATIC_COMPANIES for zero-billing list',
        ];
    }

    private function emptyTotals(): array
    {
        return [
            'company_count' => 0,
            'invoice_count' => 0,
            'return_count' => 0,
            'gross_total' => 0.0,
            'return_total' => 0.0,
            'net_total' => 0.0,
            'net_subtotal' => 0.0,
            'tax_total' => 0.0,
            'pra_submitted' => 0,
            'pra_failed' => 0,
        ];
    }

    private function billingByCompany(Carbon $from, Carbon $to, ?int $detailPage = null): array
    {
        return $this->billingSummary($from, $to, null, detailPage: $detailPage);
    }

    private function praHealth(int $companyId, Carbon $from, Carbon $to): array
    {
        $this->loadCompany($companyId);
        if (!Schema::hasTable('pos_transactions')) {
            return ['pending' => [], 'failed' => [], 'recent_submitted' => [], 'counts' => []];
        }

        $base = PosTransaction::query()
            ->where('company_id', $companyId)
            ->where('status', 'completed')
            ->whereBetween(DB::raw($this->billingDayExpr('')), [$from->toDateString(), $to->toDateString()]);

        $counts = [
            'pending' => (clone $base)->where('pra_status', 'pending')->count(),
            'failed' => (clone $base)->where('pra_status', 'failed')->count(),
            'offline' => (clone $base)->where('pra_status', 'offline')->count(),
            'submitted' => (clone $base)->where('pra_status', 'submitted')->count(),
            'local_or_null' => (clone $base)->where(function ($q) {
                $q->where('pra_status', 'local')->orWhereNull('pra_status');
            })->count(),
        ];

        $mapTxn = function ($t) {
            return [
                'id' => $t->id,
                'created_at' => optional($t->created_at)?->toIso8601String(),
                'business_date' => $t->business_date ?? null,
                'total_amount' => $t->total_amount,
                'pra_status' => $t->pra_status,
                'pra_response_code' => $t->pra_response_code,
                'pra_error_message' => $this->redactor->redactString((string) ($t->pra_error_message ?? '')),
                'has_pra_invoice_number' => !empty(trim((string) ($t->pra_invoice_number ?? ''))),
                'invoice_mode' => $t->invoice_mode ?? null,
            ];
        };

        $failed = (clone $base)
            ->where('pra_status', 'failed')
            ->orderByDesc('id')
            ->limit((int) config('live_ops.limits.max_pra_failures', 25))
            ->get()
            ->map($mapTxn)
            ->all();

        $pending = (clone $base)
            ->whereIn('pra_status', ['pending', 'offline'])
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map($mapTxn)
            ->all();

        $recentSubmitted = (clone $base)
            ->where('pra_status', 'submitted')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map($mapTxn)
            ->all();

        $praLogs = [];
        if (Schema::hasTable('pra_logs')) {
            $praLogs = PraLog::query()
                ->where('company_id', $companyId)
                ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                ->orderByDesc('id')
                ->limit(15)
                ->get()
                ->map(function ($log) {
                    return $this->redactor->redact([
                        'id' => $log->id,
                        'transaction_id' => $log->transaction_id ?? null,
                        'status' => $log->status ?? null,
                        'response_code' => $log->response_code ?? null,
                        'created_at' => optional($log->created_at)?->toIso8601String(),
                    ]);
                })->all();
        }

        return [
            'counts' => $counts,
            'failed' => $failed,
            'pending' => $pending,
            'recent_submitted' => $recentSubmitted,
            'pra_log_excerpts' => $praLogs,
        ];
    }

    private function agentHealth(int $companyId): array
    {
        $pack = $this->companyHealth($companyId);
        $c = $this->loadCompany($companyId);

        $pendingCommands = [];
        if (Schema::hasTable('live_ops_agent_commands')) {
            $pendingCommands = LiveOpsAgentCommand::where('company_id', $companyId)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->limit(10)
                ->get(['command_id', 'command_type', 'device_uid', 'status', 'expires_at', 'created_at'])
                ->map(fn ($cmd) => [
                    'command_id' => $cmd->command_id,
                    'command_type' => $cmd->command_type,
                    'device_uid' => $cmd->device_uid,
                    'status' => $cmd->status,
                    'expires_at' => optional($cmd->expires_at)?->toIso8601String(),
                    'created_at' => optional($cmd->created_at)?->toIso8601String(),
                ])->all();
        }

        return $pack + [
            'update_telemetry' => [
                'agent_update_target' => $c->agent_update_target ?? null,
                'agent_update_stage' => $c->agent_update_stage ?? null,
                'agent_update_error' => $this->redactor->redactString((string) ($c->agent_update_error ?? '')),
                'agent_update_at' => optional($c->agent_update_at ?? null)?->toIso8601String(),
                'agent_force_update_at' => Schema::hasColumn('companies', 'agent_force_update_at')
                    ? optional($c->agent_force_update_at)?->toIso8601String()
                    : null,
            ],
            'offline_mode' => $c->agent_offline_mode ?? null,
            'pending_commands' => $pendingCommands,
        ];
    }

    private function agentFleetHealth(): array
    {
        $limit = max(0, (int) config('live_ops.limits.max_companies_in_report', 200));
        // The detail cap must not turn a newest-first sample into fleet totals.
        // Stream matching rows once; only the exported detail list is bounded.
        $companies = $this->posCompaniesQuery()
            ->where('agent_enabled', true)
            ->orderByDesc('agent_last_seen')->orderByDesc('id')
            ->select(['id', 'name', 'agent_last_seen', 'agent_version', 'agent_enabled', 'pos_printer_settings', 'agent_update_stage', 'agent_update_error'])
            ->cursor();

        $counts = ['enabled' => 0, 'online' => 0, 'long_offline' => 0];
        $rows = [];
        foreach ($companies as $c) {
            $online = $c->agentOnline();
            $longOffline = $c->agentLongOffline();
            $counts['enabled']++;
            $counts['online'] += (int) $online;
            $counts['long_offline'] += (int) $longOffline;
            if (count($rows) >= $limit) {
                continue;
            }
            $rows[] = [
                'company_id' => $c->id,
                'name' => $c->name,
                'online' => $online,
                'long_offline' => $longOffline,
                'last_seen' => optional($c->agent_last_seen)?->toIso8601String(),
                'version' => $c->agent_version,
                'silent_print' => $c->printerSettings()['silent_print_enabled'],
                'update_stage' => $c->agent_update_stage ?? null,
                'update_error' => $this->redactor->redactString((string) ($c->agent_update_error ?? '')),
            ];
        }

        return [
            'agents' => $rows,
            'counts' => $counts,
            'coverage' => [
                'total' => $counts['enabled'],
                'returned' => count($rows),
                'truncated' => count($rows) < $counts['enabled'],
            ],
        ];
    }

    private function printerHealth(int $companyId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $c = $this->loadCompany($companyId);
        $settings = $c->printerSettings();
        $jobs = [];
        $coverage = ['mode' => $from ? 'date_range' : 'latest', 'total_matching' => null,
            'returned' => 0, 'omitted' => null, 'truncated' => null,
            'from' => $from?->copy()->startOfDay()->toIso8601String(),
            'to' => $from ? $to?->copy()->endOfDay()->toIso8601String() : null];
        if (Schema::hasTable('pos_print_jobs')) {
            $hasOrder = Schema::hasColumn('pos_print_jobs', 'restaurant_order_id');
            $hasFetched = Schema::hasColumn('pos_print_jobs', 'content_fetched_at');
            $hasLines = Schema::hasColumn('pos_print_jobs', 'printed_item_ids');
            $query = PosPrintJob::where('company_id', $companyId);
            $limit = (int) config('live_ops.limits.max_print_jobs', 25);
            if ($from) {
                $query->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                $coverage['total_matching'] = (clone $query)->count();
                $limit = max(1, min(1000, (int) config('live_ops.limits.max_print_history_jobs', 500)));
            }
            $jobs = $query->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(function (PosPrintJob $j) use ($hasOrder, $hasFetched, $hasLines, $settings) {
                    $state = KotPrintState::forJob($j);
                    $target = (string) ($j->target_printer ?? '');
                    $lineCount = 0;
                    if ($hasLines && is_array($j->printed_item_ids)) {
                        $lineCount = count($j->printed_item_ids);
                    }
                    $token = (string) ($j->claim_token ?? '');
                    $channel = str_starts_with($token, 'ac:kot:') ? 'local_handoff' : 'cloud';

                    return [
                        'id' => $j->id,
                        'type' => $j->type,
                        'target_printer' => $j->target_printer,
                        'normalized_target_printer' => PrinterIdentity::normalize($target),
                        'printer_identity_match' => PrinterIdentity::reportedHas($settings['available_printers'] ?? [], $target),
                        'status' => $j->status,
                        'display_state' => $state['key'],
                        'device_uid' => $j->device_uid,
                        'created_by_user_id' => $j->created_by,
                        'channel' => $channel,
                        'kitchen_line_count' => $lineCount,
                        'error' => $this->redactor->redactString((string) ($j->error ?? '')),
                        'attempts' => $j->attempts,
                        'transaction_id' => $j->transaction_id,
                        'restaurant_order_id' => $hasOrder ? $j->restaurant_order_id : null,
                        'content_fetched_at' => $hasFetched ? optional($j->content_fetched_at)?->toIso8601String() : null,
                        'created_at' => optional($j->created_at)?->toIso8601String(),
                        'updated_at' => optional($j->updated_at)?->toIso8601String(),
                    ];
                })->all();
        }

        $coverage['returned'] = count($jobs);
        if ($coverage['total_matching'] !== null) {
            $coverage['omitted'] = max(0, $coverage['total_matching'] - count($jobs));
            $coverage['truncated'] = $coverage['omitted'] > 0;
        }

        $devices = [];
        if (Schema::hasTable('pos_agent_devices')) {
            $devices = PosAgentDevice::where('company_id', $companyId)
                ->orderByDesc('last_seen_at')
                ->limit((int) config('live_ops.limits.max_devices', 20))
                ->get()
                ->map(fn (PosAgentDevice $d) => [
                    'device_uid' => $d->device_uid,
                    'name' => $d->label(),
                    'online' => $d->isOnline(),
                    'receipt_printer' => $d->receipt_printer,
                    'discovered_printers' => collect($d->printers ?? [])->pluck('name')->values()->all(),
                    'printers_reported_at' => optional($d->printers_reported_at)?->toIso8601String(),
                ])->all();
        }

        return [
            'silent_print_enabled' => $settings['silent_print_enabled'],
            'assigned_receipt_printer' => $settings['receipt_printer'],
            'assigned_kot_printer' => $settings['kot_printer'] ?? null,
            'kot_printer_stale' => PrinterIdentity::savedNameLooksStale(
                $settings['kot_printer'] ?? null,
                $settings['available_printers'] ?? []
            ),
            'discovered_printers' => collect($settings['available_printers'] ?? [])->map(fn ($p) => [
                'name' => $p['name'] ?? null,
                'normalized_name' => PrinterIdentity::normalize($p['name'] ?? null),
                'displayName' => $p['displayName'] ?? null,
                'isDefault' => (bool) ($p['isDefault'] ?? false),
                'isTextOnly' => (bool) ($p['isTextOnly'] ?? false),
            ])->values()->all(),
            'printers_reported_at' => $settings['printers_reported_at'],
            'agent_online' => $c->agentOnline(),
            'devices' => $devices,
            'recent_jobs' => $jobs,
            'job_coverage' => $coverage,
            'failed_job_count' => collect($jobs)->where('status', 'failed')->count(),
            'stuck_job_count' => $this->stuckPrintCount($jobs),
            'job_counts' => $this->printJobCounts($companyId, $jobs),
            'kot_chain' => $this->kotChain($companyId, $jobs),
        ];
    }

    /**
     * Least-privilege redacted KOT chain for owner-approved Live Ops.
     * IDs, timestamps, printer identity, device/user refs, channel and
     * burst counts only — never item names, receipts, or customer data.
     *
     * @param  list<array<string, mixed>>  $jobs
     */
    private function kotChain(int $companyId, array $jobs): array
    {
        $kot = collect($jobs)->whereIn('type', ['kot', 'kot_void', 'fbr_kot']);
        $byMinute = [];
        foreach ($kot as $job) {
            $minute = substr((string) ($job['created_at'] ?? ''), 0, 16);
            $byMinute[$minute] = ($byMinute[$minute] ?? 0) + 1;
        }
        $mismatches = $kot->filter(fn ($j) => ($j['target_printer'] ?? null)
            && !($j['printer_identity_match'] ?? false))->count();

        return [
            'company_id' => $companyId,
            'kot_jobs' => $kot->count(),
            'local_handoffs' => $kot->where('channel', 'local_handoff')->count(),
            'cloud_jobs' => $kot->where('channel', 'cloud')->count(),
            'action_required' => $kot->where('display_state', KotPrintState::ACTION_REQUIRED)->count(),
            'pending' => $kot->where('display_state', KotPrintState::PENDING)->count(),
            'printing' => $kot->where('display_state', KotPrintState::PRINTING)->count(),
            'printer_mismatches' => $mismatches,
            'concurrent_burst_max' => $byMinute === [] ? 0 : max($byMinute),
            'device_uids' => $kot->pluck('device_uid')->filter()->unique()->values()->all(),
            'created_by_user_ids' => $kot->pluck('created_by_user_id')->filter()->unique()->values()->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     */
    private function stuckPrintCount(array $jobs): int
    {
        $minutes = (int) config('live_ops.autonomous.stuck_print_minutes', 5);
        $cutoff = now()->subMinutes($minutes);

        return collect($jobs)->filter(function (array $j) use ($cutoff) {
            $status = (string) ($j['status'] ?? '');
            if (!in_array($status, ['pending', 'printing', 'claimed', 'queued'], true)) {
                return false;
            }
            $at = $j['updated_at'] ?? $j['created_at'] ?? null;
            if (!$at) {
                return false;
            }
            try {
                return Carbon::parse($at)->lt($cutoff);
            } catch (\Throwable $e) {
                return false;
            }
        })->count();
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return array{total:int,pending:int,printing:int,done:int,failed:int}
     */
    private function printJobCounts(int $companyId, array $jobs): array
    {
        $counts = [
            'total' => count($jobs),
            'pending' => collect($jobs)->where('status', 'pending')->count(),
            'printing' => collect($jobs)->where('status', 'printing')->count(),
            'done' => collect($jobs)->whereIn('status', ['done', 'printed', 'completed'])->count(),
            'failed' => collect($jobs)->where('status', 'failed')->count(),
        ];
        if (Schema::hasTable('pos_print_jobs')) {
            $counts['total_today'] = PosPrintJob::where('company_id', $companyId)
                ->where('created_at', '>=', now()->startOfDay())
                ->count();
        }

        return $counts;
    }

    private function errorSummary(int $companyId, Carbon $from, Carbon $to, ?array $printer = null): array
    {
        $pra = $this->praHealth($companyId, $from, $to);
        $printer ??= $this->printerHealth($companyId, $from, $to);
        $agent = $this->agentHealth($companyId);

        $errors = [];
        foreach ($pra['failed'] as $f) {
            if (!empty($f['pra_error_message'])) {
                $errors[] = [
                    'source' => 'pra',
                    'ref' => 'txn:'.$f['id'],
                    'message' => $f['pra_error_message'],
                    'at' => $f['created_at'],
                ];
            }
        }
        foreach ($printer['recent_jobs'] as $j) {
            if (($j['status'] ?? '') === 'failed' && !empty($j['error'])) {
                $errors[] = [
                    'source' => 'print',
                    'ref' => 'job:'.$j['id'],
                    'message' => $j['error'],
                    'at' => $j['created_at'],
                ];
            }
        }
        if (!empty($agent['update_telemetry']['agent_update_error'])) {
            $errors[] = [
                'source' => 'agent_update',
                'ref' => 'company:'.$companyId,
                'message' => $agent['update_telemetry']['agent_update_error'],
                'at' => $agent['update_telemetry']['agent_update_at'],
            ];
        }

        $max = (int) config('live_ops.limits.max_error_lines', 40);

        return [
            'errors' => array_slice($errors, 0, $max),
            'agent_online' => $agent['company']['agent_online'] ?? false,
            'pra_failed_count' => $pra['counts']['failed'] ?? 0,
            'print_failed_count' => $printer['failed_job_count'] ?? 0,
        ];
    }

    private function companyDiagnostic(int $companyId, Carbon $from, Carbon $to): array
    {
        $company = $this->companyHealth($companyId);
        $billing = $this->billingSummary($from, $to, $companyId);
        $pra = $this->praHealth($companyId, $from, $to);
        $agent = $this->agentHealth($companyId);
        $printer = $this->printerHealth($companyId, $from, $to);
        $errors = $this->errorSummary($companyId, $from, $to, $printer);

        $likely = $this->inferRootCause($company, $pra, $agent, $printer, $errors);
        $recommend = $this->recommendFix($likely);
        try {
            $dayClose = app(\App\Services\Reporting\DayCloseEvidence::class)->read($companyId, ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()]);
        } catch (\Throwable $e) {
            // Legacy schemas/ranges must not erase the other diagnostic signals or leak SQL.
            $dayClose = ['coverage' => ['status' => 'UNAVAILABLE', 'complete' => false, 'reason' => 'Saved cash evidence could not be read. No balance conclusion is available.'], 'records' => []];
        }
        $salesEvidence = app(SalesEvidence::class)->read([$companyId], $from, $to)[$companyId];
        $coverage = app(\App\Services\Reporting\DiagnosticCoverage::class)->assessment($dayClose, 'pos', $salesEvidence);

        return [
            'company' => $company['company'],
            'devices' => $company['devices'],
            'billing' => $billing,
            'pra' => $pra,
            'agent' => [
                'online' => $company['company']['agent_online'],
                'last_seen' => $company['company']['agent_last_seen'],
                'version' => $company['company']['agent_version'],
                'update_telemetry' => $agent['update_telemetry'],
                'pending_commands' => $agent['pending_commands'],
            ],
            'printer' => $printer,
            'errors' => $errors['errors'],
            'likely_root_cause' => $likely,
            'recommended_fix' => $recommend,
            'day_close' => $dayClose,
            'sales_evidence' => $salesEvidence,
            'coverage' => $coverage,
            'remediation_note' => 'Diagnosis never executes fixes. Owner must explicitly approve a low/medium allow-listed remediation.',
        ];
    }

    private function problematicCompanies(Carbon $from, Carbon $to): array
    {
        $billing = $this->billingSummary($from, $to, null);
        $approved = $this->posCompaniesQuery()->where(function ($q) {
            $q->where('status', 'approved')->orWhereNull('status');
        });
        $all = (clone $approved)->limit((int) config('live_ops.limits.max_companies_in_report', 200))
            ->get(['id', 'name', 'agent_enabled', 'agent_last_seen', 'pos_printer_settings']);

        $zeroCount = null;
        $zeroBilling = [];
        if (Schema::hasTable('pos_transactions')) {
            $zero = (clone $approved)->whereNotExists(function ($q) use ($from, $to) {
                $q->selectRaw('1')->from('pos_transactions as t')
                    ->whereColumn('t.company_id', 'companies.id')->where('t.status', 'completed')
                    ->whereBetween(DB::raw($this->billingDayExpr()), [$from->toDateString(), $to->toDateString()]);
            });
            $zeroCount = $zero->count();
            $zeroBilling = $zero->orderBy('id')->limit(100)->get(['id', 'name'])
                ->map(fn ($c) => ['company_id' => $c->id, 'name' => $c->name])->all();
        }

        $offlineAgents = $all->filter(fn (Company $c) => $c->agent_enabled && !$c->agentOnline())
            ->take(100)
            ->map(fn (Company $c) => [
                'company_id' => $c->id,
                'name' => $c->name,
                'last_seen' => optional($c->agent_last_seen)?->toIso8601String(),
                'long_offline' => $c->agentLongOffline(),
            ])->values()->all();

        $praFails = [];
        if (Schema::hasTable('pos_transactions')) {
            $praFails = DB::table('pos_transactions as t')
                ->join('companies as c', 'c.id', '=', 't.company_id')
                ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
                ->where('t.pra_status', 'failed')
                ->whereBetween(DB::raw($this->billingDayExpr()), [$from->toDateString(), $to->toDateString()])
                ->select('t.company_id', 'c.name', DB::raw('COUNT(*) as fail_count'))
                ->groupBy('t.company_id', 'c.name')
                ->orderByDesc('fail_count')
                ->limit(50)
                ->get()
                ->map(fn ($r) => [
                    'company_id' => (int) $r->company_id,
                    'name' => $r->name,
                    'fail_count' => (int) $r->fail_count,
                ])->all();
        }

        $printFails = [];
        if (Schema::hasTable('pos_print_jobs')) {
            $printFails = DB::table('pos_print_jobs as j')
                ->join('companies as c', 'c.id', '=', 'j.company_id')
                ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
                ->where('j.status', 'failed')
                ->where('j.created_at', '>=', $from->copy()->startOfDay())
                ->where('j.created_at', '<=', $to->copy()->endOfDay())
                ->select('j.company_id', 'c.name', DB::raw('COUNT(*) as fail_count'))
                ->groupBy('j.company_id', 'c.name')
                ->orderByDesc('fail_count')
                ->limit(50)
                ->get()
                ->map(fn ($r) => [
                    'company_id' => (int) $r->company_id,
                    'name' => $r->name,
                    'fail_count' => (int) $r->fail_count,
                ])->all();
        }

        return [
            'billing_today_or_range' => $billing['totals'],
            'top_billing' => array_slice($billing['companies'], 0, 10),
            'bottom_billing' => array_slice(array_reverse($billing['companies']), 0, 10),
            'zero_billing' => $zeroBilling,
            'zero_billing_count' => $zeroCount,
            'zero_billing_basis' => 'Approved shops without retained completed rows. Check saved closes. At most 100 names shown.',
            'offline_agents' => $offlineAgents,
            'pra_failures' => $praFails,
            'print_failures' => $printFails,
        ];
    }

    /**
     * Fleet ERROR_SUMMARY — PRA/print/agent errors plus application/queue signals.
     * Company attribution only; no cross-tenant payload dumps.
     */
    private function errorSummaryFleet(Carbon $from, Carbon $to): array
    {
        $max = (int) config('live_ops.limits.max_error_lines', 40);
        $errors = [];
        $praFailedByCompany = [];
        $printFailedByCompany = [];

        if (Schema::hasTable('pos_transactions')) {
            $praRows = DB::table('pos_transactions as t')
                ->join('companies as c', 'c.id', '=', 't.company_id')
                ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
                ->where(function ($w) {
                    $suffix = config('live_ops.exclude_email_suffix', '@scaletest.pk');
                    $w->whereNull('c.email')->orWhere('c.email', 'not like', '%'.$suffix);
                })
                ->where('t.status', 'completed')
                ->where('t.pra_status', 'failed')
                ->whereBetween(DB::raw($this->billingDayExpr()), [$from->toDateString(), $to->toDateString()])
                ->orderByDesc('t.id')
                ->limit($max)
                ->get(['t.id', 't.company_id', 'c.name as company_name', 't.pra_error_message', 't.created_at']);

            foreach ($praRows as $row) {
                $cid = (int) $row->company_id;
                $praFailedByCompany[$cid] = ($praFailedByCompany[$cid] ?? 0) + 1;
                $msg = $this->redactor->redactString((string) ($row->pra_error_message ?? ''));
                if ($msg !== '') {
                    $errors[] = [
                        'source' => 'pra',
                        'company_id' => $cid,
                        'company_name' => $row->company_name,
                        'ref' => 'txn:'.$row->id,
                        'message' => $msg,
                        'at' => $row->created_at,
                    ];
                }
            }
        }

        if (Schema::hasTable('pos_print_jobs')) {
            $printRows = DB::table('pos_print_jobs as j')
                ->join('companies as c', 'c.id', '=', 'j.company_id')
                ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
                ->where('j.status', 'failed')
                ->where('j.created_at', '>=', $from->copy()->startOfDay())
                ->where('j.created_at', '<=', $to->copy()->endOfDay())
                ->orderByDesc('j.id')
                ->limit($max)
                ->get(['j.id', 'j.company_id', 'c.name as company_name', 'j.error', 'j.created_at']);

            foreach ($printRows as $row) {
                $cid = (int) $row->company_id;
                $printFailedByCompany[$cid] = ($printFailedByCompany[$cid] ?? 0) + 1;
                $msg = $this->redactor->redactString((string) ($row->error ?? ''));
                if ($msg !== '') {
                    $errors[] = [
                        'source' => 'print',
                        'company_id' => $cid,
                        'company_name' => $row->company_name,
                        'ref' => 'job:'.$row->id,
                        'message' => $msg,
                        'at' => $row->created_at,
                    ];
                }
            }
        }

        $agentUpdateErrors = $this->posCompaniesQuery()
            ->whereNotNull('agent_update_error')
            ->where('agent_update_error', '!=', '')
            ->limit(20)
            ->get(['id', 'name', 'agent_update_error', 'agent_update_at']);
        foreach ($agentUpdateErrors as $c) {
            $errors[] = [
                'source' => 'agent_update',
                'company_id' => $c->id,
                'company_name' => $c->name,
                'ref' => 'company:'.$c->id,
                'message' => $this->redactor->redactString((string) $c->agent_update_error),
                'at' => optional($c->agent_update_at)?->toIso8601String(),
            ];
        }

        $app = $this->platform->application();
        $queue = $this->platform->queue();

        return [
            'scope' => 'global',
            'errors' => array_slice($errors, 0, $max),
            'pra_failed_companies' => count($praFailedByCompany),
            'pra_failed_count' => array_sum($praFailedByCompany),
            'print_failed_companies' => count($printFailedByCompany),
            'print_failed_count' => array_sum($printFailedByCompany),
            'agent_update_error_count' => $agentUpdateErrors->count(),
            'application' => [
                'laravel_log' => $app['laravel_log'],
                'log_health_failure' => $app['log_health_failure'],
            ],
            'failed_jobs_count' => $queue['failed_jobs_count'],
            'failed_jobs_last_24h' => $queue['failed_jobs_last_24h'] ?? null,
            'latest_failure_at' => $queue['latest_failure_at'] ?? null,
            'stuck_jobs_count' => $queue['stuck_jobs_count'] ?? null,
            'failed_jobs_availability' => $queue['failed_jobs_availability'],
            'failed_job_samples' => $queue['failed_job_samples'],
        ];
    }

    private function praHealthFleet(Carbon $from, Carbon $to): array
    {
        if (!Schema::hasTable('pos_transactions')) {
            return [
                'scope' => 'global',
                'counts' => [],
                'companies_with_failures' => [],
                'companies_with_pending' => [],
                'duplicate_invoice_numbers' => [],
            ];
        }

        $dateExpr = $this->billingDayExpr();
        $base = DB::table('pos_transactions as t')
            ->join('companies as c', 'c.id', '=', 't.company_id')
            ->whereIn('c.product_type', config('live_ops.product_types', ['pos']))
            ->where(function ($w) {
                $suffix = config('live_ops.exclude_email_suffix', '@scaletest.pk');
                $w->whereNull('c.email')->orWhere('c.email', 'not like', '%'.$suffix);
            })
            ->where('t.status', 'completed')
            ->whereBetween(DB::raw($dateExpr), [$from->toDateString(), $to->toDateString()]);

        $row = (clone $base)->selectRaw("
            SUM(CASE WHEN t.pra_status = 'submitted' THEN 1 ELSE 0 END) as submitted,
            SUM(CASE WHEN t.pra_status = 'failed' THEN 1 ELSE 0 END) as failed,
            SUM(CASE WHEN t.pra_status = 'pending' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN t.pra_status = 'offline' THEN 1 ELSE 0 END) as offline,
            SUM(CASE WHEN t.pra_status = 'local' OR t.pra_status IS NULL THEN 1 ELSE 0 END) as local_or_null,
            COUNT(*) as completed
        ")->first();

        $failCompanies = (clone $base)
            ->where('t.pra_status', 'failed')
            ->select('t.company_id', 'c.name', DB::raw('COUNT(*) as fail_count'))
            ->groupBy('t.company_id', 'c.name')
            ->orderByDesc('fail_count')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'company_id' => (int) $r->company_id,
                'name' => $r->name,
                'fail_count' => (int) $r->fail_count,
            ])->all();

        $pendingCompanies = (clone $base)
            ->whereIn('t.pra_status', ['pending', 'offline'])
            ->select('t.company_id', 'c.name', 't.pra_status', DB::raw('COUNT(*) as open_count'))
            ->groupBy('t.company_id', 'c.name', 't.pra_status')
            ->orderByDesc('open_count')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'company_id' => (int) $r->company_id,
                'name' => $r->name,
                'pra_status' => $r->pra_status,
                'open_count' => (int) $r->open_count,
            ])->all();

        $duplicates = [];
        if (Schema::hasColumn('pos_transactions', 'pra_invoice_number')) {
            $duplicates = (clone $base)
                ->whereNotNull('t.pra_invoice_number')
                ->where('t.pra_invoice_number', '!=', '')
                ->select('t.company_id', 'c.name', 't.pra_invoice_number', DB::raw('COUNT(*) as dup_count'))
                ->groupBy('t.company_id', 'c.name', 't.pra_invoice_number')
                ->havingRaw('COUNT(*) > 1')
                ->orderByDesc('dup_count')
                ->limit(20)
                ->get()
                ->map(fn ($r) => [
                    'company_id' => (int) $r->company_id,
                    'name' => $r->name,
                    'pra_invoice_number' => $r->pra_invoice_number,
                    'dup_count' => (int) $r->dup_count,
                ])->all();
        }

        return [
            'scope' => 'global',
            'counts' => [
                'completed' => (int) ($row->completed ?? 0),
                'submitted' => (int) ($row->submitted ?? 0),
                'failed' => (int) ($row->failed ?? 0),
                'pending' => (int) ($row->pending ?? 0),
                'offline' => (int) ($row->offline ?? 0),
                'local_or_null' => (int) ($row->local_or_null ?? 0),
            ],
            'companies_with_failures' => $failCompanies,
            'companies_with_pending' => $pendingCompanies,
            'duplicate_invoice_numbers' => $duplicates,
            'note' => 'Fleet aggregates only. Duplicate invoice numbers are same-company repeats in the date range — not a fiscal mutation.',
        ];
    }

    private function serverHealth(): array
    {
        $sections = [
            'server_health' => $this->platform->server(),
            'application_health' => $this->platform->application(),
            'database_health' => $this->platform->database(),
            'queue_worker_health' => $this->platform->queue(),
            'scheduler_health' => $this->platform->scheduler(),
            'websocket_agent_health' => ['websocket' => $this->platform->websocket(), 'agents' => []],
            'performance' => $this->platform->performance(),
        ];
        $overall = $this->composeOverallStatus($sections);

        return [
            // Backward-compatible keys used by the existing API and tests.
            'server' => $sections['server_health'],
            'application' => $sections['application_health'],
            'database' => $sections['database_health'],
            'queue' => $sections['queue_worker_health'],
            'scheduler' => $sections['scheduler_health'],
            'websocket' => $sections['websocket_agent_health']['websocket'],
            'performance' => $sections['performance'],
            'overall' => $overall,
            'unknown_observability_gaps' => $overall['unknown'],
            'recommended_owner_actions' => $overall['recommended_owner_actions'],
            'note' => 'Read-only host/process/DB signals. Missing values are UNKNOWN. No services were restarted.',
        ];
    }

    private function companyActivity(Carbon $from, Carbon $to): array
    {
        $limit = (int) config('live_ops.limits.max_companies_in_report', 200);
        $all = $this->posCompaniesQuery()
            ->limit($limit)
            ->get(['id', 'name', 'status', 'company_status', 'agent_enabled']);

        $active = $all->filter(function ($c) {
            $statusOk = ($c->status ?? 'approved') === 'approved' || $c->status === null;
            $cs = $c->company_status ?? 'active';

            return $statusOk && ($cs === 'active' || $cs === null);
        });

        $billing = $this->billingSummary($from, $to, null);
        $problematic = $this->problematicCompanies($from, $to);
        $agents = $this->agentFleetHealth();

        return [
            'in_scope_count' => $all->count(),
            'active_enabled_count' => $active->count(),
            'agent_enabled_count' => $all->where('agent_enabled', true)->count(),
            'companies_with_billing' => $billing['totals']['company_count'] ?? 0,
            'zero_billing_count' => $problematic['zero_billing_count'],
            'zero_billing' => $problematic['zero_billing'] ?? [],
            'problematic' => [
                'offline_agents' => $problematic['offline_agents'] ?? [],
                'pra_failures' => $problematic['pra_failures'] ?? [],
                'print_failures' => $problematic['print_failures'] ?? [],
            ],
            'agents' => $agents,
        ];
    }

    private function dailyOps(Carbon $from, Carbon $to): array
    {
        $server = $this->platform->server();
        $application = $this->platform->application();
        $database = $this->platform->database();
        $queue = $this->platform->queue();
        $scheduler = $this->platform->scheduler();
        $websocket = $this->platform->websocket();
        $performance = $this->platform->performance();
        $security = $this->platform->security($from, $to);
        $billing = $this->billingByCompany($from, $to);
        $activity = $this->companyActivity($from, $to);
        $pra = $this->praHealthFleet($from, $to);
        $errors = $this->errorSummaryFleet($from, $to);
        $agents = $activity['agents'];

        $sections = [
            'server_health' => $server,
            'application_health' => $application,
            'database_health' => $database,
            'queue_worker_health' => $queue,
            'scheduler_health' => $scheduler,
            'websocket_agent_health' => [
                'websocket' => $websocket,
                'agents' => $agents,
            ],
            'company_activity' => [
                'in_scope_count' => $activity['in_scope_count'],
                'active_enabled_count' => $activity['active_enabled_count'],
                'agent_enabled_count' => $activity['agent_enabled_count'],
                'companies_with_billing' => $activity['companies_with_billing'],
                'zero_billing_count' => $activity['zero_billing_count'],
            ],
            'billing_by_company' => $billing,
            'zero_billing_companies' => $activity['zero_billing'],
            'problematic_companies' => $activity['problematic'],
            'pra_transaction_health' => $pra,
            'errors' => $errors,
            'performance' => $performance,
            'security_auth' => $security,
        ];

        $overall = $this->composeOverallStatus($sections);
        $cards = $this->ownerCompanyCards($from, $to, $billing, $activity, $pra);
        $total = $this->posCompaniesQuery()->count();
        $review = count(array_filter($cards, fn ($card) => $card['severity'] === 'attention'));
        $sections['slow_history'] = app(DailySlowRequests::class)->read($from, $to, storage_path('logs'));
        $sections['fleet_scope'] = ['eligible' => $total, 'shown' => count($cards), 'review' => $review];
        if ($total > count($cards)) {
            $overall['unknown'][] = 'Company limit reached. Lists can cover different subsets. Use company search for omitted shops.';
        }
        if ($review) {
            $overall['reasons']['attention'][] = "$review listed companies need review.";
            $overall['recommended_owner_actions'][] = 'Open the flagged company cards and compare dated evidence before taking action.';
            if ($overall['status'] === 'GREEN') {
                $overall['status'] = 'ATTENTION';
                $overall['summary'] = 'Review flagged company records.';
            }
        }
        $operationalOverall = $overall;
        // Fleet Daily Ops must expose the unmeasured SaaS families too; POS
        // cards alone are not a platform-wide coverage assessment.
        $coverage = app(\App\Services\Reporting\DiagnosticCoverage::class)->assessment(null, null, array_merge([], ...array_column($cards, 'sales_evidence')));
        if ($overall['status'] === 'GREEN') {
            $overall['status'] = 'PARTIAL';
        }
        $overall['unknown'][] = $coverage['reason'];

        return $sections + [
            'overall' => $overall,
            'operational_overall' => $operationalOverall,
            'coverage' => $coverage,
            'owner_company_cards' => $cards,
            'unknown_observability_gaps' => $overall['unknown'],
            'recommended_owner_actions' => $overall['recommended_owner_actions'],
            'remediation_note' => 'Diagnosis is read-only. Ordinary low-risk operational fixes may proceed from the owner-command path; high-risk changes stay blocked.',
        ];
    }

    /**
     * Owner-readable per-shop cards for DAILY_OPS (names, billing, print, agent, PRA).
     *
     * @param  array<string, mixed>  $billing
     * @param  array<string, mixed>  $activity
     * @param  array<string, mixed>  $pra
     * @return list<array<string, mixed>>
     */
    private function ownerCompanyCards(Carbon $from, Carbon $to, array $billing, array $activity, array $pra): array
    {
        $hasPrint = Schema::hasTable('pos_print_jobs');
        $printStats = $this->fleetPrintStats($from, $to);
        $agents = [];
        foreach ($activity['agents']['agents'] ?? [] as $row) {
            $agents[(int) $row['company_id']] = $row;
        }
        $praFail = [];
        foreach ($pra['companies_with_failures'] ?? [] as $row) {
            $praFail[(int) $row['company_id']] = (int) ($row['fail_count'] ?? 0);
        }
        $companies = $this->posCompaniesQuery()
            ->limit((int) config('live_ops.limits.max_companies_in_report', 200))
            ->orderBy('id')
            ->get(['id', 'name', 'agent_enabled', 'agent_last_seen', 'status', 'company_status',
                'agent_version', 'agent_update_target', 'agent_update_stage', 'agent_update_error', 'agent_update_at', 'pra_reporting_enabled']);

        if ($this->posCompaniesQuery()->count() > $companies->count()) {
            $billing = $this->billingSummary($from, $to, null, $companies->pluck('id')->all());
        }
        $byBilling = [];
        foreach ($billing['companies'] ?? [] as $row) {
            $byBilling[(int) $row['company_id']] = $row;
        }

        $evidence = app(SalesEvidence::class)->read($companies->pluck('id')->all(), $from, $to);
        $cards = [];
        foreach ($companies as $c) {
            $id = (int) $c->id;
            $b = $byBilling[$id] ?? [];
            $a = $agents[$id] ?? [];
            $print = $printStats[$id] ?? ['total' => 0, 'failed' => 0, 'stuck' => 0];
            $praFailed = $praFail[$id] ?? (int) ($b['pra_failed'] ?? 0);
            $online = array_key_exists('online', $a) ? (bool) $a['online'] : $c->agentOnline();
            $issues = [];
            if ((int) $print['failed'] > 0) {
                $issues[] = ((int) $print['failed']).' failed print job(s)';
            }
            if ((int) $print['stuck'] > 0) {
                $issues[] = ((int) $print['stuck']).' stuck print job(s)';
            }
            if ($praFailed > 0) {
                $issues[] = $praFailed.' PRA error(s)';
            }
            if ($c->agent_enabled && !$online) {
                $issues[] = 'Desktop Agent offline';
            }
            if (filled($c->agent_update_error) || in_array(strtolower((string) $c->agent_update_stage), ['failed', 'error'], true)) {
                $issues[] = 'Agent update error recorded. Check latest version and time';
            }
            foreach ($evidence[$id] as $day) {
                if (round((float) ($day['closing']['cash_variance'] ?? 0), 2) != 0) {
                    $issues[] = $day['day'].' — saved cash variance';
                }
                if (!in_array($day['status'], ['Figures agree', 'No saved close', 'Source unavailable'], true)) {
                    $issues[] = $day['day'].' — '.$day['status'];
                }
            }
            $printerLine = !$hasPrint ? 'UNKNOWN' : ($print['total'] ? 'No failed or stuck jobs' : 'No jobs recorded');
            if ((int) $print['failed'] > 0 || (int) $print['stuck'] > 0) {
                $printerLine = 'FAIL';
            }
            $cards[] = [
                'company_id' => $id,
                'name' => $c->name,
                'sales_evidence' => $evidence[$id],
                'billing_amount' => round((float) ($b['net_total'] ?? $b['gross_total'] ?? 0), 2),
                'bill_count' => (int) ($b['invoice_count'] ?? 0),
                'successful_bills' => (int) ($b['pra_submitted'] ?? 0),
                'failed_abnormal' => $praFailed,
                'print_jobs' => (int) $print['total'],
                'failed_print_jobs' => (int) $print['failed'],
                'stuck_print_jobs' => (int) $print['stuck'],
                'agent' => $online ? 'ONLINE' : ($c->agent_enabled ? 'OFFLINE' : 'DISABLED'),
                'printer' => $printerLine,
                'agent_version' => $c->agent_version,
                'target' => $c->agent_update_target,
                'stage' => $c->agent_update_stage,
                'update_at' => (string) $c->agent_update_at,
                'last_seen' => (string) $c->agent_last_seen,
                'pra_enabled_now' => (bool) $c->pra_reporting_enabled,
                'pra' => match (true) {
                    $praFailed > 0 => 'FAIL',
                    !empty($b['pra_open']) => 'Open entries',
                    !empty($b['pra_submitted']) => 'Submissions recorded',
                    default => 'No submission in returned billing',
                },
                'issues' => $issues,
                'issues_line' => $issues ? implode('; ', $issues) : 'None',
                'severity' => $issues ? 'attention' : 'none',
                'root_cause' => $issues ? null : null,
                'actions_taken' => [],
                'unresolved' => $issues,
            ];
        }

        usort($cards, fn ($x, $y) => (count($y['issues']) <=> count($x['issues'])) ?: ($y['billing_amount'] <=> $x['billing_amount']) ?: strcmp((string) $x['name'], (string) $y['name']));

        return $cards;
    }

    /**
     * @return array<int, array{total:int,failed:int,stuck:int}>
     */
    private function fleetPrintStats(Carbon $from, Carbon $to): array
    {
        if (!Schema::hasTable('pos_print_jobs')) {
            return [];
        }
        $minutes = (int) config('live_ops.autonomous.stuck_print_minutes', 5);
        $stuckCut = now()->subMinutes($minutes);
        $rows = DB::table('pos_print_jobs')
            ->where('created_at', '>=', $from->copy()->startOfDay())
            ->where('created_at', '<=', $to->copy()->endOfDay())
            ->select(
                'company_id',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed"),
                DB::raw("SUM(CASE WHEN status IN ('pending','printing','claimed','queued') AND updated_at < '".$stuckCut->toDateTimeString()."' THEN 1 ELSE 0 END) as stuck")
            )
            ->groupBy('company_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->company_id] = [
                'total' => (int) $row->total,
                'failed' => (int) $row->failed,
                'stuck' => (int) $row->stuck,
            ];
        }

        return $out;
    }

    /**
     * Facts vs inference: CRITICAL/ATTENTION only from measured evidence.
     * UNKNOWN gaps never invent a failure.
     *
     * @param  array<string, mixed>  $sections
     * @return array{status: string, summary: string, reasons: array, unknown: list<string>, recommended_owner_actions: list<string>}
     */
    private function composeOverallStatus(array $sections): array
    {
        $critical = [];
        $attention = [];
        $unknown = [];
        $actions = [];

        $db = $sections['database_health'] ?? [];
        if (($db['connection_ok'] ?? null) === false) {
            $critical[] = 'Database ping failed.';
            $actions[] = 'Check MariaDB on the production host (owner SSH / system panel). Do not use Live Ops Remediate for this.';
        }
        if (($db['threads_availability'] ?? '') === 'unknown') {
            $unknown[] = 'MariaDB thread/max_connection gauges (information_schema not available on this engine).';
        } elseif (is_numeric($db['threads_pct'] ?? null) && (float) $db['threads_pct'] >= 80) {
            $attention[] = 'MariaDB threads_connected is high (≥80% of max_connections).';
        }

        $disk = $sections['server_health']['disk'] ?? [];
        if (($disk['availability'] ?? '') === 'measured' && is_numeric($disk['used_pct'] ?? null)) {
            if ((float) $disk['used_pct'] >= 95) {
                $critical[] = 'Disk used ≥95%.';
                $actions[] = 'Free disk on the production host; Live Ops will not delete files.';
            } elseif ((float) $disk['used_pct'] >= 85) {
                $attention[] = 'Disk used ≥85%.';
            }
        } else {
            $unknown[] = 'Disk usage.';
        }

        $cpu = $sections['server_health']['cpu'] ?? [];
        if (($cpu['availability'] ?? '') !== 'measured') {
            $unknown[] = 'CPU load average.';
        } elseif (isset($cpu['load']['1m'], $cpu['nproc']) && is_numeric($cpu['nproc']) && (int) $cpu['nproc'] > 0) {
            if ((float) $cpu['load']['1m'] >= ((int) $cpu['nproc'] * 4)) {
                $attention[] = '1-minute load is ≥4× nproc (measured; not proof of an outage).';
            }
        }

        $mem = $sections['server_health']['memory'] ?? [];
        if (($mem['availability'] ?? '') !== 'measured') {
            $unknown[] = 'RAM / MemAvailable.';
        } elseif (is_numeric($mem['used_pct'] ?? null) && (float) $mem['used_pct'] >= 90) {
            $attention[] = 'Memory used ≥90%.';
        }

        $procs = $sections['server_health']['processes'] ?? [];
        foreach (['php_fpm' => 'PHP-FPM', 'apache' => 'Apache/httpd', 'mariadb' => 'MariaDB/mysqld'] as $key => $label) {
            $row = $procs[$key] ?? [];
            if (($row['availability'] ?? '') !== 'measured') {
                $unknown[] = $label.' process scan.';
            }
        }
        foreach ($sections['server_health']['systemd'] ?? [] as $unitState) {
            if (($unitState['availability'] ?? '') !== 'measured') {
                $unknown[] = 'Service-manager status could not be read from this app host.';
                break;
            }
        }

        $queue = $sections['queue_worker_health'] ?? [];
        if (($queue['heartbeat_availability'] ?? 'unknown') === 'unknown') {
            $unknown[] = 'Queue worker heartbeat (SystemSetting queue_last_heartbeat).';
        } elseif (($queue['heartbeat_stale'] ?? false) === true) {
            $attention[] = 'Queue worker heartbeat is stale.';
            $actions[] = 'Confirm taxnest-queue / queue:work is running. Do not restart from this diagnostic.';
        }
        if (($queue['failed_jobs_availability'] ?? '') === 'measured' && (int) ($queue['failed_jobs_count'] ?? 0) > 0) {
            $recent = $queue['failed_jobs_last_24h'] ?? null;
            $attention[] = sprintf(
                'Retained failures: %d. Last 24 hours: %s. Latest failure: %s.',
                $queue['failed_jobs_count'], $recent ?? 'unknown', $queue['latest_failure_at'] ?? 'unknown'
            );
            $actions[] = 'Review the affected queue and timestamps before retrying individual jobs. Check for completed exports or deliveries first.';
        } elseif (($queue['failed_jobs_availability'] ?? '') !== 'measured') {
            $unknown[] = 'failed_jobs table.';
        }

        if (($queue['stuck_jobs_count'] ?? 0) > 0) {
            $attention[] = (int) $queue['stuck_jobs_count'].' queue records are older than ten minutes. Check scheduled delays and worker activity.';
        }

        $sched = $sections['scheduler_health'] ?? [];
        if (($sched['heartbeat_availability'] ?? 'unknown') === 'unknown') {
            $unknown[] = 'Scheduler heartbeat (SystemSetting scheduler_last_heartbeat).';
        } elseif (($sched['heartbeat_stale'] ?? false) === true) {
            $attention[] = 'Scheduler heartbeat is stale.';
            $actions[] = 'Confirm crontab php artisan schedule:run.';
        }

        $ws = $sections['websocket_agent_health']['websocket'] ?? [];
        if (($ws['availability'] ?? '') !== 'measured') {
            $unknown[] = 'WebSocket gateway /health ('.$this->unknownReason($ws).').';
        } elseif (($ws['ok'] ?? null) === false || (isset($ws['http_status']) && (int) $ws['http_status'] >= 500)) {
            $attention[] = 'WebSocket gateway /health did not report ok.';
        }

        $perf = $sections['performance'] ?? [];
        if (($perf['availability'] ?? '') !== 'measured') {
            $unknown[] = 'Public HTTP timing probes (/up, /pos/login).';
        } else {
            foreach ($perf['probes'] ?? [] as $name => $probe) {
                if (!($probe['reached'] ?? false)) {
                    $unknown[] = "HTTP probe {$name} did not complete.";
                    continue;
                }
                $status = (int) ($probe['status'] ?? 0);
                if ($name === 'public_up' && $status >= 500) {
                    $critical[] = '/up returned HTTP '.$status.'.';
                } elseif ($status >= 500) {
                    $attention[] = "{$name} returned HTTP {$status}.";
                }
                if (is_numeric($probe['ms'] ?? null) && (int) $probe['ms'] >= 3000) {
                    $attention[] = "{$name} TTFB/total ≥3000ms (measured ".$probe['ms'].'ms).';
                }
            }
        }

        $pra = $sections['pra_transaction_health'] ?? [];
        $praFailed = (int) ($pra['counts']['failed'] ?? 0);
        if ($praFailed > 0) {
            $attention[] = "PRA failed invoices in range: {$praFailed}.";
        }
        if (!empty($pra['duplicate_invoice_numbers'])) {
            $attention[] = 'Duplicate PRA invoice numbers detected (same company, date range). Inference: possible retry/race — not proof of fiscal corruption.';
        }

        $agents = $sections['websocket_agent_health']['agents']['counts'] ?? [];
        $longOffline = (int) ($agents['long_offline'] ?? 0);
        if ($longOffline > 0) {
            $attention[] = "Long-offline agents: {$longOffline}.";
        }

        $appLog = $sections['application_health']['laravel_log'] ?? [];
        if (($appLog['availability'] ?? '') !== 'measured') {
            $unknown[] = 'laravel.log tail scan.';
        } elseif ((int) ($appLog['critical_count'] ?? 0) > 0) {
            $attention[] = 'laravel.log tail contains CRITICAL/ALERT/EMERGENCY lines.';
        } elseif ((int) ($appLog['error_count'] ?? 0) > 0) {
            $attention[] = 'laravel.log tail contains ERROR lines.';
        }
        if (!empty($sections['application_health']['log_health_failure'])) {
            $attention[] = 'LogHealth daily probe is in a failure state.';
        }

        $sec = $sections['security_auth'] ?? [];
        if (!empty($sec['demo_login_exposed_in_production'])) {
            $critical[] = 'DEMO_LOGIN_ENABLED is on while APP_ENV is production — demo-login must stay fail-closed.';
            $actions[] = 'Set DEMO_LOGIN_ENABLED=false on production (config only; this diagnostic did not change it).';
        }
        if (($sec['debug'] ?? false) === true && in_array((string) ($sec['app_env'] ?? ''), ['production', 'prod'], true)) {
            $attention[] = 'APP_DEBUG is true in a production-like environment.';
        }
        if (($sec['failed_login_availability'] ?? '') !== 'measured') {
            $unknown[] = 'security_logs failed_login counts.';
        } elseif ((int) ($sec['failed_login_count'] ?? 0) >= 20) {
            $attention[] = 'failed_login count in range is ≥20 (counts only; IPs omitted).';
        }

        $unknown = array_values(array_unique($unknown));
        $status = 'GREEN';
        if ($critical) {
            $status = 'CRITICAL';
        } elseif ($attention) {
            $status = 'ATTENTION';
        }

        $summary = match ($status) {
            'CRITICAL' => 'Measured critical signals: '.implode(' ', $critical),
            'ATTENTION' => 'Measured attention signals: '.implode(' ', $attention),
            default => 'No measured critical/attention signals. UNKNOWN gaps are listed separately and are not failures.',
        };

        if (!$actions) {
            $actions[] = 'No automatic remediation. Re-run DAILY_OPS after any owner change. Company-level drills use COMPANY_DIAGNOSTIC.';
        }

        return [
            'status' => $status,
            'summary' => $summary,
            'reasons' => [
                'critical' => $critical,
                'attention' => $attention,
            ],
            'unknown' => $unknown,
            'recommended_owner_actions' => $actions,
            'legend' => 'GREEN/ATTENTION/CRITICAL use measured facts only. UNKNOWN means the signal could not be collected safely.',
        ];
    }

    private function unknownReason(array $row): string
    {
        return (string) ($row['reason'] ?? 'not measured');
    }

    private function inferRootCause(array $company, array $pra, array $agent, array $printer, array $errors): string
    {
        $online = $company['company']['agent_online'] ?? false;
        $failedPra = (int) ($pra['counts']['failed'] ?? 0);
        $pendingPra = (int) ($pra['counts']['pending'] ?? 0) + (int) ($pra['counts']['offline'] ?? 0);
        $printFailed = (int) ($printer['failed_job_count'] ?? 0);
        $hasPrinter = !empty($printer['assigned_receipt_printer']) || !empty($printer['discovered_printers']);

        if (!$online && ($pendingPra > 0 || $printFailed > 0 || ($company['company']['silent_print_enabled'] ?? false))) {
            return 'agent_offline';
        }
        if ($printFailed > 0 && $online) {
            return 'printer_or_print_pipeline';
        }
        if ($failedPra > 0 && $online) {
            return 'pra_submission_errors';
        }
        if ($pendingPra > 0 && $online) {
            return 'pra_backlog_pending_agent_sync';
        }
        if (($company['company']['silent_print_enabled'] ?? false) && !$hasPrinter) {
            return 'printer_not_configured';
        }
        if (!empty($errors['errors'])) {
            return 'mixed_operational_errors';
        }

        return 'no_obvious_fault_from_available_signals';
    }

    private function recommendFix(string $cause): array
    {
        return match ($cause) {
            'agent_offline' => [
                'risk' => 'medium',
                'suggested_actions' => ['ENQUEUE_AGENT_COMMAND:SAFE_AGENT_RESTART', 'ENQUEUE_AGENT_COMMAND:RESYNC', 'FORCE_AGENT_UPDATE_ADVERTISE'],
                'manual_if_needed' => 'Confirm PC power, Windows service, and network to taxnest.pk on-site if agent stays offline.',
            ],
            'printer_or_print_pipeline' => [
                'risk' => 'medium',
                'suggested_actions' => ['ENQUEUE_AGENT_COMMAND:PRINTER_REFRESH', 'REBIND_ASSIGNED_PRINTER', 'ENQUEUE_TEST_PRINT'],
                'manual_if_needed' => 'Driver/USB/network printer problems require on-site Windows admin.',
            ],
            'pra_submission_errors' => [
                'risk' => 'low',
                'suggested_actions' => ['RETRY_ONE_PRA_INVOICE'],
                'manual_if_needed' => 'Inspect PRA error text; credential/POS-ID issues are high-risk and not auto-remediable here.',
            ],
            'pra_backlog_pending_agent_sync' => [
                'risk' => 'medium',
                'suggested_actions' => ['ENQUEUE_AGENT_COMMAND:RESYNC', 'ENQUEUE_AGENT_COMMAND:STATUS_REFRESH'],
                'manual_if_needed' => null,
            ],
            'printer_not_configured' => [
                'risk' => 'medium',
                'suggested_actions' => ['ENQUEUE_AGENT_COMMAND:PRINTER_REFRESH', 'REBIND_ASSIGNED_PRINTER'],
                'manual_if_needed' => null,
            ],
            default => [
                'risk' => 'none',
                'suggested_actions' => [],
                'manual_if_needed' => 'Review COMPANY_DIAGNOSTIC details; escalate only with explicit owner instruction.',
            ],
        };
    }

    private function countResults(array $payload): int
    {
        if (isset($payload['companies']) && is_array($payload['companies'])) {
            return count($payload['companies']);
        }
        if (isset($payload['agents']) && is_array($payload['agents'])) {
            return count($payload['agents']);
        }
        if (isset($payload['errors']['errors']) && is_array($payload['errors']['errors'])) {
            return count($payload['errors']['errors']);
        }
        if (isset($payload['errors']) && is_array($payload['errors']) && array_is_list($payload['errors'])) {
            return count($payload['errors']);
        }
        if (isset($payload['company_activity']['in_scope_count'])) {
            return (int) $payload['company_activity']['in_scope_count'];
        }
        if (isset($payload['company'])) {
            return 1;
        }

        return 1;
    }

    private function humanSummary(string $operation, array $payload): string
    {
        return match ($operation) {
            'COMPANY_DIAGNOSTIC' => sprintf(
                'Company %s (%s): agent %s; likely cause: %s.',
                $payload['company']['name'] ?? '?',
                $payload['company']['id'] ?? '?',
                !empty($payload['agent']['online']) ? 'online' : 'offline',
                $payload['likely_root_cause'] ?? 'unknown'
            ),
            'AGENT_HEALTH' => isset($payload['counts'])
                ? sprintf('Agent Health: %d enabled; %d online; %d long offline. Detail rows: %d of %d. Physical outage cause UNKNOWN from heartbeat alone.',
                    $payload['counts']['enabled'], $payload['counts']['online'], $payload['counts']['long_offline'],
                    count($payload['agents'] ?? []), $payload['coverage']['total'] ?? $payload['counts']['enabled'])
                : sprintf('Agent Health: last heartbeat %s; version %s. Physical outage cause UNKNOWN from heartbeat alone.',
                    $payload['company']['agent_last_seen'] ?? 'not recorded', $payload['company']['agent_version'] ?? 'not reported'),
            'BILLING_SUMMARY', 'BILLING_BY_COMPANY' => sprintf(
                'Billing: whole scope %d companies, %d invoices, gross %.2f. Detail rows: %d of %d%s.',
                $payload['totals']['company_count'] ?? 0,
                $payload['totals']['invoice_count'] ?? 0,
                $payload['totals']['gross_total'] ?? 0,
                $payload['coverage']['returned'] ?? count($payload['companies'] ?? []),
                $payload['coverage']['total'] ?? count($payload['companies'] ?? []),
                !empty($payload['coverage']['truncated']) ? ' (truncated)' : ''
            ),
            'PROBLEMATIC_COMPANIES' => sprintf(
                'Problematic: %d offline agents, %d PRA-fail companies, %d zero-billing.',
                count($payload['offline_agents'] ?? []),
                count($payload['pra_failures'] ?? []),
                count($payload['zero_billing'] ?? [])
            ),
            'ERROR_SUMMARY' => sprintf(
                'Errors: %d lines, PRA-fail %d, print-fail %d.',
                count($payload['errors'] ?? []),
                (int) ($payload['pra_failed_count'] ?? 0),
                (int) ($payload['print_failed_count'] ?? 0)
            ),
            'PRA_HEALTH' => sprintf(
                'PRA: submitted %d, failed %d, pending %d.',
                (int) ($payload['counts']['submitted'] ?? 0),
                (int) ($payload['counts']['failed'] ?? 0),
                (int) ($payload['counts']['pending'] ?? 0)
            ),
            'SERVER_HEALTH' => sprintf(
                'SERVER_HEALTH %s — %s',
                $payload['overall']['status'] ?? 'UNKNOWN',
                $payload['overall']['summary'] ?? 'No measured result was returned.'
            ),
            'DAILY_OPS' => sprintf(
                'DAILY_OPS %s — %s',
                $payload['overall']['status'] ?? 'UNKNOWN',
                $payload['overall']['summary'] ?? 'completed.'
            ),
            default => $operation.' completed.',
        };
    }
}
