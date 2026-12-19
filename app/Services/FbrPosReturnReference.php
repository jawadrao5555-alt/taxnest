<?php

namespace App\Services;

use App\Models\FbrPosTransaction;

final class FbrPosReturnReference
{
    public static function resolve(FbrPosTransaction $return, ?FbrPosTransaction $sale = null): ?string
    {
        $environment = $return->fbr_requested_environment_snapshot;
        if (!$return->parent_transaction_id || !in_array($environment, ['sandbox', 'production'], true)) {
            return null;
        }

        $sale ??= FbrPosTransaction::where('company_id', $return->company_id)
            ->find($return->parent_transaction_id);
        if (!$sale || (int) $sale->id !== (int) $return->parent_transaction_id
            || (int) $sale->company_id !== (int) $return->company_id
            || $sale->transaction_type !== 'sale' || $sale->fbr_status !== 'submitted'
            || $sale->fbr_requested_environment_snapshot !== $environment) {
            return null;
        }

        // A terminal can be remapped after the sale. Missing original POS
        // evidence cannot authorize the current POS. Leading zeroes do not
        // change the numeric POSID transmitted in the IMS payload.
        $originalPos = trim((string) $sale->fbr_pos_id_snapshot);
        $returnPos = trim((string) $return->fbr_pos_id_snapshot);
        if (!ctype_digit($originalPos) || !ctype_digit($returnPos)
            || ltrim($originalPos, '0') === '' || ltrim($originalPos, '0') !== ltrim($returnPos, '0')) {
            return null;
        }

        return trim((string) $sale->fbr_invoice_number) ?: null;
    }

    public static function holdUnclaimed(FbrPosTransaction $return): void
    {
        FbrPosTransaction::whereKey($return->id)->where('company_id', $return->company_id)
            ->where('transaction_type', 'return')->whereNull('fbr_invoice_number')
            ->whereNull('fbr_submission_hash')->whereIn('fbr_status', ['pending', 'failed', 'offline', 'config_error'])
            ->update(['fbr_status' => 'verification_pending']);
    }
}
