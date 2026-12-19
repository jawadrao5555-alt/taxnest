<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\HotelFolioEntry;
use App\Models\HotelStay;
use App\Models\PosTransaction;
use App\Services\BranchContextService;
use App\Services\HotelAccessService;
use App\Services\HotelBillingDirectory;
use Illuminate\Http\Request;

/** One Hotel invoice directory; canonical POS tax filters/netting remain authoritative. */
class HotelBillingController extends PosController
{
    private string $stream = 'all';
    private ?\App\Models\User $capturedActor = null;
    private ?int $capturedBranch = null;

    protected function taxReportCompanyId(): int
    {
        return $this->capturedActor === null ? parent::taxReportCompanyId() : (int) $this->capturedActor->company_id;
    }

    private function taxReportBranchId(): ?int
    {
        return $this->capturedActor === null ? app(BranchContextService::class)->getActiveBranchId() : $this->capturedBranch;
    }


    private function prepare(Request $request): void
    {
        HotelAccessService::abortUnlessFrontDesk(auth('pos')->user());
        $actor = auth('pos')->user();
        $defaultStream = $request->routeIs('pos.tax-reports') ? 'pra' : 'all';
        $this->prepareReportInputs($request, $actor, $defaultStream);
    }

    private function prepareReportInputs(Request $request, \App\Models\User $actor, string $defaultStream): array
    {
        $requested = $request->input('stream', $request->input('tab', $defaultStream));
        $this->stream = in_array($requested, ['all', 'pra', 'local'], true) ? $requested : $defaultStream;
        // Local stream stays owner/admin-only and honors the saved hide-local switch.
        if ((!$actor->isPosAdmin() || $actor->posHidesLocalStream()) && $this->stream !== 'pra') {
            $this->stream = 'pra';
        }
        return $request->validate([
            'date_from' => 'nullable|date', 'date_to' => 'nullable|date',
            'customer' => 'nullable|string|max:255', 'room' => 'nullable|string|max:80',
            'invoice' => 'nullable|string|max:120',
            'pra_status' => 'nullable|in:submitted,pending,failed,offline,local',
            'payment_state' => 'nullable|in:paid,due',
            'period' => ['nullable', 'in:today,yesterday,weekly,monthly,last_month,all'],
            'stream' => ['nullable', 'in:all,pra,local'],
            'tax_rate' => ['nullable', 'regex:/^(exempt|[0-9]{1,3}(\.[0-9]{1,2})?)$/'],
        ]);
    }

    public function index(Request $request)
    {
        $this->prepare($request);
        $data = parent::taxReports($request)->getData();
        $all = $this->buildTaxReportQuery($request, $data['tab'], true)->get();
        $directory = app(HotelBillingDirectory::class)->describe($all);
        $data += ['directory' => $directory, 'stream' => $this->stream];
        return view('pos.hotel.bills', $data);
    }

    protected function applyReportFilters($query, $tab, $cashierFilter = null, $forUser = null)
    {
        if ($this->capturedActor === null) {
            app(BranchContextService::class)->applyToQuery($query, 'branch_id');
        } elseif ($this->capturedBranch !== null) {
            $query->where(fn ($scope) => $scope->where('branch_id', $this->capturedBranch)->orWhereNull('branch_id'));
        }
        $query->withoutGlobalScope('hide_archived');
        if ($this->stream !== 'all') PosTransaction::applyStreamTab($query, $this->stream);
        $actor = $this->capturedActor ?? auth('pos')->user();
        $query->where(function ($scope) use ($actor) {
            PosTransaction::applyBillingScopeFilter($scope, $actor->posBillingScope());
            if ($actor->posBillingScopeIsDerived() && $actor->posBillingScope() !== 'both') {
                $scope->orWhere('created_by', $actor->id);
            }
        });
        PosTransaction::applyCashierIsolation($query, $actor);
        return $query;
    }

    protected function buildTaxReportQuery(Request $request, $tab = 'pra', $skipTaxRateFilter = false)
    {
        return $this->hotelReportQuery($request, $tab, $skipTaxRateFilter);
    }

