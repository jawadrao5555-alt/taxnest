<?php

namespace App\Services\TaxNestConnect;

use App\Services\LabIms\VendorInvoice;
use Illuminate\Support\Facades\Validator;

/**
 * Canonical intake for goods and services. Not an authority tax calculator.
 * Existing monetary validation is reused; fiscal mappings must be separately approved.
 */
final class UniversalInvoice
{
    public static function normalize(array $input): array
    {
        $keys = ['schema_version', 'external_invoice_id', 'issued_at', 'currency', 'lines',
            'subtotal', 'discount_amount', 'tax_amount', 'invoice_total', 'received_amount', 'payment_method'];
        abort_unless(count($input) === count($keys) && array_diff(array_keys($input), $keys) === [], 422);
        $validated = Validator::make($input, [
            'schema_version' => ['required', 'in:connect-generic-v1'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array:item_code,item_type,quantity,unit_price,discount_amount,tax_amount,line_total'],
            'lines.*.item_type' => ['required', 'in:goods,service'],
            'lines.*.item_code' => ['required', 'string', 'regex:/\A[A-Za-z0-9_.-]{1,64}\z/'],
        ])->validate();
        $legacy = $input;
        unset($legacy['schema_version']);
        foreach ($legacy['lines'] as &$line) {
            $line['service_code'] = $line['item_code'];
            unset($line['item_code'], $line['item_type']);
        }
        unset($line);
        $normalized = VendorInvoice::normalize($legacy);
        foreach ($normalized['lines'] as $index => &$line) {
            $line['item_code'] = $line['service_code'];
            $line['item_type'] = $validated['lines'][$index]['item_type'];
            unset($line['service_code']);
        }
        unset($line);
        return ['schema_version' => 'connect-generic-v1'] + $normalized;
    }
}
