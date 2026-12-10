<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/**
 * A deliberately small, non-executable formula language for derived lab tests.
 *
 * References are written as {TEST-CODE}; only decimal literals, +, -, *, / and
 * parentheses are accepted. The normalized definition and exact dependency IDs
 * are frozen on the order item before any result can be calculated.
 */
final class HealthLabFormula
{
    private const MAX_TOKENS = 128;

    private const MAX_DEPTH = 12;

    private const MAX_DEPENDENCIES = 20;

    /**
     * @param  array<string,int>  $dependencyIdsByCode
     * @return array{version:int,expression:string,scale:int,unit:?string,dependencies:array<int,array{code:string,test_id:int}>}|null
     */
    public static function definition(
        mixed $expression,
        mixed $scale,
        mixed $unit,
        string $ownCode,
        array $dependencyIdsByCode
    ): ?array {
        $expression = is_string($expression) ? trim($expression) : '';
        if ($expression === '') {
            return null;
        }
        if (mb_strlen($expression) > 500) {
            self::invalid('formula_expression', 'formula_invalid');
        }

        $codes = self::referencedCodes($expression);
        if ($codes === [] || count($codes) > self::MAX_DEPENDENCIES || in_array($ownCode, $codes, true)) {
            self::invalid('formula_expression', 'formula_invalid');
        }

        $dependencies = [];
        foreach ($codes as $code) {
            $testId = $dependencyIdsByCode[$code] ?? null;
            if (!is_int($testId) || $testId < 1) {
                self::invalid('formula_expression', 'formula_dependency_missing');
            }
            $dependencies[] = ['code' => $code, 'test_id' => $testId];
        }

        if (!is_int($scale) && !(is_string($scale) && preg_match('/^\d$/D', $scale))) {
            self::invalid('formula_scale', 'formula_invalid');
        }
        $scale = (int) $scale;
        if ($scale < 0 || $scale > 6) {
            self::invalid('formula_scale', 'formula_invalid');
        }

        $unit = is_string($unit) && trim($unit) !== '' ? trim($unit) : null;
        if ($unit !== null && mb_strlen($unit) > 50) {
            self::invalid('formula_unit', 'formula_invalid');
        }

        return [
            'version' => 1,
            'expression' => $expression,
            'scale' => $scale,
            'unit' => $unit,
            'dependencies' => $dependencies,
        ];
    }

    /** @return array<int,string> */
    public static function referencedCodes(mixed $expression): array
    {
        $expression = is_string($expression) ? trim($expression) : '';

        return self::parseCodes($expression);
    }

    /** @return array<int,string> */
    private static function parseCodes(string $expression): array
    {
        if ($expression === '' || mb_strlen($expression) > 500) {
            self::invalid('formula_expression', 'formula_invalid');
        }
        $tokens = self::tokens($expression);
        self::rpn($tokens);
        $codes = [];
        foreach ($tokens as $token) {
            if ($token['type'] === 'variable' && !in_array($token['value'], $codes, true)) {
                $codes[] = $token['value'];
            }
        }

        return $codes;
    }

    /** @return array<int,array{code:string,test_id:int}> */
    public static function dependencies(array $definition): array
    {
        if (($definition['version'] ?? null) !== 1
            || !is_string($definition['expression'] ?? null)
            || !is_int($definition['scale'] ?? null)
            || $definition['scale'] < 0
            || $definition['scale'] > 6
            || !is_array($definition['dependencies'] ?? null)) {
            self::invalid('formula', 'formula_invalid');
        }

        // Frozen order data must still require verified sources, even if a
        // malformed definition did not pass through catalogue validation.
        $expectedCodes = self::parseCodes($definition['expression']);
        if ($expectedCodes === [] || count($expectedCodes) > self::MAX_DEPENDENCIES) {
            self::invalid('formula', 'formula_invalid');
        }

        $dependencies = [];
        foreach ($definition['dependencies'] as $dependency) {
            if (!is_array($dependency)
                || !is_string($dependency['code'] ?? null)
                || !is_int($dependency['test_id'] ?? null)
                || $dependency['test_id'] < 1
                || isset($dependencies[$dependency['code']])) {
                self::invalid('formula', 'formula_invalid');
            }
            $dependencies[$dependency['code']] = $dependency;
        }
        if (array_column($dependencies, 'code') !== $expectedCodes) {
            self::invalid('formula', 'formula_invalid');
        }

        return array_values($dependencies);
    }

