<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SalesEvidence
{
    private const SETTLEMENT_DETAIL_LIMIT = 5000;
    private const SETTLEMENT_RECEIPT_LIMIT = 200;
    private const SETTLEMENT_ALLOCATION_BYTES = 65536;
    private const SETTLEMENT_ALLOCATION_ENTRIES = 500;
    private const SETTLEMENT_SCOPE_BYTES = 4096;

    // IDs must come from the diagnostic's already scoped company list.
    public function read(array $ids, Carbon $from, Carbon $to): array
    {
        if (! $ids) {
            return [];
        }
        $range = [$from->toDateString(), $to->toDateString()];
        $comparisons = app(PraDayCloseComparison::class)->read($ids, $range);
        $fields = [];
        $live = $closed = $receipts = $receiptDetails = $undatedReceipts = null;
        $receiptDrillDown = null;
        $receiptDrillDownReason = 'Settlement receipt source is unavailable.';
        $receiptDrillDownLimited = false;
        $riderBalanceSnapshots = null;
        $riderBalanceGaps = [];
        $riderBalanceReason = 'Rider after-balance source is unavailable.';
        $undatedRiderBalanceEvents = null;
        $receiptDetailsLimited = false;
        if (Schema::hasColumns('pos_transactions', ['company_id', 'status', 'total_amount', 'created_at'])) {
            $day = Schema::hasColumn('pos_transactions', 'business_date')
                ? 'DATE(COALESCE(business_date, created_at))' : 'DATE(created_at)';
            $live = DB::table('pos_transactions')->whereIn('company_id', $ids)->where('status', 'completed')
                ->whereBetween(DB::raw($day), $range)->groupBy('company_id', DB::raw($day))
                ->selectRaw("company_id, $day as report_day, COUNT(*) as n, SUM(total_amount) as amount")->get();
        }
        if (Schema::hasColumns('pos_day_close_reports', ['company_id', 'report_date', 'total_invoices', 'total_amount'])) {
            $fields = array_intersect(['cash_amount', 'card_amount', 'other_amount', 'returns_amount', 'expected_cash', 'counted_cash', 'cash_variance'], Schema::getColumnListing('pos_day_close_reports'));
            $extra = implode('', array_map(fn ($field) => ", MAX($field) as $field", $fields));
            // Multiple closes can overlap. Never combine shop and branch snapshots.
            $closed = DB::table('pos_day_close_reports')->whereIn('company_id', $ids)
                ->where('report_date', '>=', $range[0])->where('report_date', '<', $to->copy()->addDay()->toDateString())
                ->groupBy('company_id', DB::raw('DATE(report_date)'))
                ->selectRaw('company_id, DATE(report_date) as report_day, COUNT(*) as copies, MAX(total_invoices) as n, MAX(total_amount) as amount'.$extra)->get();
        }
        if (Schema::hasColumns('pos_rider_settlements', ['company_id', 'business_date', 'panel', 'bill_count', 'total_amount'])) {
            $receipts = DB::table('pos_rider_settlements')->whereIn('company_id', $ids)->where('panel', 'pra')
                ->whereBetween('business_date', $range)->groupBy('company_id', 'business_date')
                ->selectRaw('company_id, business_date as report_day, COUNT(*) as n, SUM(bill_count) as bill_entries, SUM(total_amount) as amount')->get();

            // The settlement UI can select several bills while a partial cash
            // handover fully settles only some of them. bill_count deliberately
            // stores the latter. Allocation history is the only retained source
            // that tells us how many bills actually received cash. A receipt
            // scope snapshot is separate from its allocation and current counts.
            // Keep this diagnostic bounded and return an explicit limited state
            // instead of presenting a partial sample as an exact total.
            $hasAllocation = Schema::hasColumn('pos_rider_settlements', 'allocation');
            if ($hasAllocation) {
                $boundedAllocation = DB::raw('CASE WHEN LENGTH(allocation) <= '.self::SETTLEMENT_ALLOCATION_BYTES.' THEN allocation ELSE NULL END AS allocation');
                $detailRows = DB::table('pos_rider_settlements')
                    ->whereIn('company_id', $ids)->where('panel', 'pra')
                    ->whereBetween('business_date', $range)
                    ->select(['company_id', 'business_date', $boundedAllocation])
                    ->limit(self::SETTLEMENT_DETAIL_LIMIT + 1)->get();
                $receiptDetailsLimited = $detailRows->count() > self::SETTLEMENT_DETAIL_LIMIT;
                $receiptDetails = [];
                foreach ($detailRows->take(self::SETTLEMENT_DETAIL_LIMIT) as $row) {
                    $key = $row->company_id.'|'.$row->business_date;
                    $receiptDetails[$key] ??= ['allocation_entries' => 0, 'allocation_status' => 'Complete'];
                    [$allocationStatus, $allocationEntries] = $this->readAllocation($row->allocation, true);
                    if ($allocationStatus !== 'Complete') {
                        if ($receiptDetails[$key]['allocation_status'] === 'Complete' || $allocationStatus === 'Invalid allocation history') {
                            $receiptDetails[$key]['allocation_status'] = $allocationStatus;
                        }
                        continue;
                    }
                    $receiptDetails[$key]['allocation_entries'] += $allocationEntries;
                }
            }

            $undatedReceipts = DB::table('pos_rider_settlements')
                ->whereIn('company_id', $ids)->where('panel', 'pra')->whereNull('business_date')
                ->groupBy('company_id')
                ->selectRaw('company_id, COUNT(*) as n, SUM(total_amount) as amount')->get()->keyBy('company_id');

            $receiptColumns = ['id', 'company_id', 'business_date', 'panel', 'bill_count', 'total_amount', 'created_at'];
            if (! Schema::hasColumns('pos_rider_settlements', $receiptColumns)) {
                $receiptDrillDownReason = 'Receipt identifiers or timestamps are not retained in this schema.';
            } else {
                $optional = array_values(array_intersect(
                    ['allocation', 'outstanding_after', 'receipt_kind', 'branch_id', 'rider_id', 'scope_snapshot'],
                    Schema::getColumnListing('pos_rider_settlements')
                ));
                $hasRiderBalance = count(array_intersect(['rider_id', 'outstanding_after'], $optional)) === 2;
                if ($hasRiderBalance) {
                    $riderBalanceSnapshots = [];
                    $riderBalanceReason = null;
                    $undatedRiderBalanceEvents = DB::table('pos_rider_settlements')
                        ->whereIn('company_id', $ids)->where('panel', 'pra')->whereNull('business_date')
                        ->whereNotNull('rider_id')->whereNotNull('outstanding_after')
                        ->groupBy('company_id')->selectRaw('company_id, COUNT(*) as n')
                        ->get()->keyBy('company_id');
                } else {
                    $riderBalanceReason = 'Rider ID or receipt after-balance is not retained in this schema.';
                }
                $receiptSelect = [...$receiptColumns, ...array_diff($optional, ['allocation', 'scope_snapshot'])];
                if ($hasAllocation) {
                    $receiptSelect[] = $boundedAllocation;
                }
                if (in_array('scope_snapshot', $optional, true)) {
                    $receiptSelect[] = DB::raw('CASE WHEN LENGTH(scope_snapshot) <= '.self::SETTLEMENT_SCOPE_BYTES.' THEN scope_snapshot ELSE NULL END AS scope_snapshot');
                    $receiptSelect[] = DB::raw('LENGTH(scope_snapshot) AS scope_snapshot_bytes');
                }
                $receiptRows = DB::table('pos_rider_settlements')
                    ->whereIn('company_id', $ids)->where('panel', 'pra')
                    ->whereBetween('business_date', $range)
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->limit(self::SETTLEMENT_RECEIPT_LIMIT + 1)
                    ->get($receiptSelect);
                $receiptDrillDownLimited = $receiptRows->count() > self::SETTLEMENT_RECEIPT_LIMIT;
                $receiptDrillDown = [];
                foreach ($receiptRows->take(self::SETTLEMENT_RECEIPT_LIMIT) as $row) {
                    $key = $row->company_id.'|'.$row->business_date;
                    [$allocationStatus, $allocationEntries] = $this->readAllocation($row->allocation ?? null, $hasAllocation);
                    $kind = in_array($row->receipt_kind ?? null, ['rider', 'shop'], true)
                        ? $row->receipt_kind : 'legacy';
                    $occurredAt = preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d/', (string) $row->created_at)
                        ? substr((string) $row->created_at, 0, 19) : null;
                    [$scopeStatus, $scopeSnapshot, $scopeReason] = $this->readScopeSnapshot(
                        in_array('scope_snapshot', $optional, true) ? ($row->scope_snapshot ?? null) : null,
                        in_array('scope_snapshot', $optional, true) ? ($row->scope_snapshot_bytes ?? null) : null,
                        (string) $row->business_date,
                        (string) $row->panel,
                        in_array('scope_snapshot', $optional, true)
                    );
                    if ($hasRiderBalance && ($kind === 'rider' || isset($row->rider_id) || isset($row->outstanding_after))) {
                        if (isset($row->rider_id, $row->outstanding_after) && (int) $row->rider_id > 0
                            && is_numeric($row->outstanding_after) && $occurredAt !== null) {
                            $riderId = (int) $row->rider_id;
                            // Rows are newest-first. Keep the latest retained
                            // after-balance event per rider for this business day.
                            // outstanding_after is the rider's whole khata after
                            // this receipt; it is never a branch balance.
                            $riderBalanceSnapshots[$key] ??= [];
                            $riderBalanceSnapshots[$key][$riderId] ??= [
                                'rider_id' => $riderId,
                                'receipt_id' => (int) $row->id,
                                'as_of' => $occurredAt,
                                'outstanding_after' => $row->outstanding_after,
                                'scope' => 'Whole rider khata after this receipt',
                            ];
                        } else {
                            $riderBalanceGaps[$key] = ($riderBalanceGaps[$key] ?? 0) + 1;
                        }
                    }
                    $receiptDrillDown[$key][] = [
                        'receipt_id' => (int) $row->id,
                        'occurred_at' => $occurredAt,
                        'kind' => $kind,
                        'branch_id' => isset($row->branch_id) ? (int) $row->branch_id : null,
                        'amount' => $row->total_amount,
                        'allocation_entries' => $allocationEntries,
                        'allocation_status' => $allocationStatus,
                        'fully_settled_bills' => (int) $row->bill_count,
                        'partial' => $allocationEntries === null ? null : $allocationEntries > (int) $row->bill_count,
                        'outstanding_after' => isset($row->outstanding_after) ? $row->outstanding_after : null,
                        // There is no supported immutable reversal event source
                        // for POS cash receipts. Returns and later bill changes
                        // are different events and must never be labelled as a
                        // receipt reversal by inference.
                        'reversal_evidence' => 'Unavailable',
                        'scope_snapshot_status' => $scopeStatus,
                        'scope_snapshot_reason' => $scopeReason,
                        'scope_snapshot' => $scopeSnapshot,
                    ];
                }
            }
        }
        $key = fn ($row) => $row->company_id.'|'.$row->report_day;
        $live = $live?->keyBy($key);
        $closed = $closed?->keyBy($key);
        $receipts = $receipts?->keyBy($key);
        $out = [];
        foreach ($ids as $id) {
            for ($date = $from->copy()->startOfDay(); $date->toDateString() <= $range[1]; $date->addDay()) {
                $day = $date->toDateString();
                $k = $id.'|'.$day;
                $l = $live?->get($k);
                $c = $closed?->get($k);
                $r = $receipts?->get($k);
                $receiptDetail = $receiptDetails[$k] ?? ['allocation_entries' => 0, 'allocation_status' => 'Complete'];
                $settlementDetailStatus = $receiptDetails === null ? 'Unavailable'
                    : ($receiptDetailsLimited ? 'Limited' : $receiptDetail['allocation_status']);
                $receiptRows = is_array($receiptDrillDown) ? ($receiptDrillDown[$k] ?? []) : [];
                $riderBalances = is_array($riderBalanceSnapshots) ? array_values($riderBalanceSnapshots[$k] ?? []) : [];
                $riderBalanceGapCount = (int) ($riderBalanceGaps[$k] ?? 0);
                $undated = $undatedReceipts?->get($id);
                $undatedBalances = $undatedRiderBalanceEvents?->get($id);
                $single = (int) ($c->copies ?? 0) === 1;
                $count = $live === null ? null : (int) ($l->n ?? 0);
                $amount = $live === null ? null : ($l ? $l->amount : 0);
                $comparison = $comparisons['days'][$k] ?? [];
                $results = array_column($comparison, 'status');
                $verified = count(array_keys($results, 'Match', true));
                $status = match (true) {
                    in_array('Difference', $results, true) => 'PRA branch figures differ',
                    $verified > 0 && $verified === count($results) => 'PRA scope figures agree',
                    $comparison !== [] => 'Incomplete PRA scope evidence',
                    $closed === null || $live === null => 'Source unavailable',
                    ! $c => 'No saved close',
                    ! $single => 'Multiple closes, review branches',
                    ! isset($c->n, $c->amount, $amount) => 'Incomplete amounts',
                    ! $count && ((int) $c->n || (float) $c->amount) => 'Saved sales, no retained completed rows',
                    default => 'PRA comparison unavailable',
                };
                $out[$id][] = [
                    'day' => $day, 'status' => $status, 'rows' => $count, 'amount' => $amount,
                    'closed_bills' => $single ? $c->n : null, 'closed_amount' => $single ? $c->amount : null,
                    'pra_day_close' => $comparison,
                    'verified_pra_day_close_scopes' => $verified,
                    'pra_day_close_missing' => $comparison === []
                        ? ($comparisons['missing'] ?? 'No retained PRA bill or saved close for this business date.') : null,
                    'closing' => $single ? array_intersect_key((array) $c, array_flip($fields)) : [],
                    'receipts' => $receipts === null ? null : (int) ($r->n ?? 0),
                    'bill_entries' => $r?->bill_entries, 'received' => $r?->amount,
                    // Compatibility: bill_entries remains available to existing
                    // consumers, while this name states its actual meaning.
                    'fully_settled_bills' => $r?->bill_entries,
                    'allocation_entries' => $settlementDetailStatus === 'Complete' ? $receiptDetail['allocation_entries'] : null,
                    'settlement_detail_status' => $settlementDetailStatus,
                    'original_open_bills' => null,
                    'selected_bills' => null,
                    'current_dashboard_open_bills' => null,
                    'undated_receipts' => $undatedReceipts === null ? null : (int) ($undated->n ?? 0),
                    'undated_received' => $undated?->amount,
                    'settlement_receipts' => $receiptRows,
                    'receipt_detail_status' => $receiptDrillDown === null ? 'Unavailable'
                        : ($receiptDrillDownLimited ? 'Limited' : 'Complete'),
                    'receipt_detail_reason' => $receiptDrillDown === null ? $receiptDrillDownReason
                        : ($receiptDrillDownLimited ? 'Only the newest '.self::SETTLEMENT_RECEIPT_LIMIT.' receipts in the selected scope are shown.' : null),
                    'reversal_evidence_status' => 'Unavailable',
                    'reversal_evidence_reason' => 'No supported immutable POS receipt reversal event source is retained.',
                    'rider_balance_snapshots' => $riderBalances,
                    'rider_balance_status' => $riderBalanceSnapshots === null ? 'Unavailable'
                        : ($receiptDrillDownLimited ? 'Limited' : ($riderBalanceGapCount ? 'Incomplete'
                            : ($riderBalances ? 'Complete' : 'No retained snapshot'))),
                    'rider_balance_reason' => $riderBalanceSnapshots === null ? $riderBalanceReason
                        : ($receiptDrillDownLimited ? 'Snapshots cover only riders present in the newest '.self::SETTLEMENT_RECEIPT_LIMIT.' receipts in the selected scope.'
                            : ($riderBalanceGapCount ? $riderBalanceGapCount.' rider receipt(s) lack a usable retained rider ID, timestamp or after-balance.'
                                : ($riderBalances ? null : 'No dated rider after-balance event is retained for this day.'))),
                    'undated_rider_balance_events' => $undatedRiderBalanceEvents === null ? null : (int) ($undatedBalances->n ?? 0),
                    'branch_balance_status' => 'Unavailable',
                    'branch_balance_reason' => 'Receipts may retain a branch ID, but outstanding_after is a whole-rider khata snapshot, not a branch balance.',
                ];
            }
        }

        return $out;
    }

    private function readAllocation(?string $raw, bool $columnExists): array
    {
        if (! $columnExists) {
            return ['Unavailable', null];
        }
        if ($raw === null || strlen($raw) > self::SETTLEMENT_ALLOCATION_BYTES) {
            return ['Unavailable or over size limit', null];
        }
        $allocation = json_decode($raw, false, 16);
        if (! is_array($allocation) || count($allocation) > self::SETTLEMENT_ALLOCATION_ENTRIES) {
            return ['Invalid allocation history', null];
        }
        $billIds = [];
        foreach ($allocation as $entry) {
            $billId = is_object($entry) ? filter_var($entry->bill_id ?? null, FILTER_VALIDATE_INT) : false;
            $amount = $entry->amount ?? null;
            if ($billId === false || $billId < 1 || ! is_numeric($amount)
                || ! is_finite((float) $amount) || (float) $amount <= 0
                || isset($billIds[$billId])) {
                return ['Invalid allocation history', null];
            }
            $billIds[$billId] = true;
        }

        return ['Complete', count($allocation)];
    }

    /** Return fixed, numeric receipt scope only; never pass arbitrary JSON on. */
    private function readScopeSnapshot(mixed $raw, mixed $bytes, string $businessDate, string $panel, bool $columnExists): array
    {
        if (! $columnExists) return ['Unavailable', null, 'Scope snapshot column is unavailable.'];
        if ($bytes === null) return ['Unavailable', null, 'Legacy receipt: no forward scope snapshot was retained.'];
        if ((int) $bytes > self::SETTLEMENT_SCOPE_BYTES || $raw === null) {
            return ['Unavailable', null, 'Scope snapshot exceeds the safe display limit.'];
        }
        $data = json_decode((string) $raw, true, 16);
        $integer = static fn ($value) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $open = is_array($data) ? $integer($data['open_bill_count'] ?? null) : false;
        $selected = is_array($data) ? $integer($data['selected_bill_count'] ?? null) : false;
        $date = is_array($data) ? (string) ($data['business_date'] ?? '') : '';
        $captured = is_array($data) ? (string) ($data['captured_at'] ?? '') : '';
        if (! is_array($data) || ($data['version'] ?? null) !== 1
            || ! in_array($data['source'] ?? null, ['shop', 'rider'], true)
            || ! in_array($data['selection_mode'] ?? null, ['selected', 'all_open', 'all_preview'], true)
            || ! in_array($data['billing_scope'] ?? null, ['local', 'pra', 'both', 'fbr'], true)
            || ($data['panel'] ?? null) !== $panel || $date !== $businessDate
            || $open === false || $selected === false || $selected > $open
            || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $captured)) {
            return ['Invalid', null, 'Retained scope snapshot failed fixed-schema validation.'];
        }

        return ['Complete', [
            'captured_at' => substr($captured, 0, 19),
            'source' => $data['source'],
            'selection_mode' => $data['selection_mode'],
            'billing_scope' => $data['billing_scope'],
            'open_bill_count' => $open,
            'selected_bill_count' => $selected,
            'date_from' => preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($data['date_from'] ?? '')) ? $data['date_from'] : null,
            'date_to' => preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($data['date_to'] ?? '')) ? $data['date_to'] : null,
            'reference_filtered' => ($data['reference_filtered'] ?? false) === true,
        ], null];
    }
}
