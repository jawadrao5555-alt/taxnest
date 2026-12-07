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

    // IDs must come from the diagnostic's already scoped company list.
    public function read(array $ids, Carbon $from, Carbon $to): array
    {
        if (! $ids) {
            return [];
        }
        $range = [$from->toDateString(), $to->toDateString()];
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
                ? 'COALESCE(business_date, DATE(created_at))' : 'DATE(created_at)';
            $live = DB::table('pos_transactions')->whereIn('company_id', $ids)->where('status', 'completed')
                ->whereBetween(DB::raw($day), $range)->groupBy('company_id', DB::raw($day))
                ->selectRaw("company_id, $day as report_day, COUNT(*) as n, SUM(total_amount) as amount")->get();
        }
        if (Schema::hasColumns('pos_day_close_reports', ['company_id', 'report_date', 'total_invoices', 'total_amount'])) {
            $fields = array_intersect(['cash_amount', 'card_amount', 'other_amount', 'returns_amount', 'expected_cash', 'counted_cash', 'cash_variance'], Schema::getColumnListing('pos_day_close_reports'));
            $extra = implode('', array_map(fn ($field) => ", MAX($field) as $field", $fields));
            // Multiple closes can overlap. Never combine shop and branch snapshots.
            $closed = DB::table('pos_day_close_reports')->whereIn('company_id', $ids)
                ->whereBetween('report_date', $range)->groupBy('company_id', 'report_date')
                ->selectRaw('company_id, report_date as report_day, COUNT(*) as copies, MAX(total_invoices) as n, MAX(total_amount) as amount'.$extra)->get();
        }
        if (Schema::hasColumns('pos_rider_settlements', ['company_id', 'business_date', 'panel', 'bill_count', 'total_amount'])) {
            $receipts = DB::table('pos_rider_settlements')->whereIn('company_id', $ids)->where('panel', 'pra')
                ->whereBetween('business_date', $range)->groupBy('company_id', 'business_date')
                ->selectRaw('company_id, business_date as report_day, COUNT(*) as n, SUM(bill_count) as bill_entries, SUM(total_amount) as amount')->get();

            // The settlement UI can select several bills while a partial cash
            // handover fully settles only some of them. bill_count deliberately
            // stores the latter. Allocation history is the only retained source
            // that tells us how many bills actually received cash; the original
            // selection and a later dashboard count are not historical fields.
            // Keep this diagnostic bounded and return an explicit limited state
            // instead of presenting a partial sample as an exact total.
            if (Schema::hasColumn('pos_rider_settlements', 'allocation')) {
                $detailRows = DB::table('pos_rider_settlements')
                    ->whereIn('company_id', $ids)->where('panel', 'pra')
                    ->whereBetween('business_date', $range)
                    ->select(['company_id', 'business_date', 'allocation'])
                    ->limit(self::SETTLEMENT_DETAIL_LIMIT + 1)->get();
                $receiptDetailsLimited = $detailRows->count() > self::SETTLEMENT_DETAIL_LIMIT;
                $receiptDetails = [];
                foreach ($detailRows->take(self::SETTLEMENT_DETAIL_LIMIT) as $row) {
                    $key = $row->company_id.'|'.$row->business_date;
                    $receiptDetails[$key] ??= ['allocation_entries' => 0, 'invalid_allocations' => 0, 'limited' => $receiptDetailsLimited];
                    $allocation = json_decode((string) $row->allocation, true);
                    if (! is_array($allocation)) {
                        $receiptDetails[$key]['invalid_allocations']++;
                        continue;
                    }
                    $receiptDetails[$key]['allocation_entries'] += count(array_filter(
                        $allocation,
                        static fn ($entry) => is_array($entry) && isset($entry['bill_id'], $entry['amount'])
                    ));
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
                    ['allocation', 'outstanding_after', 'receipt_kind', 'branch_id', 'rider_id'],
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
                $receiptSelect = [...$receiptColumns, ...array_diff($optional, ['allocation'])];
                if (in_array('allocation', $optional, true)) {
                    $receiptSelect[] = DB::raw('CASE WHEN LENGTH(allocation) <= '.self::SETTLEMENT_ALLOCATION_BYTES.' THEN allocation ELSE NULL END AS allocation');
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
                    $allocationStatus = in_array('allocation', $optional, true) ? 'Complete' : 'Unavailable';
                    $allocationEntries = null;
                    if ($allocationStatus === 'Complete') {
                        $allocation = $row->allocation === null
                            ? null : json_decode((string) $row->allocation, true, 16);
                        if (! is_array($allocation) || ! array_is_list($allocation)
                            || count($allocation) > self::SETTLEMENT_ALLOCATION_ENTRIES) {
                            $allocationStatus = $row->allocation === null
                                ? 'Unavailable or over size limit' : 'Invalid allocation history';
                        } else {
                            $billIds = [];
                            foreach ($allocation as $entry) {
                                $billId = is_array($entry) ? filter_var($entry['bill_id'] ?? null, FILTER_VALIDATE_INT) : false;
                                if ($billId === false || $billId < 1 || ! is_numeric($entry['amount'] ?? null)
                                    || isset($billIds[$billId])) {
                                    $allocationStatus = 'Invalid allocation history';
                                    break;
                                }
                                $billIds[$billId] = true;
                            }
                            if ($allocationStatus === 'Complete') {
                                $allocationEntries = count($allocation);
                            }
                        }
                    }
                    $kind = in_array($row->receipt_kind ?? null, ['rider', 'shop'], true)
                        ? $row->receipt_kind : 'legacy';
                    $occurredAt = preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d/', (string) $row->created_at)
                        ? substr((string) $row->created_at, 0, 19) : null;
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
                $receiptDetail = is_array($receiptDetails) ? ($receiptDetails[$k] ?? ['allocation_entries' => 0, 'invalid_allocations' => 0, 'limited' => $receiptDetailsLimited]) : null;
                $receiptRows = is_array($receiptDrillDown) ? ($receiptDrillDown[$k] ?? []) : [];
                $riderBalances = is_array($riderBalanceSnapshots) ? array_values($riderBalanceSnapshots[$k] ?? []) : [];
                $riderBalanceGapCount = (int) ($riderBalanceGaps[$k] ?? 0);
                $undated = $undatedReceipts?->get($id);
                $undatedBalances = $undatedRiderBalanceEvents?->get($id);
                $single = (int) ($c->copies ?? 0) === 1;
                $count = $live === null ? null : (int) ($l->n ?? 0);
                $amount = $live === null ? null : ($l ? $l->amount : 0);
                $status = match (true) {
                    $closed === null || $live === null => 'Source unavailable',
                    ! $c => 'No saved close',
                    ! $single => 'Multiple closes, review branches',
                    ! isset($c->n, $c->amount, $amount) => 'Incomplete amounts',
                    ! $count && ((int) $c->n || (float) $c->amount) => 'Saved sales, no retained completed rows',
                    $count !== (int) $c->n || round((float) $amount, 2) !== round((float) $c->amount, 2) => 'Figures differ',
                    default => 'Figures agree',
                };
                $out[$id][] = [
                    'day' => $day, 'status' => $status, 'rows' => $count, 'amount' => $amount,
                    'closed_bills' => $single ? $c->n : null, 'closed_amount' => $single ? $c->amount : null,
                    'closing' => $single ? array_intersect_key((array) $c, array_flip($fields)) : [],
                    'receipts' => $receipts === null ? null : (int) ($r->n ?? 0),
                    'bill_entries' => $r?->bill_entries, 'received' => $r?->amount,
                    // Compatibility: bill_entries remains available to existing
                    // consumers, while this name states its actual meaning.
                    'fully_settled_bills' => $r?->bill_entries,
                    'allocation_entries' => $receiptDetail && ! $receiptDetail['limited'] && ! $receiptDetail['invalid_allocations']
                        ? $receiptDetail['allocation_entries'] : null,
                    'settlement_detail_status' => $receiptDetail === null ? 'Unavailable'
                        : ($receiptDetail['limited'] ? 'Limited'
                            : ($receiptDetail['invalid_allocations'] ? 'Invalid allocation history' : 'Complete')),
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
}
