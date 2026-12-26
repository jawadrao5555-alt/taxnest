<?php

namespace Tests\Unit;

use App\Http\Controllers\PosRiderTrackingController;
use Carbon\Carbon;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PosRiderReportDayTest extends TestCase
{
    public function test_daily_picker_warns_only_when_a_supplied_day_cannot_be_used(): void
    {
        $method = new ReflectionMethod(PosRiderTrackingController::class, 'riderReportDay');
        $today = Carbon::createMidnightDate(2026, 3, 31, 'Asia/Karachi');
        $check = function (array $query, string $expected, bool $warn) use ($method, $today): void {
            $request = Request::create('/pos/riders/report', 'GET', $query);
            [$day, $warning] = $method->invoke(null, $request, $today);
            $this->assertSame($expected.' 00:00:00', $day->toDateTimeString(), json_encode($query));
            $this->assertSame('Asia/Karachi', $day->getTimezone()->getName());
            $this->assertSame($warn, $warning, json_encode($query));
        };

        $check([], '2026-03-31', false);
        $check(['date' => '2026-03-31'], '2026-03-31', false);
        $check(['date' => '2024-02-29'], '2024-02-29', false);
        foreach (['', null, '0', '2026-2-03', '2025-02-29', '2026-02-31', '2025-04-31',
            '0000-01-01', '2025-00-10', '2025-01-01 12:00', ['2024-02-29'], '2026-04-01'] as $bad) {
            $check(['date' => $bad], '2026-03-31', true);
        }
    }
}