    private function hotelReportQuery(Request $request, string $tab, bool $skipTaxRateFilter, bool $filterPayment = true)
    {
        $query = parent::buildTaxReportQuery($request, $tab, $skipTaxRateFilter);
        $companyId = $this->taxReportCompanyId();
        $branchId = $this->taxReportBranchId();
        // EXISTS avoids multiplying an invoice by its folio lines.
        $hotelInvoice = function ($q) use ($companyId, $branchId, $request) {
            $q->selectRaw('1')->from('hotel_folio_entries as hfe')
                ->join('hotel_stays as hs', 'hs.id', '=', 'hfe.stay_id')
                ->whereColumn('hfe.pos_transaction_id', 'pos_transactions.id')
                ->where('hfe.company_id', $companyId)->where('hs.company_id', $companyId)
                ->whereIn('hfe.entry_type', ['charge', 'adjustment'])
                ->when($branchId, fn ($s) => $s->where('hs.branch_id', $branchId));
            if ($request->filled('room')) {
                $q->whereExists(fn ($r) => $r->selectRaw('1')->from('hotel_rooms as hr')
                    ->whereColumn('hr.id', 'hs.room_id')->where('hr.company_id', $companyId)
                    ->where('hr.room_number', \App\Helpers\DbCompat::like(), '%'.$request->room.'%'));
            }
        };
        if (\App\Services\HotelShell::isNativeCategory(Company::find($companyId)) && !$request->filled('room')) {
            // Tax Reports must retain standalone outlet/counter bills in a Hotel company.
            // Linked Hotel invoices still obey the stay's branch; never turn a hidden
            // other-branch stay invoice into an apparently standalone POS invoice.
            $query->where(function ($scope) use ($hotelInvoice, $companyId) {
                $scope->whereExists($hotelInvoice)->orWhereNotExists(function ($q) use ($companyId) {
                    $q->selectRaw('1')->from('hotel_folio_entries as linked_folio')
                        ->whereColumn('linked_folio.pos_transaction_id', 'pos_transactions.id')
                        ->where('linked_folio.company_id', $companyId)
                        ->whereIn('linked_folio.entry_type', ['charge', 'adjustment']);
                });
            });
        } else {
            $query->whereExists($hotelInvoice);
        }
        if ($request->filled('invoice')) {
            $query->where('invoice_number', \App\Helpers\DbCompat::like(), '%'.$request->invoice.'%');
        }
        if ($request->filled('pra_status')) {
            if ($request->pra_status === 'local') PosTransaction::applyStreamTab($query, 'local');
            elseif ($request->pra_status === 'submitted') $query->where('pra_status', 'submitted')->whereNotNull('pra_invoice_number');
            else $query->where('pra_status', $request->pra_status);
        }
        if ($filterPayment && $request->filled('payment_state')) {
            $details = app(HotelBillingDirectory::class)->describe((clone $query)->get());
            $ids = collect($details['rows'])->filter(fn ($row) => $this->matchesPaymentState($row, $request->payment_state))->keys();
            $query->whereIn('id', $ids);
        }
        return $query;
    }

    private function matchesPaymentState(?array $row, ?string $state): bool
    {
        if ($state === null) return true;
        $money = $row['money'] ?? null;

        return $money !== null && ($state === 'due' ? $money['balance'] > 0.009 : $money['balance'] <= 0.009);
    }

