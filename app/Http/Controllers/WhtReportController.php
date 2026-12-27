<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

class WhtReportController extends Controller
{
    // Local DB compat shims — delegate to central App\Helpers\DbCompat
    // so MySQL/PostgreSQL portability stays in ONE place.
    private function isMySQL(): bool
    {
        return \App\Helpers\DbCompat::isMySQL();
    }

    private function dbDateFormat(string $column, string $format): string
    {
        return \App\Helpers\DbCompat::dateFormat($column, $format);
    }

    private function dbExtractYear(string $column): string
    {
        return \App\Helpers\DbCompat::extractYear($column);
    }

    private function dbExtractMonth(string $column): string
    {
        return \App\Helpers\DbCompat::extractMonth($column);
    }

    private function dbLike(): string
    {
        return \App\Helpers\DbCompat::like();
    }

    private function resolveDbStatus($status)
    {
        $map = ['production' => 'locked', 'draft' => 'draft'];
        return $map[$status] ?? 'locked';
    }

    private function reportInvoiceScope($companyId, $status, bool $authorizedArchive = false)
    {
        $dbStatus = $this->resolveDbStatus($status);
        $query = Invoice::where('company_id', $companyId)->where('status', $dbStatus);
        if ($authorizedArchive) {
            // The queue revalidates the saved archive grant; the explicit company
            // predicate above remains authoritative even if a request tenant lingers.
            $query->withoutGlobalScope(\App\Models\Scopes\CompanyScope::class);
        }
        // Locked status alone does not distinguish a production acknowledgement
        // from a sandbox one. Keep the historical treatment of unmarked locked
        // invoices, but never include a documented sandbox invoice in production.
        if ($dbStatus === 'locked' && Schema::hasColumn('invoices', 'fiscal_submission_environment')) {
            $query->where(fn ($q) => $q->whereNull('fiscal_submission_environment')
                ->orWhere('fiscal_submission_environment', 'production'));
        }

        return $query;
    }

    private function getWhtQuery($companyId, $fromDate, $toDate, $partyFilter = null, $status = 'production', bool $authorizedArchive = false)
    {
        $like = $this->dbLike();
        $query = $this->reportInvoiceScope($companyId, $status, $authorizedArchive)
            ->where('wht_rate', '>', 0)
            ->whereBetween('invoice_date', [$fromDate, $toDate]);

        if (filled($partyFilter)) {
            $query->where(function ($q) use ($partyFilter, $like) {
                $q->where('buyer_name', $like, "%{$partyFilter}%")
                  ->orWhere('buyer_cnic', $like, "%{$partyFilter}%")
                  ->orWhere('buyer_ntn', $like, "%{$partyFilter}%");
            });
        }

        return $query;
    }

    private function whtResultQuery($query, $period)
    {
        $selectColumns = [
            'buyer_name',
            'buyer_ntn',
            'buyer_cnic',
            DB::raw('COUNT(*) as invoice_count'),
            DB::raw('SUM(total_value_excluding_st) as total_value'),
            DB::raw('SUM(total_sales_tax) as total_sales_tax'),
            DB::raw('AVG(wht_rate) as avg_wht_rate'),
            DB::raw('SUM(wht_amount) as total_wht'),
            DB::raw('SUM(net_receivable) as total_net_receivable'),
        ];

        if ($period === 'monthly') {
            $dateExpr = $this->dbDateFormat('invoice_date', 'YYYY-MM');
            $selectColumns[] = DB::raw("{$dateExpr} as period_label");
            $groupBy = ['buyer_name', 'buyer_ntn', 'buyer_cnic', DB::raw($dateExpr)];
        } elseif ($period === 'yearly') {
            $dateExpr = $this->dbDateFormat('invoice_date', 'YYYY');
            $selectColumns[] = DB::raw("{$dateExpr} as period_label");
            $groupBy = ['buyer_name', 'buyer_ntn', 'buyer_cnic', DB::raw($dateExpr)];
        } else {
            $selectColumns[] = DB::raw("invoice_date as period_label");
            $groupBy = ['buyer_name', 'buyer_ntn', 'buyer_cnic', 'invoice_date'];
        }

        return $query->select($selectColumns)->groupBy($groupBy);
    }

