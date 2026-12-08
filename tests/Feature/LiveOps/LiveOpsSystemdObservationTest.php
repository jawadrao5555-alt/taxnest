<?php

namespace Tests\Feature\LiveOps;

use App\Services\LiveOps\LiveOpsPlatformHealth;
use App\Services\LiveOps\LiveOpsDiagnosticsService;

class LiveOpsSystemdObservationTest extends LiveOpsTestCase
{
    public function test_systemd_bus_failure_is_unknown_while_real_service_states_remain_measured(): void
    {
        $health = app(LiveOpsPlatformHealth::class);
        $observe = new \ReflectionMethod($health, 'systemctlObservation');

        // A restricted host emits only a bus error on stderr and exit 1.
        $this->assertSame(
            ['unit' => 'httpd', 'active' => null, 'availability' => 'unknown'],
            $observe->invoke($health, 'httpd', 1, '')
        );
        $this->assertSame(
            ['unit' => 'httpd', 'active' => true, 'availability' => 'measured'],
            $observe->invoke($health, 'httpd', 0, "active\n")
        );
        $this->assertSame(
            ['unit' => 'httpd', 'active' => false, 'availability' => 'measured'],
            $observe->invoke($health, 'httpd', 3, "inactive\n")
        );
        $this->assertSame(
            ['unit' => 'httpd', 'active' => false, 'availability' => 'measured'],
            $observe->invoke($health, 'httpd', 3, "failed\n")
        );
        $this->assertSame(
            ['unit' => 'httpd', 'active' => null, 'availability' => 'unknown'],
            $observe->invoke($health, 'httpd', 4, "unknown\n")
        );
    }

    public function test_unreadable_service_manager_reaches_daily_ops_unknown_summary(): void
    {
        $diagnostics = app(LiveOpsDiagnosticsService::class);
        $compose = new \ReflectionMethod($diagnostics, 'composeOverallStatus');
        $result = $compose->invoke($diagnostics, [
            'database_health' => ['connection_ok' => true],
            'server_health' => ['systemd' => [
                'apache' => ['unit' => 'httpd', 'active' => null, 'availability' => 'unknown'],
            ]],
        ]);
        $this->assertContains('Service-manager status could not be read from this app host.', $result['unknown']);
        $this->assertContains('Queue worker heartbeat (SystemSetting queue_last_heartbeat).', $result['unknown']);
        $this->assertContains('Scheduler heartbeat (SystemSetting scheduler_last_heartbeat).', $result['unknown']);
        $this->assertNotSame('CRITICAL', $result['status']);
    }
}
