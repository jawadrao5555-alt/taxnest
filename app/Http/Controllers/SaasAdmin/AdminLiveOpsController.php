<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LiveOpsAgentCommand;
use App\Models\LiveOpsAuditEvent;
use App\Models\LiveOpsDiagnosticReport;
use App\Models\LiveOpsRemediationRequest;
use App\Models\PosAgentDevice;
use App\Services\CompanyProductId;
use App\Services\FbrPosReconciliationService;
use App\Services\LiveOps\ConnectInboxDiagnostics;
use App\Services\LiveOps\LiveOpsDiagnosticsService;
use App\Services\LiveOps\LiveOpsOwnerReportFormatter;
use App\Services\LiveOps\LiveOpsProductDiagnostics;
use App\Services\LiveOps\LiveOpsRemediationService;
use App\Services\Reporting\ErpAdminFinancialSummary;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Support\NestErps;
use App\Support\ProductCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super-admin Live Ops console — NestPOS PRA diagnostics + owner-approved remediation.
 *
 * Authorization mirrors AdminLiveActivityController / Support Inbox:
 * SaaS AdminUser with isSuperAdmin() only. This is NOT the POS panel.
 *
 * POS company_admin / pos_manager / cashier / viewer / archive_viewer / local_viewer
 * authenticate on the users table (pos/web guards) and cannot reach /admin/* Live Ops.
 * There is no users↔companies multi-company staff pivot; one user → one company_id.
 * Cross-company SaaS visibility is super_admin-only (same as Live Activity).
 */
class AdminLiveOpsController extends Controller
{
    private function gate(): void
    {
        AdminUser::requireSuperAdministrator();
    }

    public function index(Request $request)
    {
        $this->gate();

        [$recentReports, $reportsOmitted] = $this->latestRows(
            LiveOpsDiagnosticReport::class, 'live_ops_diagnostic_reports', 20
        );
        [$recentRemediations, $remediationsOmitted] = $this->latestRows(
            LiveOpsRemediationRequest::class, 'live_ops_remediation_requests', 20
        );
        [$recentCommands, $commandsOmitted] = $this->latestRows(
            LiveOpsAgentCommand::class, 'live_ops_agent_commands', 20
        );
        [$recentAudit, $auditOmitted] = $this->latestRows(
            LiveOpsAuditEvent::class, 'live_ops_audit_events', 30
        );

        // Discover companies across products without changing diagnostic or remediation scope.
        $product = ProductCatalog::normalize($request->validate([
            'product' => ['nullable', ProductCatalog::validationRule()],
        ])['product'] ?? null);
        $search = trim((string) $request->query('search', $request->query('q', '')));
        $status = trim((string) $request->query('status', ''));
        $dates = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $companies = collect();
        if ($search !== '' || $status !== '' || $product !== null) {
            $companies = Company::query()
                ->when($product !== null, fn ($q) => $q->whereIn('product_type',
                    NestErps::storedTypesFor($product)))
                ->when($status !== '', fn ($q) => $q->where('status', $status))
                ->when($search !== '', function ($q) use ($search) {
                    $q->where(function ($w) use ($search) {
                        $w->where('name', 'like', '%'.$search.'%')
                            ->orWhere('owner_name', 'like', '%'.$search.'%')
                            ->orWhere('ntn', 'like', '%'.$search.'%')
                            ->orWhere(fn ($companies) => CompanyProductId::matching($companies, $search));
                        if (Schema::hasColumn('companies', 'account_code')) {
                            $w->orWhere('account_code', 'like', '%'.$search.'%');
                        }
                    });
                })
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(25, array_values(array_filter([
                    'id', 'name', 'status', 'product_type',
                    Schema::hasColumn('companies', 'account_code') ? 'account_code' : null,
                    CompanyProductId::available((new Company)->getConnection()) ? 'product_company_id' : null,
                    Schema::hasColumn('companies', 'ntn') ? 'ntn' : null,
                ])))->appends($dates + compact('search', 'status', 'product'));
        }

        return view('saas-admin.live-ops.index', [
            'dates' => $dates,
            'search' => $search,
            'status' => $status,
            'product' => $product,
            'q' => $search, // backward-compatible alias for older links
            'companies' => $companies,
            'recentReports' => $recentReports,
            'recentRemediations' => $recentRemediations,
            'recentCommands' => $recentCommands,
            'recentAudit' => $recentAudit,
            'historyCoverage' => [
                'reports' => ['shown' => $recentReports->count(), 'limit' => 20, 'omitted' => $reportsOmitted],
                'remediations' => ['shown' => $recentRemediations->count(), 'limit' => 20, 'omitted' => $remediationsOmitted],
                'commands' => ['shown' => $recentCommands->count(), 'limit' => 20, 'omitted' => $commandsOmitted],
                'audit' => ['shown' => $recentAudit->count(), 'limit' => 30, 'omitted' => $auditOmitted],
            ],
            'operations' => config('live_ops.diagnostic_operations', []),
            'actions' => array_merge(
                config('live_ops.remediation_actions.low', []),
                config('live_ops.remediation_actions.medium', []),
            ),
            'approvalPhrase' => LiveOpsRemediationService::APPROVAL_PHRASE,
        ]);
    }

