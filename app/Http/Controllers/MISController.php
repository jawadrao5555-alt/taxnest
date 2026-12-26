<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Company;
use App\Models\ComplianceReport;
use App\Models\VendorRiskProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

class MISController extends Controller
{
    private function resolveDbStatus($status)
    {
        $map = ['production' => 'locked', 'draft' => 'draft'];
        return $map[$status] ?? 'locked';
    }

    private function displayStatus($dbStatus)
    {
        $map = ['locked' => 'production', 'draft' => 'draft'];
        return $map[$dbStatus] ?? $dbStatus;
    }

    public function index()
    {
        $companyId = app('currentCompanyId');
        $currentMonth = now()->startOfMonth();
        $lastMonth = now()->subMonth()->startOfMonth();

        $currentMonthInvoices = Invoice::where('company_id', $companyId)
            ->where('created_at', '>=', $currentMonth)->get();
        $lastMonthInvoices = Invoice::where('company_id', $companyId)
            ->whereBetween('created_at', [$lastMonth, $currentMonth])->get();

        $monthlySummary = [
            'current_count' => $currentMonthInvoices->count(),
            'last_count' => $lastMonthInvoices->count(),
            'current_revenue' => $currentMonthInvoices->sum('total_amount'),
            'last_revenue' => $lastMonthInvoices->sum('total_amount'),
            'growth_count' => $lastMonthInvoices->count() > 0
                ? round((($currentMonthInvoices->count() - $lastMonthInvoices->count()) / $lastMonthInvoices->count()) * 100, 1) : 0,
            'growth_revenue' => $lastMonthInvoices->sum('total_amount') > 0
                ? round((($currentMonthInvoices->sum('total_amount') - $lastMonthInvoices->sum('total_amount')) / $lastMonthInvoices->sum('total_amount')) * 100, 1) : 0,
        ];

        $taxSummary = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->subMonths($i);
            $invoiceIds = Invoice::where('company_id', $companyId)
                ->whereMonth('created_at', $month->month)
                ->whereYear('created_at', $month->year)
                ->pluck('id');
            $totalTax = InvoiceItem::whereIn('invoice_id', $invoiceIds)->sum('tax');
            $totalSubtotal = InvoiceItem::whereIn('invoice_id', $invoiceIds)
                ->selectRaw('SUM(price * quantity) as subtotal')->value('subtotal') ?? 0;
            $taxSummary[] = [
                'month' => $month->format('M Y'),
                'tax_collected' => $totalTax,
                'subtotal' => $totalSubtotal,
                'effective_rate' => $totalSubtotal > 0 ? round(($totalTax / $totalSubtotal) * 100, 2) : 0,
            ];
        }

        $hsConcentration = InvoiceItem::whereIn('invoice_id',
                Invoice::where('company_id', $companyId)->pluck('id'))
            ->select(
                DB::raw("SUBSTRING(hs_code, 1, 2) as hs_prefix"),
                DB::raw('COUNT(*) as item_count'),
                DB::raw('SUM(price * quantity) as total_value'),
                DB::raw('SUM(tax) as total_tax')
            )
            ->groupBy('hs_prefix')
            ->orderByDesc('total_value')
            ->take(15)
            ->get();

        $vendorRanking = VendorRiskProfile::where('company_id', $companyId)
            ->orderBy('vendor_score', 'asc')
            ->take(20)
            ->get();

