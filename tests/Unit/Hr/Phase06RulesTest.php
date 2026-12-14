<?php
namespace Tests\Unit\Hr;
use PHPUnit\Framework\TestCase;
use App\Support\Hr\BiometricEventKey;
final class Phase06RulesTest extends TestCase {
 public function test_replays_are_stable_and_tenants_are_distinct(): void {
  self::assertSame(BiometricEventKey::make(1,'dev','evt'),BiometricEventKey::make(1,'dev','evt'));
  self::assertNotSame(BiometricEventKey::make(1,'dev','evt'),BiometricEventKey::make(2,'dev','evt'));
 }

    public function test_same_event_number_is_scoped_to_the_terminal_and_preserves_delimiters(): void
    {
        $event = BiometricEventKey::make(7, 'A', 'B:42');
        self::assertNotSame($event, BiometricEventKey::make(7, 'B', 'B:42'));
        self::assertNotSame($event, BiometricEventKey::make(7, 'A:B', '42'));
        self::assertNotSame($event, BiometricEventKey::make(7, 'A', 'B:43'));
    }

    public function test_incomplete_offline_identities_are_rejected(): void
    {
        foreach ([[0, 'A', '42'], [7, ' ', '42'], [7, 'A', ' ']] as $identity) {
            try {
                BiometricEventKey::make(...$identity);
                self::fail('Missing identity accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Missing biometric event identity', $error->getMessage());
            }
        }
    }
}
