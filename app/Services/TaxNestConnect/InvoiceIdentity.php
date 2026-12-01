<?php

namespace App\Services\TaxNestConnect;

use InvalidArgumentException;
use DomainException;

/**
 * Transport-neutral identity. Construct only from a server-authorized scope.
 * Persistence must enforce uniqueness; this value object is not a dispatch lock.
 */
final class InvoiceIdentity
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $branchId,
        public readonly string $environment,
        public readonly string $service,
        public readonly string $sourceInvoiceId,
    ) {
        if ($companyId < 1 || $branchId < 1
            || ! in_array($environment, ['sandbox', 'production'], true)
            || ! in_array($service, ['fbr_pos', 'fbr_di', 'pra_eims'], true)
            || ! preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $sourceInvoiceId)) {
            throw new InvalidArgumentException('Invalid authorized invoice identity.');
        }
    }

    public function key(): string
    {
        return hash('sha256', json_encode([
            $this->companyId, $this->branchId, $this->environment,
            $this->service, $this->sourceInvoiceId,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Only call with validated, normalized invoice data (decimal strings for money).
     * Map ordering is irrelevant; list ordering is preserved.
     */
    public static function digest(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR));
    }

    public static function assertReplay(string $storedDigest, string $incomingDigest): void
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $storedDigest)
            || ! hash_equals($storedDigest, $incomingDigest)) {
            throw new DomainException('Invoice identity already exists with different content.');
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $child) {
                $value[$key] = self::canonical($child);
            }
        } elseif (! is_null($value) && ! is_string($value) && ! is_int($value) && ! is_bool($value)) {
            throw new InvalidArgumentException('Use normalized scalar values; floating point and objects are not accepted.');
        }

        return $value;
    }
}