        return view('mis.index', compact('monthlySummary', 'taxSummary', 'hsConcentration', 'vendorRanking'));
    }

    public function exportCsv(Request $request)
    {
        $companyId = app('currentCompanyId');
        $type = $request->get('type', 'monthly');

        if ($type === 'monthly') {
            return $this->streamInvoiceExport($request, (int) $companyId);
        } elseif ($type === 'tax') {
            $csv = "Month,Tax Collected,Subtotal,Effective Rate %\n";
            for ($i = 5; $i >= 0; $i--) {
                $month = now()->subMonths($i);
                $invoiceIds = Invoice::where('company_id', $companyId)
                    ->whereMonth('created_at', $month->month)
                    ->whereYear('created_at', $month->year)
                    ->pluck('id');
                $totalTax = InvoiceItem::whereIn('invoice_id', $invoiceIds)->sum('tax');
                $totalSub = InvoiceItem::whereIn('invoice_id', $invoiceIds)
                    ->selectRaw('SUM(price * quantity) as s')->value('s') ?? 0;
                $csv .= implode(',', [
                    '"' . $month->format('M Y') . '"',
                    round($totalTax, 2),
                    round($totalSub, 2),
                    $totalSub > 0 ? round(($totalTax / $totalSub) * 100, 2) : 0,
                ]) . "\n";
            }
            $filename = "mis_tax_summary_" . now()->format('Y_m') . ".csv";
        } elseif ($type === 'hs') {
            $hsData = InvoiceItem::whereIn('invoice_id',
                    Invoice::where('company_id', $companyId)->pluck('id'))
                ->select(
                    DB::raw("SUBSTRING(hs_code, 1, 2) as hs_prefix"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('SUM(price * quantity) as total_value'),
                    DB::raw('SUM(tax) as total_tax')
                )
                ->groupBy('hs_prefix')
                ->orderByDesc('total_value')
                ->get();

            $csv = "HS Prefix,Item Count,Total Value,Total Tax\n";
            foreach ($hsData as $hs) {
                $csv .= implode(',', [$hs->hs_prefix, $hs->item_count, round($hs->total_value, 2), round($hs->total_tax, 2)]) . "\n";
            }
            $filename = "mis_hs_concentration_" . now()->format('Y_m') . ".csv";
        } elseif ($type === 'vendor') {
            $vendors = VendorRiskProfile::where('company_id', $companyId)
                ->orderBy('vendor_score', 'asc')
                ->get();

            $csv = "Vendor Name,NTN,Score,Total Invoices,Rejected,Tax Mismatches,Anomalies\n";
            foreach ($vendors as $v) {
                $csv .= implode(',', [
                    '"' . str_replace('"', '""', $v->vendor_name ?? '') . '"',
                    '"' . $v->vendor_ntn . '"',
                    $v->vendor_score,
                    $v->total_invoices,
                    $v->rejected_invoices,
                    $v->tax_mismatches,
                    $v->anomaly_count,
                ]) . "\n";
            }
            $filename = "mis_vendor_risk_" . now()->format('Y_m') . ".csv";
        } else {
            return back()->with('error', 'Invalid export type.');
        }

        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /** Bound application memory without changing the report's original created-at and stored-money contract. */
    private function invoiceRange(Request $request, int $companyId): array
    {
        abort_unless($companyId > 0, 403);
        $filters = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'view' => ['nullable', 'in:whole,partywise'],
            'status' => ['nullable', 'in:all,production,draft'],
            'format' => ['nullable', 'in:detail,summary'],
        ]);
        $party = ($filters['view'] ?? 'whole') === 'partywise';
        $summary = ($filters['format'] ?? 'detail') === 'summary';
        $status = $filters['status'] ?? 'all';
        $from = isset($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($filters['to']) ? Carbon::parse($filters['to'])->startOfDay() : now()->endOfMonth()->startOfDay();
        $query = Invoice::query()->where('company_id', $companyId)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to->copy()->addDay());
        if ($status !== 'all') $query->where('status', $this->resolveDbStatus($status));

        return [$query, $status, $from, $to, $party, $summary];
    }

    private function invoiceTotals(\Illuminate\Database\Eloquent\Builder $query): object
    {
        return (clone $query)->toBase()->selectRaw('COUNT(*) as invoices,
            COALESCE(SUM(COALESCE(total_value_excluding_st, total_amount - total_sales_tax)), 0) as subtotal,
            COALESCE(SUM(total_sales_tax), 0) as sales_tax, COALESCE(SUM(wht_amount), 0) as wht,
            COALESCE(SUM(total_amount), 0) as billed')->first();
    }

    private function streamInvoiceExport(Request $request, int $companyId)
    {
        [$query, $status, $from, $to, $party, $summary] = $this->invoiceRange($request, $companyId);
        $filename = 'mis_invoices_'.$status.'_'.($summary ? 'summary' : ($party ? 'partywise' : 'whole'))
            .'_'.$from->toDateString().'_to_'.$to->toDateString().'.csv';
        $connection = $query->getModel()->getConnection();

        return response()->streamDownload(function () use ($query, $party, $summary, $status, $from, $to, $connection) {
            $output = fopen('php://output', 'w');
            if (!$output) throw new \RuntimeException('Cannot open invoice CSV.');
            try {
                $write = static function (array $fields) use ($output): void {
                    if (fputcsv($output, $fields, ',', '"', '') === false) throw new \RuntimeException('Cannot finish invoice CSV.');
                };
                $read = function () use ($query, $party, $summary, $status, $from, $to, $write) {
                    if ($summary) {
                        $totals = $this->invoiceTotals($query);
                        $write(['From (created date)', 'To (created date)', 'Scope', 'Invoice Count', 'Subtotal', 'Sales Tax', 'WHT', 'Total']);
                        $write([$from->toDateString(), $to->toDateString(), $status, (int) $totals->invoices,
                            self::misMoney($totals->subtotal), self::misMoney($totals->sales_tax), self::misMoney($totals->wht), self::misMoney($totals->billed)]);
                        return;
                    }

                    $write($party
                        ? ['Party Name', 'NTN', 'Invoice No', 'Date', 'Subtotal', 'Sales Tax', 'WHT', 'Total', 'Status']
                        : ['Invoice Number', 'Date', 'Buyer Name', 'Buyer NTN', 'Subtotal', 'Sales Tax', 'WHT', 'Total', 'Status']);
                    $expected = (clone $query)->count();
                    $written = 0;
                    $buyerKey = "COALESCE(buyer_name, '')";
                    if ($party) $query->orderByRaw($buyerKey.' ASC');
                    $query->orderBy('created_at')->orderBy('id');
                    $last = null;
                    do {
                        $page = clone $query;
                        if ($last !== null) {
                            $time = $last->getRawOriginal('created_at');
                            $chronological = static function ($query) use ($last, $time) {
                                $query->where('created_at', '>', $time)->orWhere(fn ($tied) => $tied
                                    ->where('created_at', $time)->where('id', '>', $last->id));
                            };
                            if ($party) {
                                $name = $last->getRawOriginal('buyer_name') ?? '';
                                $page->where(function ($next) use ($buyerKey, $name, $chronological) {
                                    $next->whereRaw($buyerKey.' > ?', [$name])->orWhere(function ($same) use ($buyerKey, $name, $chronological) {
                                        $same->whereRaw($buyerKey.' = ?', [$name])->where($chronological);
                                    });
                                });
                            } else {
                                $page->where($chronological);
                            }
                        }
                        $batch = $page->limit(500)->get();
                        foreach ($batch as $invoice) {
                            $name = self::misCsvText($invoice->buyer_name);
                            $ntn = self::misCsvText($invoice->buyer_ntn);
                            $number = self::misCsvText($invoice->display_invoice_number);
                            $date = self::misCsvText($invoice->invoice_date);
                            $head = $party ? [$name, $ntn, $number, $date] : [$number, $date, $name, $ntn];
                            $write([...$head, self::misMoney($invoice->total_value_excluding_st ?? ($invoice->total_amount - $invoice->total_sales_tax)),
                                self::misMoney($invoice->total_sales_tax), self::misMoney($invoice->wht_amount),
                                self::misMoney($invoice->total_amount), self::misCsvText($this->displayStatus($invoice->status))]);
                            $last = $invoice;
                            ++$written;
                        }
                    } while ($batch->count() === 500);
                    if ($written !== $expected) throw new \RuntimeException('Invoice CSV row count differs from the report snapshot.');
                };
                if ($connection->transactionLevel() !== 0) {
                    $read();
                } else {
                    $driver = $connection->getDriverName();
                    if (in_array($driver, ['mysql', 'mariadb'], true)) $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    $connection->transaction(function () use ($connection, $driver, $read) {
                        if ($driver === 'pgsql') $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                        $read();
                    });
                }
            } finally {
                fclose($output);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private static function misCsvText(mixed $value): string
    {
        $text = (string) $value;
        return preg_match('/^(?:[\t\r\n]|[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@＝＋－＠])/u', $text) ? "'".$text : $text;
    }

    private static function misMoney(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    public function exportPdf(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = Company::find($companyId);
        $type = $request->get('type', 'monthly');
        $viewType = $request->get('view', 'whole');
        $status = $request->get('status', 'all');
        $title = 'MIS Report';

        if ($type === 'monthly') {
            if ($request->input('format') === 'summary') {
                [$query, $status, $from, $to] = $this->invoiceRange($request, $companyId);
                $totals = $this->invoiceTotals($query);
                $filename = 'mis_invoices_'.$status.'_summary_'.$from->toDateString().'_to_'.$to->toDateString().'.pdf';

                return Pdf::loadView('reports.mis-invoice-summary', compact('company', 'status', 'from', 'to', 'totals'))
                    ->setPaper('a4', 'portrait')->download($filename);
            }

            $statusLabel = $status !== 'all' ? ' (' . ucfirst($status) . ')' : '';
            $request->validate([
                'view' => ['sometimes', 'in:whole,partywise'],
                'status' => ['sometimes', 'in:production,draft,all'],
            ]);
            [$month, $invoices, $totals, $printPart] = $this->monthlyInvoicePart($request, $companyId, $status, $viewType);
            $reportTitle = 'Monthly Invoice Report' . $statusLabel . ' - ' . $month->format('F Y');
            $partyGroups = $viewType === 'partywise' ? $invoices->groupBy('buyer_name') : null;
            $statusSuffix = $status !== 'all' ? '_' . $status : '';
            $suffix = $printPart ? '_part_'.$printPart['number'] : '';
            $pdf = Pdf::loadView('reports.mis-pdf', compact('company', 'title', 'reportTitle', 'type', 'invoices', 'viewType', 'partyGroups', 'totals', 'printPart'));
            $pdf->setPaper('a4', 'landscape');
            return $pdf->download('MIS_Monthly' . $statusSuffix . '_' . $month->format('Y-m') . '_' . $viewType . $suffix . '.pdf');

        } elseif ($type === 'tax') {
            $reportTitle = 'Tax Collection Summary (Last 6 Months)';
            $taxSummary = [];
            for ($i = 5; $i >= 0; $i--) {
                $month = now()->subMonths($i);
                $invoiceIds = Invoice::where('company_id', $companyId)
                    ->whereMonth('created_at', $month->month)
                    ->whereYear('created_at', $month->year)
                    ->pluck('id');
                $totalTax = InvoiceItem::whereIn('invoice_id', $invoiceIds)->sum('tax');
                $totalSub = InvoiceItem::whereIn('invoice_id', $invoiceIds)
                    ->selectRaw('SUM(price * quantity) as s')->value('s') ?? 0;
                $taxSummary[] = [
                    'month' => $month->format('M Y'),
                    'tax_collected' => $totalTax,
                    'subtotal' => $totalSub,
                    'effective_rate' => $totalSub > 0 ? round(($totalTax / $totalSub) * 100, 2) : 0,
                ];
            }

            $pdf = Pdf::loadView('reports.mis-pdf', compact('company', 'title', 'reportTitle', 'type', 'taxSummary'));
            $pdf->setPaper('a4', 'landscape');
            return $pdf->download('MIS_Tax_Summary.pdf');

        } elseif ($type === 'hs') {
            $reportTitle = 'HS Code Concentration Report';
            $hsData = InvoiceItem::whereIn('invoice_id',
                    Invoice::where('company_id', $companyId)->pluck('id'))
                ->select(
                    DB::raw("SUBSTRING(hs_code, 1, 2) as hs_prefix"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('SUM(price * quantity) as total_value'),
                    DB::raw('SUM(tax) as total_tax')
                )
                ->groupBy('hs_prefix')
                ->orderByDesc('total_value')
                ->get();

            $pdf = Pdf::loadView('reports.mis-pdf', compact('company', 'title', 'reportTitle', 'type', 'hsData'));
            $pdf->setPaper('a4', 'landscape');
            return $pdf->download('MIS_HS_Code_Report.pdf');

        } elseif ($type === 'vendor') {
            $reportTitle = 'Vendor Risk Profile Report';
            $vendors = VendorRiskProfile::where('company_id', $companyId)
                ->orderBy('vendor_score', 'asc')
                ->get();

            $pdf = Pdf::loadView('reports.mis-pdf', compact('company', 'title', 'reportTitle', 'type', 'vendors'));
            $pdf->setPaper('a4', 'landscape');
            return $pdf->download('MIS_Vendor_Risk_Report.pdf');
        }

        return back()->with('error', 'Invalid export type.');
    }

    private function monthlyInvoicePart(Request $request, int $companyId, string $status, string $view): array
    {
        $actor = $request->user();
        abort_unless($actor && $actor->is_active && (int) $actor->company_id === $companyId, 403);

        $scope = hash('sha256', json_encode([$companyId, $actor->id, $actor->role, $status, $view], JSON_THROW_ON_ERROR));
        $continued = $request->hasAny(['part', 'month', 'ceiling', 'snapshot', 'scope', 'signature']);
        if ($continued) {
            abort_unless($request->hasValidSignature() && $request->query('scope') === $scope, 403);
            $request->validate([
                'part' => ['required', 'integer', 'min:2'],
                'month' => ['required', 'date_format:Y-m-d'],
                'ceiling' => ['required', 'integer', 'min:1'],
                'snapshot' => ['required', 'string', 'size:64'],
            ]);
        }
        $month = $continued ? Carbon::parse($request->query('month'))->startOfMonth() : now()->startOfMonth();
        $query = Invoice::where('company_id', $companyId)
            ->where('created_at', '>=', $month)->where('created_at', '<', $month->copy()->addMonth());
        if ($status !== 'all') {
            $query->where('status', $this->resolveDbStatus($status));
        }
        if ($continued) {
            $query->where('id', '<=', $request->integer('ceiling'));
        }

        return \App\Services\PosFinancialHistory::consistentReportRead(function () use ($query, $month, $request, $status, $view, $scope, $continued) {
            $limit = 100;
            $number = $request->integer('part', 1);
            $offset = ($number - 1) * $limit;
            $totals = (clone $query)->toBase()->selectRaw('COUNT(*) AS invoices, MAX(id) AS ceiling, MAX(updated_at) AS last_edit,
                COALESCE(SUM(COALESCE(total_value_excluding_st, total_amount - total_sales_tax)), 0) AS subtotal,
                COALESCE(SUM(total_sales_tax), 0) AS sales_tax, COALESCE(SUM(wht_amount), 0) AS wht,
                COALESCE(SUM(total_amount), 0) AS billed')->first();
            $snapshot = hash('sha256', json_encode([$scope, $totals], JSON_THROW_ON_ERROR));
            if ($continued) {
                abort_unless(hash_equals($snapshot, $request->query('snapshot')), 409,
                    'Invoice scope or totals changed. Restart the PDF only if the printed month is still current. Otherwise use Full invoice CSV for the printed month with the same company, status and detail order. The CSV reads current records.');
            }
            if ($view === 'partywise' && $totals->invoices > $limit) {
                $query->orderByRaw("COALESCE(buyer_name, '') ASC");
            }
            $rows = $query->orderBy('created_at')->orderBy('id')->offset($offset)->limit($limit)->get();
            $last = $offset + $rows->count();
            $next = $last < $totals->invoices ? \Illuminate\Support\Facades\URL::temporarySignedRoute('mis.pdf', now()->addMinutes(30), [
                'type' => 'monthly', 'status' => $status, 'view' => $view, 'month' => $month->toDateString(),
                'scope' => $scope, 'ceiling' => $totals->ceiling, 'part' => $number + 1, 'snapshot' => $snapshot,
            ]) : null;
            $part = $totals->invoices > $limit ? ['number' => $number, 'first' => $offset + 1, 'last' => $last, 'next' => $next] : null;

            return [$month, $rows, $totals, $part];
        });
    }
}
