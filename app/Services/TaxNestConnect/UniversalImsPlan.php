<?php

namespace App\Services\TaxNestConnect;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

/**
 * Pure preparation for the existing FbrService IMS serializer.
 * Does not create POS transactions, authorize a device, or submit an invoice.
 * Caller must separately verify applicable tax treatment and dispatch entitlement.
 */
final class UniversalImsPlan
{
    public static function normalize(array $input): array
    {
        $validated = Validator::make($input, [
            'schema_version' => ['required', 'in:connect-ims-v1'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array:item_code,item_type,item_name,pct_code,tax_rate,quantity,unit_price,discount_amount,tax_amount,line_total'],
            'lines.*.item_name' => ['required', 'string', 'max:150'],
            'lines.*.pct_code' => ['nullable', 'string', 'regex:/\A[0-9]{8}\z/'],
            'lines.*.tax_rate' => ['required', 'string', 'regex:/\A(?:100\.00|(?:0|[1-9][0-9]?)\.[0-9]{2})\z/'],
        ])->validate();

        $generic = $input;
        $generic['schema_version'] = 'connect-generic-v1';
        foreach ($generic['lines'] as &$line) {
            unset($line['item_name'], $line['pct_code'], $line['tax_rate']);
        }
        unset($line);
        $normalized = UniversalInvoice::normalize($generic);
        $normalized['schema_version'] = 'connect-ims-v1';

        $scaled = static fn (string $value): int => (int) str_replace('.', '', $value);
        foreach ($normalized['lines'] as $i => &$line) {
            $meta = $validated['lines'][$i];
            $tax = $scaled($line['tax_amount']);
            $sale = $scaled($line['line_total']) - $tax;
            $rate = $scaled($meta['tax_rate']);
            abort_unless($sale >= 0 && intdiv($sale * $rate + 5000, 10000) === $tax, 422,
                'Line tax amount does not match declared rate and net sale value.');
            $name = trim($meta['item_name']);
            abort_unless($name !== '', 422);
            $line['item_name'] = $name;
            $line['pct_code'] = $meta['pct_code'] ?? null;
            $line['tax_rate'] = $meta['tax_rate'];
        }
        unset($line);

        return $normalized;
    }

    /**
     * The reviewed Lab pilot is the first dispatch adapter for the universal
     * contract. Other goods/services remain preview-only until their own
     * authorized tax and enrollment contract is available.
     */
    public static function forLabDispatch(string $reference, array $input, array $approvedServiceMap): array
    {
        return self::mappedPlan($reference, $input, $approvedServiceMap, true);
    }

    public static function forSettledSale(string $reference, array $input, array $approvedItems): array
    {
        return self::mappedPlan($reference, $input, $approvedItems, false);
    }

    private static function mappedPlan(string $reference, array $input, array $approvedServiceMap, bool $lab): array
    {
        $invoice = self::normalize($input);
        unset($invoice['schema_version']);
        foreach ($invoice['lines'] as &$line) {
            $mapping = $approvedServiceMap[$line['item_code']] ?? null;
            abort_unless(is_array($mapping) && $line['item_type'] === ($lab ? 'service' : ($mapping['type'] ?? null))
                && $line['tax_rate'] === ($mapping['rate'] ?? null)
                && ($line['pct_code'] === null || $line['pct_code'] === ($mapping['pct'] ?? null)), 422,
                'The item must match its approved branch classification and tax rate.');
            // Reuse the Lab planner's canonical name, PCT, receipt timestamp
            // and settlement checks. The caller cannot substitute item text.
            $line['service_code'] = $line['item_code'];
            unset($line['item_code'], $line['item_type'], $line['item_name'], $line['pct_code'], $line['tax_rate']);
        }
        unset($line);

        return app(\App\Services\LabIms\VendorFbrMirrorPlan::class)->fromInvoice($reference, $invoice, $approvedServiceMap);
    }

    public static function fromInvoice(array $input): array
    {
        $invoice = self::normalize($input);
        abort_unless($invoice['invoice_total'] !== '0.00' && $invoice['received_amount'] === $invoice['invoice_total'], 422,
            'Initial IMS sale plan requires a positive fully settled invoice.');
        $scaled = static fn (string $value): int => (int) str_replace('.', '', $value);
        $money = static fn (int $paisa): string => sprintf('%d.%02d', intdiv($paisa, 100), $paisa % 100);
        $items = [];
        foreach ($invoice['lines'] as $line) {
            $items[] = [
                'item_name' => $line['item_name'],
                // Existing serializer owns the compatibility fallback for absent PCT.
                'hs_code' => $line['pct_code'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'item_discount' => $line['discount_amount'],
                'tax_rate' => $line['tax_rate'],
                'tax_amount' => $line['tax_amount'],
                'subtotal' => $money($scaled($line['line_total']) - $scaled($line['tax_amount'])),
                'total' => $line['line_total'],
                'is_tax_exempt' => $line['tax_rate'] === '0.00',
            ];
        }
        return [
            'transaction' => [
                'created_at' => CarbonImmutable::parse($invoice['issued_at'])->setTimezone('Asia/Karachi'),
                'subtotal' => $money($scaled($invoice['subtotal']) - $scaled($invoice['discount_amount'])),
                'discount_amount' => '0.00',
                'tax_amount' => $invoice['tax_amount'],
                'total_amount' => $invoice['invoice_total'],
                'payment_method' => $invoice['payment_method'],
                'transaction_type' => 'sale',
            ],
            'items' => $items,
        ];
    }
}
