<?php

namespace App\Services;

use App\Models\HealthPatient;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Validates catalogue reference ranges and interprets numeric results exactly.
 *
 * The resulting array is stored on the order item, so later catalogue edits
 * cannot silently rewrite the clinical meaning of an existing result.
 */
class HealthLabReferenceRange
{
    /** @return array{low:string,high:string,critical_low:?string,critical_high:?string,unit:?string,demographic_rules?:array}|null */
    public static function fromInput(array $data): ?array
    {
        $values = [
            'low' => $data['range_low'] ?? null,
            'high' => $data['range_high'] ?? null,
            'critical_low' => $data['critical_low'] ?? null,
            'critical_high' => $data['critical_high'] ?? null,
        ];
        $configured = array_filter($values, fn ($value): bool => $value !== null && $value !== '');
        $rules = self::demographicRules($data['demographic_rules'] ?? []);
        if ($configured === [] && $rules === []) {
            return null;
        }

        if (($values['low'] ?? '') === '' || ($values['high'] ?? '') === '') {
            self::invalid('range_low', 'reference_range_pair');
        }

        $range = self::validatedRange($values, [
            'low' => 'range_low',
            'high' => 'range_high',
            'critical_low' => 'critical_low',
            'critical_high' => 'critical_high',
        ]);
        $range['unit'] = isset($data['range_unit']) && trim((string) $data['range_unit']) !== ''
            ? trim((string) $data['range_unit']) : null;
        if ($rules !== []) {
            $range['demographic_rules'] = $rules;
        }

        return $range;
    }

    /**
     * Freeze the one applicable demographic rule at order placement.
     *
     * An exact date of birth and a supported recorded sex are required whenever
     * demographic rules exist. Approximate reception age fields are deliberately
     * ignored: silently guessing a clinical range is less safe than refusing the
     * order until the demographic record is corrected.
     */
    public static function forPatient(array $range, HealthPatient $patient, CarbonInterface $asOf): array
    {
        $rules = $range['demographic_rules'] ?? [];
        if (!is_array($rules) || $rules === []) {
            return $range;
        }

        if (!in_array($patient->gender, ['male', 'female'], true) || !$patient->date_of_birth) {
            self::invalid('test_ids', 'reference_range_demographics_unavailable');
        }

        $birthDate = $patient->date_of_birth->copy()->startOfDay();
        $orderDate = $asOf->copy()->startOfDay();
        if ($birthDate->isAfter($orderDate)) {
            self::invalid('test_ids', 'reference_range_demographics_unavailable');
        }
        $ageYears = (int) floor($birthDate->diffInYears($orderDate));
        $matches = array_values(array_filter($rules, static fn ($rule): bool => is_array($rule)
            && ($rule['sex'] ?? null) === $patient->gender
            && is_int($rule['min_age_years'] ?? null)
            && is_int($rule['max_age_years'] ?? null)
            && $ageYears >= $rule['min_age_years']
            && $ageYears <= $rule['max_age_years']));
        if (count($matches) !== 1) {
            self::invalid('test_ids', 'reference_range_demographics_unavailable');
        }

        $selected = self::validatedRange($matches[0], [
            'low' => 'test_ids',
            'high' => 'test_ids',
            'critical_low' => 'test_ids',
            'critical_high' => 'test_ids',
        ]);
        $selected['unit'] = isset($range['unit']) && is_string($range['unit']) && trim($range['unit']) !== ''
            ? trim($range['unit']) : null;
        $selected['demographic_rule'] = [
            'sex' => $matches[0]['sex'],
            'min_age_years' => $matches[0]['min_age_years'],
            'max_age_years' => $matches[0]['max_age_years'],
            'age_years_at_order' => $ageYears,
        ];

        return $selected;
    }

    /** @return array<int,array{sex:string,min_age_years:int,max_age_years:int,low:string,high:string,critical_low:?string,critical_high:?string}> */
    private static function demographicRules(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (!is_array($input) || count($input) > 20) {
            self::invalid('demographic_rules', 'demographic_rules_invalid');
        }

        $rules = [];
        foreach ($input as $index => $row) {
            if (!is_array($row)) {
                self::invalid("demographic_rules.$index.sex", 'demographic_rules_invalid');
            }
            $hasValue = array_filter($row, static fn ($value): bool => $value !== null && $value !== '') !== [];
            if (!$hasValue) {
                continue;
            }
            $sex = $row['sex'] ?? null;
            if (!in_array($sex, ['male', 'female'], true)) {
                self::invalid("demographic_rules.$index.sex", 'demographic_rules_invalid');
            }
            foreach (['min_age_years', 'max_age_years'] as $ageField) {
                if (!isset($row[$ageField]) || !preg_match('/^\d{1,3}$/D', (string) $row[$ageField])) {
                    self::invalid("demographic_rules.$index.$ageField", 'demographic_rules_invalid');
                }
            }
            $min = (int) $row['min_age_years'];
            $max = (int) $row['max_age_years'];
            if ($min > $max || $max > 130) {
                self::invalid("demographic_rules.$index.max_age_years", 'demographic_rules_invalid');
            }
            $fields = [
                'low' => "demographic_rules.$index.low",
                'high' => "demographic_rules.$index.high",
                'critical_low' => "demographic_rules.$index.critical_low",
                'critical_high' => "demographic_rules.$index.critical_high",
            ];
            if (($row['low'] ?? '') === '' || ($row['high'] ?? '') === '') {
                self::invalid($fields['low'], 'reference_range_pair');
            }
            $rules[] = ['sex' => $sex, 'min_age_years' => $min, 'max_age_years' => $max]
                + self::validatedRange($row, $fields);
        }

        usort($rules, static fn (array $left, array $right): int => [$left['sex'], $left['min_age_years'], $left['max_age_years']]
            <=> [$right['sex'], $right['min_age_years'], $right['max_age_years']]);
        $previous = null;
        foreach ($rules as $rule) {
            if ($previous && $previous['sex'] === $rule['sex'] && $rule['min_age_years'] <= $previous['max_age_years']) {
                self::invalid('demographic_rules', 'demographic_rules_overlap');
            }
            $previous = $rule;
        }

        return $rules;
    }

    /** @return array{low:string,high:string,critical_low:?string,critical_high:?string} */
    private static function validatedRange(array $values, array $fields): array
    {
        $low = self::decimal($values['low'] ?? null, $fields['low']);
        $high = self::decimal($values['high'] ?? null, $fields['high']);
        if ($low->isGreaterThan($high)) {
            self::invalid($fields['high'], 'reference_range_order');
        }

        $criticalLow = ($values['critical_low'] ?? '') !== ''
            ? self::decimal($values['critical_low'], $fields['critical_low']) : null;
        $criticalHigh = ($values['critical_high'] ?? '') !== ''
            ? self::decimal($values['critical_high'], $fields['critical_high']) : null;
        if ($criticalLow?->isGreaterThanOrEqualTo($low)) {
            self::invalid($fields['critical_low'], 'critical_low_order');
        }
        if ($criticalHigh?->isLessThanOrEqualTo($high)) {
            self::invalid($fields['critical_high'], 'critical_high_order');
        }

        return [
            'low' => (string) $low,
            'high' => (string) $high,
            'critical_low' => $criticalLow !== null ? (string) $criticalLow : null,
            'critical_high' => $criticalHigh !== null ? (string) $criticalHigh : null,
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
