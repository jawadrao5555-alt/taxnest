<?php

namespace App\Services;

use App\Models\FbrPosTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only projection for BOTH internal and vendor receipts.
 * Call only with a mirror ID and source reference from the trusted stored link,
 * never supplied by the vendor or from a caller's arbitrary transaction lookup.
 * The existing Agent callback remains the sole writer of the IMS result.
 */
final class LabImsAcknowledgement
{
    public function lookup(
        int $companyId,
        int $branchId,
        int $mirrorId,
        string $sourceReference,
        string $environment,
    ): array {
        $pending = [
            'status' => 'pending',
            'fiscal_number' => null,
            'qr_payload' => null,
            'central_verification' => 'unknown',
        ];
        $table = FbrPosSubmissionEvidenceService::TABLE;
        if (! in_array($environment, ['sandbox', 'production'], true)
            || ! Schema::hasColumns($table, ['device_uid', 'submission_claim_hash'])) {
            return $pending;
        }

        $bill = FbrPosTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('branch_id', $branchId)->find($mirrorId);
        if (! $bill || $bill->invoice_number !== $sourceReference
            || !in_array($bill->invoice_mode, ['fbr', \App\Services\TaxNestConnect\ImsSaleProfile::MODE], true) || $bill->fbr_requested_environment_snapshot !== $environment) {
            return $pending;
        }
        if ($bill->fbr_status === 'verification_pending') {
            return array_replace($pending, ['status' => 'verification_pending']);
        }
        if ($bill->fbr_status === 'failed') {
            $rejection = DB::table($table)->where('company_id', $companyId)->where('transaction_id', $mirrorId)
                ->where('requested_environment', $environment)->where('result_state', 'rejected')->first();
            if ($rejection && $rejection->callback_at
                && $rejection->device_uid !== null && $rejection->device_uid === $bill->fbr_device_uid_snapshot
                && $rejection->submission_claim_hash) {
                $code = (string) $rejection->response_code;

                return array_replace($pending, [
                    'status' => 'ims_rejected',
                    'response_code' => preg_match('/\A[0-9]{2,6}\z/', $code) ? $code : null,
                ]);
            }
        }

        $number = trim((string) $bill->fbr_invoice_number);
        $posId = trim((string) $bill->fbr_pos_id_snapshot);
        $device = (string) $bill->fbr_device_uid_snapshot;
        if ($bill->fbr_status !== 'submitted'
            || ! in_array((string) $bill->fbr_response_code, ['100', 'NUMBER_ONLY_REVIEWED'], true)
            || $number === '' || $posId === '' || $device === '') {
            return $pending;
        }

        $evidence = DB::table($table)->where('company_id', $companyId)->where('transaction_id', $mirrorId)->first();
        if (! $evidence || $evidence->requested_environment !== $environment
            || $evidence->channel !== 'local_fiscal_device' || $evidence->endpoint_class !== 'local_fbr_ims'
            || $evidence->result_state !== 'local_accepted' || ! $evidence->callback_at || ! $evidence->dispatch_count
            || $evidence->device_uid !== $device || ! $evidence->submission_claim_hash
            || ! hash_equals((string) $evidence->pos_id_fingerprint, hash('sha256', $posId))
            || ! hash_equals((string) $evidence->fiscal_number_fingerprint, hash('sha256', $number))) {
            return $pending;
        }

        return [
            'status' => 'ims_local_accepted',
            'fiscal_number' => $number,
            // Same payload convention as Hospital; the vendor prints its own QR.
            'qr_payload' => $number,
            'central_verification' => $evidence->central_verification_state ?: 'unknown',
        ];
    }
}
