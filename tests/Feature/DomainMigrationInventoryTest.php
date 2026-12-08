<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DomainMigrationInventoryTest extends TestCase
{
    public function test_counts_are_private_bounded_and_missing_schema_is_unknown(): void
    {
        config(['database.connections.inventory' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'inventory',
            'app.url' => 'https://taxnest.pk.evil.example', 'mail.from.address' => 'private-marker@taxnest.com.pk']);
        DB::statement('CREATE TABLE system_settings (id INTEGER PRIMARY KEY, value TEXT)');
        DB::statement('CREATE TABLE pos_agent_devices (id INTEGER PRIMARY KEY, agent_version TEXT, last_seen_at TEXT)');
        DB::table('pos_agent_devices')->insert(['id' => 501, 'agent_version' => '1.0.0', 'last_seen_at' => null]);
        DB::table('system_settings')->insert(array_fill(0, 501, ['value' => 'private-marker@TaxNest.Com.Pk']));
        foreach ([0, 500] as $after) {
            $this->assertSame(1, Artisan::call('ops:domain-inventory', ['--after' => $after]));
            $this->assertStringNotContainsString('private-marker', ($output = Artisan::output()));
            $r = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('review', $r['config']['app.url']);
            $this->assertSame('legacy-reference', $r['config']['mail.from.address']);
            $this->assertSame('unknown-schema', $r['tables']['companies']);
            $this->assertSame($after ? null : 500, $r['next_after']);
            $this->assertSame($after ? 1 : 500, $r['tables']['system_settings']['legacy_matches']['value']);
            $this->assertSame($after ? 1 : 0, $r['tables']['pos_agent_devices']['never_seen']);
            $this->assertSame($after ? 1 : 0, $r['tables']['pos_agent_devices']['version_1_0_0']);
        }
        DB::statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, fbr_sandbox_url TEXT, fbr_production_url TEXT, pra_proxy_url TEXT)');
        DB::statement('CREATE TABLE app_updates (id INTEGER PRIMARY KEY, points TEXT, image_path TEXT)');
        $this->assertSame(0, Artisan::call('ops:domain-inventory', ['--after' => 500]));
        $this->assertSame(501, DB::table('system_settings')->count());
        $this->assertSame(2, Artisan::call('ops:domain-inventory', ['--after' => '-1']));
    }
}