    private function getWhtResults($query, $period)
    {
        return $this->whtResultQuery($query, $period)->orderByDesc('period_label')->get();
    }

    private function getWhtTotals($results)
    {
        return [
            'invoice_count' => $results->sum('invoice_count'),
            'total_value' => $results->sum('total_value'),
            'total_sales_tax' => $results->sum('total_sales_tax'),
            'total_wht' => $results->sum('total_wht'),
            'total_net_receivable' => $results->sum('total_net_receivable'),
        ];
    }

    public function index(Request $request)
    {
        $companyId = app('currentCompanyId');
        $fromDate = $request->get('from_date') ?? Carbon::now()->startOfMonth()->toDateString();
        $toDate = $request->get('to_date') ?? Carbon::now()->toDateString();
        $partyFilter = $request->get('party');
        $period = $request->get('period', 'daily');
        $status = $request->get('status', 'production');

        $query = $this->getWhtQuery($companyId, $fromDate, $toDate, $partyFilter, $status);
        $results = $this->getWhtResults(clone $query, $period);
        $totals = $this->getWhtTotals($results);

        return view('reports.wht-report', compact('results', 'totals', 'fromDate', 'toDate', 'partyFilter', 'period', 'status'));
    }

    public function pdfWht(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $fromDate = $request->get('from_date') ?? Carbon::now()->startOfMonth()->toDateString();
        $toDate = $request->get('to_date') ?? Carbon::now()->toDateString();
        $partyFilter = $request->get('party');
        $period = $request->get('period', 'daily');
        $viewType = $request->get('view', 'whole');
        $status = $request->get('status', 'production');

        $query = $this->getWhtQuery($companyId, $fromDate, $toDate, $partyFilter, $status);
        $printPart = null;
        if ($request->boolean('parts')) {
            $request->validate([
                'from_date' => ['nullable', 'date_format:Y-m-d'], 'to_date' => ['nullable', 'date_format:Y-m-d'],
                'status' => ['nullable', 'in:production,draft'], 'period' => ['nullable', 'in:daily,monthly,yearly'],
                'view' => ['nullable', 'in:whole,partywise'], 'party' => ['nullable', 'string', 'max:255'],
            ]);
            [$results, $printPart, $scope] = $this->diPrintPart($request, $query,
                fn ($q) => $this->whtResultQuery($q, $period), 'reports.wht.pdf',
                compact('period', 'status') + ['from_date' => $fromDate, 'to_date' => $toDate, 'view' => $viewType, 'party' => $partyFilter]);
            $totals = (array) $scope->toBase()->selectRaw('COUNT(*) as invoice_count,
                COALESCE(SUM(total_value_excluding_st), 0) as total_value,
                COALESCE(SUM(total_sales_tax), 0) as total_sales_tax, COALESCE(SUM(wht_amount), 0) as total_wht,
                COALESCE(SUM(net_receivable), 0) as total_net_receivable')->first();
        } else {
            $results = $this->getWhtResults(clone $query, $period);
            $totals = $this->getWhtTotals($results);
        }

        $statusLabel = ucfirst($status);
        $title = 'WHT Collection Report (' . $statusLabel . ')';
        $partyGroups = null;
        $partyName = $partyFilter;

        if ($viewType === 'partywise') {
            $partyGroups = $results->groupBy(fn ($row) => json_encode([$row->buyer_name, $row->buyer_ntn, $row->buyer_cnic], JSON_THROW_ON_ERROR));
        }

        $pdf = Pdf::loadView('reports.wht-pdf', compact('results', 'totals', 'fromDate', 'toDate', 'partyFilter', 'period', 'company', 'title', 'viewType', 'partyGroups', 'partyName', 'printPart'));
        $pdf->setPaper('a4', 'landscape');
        $filename = 'WHT_Report_' . ($printPart ? 'Part_' . $printPart['part'] . '_' : '') . $status . '_' . $fromDate . '_to_' . $toDate . '_' . $viewType . '.pdf';
        return $pdf->download($filename);
    }

    public function taxSummary(Request $request)
    {
        $companyId = app('currentCompanyId');
        $year = $request->get('year') ?? Carbon::now()->year;
        $partyFilter = $request->get('party');
        $status = $request->get('status', 'production');
        $like = $this->dbLike();
        $yearExpr = $this->dbExtractYear('invoice_date');
        $monthLabelExpr = $this->dbDateFormat('invoice_date', 'YYYY-MM');
        $monthNumExpr = $this->dbExtractMonth('invoice_date');

        $query = $this->reportInvoiceScope($companyId, $status)
            ->whereRaw("{$yearExpr} = ?", [$year]);

        if (filled($partyFilter)) {
            $query->where(function ($q) use ($partyFilter, $like) {
                $q->where('buyer_name', $like, "%{$partyFilter}%")
                  ->orWhere('buyer_ntn', $like, "%{$partyFilter}%");
            });
        }

        $monthly = $query->select([
                DB::raw("{$monthLabelExpr} as month_label"),
                DB::raw("{$monthNumExpr} as month_num"),
                DB::raw('COUNT(*) as invoice_count'),
                DB::raw('SUM(total_amount) as total_billed'),
                DB::raw('SUM(total_sales_tax) as total_sales_tax'),
                DB::raw('SUM(wht_amount) as total_wht'),
                DB::raw('SUM(net_receivable) as total_net'),
            ])
            ->groupBy(DB::raw($monthLabelExpr), DB::raw($monthNumExpr))
            ->orderBy('month_num')
            ->get();

        $yearTotals = [
            'invoice_count' => $monthly->sum('invoice_count'),
            'total_billed' => $monthly->sum('total_billed'),
            'total_sales_tax' => $monthly->sum('total_sales_tax'),
            'total_wht' => $monthly->sum('total_wht'),
            'total_net' => $monthly->sum('total_net'),
        ];

        $availableYears = $this->reportInvoiceScope($companyId, $status)
            ->selectRaw("DISTINCT {$yearExpr} as yr")
            ->orderByDesc('yr')
            ->pluck('yr')
            ->map(fn($y) => (int)$y)
            ->toArray();

        if (!in_array((int)$year, $availableYears)) {
            $availableYears[] = (int)$year;
            sort($availableYears);
            $availableYears = array_reverse($availableYears);
        }

        return view('reports.tax-summary', compact('monthly', 'yearTotals', 'year', 'partyFilter', 'availableYears', 'status'));
    }

    public function pdfTaxSummary(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $year = $request->get('year') ?? Carbon::now()->year;
        $partyFilter = $request->get('party');
        $viewType = $request->get('view', 'whole');
        $status = $request->get('status', 'production');
        $like = $this->dbLike();
        $yearExpr = $this->dbExtractYear('invoice_date');
        $monthLabelExpr = $this->dbDateFormat('invoice_date', 'YYYY-MM');
        $monthNumExpr = $this->dbExtractMonth('invoice_date');

        $statusLabel = ucfirst($status);
        $title = 'Tax Collection Summary (' . $statusLabel . ')';

        if ($viewType === 'partywise') {
            $scope = $this->reportInvoiceScope($companyId, $status)
                ->whereRaw("{$yearExpr} = ?", [$year])
                ->when(filled($partyFilter), function ($q) use ($partyFilter, $like) {
                    $q->where(function ($qq) use ($partyFilter, $like) {
                        $qq->where('buyer_name', $like, "%{$partyFilter}%")
                            ->orWhere('buyer_ntn', $like, "%{$partyFilter}%");
                    });
                });
            $groupQuery = fn ($q) => $q->select([
                'buyer_name',
                DB::raw("{$monthLabelExpr} as month_label"),
                DB::raw("{$monthNumExpr} as month_num"),
                DB::raw('COUNT(*) as invoice_count'),
                DB::raw('SUM(total_amount) as total_billed'),
                DB::raw('SUM(total_sales_tax) as total_sales_tax'),
                DB::raw('SUM(wht_amount) as total_wht'),
                DB::raw('SUM(net_receivable) as total_net'),
            ])->groupBy('buyer_name', DB::raw($monthLabelExpr), DB::raw($monthNumExpr));

            $printPart = null;
            if ($request->boolean('parts')) {
                $request->validate([
                    'year' => ['nullable', 'integer', 'between:1000,9999'], 'status' => ['nullable', 'in:production,draft'],
                    'party' => ['nullable', 'string', 'max:255'],
                ]);
                [$monthly, $printPart, $scope] = $this->diPrintPart($request, $scope, $groupQuery, 'reports.tax-summary.pdf',
                    compact('year', 'status') + ['view' => 'partywise', 'party' => $partyFilter]);
                $yearTotals = (array) $scope->toBase()->selectRaw('COUNT(*) as invoice_count,
                    COALESCE(SUM(total_amount), 0) as total_billed, COALESCE(SUM(total_sales_tax), 0) as total_sales_tax,
                    COALESCE(SUM(wht_amount), 0) as total_wht, COALESCE(SUM(net_receivable), 0) as total_net')->first();
            } else {
                $monthly = $groupQuery(clone $scope)->orderBy('buyer_name')->orderBy('month_num')->get();
                $yearTotals = [
                    'invoice_count' => $monthly->sum('invoice_count'),
                    'total_billed' => $monthly->sum('total_billed'),
                    'total_sales_tax' => $monthly->sum('total_sales_tax'),
                    'total_wht' => $monthly->sum('total_wht'),
                    'total_net' => $monthly->sum('total_net'),
                ];
            }
            $partyGroups = $monthly->groupBy('buyer_name');

            $pdf = Pdf::loadView('reports.tax-summary-pdf', compact('monthly', 'yearTotals', 'year', 'partyFilter', 'company', 'title', 'viewType', 'partyGroups', 'printPart'));
            $pdf->setPaper('a4', 'landscape');
            $partSuffix = $printPart ? '_part_'.$printPart['part'] : '';
            return $pdf->download('Tax_Summary_' . $year . '_partywise' . $partSuffix . '.pdf');
        }

        $query = $this->reportInvoiceScope($companyId, $status)
            ->whereRaw("{$yearExpr} = ?", [$year]);

        if (filled($partyFilter)) {
            $query->where(function ($q) use ($partyFilter, $like) {
                $q->where('buyer_name', $like, "%{$partyFilter}%")
                  ->orWhere('buyer_ntn', $like, "%{$partyFilter}%");
            });
        }

        $monthly = $query->select([
                DB::raw("{$monthLabelExpr} as month_label"),
                DB::raw("{$monthNumExpr} as month_num"),
                DB::raw('COUNT(*) as invoice_count'),
                DB::raw('SUM(total_amount) as total_billed'),
                DB::raw('SUM(total_sales_tax) as total_sales_tax'),
                DB::raw('SUM(wht_amount) as total_wht'),
                DB::raw('SUM(net_receivable) as total_net'),
            ])
            ->groupBy(DB::raw($monthLabelExpr), DB::raw($monthNumExpr))
            ->orderBy('month_num')
            ->get();

        $yearTotals = [
            'invoice_count' => $monthly->sum('invoice_count'),
            'total_billed' => $monthly->sum('total_billed'),
            'total_sales_tax' => $monthly->sum('total_sales_tax'),
            'total_wht' => $monthly->sum('total_wht'),
            'total_net' => $monthly->sum('total_net'),
        ];

        $partyName = $partyFilter;

        $pdf = Pdf::loadView('reports.tax-summary-pdf', compact('monthly', 'yearTotals', 'year', 'partyFilter', 'company', 'title', 'viewType', 'partyName'));
        $pdf->setPaper('a4', 'landscape');
        return $pdf->download('Tax_Summary_' . $status . '_' . $year . '_' . $viewType . '.pdf');
    }

    /** Issue one printable group slice under the existing tenant and environment filters. */
    private function diPrintPart(Request $request, $scope, callable $groupQuery, string $route, array $filters): array
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && (int) $actor->company_id === (int) app('currentCompanyId'), 403);
        $identity = [$actor->id, $actor->company_id, $actor->role, $route];
        // Only literal "0" changed from unfiltered to filtered. Do not mix definitions.
        $literalZero = ($filters['party'] ?? null) === '0';
        $originalKey = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $key = $literalZero
            ? hash('sha256', json_encode([...$identity, 'party-zero-v2'], JSON_THROW_ON_ERROR))
            : $originalKey;
        $continued = $request->hasAny(['cursor', 'ceiling', 'expected', 'sent', 'page_number', 'print_scope']);
        if ($continued) {
            abort_unless(\Illuminate\Support\Facades\URL::hasValidSignature($request), 403);
            $state = $request->validate([
                'cursor' => ['required', 'integer', 'min:1'], 'ceiling' => ['required', 'integer', 'min:1'],
                'expected' => ['required', 'integer', 'min:1'], 'sent' => ['required', 'integer', 'min:1'],
                'page_number' => ['required', 'integer', 'min:2'], 'print_scope' => ['required', 'string', 'size:64'],
            ]);
            if ($literalZero && hash_equals($originalKey, $state['print_scope'])) {
                abort(409, 'The printed group set changed. Start again from part one.');
            }
            abort_unless(hash_equals($key, $state['print_scope']), 403);
            $ceiling = (int) $state['ceiling'];
            $cursor = (int) $state['cursor'];
            $sent = (int) $state['sent'];
            $part = (int) $state['page_number'];
            $expected = (int) $state['expected'];
        } else {
            $ceiling = (int) (clone $scope)->max('invoices.id');
            $cursor = $sent = 0;
            $part = 1;
            $expected = null;
        }

        $bounded = (clone $scope)->where('invoices.id', '<=', $ceiling);
        $grouped = $groupQuery(clone $bounded)->selectRaw('MIN(invoices.id) as group_cursor')->toBase();
        $query = $grouped->getConnection()->query()->fromSub($grouped, 'print_groups');
        $eligible = (clone $query)->count();
        abort_if($expected !== null && $eligible !== $expected, 409, 'The printed group set changed. Start again from part one.');

        $rows = $query->where('group_cursor', '>', $cursor)->orderBy('group_cursor')->limit(200)->get();
        $last = $sent + $rows->count();
        abort_if($last > $eligible || ($rows->count() < 200 && $last !== $eligible), 409,
            'The printed group set changed. Start again from part one.');
        $next = $last < $eligible ? \Illuminate\Support\Facades\URL::temporarySignedRoute($route, now()->addMinutes(30),
            array_filter($filters, fn ($value) => $value !== null) + [
                'parts' => 1, 'cursor' => $rows->last()->group_cursor, 'ceiling' => $ceiling,
                'expected' => $eligible, 'sent' => $last, 'page_number' => $part + 1, 'print_scope' => $key,
            ]) : null;

        return [$rows, ['first' => $rows->isEmpty() ? 0 : $sent + 1, 'last' => $last, 'total' => $eligible, 'part' => $part, 'next' => $next, 'source' => 'live_rechecked'], $bounded];
    }