    /**
     * Read one row beyond the display limit so the dashboard can disclose a
     * truncated retained history without running an unbounded count query.
     */
    private function latestRows(string $model, string $table, int $limit): array
    {
        if (! Schema::hasTable($table)) {
            // Null means the source is unavailable and coverage is unknown.
            return [collect(), null];
        }

        $rows = $model::query()->orderByDesc('id')->limit($limit + 1)->get();

        return [
            $rows->take($limit)->values(),
            $rows->count() > $limit,
        ];
    }

    public function retainedReport(Request $request, int $id, \App\Services\LiveOps\LiveOpsRedactor $redactor)
    {
        $this->gate();
        if (!Schema::hasTable('live_ops_diagnostic_reports')) return response('Report unavailable', 404);
        // Never hydrate an unbounded legacy payload. Read metadata and payload in one snapshot.
        $row = LiveOpsDiagnosticReport::query()
            ->select(['id','report_id','operation','company_id','date_from','date_to','created_at','result_count','artifact_digest'])
            ->selectRaw('CASE WHEN LENGTH(payload) <= 1048576 THEN payload END AS payload')
            ->selectRaw('LENGTH(payload) AS payload_bytes')
            ->find($id);
        if (!$row) return response('Report unavailable', 404);
        abort_if($row->payload_bytes > 1048576, 413, 'Retained diagnostic exceeds the 1 MiB viewer limit.');

        $original = $row->payload;
        $digest = $row->artifact_digest;
        $validDigest = is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest);
        $state = !$validDigest || !is_array($original) ? 'unverifiable'
            : (hash_equals($digest, $redactor->artifactDigest($original)) ? 'matches' : 'mismatch');
        $safe = is_array($original) ? $redactor->redact($original) : null;
        $report = [
            'report_id' => $redactor->redactString($row->report_id),
            'operation' => $redactor->redactString($row->operation),
            'recorded_at' => $row->created_at?->toIso8601String(),
            'scope' => ['company_id'=>$row->company_id,'date_from'=>$row->date_from?->toDateString(),
                'date_to'=>$row->date_to?->toDateString(),'product_types'=>null,'invoice_reference'=>null],
            'result_count' => $row->result_count,
            'coverage' => $safe['coverage'] ?? $safe['job_coverage'] ?? null,
            'stored_artifact_sha256' => $validDigest ? $digest : null,
            'stored_payload_comparison' => $state,
            'export_payload_sha256' => $safe === null ? null : $redactor->artifactDigest($safe),
            'data' => $safe,
        ];
        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        abort_if(strlen($json)>1048576, 413, 'Redacted diagnostic exceeds the 1 MiB export limit.');
        $headers = ['Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];
        if ($request->boolean('download')) {
            return response($json, 200, $headers + [
                'Content-Type'=>'application/json; charset=UTF-8',
                'Content-Disposition'=>'attachment; filename="diagnostic-'.$id.'.json"',
                'X-Export-SHA256'=>hash('sha256', $json),
            ]);
        }
        return response()->view('saas-admin.live-ops.retained', compact('report','id'), 200, $headers);
    }

