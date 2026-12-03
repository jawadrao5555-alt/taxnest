<?php

namespace Tests\Feature;

use App\Services\PosImsPortalReport;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PosImsPortalReportTest extends TestCase
{
    private const HEADER = 'Sr#,FBR Inv. No.,Buyer NTN,Buyer CNIC,USIN,POS ID,Date Time,Sale Value,Quantity,Tax Charged,Discount,Further Tax,Total Balance,Invoice Type';
    private const ROW = '1,999999DEMO01,private-buyer,private-id,S007,999999,2026-12-03,200.00,1.000,32.00,0,0,232.00,SALE';

    public function test_copied_portal_table_keeps_ims_balance_and_discards_buyer_fields(): void
    {
        $table = str_replace(',', "\t", self::HEADER."\r\n".self::ROW."\r\n".str_replace('DEMO01', 'DEMO02', self::ROW));
        $rows = PosImsPortalReport::parse("\u{FEFF}".$table."\r\n");
        $this->assertCount(2, $rows);
        $this->assertSame([
            'environment' => 'production', 'fiscal_number' => '999999DEMO01', 'usin' => 'S007',
            'pos_id' => '999999', 'invoice_date' => '2026-12-03', 'sale_value' => '200.00',
            'quantity' => '1.000', 'tax_charged' => '32.00', 'discount' => '0',
            'further_tax' => '0', 'total_amount' => '232.00', 'invoice_type' => 1,
        ], $rows[0]);
        $this->assertSame('999999DEMO02', $rows[1]['fiscal_number']);
    }

    public function test_csv_handles_quoted_values_without_float_rounding(): void
    {
        $row = str_replace(['232.00', 'SALE', '2026-12-03', 'private-buyer'], ['"1,232.00"', 'RETURN', '2026-12-03 17:03:01', '"a, ""b"""'], self::ROW);
        $parsed = PosImsPortalReport::parse(self::HEADER."\n".$row)[0];
        $this->assertSame('1232.00', $parsed['total_amount']);
        $this->assertSame('2026-12-03', $parsed['invoice_date']);
        $this->assertSame(3, $parsed['invoice_type']);
    }

    public static function invalidReports(): iterable
    {
        $table = self::HEADER."\n".self::ROW;
        yield 'no data' => [self::HEADER];
        yield 'ambiguous header' => [str_replace('Buyer NTN', 'FBR Invoice No.', $table)];
        yield 'missing tax' => [str_replace('32.00,0,0', ',0,0', $table)];
        yield 'wrong date' => [str_replace('12-03', '02-30', $table)];
        yield 'bad quoting' => [$table.'"'];
        yield 'missing column' => [str_replace(',Discount', '', $table)];
        yield 'extra cell' => [$table.',0'];
        yield 'extra precision' => [str_replace('232.00', '232.001', $table)];
        yield 'incorrect grouping' => [str_replace('232.00', '"2,32.00"', $table)];
        yield 'formula amount' => [str_replace('232.00', '=232', $table)];
        yield 'negative' => [str_replace('232.00', '-232', $table)];
        yield 'unsupported type' => [str_replace('SALE', 'OTHER', $table)];
        yield 'row limit' => [self::HEADER.str_repeat("\n".self::ROW, 251)];
        yield 'too large' => [$table.str_repeat(' ', 524289)];
        yield 'binary' => [$table."\0"];
    }

    #[DataProvider('invalidReports')]
    public function test_invalid_tables_are_rejected_without_echoing_buyer_data(string $table): void
    {
        try {
            PosImsPortalReport::parse($table);
            $this->fail('Invalid portal report was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('report', $e->errors());
            $this->assertStringNotContainsString('private-buyer', $e->getMessage());
        }
    }
}
