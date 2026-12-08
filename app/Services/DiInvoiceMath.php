<?php

namespace App\Services;

use App\Models\Invoice;

/** One calculation for DI drafts, imports, and the fiscal payload. */
class DiInvoiceMath
{
    public static function discountErrors(array $item, ?string $documentType = null): array
    {
        $amount = $item['discount'] ?? '';
        if ($amount === '') {
            return [];
        }
        if (!is_numeric($amount) || !preg_match('/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/D', (string) $amount)) {
            return ['Enter a discount of zero or more rupees with up to two decimal places.'];
        }
        if ((float) $amount === 0.0) {
            return [];
        }

        $gross = self::gross((float) ($item['price'] ?? 0), (float) ($item['quantity'] ?? 0));
        if ((float) $amount > 9999999999999.99 || (float) $amount >= $gross) {
            return ['The discount must leave a positive sale value on the line.'];
        }
        if (($documentType !== null && $documentType !== 'Sale Invoice')
            || !empty($item['selling_packing_id'])
            || !empty($item['selling_snapshot'])
            || DiSpecialTax::rule($item['schedule_type'] ?? null)) {
            return ['Trade discount is available on sale invoices with a base selling unit and a regular tax treatment.'];
        }
        if (($item['schedule_type'] ?? null) === '3rd_schedule' && (float) ($item['mrp'] ?? 0) <= 0) {
            return ['Enter the printed MRP for a discounted Third Schedule item.'];
        }

        return [];
    }

    public static function discountSubmissionError(Invoice $invoice): ?string
    {
        $invoice->loadMissing('items');

        return $invoice->items->contains(fn ($item) => (float) $item->discount > 0)
            ? 'This invoice has a trade discount. Keep it as a draft until FBR discount reporting is verified.'
            : null;
    }

    private static function gross(float $unitPrice, float $quantity): float
    {
        return round($unitPrice * round($quantity, 4), 2);
    }

    public static function line($item): array
    {
        $get = fn (string $key, $default = null) => is_array($item) ? ($item[$key] ?? $default) : ($item->$key ?? $default);
        $quantity = round((float) $get('quantity', 0), 4);
        $unitPrice = (float) $get('price', 0);
        $grossValue = self::gross($unitPrice, $quantity);
        $discount = round((float) $get('discount', 0), 2);
        $valueSalesExcludingST = round($grossValue - $discount, 2);
        $saleType = (string) ($get('sale_type') ?: ScheduleEngine::mapSaleType($get('schedule_type', 'standard')));
        $special = DiSpecialTax::rule($get('schedule_type'));
        $third = stripos($saleType, '3rd Schedule') !== false;
        $exempt = stripos($saleType, 'exempt') !== false;
        $reduced = stripos($saleType, 'reduced') !== false;
        $mrp = (float) $get('mrp', 0);
        $retailPrice = $third ? round(($mrp > 0 ? $mrp : $unitPrice) * $quantity, 2) : round($unitPrice, 2);
        // Sale consideration and MRP tax base are distinct DI fields.
        $taxBase = $third ? $retailPrice : $valueSalesExcludingST;
        $taxRate = $get('tax_rate');
        if (!is_numeric($taxRate)) $taxRate = $taxBase > 0 ? round((float) $get('tax', 0) / $taxBase * 100, 2) : 0;
        $taxRate = (float) $taxRate;
        $salesTaxApplicable = $exempt ? 0.0 : round($taxBase * $taxRate / 100, 2);
        $extraTaxVal = $exempt || $reduced ? 0.0 : round((float) $get('extra_tax', 0) * $quantity, 2);
        $furtherTax = round((float) $get('further_tax', 0), 2);
        $fedPayable = round((float) $get('fed_payable', 0) * $quantity, 2);
        if ($special) {
            $taxRate = $special['percentage'];
            $retailPrice = !empty($special['retail']) ? round($mrp * $quantity, 2) : 0.0;
            $fedPayable = DiSpecialTax::excise($special, $quantity);
            $salesTaxApplicable = DiSpecialTax::salesTax($special, $valueSalesExcludingST, $retailPrice, $quantity);
        }
        $totalValues = round($valueSalesExcludingST + $salesTaxApplicable + $extraTaxVal + $furtherTax + $fedPayable, 2);
        return compact('quantity', 'unitPrice', 'grossValue', 'valueSalesExcludingST', 'retailPrice', 'taxBase', 'taxRate', 'salesTaxApplicable', 'extraTaxVal', 'furtherTax', 'fedPayable', 'discount', 'totalValues');
    }

    public static function totals(iterable $items): array
    {
        $totals = ['value' => 0.0, 'tax' => 0.0, 'amount' => 0.0];
        foreach ($items as $item) {
            // Public write paths do not persist these unsupported input fields.
            // Ignore them as before instead of adding money that cannot be stored.
            if (is_array($item)) unset($item['extra_tax'], $item['fed_payable']);
            $line = self::line($item);
            $totals['value'] += $line['valueSalesExcludingST'];
            $totals['tax'] += $line['salesTaxApplicable'];
            $totals['amount'] += $line['totalValues'];
        }
        return array_map(fn ($v) => round($v, 2), $totals);
    }

    public static function snapshotErrors($invoice, array $payload): array
    {
        $errors = [];
        $expected = ['total_value_excluding_st' => 0, 'total_sales_tax' => 0, 'total_amount' => 0];
        foreach ($payload['items'] as $index => $line) {
            $expected['total_value_excluding_st'] += $line['valueSalesExcludingST'];
            $expected['total_sales_tax'] += $line['salesTaxApplicable'];
            $expected['total_amount'] += $line['totalValues'];
            if (abs((float) $invoice->items[$index]->tax - $line['salesTaxApplicable']) > 0.005) {
                $errors[] = 'Item #' . ($index + 1) . ': saved tax differs from fiscal tax. Edit and confirm this draft before reporting.';
            }
        }
        foreach ($expected as $field => $value) {
            if (abs((float) $invoice->$field - round($value, 2)) > 0.005) {
                $errors[] = "Saved {$field} differs from fiscal payload. Edit and confirm this draft before reporting; historical totals are never rewritten automatically.";
            }
        }
        return $errors;
    }
}