    /**
     * @param  array<string,string>  $valuesByCode
     * @return array{value:string,fingerprint:string}
     */
    public static function evaluate(array $definition, array $valuesByCode, array $snapshot): array
    {
        $dependencies = self::dependencies($definition);
        $values = [];
        foreach ($dependencies as $dependency) {
            if (!array_key_exists($dependency['code'], $valuesByCode)) {
                self::invalid('formula', 'formula_dependency_unverified');
            }
            $values[$dependency['code']] = self::inputDecimal($valuesByCode[$dependency['code']]);
        }

        $stack = [];
        foreach (self::rpn(self::tokens($definition['expression'])) as $token) {
            if ($token['type'] === 'number') {
                $stack[] = BigDecimal::of($token['value']);
                continue;
            }
            if ($token['type'] === 'variable') {
                $stack[] = $values[$token['value']];
                continue;
            }
            $right = array_pop($stack);
            $left = array_pop($stack);
            if (!$left instanceof BigDecimal || !$right instanceof BigDecimal) {
                self::invalid('formula', 'formula_invalid');
            }
            try {
                $value = match ($token['value']) {
                    '+' => $left->plus($right),
                    '-' => $left->minus($right),
                    '*' => $left->multipliedBy($right),
                    '/' => $right->isZero()
                        ? self::invalid('formula', 'formula_division_by_zero')
                        : $left->dividedBy($right, 12, RoundingMode::HALF_UP),
                    default => self::invalid('formula', 'formula_invalid'),
                };
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (\Throwable) {
                self::invalid('formula', 'formula_result_invalid');
            }
            self::assertBounded($value);
            $stack[] = $value;
        }
        if (count($stack) !== 1 || !$stack[0] instanceof BigDecimal) {
            self::invalid('formula', 'formula_invalid');
        }

        try {
            $value = $stack[0]->toScale($definition['scale'], RoundingMode::HALF_UP);
        } catch (\Throwable) {
            self::invalid('formula', 'formula_result_invalid');
        }
        self::assertBounded($value);

        $canonical = [
            'formula' => $definition,
            'dependencies' => $snapshot,
        ];

        return [
            'value' => (string) $value,
            'fingerprint' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<int,array{type:string,value:string}> */
    private static function tokens(string $expression): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($expression);
        while ($offset < $length) {
            if (!preg_match('/\G\s*(?:\{([A-Z0-9][A-Z0-9._-]{0,31})\}|(\d{1,12}(?:\.\d{1,6})?)|([()+\-*\/]))/A', $expression, $match, 0, $offset)) {
                self::invalid('formula_expression', 'formula_invalid');
            }
            $offset += strlen($match[0]);
            $variable = $match[1] ?? '';
            $number = $match[2] ?? '';
            $symbol = $match[3] ?? '';
            $tokens[] = $variable !== ''
                ? ['type' => 'variable', 'value' => $variable]
                : ($number !== ''
                    ? ['type' => 'number', 'value' => $number]
                    : ['type' => 'symbol', 'value' => $symbol]);
            if (count($tokens) > self::MAX_TOKENS) {
                self::invalid('formula_expression', 'formula_invalid');
            }
        }
        if ($tokens === [] || trim(substr($expression, $offset)) !== '') {
            self::invalid('formula_expression', 'formula_invalid');
        }

        return $tokens;
    }

    /** @param array<int,array{type:string,value:string}> $tokens
     *  @return array<int,array{type:string,value:string}>
     */
    private static function rpn(array $tokens): array
    {
        $output = [];
        $operators = [];
        $expectOperand = true;
        $depth = 0;
        $precedence = ['+' => 1, '-' => 1, '*' => 2, '/' => 2];

        foreach ($tokens as $token) {
            if (in_array($token['type'], ['number', 'variable'], true)) {
                if (!$expectOperand) {
                    self::invalid('formula_expression', 'formula_invalid');
                }
                $output[] = $token;
                $expectOperand = false;
                continue;
            }
            if ($token['value'] === '(') {
                if (!$expectOperand || ++$depth > self::MAX_DEPTH) {
                    self::invalid('formula_expression', 'formula_invalid');
                }
                $operators[] = $token;
                continue;
            }
            if ($token['value'] === ')') {
                if ($expectOperand || $depth-- < 1) {
                    self::invalid('formula_expression', 'formula_invalid');
                }
                while ($operators !== [] && end($operators)['value'] !== '(') {
                    $output[] = array_pop($operators);
                }
                if ($operators === []) {
                    self::invalid('formula_expression', 'formula_invalid');
                }
                array_pop($operators);
                continue;
            }
            if (!isset($precedence[$token['value']]) || $expectOperand) {
                self::invalid('formula_expression', 'formula_invalid');
            }
            while ($operators !== [] && isset($precedence[end($operators)['value']])
                && $precedence[end($operators)['value']] >= $precedence[$token['value']]) {
                $output[] = array_pop($operators);
            }
            $operators[] = ['type' => 'operator', 'value' => $token['value']];
            $expectOperand = true;
        }
        if ($expectOperand || $depth !== 0) {
            self::invalid('formula_expression', 'formula_invalid');
        }
        while ($operators !== []) {
            $operator = array_pop($operators);
            if ($operator['value'] === '(') {
                self::invalid('formula_expression', 'formula_invalid');
            }
            $output[] = $operator;
        }

        return $output;
    }

    private static function inputDecimal(mixed $value): BigDecimal
    {
        if (!is_string($value) && !is_numeric($value)) {
            self::invalid('formula', 'formula_dependency_unverified');
        }
        $value = trim((string) $value);
        if (!preg_match('/^-?\d{1,20}(?:\.\d{1,12})?$/D', $value)) {
            self::invalid('formula', 'formula_dependency_unverified');
        }

        return BigDecimal::of($value);
    }

    private static function assertBounded(BigDecimal $value): void
    {
        $plain = ltrim((string) $value, '-');
        if (strlen(str_replace('.', '', $plain)) > 30) {
            self::invalid('formula', 'formula_result_invalid');
        }
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('lab_workflow.'.$message)]);
    }
}