    public function downloadWht(Request $request)
    {
        [$groups, $headers, $filename, $map, $order] = $this->downloadWhtSpec($request);
        return $this->streamReportGroups($groups, $headers, $filename, $map, $order);
    }

    private function downloadWhtSpec(Request $request, bool $typed = false, ?int $reportCompanyId = null): array
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'party' => ['nullable', 'string', 'max:255'],
            'view' => ['nullable', 'in:whole,partywise'],
            'status' => ['nullable', 'in:production,draft'],
        ]);
        $companyId = $reportCompanyId ?? app('currentCompanyId');
        $fromDate = $validated['from_date'] ?? Carbon::now()->startOfMonth()->toDateString();
        $toDate = $validated['to_date'] ?? Carbon::now()->toDateString();
        abort_if($fromDate > $toDate, 422, 'End date must not precede start date.');
        $viewType = $validated['view'] ?? 'whole';
        $status = $validated['status'] ?? 'production';
        $partywise = $viewType === 'partywise';

        $query = $this->getWhtQuery($companyId, $fromDate, $toDate, $validated['party'] ?? null, $status, $reportCompanyId !== null);
        $upper = (clone $query)->max('invoices.id');
        $buildGroups = function () use ($query, $upper, $partywise) {
            // Keep request-time admission cutoff, but recompute eligible groups inside the export snapshot.
            $bound = min((int) $upper, (int) (clone $query)->max('invoices.id'));
            $groups = (clone $query)->where('invoices.id', '<=', $bound)
                ->select(['buyer_name', 'buyer_ntn', 'buyer_cnic'])
                ->selectRaw('MIN(invoices.id) as group_cursor, COUNT(*) as invoice_count,
                    SUM(total_value_excluding_st) as total_value, SUM(total_sales_tax) as total_sales_tax,
                    AVG(wht_rate) as avg_wht_rate, SUM(wht_amount) as total_wht,
                    SUM(net_receivable) as total_net_receivable')
                ->groupBy('buyer_name', 'buyer_ntn', 'buyer_cnic');
            if ($partywise) $groups->addSelect('invoice_date')->groupBy('invoice_date');
            return $groups->toBase();
        };

        $headers = ['Party Name', 'NTN', 'CNIC'];
        if ($partywise) {
            $headers[] = 'Date';
        }
        $headers = [...$headers, 'Invoice Count', 'Total Value (Excl ST)', 'Sales Tax', 'WHT Rate %', 'WHT Amount', 'Net Receivable'];

        return [
            $buildGroups, $headers, "wht-report-{$status}-{$fromDate}-to-{$toDate}-{$viewType}.csv",
            function ($row) use ($partywise, $typed) {
                $fields = [
                    self::csvText($row->buyer_name),
                    self::csvText($row->buyer_ntn),
                    self::csvText($row->buyer_cnic),
                ];
                if ($partywise) {
                    $fields[] = $row->invoice_date;
                }

                return [...$fields, $row->invoice_count,
                    self::csvMoney($row->total_value, $typed), self::csvMoney($row->total_sales_tax, $typed),
                    self::csvMoney($row->avg_wht_rate, $typed), self::csvMoney($row->total_wht, $typed),
                    self::csvMoney($row->total_net_receivable, $typed)];
            },
            $partywise ? ['buyer_name' => 'asc', 'invoice_date' => 'desc'] : ['buyer_name' => 'asc']
        ];
    }

    public function downloadTaxSummary(Request $request)
    {
        [$groups, $headers, $filename, $map, $order] = $this->downloadTaxSummarySpec($request);
        return $this->streamReportGroups($groups, $headers, $filename, $map, $order);
    }

    private function downloadTaxSummarySpec(Request $request, bool $typed = false, ?int $reportCompanyId = null): array
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'between:1000,9999'],
            'party' => ['nullable', 'string', 'max:255'],
            'view' => ['nullable', 'in:whole,partywise'],
            'status' => ['nullable', 'in:production,draft'],
        ]);
        $companyId = $reportCompanyId ?? app('currentCompanyId');
        $year = (int) ($validated['year'] ?? Carbon::now()->year);
        $partyFilter = $validated['party'] ?? null;
        $viewType = $validated['view'] ?? 'whole';
        $status = $validated['status'] ?? 'production';
        $partywise = $viewType === 'partywise';
        $yearExpr = $this->dbExtractYear('invoice_date');
        $monthLabelExpr = $this->dbDateFormat('invoice_date', 'YYYY-MM');

        $query = $this->reportInvoiceScope($companyId, $status, $reportCompanyId !== null)->whereRaw("{$yearExpr} = ?", [$year]);
        if (filled($partyFilter)) {
            $like = $this->dbLike();
            $query->where(fn ($q) => $q->where('buyer_name', $like, "%{$partyFilter}%")
                ->orWhere('buyer_ntn', $like, "%{$partyFilter}%"));
        }
        $upper = (clone $query)->max('invoices.id');
        $buildGroups = function () use ($query, $upper, $partywise, $monthLabelExpr) {
            // Keep request-time admission cutoff, but recompute eligible groups inside the export snapshot.
            $bound = min((int) $upper, (int) (clone $query)->max('invoices.id'));
            $groups = (clone $query)->where('invoices.id', '<=', $bound)
                ->selectRaw("{$monthLabelExpr} as month_label, MIN(invoices.id) as group_cursor,
                    COUNT(*) as invoice_count, SUM(total_amount) as total_billed,
                    SUM(total_sales_tax) as total_sales_tax, SUM(wht_amount) as total_wht,
                    SUM(net_receivable) as total_net")
                ->groupBy(DB::raw($monthLabelExpr));
            if ($partywise) $groups->addSelect('buyer_name')->groupBy('buyer_name');
            return $groups->toBase();
        };

        $headers = ['Month', 'Invoice Count', 'Total Billed', 'Sales Tax Collected', 'WHT Collected', 'Net Amount'];
        if ($partywise) {
            array_unshift($headers, 'Party Name');
        }

        return [
            $buildGroups, $headers, "tax-summary-{$status}-{$year}-{$viewType}.csv",
            function ($row) use ($partywise, $typed) {
                $fields = [$row->month_label, $row->invoice_count,
                    self::csvMoney($row->total_billed, $typed), self::csvMoney($row->total_sales_tax, $typed),
                    self::csvMoney($row->total_wht, $typed), self::csvMoney($row->total_net, $typed)];
                if ($partywise) {
                    array_unshift($fields, self::csvText($row->buyer_name));
                }

                return $fields;
            },
            $partywise ? ['buyer_name' => 'asc', 'month_label' => 'asc'] : ['month_label' => 'asc']
        ];
    }

    private function streamReportGroups(callable $buildGroups, array $headers, string $filename, callable $map, array $order)
    {
        return response()->streamDownload(function () use ($buildGroups, $headers, $map, $order) {
            $out = fopen('php://output', 'w');
            try {
                \App\Services\PosFinancialHistory::consistentReportRead(function () use ($buildGroups, $headers, $map, $order, $out) {
                    foreach ($this->reportGroupRows($buildGroups(), $headers, $map, $order) as $row) {
                        if (fputcsv($out, $row, ',', '"', '') === false) throw new \RuntimeException('Cannot write complete DI report.');
                    }
                });
            } finally {
                fclose($out);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function sealedReportRows(Request $request, string $source, ?int $reportCompanyId = null): \Generator
    {
        [$groups, $headers, , $map, $order] = match ($source) {
            'di-wht' => $this->downloadWhtSpec($request, typed: true, reportCompanyId: $reportCompanyId),
            'di-annual' => $this->downloadTaxSummarySpec($request, typed: true, reportCompanyId: $reportCompanyId),
            default => throw new \InvalidArgumentException('Invalid DI report source.'),
        };
        yield from $this->reportGroupRows($groups(), $headers, $map, $order);
    }

    private function reportGroupRows($groups, array $headers, callable $map, array $order): \Generator
    {
        // Keep the historical sort keys. MIN(id) adds a unique, deterministic
        // tiebreaker because each invoice belongs to exactly one group.
        $order['group_cursor'] = 'asc';
        $connection = $groups->getConnection();
        $query = $connection->query()->fromSub($groups, 'report_groups');
        foreach ($order as $column => $direction) {
            $query->orderBy($column, $direction);
        }
        // Preserve each supported database's existing default null ordering.
        $nullsFirstOnAsc = $connection->getDriverName() !== 'pgsql';

        yield $headers;
        $last = null;
        $count = 0;
        $expected = (clone $query)->reorder()->count();
        do {
            $page = clone $query;
            if ($last !== null) {
                $page->where(function ($seek) use ($last, $order, $nullsFirstOnAsc) {
                    $previous = [];
                    foreach ($order as $column => $direction) {
                        $value = $last->{$column};
                        $nullsFirst = ($direction === 'asc') === $nullsFirstOnAsc;
                        if ($value !== null || $nullsFirst) {
                            $seek->orWhere(function ($part) use ($previous, $column, $direction, $value, $nullsFirst) {
                                foreach ($previous as $key => $equal) {
                                    $equal === null ? $part->whereNull($key) : $part->where($key, $equal);
                                }
                                if ($value === null) {
                                    $part->whereNotNull($column);
                                } else {
                                    $part->where(function ($ordered) use ($column, $direction, $value, $nullsFirst) {
                                        $ordered->where($column, $direction === 'asc' ? '>' : '<', $value);
                                        if (!$nullsFirst) {
                                            $ordered->orWhereNull($column);
                                        }
                                    });
                                }
                            });
                        }
                        $previous[$column] = $value;
                    }
                });
            }
            $rows = $page->limit(500)->get();
            foreach ($rows as $row) {
                yield $map($row);
                ++$count;
                $last = $row;
            }
        } while ($rows->count() === 500);
        if ($count !== $expected) throw new \RuntimeException('DI group count did not match the export snapshot.');
    }

    private static function csvText(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^(?:[\t\r\n]|[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@＝＋－＠])/u', $text)
            ? "'" . $text : $text;
    }

    private static function csvMoney(mixed $value, bool $typed = false): string|float
    {
        return $typed ? round((float) $value, 2) : number_format((float) $value, 2, '.', '');
    }
}
