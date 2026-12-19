<?php

namespace App\Services\TaxNestConnect;

final class BillingQuoteSnapshot
{
    public const WHITE_LABEL = 'white_label';
    public const SERVICES = ['fbr_pos_ims', 'fbr_di', 'pra_eims', self::WHITE_LABEL];

    public static function payable(array $terms): bool
    {
        return $terms['currency'] === 'PKR' && is_int($terms['quoted_total_minor'])
            && $terms['quoted_total_minor'] > 0;
    }

    /** JSON engines may normalize ordering and whitespace. Verify logical bytes and isolate fiscal purchases from rehearsals. */
    public static function verified(object $quote): ?array
    {
        try {
            $decoded = json_decode($quote->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $keys = ['version', 'currency', 'service', 'term_months', 'subtotal_minor', 'discount_minor',
                'quoted_total_minor', 'invoice_allowance', 'overage_unit_minor', 'expires_on'];
            $production = app()->environment('production') && ($decoded['service'] ?? null) !== self::WHITE_LABEL;
            if ($production) {
                $keys[] = 'environment';
                if (($decoded['environment'] ?? null) !== 'production') {
                    return null;
                }
            }
            if (! is_array($decoded) || count($decoded) !== count($keys)) {
                return null;
            }
            $terms = [];
            foreach ($keys as $key) {
                if (! array_key_exists($key, $decoded)) {
                    return null;
                }
                $terms[$key] = $decoded[$key];
            }

            if ($terms['service'] === self::WHITE_LABEL && ($terms['invoice_allowance'] !== 0 || $terms['overage_unit_minor'] !== 0)) {
                return null;
            }

            return $terms['version'] === ($production ? 2 : 1) && is_string($quote->snapshot_hash)
                && hash_equals($quote->snapshot_hash, hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR)))
                ? $terms : null;
        } catch (\JsonException) {
            return null;
        }
    }
}