    public function csv(Request $request)
    {
        $this->prepare($request);
        if ($r = $this->planGate('reports_enabled')) return $r;

        // Preserve the direct-download upper ID chosen before the response starts.
        $upper = (int) $this->hotelReportQuery($request, $this->stream, $request->filled('tax_rate'), filterPayment: false)
            ->reorder()->max('pos_transactions.id');

        return response()->streamDownload(function () use ($request, $upper) {
            $f = fopen('php://output', 'w');
            try {
                fwrite($f, "\xEF\xBB\xBF");
                \App\Services\PosFinancialHistory::consistentReportRead(function () use ($request, $f, $upper) {
                    foreach ($this->hotelFolioArchiveRows($request, upper: $upper) as $row) {
                        if (fputcsv($f, $row, ',', '"', '') === false) throw new \RuntimeException('Cannot write full Hotel invoice report.');
                    }
                });
            } finally {
                fclose($f);
            }
        }, 'Hotel_Bills_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function hotelFolioArchiveRows(Request $request, bool $typed = false, ?int $upper = null): \Generator
    {
        // Preserve the same company, branch, stream, cashier and hotel-link
        // predicates. Apply payment-state to each authorized page instead of
        // loading all invoices and building an unbounded whereIn ID list.
        $rate = $request->filled('tax_rate') ? (string) $request->input('tax_rate') : null;
        $paymentState = $request->filled('payment_state') ? (string) $request->input('payment_state') : null;
        [$typeReady, $returnsOnly] = $this->taxReportNettingExprs($request);
        $query = $this->hotelReportQuery($request, $this->stream, $rate !== null, filterPayment: false);
        $upper ??= (clone $query)->reorder()->max('pos_transactions.id');
        $query->where('pos_transactions.id', '<=', $upper ?? 0)->reorder()
            ->orderByRaw('CASE WHEN pos_transactions.created_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderByDesc('pos_transactions.created_at')
            ->orderByDesc('pos_transactions.id');

        $directory = app(HotelBillingDirectory::class);
        $money = fn ($amount) => $typed ? round((float) $amount, 2) : number_format((float) $amount, 2, '.', '');
        $safe = function ($value) {
            $text = (string) $value;
            return preg_match('/^(?:[\t\r\n]|[\p{Z}\x00-\x20\x{FEFF}]*[=+\-@＝＋－＠])/u', $text) ? "'".$text : $text;
        };
        yield ['Invoice', 'Type', 'Date', 'Stay', 'Guest', 'Room', 'Payment Method', 'PRA Fiscal Number', 'PRA Status', 'Tax Base', 'Tax', 'Total', 'Stay Paid (net refunds)', 'Stay Due (cash estimate)'];
        $last = null;
        $netBase = $netTax = $netTotal = $scanned = $matched = 0;
        $expected = (clone $query)->reorder()->count();
        do {
            $page = clone $query;
            if ($last !== null) {
                $stamp = $last->getRawOriginal('created_at');
                $page->where(function ($next) use ($stamp, $last) {
                    if ($stamp === null) {
                        $next->whereNull('pos_transactions.created_at')->where('pos_transactions.id', '<', $last->id);
                    } else {
                        $next->where('pos_transactions.created_at', '<', $stamp)
                            ->orWhere(fn ($tied) => $tied->where('pos_transactions.created_at', $stamp)->where('pos_transactions.id', '<', $last->id))
                            ->orWhereNull('pos_transactions.created_at');
                    }
                });
            }
            $bills = $page->limit(250)->get();
            $stayRows = $bills->isEmpty() ? [] : $directory->describe($bills)['rows'];
            $itemValues = $rate === null ? [] : $this->getItemLevelValuesForTransactions($bills, $rate);
            foreach ($bills as $t) {
                $last = $t;
                ++$scanned;
                $row = $stayRows[$t->id] ?? null;
                if (!$this->matchesPaymentState($row, $paymentState)) continue;
                ++$matched;
                $return = $typeReady && $t->transaction_type === 'return';
                $sign = $return && !$returnsOnly ? -1 : 1;
                $iv = $itemValues[$t->id] ?? null;
                if ($rate !== null && $iv === null) throw new \RuntimeException('A rate-filtered Hotel bill has no matching lines.');
                $base = $rate !== null ? ($iv['item_subtotal'] ?? 0) : $t->subtotal - $t->discount_amount;
                $tax = $rate !== null ? ($iv['item_tax'] ?? 0) : $t->tax_amount;
                $total = $rate !== null ? $base + $tax : $t->total_amount;
                // Footer reconciles to the two exported monetary columns.
                $signedBase = $money($sign * $base);
                $netBase += (int) round((float) $signedBase * 100);
                $signedTax = $money($sign * $tax);
                $signedTotal = $money($sign * $total);
                $netTax += (int) round((float) $signedTax * 100);
                $netTotal += (int) round((float) $signedTotal * 100);
                yield [$safe($t->invoice_number), $return ? 'Credit Note' : 'Sale', $t->created_at?->format('Y-m-d H:i') ?? '',
                    $safe($row['stay']->stay_number ?? ''), $safe($row['stay']->guest_name ?? $t->customer_name),
                    $safe($row['stay']->room?->room_number ?? ''), $safe(\App\Support\PosPaymentLabels::label($t->payment_method)),
                    $safe($t->pra_invoice_number ?? ''), $safe($t->pra_status ?? 'local'),
                    $signedBase, $signedTax, $signedTotal,
                    isset($row['money']) ? $money($row['money']['paid']) : '',
                    isset($row['money']) ? $money($row['money']['balance']) : ''];
            }
        } while ($bills->count() === 250);
        if ($scanned !== $expected) throw new \RuntimeException('Hotel bill count changed inside the report snapshot.');
        yield [];
        yield ['Filtered net total', $money($netTotal / 100)];
        yield ['Filtered net value', $money($netBase / 100)];
        yield ['Exported detail rows', $matched];
        yield ['Filtered net tax', $money($netTax / 100)];
        yield ['Stay payment columns repeat for the same stay; do not add invoice rows. Security deposits are excluded.'];
    }

    protected function archiveRoutePrefix(): string
    {
        return 'pos.hotel.folio-archive';
    }

    private function hotelArchiveActor(): array
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable(\App\Services\PosReconciliationArchive::TABLE), 503);
        $actor = auth('pos')->user();
        abort_unless($actor && (int) $actor->company_id === (int) app('currentCompanyId'), 403);
        $company = Company::findOrFail($actor->company_id);
        $branch = $this->taxReportBranchId();
        $key = \App\Services\PosReconciliationArchive::hotelScopeKey($company, $actor, $branch);
        abort_if($key === null, 403);
        return [$company, $actor, $branch, $key];
    }

    public function createReconciliationArchive(Request $request)
    {
        $this->prepare($request);
        if ($r = $this->planGate('reports_enabled')) return $r;
        [$company, $actor, $branch, $key] = $this->hotelArchiveActor();
        $dates = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'bill_type' => ['nullable', 'in:sales,returns'],
            'payment_method' => ['nullable', 'string', 'max:64'],
        ]);
        $filters = $request->only(['room', 'invoice', 'customer', 'pra_status', 'bill_type', 'payment_state', 'payment_method', 'tax_rate']);
        // Explicit dates override any quick period, and locked stream matches canonical prepare().
        $capture = Request::create('/pos/hotel/folios/csv', 'GET', $filters + [
            'date_from' => $dates['date_from'], 'date_to' => $dates['date_to'], 'period' => 'all', 'stream' => $this->stream,
        ]);
        $id = \App\Services\PosReconciliationArchive::capture([
            'company_id' => $company->id, 'actor_id' => $actor->id, 'branch_id' => $branch, 'scope_key' => $key,
            'date_from' => $dates['date_from'], 'date_to' => $dates['date_to'], 'tab' => $this->stream,
            'source' => 'hotel-folio', 'cashier_scope' => 'hotel-front-desk',
            'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
            'source_complete' => true, 'gap_count' => 0,
        ], function (callable $emit) use ($capture) {
            \App\Services\PosFinancialHistory::consistentReportRead(function () use ($capture, $emit) {
                foreach ($this->hotelFolioArchiveRows($capture, typed: true) as $row) $emit($row);
            });
        });
        try {
            if (config('queue.default') !== 'sync') \App\Jobs\BuildPosReconciliationArchive::dispatch($id);
        } catch (\Throwable $error) {
            report($error);
        }
        return redirect()->route($this->archiveRoutePrefix().'.status', $id);
    }

    protected function scopedReconciliationArchive(string $archive): object
    {
        [$company, $actor, , $key] = $this->hotelArchiveActor();
        $row = \Illuminate\Support\Facades\DB::table(\App\Services\PosReconciliationArchive::TABLE)
            ->where('id', $archive)->where('company_id', $company->id)->where('actor_id', $actor->id)
            ->where('source', 'hotel-folio')->where('expires_at', '>', now())->first();
        abort_unless($row && hash_equals($row->scope_key, $key), 404);
        return $row;
    }

    /**
     * The stay-payment predicate needs the canonical HotelDesk quote and
     * visibility checks; it is not equivalent to a SQL payment sum. Qualify
     * only a small batch, then reuse the normal tax summary on those IDs.
     */
    private function paymentFilteredTaxSummary(Request $request, ?string $rate, array $netting, ?callable $capturePage = null): object
    {
        return \App\Services\PosFinancialHistory::consistentReportRead(function () use ($request, $rate, $netting, $capturePage) {
            $directory = app(HotelBillingDirectory::class);
            $scope = $this->hotelReportQuery($request, $this->stream, $rate !== null, filterPayment: false)->reorder();
            $state = (string) $request->input('payment_state');
            $zero = $this->summarizeTaxReport((clone $scope)->whereRaw('1 = 0'), $rate, $netting);
            // Merge only the fields in the canonical zero summary (not model attributes).
            $totals = $zero->getAttributes();
            foreach ($scope->lazyById(250)->chunk(250) as $bills) {
                $page = $bills->collect();
                $visible = $this->capturedActor === null ? $directory->describe($page)['rows']
                    : $directory->describeForReport($page, $this->capturedActor, $this->taxReportCompanyId(), $this->capturedBranch)['rows'];
                $matched = $page->filter(fn ($bill) => $this->matchesPaymentState($visible[$bill->id] ?? null, $state));
                if ($matched->isEmpty()) continue;
                if ($capturePage !== null) {
                    $capturePage($this->hotelPrintRows($matched, $visible, $rate, $netting));
                }

                $summary = $this->summarizeTaxReport((clone $scope)->whereIn('pos_transactions.id', $matched->pluck('id')), $rate, $netting);
                foreach ($totals as $field => $total) {
                    $totals[$field] = $total + (float) ($summary->{$field} ?? 0);
                }
            }
            if ($rate === null) {
                $totals['total_exempt_other'] = max(0, $totals['total_exempt'] - $totals['total_third_schedule']);
            }

            return (object) $totals;
        });
    }

    private function hotelPrintRows($bills, array $visible, ?string $rate, array $netting): array
    {
        [$typeReady, $returnsOnly] = $netting;
        $itemValues = $rate === null ? [] : $this->getItemLevelValuesForTransactions($bills, $rate);
        $records = [];
        foreach ($bills as $bill) {
            $row = $visible[$bill->id];
            $stay = $row['stay'];
            $credit = $typeReady && $bill->transaction_type === 'return';
            $sign = $credit && !$returnsOnly ? -1 : 1;
            $iv = $itemValues[$bill->id] ?? null;
            $base = $rate === null ? $bill->subtotal - $bill->discount_amount : ($iv['item_subtotal'] ?? 0);
            $tax = $rate === null ? $bill->tax_amount : ($iv['item_tax'] ?? 0);
            $total = $rate === null ? $bill->total_amount : $base + $tax;
            $records[] = [
                'invoice' => $bill->invoice_number, 'fiscal' => $bill->pra_invoice_number,
                'date' => $bill->created_at?->format('d M Y H:i'), 'credit' => $credit,
                'stay' => $stay->stay_number, 'guest' => $stay->guest_name ?? $bill->customer_name,
                'room' => $stay->room?->room_number, 'payment' => \App\Support\PosPaymentLabels::label($bill->payment_method),
                'pra_status' => $bill->pra_status, 'base' => $sign * $base, 'tax' => $sign * $tax, 'total' => $sign * $total,
                'stay_paid' => $row['money']['paid'], 'stay_due' => $row['money']['balance'],
            ];
        }

        return $records;
    }

    public function createPaidPrintSnapshot(Request $request)
    {
        $this->prepare($request);
        if ($r = $this->planGate('reports_enabled')) return $r;
        $request->validate(['payment_state' => ['required', 'in:paid,due']]);
        [$company, $user, $key] = $this->paidPrintActor();
        abort_if(config('queue.default') === 'sync', 503,
            'Hotel detail PDF preparation requires a background queue. Use the Summary PDF or complete CSV export for now.');
        $filters = $request->only(['date_from', 'date_to', 'period', 'room', 'invoice', 'customer', 'pra_status',
            'bill_type', 'payment_state', 'payment_method', 'tax_rate']);
        $filters['stream'] = $this->stream;

        // Freeze relative calendar presets as the user chose them, even if
        // the queue starts tomorrow. Actual membership is captured later,
        // together with the canonical amounts, in the worker's snapshot.
        if (!$request->filled('date_from') && !$request->filled('date_to')) {
            $period = $request->has('period') ? trim((string) $request->input('period')) : 'today';
            $today = today();
            $dates = match ($period) {
                'today' => [$today->toDateString(), null],
                'yesterday' => [$today->copy()->subDay()->toDateString(), $today->copy()->subDay()->toDateString()],
                'weekly' => [$today->copy()->startOfWeek()->toDateString(), null],
                'monthly' => [$today->copy()->startOfMonth()->toDateString(), null],
                'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                    $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
                default => [null, null],
            };
            [$filters['date_from'], $filters['date_to']] = $dates;
            $filters['period'] = 'all';
        }

        $id = \App\Services\HotelPaidPrintSnapshot::enqueue([
            'company_id' => $company->id, 'actor_id' => $user->id, 'scope_key' => $key,
            'branch_id' => app(BranchContextService::class)->getActiveBranchId(),
        ], $filters);
        $this->dispatchHotelPaidPrint($id);

        return redirect()->route('pos.hotel.paid-print.status', $id);
    }

    /**
     * Worker entry only. Actor and tenant come from the reauthorized job, not
     * a browser login or a global impersonation/synthetic session.
     */
    public function captureAuthorizedPaidPrint(array $filters, \App\Models\User $actor, ?int $branch, callable $savePage): array
    {
        $request = Request::create('/pos/hotel/folios/pdf', 'GET', $filters);
        $this->capturedActor = $actor;
        $this->capturedBranch = $branch;
        try {
            HotelAccessService::abortUnlessFrontDesk($actor);
            $this->prepareReportInputs($request, $actor, 'all');
            $request->validate(['payment_state' => ['required', 'in:paid,due']]);
            $rate = $request->filled('tax_rate') ? (string) $request->input('tax_rate') : null;
            $netting = $this->taxReportNettingExprs($request);
            $count = 0;
            $summary = $this->paymentFilteredTaxSummary($request, $rate, $netting, function ($rows) use ($savePage, &$count) {
                $savePage($rows);
                $count += count($rows);
            });
            return [
                'summary' => (array) $summary, 'matched_rows' => $count, 'stream' => $this->stream,
                'payment_state' => $request->input('payment_state'), 'date_label' => $this->getReportDateLabel($request),
                'tax_rate' => $rate, 'bill_type' => $netting[0] ? $request->input('bill_type') : null,
                'captured_at' => now()->toIso8601String(),
            ];
        } finally {
            $this->capturedActor = null;
            $this->capturedBranch = null;
        }
    }

    private function dispatchHotelPaidPrint(string $snapshot): void
    {
        try {
            if (config('queue.default') !== 'sync') {
                \App\Jobs\BuildHotelPaidPrintSnapshot::dispatch($snapshot);
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public function paidPrintStatus(string $snapshot)
    {
        [, , $row] = $this->scopedPaidPrintSnapshot($snapshot);
        $retry = \App\Services\HotelPaidPrintSnapshot::requestRetry($snapshot) && config('queue.default') !== 'sync';

        return response()->view('pos.hotel.paid-print-status', compact('row', 'retry'))->header('Cache-Control', 'private, no-store');
    }

    public function retryPaidPrintSnapshot(string $snapshot)
    {
        $this->scopedPaidPrintSnapshot($snapshot);
        if (\App\Services\HotelPaidPrintSnapshot::requestRetry($snapshot)) {
            $this->dispatchHotelPaidPrint($snapshot);
        }
        return redirect()->route('pos.hotel.paid-print.status', $snapshot);
    }

    public function paidPrintSnapshot(string $snapshot, int $part)
    {
        [$company, , $row] = $this->scopedPaidPrintSnapshot($snapshot);
        abort_unless($row->status === 'ready', 409);
        $manifest = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->manifest), true, flags: JSON_THROW_ON_ERROR);
        $rows = \App\Services\HotelPaidPrintSnapshot::part($row, $part);
        $next = $part < (int) $row->parts ? route('pos.hotel.paid-print.download', [$snapshot, $part + 1]) : null;
        $parts = max(1, (int) $row->parts);
        $summary = (object) $manifest['summary'];
        $taxRateFilter = $manifest['tax_rate'];
        $taxRateLabel = $taxRateFilter === null ? __('pos.tr_all_taxes')
            : ($taxRateFilter === 'exempt' ? __('pos.tr_exempt_only') : __('pos.tr_tax_rate_pct', ['rate' => $taxRateFilter]));
        $billTypeFilter = $manifest['bill_type'];

        $filename = 'Hotel-Bills-'.$manifest['payment_state'].'-Part-'.$part.'.pdf';
        $locale = app()->getLocale();
        $pdfLocale = \App\Support\PosLocale::normalize($locale);
        $data = compact('company', 'manifest', 'rows', 'part', 'parts', 'next', 'summary', 'taxRateLabel',
            'taxRateFilter', 'billTypeFilter');
        $bytes = \App\Services\HotelPaidPrintSnapshot::sealedPdf(
            $row, $part, $pdfLocale,
            function () use ($data, $filename, $locale, $pdfLocale): string {
                app()->setLocale($pdfLocale);
                try {
                    return (string) $this->renderReportPdf('pos.hotel.paid-print-pdf', $data, $filename, 'landscape')->getContent();
                } finally {
                    app()->setLocale($locale);
                }
            },
            function () use ($snapshot, $row): void {
                [, , $fresh] = $this->scopedPaidPrintSnapshot($snapshot);
                abort_unless($fresh->status === 'ready' && $fresh->lease_id === $row->lease_id, 404);
            },
        );

        // The decrypted PDF stays in memory; Symfony handles GET Range,
        // If-Range, HEAD and unsatisfiable ranges on these stable bytes.
        $memory = new \SplTempFileObject(-1);
        if ($memory->fwrite($bytes) !== strlen($bytes)) throw new \RuntimeException('Could not prepare the Hotel PDF response.');
        $response = new \Symfony\Component\HttpFoundation\BinaryFileResponse($memory, 200, [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
        ], false, null, false, false);
        $response->setContentDisposition('attachment', $filename);
        return $response->setEtag(hash('sha256', $bytes));
    }

    private function scopedPaidPrintSnapshot(string $snapshot): array
    {
        [$company, $user, $key] = $this->paidPrintActor();
        $row = \Illuminate\Support\Facades\DB::table(\App\Services\HotelPaidPrintSnapshot::TABLE)->where('id', $snapshot)
            ->where('company_id', $company->id)->where('actor_id', $user->id)->where('expires_at', '>', now())->first();
        abort_unless($row && hash_equals($row->scope_key, $key), 404);

        return [$company, $user, $row];
    }

    private function paidPrintActor(): array
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable(\App\Services\HotelPaidPrintSnapshot::TABLE), 503);
        $user = auth('pos')->user();
        HotelAccessService::abortUnlessFrontDesk($user);
        $company = Company::findOrFail(app('currentCompanyId'));
        $branch = app(BranchContextService::class)->getActiveBranchId();
        $scope = \App\Services\PosReconciliationArchive::scopeKey($company, $user, $branch);
        abort_unless($scope !== null, 403);

        return [$company, $user, $scope];
    }

    public function pdf(Request $request)
    {
        $this->prepare($request);
        if ($r = $this->planGate('reports_enabled')) return $r;
        abort_if($request->boolean('parts') && !$request->boolean('summary') && $request->filled('payment_state'), 422,
            'Printable detail parts do not yet support the stay payment-state filter. Use the Summary PDF or paged CSV for the complete filtered report.');
        $resolver = $request->filled('payment_state')
            ? fn ($rate, $netting) => $this->paymentFilteredTaxSummary($request, $rate, $netting) : null;
        [$data, $filename] = $this->buildTaxReportPdfData($request, 'pos.hotel.folios.pdf',
            ['stream', 'invoice', 'room', 'pra_status', 'payment_state'], $resolver);
        $data['directory'] = $data['summaryOnly'] ? ['rows' => []] : app(HotelBillingDirectory::class)->describe($data['transactions']);
        $data['stream'] = $this->stream;

        return $this->renderReportPdf('pos.hotel.bills-pdf', $data, $filename, $data['summaryOnly'] ? 'portrait' : 'landscape');
    }
}
