<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Internal reconciliation only. A separate reviewer attests the archived central check.
 * The Agent, vendor and device status labels cannot sign or initiate this operation.
 */
final class ImsCentralReview
{
    public static function message(object $row, string $number, string $proofHash): string
    {
        return implode("\n", ['taxnest-ims-central-verified-v1', $row->environment, $row->service,
            $row->company_id, $row->branch_id, $row->reference, $row->identity_hash, $row->payload_hash,
            $number, $proofHash]);
    }

    private static function valid(object $row, string $number, string $hash, string $encoded, mixed $publicKey): bool
    {
        $key = is_string($publicKey) ? base64_decode($publicKey, true) : false;
        $signature = base64_decode($encoded, true);

        return function_exists('sodium_crypto_sign_verify_detached')
            && is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && preg_match('/\A[a-f0-9]{64}\z/', $hash)
            && sodium_crypto_sign_verify_detached($signature, self::message($row, $number, $hash), $key);
    }

    /** Only the configured active key can authorize a new review. */
    private static function validActive(object $row, string $number, string $hash, string $signature): bool
    {
        return self::valid($row, $number, $hash, $signature, config('taxnest-connect.ims_review_public_key'));
    }

    /** Retired trust anchors are verification-only, for already committed evidence. */
    private static function validSaved(object $row, string $number, object $review): bool
    {
        if (self::validActive($row, $number, $review->evidence_hash, $review->signature)) {
            return true;
        }
        $keys = config('taxnest-connect.ims_review_retired_public_keys', []);
        if (!is_array($keys) || !array_is_list($keys)) {
            return false;
        }
        foreach ($keys as $key) {
            if (self::valid($row, $number, $review->evidence_hash, $review->signature, $key)) {
                return true;
            }
        }

        return false;
    }

    public static function verifiedNumber(object $row): ?string
    {
        if ($row->environment !== 'production' || $row->service !== 'fbr_pos' || $row->status !== 'ims_verified'
            || !Schema::hasTable('connect_ims_central_reviews')) {
            return null;
        }
        $review = DB::table('connect_ims_central_reviews')->where('inbox_id', $row->id)->first();
        $ack = $review ? app(LabImsBridge::class)->status($row) : null;
        $number = $ack['fiscal_number'] ?? null;

        return $number && $ack['status'] === 'ims_local_accepted'
            && hash_equals($review->fiscal_hash, hash('sha256', strtoupper($number)))
            && self::validSaved($row, $number, $review) ? $number : null;
    }

    public static function reconcile(string $reference, string $proofHash, string $signature): bool
    {
        $query = DB::table('connect_invoice_inbox')->where('reference', $reference)
            ->where('service', 'fbr_pos')->where('environment', 'production')->where('dispatch_intended', true);
        $company = $query->value('company_id');
        if (!$company || !ProductionPurchaseAdmission::usageEnabled((int) $company)) {
            return false;
        }

        return DB::transaction(function () use ($company, $query, $proofHash, $signature) {
            Company::whereKey($company)->lockForUpdate()->firstOrFail();
            $row = $query->where('company_id', $company)->lockForUpdate()->firstOrFail();
            $ack = app(LabImsBridge::class)->status($row);
            $number = $ack['fiscal_number'] ?? null;
            if (!$number || $ack['status'] !== 'ims_local_accepted') {
                return false;
            }
            $verified = DB::table('connect_ims_central_reviews')->where('inbox_id', $row->id)->lockForUpdate()->first();
            if ($verified) {
                // A retry is read-only: never replace the established signature,
                // acceptance timestamp or billing entry. An exact replay of an
                // already verified historical signature is safe; a different
                // signature must use the current active key.
                return hash_equals($verified->evidence_hash, $proofHash)
                    && self::verifiedNumber($row) === $number
                    && (hash_equals($verified->signature, $signature)
                        || self::validActive($row, $number, $proofHash, $signature));
            }
            if (!self::validActive($row, $number, $proofHash, $signature)) {
                return false;
            }
            DB::table('connect_ims_central_reviews')->insert([
                'inbox_id' => $row->id, 'evidence_hash' => $proofHash, 'fiscal_hash' => hash('sha256', strtoupper($number)),
                'signature' => $signature, 'created_at' => now(),
            ]);
            DB::table('connect_invoice_inbox')->where('id', $row->id)->update(['status' => 'ims_verified', 'updated_at' => now()]);
            $identity = new InvoiceIdentity((int) $company, (int) $row->branch_id, 'production', 'fbr_pos',
                FrozenInvoiceSource::read($row)['external_invoice_id']);
            if (!app(PaidInvoiceUsage::class)->recordAcceptedPos($identity)) {
                throw new \DomainException('Original Connect admission could not be reconciled.');
            }

            return true;
        }, 3);
    }
}
