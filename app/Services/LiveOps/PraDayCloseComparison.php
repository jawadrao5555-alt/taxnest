<?php

namespace App\Services\LiveOps;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Compares retained PRA sale counts and net bill amounts, never customer or receipt details. */
final class PraDayCloseComparison
{
    private const MAX_GROUPS = 5000;

    public function read(array $companyIds, array $dates): array
    {
        $billTable = 'pos_transactions';
        $closeTable = 'pos_day_close_reports';
        if (!Schema::hasColumns($billTable, ['company_id', 'branch_id', 'business_date', 'invoice_mode', 'transaction_type', 'is_archived', 'total_amount'])
            || !Schema::hasColumns($closeTable, ['company_id', 'branch_id', 'report_date', 'total_invoices', 'total_amount'])) {
            return ['missing' => 'Required branch, business date or bill evidence columns are unavailable.'];
        }

        // performDayClose counts sales (including legacy invoice_mode NULL), subtracts returns,
        // and uses the stored business date. Calendar dates and completed-only totals differ.
        // SQLite and older stores can retain the midnight time from Eloquent date casts.
        // The half-open range includes the last business day without wrapping indexed predicates.
        $after = Carbon::parse($dates[1])->addDay()->toDateString();
        $bills = DB::table($billTable)->whereIn('company_id', $companyIds)
            ->where('business_date', '>=', $dates[0])->where('business_date', '<', $after)
            ->where(fn ($query) => $query->where('invoice_mode', 'pra')->orWhereNull('invoice_mode'))
            ->groupBy('company_id', DB::raw('DATE(business_date)'), DB::raw('COALESCE(branch_id, 0)'))
            ->selectRaw("company_id, DATE(business_date) AS day, COALESCE(branch_id, 0) AS branch_id,
                SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE 1 END) AS sales,
                SUM(CASE WHEN transaction_type = 'return' THEN -total_amount ELSE total_amount END) AS net,
                COUNT(*) - COUNT(total_amount) AS missing_amounts,
                SUM(CASE WHEN is_archived = 1 THEN 1 ELSE 0 END) AS archived")
            ->limit(self::MAX_GROUPS + 1)->get();
        $closes = DB::table($closeTable)->whereIn('company_id', $companyIds)
            ->where('report_date', '>=', $dates[0])->where('report_date', '<', $after)
            ->groupBy('company_id', DB::raw('DATE(report_date)'), DB::raw('COALESCE(branch_id, 0)'))
            ->selectRaw('company_id, DATE(report_date) AS day, COALESCE(branch_id, 0) AS branch_id, COUNT(*) AS copies, MAX(total_invoices) AS sales, MAX(total_amount) AS net')
            ->limit(self::MAX_GROUPS + 1)->get();
        if ($bills->count() > self::MAX_GROUPS || $closes->count() > self::MAX_GROUPS) {
            return ['missing' => 'Too many branch and date groups. Select fewer companies or dates.'];
        }

        $groups = [];
        foreach (['bill' => $bills, 'close' => $closes] as $source => $rows) {
            foreach ($rows as $row) {
                $groups[$row->company_id.'|'.$row->day][(int) $row->branch_id][$source] = $row;
            }
        }
        $days = [];
        foreach ($groups as $day => $branches) {
            ksort($branches);
            foreach ($branches as $branch => $pair) {
                $bill = $pair['bill'] ?? null;
                $close = $pair['close'] ?? null;
                $missing = match (true) {
                    !$close => 'No saved close for this scope.',
                    (int) $close->copies !== 1 => 'Overlapping saved closes.',
                    // The close writer can include legacy NULL-branch bills in a branch close.
                    // A company-wide close can include every branch. Neither attributes those bills to a branch.
                    $branch > 0 && isset($branches[0]['bill']) => 'Legacy bills lack a unique branch attribution.',
                    $branch === 0 && count($branches) > 1 => 'Company-wide and branch scopes overlap.',
                    !$bill => 'No retained PRA bills for this scope.',
                    (int) $bill->archived > 0 => 'Archived bills require historical close attribution.',
                    (int) $bill->missing_amounts > 0 || !isset($close->sales, $close->net, $bill->net) => 'A required count or amount is missing.',
                    default => null,
                };
                $status = 'Missing evidence';
                if ($missing === null) {
                    $status = (int) $bill->sales === (int) $close->sales
                        && round((float) $bill->net, 2) === round((float) $close->net, 2) ? 'Match' : 'Difference';
                }
                $days[$day][] = [
                    'branch_id' => $branch, 'status' => $status, 'reason' => $missing,
                    'bill_count' => $bill ? (int) $bill->sales : null,
                    'bill_net' => $bill && !(int) $bill->missing_amounts ? $bill->net : null,
                    'saved_count' => $close && (int) $close->copies === 1 ? $close->sales : null,
                    'saved_net' => $close && (int) $close->copies === 1 ? $close->net : null,
                ];
            }
        }

        return ['days' => $days];
    }
}
