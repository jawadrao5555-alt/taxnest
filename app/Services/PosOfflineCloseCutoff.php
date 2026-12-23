<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Compare the frozen offline invoice manifest with projected originals.
 * Internal inputs only. Never take the roster or seals from a close request.
 * This is one precondition, not authorization to close. The caller must hold
 * the company/writer locks at finalization and supply authenticated, immutable
 * seals from every enrolled writer for the same close attempt.
 */
final class PosOfflineCloseCutoff
{
    /**
     * @param array<int,int> $writers writer enrollment ID => cashier ID
     * @param array<int,array{scope:array, originals:list<string>}> $seals
     */
    public function revision(int $company, ?int $branch, string $date, string $attempt, array $writers, array $seals): string
    {
        if (!$writers || !Str::isUuid($attempt)) {
            $this->stop('Verify the offline counter roster before closing.');
        }
        ksort($writers);
        ksort($seals);
        if (array_keys($writers) !== array_keys($seals)) {
            $this->stop('Reconnect and reconcile every authorized counter before closing.');
        }
        $expected = [];
        foreach ($writers as $writer => $actor) {
            $seal = $seals[$writer];
            $ids = $seal['originals'] ?? null;
            if (!is_int($writer) || $writer <= 0 || !is_int($actor) || $actor <= 0
                || ($seal['scope'] ?? null) !== [$company, $branch, $date, $attempt, $writer, $actor]
                || !is_array($ids) || !array_is_list($ids)) {
                $this->stop('Refresh the counter reconciliation for this outlet and day.');
            }
            foreach ($ids as $id) {
                if (!is_string($id) || !Str::isUuid($id) || isset($expected[$id])) {
                    $this->stop('Check conflicting original invoice references.');
                }
                $expected[$id] = $actor;
            }
        }

        $rows = DB::table('pos_transactions')->where('company_id', $company)
            ->where('branch_id', $branch)->where('business_date', $date)
            ->orderBy('id')->get(['id', 'offline_uuid', 'created_by', 'status', 'total_amount', 'payment_method']);
        foreach ($rows as $row) {
            if ($row->offline_uuid === null) {
                continue;
            }
            if (!isset($expected[$row->offline_uuid]) || $expected[$row->offline_uuid] !== (int) $row->created_by) {
                $this->stop('Reconcile the changed invoice list before closing.');
            }
            unset($expected[$row->offline_uuid]);
        }
        if ($expected) {
            $this->stop('Wait for all original offline invoices to sync before closing.');
        }

        return hash('sha256', json_encode([$writers, $seals, $rows], JSON_THROW_ON_ERROR));
    }

    public function assertUnchanged(string $preview, string $current): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $current) || !hash_equals($current, $preview)) {
            $this->stop('The day changed. Review the updated totals before closing.');
        }
    }

    private function stop(string $message): never
    {
        throw ValidationException::withMessages(['day_close' => [$message]]);
    }
}
