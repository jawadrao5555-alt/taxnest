<?php

namespace App\Services\LabIms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Offline-only preparation of the monetary attributes consumed by
 * FbrService::buildFbrPosPayload(). No model save, queue, API or Agent access.
 *
 * The future dispatcher must independently authorize the company/branch,
 * verify its enrolled device and lab-specific anonymous invoice contract,
 * freeze the existing FBR Identity/route, and own callback correlation.
 */
final class VendorFbrMirrorPlan
{
    public static function hasApprovedMappingShape(mixed $mapping): bool
    {
        return is_array($mapping)
            && is_string($mapping['pct'] ?? null) && preg_match('/\A[0-9]{8}\z/', $mapping['pct']) === 1 && $mapping['pct'] !== '00000000'
            && is_string($mapping['name'] ?? null) && preg_match('/\A[\pL\pN][\pL\pN .()\/-]{0,149}\z/u', $mapping['name']) === 1
            && is_string($mapping['rate'] ?? null) && preg_match('/\A(?:100\.00|(?:0|[1-9][0-9]?)\.[0-9]{2})\z/', $mapping['rate']) === 1;
    }

    public function fromInvoice(string $reference, array $invoice, array $approvedServiceMap): array
    {
        $invoice = VendorInvoice::normalize($invoice);
        $check = static function (bool $passed, string $message): void {
            if (! $passed) {
                throw ValidationException::withMessages(['ims' => $message]);
            }
        };
        $check(Str::isUuid($reference), 'A durable TaxNest invoice reference is required.');
        // Do not treat partial payments as bill/disbursement events without
        // confirmed Lab rules. Keep complete records in vendor intake.
        $check($invoice['invoice_total'] !== '0.00' && $invoice['invoice_total'] === $invoice['received_amount'],
            'IMS translation currently requires a positive, fully settled invoice.');

        $scaled = static fn (string $value): int => (int) str_replace('.', '', $value);
        $money = static fn (int $paisa): string => sprintf('%d.%02d', intdiv($paisa, 100), $paisa % 100);
        $items = [];
        foreach ($invoice['lines'] as $line) {
            $mapping = $approvedServiceMap[$line['service_code']] ?? null;
            $check(self::hasApprovedMappingShape($mapping),
                'Every line requires an approved service name, non-placeholder PCT code and explicit tax rate.');
            $tax = $scaled($line['tax_amount']);
            $netSale = $scaled($line['line_total']) - $tax;
            $rate = $scaled($mapping['rate']);
            $check($netSale >= 0 && intdiv(($netSale * $rate) + 5000, 10000) === $tax,
                'Vendor tax disagrees with the approved service rate. The stored amounts were not changed.');

            $items[] = [
                'item_name' => $mapping['name'],
                'hs_code' => $mapping['pct'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'item_discount' => $line['discount_amount'],
                'tax_rate' => $mapping['rate'],
                'tax_amount' => $line['tax_amount'],
                'subtotal' => $money($netSale),
                'total' => $line['line_total'],
                'is_tax_exempt' => $rate === 0,
            ];
        }

        return [
            // The resource UUID remains stable after credential rotation and
            // is distinct from the vendor's external numbering sequence.
            'transaction' => [
                'invoice_number' => 'LV-'.strtolower($reference),
                'transaction_type' => 'sale',
                'created_at' => CarbonImmutable::parse($invoice['issued_at'])->setTimezone('Asia/Karachi'),
                'payment_method' => $invoice['payment_method'],
                'subtotal' => $money($scaled($invoice['subtotal']) - $scaled($invoice['discount_amount'])),
                'discount_amount' => '0.00', // Item discounts are already reflected in net sale.
                'tax_amount' => $invoice['tax_amount'],
                'total_amount' => $invoice['invoice_total'],
            ],
            'items' => $items,
        ];
    }
}
