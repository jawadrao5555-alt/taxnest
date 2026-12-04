<?php

namespace App\Services\TaxNestConnect;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use JsonException;

/**
 * Internal proof boundary for already scoped inbox rows. This is not a grant,
 * a dispatch claim, or authority acceptance.
 */
final class FrozenInvoiceSource
{
    /** Return the original normalized payload or no proof; never repair the row. */
    public static function read(object $record, ?InvoiceIdentity $authorizedIdentity = null): ?array
    {
        $company = $record->company_id ?? null;
        $branch = $record->branch_id ?? null;
        $environment = $record->environment ?? null;
        $service = $record->service ?? null;
        $ciphertext = $record->payload_encrypted ?? null;
        $digest = $record->payload_hash ?? null;
        $storedIdentity = $record->identity_hash ?? null;

        if (! self::isPositiveId($company) || ! self::isPositiveId($branch)
            || ! is_string($environment) || ! is_string($service)
            || ! is_string($ciphertext) || ! is_string($digest) || ! is_string($storedIdentity)) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($ciphertext), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($payload) || ! is_string($payload['external_invoice_id'] ?? null)
                || ! hash_equals($digest, InvoiceIdentity::digest($payload))) {
                return null;
            }

            $identity = new InvoiceIdentity((int) $company, (int) $branch, $environment, $service, $payload['external_invoice_id']);
            $key = $identity->key();
            if (! hash_equals($storedIdentity, $key)
                || ($authorizedIdentity !== null && ! hash_equals($authorizedIdentity->key(), $key))) {
                return null;
            }

            return $payload;
        } catch (DecryptException | JsonException | InvalidArgumentException) {
            return null;
        }
    }

    private static function isPositiveId(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && (int) $value > 0 && (string) (int) $value === $value;
    }
}
