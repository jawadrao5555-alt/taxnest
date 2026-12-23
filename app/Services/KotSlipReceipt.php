<?php

namespace App\Services;

use App\Models\PosPrintJob;
use App\Support\KotPrintState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class KotSlipReceipt
{
    public static function describe(int $company, $jobs, bool $lock = false): array
    {
        if ($jobs->isEmpty()) {
            return [];
        }
        $actor = auth('pos')->user();
        $eligible = $actor && $actor->is_active && $actor->isPosAdmin() && (int) $actor->company_id === $company;
        $audit = Schema::hasTable('kot_slip_receipts');
        $received = $audit ? DB::table('kot_slip_receipts')->where('company_id', $company)
            ->whereIn('job_id', $jobs->pluck('id'))->pluck('fingerprint')->flip() : collect();
        $branches = Schema::hasTable('branches');
        $hasBranches = $branches && DB::table('branches')->where('company_id', $company)->exists();
        $selected = session(BranchContextService::SESSION_KEY);
        $branch = $hasBranches && $actor ? app(BranchContextService::class)->getActiveBranchId() : null;
        $allowed = $branches && (!$hasBranches ? !$selected : ($branch && (!$selected || (int) $selected === $branch)
            && DB::table('branches')->where('company_id', $company)->where('id', $branch)->where('is_active', true)->exists()));

        $lookup = function ($table, $ids) use ($company, $lock) {
            if (!$ids->filter()->count() || !Schema::hasTable($table)) {
                return collect();
            }
            return DB::table($table)->where('company_id', $company)->whereIn('id', $ids->filter()->unique())
                ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        };
        $orders = $lookup('restaurant_orders', $jobs->pluck('restaurant_order_id'));
        $bills = $lookup('pos_transactions', $jobs->pluck('transaction_id')->concat($orders->pluck('pos_transaction_id')));
        $rows = [];
        foreach ($jobs as $job) {
            $order = $orders->get($job->restaurant_order_id);
            $billId = $job->transaction_id ?: ($order->pos_transaction_id ?? null);
            $bill = $bills->get($billId);
            $outlet = $bill->branch_id ?? $order->branch_id ?? null;
            if ($branch && $outlet && (int) $outlet !== $branch) {
                continue;
            }
            $exact = $allowed && ($order || $bill) && (!$job->restaurant_order_id || $order)
                && (!$billId || $bill) && (!isset($order->pos_transaction_id) || (int) $order->pos_transaction_id === (int) $billId)
                && (!isset($order->branch_id) || (int) $order->branch_id === (int) $outlet)
                && ($hasBranches ? (int) $outlet === $branch : $outlet === null);
            $presentation = KotPrintState::forJob($job);
            $state = $presentation['key'];
            if (in_array($state, ['pending', 'printing'], true) && $job->updated_at?->lt(now()->subSeconds(30))) {
                $state = 'waiting';
            }
            $failed = $job->status === 'failed';
            $storage = $failed && preg_match('/^tmpfile: (ENOSPC|EDQUOT)\b/i', (string) $job->error);
            $label = $storage ? 'PC storage full. Free space. This attempt stopped before printing.'
                : ($failed && $job->result_outcome === 'pre_spool_failed' ? 'Stopped before printing.'
                : ($failed ? 'Output uncertain. Check the tray.' : ($state === 'waiting' ? 'Waiting for printer' : $presentation['label'])));
            $fingerprint = hash('sha256', serialize([$job->getRawOriginal(), $outlet, $billId, $state]));
            $rows[] = [
                'id' => (int) $job->id, 'restaurant_order_id' => $job->restaurant_order_id,
                'transaction_id' => $billId, 'branch_id' => $outlet, 'printer' => $job->target_printer,
                'state' => $state, 'label' => $label, 'fingerprint' => $fingerprint,
                'received' => $received->has($fingerprint),
                'can_confirm' => $failed && $eligible && $audit && $exact && filled($job->target_printer),
            ];
        }
        return $rows;
    }

    public static function confirm(int $company, int $id, string $fingerprint): void
    {
        $actor = auth('pos')->user();
        abort_unless($actor && $actor->is_active && $actor->isPosAdmin() && (int) $actor->company_id === $company, 403);
        DB::transaction(function () use ($actor, $company, $id, $fingerprint) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->firstOrFail();
            $job = PosPrintJob::where('company_id', $company)->whereIn('type', ['kot', 'kot_void'])
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            $row = self::describe($company, collect([$job]), true)[0] ?? null;
            abort_unless($row && hash_equals($row['fingerprint'], $fingerprint), 409);
            abort_unless($row['can_confirm'], 403);
            if (!$row['received']) {
                DB::table('kot_slip_receipts')->insert([
                    'company_id' => $company, 'actor_id' => $actor->id, 'job_id' => $id,
                    'fingerprint' => $fingerprint, 'branch_id' => $row['branch_id'],
                    'restaurant_order_id' => $row['restaurant_order_id'], 'transaction_id' => $row['transaction_id'],
                    'device_uid' => $job->device_uid, 'printer' => $row['printer'],
                    'machine_result' => $job->result_outcome ?: $job->status, 'received_at' => now(),
                ]);
            }
        });
    }
}
