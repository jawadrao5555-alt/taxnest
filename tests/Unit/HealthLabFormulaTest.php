<?php

namespace Tests\Unit;

use App\Services\HealthLabFormula;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HealthLabFormulaTest extends TestCase
{
    public function test_bounded_formula_uses_exact_precedence_and_rounding(): void
    {
        $definition = HealthLabFormula::definition(
            '({A} + {B} * 2) / 3', 2, 'mmol/L', 'DERIVED', ['A' => 10, 'B' => 20]
        );

        $calculation = HealthLabFormula::evaluate($definition, ['A' => '2', 'B' => '5'], [
            ['code' => 'A', 'test_id' => 10, 'result_id' => 100, 'revision' => 1, 'version' => 1, 'value' => '2'],
            ['code' => 'B', 'test_id' => 20, 'result_id' => 200, 'revision' => 1, 'version' => 1, 'value' => '5'],
        ]);

        $this->assertSame('4.00', $calculation['value']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $calculation['fingerprint']);
        $this->assertSame(['A', 'B'], array_column($definition['dependencies'], 'code'));
    }

    public function test_formula_language_rejects_code_self_reference_and_executable_text(): void
    {
        foreach (['{DERIVED} + 1', '{A}; phpinfo()', 'sqrt({A})', '{A} ** 2', '-{A}'] as $expression) {
            try {
                HealthLabFormula::definition($expression, 2, null, 'DERIVED', ['A' => 10, 'DERIVED' => 30]);
                $this->fail('Unsafe or self-referential formula was accepted: '.$expression);
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_formula_rejects_missing_inputs_and_division_by_zero(): void
    {
        $definition = HealthLabFormula::definition('{A} / {B}', 2, null, 'DERIVED', ['A' => 10, 'B' => 20]);

        foreach ([['A' => '1'], ['A' => '1', 'B' => '0']] as $values) {
            try {
                HealthLabFormula::evaluate($definition, $values, []);
                $this->fail('Incomplete or zero-divisor formula was accepted.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
    }
}
