<?php

namespace App\Services\LabIms;

use Illuminate\Support\Facades\Validator;

final class VendorInvoice
{
    public static function normalize(array $input): array
    {
        $keys = ['external_invoice_id', 'issued_at', 'currency', 'lines', 'subtotal', 'discount_amount',
            'tax_amount', 'invoice_total', 'received_amount', 'payment_method'];
        abort_unless(count($input) === count($keys) && array_diff(array_keys($input), $keys) === [], 422, 'Submit only the documented finalized invoice fields.');
        $money = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{2}\z/'];
        $identifier = ['required', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,64}\z/'];
        $validated = Validator::make($input, [
            'external_invoice_id' => $identifier,
            'issued_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'currency' => ['required', 'in:PKR'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array:service_code,quantity,unit_price,discount_amount,tax_amount,line_total'],
            'lines.*.service_code' => $identifier,
            'lines.*.quantity' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,4})\.[0-9]{3}\z/'],
            'lines.*.unit_price' => $money,
            'lines.*.discount_amount' => $money,
            'lines.*.tax_amount' => $money,
            'lines.*.line_total' => $money,
            'subtotal' => $money,
            'discount_amount' => $money,
            'tax_amount' => $money,
            'invoice_total' => $money,
            'received_amount' => $money,
            'payment_method' => ['required', 'in:cash,card,cheque'],
        ])->validate();

        $scaled = static fn (string $value): int => (int) str_replace('.', '', $value);
        $subtotal = $discountTotal = $taxTotal = $invoiceTotal = 0;
        $lines = [];
        foreach ($validated['lines'] as $line) {
            $quantity = $scaled($line['quantity']);
            $unitPrice = $scaled($line['unit_price']);
            // Three decimal places for quantity, two for PKR. Round half up
            // once at the line subtotal; no floating-point money arithmetic.
            $base = intdiv(($quantity * $unitPrice) + 500, 1000);
            $discount = $scaled($line['discount_amount']);
            $tax = $scaled($line['tax_amount']);
            $net = $scaled($line['line_total']);
            abort_unless($quantity > 0 && $discount <= $base && $net === $base - $discount + $tax, 422,
                'Invoice line quantity, discount, or total is inconsistent.');
            $subtotal += $base;
            $discountTotal += $discount;
            $taxTotal += $tax;
            $invoiceTotal += $net;
            $lines[] = [
                'service_code' => $line['service_code'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'discount_amount' => $line['discount_amount'],
                'tax_amount' => $line['tax_amount'],
                'line_total' => $line['line_total'],
            ];
        }
        abort_unless(
            $subtotal === $scaled($validated['subtotal']) && $discountTotal === $scaled($validated['discount_amount'])
            && $taxTotal === $scaled($validated['tax_amount']) && $invoiceTotal === $scaled($validated['invoice_total'])
            && $scaled($validated['received_amount']) <= $invoiceTotal,
            422, 'Invoice totals or received amount are inconsistent.',
        );

        return [
            'external_invoice_id' => $validated['external_invoice_id'],
            'issued_at' => $validated['issued_at'],
            'currency' => $validated['currency'],
            'lines' => $lines,
            'subtotal' => $validated['subtotal'],
            'discount_amount' => $validated['discount_amount'],
            'tax_amount' => $validated['tax_amount'],
            'invoice_total' => $validated['invoice_total'],
            'received_amount' => $validated['received_amount'],
            'payment_method' => $validated['payment_method'],
        ];
    }
}
