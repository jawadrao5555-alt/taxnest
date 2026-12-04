<?php

namespace App\Services\TaxNestConnect;

/** Fictional request shapes, never derived from a tenant and never sent to a provider. */
final class DeveloperSandboxExample
{
    public static function invoice(string $service): array
    {
        $di = $service === 'fbr_di';
        $tax = $di ? '18.00' : '16.00';
        $total = $di ? '118.00' : '116.00';
        $line = ['item_code' => $di ? 'SAMPLE-GOODS' : 'SAMPLE-SERVICE', 'item_type' => $di ? 'goods' : 'service',
            'quantity' => '1.000', 'unit_price' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => $tax, 'line_total' => $total];
        if (! $di) {
            $line += ['item_name' => 'Fictional service', 'tax_rate' => $tax];
        }
        $payload = ['schema_version' => $di ? 'connect-di-v1' : 'connect-ims-v1', 'external_invoice_id' => 'EXAMPLE-ONLY-1',
            'issued_at' => '2026-12-01T09:00:00+05:00', 'currency' => 'PKR', 'lines' => [$line], 'subtotal' => '100.00',
            'discount_amount' => '0.00', 'tax_amount' => $tax, 'invoice_total' => $total, 'received_amount' => $total, 'payment_method' => 'card'];
        if ($di) {
            $payload += ['scenario_id' => 'SN026', 'buyer' => ['name' => 'Fictional buyer', 'address' => 'Fictional address',
                'province' => 'Punjab', 'registration_type' => 'Unregistered', 'role' => 'retail_consumer', 'tax_id' => null]];
        }

        return $payload;
    }
}
