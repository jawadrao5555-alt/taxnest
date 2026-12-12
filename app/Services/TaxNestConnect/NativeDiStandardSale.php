<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Services\DiInvoiceMath;
use App\Services\ScheduleEngine;
use Carbon\CarbonImmutable;
use DomainException;

final class NativeDiStandardSale
{
    public static function acceptsMapping(mixed $approved, string $rate): bool
    {
        return is_array($approved)
            && ($approved['schedule_type'] ?? null) === 'standard'
            && ($approved['tax_rate'] ?? null) === $rate
            && preg_match('/\A(?!0000\.0000)[0-9]{4}\.[0-9]{4}\z/', is_string($approved['hs_code'] ?? null) ? $approved['hs_code'] : '') === 1
            && ScheduleEngine::thirdScheduleRecommendation($approved['hs_code']) === null
            && is_string($approved['description'] ?? null) && trim($approved['description']) !== '' && mb_strlen($approved['description']) <= 255
            && is_string($approved['default_uom'] ?? null) && trim($approved['default_uom']) !== '' && mb_strlen($approved['default_uom']) <= 100;
    }

    /**
     * Project a normalized original against a reviewed mapping. The caller owns
     * environment, authorization, original identity, and persistence checks.
     */
    public function project(Company $company, array $payload, array $map): array
    {
        $date = CarbonImmutable::parse($payload['issued_at'])->setTimezone('Asia/Karachi');
        if ($date->toDateString() > now('Asia/Karachi')->toDateString() || $payload['discount_amount'] !== '0.00') {
            throw new DomainException('Future dates and discounts require separate DI mapping.');
        }

        $standardRate = $company->getStandardTaxRateValue();
        $rate = number_format($standardRate, 2, '.', '');
        $lines = [];
        foreach ($payload['lines'] as $line) {
            $approved = $map[$line['item_code']] ?? null;
            if ($line['item_type'] !== 'goods' || ! self::acceptsMapping($approved, $rate)) {
                throw new DomainException('This DI preview requires an approved standard-rate goods mapping.');
            }
            $item = [
                'hs_code' => $approved['hs_code'],
                'description' => $approved['description'],
                'default_uom' => $approved['default_uom'],
                'schedule_type' => 'standard',
                'sale_type' => ScheduleEngine::mapSaleType('standard'),
                'tax_rate' => $rate,
                'quantity' => $line['quantity'],
                'price' => $line['unit_price'],
                'tax' => $line['tax_amount'],
            ];
            $computed = DiInvoiceMath::line($item);
            if (number_format($computed['salesTaxApplicable'], 2, '.', '') !== $line['tax_amount']
                || number_format($computed['totalValues'], 2, '.', '') !== $line['line_total']) {
                throw new DomainException('Native DI tax or total disagrees with the original invoice.');
            }
            $lines[] = $item;
        }
        if (ScheduleEngine::validateItems($lines, $standardRate) !== []) {
            throw new DomainException('The original invoice does not pass native DI schedule validation.');
        }
        $native = DiInvoiceMath::totals($lines);
        $totals = array_map(static fn (float $value): string => number_format($value, 2, '.', ''), $native);
        if ($totals !== ['value' => $payload['subtotal'], 'tax' => $payload['tax_amount'], 'amount' => $payload['invoice_total']]) {
            throw new DomainException('Native DI totals disagree with the original invoice.');
        }

        return [
            'invoice_date' => $date->toDateString(),
            'document_type' => 'Sale Invoice',
            'items' => $lines,
            'totals' => $totals,
        ];
    }
}
