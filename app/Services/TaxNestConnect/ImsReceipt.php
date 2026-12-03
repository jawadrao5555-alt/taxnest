<?php

namespace App\Services\TaxNestConnect;

/** Public projections only, for an inbox record already authorized in its exact scope. */
final class ImsReceipt
{
    public static function forRecord(object $record): array
    {
        $result = app(LabImsBridge::class)->status($record) ?? [
            // Dispatch intent and its link are committed atomically. If that link
            // cannot be read, the result is uncertain, not a fresh intake.
            'status' => (bool) $record->dispatch_intended ? 'verification_pending' : 'received',
            'fiscal_number' => null, 'qr_payload' => null,
            'central_verification' => 'unknown',
        ];
        return ['reference' => $record->reference, 'environment' => $record->environment,
            'service' => $record->service, 'reported' => ($result['central_verification'] ?? null) === 'verified'
                && $result['status'] === 'ims_local_accepted'] + $result;
    }
}
