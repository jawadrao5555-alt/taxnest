<?php

namespace Tests\Unit;

use App\Http\Controllers\PosController;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PosHazriPayrollDatesTest extends TestCase
{
    public function test_hazri_requires_two_real_calendar_dates_without_rollover(): void
    {
        $parse = new ReflectionMethod(PosController::class, 'hazriPayrollDates');
        $valid = ['date_from' => '2024-02-29', 'date_to' => '2024-03-01'];
        $read = static fn (array $query) => $parse->invoke(null, Request::create('/pos/reports/hazri', 'GET', $query));

        $this->assertSame(array_values($valid), $read($valid));
        $this->assertSame([null, null], $read([]));
        foreach (array_keys($valid) as $key) {
            $missing = $valid;
            unset($missing[$key]);
            $this->assertSame([null, null], $read($missing));
            foreach ([null, '', '0', 'tomorrow', '2024-2-01', '2024-02-30', '2023-02-29',
                '2024-04-31', '0000-01-01', '2024-00-01', '2024-02-01 12:00', ['2024-02-01']] as $bad) {
                $this->assertSame([null, null], $read([$key => $bad] + $valid), $key.' '.json_encode($bad));
            }
        }
    }
}
