<?php

namespace Tests\Unit;

use App\Services\FbrService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DiElectricityRatePreSubmissionTest extends TestCase
{
    #[DataProvider('saleLines')]
    public function test_local_0079_is_limited_to_electricity_at_five_percent_over_threshold(
        string $saleType,
        string $rate,
        float $netValue,
        array $expectedCodes,
    ): void {
        $errors = (new FbrService)->validatePayloadPreSubmission([
            'sellerNTNCNIC' => '1234567',
            'invoiceType' => 'Sale Invoice',
            'invoiceDate' => '2026-01-15',
            'buyerBusinessName' => 'Synthetic Buyer',
            'buyerRegistrationType' => 'Registered',
            'sellerProvince' => 'Islamabad Capital Territory',
            'buyerProvince' => 'Islamabad Capital Territory',
            'items' => [[
                'hsCode' => '9815.6000',
                'saleType' => $saleType,
                'rate' => $rate,
                'quantity' => 1,
                'valueSalesExcludingST' => $netValue,
            ]],
        ]);

        self::assertSame($expectedCodes, array_column($errors, 'code'));
    }

    public static function saleLines(): array
    {
        return [
            'IT services over threshold' => ['Services', '5%', 100000.00, []],
            'unrelated reduced rate sale over threshold' => ['Goods at Reduced Rate', '5%', 25000.00, []],
            'electricity over threshold' => ['Electricity Supply to Retailers', '5%', 20000.01, ['0079']],
            'electricity label with case and edge whitespace' => ['  ELECTRICITY SUPPLY TO RETAILERS  ', '5%', 20000.01, ['0079']],
            'electricity exactly at threshold' => ['Electricity Supply to Retailers', '5%', 20000.00, []],
            'electricity at different rate' => ['Electricity Supply to Retailers', '15%', 25000.00, []],
        ];
    }
}
