<?php
namespace Tests\Unit\Hr;
use PHPUnit\Framework\TestCase;
use App\Support\Hr\ProductEntitlement;
final class Phase07RulesTest extends TestCase {
 public function test_hr_expiry_does_not_grant_other_products(): void {
  $s=new \DateTimeImmutable('2026-11-01T00:00:00+05:00');$e=$s->modify('+1 month');
  self::assertTrue(ProductEntitlement::active('hr',$s,$s,$e,true));
  self::assertFalse(ProductEntitlement::active('pos',$s,$s,$e,true));
  self::assertFalse(ProductEntitlement::active('hr',$e,$s,$e,true));
 }

    public function test_hr_window_uses_absolute_instants_and_requires_explicit_enablement(): void
    {
        $start = new \DateTimeImmutable('2026-12-01T00:00:00+05:00');
        $end = $start->modify('+1 month');
        $utc = new \DateTimeZone('UTC');
        self::assertFalse(ProductEntitlement::active('hr', $start->modify('-1 second'), $start, $end, true));
        self::assertTrue(ProductEntitlement::active('hr', $start->setTimezone($utc), $start, $end, true));
        self::assertTrue(ProductEntitlement::active('hr', $end->modify('-1 second'), $start, $end, true));
        self::assertFalse(ProductEntitlement::active('hr', $end->setTimezone($utc), $start, $end, true));
        self::assertFalse(ProductEntitlement::active('hr', $start, $start, $end, false));
        self::assertFalse(ProductEntitlement::active('hr', $start, $start, $start, true));
        self::assertFalse(ProductEntitlement::active('di', $start, $start, $end, true));
    }
}
