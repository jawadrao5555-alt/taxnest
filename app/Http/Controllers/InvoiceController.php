<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use App\Models\ComplianceReport;
use App\Jobs\ComplianceScoringJob;
use App\Jobs\IntelligenceProcessingJob;
use App\Services\InvoiceActivityService;
use App\Services\IntegrityHashService;
use App\Services\ComplianceEngine;
use App\Services\HybridComplianceScorer;
use App\Services\VendorRiskEngine;
use App\Services\RiskIntelligenceEngine;
use App\Services\SroSuggestionService;
use App\Services\ScheduleEngine;
use App\Services\GlobalHsService;
use App\Services\FbrService;
use App\Services\DiSpecialTax;
use App\Services\DiInvoiceMath;
use App\Services\DiFiscalSubmissionState;
use App\Services\ComplianceScoreService;
use App\Services\HsUsagePatternService;
use App\Models\FbrLog;
use App\Models\CustomerLedger;
use Illuminate\Http\Request;
use App\Services\AuditLogService;
use App\Services\InvoiceNumberingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $companyId = app('currentCompanyId');
        $tab = $request->get('tab', 'draft');
        
        $baseQuery = Invoice::where('company_id', $companyId)
            ->with(['items', 'branch', 'fbrLogs' => function ($q) {
                $q->orderBy('created_at', 'desc')->limit(1);
            }]);

        if ($tab === 'completed') {
            $baseQuery->whereIn('status', ['locked', 'pending_verification']);
        } elseif ($tab === 'failed') {
            $baseQuery->where('status', 'failed');
        } else {
            $baseQuery->where('status', 'draft');
        }

        $draftCount = Invoice::where('company_id', $companyId)
            ->where('status', 'draft')
            ->count();

        $failedCount = Invoice::where('company_id', $companyId)
            ->where('status', 'failed')
            ->count();
        
        $completedCount = Invoice::where('company_id', $companyId)
            ->whereIn('status', ['locked', 'pending_verification'])
            ->count();

        $query = $baseQuery;

        if ($request->filled('search')) {
            $search = $request->get('search');
            $like = \App\Helpers\DbCompat::like();
            $term = trim((string) $search);

            // The shop types the number the short way — "36", "d36", "D-036",
            // or the tail of FBR's very long number. Search has to find the
            // invoice from the SMALLEST thing they can remember:
            //   · spaces and dashes are ignored ("D-036" == "D036")
            //   · plain digits are also matched as the exact own-number, padded
            //     and unpadded, so "36" lands on D036 and on the legacy
            //     {identifier}DI00036 without the shop typing the padding
            $compact = preg_replace('/[\s\-]/', '', $term);
            $digits = preg_replace('/\D/', '', $term);

            $exactNumbers = [];
            $legacySequence = null;
            if ($digits !== '' && strlen($digits) <= 9) {
                $sequence = (int) $digits;
                // Both pad widths we have issued, plus the unpadded spelling.
                $exactNumbers = \App\Services\InvoiceNumberingService::spellingsOf($sequence);
                // Older invoices still STORE the sequence inside the long
                // "{identifier}DI00036" number while the shop now reads D0036
                // on screen — typing what it sees has to find that row too.
                $legacySequence = '%DI' . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            }

            $query->where(function ($q) use ($term, $compact, $exactNumbers, $legacySequence, $like) {
                $q->where('internal_invoice_number', $like, "%{$term}%")
                  ->orWhere('fbr_invoice_number', $like, "%{$term}%")
                  ->orWhere('invoice_number', $like, "%{$term}%")
                  ->orWhere('buyer_name', $like, "%{$term}%")
                  ->orWhere('buyer_ntn', $like, "%{$term}%")
                  ->orWhereHas('items', function ($iq) use ($term, $like) {
                      $iq->where('hs_code', $like, "%{$term}%");
                  });

                if ($compact !== '' && $compact !== $term) {
                    $q->orWhere('invoice_number', $like, "%{$compact}%")
                      ->orWhere('internal_invoice_number', $like, "%{$compact}%")
                      ->orWhere('fbr_invoice_number', $like, "%{$compact}%");
                }

                foreach ($exactNumbers as $number) {
                    $q->orWhere('invoice_number', $number)
                      ->orWhere('internal_invoice_number', $number);
                }

                if ($legacySequence !== null) {
                    $q->orWhere('invoice_number', $like, $legacySequence)
                      ->orWhere('internal_invoice_number', $like, $legacySequence);
                }
            });
        }

        if ($tab === 'completed') {
            $fbrStatusFilter = $request->get('fbr_status');
            if ($fbrStatusFilter && in_array($fbrStatusFilter, ['production', 'sandbox', 'validated', 'pending', 'failed'])) {
                $query->where('fbr_status', $fbrStatusFilter);
            }
            $dateFrom = $request->get('date_from');
            if ($dateFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
                $query->whereDate('invoice_date', '>=', $dateFrom);
            }
            $dateTo = $request->get('date_to');
            if ($dateTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                $query->whereDate('invoice_date', '<=', $dateTo);
            }
            $month = $request->get('month');
            if ($month && preg_match('/^\d{4}-\d{2}$/', $month)) {
                $dateExpr = \App\Helpers\DbCompat::dateFormat('invoice_date', 'YYYY-MM');
                $query->whereRaw("{$dateExpr} = ?", [$month]);
            }
            $docType = $request->get('doc_type');
            if ($docType && in_array($docType, ['Sale Invoice', 'Credit Note', 'Debit Note'])) {
                $query->where('document_type', $docType);
            }
        }

        $perPage = (int) $request->get('per_page', $tab === 'completed' ? 25 : 15);
        $perPage = in_array($perPage, [15, 25, 50, 100]) ? $perPage : 25;

        $sortBy = $request->get('sort', 'invoice_date');
        $sortDir = $request->get('dir', 'desc');
        $allowedSorts = ['invoice_date', 'created_at', 'total_amount', 'buyer_name', 'invoice_number'];
        if (!in_array($sortBy, $allowedSorts)) $sortBy = 'invoice_date';
        if (!in_array($sortDir, ['asc', 'desc'])) $sortDir = 'desc';

        $invoices = $query->orderBy($sortBy, $sortDir)->paginate($perPage)->appends($request->query());

        $completedStats = null;
        if ($tab === 'completed') {
            $statsBase = Invoice::where('company_id', $companyId)
                ->whereIn('status', ['locked', 'pending_verification']);
            
            $completedStats = [
                'total_amount' => (clone $statsBase)->sum('total_amount'),
                'total_tax' => (clone $statsBase)->sum('total_sales_tax'),
                'production_count' => (clone $statsBase)->where('fbr_status', 'production')->count(),
                'pending_count' => (clone $statsBase)->where('status', 'pending_verification')->count(),
                'this_month_count' => (clone $statsBase)->whereRaw(\App\Helpers\DbCompat::dateFormat('invoice_date', 'YYYY-MM') . " = ?", [now()->format('Y-m')])->count(),
                'this_month_amount' => (clone $statsBase)->whereRaw(\App\Helpers\DbCompat::dateFormat('invoice_date', 'YYYY-MM') . " = ?", [now()->format('Y-m')])->sum('total_amount'),
                'unique_buyers' => (clone $statsBase)->whereNotNull('buyer_name')->where('buyer_name', '!=', '')->distinct('buyer_name')->count('buyer_name'),
            ];
        }

        // Task 142: show/lock the AI Reader entry button
        $aiReaderAllowed = \App\Services\DiFeatureService::planAllows(
            \App\Models\Company::find($companyId),
            'ai_reader'
        );

        // A full ZIP of thousands of invoices takes many minutes, so keep the
        // panel attached to whatever build this company already has. The export
        // id otherwise lives only in the flash session, and a single refresh
        // orphans a running build or hides a file that is sitting there ready.
        $zipExportId = session('invoice_zip_export_id')
            ?: \App\Models\InvoiceZipExport::where('company_id', $companyId)
                ->where(function ($q) {
                    $q->whereIn('status', \App\Models\InvoiceZipExport::ACTIVE_STATUSES)
                        ->orWhere(function ($ready) {
                            $ready->where('status', 'ready')
                                ->where('created_at', '>', now()->subHours(\App\Services\InvoiceZipBuilderService::RETENTION_HOURS));
                        });
                })
                ->latest('id')
                ->value('id');

        return view('invoice.index', compact('invoices', 'tab', 'draftCount', 'failedCount', 'completedCount', 'completedStats', 'aiReaderAllowed', 'zipExportId'));
    }

    /** Read original packing evidence for an explicit credit-note entry. */
    public function returnItems(Request $request)
    {
        $request->validate(['reference' => 'required|string|max:255']);
        $companyId = (int) app('currentCompanyId');
        $reference = $request->input('reference');
        $matches = Invoice::withoutGlobalScopes()->where('company_id', $companyId)->where('document_type', 'Sale Invoice')
            ->where(fn ($q) => $q->where('invoice_number', $reference)->orWhere('internal_invoice_number', $reference)
                ->orWhere('fbr_invoice_number', $reference))->limit(2)->get();
        abort_unless($matches->count() === 1 && $matches->first()->isLocked(), 422, 'Choose one completed original invoice.');
        $source = $matches->first();
        $items = [];
        foreach ($source->items as $item) {
            $snapshot = $item->selling_snapshot;
            if (!$snapshot && $item->inventory_snapshot) {
                $posting = DB::table('di_invoice_inventory_postings')->where('company_id',$companyId)->where('invoice_item_id',$item->id)->where('direction','sale')->first();
                if (!$posting) continue;
                $returned = DB::table('di_invoice_inventory_postings')->where('source_posting_id',$posting->id)->sum('base_quantity');
                $remaining = \Brick\Math\BigDecimal::of($posting->base_quantity)->minus((string)$returned);
                if (!$remaining->isPositive()) continue;
                $items[] = $item->only(['hs_code','pct_code','description','default_uom','price','mrp','tax_rate','schedule_type','sro_schedule_no','serial_no']) + ['product_id'=>$posting->product_id,'source_invoice_item_id'=>$item->id,'quantity'=>(string)$remaining,'selling_packing_id'=>'','price_includes_tax'=>false,'packings'=>[],'tax'=>0];
                continue;
            }
            if (!$snapshot) continue;
            $used = InvoiceItem::where('selling_snapshot->source_invoice_item_id', (int) $item->id)
                ->whereHas('invoice', fn ($q) => $q->where('company_id', $companyId)->where('document_type', 'Credit Note'))->sum('quantity');
            $remaining = max(0, (float) $item->quantity - (float) $used);
            if ($remaining <= 0) continue;
            $qty = \Brick\Math\BigDecimal::of((string) $remaining)->dividedBy($snapshot['factor'], 4, \Brick\Math\RoundingMode::DOWN);
            $items[] = ['product_id' => $snapshot['product_id'], 'source_invoice_item_id' => $item->id,
                'selling_packing_id' => $snapshot['packing_id'], 'price_includes_tax' => $snapshot['price_includes_tax'] ?? false,
                'packings' => [['id' => $snapshot['packing_id'], 'label' => $snapshot['label'], 'factor' => $snapshot['factor']]],
                'hs_code' => $item->hs_code, 'pct_code' => $item->pct_code, 'description' => $item->description,
                'default_uom' => $item->default_uom, 'quantity' => (string) $qty, 'price' => $snapshot['selling_price'],
                'mrp' => $snapshot['selling_mrp'] ?? '', 'mrpManual' => true, 'tax_rate' => $item->tax_rate,
                'schedule_type' => $item->schedule_type, 'sro_schedule_no' => $item->sro_schedule_no ?? '',
                'serial_no' => $item->serial_no ?? '', 'tax' => 0];
        }
        return response()->json(['items' => $items]);
    }

    public function uniqueBuyers(Request $request)
    {
        $companyId = app('currentCompanyId');

        $buyers = Invoice::where('company_id', $companyId)
            ->whereIn('status', ['locked', 'pending_verification'])
            ->whereNotNull('buyer_name')
            ->where('buyer_name', '!=', '')
            ->selectRaw("buyer_name, MAX(buyer_ntn) as buyer_ntn, COUNT(*) as total_invoices, SUM(total_amount) as total_amount, MAX(invoice_date) as last_invoice_date")
            ->groupBy('buyer_name')
            ->orderByDesc('total_amount')
            ->get();

        return response()->json($buyers);
    }

    public function create(Request $request)
    {
        $companyId = app('currentCompanyId');
        $limitCheck = \App\Services\PlanLimitService::canCreateInvoice($companyId);
        if (!$limitCheck['allowed']) {
            return redirect('/invoices')->with('error', $limitCheck['reason']);
        }
        $branches = \App\Models\Branch::where('company_id', $companyId)->orderBy('name')->get();
        $company = \App\Models\Company::find($companyId);
        $standardTaxRate = $company ? $company->getStandardTaxRateValue() : 18.0;
        $nextInvoiceNumber = InvoiceNumberingService::peekNextNumber($companyId);
        $provinces = self::getPakistanProvinces();

        // Task 142: AI Invoice Reader prefill — the review screen IS this form.
        $aiPrefill = null;
        $aiParseId = null;
        $aiPrefillJson = null;
        if ($request->query('ai_parse')) {
            $parse = \App\Models\AiInvoiceParse::where('company_id', $companyId)
                ->where('id', (int) $request->query('ai_parse'))
                ->where('status', 'success')
                ->first();
            if (!$parse) {
                return redirect('/invoices/ai-reader')->with('error', 'AI draft not found.');
            }
            if ($parse->invoice_id) {
                return redirect('/invoices')->with('error', 'This AI draft has already been saved as an invoice.');
            }
            $aiPrefill = $parse->payload_json;
            $aiParseId = $parse->id;
            // UTF-8-safe encode for inline <script> (HEX_TAG blocks </script> breakout)
            $aiPrefillJson = json_encode($aiPrefill, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            if ($aiPrefillJson === false) {
                $aiPrefill = null;
                $aiParseId = null;
                $aiPrefillJson = null;
            }
        }

        $servicesTaxRate = ScheduleEngine::servicesRateForProvince($company->province ?? null);
        $branchServicesRates = $branches->mapWithKeys(fn ($b) => [$b->id => ScheduleEngine::servicesRateForProvince($b->province ?: ($company->province ?? null))]);

        return view('invoice.create', compact('branches', 'standardTaxRate', 'nextInvoiceNumber', 'provinces', 'company', 'aiPrefill', 'aiPrefillJson', 'aiParseId', 'servicesTaxRate', 'branchServicesRates'));
    }

    public static function getPakistanProvinces(): array
    {
        return [
            'Punjab', 'Sindh', 'Khyber Pakhtunkhwa', 'Balochistan',
            'Islamabad', 'Azad Kashmir', 'Gilgit-Baltistan', 'FATA',
        ];
    }

    public function store(Request $request)
    {
        $companyId = app('currentCompanyId');
        $limitCheck = \App\Services\PlanLimitService::canCreateInvoice($companyId);
        if (!$limitCheck['allowed']) {
            return back()->with('error', $limitCheck['reason']);
        }

        $buyerRegTypeInput = $request->input('buyer_registration_type');
        if (!$buyerRegTypeInput || !in_array($buyerRegTypeInput, ['Registered', 'Unregistered'])) {
            $buyerRegTypeInput = self::detectBuyerRegistrationType($request->buyer_ntn, $request->buyer_cnic);
        }

        $request->validate([
            'company_invoice_number' => 'nullable|string|max:64',
            'buyer_name' => 'required|string|max:255',
            'buyer_ntn' => 'nullable|string|max:50',
            'buyer_cnic' => 'nullable|string|max:15',
            'buyer_address' => 'required|string|max:500',
            'branch_id' => 'nullable|exists:branches,id',
            'document_type' => 'required|string|in:Sale Invoice,Credit Note,Debit Note',
            'sandbox_buyer_role' => 'nullable|string|in:business,retail_consumer',
            'reference_invoice_number' => $request->input('document_type') !== 'Sale Invoice' ? 'required|string|max:255' : 'nullable|string|max:255',
            'destination_province' => 'required|string|max:100',
            'invoice_date' => 'nullable|date|before_or_equal:today',
            'items' => 'required|array|min:1',
            'items.*.hs_code' => 'required|string|max:50',
            'items.*.fbr_reference_checked' => 'nullable|boolean',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.price' => 'required|numeric|min:0.01',
            'items.*.discount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'items.*.tax' => 'required|numeric|min:0',
            'items.*.schedule_type' => 'nullable|string|in:standard,reduced,3rd_schedule,exempt,zero_rated,fed_services,services,'.implode(',', array_keys(DiSpecialTax::RULES)),
            'items.*.pct_code' => 'nullable|string|max:50',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.sro_schedule_no' => 'nullable|string|max:100',
            'items.*.serial_no' => 'nullable|string|max:100',
            'items.*.mrp' => 'nullable|numeric|min:0',
            'items.*.default_uom' => 'nullable|string|max:100',
            'items.*.st_withheld_at_source' => 'nullable|boolean',
            'items.*.st_withheld_amount' => 'nullable|numeric|min:0',
            'items.*.petroleum_levy' => 'nullable|numeric|min:0',
            'items.*.further_tax' => 'nullable|numeric|min:0',
        ], [
            'document_type.required' => 'Document type is required.',
            'destination_province.required' => 'Destination Province is required.',
            'reference_invoice_number.required' => 'Reference Invoice is required for Credit/Debit Notes.',
            'invoice_date.before_or_equal' => 'Invoice date cannot be in the future — FBR rejects future-dated invoices.',
            'items.*.price.min' => 'Item prices must be greater than Rs 0. FBR rejects free/bonus lines (error 0300). Note the free item in the description of a paid line or omit it.',
        ]);

        $this->validateItemDiscounts($request);

        $request->merge(['items' => DiSpecialTax::normalizeItems(
            \App\Services\DiSellingPacking::normalizeRequest($request, (int) $companyId),
            $request->input('document_type'),
            \Illuminate\Support\Carbon::parse($request->input('invoice_date') ?: now()->toDateString())->toDateString(),
        )]);
        $itemsWithTaxRate = collect($request->items)->map(function ($item) {
            $item['tax_rate'] = isset($item['tax_rate']) && is_numeric($item['tax_rate']) ? floatval($item['tax_rate']) : null;
            return $item;
        })->toArray();

        $companyId = app('currentCompanyId');
        $company = \App\Models\Company::find($companyId);
        $standardTaxRate = $company ? $company->getStandardTaxRateValue() : 18.0;

        $scheduleErrors = ScheduleEngine::validateItems($itemsWithTaxRate, $standardTaxRate);
        if (!empty($scheduleErrors)) {
            return back()->withErrors($scheduleErrors)->withInput();
        }

        $selectedBranch = null;
        if ($request->branch_id) {
            $selectedBranch = \App\Models\Branch::where('id', $request->branch_id)->where('company_id', $companyId)->first();
            if (!$selectedBranch) {
                return back()->with('error', 'Invalid branch selected.')->withInput();
            }
        }

        $documentType = $request->input('document_type', 'Sale Invoice');
        if (in_array($documentType, ['Credit Note', 'Debit Note']) && empty($request->reference_invoice_number)) {
            return back()->with('error', 'Reference invoice number is required for Credit/Debit Notes.')->withInput();
        }
        $request->merge(['items' => \App\Services\DiInvoiceInventory::normalize($request->items, $company, $request->branch_id ? (int)$request->branch_id : null, $documentType, null, $request->reference_invoice_number)]);

        DB::beginTransaction();
        try {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$companyId);
            \App\Services\DiSellingPacking::validateReturns($request->items, (int) $companyId, isset($invoice) ? (int) $invoice->id : null);
            \App\Services\DiInvoiceInventory::validateReturns($request->items,(int)$companyId,isset($invoice)?(int)$invoice->id:null);
            $totals = \App\Services\DiInvoiceMath::totals($request->items);
            $totalValueExcludingST = $totals['value'];
            $totalSalesTax = $totals['tax'];
            $totalAmount = $totals['amount'];

            $whtRate = 0;
            $whtAmount = 0;
            $netReceivable = $totalAmount;

            $numbers = InvoiceNumberingService::allocate(
                (int) $companyId, $request->input('company_invoice_number'), $documentType
            );

            $supplierProvince = $selectedBranch?->province ?? $company->province ?? null;
            $buyerNtn = $request->buyer_ntn;

            $invoice = Invoice::create([
                'company_id' => $companyId,
                ...\App\Services\DiInvoiceInventory::eligibility($company),
                'sandbox_buyer_role' => ($company->fbr_environment ?? 'sandbox') === 'sandbox' && $documentType === 'Sale Invoice'
                    ? $request->input('sandbox_buyer_role') : null,
                ...$numbers,
                'buyer_name' => $request->buyer_name,
                'buyer_ntn' => $buyerNtn,
                'buyer_cnic' => $request->buyer_cnic,
                'buyer_address' => $request->buyer_address,
                'buyer_registration_type' => $buyerRegTypeInput,
                'total_amount' => $totalAmount,
                'total_value_excluding_st' => round($totalValueExcludingST, 2),
                'total_sales_tax' => round($totalSalesTax, 2),
                'wht_rate' => $whtRate,
                'wht_amount' => $whtAmount,
                'net_receivable' => $netReceivable,
                'status' => 'draft',
                'fbr_status' => null,
                'branch_id' => $request->branch_id,
                'document_type' => $documentType,
                'reference_invoice_number' => $request->reference_invoice_number,
                'supplier_province' => $supplierProvince,
                'destination_province' => $request->destination_province,
                // The sale's own date — reports and the FBR payload both read
                // this, so a back-dated sale must not land on today.
                'invoice_date' => $request->filled('invoice_date')
                    ? \Illuminate\Support\Carbon::parse($request->input('invoice_date'))->toDateString()
                    : now()->toDateString(),
            ]);

            $manualOverrides = [];
            foreach ($request->items as $idx => $item) {
                $scheduleType = $item['schedule_type'] ?? 'standard';
                $saleType = ScheduleEngine::mapSaleType($scheduleType);

                $hsResolved = GlobalHsService::resolveForInvoiceItem(
                    $item['hs_code'], $standardTaxRate, $companyId, $invoice->id
                );

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    ...(!empty($item['fbr_reference_checked']) ? ['fbr_reference_checked' => true] : []),
                    ...(!empty($item['selling_snapshot']) ? ['selling_snapshot' => $item['selling_snapshot']] : []),
                    ...(!empty($item['inventory_snapshot']) ? ['inventory_snapshot' => $item['inventory_snapshot']] : []),
                    'hs_code' => $item['hs_code'],
                    'schedule_type' => $scheduleType,
                    'pct_code' => $item['pct_code'] ?? ($hsResolved['pct_code'] ?? null),
                    'tax_rate' => $this->extractTaxRate($item, $supplierProvince),
                    'sro_schedule_no' => $item['sro_schedule_no'] ?? null,
                    'serial_no' => $item['serial_no'] ?? null,
                    'mrp' => !empty($item['mrp']) ? $item['mrp'] : null,
                    'default_uom' => $item['default_uom'] ?? ($hsResolved['default_uom'] ?? 'Numbers, pieces, units'),
                    'sale_type' => $saleType,
                    'st_withheld_at_source' => !empty($item['st_withheld_at_source']),
                    'st_withheld_amount' => !empty($item['st_withheld_at_source']) ? ($item['st_withheld_amount'] ?? null) : null,
                    'petroleum_levy' => !empty($item['petroleum_levy']) ? floatval($item['petroleum_levy']) : null,
                    'further_tax' => !empty($item['further_tax']) ? floatval($item['further_tax']) : 0,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount' => $item['discount'] ?? 0,
                    'tax' => $item['tax'],
                ]);

                if (!empty($item['tax_rate_override']) || !empty($item['sro_override']) || !empty($item['mrp_override'])) {
                    $manualOverrides[] = [
                        'item_index' => $idx + 1,
                        'hs_code' => $item['hs_code'],
                        'tax_rate' => $item['tax_rate'] ?? null,
                        'sro' => $item['sro_schedule_no'] ?? null,
                        'mrp' => $item['mrp'] ?? null,
                    ];
                }
            }

            if (!empty($manualOverrides)) {
                AuditLogService::log('manual_tax_override', 'Invoice', $invoice->id, null, [
                    'overrides' => $manualOverrides,
                    'user' => auth()->user()->name,
                    'action' => 'invoice_creation',
                ]);
            }

            InvoiceActivityService::log($invoice->id, $companyId, 'created', [
                'buyer_name' => $request->buyer_name,
                'total_amount' => $totalAmount,
                'items_count' => count($request->items),
                'document_type' => $documentType,
            ]);

            AuditLogService::log('invoice_created', 'Invoice', $invoice->id, null, [
                'invoice_number' => $numbers['invoice_number'],
                'internal_invoice_number' => $numbers['internal_invoice_number'],
                'buyer_name' => $request->buyer_name,
                'total_amount' => $totalAmount,
                'document_type' => $documentType,
            ]);

            ComplianceScoringJob::dispatch($invoice->id);

            \App\Services\HsUsagePatternService::recordFromInvoiceCreation($request->items);

            // Task 142: link AI Reader parse -> saved draft (marks the parse consumed)
            if ($request->filled('ai_parse_id')) {
                \App\Models\AiInvoiceParse::where('company_id', $companyId)
                    ->where('id', (int) $request->input('ai_parse_id'))
                    ->whereNull('invoice_id')
                    ->update(['invoice_id' => $invoice->id]);
            }

            DB::commit();
            return redirect('/invoices')->with('success', 'Invoice created successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            if ($e instanceof \Illuminate\Validation\ValidationException) return back()->withErrors($e->errors())->withInput();
            return back()->with('error', 'Failed to create invoice: ' . $e->getMessage())->withInput();
        }
    }

    public static function detectBuyerRegistrationType(?string $buyerNtn, ?string $buyerCnic = null): string
    {
        if (!empty($buyerNtn)) {
            if (preg_match('/^[A-Z][0-9]{6}(?:-?[0-9])?$/i', trim($buyerNtn))) return 'Registered';
            $clean = preg_replace('/[^0-9]/', '', $buyerNtn);
            if (strlen($clean) >= 7) return 'Registered';
        }
        if (!empty($buyerCnic)) {
            $clean = preg_replace('/[^0-9]/', '', $buyerCnic);
            if (strlen($clean) >= 13) return 'Registered';
        }
        return 'Unregistered';
    }

    public function show(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }
        $invoice->load('items', 'company', 'activityLogs.user', 'branch', 'deliveries.user');

        $complianceReport = ComplianceReport::where('invoice_id', $invoice->id)
            ->orderBy('created_at', 'desc')
            ->first();

        if ($complianceReport
            && !$complianceReport->is_fbr_validated
            && $invoice->status === 'locked'
            && $invoice->fbr_status === 'production'
            && !empty($invoice->fbr_invoice_number)
        ) {
            HybridComplianceScorer::postFbrValidation($invoice);
            $complianceReport->refresh();
        }

        $riskAnalysis = null;
        if ($invoice->status === 'draft') {
            $riskAnalysis = RiskIntelligenceEngine::analyzeInvoice($invoice);
        }

        $sroSuggestions = [];
        if ($invoice->status === 'draft') {
            $itemsData = $invoice->items->map(fn($item) => [
                'schedule_type' => $item->schedule_type ?? 'standard',
                'tax_rate' => $item->tax_rate,
                'hs_code' => $item->hs_code,
            ])->toArray();
            $sroSuggestions = SroSuggestionService::suggestForItems($itemsData);
        }

        $vendorRisk = null;
        if ($invoice->buyer_ntn) {
            $vendorRisk = \App\Models\VendorRiskProfile::where('company_id', $companyId)
                ->where('vendor_ntn', $invoice->buyer_ntn)
                ->first();
        }

        $sandboxScenario = in_array($invoice->status, ['draft', 'failed'], true)
            ? app(FbrService::class)->sandboxScenarioId($invoice) : null;

        return view('invoice.show', compact('invoice', 'complianceReport', 'riskAnalysis', 'sroSuggestions', 'vendorRisk', 'sandboxScenario'));
    }

    public function edit(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            abort(403);
        }
        if ($invoice->isLocked() || $invoice->status === 'pending_verification' || $invoice->is_fbr_processing) {
            return redirect('/invoices')->with('error', 'This invoice cannot be edited after fiscal submission has started.');
        }
        $invoice->load('items');
        $branches = \App\Models\Branch::where('company_id', $companyId)->orderBy('name')->get();
        $company = \App\Models\Company::find($companyId);
        $standardTaxRate = $company ? $company->getStandardTaxRateValue() : 18.0;
        $provinces = self::getPakistanProvinces();
        $servicesTaxRate = ScheduleEngine::servicesRateForProvince($invoice->supplier_province ?? $company->province ?? null);
        $branchServicesRates = $branches->mapWithKeys(fn ($b) => [$b->id => ScheduleEngine::servicesRateForProvince($b->province ?: ($company->province ?? null))]);
        return view('invoice.edit', compact('invoice', 'company', 'branches', 'standardTaxRate', 'provinces', 'servicesTaxRate', 'branchServicesRates'));
    }

    public function update(Request $request, Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            abort(403);
        }
        if ($invoice->isLocked() || $invoice->status === 'pending_verification' || $invoice->is_fbr_processing) {
            return redirect('/invoices')->with('error', 'Only an unclaimed draft or explicitly rejected invoice can be edited.');
        }

        $buyerRegTypeInput = $request->input('buyer_registration_type');
        if (!$buyerRegTypeInput || !in_array($buyerRegTypeInput, ['Registered', 'Unregistered'])) {
            $buyerRegTypeInput = self::detectBuyerRegistrationType($request->buyer_ntn, $request->buyer_cnic);
        }

        $request->validate([
            'buyer_name' => 'required|string|max:255',
            'buyer_ntn' => 'nullable|string|max:50',
            'buyer_cnic' => 'nullable|string|max:15',
            'buyer_address' => 'required|string|max:500',
            'branch_id' => 'nullable|exists:branches,id',
            'document_type' => 'required|string|in:Sale Invoice,Credit Note,Debit Note',
            'sandbox_buyer_role' => 'nullable|string|in:business,retail_consumer',
            'reference_invoice_number' => $request->input('document_type') !== 'Sale Invoice' ? 'required|string|max:255' : 'nullable|string|max:255',
            'destination_province' => 'required|string|max:100',
            'invoice_date' => 'nullable|date|before_or_equal:today',
            'items' => 'required|array|min:1',
            'items.*.hs_code' => 'required|string|max:50',
            'items.*.fbr_reference_checked' => 'nullable|boolean',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.price' => 'required|numeric|min:0.01',
            'items.*.discount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'items.*.tax' => 'required|numeric|min:0',
            'items.*.schedule_type' => 'nullable|string|in:standard,reduced,3rd_schedule,exempt,zero_rated,fed_services,services,'.implode(',', array_keys(DiSpecialTax::RULES)),
            'items.*.pct_code' => 'nullable|string|max:50',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.sro_schedule_no' => 'nullable|string|max:100',
            'items.*.serial_no' => 'nullable|string|max:100',
            'items.*.mrp' => 'nullable|numeric|min:0',
            'items.*.default_uom' => 'nullable|string|max:100',
            'items.*.st_withheld_at_source' => 'nullable|boolean',
            'items.*.st_withheld_amount' => 'nullable|numeric|min:0',
            'items.*.petroleum_levy' => 'nullable|numeric|min:0',
            'items.*.further_tax' => 'nullable|numeric|min:0',
        ], [
            'document_type.required' => 'Document type is required.',
            'destination_province.required' => 'Destination Province is required.',
            'reference_invoice_number.required' => 'Reference Invoice is required for Credit/Debit Notes.',
            'invoice_date.before_or_equal' => 'Invoice date cannot be in the future — FBR rejects future-dated invoices.',
            'items.*.price.min' => 'Item prices must be greater than Rs 0. FBR rejects free/bonus lines (error 0300). Note the free item in the description of a paid line or omit it.',
        ]);

        $this->validateItemDiscounts($request);

        $request->merge(['items' => DiSpecialTax::normalizeItems(
            \App\Services\DiSellingPacking::normalizeRequest($request, (int) $companyId, $invoice),
            $request->input('document_type'),
            \Illuminate\Support\Carbon::parse($request->input('invoice_date') ?: ($invoice->invoice_date ?: now()->toDateString()))->toDateString(),
        )]);
        $itemsWithTaxRate = collect($request->items)->map(function ($item) {
            $item['tax_rate'] = isset($item['tax_rate']) && is_numeric($item['tax_rate']) ? floatval($item['tax_rate']) : null;
            return $item;
        })->toArray();

        $company = \App\Models\Company::find($invoice->company_id);
        $standardTaxRate = $company ? $company->getStandardTaxRateValue() : 18.0;

        $scheduleErrors = ScheduleEngine::validateItems($itemsWithTaxRate, $standardTaxRate);
        if (!empty($scheduleErrors)) {
            return back()->withErrors($scheduleErrors)->withInput();
        }

        $selectedBranch = null;
        if ($request->branch_id) {
            $selectedBranch = \App\Models\Branch::where('id', $request->branch_id)->where('company_id', $invoice->company_id)->first();
            if (!$selectedBranch) {
                return back()->with('error', 'Invalid branch selected.')->withInput();
            }
        }

        $documentType = $request->input('document_type', $invoice->document_type ?? 'Sale Invoice');
        if (in_array($documentType, ['Credit Note', 'Debit Note']) && empty($request->reference_invoice_number)) {
            return back()->with('error', 'Reference invoice number is required for Credit/Debit Notes.')->withInput();
        }
        $request->merge(['items' => \App\Services\DiInvoiceInventory::normalize($request->items, $company, $request->branch_id ? (int)$request->branch_id : null, $documentType, $invoice, $request->reference_invoice_number)]);

        $oldData = [
            'buyer_name' => $invoice->buyer_name,
            'buyer_ntn' => $invoice->buyer_ntn,
            'total_amount' => $invoice->total_amount,
        ];

        DB::beginTransaction();
        try {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$companyId);
            // An FBR submit can claim the record after the edit form renders.
            // Re-check under the same row lock used for the item replacement.
            $lockedInvoice = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            if (!in_array($lockedInvoice->status, ['draft', 'failed'], true) || $lockedInvoice->is_fbr_processing) {
                throw new \RuntimeException('Invoice is no longer editable because fiscal submission has started.');
            }
            $invoice = $lockedInvoice;
            if ($invoice->uses_company_invoice_number && $documentType !== 'Sale Invoice') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'document_type' => 'A company-numbered sale cannot be converted into a credit or debit note.',
                ]);
            }
            \App\Services\DiInvoiceInventory::releaseForEdit($invoice);

            \App\Services\DiSellingPacking::validateReturns($request->items, (int) $companyId, isset($invoice) ? (int) $invoice->id : null);
            \App\Services\DiInvoiceInventory::validateReturns($request->items,(int)$companyId,isset($invoice)?(int)$invoice->id:null);
            $totals = \App\Services\DiInvoiceMath::totals($request->items);
            $totalValueExcludingST = $totals['value'];
            $totalSalesTax = $totals['tax'];
            $totalAmount = $totals['amount'];

            $whtRate = 0;
            $whtAmount = 0;
            $netReceivable = $totalAmount;

            $supplierProvince = $selectedBranch?->province ?? $company->province ?? $invoice->supplier_province;

            $updateData = [
                'buyer_name' => $request->buyer_name,
                'buyer_ntn' => $request->buyer_ntn,
                'buyer_cnic' => $request->buyer_cnic,
                'buyer_address' => $request->buyer_address,
                'buyer_registration_type' => $buyerRegTypeInput,
                'total_amount' => $totalAmount,
                'total_value_excluding_st' => round($totalValueExcludingST, 2),
                'total_sales_tax' => round($totalSalesTax, 2),
                'wht_rate' => $whtRate,
                'wht_amount' => $whtAmount,
                'net_receivable' => $netReceivable,
                'branch_id' => $request->branch_id,
                'document_type' => $documentType,
                'reference_invoice_number' => $request->reference_invoice_number,
                'supplier_province' => $supplierProvince,
                'destination_province' => $request->destination_province,
                // Keep the date the invoice already carries unless the form
                // sent a new one — blanking it would push the sale onto
                // created_at in the FBR payload and in every report.
                'invoice_date' => $request->filled('invoice_date')
                    ? \Illuminate\Support\Carbon::parse($request->input('invoice_date'))->toDateString()
                    : ($invoice->invoice_date ?: now()->toDateString()),
            ];

            if ($invoice->status === 'failed') {
                $updateData['status'] = 'draft';
                $updateData['fbr_status'] = null;
                $updateData['fbr_submission_hash'] = null;
                if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'fiscal_submission_state')) {
                    $updateData['fiscal_submission_state'] = DiFiscalSubmissionState::DRAFT;
                    $updateData['fiscal_submission_provenance'] = 'edited_after_explicit_rejection';
                    $updateData['fiscal_lease_expires_at'] = null;
                }
            }

            if (($company->fbr_environment ?? 'sandbox') === 'sandbox' && $request->has('sandbox_buyer_role')) {
                $updateData['sandbox_buyer_role'] = $documentType === 'Sale Invoice' ? $request->input('sandbox_buyer_role') : null;
            }
            $invoice->update($updateData);

            $invoice->items()->delete();
            $manualOverrides = [];
            foreach ($request->items as $idx => $item) {
                $scheduleType = $item['schedule_type'] ?? 'standard';
                $saleType = ScheduleEngine::mapSaleType($scheduleType);

                $hsResolved = GlobalHsService::resolveForInvoiceItem(
                    $item['hs_code'], $standardTaxRate, $companyId, $invoice->id
                );

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    ...(!empty($item['fbr_reference_checked']) ? ['fbr_reference_checked' => true] : []),
                    ...(!empty($item['selling_snapshot']) ? ['selling_snapshot' => $item['selling_snapshot']] : []),
                    ...(!empty($item['inventory_snapshot']) ? ['inventory_snapshot' => $item['inventory_snapshot']] : []),
                    'hs_code' => $item['hs_code'],
                    'schedule_type' => $scheduleType,
                    'pct_code' => $item['pct_code'] ?? ($hsResolved['pct_code'] ?? null),
                    'tax_rate' => $this->extractTaxRate($item, $supplierProvince),
                    'sro_schedule_no' => $item['sro_schedule_no'] ?? null,
                    'serial_no' => $item['serial_no'] ?? null,
                    'mrp' => !empty($item['mrp']) ? $item['mrp'] : null,
                    'default_uom' => $item['default_uom'] ?? ($hsResolved['default_uom'] ?? 'Numbers, pieces, units'),
                    'sale_type' => $saleType,
                    'st_withheld_at_source' => !empty($item['st_withheld_at_source']),
                    'st_withheld_amount' => !empty($item['st_withheld_at_source']) ? ($item['st_withheld_amount'] ?? null) : null,
                    'petroleum_levy' => !empty($item['petroleum_levy']) ? floatval($item['petroleum_levy']) : null,
                    'further_tax' => !empty($item['further_tax']) ? floatval($item['further_tax']) : 0,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount' => $item['discount'] ?? 0,
                    'tax' => $item['tax'],
                ]);

                if (!empty($item['tax_rate_override']) || !empty($item['sro_override']) || !empty($item['mrp_override'])) {
                    $manualOverrides[] = [
                        'item_index' => $idx + 1,
                        'hs_code' => $item['hs_code'],
                        'tax_rate' => $item['tax_rate'] ?? null,
                        'sro' => $item['sro_schedule_no'] ?? null,
                        'mrp' => $item['mrp'] ?? null,
                    ];
                }
            }

            if (!empty($manualOverrides)) {
                AuditLogService::log('manual_tax_override', 'Invoice', $invoice->id, $oldData, [
                    'overrides' => $manualOverrides,
                    'user' => auth()->user()->name,
                    'action' => 'invoice_update',
                ]);
            }

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'edited', [
                'old' => $oldData,
                'new' => [
                    'buyer_name' => $request->buyer_name,
                    'buyer_ntn' => $request->buyer_ntn,
                    'total_amount' => $totalAmount,
                ],
            ]);

            AuditLogService::log('invoice_edited', 'Invoice', $invoice->id, $oldData, [
                'buyer_name' => $request->buyer_name,
                'buyer_ntn' => $request->buyer_ntn,
                'total_amount' => $totalAmount,
            ]);

            ComplianceScoringJob::dispatch($invoice->id);

            DB::commit();
            return redirect('/invoice/' . $invoice->id)->with('success', 'Invoice updated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            if ($e instanceof \Illuminate\Validation\ValidationException) return back()->withErrors($e->errors())->withInput();
            return back()->with('error', 'Failed to update invoice.')->withInput();
        }
    }

    /**
     * A run itself has no cap — one click covers every eligible invoice, even
     * several thousand. This only bounds the explicit "these ticked rows"
     * array, which can never be bigger than one page of the list.
     */
    public const BULK_MAX_SELECTED = 5000;

    /**
     * Bulk-submit drafts to FBR (Failed tab reuses this to bulk-retry).
     *
     * The request submits nothing and queues no per-invoice work: it creates
     * the durable batch row and hands off to SeedBulkSubmitBatchJob. That is
     * what lets a shop press the button on thousands of invoices, close the
     * page or the phone app, and come back later to a finished run.
     */
    public function bulkSubmit(Request $request)
    {
        $companyId = app('currentCompanyId');

        $request->validate([
            'invoice_ids' => 'nullable|array|max:' . self::BULK_MAX_SELECTED,
            'invoice_ids.*' => 'integer',
            'select_all_drafts' => 'nullable|boolean',
            'status' => 'nullable|in:draft,failed',
        ]);

        // Task 1250: the Failed tab reuses this endpoint to bulk-retry failed invoices.
        $status = $request->input('status', 'draft');
        $noun = $status === 'failed' ? 'failed' : 'draft';

        $selectAll = $request->boolean('select_all_drafts');
        $ids = $request->input('invoice_ids', []);
        if (!$selectAll && empty($ids)) {
            return response()->json(['status' => 'error', 'message' => "Select at least one {$noun} invoice."], 422);
        }

        $subscription = Subscription::where('company_id', $companyId)
            ->where('active', true)
            ->first();
        if ($subscription && ($subscription->isExpired() || ($subscription->trial_ends_at && $subscription->isTrialExpired()))) {
            return response()->json(['status' => 'error', 'message' => 'Your subscription has expired. Invoices stay as drafts.'], 422);
        }

        // One run per company at a time; a second click re-attaches to it.
        $active = \App\Models\InvoiceBulkSubmission::activeFor($companyId);
        if ($active && !$active->isStale()) {
            return response()->json([
                'status' => 'already_running',
                'message' => 'A bulk submit is already running for your company.',
                'batch_key' => (string) $active->id,
                'batch' => $active->toStatusArray(),
            ], 409);
        }
        if ($active) {
            // Active on paper but nothing has moved for a long time (queue worker
            // down). Close it off rather than locking the shop out of new runs.
            $active->update(['state' => 'stalled', 'completed_at' => now()]);
            \Illuminate\Support\Facades\Log::warning("Bulk submit: batch #{$active->id} marked stalled — no progress since " . optional($active->last_progress_at)->toDateTimeString());
        }

        $query = Invoice::where('company_id', $companyId)
            ->where('status', $status)
            ->where('is_fbr_processing', false)
            ->whereNull('fbr_invoice_number');
        if (!$selectAll) {
            $query->whereIn('id', $ids);
        }

        // Freeze the run to what exists right now: invoices created during a
        // multi-hour run must not be swept into it.
        $maxInvoiceId = (int) (clone $query)->max('id');
        $total = (int) (clone $query)->count();

        if ($total === 0) {
            return response()->json(['status' => 'error', 'message' => "No submittable {$noun} invoices in your selection."], 422);
        }

        $batch = \App\Models\InvoiceBulkSubmission::create([
            'company_id' => $companyId,
            'user_id' => auth()->id(),
            'target_status' => $status,
            'scope' => $selectAll ? 'all' : 'selected',
            'state' => 'queued',
            'invoice_ids' => $selectAll ? null : array_values(array_map('intval', $ids)),
            'max_invoice_id' => $maxInvoiceId,
            'total' => $total,
            'started_at' => now(),
            'last_progress_at' => now(),
        ]);

        // Two clicks can clear the active-run check in the same instant. The
        // older row wins, so a company can never have two runs racing over the
        // same drafts (the per-invoice lock would make the loser mostly skips).
        $older = \App\Models\InvoiceBulkSubmission::where('company_id', $companyId)
            ->whereIn('state', \App\Models\InvoiceBulkSubmission::ACTIVE_STATES)
            ->where('id', '<', $batch->id)
            ->latest('id')
            ->first();
        if ($older) {
            $batch->update(['state' => 'cancelled', 'completed_at' => now(), 'acknowledged_at' => now()]);

            return response()->json([
                'status' => 'already_running',
                'message' => 'A bulk submit is already running for your company.',
                'batch_key' => (string) $older->id,
                'batch' => $older->toStatusArray(),
            ], 409);
        }

        \App\Jobs\SeedBulkSubmitBatchJob::dispatch($batch->id);

        AuditLogService::log('invoice_bulk_submit_started', 'Invoice', null, null, [
            'batch_id' => $batch->id,
            'scope' => $batch->scope,
            'target_status' => $status,
            'count' => $total,
        ]);

        return response()->json([
            'status' => 'queued',
            'batch_key' => (string) $batch->id,
            'total' => $total,
            'batch' => $batch->fresh()->toStatusArray(),
        ]);
    }

    /**
     * Progress of a bulk run, polled by the list page.
     *
     * With no batch_key this answers the question a returning shop actually
     * has: is something running for my company right now — and if not, did the
     * last run finish while I was away?
     */
    public function bulkSubmitStatus(Request $request)
    {
        $companyId = app('currentCompanyId');
        $key = (int) $request->query('batch_key', 0);

        $batch = $key > 0
            ? \App\Models\InvoiceBulkSubmission::where('company_id', $companyId)->find($key)
            : null;

        $batch = $batch
            ?: \App\Models\InvoiceBulkSubmission::activeFor($companyId)
            ?: \App\Models\InvoiceBulkSubmission::unseenFinishedFor($companyId);

        if (!$batch) {
            if ($key <= 0) {
                // An empty discovery probe is normal on a company's first invoice.
                // Explicit missing/foreign batch identifiers still return 404.
                return response()->json(['status' => 'ok', 'batch_key' => null, 'batch' => null]);
            }
            return response()->json(['status' => 'not_found'], 404);
        }

        // Nothing has processed for a long time: the worker is gone. Close the
        // run here, or the page keeps showing "running" forever and the shop
        // can never reach the button that would start a fresh one.
        if ($batch->isStale()) {
            $batch->update(['state' => 'stalled', 'completed_at' => now()]);
            Log::warning("Bulk submit: batch #{$batch->id} closed as stalled — no progress since " . optional($batch->last_progress_at)->toDateTimeString());
        }

        return response()->json([
            'status' => 'ok',
            'batch_key' => (string) $batch->id,
            'batch' => $batch->toStatusArray(),
        ]);
    }

    /**
     * Stop a running bulk submit. Invoices already handed to FBR are left
     * alone — only the queued remainder is skipped, so nothing is half-sent.
     */
    public function bulkSubmitCancel(Request $request)
    {
        $companyId = app('currentCompanyId');
        $batch = \App\Models\InvoiceBulkSubmission::activeFor($companyId);

        if (!$batch) {
            return response()->json(['status' => 'error', 'message' => 'No bulk submit is running.'], 404);
        }

        $batch->update(['cancel_requested' => true]);

        AuditLogService::log('invoice_bulk_submit_cancelled', 'Invoice', null, null, [
            'batch_id' => $batch->id,
            'done' => $batch->done,
            'total' => $batch->total,
        ]);

        return response()->json(['status' => 'ok', 'batch' => $batch->fresh()->toStatusArray()]);
    }

    /** Shop has seen the finished summary — stop greeting them with it. */
    public function bulkSubmitAcknowledge(Request $request)
    {
        $companyId = app('currentCompanyId');
        $batch = \App\Models\InvoiceBulkSubmission::unseenFinishedFor($companyId);

        if ($batch) {
            $batch->update(['acknowledged_at' => now()]);
        }

        return response()->json(['status' => 'ok']);
    }

    public function submit(Request $request, Invoice $invoice)
    {
        if (in_array($invoice->status, ['locked', 'pending_verification']) || $invoice->is_fbr_processing) {
            $msg = match(true) {
                $invoice->status === 'locked' => 'Invoice already locked and submitted to FBR.',
                $invoice->status === 'pending_verification' => 'Invoice is pending FBR verification. Please wait.',
                $invoice->is_fbr_processing => 'Invoice is currently being processed. Please wait.',
                default => 'Invoice cannot be submitted.',
            };
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        $companyId = $invoice->company_id;
        $subscription = Subscription::where('company_id', $companyId)
            ->where('active', true)
            ->with('pricingPlan')
            ->first();

        if ($subscription && $subscription->isExpired()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Subscription expired', 'error_details' => 'Your subscription has expired.'], 422);
            }
            return redirect('/invoices')->with('error', 'Your subscription has expired.');
        }

        if ($subscription && $subscription->trial_ends_at && $subscription->isTrialExpired()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Trial ended', 'error_details' => 'Your trial period has ended.'], 422);
            }
            return redirect('/invoices')->with('error', 'Your trial period has ended.');
        }

        $mode = $request->input('mode', 'smart');
        $fbrEnvironment = $request->input('fbr_environment');
        $invoice->load('items', 'company');
        // Only an administrator may choose an endpoint; employees always use
        // the company's configured environment. The chosen value is frozen by
        // the canonical reservation and reused for payload, POST and portal
        // confirmation.
        if (!in_array(auth()->user()->role, ['company_admin', 'super_admin'], true)
            || !in_array($fbrEnvironment, ['sandbox', 'production'], true)) {
            $fbrEnvironment = $invoice->company?->fbr_environment;
        }
        $fbrEnvironment = in_array($fbrEnvironment, ['sandbox', 'production'], true)
            ? $fbrEnvironment
            : 'sandbox';

        if (!empty($invoice->fbr_invoice_number)) {
            $msg = 'Invoice already has FBR number: ' . $invoice->fbr_invoice_number . '. Cannot resubmit.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Already submitted', 'error_details' => $msg], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($invoice->status === 'pending_verification') {
            $msg = 'Invoice is pending FBR verification. Please check FBR portal first.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Pending verification', 'error_details' => $msg], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($invoice->status === 'locked') {
            $msg = 'Invoice is already locked. Cannot resubmit.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Already locked', 'error_details' => $msg], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($discountError = DiInvoiceMath::discountSubmissionError($invoice)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => $discountError, 'error_details' => $discountError], 422);
            }

            return redirect('/invoice/' . $invoice->id)->with('error', $discountError);
        }

        $itemsForValidation = $invoice->items->map(function ($item) {
            return [
                'schedule_type' => $item->schedule_type ?? 'standard',
                'tax_rate' => $item->tax_rate,
                'sro_schedule_no' => $item->sro_schedule_no,
                'serial_no' => $item->serial_no,
                'mrp' => $item->mrp,
                'price' => $item->price,
                'discount' => $item->discount,
                'quantity' => $item->quantity,
                'tax' => $item->tax,
            ];
        })->toArray();

        $company = \App\Models\Company::find($invoice->company_id);
        $standardTaxRate = $company ? $company->getStandardTaxRateValue() : 18.0;
        $submissionCheck = ScheduleEngine::validateForSubmission($itemsForValidation, $standardTaxRate);
        if (!$submissionCheck['valid']) {
            $errorHtml = $submissionCheck['message'] . ' ' . implode(' | ', $submissionCheck['errors']);
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Validation failed', 'error_details' => $errorHtml], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $errorHtml);
        }

        $riskAnalysis = RiskIntelligenceEngine::analyzeForPreSubmission($invoice);
        $isInternalCompany = $invoice->company && $invoice->company->is_internal_account;

        if ($riskAnalysis['should_block'] && !$isInternalCompany) {
            $riskMessages = array_map(fn($r) => $r['message'], $riskAnalysis['risks']);
            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'intelligence_warning', [
                'risk_score' => $riskAnalysis['risk_score'],
                'risk_level' => $riskAnalysis['risk_level'],
                'risks' => $riskMessages,
                'note' => 'Proceeding with submission despite risk warning',
            ]);
        }

        IntelligenceProcessingJob::dispatch($invoice->id);

        if ($mode === 'direct_mis') {
            if (!in_array(auth()->user()->role, ['company_admin', 'super_admin'])) {
                return redirect('/invoice/' . $invoice->id)->with('error', 'Only company admins can use Direct MIS mode.');
            }

            $request->validate(['override_reason' => 'required|string|min:10|max:500']);

            $claimed = DiFiscalSubmissionState::reserve($invoice->id, 'direct_mis', $fbrEnvironment);
            $locked = $claimed && DB::transaction(function () use ($claimed, $request) {
                \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$claimed->company_id);
                $lockedInvoice = Invoice::whereKey($claimed->id)->lockForUpdate()->first();
                if (!$lockedInvoice || !$lockedInvoice->is_fbr_processing) {
                    return false;
                }
                $lockedInvoice->override_reason = $request->override_reason;
                $lockedInvoice->override_by = auth()->id();
                $lockedInvoice->save();
                return true;
            });

            if (!$locked) {
                $lockMsg = 'Invoice is no longer in a submittable state. It may have been submitted by another request.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => 'error', 'message' => 'Lock failed', 'error_details' => $lockMsg], 409);
                }
                return redirect('/invoice/' . $invoice->id)->with('error', $lockMsg);
            }

            \App\Models\OverrideLog::create([
                'invoice_id' => $invoice->id,
                'company_id' => $invoice->company_id,
                'user_id' => auth()->id(),
                'action' => 'direct_mis_submission',
                'reason' => $request->override_reason,
                'metadata' => ['submission_mode' => 'direct_mis', 'user_role' => auth()->user()->role],
                'ip_address' => $request->ip(),
            ]);

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'override_submitted', [
                'mode' => 'direct_mis',
                'override_reason' => $request->override_reason,
                'override_by' => auth()->user()->name,
            ], request()->ip());

            AuditLogService::log('invoice_submitted', 'Invoice', $invoice->id, null, [
                'mode' => 'direct_mis',
                'override_reason' => $request->override_reason,
            ]);

            if ($invoice->buyer_ntn) {
                $vendorResult = VendorRiskEngine::calculateVendorScore($invoice->company_id, $invoice->buyer_ntn);
                VendorRiskEngine::persistVendorProfile($invoice->company_id, $invoice->buyer_ntn, $invoice->buyer_name, $vendorResult);
            }

            $invoice = $claimed->fresh();
            $result = $this->submitToFbrSync($invoice, $fbrEnvironment);

            if ($result['status'] === 'success') {
                $fbrNum = $result['fbr_invoice_number'] ?? '';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'status' => 'success',
                        'invoice_id' => $invoice->id,
                        'fbr_invoice_number' => $fbrNum,
                        'fiscal_submission_environment' => $invoice->fiscal_submission_environment,
                        'pdf_url' => '/invoice/' . $invoice->id . '/pdf',
                        'execution_ms' => $result['execution_ms'],
                        'message' => 'Invoice submitted via Direct MIS mode',
                    ]);
                }
                return redirect('/invoice/' . $invoice->id)->with('success', 'FBR submission successful! Invoice Number: ' . $fbrNum . ' (' . $result['execution_ms'] . 'ms)');
            }

            if ($result['status'] === 'pending_verification') {
                $warningMsg = 'FBR returned an ambiguous response. Please verify on FBR portal.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'status' => 'pending_verification',
                        'invoice_id' => $invoice->id,
                        'message' => $warningMsg,
                    ]);
                }
                return redirect('/invoice/' . $invoice->id)->with('warning', $warningMsg);
            }

            $errorMsg = 'FBR Direct MIS submission failed';
            if (!empty($result['errors'])) {
                $errorMsg .= ': ' . implode(' | ', array_slice($result['errors'], 0, 3));
            }
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'invoice_id' => $invoice->id,
                    'message' => 'FBR submission failed',
                    'error_details' => $errorMsg,
                ], 422);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $errorMsg);
        }

        $scoreResult = HybridComplianceScorer::score($invoice);

        if ($scoreResult['risk_level'] === 'CRITICAL') {
            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'compliance_warning', [
                'reason' => 'CRITICAL risk level (proceeding with submission)',
                'score' => $scoreResult['final_score'],
                'rule_flags' => $scoreResult['rule_result']['flags'],
            ]);
        }

        $claimed = DiFiscalSubmissionState::reserve($invoice->id, 'smart', $fbrEnvironment);
        $locked = $claimed !== null;

        if (!$locked) {
            $lockMsg = 'Invoice is no longer in a submittable state. It may have been submitted by another request.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => 'error', 'message' => 'Lock failed', 'error_details' => $lockMsg], 409);
            }
            return redirect('/invoice/' . $invoice->id)->with('error', $lockMsg);
        }

        $invoice = $claimed;

        InvoiceActivityService::log($invoice->id, $invoice->company_id, 'submitted', [
            'mode' => 'smart',
            'compliance_score' => $scoreResult['final_score'],
            'risk_level' => $scoreResult['risk_level'],
        ], request()->ip());

        AuditLogService::log('invoice_submitted', 'Invoice', $invoice->id, null, [
            'mode' => 'smart',
            'compliance_score' => $scoreResult['final_score'],
            'risk_level' => $scoreResult['risk_level'],
        ]);

        if ($invoice->buyer_ntn) {
            $vendorResult = VendorRiskEngine::calculateVendorScore($invoice->company_id, $invoice->buyer_ntn);
            VendorRiskEngine::persistVendorProfile($invoice->company_id, $invoice->buyer_ntn, $invoice->buyer_name, $vendorResult);
        }

        $result = $this->submitToFbrSync($invoice, $fbrEnvironment);

        if ($result['status'] === 'success') {
            $fbrNum = $result['fbr_invoice_number'] ?? '';
            $successMsg = 'FBR submission successful! Invoice Number: ' . $fbrNum . ' (Score: ' . $scoreResult['final_score'] . ', ' . $result['execution_ms'] . 'ms)';

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'invoice_id' => $invoice->id,
                    'fbr_invoice_number' => $fbrNum,
                    'fiscal_submission_environment' => $invoice->fiscal_submission_environment,
                    'pdf_url' => '/invoice/' . $invoice->id . '/pdf',
                    'execution_ms' => $result['execution_ms'],
                    'compliance_score' => $scoreResult['final_score'],
                    'message' => 'Invoice successfully submitted to FBR',
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('success', $successMsg);
        }

        if ($result['status'] === 'pending_verification') {
            $warningMsg = 'FBR returned an ambiguous response (' . $result['execution_ms'] . 'ms). Please verify on FBR portal and confirm.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'pending_verification',
                    'invoice_id' => $invoice->id,
                    'message' => $warningMsg,
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('warning', $warningMsg);
        }

        $errorMsg = 'FBR submission failed';
        if (!empty($result['errors'])) {
            $errorMsg .= ': ' . implode(' | ', array_slice($result['errors'], 0, 3));
        }
        $errorMsg .= ' (' . $result['execution_ms'] . 'ms)';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'error',
                'invoice_id' => $invoice->id,
                'message' => 'FBR submission failed',
                'error_details' => $errorMsg,
            ], 422);
        }
        return redirect('/invoice/' . $invoice->id)->with('error', $errorMsg);
    }

    public function retry(Request $request, Invoice $invoice)
    {
        // Historical route alias. Keep all retry/endpoint selection and
        // ambiguous-outcome handling in one canonical controller path.
        return $this->resubmitToFbr($request, $invoice);

        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            abort(403);
        }

        $jsonResponse = $request->expectsJson() || $request->ajax();

        if (!in_array($invoice->status, ['draft', 'failed'])) {
            $msg = 'Only draft or failed invoices can be retried.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($invoice->is_fbr_processing) {
            $msg = 'Invoice is currently being processed. Please wait.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        $dispatched = \DB::transaction(function () use ($invoice) {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
            $locked = Invoice::where('id', $invoice->id)->lockForUpdate()->first();
            if (!in_array($locked->status, ['draft', 'failed']) || $locked->is_fbr_processing) {
                return false;
            }
            $locked->status = 'draft';
            $locked->is_fbr_processing = true;
            $locked->fbr_status = 'pending';
            $locked->submitted_at = now();
            $locked->save();
            return true;
        });

        if (!$dispatched) {
            $msg = 'Invoice status changed. Cannot retry.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        $invoice->refresh();

        InvoiceActivityService::log($invoice->id, $invoice->company_id, 'retry_submitted', [
            'retried_by' => auth()->user()->name,
        ], request()->ip());

        AuditLogService::log('invoice_retry', 'Invoice', $invoice->id, null, [
            'retried_by' => auth()->user()->name,
        ]);

        $result = $this->submitToFbrSync($invoice);
        $jsonResponse = $request->expectsJson() || $request->ajax();

        if ($result['status'] === 'success') {
            $fbrNum = $result['fbr_invoice_number'] ?? '';
            if ($jsonResponse) {
                return response()->json([
                    'status' => 'success',
                    'invoice_id' => $invoice->id,
                    'fbr_invoice_number' => $fbrNum,
                    'fiscal_submission_environment' => $invoice->fiscal_submission_environment,
                    'pdf_url' => '/invoice/' . $invoice->id . '/pdf',
                    'execution_ms' => $result['execution_ms'],
                    'message' => 'Invoice successfully submitted to FBR',
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('success', 'FBR retry successful! Invoice Number: ' . $fbrNum . ' (' . $result['execution_ms'] . 'ms)');
        }

        if ($result['status'] === 'pending_verification') {
            $warningMsg = 'FBR returned an ambiguous response. Please verify on FBR portal.';
            if ($jsonResponse) {
                return response()->json([
                    'status' => 'pending_verification',
                    'invoice_id' => $invoice->id,
                    'message' => $warningMsg,
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('warning', $warningMsg);
        }

        $errorMsg = 'FBR retry failed';
        if (!empty($result['errors'])) {
            $errorMsg .= ': ' . implode(' | ', array_slice($result['errors'], 0, 3));
        }
        if ($jsonResponse) {
            return response()->json([
                'status' => 'error',
                'invoice_id' => $invoice->id,
                'message' => 'FBR retry failed',
                'error_details' => $errorMsg,
            ], 422);
        }
        return redirect('/invoice/' . $invoice->id)->with('error', $errorMsg);
    }

    public function resubmitToFbr(Request $request, Invoice $invoice)
    {
        $user = auth()->user();
        if (!in_array($user->role, ['company_admin', 'super_admin'])) {
            abort(403);
        }

        if ($user->role !== 'super_admin') {
            $companyId = app('currentCompanyId');
            if ($invoice->company_id !== $companyId) {
                abort(403);
            }
        }

        $jsonResponse = $request->expectsJson() || $request->ajax();

        if ($invoice->status === 'locked') {
            $msg = 'Invoice already submitted to FBR' . (!empty($invoice->fbr_invoice_number) ? ' with number: ' . $invoice->fbr_invoice_number : '') . '. Cannot resubmit.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($invoice->status === 'pending_verification') {
            $msg = 'Invoice is pending FBR verification. Please check FBR portal first before resubmitting.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if (!in_array($invoice->status, ['draft', 'failed'])) {
            $msg = 'Invoice cannot be submitted in current status.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($invoice->is_fbr_processing) {
            $msg = 'Invoice is currently being processed. Please wait.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if (!empty($invoice->fbr_invoice_number)) {
            $msg = 'Invoice already has FBR number: ' . $invoice->fbr_invoice_number . '. Cannot resubmit.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        $environment = in_array($invoice->company?->fbr_environment, ['sandbox', 'production'], true)
            ? $invoice->company->fbr_environment
            : 'sandbox';
        if ($discountError = DiInvoiceMath::discountSubmissionError($invoice)) {
            if ($jsonResponse) {
                return response()->json(['status' => 'error', 'message' => $discountError, 'error_details' => $discountError], 422);
            }

            return redirect('/invoice/' . $invoice->id)->with('error', $discountError);
        }

        $claimed = DiFiscalSubmissionState::reserve($invoice->id, 'resubmit', $environment);
        $locked = $claimed !== null;

        if (!$locked) {
            $msg = 'Invoice is no longer in a submittable state.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        $invoice = $claimed;
        try {
            // Keep the legacy resubmit endpoint on the same canonical state
            // machine as panel/API/bulk submissions.  It must not have a
            // second success/pending implementation with different evidence
            // or provenance semantics.
            $response = $this->submitToFbrSync($invoice);
        } catch (\Exception $e) {
            DiFiscalSubmissionState::verificationRequired(
                $invoice,
                $invoice->company?->fbr_environment ?? 'sandbox',
                'legacy_resubmit_callback_loss'
            );
            $invoice->save();
            Log::error('FBR resubmit outcome unknown', ['invoice_id' => $invoice->id, 'exception_class' => get_class($e)]);
            $msg = 'FBR submission outcome is unknown. Verify it on the FBR portal before retrying.';
            if ($jsonResponse) return response()->json(['status' => 'error', 'message' => $msg, 'error_details' => $msg], 422);
            return redirect('/invoice/' . $invoice->id)->with('error', $msg);
        }

        if ($response['status'] === 'success') {
            $invoice = $invoice->fresh();
            $fbrNum = $invoice->fbr_invoice_number;

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'resubmitted_success', [
                'fbr_invoice_number' => $fbrNum,
                'environment' => $invoice->fbr_status,
            ], request()->ip());

            AuditLogService::log('invoice_resubmitted', 'Invoice', $invoice->id, null, [
                'fbr_invoice_number' => $fbrNum,
                'environment' => $invoice->fbr_status,
            ]);

            \App\Services\ComplianceScoreService::recalculate($invoice->company_id);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'invoice_id' => $invoice->id,
                    'fbr_invoice_number' => $fbrNum,
                    'fiscal_submission_environment' => $invoice->fiscal_submission_environment,
                    'pdf_url' => '/invoice/' . $invoice->id . '/pdf',
                    'message' => 'Invoice successfully submitted to FBR',
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('success', 'FBR submission successful! Invoice Number: ' . $fbrNum);
        }

        if ($response['status'] === 'pending_verification') {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'pending_verification',
                    'invoice_id' => $invoice->id,
                    'message' => 'FBR response was ambiguous. Invoice marked for manual verification. Check FBR portal.',
                ]);
            }
            return redirect('/invoice/' . $invoice->id)->with('warning', 'FBR response was ambiguous. Invoice marked for manual verification. Check FBR portal.');
        }

        if ($response['status'] === 'simulated') {
            $msg = 'Demo response recorded. No regulator acceptance was requested or recorded.';
            if ($jsonResponse) return response()->json(['status' => 'simulated', 'invoice_id' => $invoice->id, 'message' => $msg], 200);
            return redirect('/invoice/' . $invoice->id)->with('warning', $msg);
        }

        $errors = $response['errors'] ?? [];
        $failureType = $response['failure_type'] ?? 'unknown';
        $errorMsg = 'FBR submission failed (' . $failureType . ')';
        if (!empty($errors)) {
            $errorMsg .= ': ' . implode(' | ', array_slice($errors, 0, 5));
        }

        InvoiceActivityService::log($invoice->id, $invoice->company_id, 'resubmit_failed', [
            'failure_type' => $failureType,
            'errors' => $errors,
            'environment' => $invoice->fbr_status,
        ], request()->ip());

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'error',
                'invoice_id' => $invoice->id,
                'message' => 'FBR submission failed',
                'error_details' => $errorMsg,
            ], 422);
        }
        return redirect('/invoice/' . $invoice->id)->with('error', $errorMsg);
    }

    public function confirmFbrStatus(Request $request, Invoice $invoice)
    {
        $user = auth()->user();
        if (!in_array($user->role, ['company_admin', 'super_admin'])) {
            abort(403);
        }

        if ($user->role !== 'super_admin') {
            $companyId = app('currentCompanyId');
            if ($invoice->company_id !== $companyId) {
                abort(403);
            }
        }

        if ($invoice->status !== 'pending_verification') {
            return redirect('/invoice/' . $invoice->id)->with('error', 'This invoice is not pending verification.');
        }

        $action = $request->input('action');

        if ($action === 'confirm') {
            // A manual portal check is privileged fiscal evidence. A bare
            // click, or a claim without the regulator-issued reference, must
            // never convert an unknown transport result into a locked invoice.
            $request->validate([
                'fbr_invoice_number' => 'required|string|min:5|max:100',
                'verification_reason' => 'required|string|min:10|max:500',
            ]);
            $fbrInvoiceNumber = trim((string) $request->input('fbr_invoice_number'));
            $confirmed = DB::transaction(function () use ($invoice, $fbrInvoiceNumber, $request, $user) {
                \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
                $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->first();
                if (!$locked || $locked->status !== 'pending_verification') {
                    return null;
                }
                // Confirmation must preserve the environment selected for the
                // attempted endpoint. Do not relabel an old sandbox attempt as
                // production merely because the company setting changed later.
                $environment = $locked->fiscal_submission_environment;
                if (!in_array($environment, ['sandbox', 'production'], true)) {
                    return null;
                }
                $company = $locked->company;
                DiFiscalSubmissionState::accepted($locked, $fbrInvoiceNumber, $environment, 'manual_portal_confirmation');
                $locked->qr_data = json_encode([
                    'sellerNTNCNIC' => preg_replace('/[^0-9]/', '', $company->fbr_registration_no ?: ($company->ntn ?? '')),
                    'fbr_invoice_number' => $fbrInvoiceNumber,
                    'invoiceDate' => $locked->invoice_date ?? $locked->created_at->format('Y-m-d'),
                    'totalValues' => $locked->total_amount,
                ]);
                $locked->integrity_hash = IntegrityHashService::generate($locked);
                \App\Services\DiInvoiceInventory::saveAccepted($locked);
                $this->createLedgerEntry($locked);
                \App\Models\OverrideLog::create([
                    'invoice_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'user_id' => $user->id,
                    'action' => 'manual_fiscal_acceptance_confirmation',
                    'reason' => $request->input('verification_reason'),
                    'metadata' => ['environment' => $environment, 'reference_sha256' => hash('sha256', $fbrInvoiceNumber)],
                    'ip_address' => $request->ip(),
                ]);
                AuditLogService::log('invoice_manually_confirmed', 'Invoice', $locked->id, null, [
                    'fbr_invoice_number' => $fbrInvoiceNumber,
                    'environment' => $environment,
                ]);
                return [$locked, $environment];
            });
            if (!$confirmed) {
                return redirect('/invoice/' . $invoice->id)->with('error', 'This pending attempt has no recorded sandbox/production endpoint. Do not confirm it; reconcile it with FBR support.');
            }
            [$invoice, $environment] = $confirmed;

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'manually_confirmed', [
                'action' => 'confirmed_on_fbr_portal',
                'fbr_invoice_number' => $fbrInvoiceNumber,
                'verification_reason' => $request->input('verification_reason'),
            ], request()->ip());

            $msg = 'Invoice confirmed as submitted to FBR. Status updated to Locked.';
            if ($fbrInvoiceNumber) {
                $msg .= ' FBR Invoice #: ' . $fbrInvoiceNumber;
            }
            return redirect('/invoice/' . $invoice->id)->with('success', $msg);
        }

        if ($action === 'reject') {
            $request->validate(['verification_reason' => 'required|string|min:10|max:500']);
            $rejected = DB::transaction(function () use ($invoice) {
                \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
                $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->first();
                if (!$locked || $locked->status !== 'pending_verification') {
                    return null;
                }
                $locked->status = 'draft';
                $locked->fbr_status = null;
                $locked->fbr_invoice_number = null;
                $locked->fbr_invoice_id = null;
                $locked->fbr_submission_hash = null;
                $locked->submitted_at = null;
                if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'fiscal_submission_state')) {
                    $locked->fiscal_submission_state = DiFiscalSubmissionState::DRAFT;
                    $locked->fiscal_submission_provenance = 'manual_portal_not_found';
                    $locked->fiscal_lease_expires_at = null;
                }
                $locked->save();
                return $locked;
            });
            if (!$rejected) {
                return redirect('/invoice/' . $invoice->id)->with('error', 'The invoice changed before rejection. Reload and verify it again.');
            }
            $invoice = $rejected;

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'verification_rejected', [
                'action' => 'not_found_on_fbr_portal',
                'verification_reason' => $request->input('verification_reason'),
            ], request()->ip());

            AuditLogService::log('invoice_verification_rejected', 'Invoice', $invoice->id, null, [
                'reason_recorded' => true,
            ]);

            return redirect('/invoice/' . $invoice->id)->with('success', 'Invoice reset to Draft. You can edit and resubmit.');
        }

        return redirect('/invoice/' . $invoice->id)->with('error', 'Invalid action.');
    }

    public function updateFbrNumber(Request $request, Invoice $invoice)
    {
        $user = auth()->user();
        if (!in_array($user->role, ['company_admin', 'super_admin'])) {
            abort(403);
        }

        if ($user->role !== 'super_admin') {
            $companyId = app('currentCompanyId');
            if ($invoice->company_id !== $companyId) {
                abort(403);
            }
        }

        if ($invoice->status !== 'pending_verification' && $user->role !== 'super_admin') {
            return redirect('/invoice/' . $invoice->id)->with('error', 'Only a pending-verification invoice can receive a manual FBR reference.');
        }

        $request->validate([
            'fbr_invoice_number' => 'required|string|min:5|max:100',
            'override_reason' => 'required|string|min:10|max:500',
        ]);

        $newNumber = $request->input('fbr_invoice_number');

        $existingInvoice = Invoice::where('fbr_invoice_number', $newNumber)
            ->where('id', '!=', $invoice->id)
            ->first();

        if ($existingInvoice) {
            return redirect('/invoice/' . $invoice->id)->with('error', 'This FBR Invoice Number is already assigned to Invoice #' . $existingInvoice->internal_invoice_number . '. Each invoice must have a unique FBR number.');
        }

        try {
            $overrideEvidence = null;
            $invoice = DB::transaction(function () use ($invoice, $newNumber, $user, $request, &$overrideEvidence) {
                \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
                $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                $isPending = $locked->status === 'pending_verification';
                $isLockedCorrection = $user->role === 'super_admin' && $locked->status === 'locked';
                if (!$isPending && !$isLockedCorrection) {
                    throw new \RuntimeException('Only a pending attempt or an existing locked fiscal record can be corrected.');
                }
                $oldNumber = $locked->fbr_invoice_number;
                $company = $locked->company;
                $environment = $locked->fiscal_submission_environment;
                if (!in_array($environment, ['sandbox', 'production'], true)) {
                    throw new \RuntimeException('The fiscal attempt has no frozen endpoint environment.');
                }
                DiFiscalSubmissionState::accepted($locked, $newNumber, $environment, 'privileged_manual_reference_override');
                $locked->qr_data = json_encode([
                    'sellerNTNCNIC' => preg_replace('/[^0-9]/', '', $company->fbr_registration_no ?: ($company->ntn ?? '')),
                    'fbr_invoice_number' => $newNumber,
                    'invoiceDate' => $locked->invoice_date ?? $locked->created_at->format('Y-m-d'),
                    'totalValues' => $locked->total_amount,
                ]);
                $locked->integrity_hash = IntegrityHashService::generate($locked);
                \App\Services\DiInvoiceInventory::saveAccepted($locked);
                $this->createLedgerEntry($locked);
                $overrideEvidence = [
                    'old_reference_sha256' => hash('sha256', (string) $oldNumber),
                    'new_reference_sha256' => hash('sha256', $newNumber),
                ];
                \App\Models\OverrideLog::create([
                    'invoice_id' => $locked->id,
                    'company_id' => $locked->company_id,
                    'user_id' => $user->id,
                    'action' => 'privileged_fiscal_reference_override',
                    'reason' => $request->input('override_reason'),
                    'metadata' => $overrideEvidence,
                    'ip_address' => $request->ip(),
                ]);
                AuditLogService::log('fbr_number_updated', 'Invoice', $locked->id, null, [
                    'old_reference_sha256' => $overrideEvidence['old_reference_sha256'],
                    'new_reference_sha256' => $overrideEvidence['new_reference_sha256'],
                    'updated_by_user_id' => $user->id,
                    'environment' => $environment,
                ]);
                return $locked;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return redirect('/invoice/' . $invoice->id)->with('error', 'This FBR Invoice Number is already in use. Please enter a unique number.');
        } catch (\Exception $e) {
            \Log::error('FBR number update failed', ['invoice_id' => $invoice->id, 'error' => $e->getMessage()]);
            return redirect('/invoice/' . $invoice->id)->with('error', 'Failed to update FBR number. Please try again.');
        }

        InvoiceActivityService::log($invoice->id, $invoice->company_id, 'fbr_number_updated', [
            'old_reference_sha256' => $overrideEvidence['old_reference_sha256'],
            'new_reference_sha256' => $overrideEvidence['new_reference_sha256'],
            'reason_recorded' => true,
        ], request()->ip());

        return redirect('/invoice/' . $invoice->id)->with('success', 'FBR Invoice Number updated: ' . $newNumber);
    }

    public function verifyIntegrity(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }

        $invoice->load('items');
        $status = IntegrityHashService::verificationStatus($invoice);
        if ($status === 'verified_current') return back()->with('success', 'Current invoice proof verified, including original selling-unit evidence.');
        if (str_starts_with($status, 'verified_legacy_')) return back()->with('success', 'Original legacy invoice proof verified. Coverage follows the original proof version; newer fields were not covered.');
        if ($status === 'missing') return back()->with('error', 'No original integrity proof is available. An editing lock is not verification evidence.');
        return back()->with('error', 'Integrity check FAILED. Stored invoice data differs from its original proof. No evidence was rewritten.');
    }

    private function buildPdfData(Invoice $invoice): array
    {
        // Extracted to InvoicePdfService (shared with share links, buyer
        // email attachments and the FBR Audit Pack builder). The ?wht_rate=
        // query fallback is preserved.
        $q = request()->query('wht_rate');
        return \App\Services\InvoicePdfService::buildData($invoice, is_numeric($q) ? floatval($q) : null);
    }

    public function pdf(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }

        $data = $this->buildPdfData($invoice);
        $pdf = \App\Services\InvoicePdfService::make('invoice.pdf-bw', $data);
        $pdf->setPaper('A4', 'portrait');
        $filename = 'invoice-' . ($invoice->fbr_invoice_number ?? $invoice->internal_invoice_number ?? $invoice->invoice_number ?? $invoice->id) . '.pdf';

        return $pdf->stream($filename)->header('X-Frame-Options', 'SAMEORIGIN');
    }

    public function pdfBwPreview(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }

        $data = $this->buildPdfData($invoice);
        $pdf = \App\Services\InvoicePdfService::make('invoice.pdf-bw', $data);
        $pdf->setPaper('A4', 'portrait');
        $filename = 'invoice-bw-preview-' . ($invoice->fbr_invoice_number ?? $invoice->internal_invoice_number ?? $invoice->invoice_number ?? $invoice->id) . '.pdf';

        return $pdf->stream($filename)->header('X-Frame-Options', 'SAMEORIGIN');
    }

    public function download(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }

        $data = $this->buildPdfData($invoice);
        $pdf = \App\Services\InvoicePdfService::make('invoice.pdf-bw', $data);
        $pdf->setPaper('A4', 'portrait');
        $filename = 'invoice-' . ($invoice->fbr_invoice_number ?? $invoice->internal_invoice_number ?? $invoice->invoice_number ?? $invoice->id) . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Bulk download all invoices in a date range (or month) as a single ZIP of PDFs.
     * Accepts: from=YYYY-MM-DD & to=YYYY-MM-DD  OR  month=YYYY-MM
     * Optional: fbr_status, doc_type, status (default: locked + pending_verification)
     */
    public function bulkDownloadPdf(Request $request)
    {
        @set_time_limit(600);
        @ini_set('memory_limit', '1024M');

        $companyId = app('currentCompanyId');

        $from = $request->get('from') ?: $request->get('date_from');
        $to   = $request->get('to')   ?: $request->get('date_to');
        $month = $request->get('month');
        $all = $request->boolean('all');

        if ($month && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $from = $month . '-01';
            $to   = date('Y-m-t', strtotime($from));
        }

        // Validate date format only if provided (no longer required — empty = no date filter)
        $hasFrom = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from);
        $hasTo   = $to   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to);
        if ($hasFrom && $hasTo && strtotime($from) > strtotime($to)) {
            return back()->with('error', 'Bulk PDF: "from" date must be on or before "to" date.');
        }

        $query = Invoice::where('company_id', $companyId)
            ->whereIn('status', ['locked', 'pending_verification']);

        // Apply date filter whenever provided — regardless of $all flag.
        // $all only means "no date required + auto-cap to latest 500".
        if (!$all || $hasFrom || $hasTo) {
            if ($hasFrom) $query->whereDate('invoice_date', '>=', $from);
            if ($hasTo)   $query->whereDate('invoice_date', '<=', $to);
        }

        if ($fs = $request->get('fbr_status')) {
            if (in_array($fs, ['production', 'sandbox', 'validated', 'pending', 'failed'])) {
                $query->where('fbr_status', $fs);
            }
        }
        if ($dt = $request->get('doc_type')) {
            if (in_array($dt, ['Sale Invoice', 'Credit Note', 'Debit Note'])) {
                $query->where('document_type', $dt);
            }
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            return back()->with('error', 'Bulk PDF: no completed invoices found for the selected filters.');
        }

        // Batch system: 500 invoices per ZIP. If total > 500 and no explicit batch,
        // show user a list of batch links so they can download all of them in chunks.
        $MAX = 500;
        $batch = max(1, (int) $request->get('batch', 0));
        $totalBatches = (int) ceil($total / $MAX);

        if ($total > $MAX && !$request->has('batch')) {
            // No explicit batch requested → tell user how to grab all of them.
            // Build batch URLs preserving current filter params.
            $params = $request->only(['from','to','date_from','date_to','month','fbr_status','doc_type','all']);
            $batchLinks = [];
            for ($b = 1; $b <= $totalBatches; $b++) {
                $batchLinks[] = [
                    'n'    => $b,
                    'from' => ($b - 1) * $MAX + 1,
                    'to'   => min($b * $MAX, $total),
                    'url'  => route('invoices.bulk-pdf', array_merge($params, ['batch' => $b])),
                ];
            }
            return back()
                ->with('bulk_pdf_batches', [
                    'total'    => $total,
                    'per_zip'  => $MAX,
                    'batches'  => $batchLinks,
                ])
                ->with('error', "Bulk PDF: filter ne {$total} invoices return ki hain. {$totalBatches} ZIP files mein download karein (500 per ZIP).");
        }

        // Order newest first, then offset/limit by batch
        $query = (clone $query)->orderByDesc('invoice_date')->orderByDesc('id');
        if ($total > $MAX) {
            $offset = ($batch - 1) * $MAX;
            $query = $query->offset($offset)->limit($MAX);
        }

        if (!class_exists(\ZipArchive::class)) {
            return back()->with('error', 'Bulk PDF: server is missing the PHP zip extension. Contact your hoster.');
        }

        $tmpDir = storage_path('app/tmp-bulk-pdf');
        if (!is_dir($tmpDir)) @mkdir($tmpDir, 0775, true);
        $rangeBase = ($hasFrom && $hasTo) ? ($from . '_to_' . $to) : ('all-' . date('Ymd'));
        $batchTag  = ($total > $MAX) ? ('-batch' . $batch . 'of' . $totalBatches) : '';
        $rangeTag  = $rangeBase . $batchTag;
        $zipPath = $tmpDir . '/bulk-invoices-' . $companyId . '-' . $rangeTag . '-' . uniqid() . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return back()->with('error', 'Bulk PDF: could not create zip file on server.');
        }

        $invoices = $all ? $query->get() : $query->orderBy('invoice_date')->orderBy('id')->get();
        $failed = [];
        $usedNames = [];

        foreach ($invoices as $invoice) {
            try {
                $data = $this->buildPdfData($invoice);
                $pdf = \App\Services\InvoicePdfService::make('invoice.pdf-bw', $data);
                $pdf->setPaper('A4', 'portrait');

                $base = $invoice->fbr_invoice_number
                    ?: ($invoice->internal_invoice_number
                        ?: ($invoice->invoice_number ?: ('invoice-' . $invoice->id)));
                $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $base);
                $name = $safe . '.pdf';
                $n = 1;
                while (isset($usedNames[$name])) {
                    $name = $safe . '__' . (++$n) . '.pdf';
                }
                $usedNames[$name] = true;

                $zip->addFromString($name, $pdf->output());
            } catch (\Throwable $e) {
                $failed[] = ($invoice->internal_invoice_number ?: $invoice->id) . ': ' . $e->getMessage();
            }
        }

        // Manifest CSV inside the zip
        $manifest = "Internal No,FBR No,Date,Buyer,NTN,Subtotal,Sales Tax,WHT,Total,Status\n";
        foreach ($invoices as $inv) {
            $manifest .= implode(',', [
                '"' . ($inv->internal_invoice_number ?? '') . '"',
                '"' . ($inv->fbr_invoice_number ?? '') . '"',
                '"' . $inv->invoice_date . '"',
                '"' . str_replace('"', '""', $inv->buyer_name ?? '') . '"',
                '"' . ($inv->buyer_ntn ?? '') . '"',
                number_format((float)($inv->total_value_excluding_st ?? ($inv->total_amount - $inv->total_sales_tax)), 2, '.', ''),
                number_format((float)$inv->total_sales_tax, 2, '.', ''),
                number_format((float)$inv->wht_amount, 2, '.', ''),
                number_format((float)$inv->total_amount, 2, '.', ''),
                '"' . $inv->status . '"',
            ]) . "\n";
        }
        $zip->addFromString('_manifest.csv', $manifest);
        if (!empty($failed)) {
            $zip->addFromString('_failed.txt', implode("\n", $failed));
        }

        $zip->close();

        $company = \App\Models\Company::find($companyId);
        $companySlug = $company ? preg_replace('/[^A-Za-z0-9._-]+/', '_', $company->name) : 'company';
        $downloadName = "invoices_{$companySlug}_{$rangeTag}.zip";

        // Load full ZIP into memory string, delete temp file, return as single response.
        // This avoids streaming/chunking truncation seen on php artisan serve / cPanel proxies.
        // Memory: ini_set('memory_limit', '1024M') is set at top of method — safe up to ~500MB ZIPs.
        $content = file_get_contents($zipPath);
        @unlink($zipPath);

        if ($content === false || $content === '') {
            return back()->with('error', 'Bulk PDF: failed to read generated ZIP file.');
        }

        $size = strlen($content);

        // Kill any prior output buffering so headers + binary body go cleanly
        while (ob_get_level() > 0) { @ob_end_clean(); }

        return response($content, 200, [
            'Content-Type'              => 'application/zip',
            'Content-Disposition'       => 'attachment; filename="' . $downloadName . '"',
            'Content-Length'            => (string) $size,
            'Content-Transfer-Encoding' => 'binary',
            'Cache-Control'             => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'                    => 'public',
            'X-Accel-Buffering'         => 'no',
        ]);
    }

    public function updateWht(Request $request, Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) abort(403);

        if ($invoice->status !== 'draft') {
            return redirect()->back()->with('error', 'WHT rate can only be modified on draft invoices.');
        }

        $request->validate([
            'wht_rate' => 'required|numeric|min:0|max:100',
        ]);

        $whtRate = floatval($request->wht_rate);
        [$whtAmount, $netReceivable] = $this->calculateWithholding($invoice, $whtRate);

        $invoice->update([
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'net_receivable' => $netReceivable,
            'wht_locked' => true,
        ]);

        return redirect('/invoice/' . $invoice->id . '/download');
    }

    public function updateWhtAjax(Request $request, Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if ($invoice->wht_locked) {
            return response()->json(['status' => 'error', 'message' => 'WHT rate is already locked on this invoice.'], 422);
        }

        if ($invoice->status === 'pending_verification') {
            return response()->json(['status' => 'error', 'message' => 'Cannot modify WHT while invoice is pending FBR verification.'], 422);
        }

        $request->validate([
            'wht_rate' => 'required|numeric|min:0|max:100',
        ]);

        $whtRate = floatval($request->wht_rate);
        [$whtAmount, $netReceivable] = $this->calculateWithholding($invoice, $whtRate);

        $invoice->update([
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'net_receivable' => $netReceivable,
            'wht_locked' => true,
        ]);

        return response()->json([
            'status' => 'ok',
            'wht_rate' => $whtRate,
            'wht_amount' => $whtAmount,
            'net_receivable' => $netReceivable,
        ]);
    }

    public function correctWhtAjax(Request $request, Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        if (!$invoice->wht_locked) {
            return response()->json(['status' => 'error', 'message' => 'WHT is not locked yet. Use the lock flow first.'], 422);
        }

        if ($invoice->status === 'pending_verification') {
            return response()->json(['status' => 'error', 'message' => 'Cannot modify WHT while invoice is pending FBR verification.'], 422);
        }

        $request->validate([
            'wht_rate' => 'required|numeric|min:0|max:100',
        ]);

        $newRate = floatval($request->wht_rate);
        $oldRate = floatval($invoice->wht_rate);
        $oldAmount = floatval($invoice->wht_amount ?? 0);

        [$whtAmount, $netReceivable] = $this->calculateWithholding($invoice, $newRate);

        try {
            \App\Models\AuditLog::create([
                'company_id' => $companyId,
                'user_id' => auth()->id(),
                'action' => 'wht_rate_corrected',
                'entity_type' => 'invoice',
                'entity_id' => $invoice->id,
                'details' => json_encode([
                    'old_rate' => $oldRate,
                    'new_rate' => $newRate,
                    'old_amount' => $oldAmount,
                    'new_amount' => $whtAmount,
                    'invoice_number' => $invoice->internal_invoice_number ?? $invoice->invoice_number,
                ]),
                'ip_address' => $request->ip(),
                'hash' => hash('sha256', $invoice->id . $oldRate . $newRate . now()->timestamp),
            ]);
        } catch (\Exception $e) {
        }

        $invoice->update([
            'wht_rate' => $newRate,
            'wht_amount' => $whtAmount,
            'net_receivable' => $netReceivable,
        ]);

        return response()->json([
            'status' => 'ok',
            'wht_rate' => $newRate,
            'wht_amount' => $whtAmount,
            'net_receivable' => $netReceivable,
            'message' => 'WHT rate corrected from ' . $oldRate . '% to ' . $newRate . '%',
        ]);
    }

    private function calculateWithholding(Invoice $invoice, float $rate): array
    {
        if ($invoice->items->contains(fn (InvoiceItem $item) => (float) $item->discount > 0)) {
            $amount = round((float) $invoice->total_value_excluding_st * ($rate / 100), 2);

            return [$amount, round((float) $invoice->total_amount + $amount, 2)];
        }

        $subtotal = $invoice->items->sum(fn (InvoiceItem $item) => $item->price * $item->quantity);
        $amount = round($subtotal * ($rate / 100), 2);

        return [$amount, round($subtotal + $invoice->items->sum('tax') + $amount, 2)];
    }

    public function whtManagement(Request $request)
    {
        $companyId = app('currentCompanyId');

        $query = Invoice::where('company_id', $companyId)
            ->where('wht_locked', true)
            ->with('items')
            ->orderBy('created_at', 'desc');

        if ($request->filled('filter')) {
            $filter = $request->filter;
            if ($filter === 'with_wht') {
                $query->where('wht_rate', '>', 0);
            } elseif ($filter === 'no_wht') {
                $query->where('wht_rate', 0);
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $like = \App\Helpers\DbCompat::like();
            $query->where(function($q) use ($search, $like) {
                $q->where('buyer_name', $like, "%{$search}%")
                  ->orWhere('internal_invoice_number', $like, "%{$search}%")
                  ->orWhere('fbr_invoice_number', $like, "%{$search}%")
                  ->orWhere('invoice_number', $like, "%{$search}%");
            });
        }

        $invoices = $query->paginate(25);

        $stats = [
            'total_locked' => Invoice::where('company_id', $companyId)->where('wht_locked', true)->count(),
            'with_wht' => Invoice::where('company_id', $companyId)->where('wht_locked', true)->where('wht_rate', '>', 0)->count(),
            'no_wht' => Invoice::where('company_id', $companyId)->where('wht_locked', true)->where('wht_rate', 0)->count(),
            'total_wht_amount' => Invoice::where('company_id', $companyId)->where('wht_locked', true)->sum('wht_amount'),
        ];

        return view('invoice.wht-management', compact('invoices', 'stats'));
    }

    public function complianceCheck(Request $request)
    {
        $companyId = app('currentCompanyId');
        $company = \App\Models\Company::find($companyId);

        $invoice = new Invoice([
            'company_id' => $companyId,
            'invoice_number' => 'PREVIEW',
            'buyer_name' => $request->buyer_name ?? '',
            'buyer_ntn' => $request->buyer_ntn ?? '',
            'total_amount' => 0,
            'status' => 'draft',
        ]);
        $invoice->id = 0;
        $invoice->setRelation('company', $company);

        $items = collect();
        $totalAmount = 0;
        foreach ($request->items ?? [] as $itemData) {
            $item = new InvoiceItem([
                'hs_code' => $itemData['hs_code'] ?? '',
                'description' => $itemData['description'] ?? '',
                'quantity' => floatval($itemData['quantity'] ?? 0),
                'price' => floatval($itemData['price'] ?? 0),
                'discount' => floatval($itemData['discount'] ?? 0),
                'tax' => floatval($itemData['tax'] ?? 0),
            ]);
            $items->push($item);
            $totalAmount += ($item->price * $item->quantity) - $item->discount + $item->tax;
        }
        $invoice->total_amount = $totalAmount;
        $invoice->setRelation('items', $items);

        $result = ComplianceEngine::validate($invoice);
        $score = 100 - $result['total_deduction'];
        $riskLevel = HybridComplianceScorer::classifyRisk($score);
        $badge = HybridComplianceScorer::getRiskBadge($riskLevel);

        return response()->json([
            'score' => $score,
            'risk_level' => $riskLevel,
            'badge' => $badge,
            'flags' => $result['flags'],
            'details' => $result['details'],
        ]);
    }

    public function preview(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            abort(403);
        }
        $invoice->load('items', 'company');

        $complianceReport = ComplianceReport::where('invoice_id', $invoice->id)
            ->orderBy('created_at', 'desc')
            ->first();

        $taxBreakdown = [];
        $subtotal = 0;
        $totalTax = 0;
        foreach ($invoice->items as $item) {
            $itemSubtotal = $item->price * $item->quantity;
            $taxBase = $itemSubtotal;
            if ((float) $item->discount > 0) {
                $money = DiInvoiceMath::line($item);
                $itemSubtotal = $money['valueSalesExcludingST'];
                $taxBase = $item->schedule_type === '3rd_schedule' ? $money['retailPrice'] : $itemSubtotal;
            }
            $subtotal += $itemSubtotal;
            $totalTax += $item->tax;
            $effectiveRate = $taxBase > 0 ? round(($item->tax / $taxBase) * 100, 2) : 0;
            $taxBreakdown[] = [
                'hs_code' => $item->hs_code,
                'description' => $item->description,
                'subtotal' => $itemSubtotal,
                'discount' => (float) $item->discount,
                'tax' => $item->tax,
                'rate' => $effectiveRate,
            ];
        }

        return view('invoice.preview', compact('invoice', 'complianceReport', 'taxBreakdown', 'subtotal', 'totalTax'));
    }

    public function validateInvoice(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) abort(403);

        $invoice->load('items', 'company');
        $scoreResult = HybridComplianceScorer::score($invoice);

        $validationResult = [
            'score' => $scoreResult['final_score'],
            'risk_level' => $scoreResult['risk_level'],
            'rule_flags' => $scoreResult['rule_result']['flags'],
            'details' => $scoreResult['rule_result']['details'],
            'anomaly' => $scoreResult['anomaly_result'],
            'stability_bonus' => $scoreResult['stability_bonus'],
            'fbr_status' => 'ready',
        ];

        if ($scoreResult['risk_level'] === 'CRITICAL') {
            $validationResult['fbr_status'] = 'warning';
        }
        if ($hold = DiInvoiceMath::discountSubmissionError($invoice)) {
            $validationResult['fbr_status'] = 'blocked';
            $validationResult['discount_submission_hold'] = $hold;
        }

        return redirect('/invoice/' . $invoice->id . '/preview')
            ->with('validation_result', $validationResult);
    }

    public function validateFbrPayload(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $invoice->load('items', 'company');
        $fbrService = new \App\Services\FbrService();
        $result = $fbrService->validateOnly($invoice);

        AuditLogService::log('fbr_payload_validation', 'Invoice', $invoice->id, null, [
            'status' => $result['status'],
            'errors' => $result['errors'] ?? [],
        ]);

        return response()->json($result);
    }

    public function apiStatus(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $invoice->load('items');
        $report = ComplianceReport::where('invoice_id', $invoice->id)
            ->orderBy('created_at', 'desc')->first();

        return response()->json([
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status,
            'submission_mode' => $invoice->submission_mode,
            'total_amount' => $invoice->total_amount,
            'fbr_invoice_id' => $invoice->fbr_invoice_id,
            'compliance_score' => $report ? $report->final_score : null,
            'risk_level' => $report ? $report->risk_level : null,
            'integrity_hash' => $invoice->integrity_hash,
            'qr_data' => $invoice->qr_data ? json_decode($invoice->qr_data) : null,
            'created_at' => $invoice->created_at->toIso8601String(),
        ]);
    }

    public function statusJson(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId && auth()->user()->role !== 'super_admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json([
            'status' => $invoice->status,
            'fbr_status' => $invoice->fbr_status,
            'fbr_invoice_number' => $invoice->fbr_invoice_number,
            'fiscal_submission_state' => $invoice->fiscal_submission_state,
            'fiscal_submission_environment' => $invoice->fiscal_submission_environment,
            'fiscal_submission_provenance' => $invoice->fiscal_submission_provenance,
            'share_uuid' => $invoice->share_uuid,
            'display_invoice_number' => $invoice->display_invoice_number,
            'wht_rate' => $invoice->wht_rate ?? 0,
            'wht_locked' => (bool) $invoice->wht_locked,
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ]);
    }

    public function apiComplianceStatus()
    {
        $companyId = app('currentCompanyId');
        $company = \App\Models\Company::find($companyId);

        $totalInvoices = Invoice::where('company_id', $companyId)->count();
        $lockedInvoices = Invoice::where('company_id', $companyId)->where('status', 'locked')->count();
        $latestReport = ComplianceReport::where('company_id', $companyId)
            ->orderBy('created_at', 'desc')->first();

        return response()->json([
            'company_name' => $company->name,
            'ntn' => $company->ntn,
            'compliance_score' => $company->compliance_score,
            'total_invoices' => $totalInvoices,
            'locked_invoices' => $lockedInvoices,
            'latest_risk_level' => $latestReport ? $latestReport->risk_level : 'N/A',
        ]);
    }

    public function duplicate(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            abort(403);
        }

        $invoice->load('items');

        DB::beginTransaction();
        try {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$companyId);
            \App\Services\DiSellingPacking::validateReturns($invoice->items->map(fn ($item) => $item->toArray())->all(), (int) $companyId);
            $inventoryLines = \App\Services\DiInvoiceInventory::normalize($invoice->items->map(fn($i)=>$i->toArray()+['product_id'=>$i->inventory_snapshot['product_id']??null,'source_invoice_item_id'=>$i->inventory_snapshot['source_invoice_item_id']??null])->all(), $invoice->company, $invoice->branch_id, $invoice->document_type, null, $invoice->reference_invoice_number);
            \App\Services\DiInvoiceInventory::validateReturns($inventoryLines,(int)$companyId);
            $newInvoiceNumber = InvoiceNumberingService::generateNextNumber($companyId);

            $newInvoice = Invoice::create([
                'company_id' => $invoice->company_id,
                ...\App\Services\DiInvoiceInventory::eligibility($invoice->company),
                'sandbox_buyer_role' => ($invoice->company->fbr_environment ?? 'sandbox') === 'sandbox' ? $invoice->sandbox_buyer_role : null,
                'invoice_number' => $newInvoiceNumber,
                'internal_invoice_number' => $newInvoiceNumber,
                'buyer_name' => $invoice->buyer_name,
                'buyer_ntn' => $invoice->buyer_ntn,
                'buyer_cnic' => $invoice->buyer_cnic,
                'buyer_address' => $invoice->buyer_address,
                'buyer_registration_type' => $invoice->buyer_registration_type,
                'total_amount' => $invoice->total_amount,
                'total_value_excluding_st' => $invoice->total_value_excluding_st,
                'total_sales_tax' => $invoice->total_sales_tax,
                'wht_rate' => $invoice->wht_rate,
                'wht_amount' => $invoice->wht_amount,
                'wht_locked' => false,
                'net_receivable' => $invoice->net_receivable,
                'branch_id' => $invoice->branch_id,
                'document_type' => $invoice->document_type,
                'reference_invoice_number' => $invoice->reference_invoice_number,
                'supplier_province' => $invoice->supplier_province,
                'destination_province' => $invoice->destination_province,
                'invoice_date' => now()->toDateString(),
                'status' => 'draft',
                'fbr_status' => null,
                'fbr_invoice_number' => null,
                'fbr_invoice_id' => null,
                'fbr_submission_date' => null,
                'qr_data' => null,
                'integrity_hash' => null,
                'submitted_at' => null,
                'override_reason' => null,
                'override_by' => null,
                'submission_mode' => null,
                'fbr_submission_hash' => null,
            ]);

            foreach ($invoice->items as $index => $item) {
                InvoiceItem::create([
                    'invoice_id' => $newInvoice->id,
                    ...(!empty($inventoryLines[$index]['inventory_snapshot']) ? ['inventory_snapshot'=>$inventoryLines[$index]['inventory_snapshot']] : []),
                    ...($item->selling_snapshot ? ['selling_snapshot' => $item->selling_snapshot] : []),
                    'hs_code' => $item->hs_code,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                    'discount' => $item->discount ?? 0,
                    'tax' => $item->tax,
                    'schedule_type' => $item->schedule_type,
                    'pct_code' => $item->pct_code,
                    'tax_rate' => $item->tax_rate,
                    'sro_schedule_no' => $item->sro_schedule_no,
                    'serial_no' => $item->serial_no,
                    'mrp' => $item->mrp,
                    'default_uom' => $item->default_uom,
                    'sale_type' => $item->sale_type,
                    'st_withheld_at_source' => $item->st_withheld_at_source,
                    'st_withheld_amount' => $item->st_withheld_amount,
                    'petroleum_levy' => $item->petroleum_levy,
                    'further_tax' => $item->further_tax,
                ]);
            }

            AuditLogService::log('invoice_duplicated', 'Invoice', $newInvoice->id, null, [
                'source_invoice_id' => $invoice->id,
                'source_invoice_number' => $invoice->internal_invoice_number,
                'new_invoice_number' => $newInvoiceNumber,
                'user' => auth()->user()->name,
            ]);

            InvoiceActivityService::log($newInvoice->id, $companyId, 'duplicated', [
                'source_invoice_id' => $invoice->id,
                'source_invoice_number' => $invoice->internal_invoice_number,
                'items_count' => $invoice->items->count(),
            ]);

            DB::commit();
            return redirect('/invoice/' . $newInvoice->id)->with('success', 'Invoice duplicated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            if ($e instanceof \Illuminate\Validation\ValidationException) return back()->withErrors($e->errors());
            return back()->with('error', 'Failed to duplicate invoice: ' . $e->getMessage());
        }
    }

    public function destroy(Invoice $invoice)
    {
        $companyId = app('currentCompanyId');
        if ($invoice->company_id !== $companyId) {
            abort(403);
        }

        if (!in_array($invoice->status, ['draft', 'failed'], true) || $invoice->is_fbr_processing) {
            return back()->with('error', 'Only an unclaimed draft or explicitly rejected invoice can be deleted.');
        }

        DB::beginTransaction();
        try {
            \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$companyId);
            $lockedInvoice = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            if (!in_array($lockedInvoice->status, ['draft', 'failed'], true) || $lockedInvoice->is_fbr_processing) {
                throw new \RuntimeException('Invoice cannot be deleted after fiscal submission has started.');
            }
            $invoice = $lockedInvoice;

            AuditLogService::log('invoice_deleted', 'Invoice', $invoice->id, null, [
                'invoice_number' => $invoice->internal_invoice_number,
                'buyer_name' => $invoice->buyer_name,
                'total_amount' => $invoice->total_amount,
                'user' => auth()->user()->name,
            ]);

            \App\Services\DiInvoiceInventory::releaseForEdit($invoice);
            $invoice->items()->delete();
            $invoice->deliveries()->delete();
            $invoice->delete();

            DB::commit();
            $tab = $invoice->status === 'failed' ? 'failed' : 'draft';
            return redirect('/invoices?tab=' . $tab)->with('success', 'Invoice deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to delete invoice: ' . $e->getMessage());
        }
    }

    private function validateItemDiscounts(Request $request): void
    {
        $errors = [];
        foreach ($request->input('items') as $index => $item) {
            $messages = DiInvoiceMath::discountErrors($item, $request->input('document_type'));
            if ($messages) {
                $errors["items.$index.discount"] = $messages;
            }
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /** Public: shared with the DI invoice push API (Task 1231). */
    public function extractTaxRate(array $item, ?string $supplierProvince = null): float
    {
        if (isset($item['tax_rate']) && is_numeric($item['tax_rate'])) {
            return floatval($item['tax_rate']);
        }
        if ((float) ($item['discount'] ?? 0) > 0) {
            return DiInvoiceMath::line($item)['taxRate'];
        }
        if (isset($item['tax']) && isset($item['price']) && isset($item['quantity'])) {
            $base = ($item['schedule_type'] ?? 'standard') === '3rd_schedule' && !empty($item['mrp']) ? floatval($item['mrp']) : floatval($item['price']);
            $subtotal = $base * round(floatval($item['quantity']), 4);
            if ($subtotal > 0) {
                return round((floatval($item['tax']) / $subtotal) * 100, 2);
            }
        }
        return ScheduleEngine::getTaxRate($item['schedule_type'] ?? 'standard', $supplierProvince);
    }

    /**
     * Public: also invoked by the DI invoice push API (Task 1231) so API
     * submissions share every panel side effect (FBR log, ledger entry,
     * integrity hash, compliance recalcs). Caller must have set
     * is_fbr_processing under lock first.
     */
    public function submitToFbrSync(Invoice $invoice, ?string $fbrEnvironment = null): array
    {
        $invoice->load(['company', 'items']);
        $company = $invoice->company;

        if (!$invoice->is_fbr_processing) {
            return ['status' => 'failed', 'errors' => ['Invoice is not in processing state'], 'execution_ms' => 0];
        }

        if ($discountError = DiInvoiceMath::discountSubmissionError($invoice)) {
            return ['status' => 'failed', 'errors' => [$discountError], 'execution_ms' => 0, 'failure_type' => 'pre_validation'];
        }

        // The reservation chose the endpoint. Never let a later caller or a
        // changed company setting alter a pending attempt's target.
        $environment = in_array($invoice->fiscal_submission_environment, ['sandbox', 'production'], true)
            ? $invoice->fiscal_submission_environment
            : (in_array($company->fbr_environment, ['sandbox', 'production'], true) ? $company->fbr_environment : 'sandbox');
        $company->setAttribute('fbr_environment', $environment);
        $startTime = microtime(true);

        try {
            $fbrService = new FbrService();

            $payload = $fbrService->buildPayload($invoice);
            $preErrors = $fbrService->validatePayloadPreSubmission($payload, $company);
            if (!empty($preErrors)) {
                $executionMs = round((microtime(true) - $startTime) * 1000);
                $errorMessages = array_map(fn($e) => "[{$e['code']}] {$e['message']}", $preErrors);
                Log::warning("FBR Pre-Validation Failed: Invoice #{$invoice->id}", $preErrors);

                DiFiscalSubmissionState::rejected($invoice);
                $invoice->fbr_status = 'validation_failed';
                $invoice->save();

                return ['status' => 'failed', 'errors' => $errorMessages, 'execution_ms' => $executionMs, 'failure_type' => 'pre_validation'];
            }

            $response = $fbrService->submitInvoice($invoice, 0);
        } catch (\Exception $e) {
            $executionMs = round((microtime(true) - $startTime) * 1000);
            Log::error("FBR Sync Submit: Invoice #{$invoice->id} exception: " . $e->getMessage());

            if (str_contains($e->getMessage(), 'previous success in fbr_logs')) {
                $successLog = FbrLog::where('invoice_id', $invoice->id)
                    ->where('status', 'success')
                    ->orderBy('created_at', 'desc')
                    ->first();

                if ($successLog) {
                    $responseData = json_decode($successLog->response_payload, true);
                    $fbrNum = $responseData['invoiceNumber']
                        ?? $responseData['fbr_invoice_number']
                        ?? ($responseData['validationResponse']['invoiceStatuses'][0]['invoiceNo'] ?? null);

                    if (!$fbrNum && $successLog->response_payload) {
                        if (preg_match('/"invoiceNumber"\s*:\s*"([^"]+)"/', $successLog->response_payload, $m)) {
                            $fbrNum = $m[1];
                        }
                    }

                    Log::info('Recovering DI invoice from prior FBR acknowledgement log', [
                        'invoice_id' => $invoice->id,
                        'fbr_log_id' => $successLog->id,
                    ]);

                    if (!DiFiscalSubmissionState::isAuthoritativeAcknowledgement($fbrNum, $environment)) {
                        DiFiscalSubmissionState::verificationRequired($invoice, $environment, 'success_log_missing_acknowledgement');
                        $invoice->save();
                        return [
                            'status' => 'pending_verification',
                            'execution_ms' => $executionMs,
                            'errors' => ['A historic success log has no authoritative reference. Verify on the FBR portal before retrying.'],
                        ];
                    }
                    $invoice = DB::transaction(function () use ($invoice, $fbrNum, $environment, $successLog) {
                        \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
                        $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                        DiFiscalSubmissionState::accepted($locked, $fbrNum, $environment, 'recovered_authoritative_fbr_log');
                        $locked->fbr_submission_date = $successLog->created_at;
                        \App\Services\DiInvoiceInventory::saveAccepted($locked);
                        $this->createLedgerEntry($locked);
                        AuditLogService::log('invoice_fbr_success_recovered', 'Invoice', $locked->id, null, [
                            'environment' => $environment,
                            'fbr_log_id' => $successLog->id,
                        ]);
                        return $locked;
                    });

                    InvoiceActivityService::log($invoice->id, $invoice->company_id, 'auto_recovered', [
                        'fbr_invoice_number' => $fbrNum,
                        'success_log_id' => $successLog->id,
                        'mode' => 'sync',
                    ]);

                    HybridComplianceScorer::postFbrValidation($invoice);

                    return ['status' => 'success', 'fbr_invoice_number' => $fbrNum, 'execution_ms' => $executionMs, 'auto_recovered' => true];
                }
            }

            // An exception after the submit boundary is not an authoritative
            // rejection. Seal it for portal verification, never for replay.
            DiFiscalSubmissionState::verificationRequired($invoice, $environment, 'sync_submission_exception');
            $invoice->save();

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'fbr_failed', [
                'error' => $e->getMessage(),
                'execution_ms' => $executionMs,
                'mode' => 'sync',
            ]);

            AuditLogService::log('invoice_fbr_failed', 'Invoice', $invoice->id, null, [
                'error' => $e->getMessage(),
                'mode' => 'sync',
            ]);

            ComplianceScoreService::recalculate($invoice->company_id);

            return ['status' => 'pending_verification', 'errors' => ['Submission outcome is unknown; verify on the FBR portal.'], 'execution_ms' => $executionMs];
        }

        $executionMs = round((microtime(true) - $startTime) * 1000);
        Log::info("FBR Sync Submit: Invoice #{$invoice->id} completed in {$executionMs}ms, result: {$response['status']}");

        try {
            $latestLog = FbrLog::where('invoice_id', $invoice->id)->orderBy('created_at', 'desc')->first();
            if ($latestLog) {
                $failureCategory = null;
                if ($response['status'] !== 'success') {
                    $ft = $response['failure_type'] ?? '';
                    $failureCategory = match(true) {
                        str_contains($ft, 'auth') || str_contains($ft, 'token') => 'authentication',
                        str_contains($ft, 'timeout') || str_contains($ft, 'connection') => 'network',
                        str_contains($ft, 'validation') || str_contains($ft, 'payload') => 'validation',
                        str_contains($ft, 'rate_limit') => 'rate_limit',
                        str_contains($ft, 'server') || str_contains($ft, '500') => 'server_error',
                        str_contains($ft, 'duplicate') => 'duplicate',
                        default => 'unknown',
                    };
                }
                $latestLog->update([
                    'submission_latency_ms' => $executionMs,
                    'environment_used' => $environment,
                    'failure_category' => $failureCategory,
                ]);
            }
        } catch (\Exception $e) {
            Log::warning("Failed to update FBR log for invoice #{$invoice->id}: " . $e->getMessage());
        }

        if ($response['status'] === 'simulated') {
            DiFiscalSubmissionState::simulated($invoice);
            $invoice->save();

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'fbr_simulated', [
                'mode' => 'sync',
                'provenance' => 'synthetic_demo_response',
            ]);

            return [
                'status' => 'simulated',
                'message' => 'Demo response recorded. No regulator acceptance was requested or recorded.',
                'execution_ms' => $executionMs,
            ];
        }

        if ($response['status'] === 'success') {
            $fbrNum = $response['fbr_invoice_number'] ?? null;
            if (!DiFiscalSubmissionState::isAuthoritativeAcknowledgement($fbrNum, $environment)) {
                DiFiscalSubmissionState::verificationRequired($invoice, $environment, 'missing_authoritative_acknowledgement');
                $invoice->save();
                return [
                    'status' => 'pending_verification',
                    'errors' => ['FBR did not return an authoritative invoice reference. Verify on the FBR portal before retrying.'],
                    'execution_ms' => $executionMs,
                ];
            }

            // Fiscal acceptance, immutable audit evidence and ledger creation
            // are one commit. A crash may leave verification-required before
            // this point, but can never leave a locked invoice without ledger
            // and required audit evidence.
            $invoice = DB::transaction(function () use ($invoice, $fbrNum, $environment, $response, $executionMs) {
                \App\Services\ProspectiveQuotaGuard::lockCompanyForInvoiceWork((int)$invoice->company_id);
                $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                DiFiscalSubmissionState::accepted(
                    $locked,
                    $fbrNum,
                    $environment,
                    (string) ($response['provenance'] ?? 'fbr_authoritative_acknowledgement')
                );
                $locked->integrity_hash = IntegrityHashService::generate($locked);
                $locked->qr_data = json_encode([
                    'sellerNTNCNIC' => preg_replace('/[^0-9]/', '', $locked->company->fbr_registration_no ?: ($locked->company->ntn ?? '')),
                    'fbr_invoice_number' => $fbrNum,
                    'invoiceDate' => $locked->invoice_date ?? $locked->created_at->format('Y-m-d'),
                    'totalValues' => $locked->total_amount,
                ]);
                \App\Services\DiInvoiceInventory::saveAccepted($locked);
                $this->createLedgerEntry($locked);
                AuditLogService::log('invoice_fbr_success', 'Invoice', $locked->id, null, [
                    'fbr_invoice_number' => $fbrNum,
                    'environment' => $environment,
                    'mode' => 'sync',
                ]);
                return $locked;
            });

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'locked', [
                'fbr_invoice_number' => $fbrNum,
                'execution_ms' => $executionMs,
                'mode' => 'sync',
            ]);

            $company->update(['last_successful_submission' => now()]);
            HsUsagePatternService::recordSuccess($invoice);
            ComplianceScoreService::recalculate($invoice->company_id);
            HybridComplianceScorer::postFbrValidation($invoice);

            return ['status' => 'success', 'fbr_invoice_number' => $fbrNum, 'execution_ms' => $executionMs];
        }

        if ($response['status'] === 'pending_verification') {
            DiFiscalSubmissionState::verificationRequired(
                $invoice,
                $environment,
                (string) ($response['failure_type'] ?? 'ambiguous_regulator_response')
            );
            $invoice->save();

            InvoiceActivityService::log($invoice->id, $invoice->company_id, 'pending_verification', [
                'reason' => 'FBR response ambiguous',
                'execution_ms' => $executionMs,
                'mode' => 'sync',
            ]);

            return ['status' => 'pending_verification', 'execution_ms' => $executionMs];
        }

        DiFiscalSubmissionState::rejected($invoice);
        $invoice->save();

        InvoiceActivityService::log($invoice->id, $invoice->company_id, 'fbr_failed', [
            'failure_type' => $response['failure_type'] ?? 'unknown',
            'errors' => $response['errors'] ?? [],
            'execution_ms' => $executionMs,
            'mode' => 'sync',
        ]);

        AuditLogService::log('invoice_fbr_failed', 'Invoice', $invoice->id, null, [
            'failure_type' => $response['failure_type'] ?? 'unknown',
            'mode' => 'sync',
        ]);

        try {
            foreach ($invoice->items as $item) {
                if (!empty($item->hs_code)) {
                    \App\Services\HsIntelligenceService::recordFbrRejection(
                        $item->hs_code, $response['failure_type'] ?? null,
                        is_array($response['errors'] ?? null) ? implode('; ', array_slice($response['errors'], 0, 3)) : ($response['failure_type'] ?? 'FBR submission failed'),
                        $item->schedule_type ?? 'standard', $item->tax_rate ?? 18,
                        $item->sro_schedule_no ?? null, $environment
                    );
                    HsUsagePatternService::recordRejection($item->hs_code, $item->schedule_type ?? 'standard', $item->tax_rate ?? 18);
                }
            }
        } catch (\Exception $e) {
            Log::warning("HS rejection capture failed for invoice #{$invoice->id}: " . $e->getMessage());
        }

        ComplianceScoreService::recalculate($invoice->company_id);

        return [
            'status' => 'failed',
            'errors' => $response['errors'] ?? [],
            'failure_type' => $response['failure_type'] ?? 'unknown',
            'execution_ms' => $executionMs,
        ];
    }

    private function createLedgerEntry(Invoice $invoice): void
    {
        $ledgerNtn = $invoice->buyer_ntn ?: ('WALK-IN-' . strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $invoice->buyer_name)));
        $exists = CustomerLedger::where('company_id', $invoice->company_id)
            ->where('invoice_id', $invoice->id)
            ->where('type', 'invoice')
            ->exists();
        if ($exists) return;

        $lastEntry = CustomerLedger::where('company_id', $invoice->company_id)
            ->where('customer_ntn', $ledgerNtn)
            ->orderBy('id', 'desc')->first();
        $lastBalance = $lastEntry ? $lastEntry->balance_after : 0;
        CustomerLedger::create([
            'company_id' => $invoice->company_id,
            'customer_name' => $invoice->buyer_name,
            'customer_ntn' => $ledgerNtn,
            'invoice_id' => $invoice->id,
            'debit' => $invoice->total_amount,
            'credit' => 0,
            'balance_after' => $lastBalance + $invoice->total_amount,
            'type' => 'invoice',
            'notes' => 'Invoice ' . ($invoice->internal_invoice_number ?? $invoice->invoice_number ?? 'INV-'.$invoice->id) . ' locked',
        ]);
    }

}
