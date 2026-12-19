<?php

namespace Tests\Unit;

use App\Services\HealthLabReferenceRange;
use Tests\TestCase;

class HealthLabReferenceRangeTest extends TestCase
{
    public function test_exact_decimal_boundaries_are_classified_without_floating_point_drift(): void
    {
        $range = [
            'low' => '0.10',
            'high' => '0.30',
            'critical_low' => '0.05',
            'critical_high' => '0.35',
            'unit' => 'g/L',
        ];

        $this->assertSame('critical_low', HealthLabReferenceRange::interpret($range, '0.05')['interpretation']);
        $this->assertSame('low', HealthLabReferenceRange::interpret($range, '0.050001')['interpretation']);
        $this->assertSame('normal', HealthLabReferenceRange::interpret($range, '0.10')['interpretation']);
        $this->assertSame('normal', HealthLabReferenceRange::interpret($range, '0.30')['interpretation']);
        $this->assertSame('high', HealthLabReferenceRange::interpret($range, '0.300001')['interpretation']);
        $this->assertSame('critical_high', HealthLabReferenceRange::interpret($range, '0.35')['interpretation']);
    }

    public function test_an_empty_range_preserves_legacy_unconfigured_tests(): void
    {
        $this->assertNull(HealthLabReferenceRange::fromInput([
            'range_low' => null,
            'range_high' => null,
            'critical_low' => null,
            'critical_high' => null,
            'range_unit' => null,
        ]));
    }
}
