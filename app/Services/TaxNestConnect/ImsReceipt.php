<?php

namespace App\Services\TaxNestConnect;

use App\Support\QrImage;

/** Public projections only, for an inbox record already authorized in its exact scope. */
final class ImsReceipt
{
    /** Read-only, after grant, frozen source and external identity have been revalidated. */
    public static function render(object $record, array $source): string
    {
        $ack = self::forRecord($record);
        abort_unless($ack['status'] === 'ims_local_accepted' && is_string($ack['fiscal_number'])
            && $ack['fiscal_number'] !== '' && $ack['qr_payload'] === $ack['fiscal_number']
            && $ack['central_verification'] === 'unknown' && $ack['reported'] === false, 409);
        $qr = QrImage::dataUri($ack['fiscal_number']);
        abort_unless(str_starts_with($qr, 'data:image/png;base64,'), 503);
        // Only allowlisted values from the original, never the entire source, recipient or arbitrary text.
        $externalId = $source['external_invoice_id'];
        $issuedAt = $source['issued_at'] ?? null;
        $amount = static fn ($s) => is_string($s) && preg_match('/\A(?:0|[1-9][0-9]{0,11})\.[0-9]{2}\z/', $s);
        abort_unless(is_string($issuedAt) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]{8}[+-][0-9:]{5}\z/', $issuedAt)
            && ($source['currency'] ?? null) === 'PKR' && is_array($source['lines'] ?? null)
            && count($source['lines']) >= 1 && count($source['lines']) <= 100
            && $amount($source['tax_amount'] ?? null) && $amount($source['invoice_total'] ?? null), 409);
        $tax = $source['tax_amount'];
        $total = $source['invoice_total'];
        $items = [];
        foreach ($source['lines'] as $line) {
            $item = $line['item_code'] ?? $line['service_code'] ?? null;
            abort_unless(is_string($item) && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $item)
                && is_string($line['quantity'] ?? null) && preg_match('/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{3}\z/', $line['quantity'])
                && $amount($line['line_total'] ?? null), 409);
            $items[] = [$item, $line['quantity'], $line['line_total']];
        }
        return view('connect-developer.ims-sandbox-receipt', compact('ack', 'qr', 'externalId', 'issuedAt', 'items', 'tax', 'total'))->render();
    }

    public static function forRecord(object $record): array
    {
        $result = app(LabImsBridge::class)->status($record) ?? [
            // Dispatch intent and its link are committed atomically. If that link
            // cannot be read, the result is uncertain, not a fresh intake.
            'status' => (bool) $record->dispatch_intended ? 'verification_pending' : 'received',
            'fiscal_number' => null, 'qr_payload' => null,
            'central_verification' => 'unknown',
        ];
        if ($result['status'] === 'ims_local_accepted' && ($brand = ReceiptBrand::frozen($record))) {
            $result['receipt_brand'] = $brand;
        }
        // The native IMS evidence row and diagnostics represent a local device result. Connect v1
        // has no immutable, original-bound FBR central attestation; a stored label cannot supply one.
        return ['reference' => $record->reference, 'environment' => $record->environment,
            'service' => $record->service, 'reported' => false, 'central_verification' => 'unknown'] + $result;
    }
}
