<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * Validates catalogue reference ranges and interprets numeric results exactly.
 *
 * The resulting array is stored on the order item, so later catalogue edits
 * cannot silently rewrite the clinical meaning of an existing result.
 */
class HealthLabReferenceRange
{
    /** @return array{low:string,high:string,critical_low:?string,critical_high:?string,unit:?string}|null */
    public static function fromInput(array $data): ?array
    {
        $values = [
            'low' => $data['range_low'] ?? null,
            'high' => $data['range_high'] ?? null,
            'critical_low' => $data['critical_low'] ?? null,
            'critical_high' => $data['critical_high'] ?? null,
        ];
        $configured = array_filter($values, fn ($value): bool => $value !== null && $value !== '');
        if ($configured === []) {
            return null;
        }

        if (($values['low'] ?? '') === '' || ($values['high'] ?? '') === '') {
            self::invalid('range_low', 'reference_range_pair');
        }

        $low = self::decimal($values['low'], 'range_low');
        $high = self::decimal($values['high'], 'range_high');
        if ($low->isGreaterThan($high)) {
            self::invalid('range_high', 'reference_range_order');
        }

        $criticalLow = ($values['critical_low'] ?? '') !== ''
            ? self::decimal($values['critical_low'], 'critical_low') : null;
        $criticalHigh = ($values['critical_high'] ?? '') !== ''
            ? self::decimal($values['critical_high'], 'critical_high') : null;
        if ($criticalLow?->isGreaterThanOrEqualTo($low)) {
            self::invalid('critical_low', 'critical_low_order');
        }
        if ($criticalHigh?->isLessThanOrEqualTo($high)) {
            self::invalid('critical_high', 'critical_high_order');
        }

        return [
            'low' => (string) $low,
            'high' => (string) $high,
            'critical_low' => $criticalLow !== null ? (string) $criticalLow : null,
            'critical_high' => $criticalHigh !== null ? (string) $criticalHigh : null,
            'unit' => isset($data['range_unit']) && trim((string) $data['range_unit']) !== ''
                ? trim((string) $data['range_unit']) : null,
        ];
    }

    /** @return array{interpretation:string,reference:string,unit:?string} */
    public static function interpret(array $range, string $value): array
    {
        $number = self::decimal(trim($value), 'value');
        $low = self::storedDecimal($range, 'low');
        $high = self::storedDecimal($range, 'high');
        $criticalLow = self::optionalStoredDecimal($range, 'critical_low');
        $criticalHigh = self::optionalStoredDecimal($range, 'critical_high');

        $interpretation = match (true) {
            $criticalLow !== null && $number->isLessThanOrEqualTo($criticalLow) => 'critical_low',
            $criticalHigh !== null && $number->isGreaterThanOrEqualTo($criticalHigh) => 'critical_high',
            $number->isLessThan($low) => 'low',
            $number->isGreaterThan($high) => 'high',
            default => 'normal',
        };

        return [
            'interpretation' => $interpretation,
            'reference' => (string) $low.' – '.(string) $high,
            'unit' => isset($range['unit']) && is_string($range['unit']) && trim($range['unit']) !== ''
                ? trim($range['unit']) : null,
        ];
    }

    private static function decimal(mixed $value, string $field): BigDecimal
    {
        try {
            return BigDecimal::of((string) $value);
        } catch (\Throwable) {
            self::invalid($field, $field === 'value' ? 'numeric_result_required' : 'reference_range_number');
        }
    }

    private static function storedDecimal(array $range, string $key): BigDecimal
    {
        if (!array_key_exists($key, $range) || (!is_string($range[$key]) && !is_numeric($range[$key]))) {
            self::invalid('value', 'reference_range_unavailable');
        }

        try {
            return BigDecimal::of((string) $range[$key]);
        } catch (\Throwable) {
            self::invalid('value', 'reference_range_unavailable');
        }
    }

    private static function optionalStoredDecimal(array $range, string $key): ?BigDecimal
    {
        if (!array_key_exists($key, $range) || $range[$key] === null || $range[$key] === '') {
            return null;
        }

        return self::storedDecimal($range, $key);
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('lab_workflow.'.$message)]);
    }
}