    public function diagnose(
        Request $request,
        LiveOpsDiagnosticsService $diagnostics,
        LiveOpsOwnerReportFormatter $formatter,
    ) {
        $this->gate();
        $validated = $request->validate([
            'operation' => 'required|string|max:64',
            'company_id' => 'nullable|integer|min:1',
            'company_name' => 'nullable|string|max:255',
            'invoice_reference' => ['nullable', 'string', 'max:80', 'regex:/\\A[A-Za-z0-9][A-Za-z0-9._\\/-]{0,79}\\z/'],
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'detail_page' => 'nullable|integer|min:1',
        ]);

        try {
            $report = $diagnostics->run($validated['operation'], [
                'detail_page' => $validated['detail_page'] ?? 1,
                'company_id' => $validated['company_id'] ?? null,
                'company_name' => $validated['company_name'] ?? null,
                'invoice_reference' => $validated['invoice_reference'] ?? null,
                'date_from' => $validated['date_from'] ?? null,
                'date_to' => $validated['date_to'] ?? null,
                'requester' => auth('admin')->user()->email ?? 'admin',
                'admin_id' => auth('admin')->id(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $agentHealthReport = $report['operation'] === 'AGENT_HEALTH' && $report['scope']['company_id'] !== null
            ? $formatter->format($report)
            : null;

        return view('saas-admin.live-ops.report', [
            'report' => $report,
            'dailyEvidence' => $report['operation'] === 'DAILY_OPS' ? app(\App\Services\LiveOps\AdminDailyEvidence::class)->read($report['scope']) : null,
            'productCounts' => $report['operation'] === 'DAILY_OPS'
                ? Company::query()->selectRaw('product_type, COUNT(*) as n')->groupBy('product_type')->get()
                    ->groupBy(fn ($row) => ProductCatalog::normalize($row->product_type) ?? 'unknown')
                    ->map(fn ($rows) => $rows->sum('n'))->all()
                : null,
            'agentHealthReport' => $agentHealthReport,
        ]);
    }

    public function showCompany(int $id, LiveOpsDiagnosticsService $diagnostics)
    {
        $this->gate();
        try {
            $report = $diagnostics->run('COMPANY_DIAGNOSTIC', [
                'company_id' => $id,
                'requester' => auth('admin')->user()->email ?? 'admin',
                'admin_id' => auth('admin')->id(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return view('saas-admin.live-ops.report', ['report' => $report]);
    }

    public function productCompany(Request $request, int $id, LiveOpsProductDiagnostics $diagnostics)
    {
        $this->gate();
        $scope = $request->validate([
            'product' => ['required', ProductCatalog::validationRule()],
            'vertical' => ['nullable', 'string', Rule::in(NestErps::verticalKeys())],
            'branch_id' => ['nullable', 'integer', 'min:1',
                Rule::exists('branches', 'id')->where('company_id', $id)],
            'counter_id' => ['nullable', 'integer', 'min:1',
                Rule::exists('pos_agent_devices', 'id')->where('company_id', $id)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $product = ProductCatalog::normalize($scope['product']);
        $company = Company::query()->whereIn('product_type', NestErps::storedTypesFor($product))->findOrFail($id);
        $vertical = $diagnostics->vertical($company);
        abort_if(isset($scope['vertical']) && $scope['vertical'] !== $vertical, 404);

        $today = today(config('reporting_connector.timezone'));
        $to = Carbon::parse($scope['date_to'] ?? $today->toDateString(), $today->timezone);
        $from = Carbon::parse($scope['date_from'] ?? $to->copy()->subDays(6)->toDateString(), $today->timezone);
        if ($from->gt($to) || $from->diffInDays($to) > 6) {
            throw ValidationException::withMessages(['date_from' => 'Select up to seven calendar dates in order.']);
        }
        $filters = [
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
        ];
        if (isset($scope['branch_id'])) {
            $filters['branch_id'] = (int) $scope['branch_id'];
        }
        if (isset($scope['counter_id'])) {
            $filters['counter_id'] = (int) $scope['counter_id'];
        }

        return response()->view('saas-admin.live-ops.product-company', [
            'company' => $company,
            'product' => $product,
            'vertical' => $vertical,
            'branches' => Branch::withoutGlobalScope(\App\Models\Scopes\CompanyScope::class)
                ->where('company_id', $id)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'counters' => Schema::hasTable('pos_agent_devices')
                ? PosAgentDevice::query()->where('company_id', $id)->orderBy('name')->orderBy('id')
                    ->get(array_intersect(['id', 'name', 'hostname', 'device_uid', 'agent_version', 'counter_observations',
                        'pra_ack_at', 'ims_local_ack_at', 'ims_central_ack_at'], Schema::getColumnListing('pos_agent_devices')))
                : collect(),
            'filters' => $filters,
            'report' => $diagnostics->read($company, $filters),
            'connectEvidence' => isset($filters['branch_id']) && ! ConnectOwner::delegatedSession()
                ? app(ConnectInboxDiagnostics::class)->read($id, $filters['branch_id'], $from, $to)
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function fbrReconciliation(int $id, FbrPosReconciliationService $reconciliation)
    {
        $this->gate();

        try {
            $diagnostic = $reconciliation->diagnose($id);
        } catch (\InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        return view('saas-admin.live-ops.fbr-reconciliation', compact('diagnostic'));
    }

    public function erpCompany(Request $request, int $id, ErpAdminFinancialSummary $financials)
    {
        $this->gate();
        $company = Company::query()->whereIn('product_type', NestErps::PRODUCT_TYPES)->findOrFail($id);
        $period = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1', Rule::exists('branches', 'id')->where('company_id', $company->id)],
        ]);
        $filters = [
            'date_from' => $period['date_from'] ?? today()->startOfMonth()->toDateString(),
            'date_to' => $period['date_to'] ?? today()->toDateString(),
        ];
        if ($filters['date_from'] > $filters['date_to']) {
            throw ValidationException::withMessages(['date_from' => 'Choose a start date on or before the end date.']);
        }
        if (isset($period['branch_id'])) {
            $filters['branch_id'] = (int) $period['branch_id'];
        }

        return response()->view('saas-admin.live-ops.erp-company', [
            'company' => $company,
            'branches' => Branch::withoutGlobalScope(\App\Models\Scopes\CompanyScope::class)
                ->where('company_id', $company->id)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'filters' => $filters,
            'summary' => $financials->forCompanies(collect([$company]), $filters)->get($company->id),
            'measuredAt' => now(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function propose(Request $request, LiveOpsRemediationService $remediation)
    {
        $this->gate();
        $validated = $request->validate([
            'action' => 'required|string|max:64',
            'company_id' => 'required|integer|min:1',
            'parameters_json' => 'nullable|string',
            'proposal' => 'nullable|string|max:2000',
            'idempotency_key' => 'nullable|string|max:80',
        ]);
        $params = [];
        if (! empty($validated['parameters_json'])) {
            $decoded = json_decode($validated['parameters_json'], true);
            if (! is_array($decoded)) {
                return back()->with('error', 'parameters_json must be a JSON object');
            }
            $params = $decoded;
        }

        try {
            $row = $remediation->propose([
                'action' => $validated['action'],
                'company_id' => $validated['company_id'],
                'parameters' => $params,
                'proposal' => $validated['proposal'] ?? null,
                'idempotency_key' => $validated['idempotency_key'] ?? null,
                'requester' => auth('admin')->user()->email ?? 'admin',
                'admin_id' => auth('admin')->id(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('saas.admin.live-ops.remediation', $row->action_id)
            ->with('success', 'Remediation proposed: '.$row->action_id);
    }

    public function showRemediation(string $actionId)
    {
        $this->gate();
        $row = LiveOpsRemediationRequest::where('action_id', $actionId)->firstOrFail();

        return view('saas-admin.live-ops.remediation', [
            'row' => $row,
            'approvalPhrase' => LiveOpsRemediationService::APPROVAL_PHRASE,
        ]);
    }

    public function approve(Request $request, string $actionId, LiveOpsRemediationService $remediation)
    {
        $this->gate();
        $validated = $request->validate([
            'owner_approval_phrase' => 'required|string',
            'execute_now' => 'nullable|boolean',
        ]);

        try {
            $row = $remediation->approve($actionId, [
                'owner_approval_phrase' => $validated['owner_approval_phrase'],
                'approved_by' => auth('admin')->user()->email ?? 'admin',
                'admin_id' => auth('admin')->id(),
            ]);
            if (! empty($validated['execute_now'])) {
                $row = $remediation->execute($actionId, [
                    'executor' => auth('admin')->user()->email ?? 'admin',
                ]);
            }
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('saas.admin.live-ops.remediation', $row->action_id)
            ->with('success', 'Remediation '.$row->status);
    }

    public function reject(string $actionId, LiveOpsRemediationService $remediation)
    {
        $this->gate();
        try {
            $row = $remediation->reject($actionId, [
                'rejected_by' => auth('admin')->user()->email ?? 'admin',
                'admin_id' => auth('admin')->id(),
            ]);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('saas.admin.live-ops.remediation', $row->action_id)
            ->with('success', 'Remediation rejected');
    }

    public function execute(string $actionId, LiveOpsRemediationService $remediation)
    {
        $this->gate();
        try {
            $row = $remediation->execute($actionId, [
                'executor' => auth('admin')->user()->email ?? 'admin',
            ]);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('saas.admin.live-ops.remediation', $row->action_id)
            ->with('success', 'Executed: '.$row->status);
    }
}
