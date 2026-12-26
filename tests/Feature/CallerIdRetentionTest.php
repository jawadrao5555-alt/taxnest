<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CallerIdRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS = 'pos_caller_events';
    private const DIAL = 'pos_caller_dial_requests';

    public function test_deployment_alone_cannot_prune_even_if_invoked_directly(): void
    {
        $company = Company::create(['name' => 'Synthetic opt-in', 'product_type' => 'pos', 'ntn' => 'FAKE-OFF']);
        $old = now()->subDays(4);
        DB::table(self::EVENTS)->insert(['company_id' => $company->id, 'created_at' => $old, 'ring_at' => $old]);
        $this->insertCallback($company->id, ['created_at' => $old, 'expires_at' => $old]);
        $event = collect(app(Schedule::class)->events())->sole(
            fn ($event) => str_contains($event->command ?? '', 'caller-id:prune')
        );
        $passes = $event->filtersPass(app());
        if ($passes) {
            $this->artisan('caller-id:prune')->assertSuccessful();
        }
        $this->assertDatabaseCount(self::EVENTS, 1);
        $this->assertDatabaseCount(self::DIAL, 1);
        $this->assertFalse($passes);
        $this->assertFalse(config('features.enable_caller_id_pruning'));
        foreach ([false, null, 'false', 'yes', 1] as $value) {
            config(['features.enable_caller_id_pruning' => $value]);
            $this->assertFalse($event->filtersPass(app()));
            $this->artisan('caller-id:prune')->expectsOutput('Caller ID pruning disabled.')->assertSuccessful();
            $this->assertDatabaseCount(self::EVENTS, 1);
            $this->assertDatabaseCount(self::DIAL, 1);
        }
        config(['features.enable_caller_id_pruning' => true]);
        $this->assertTrue($event->filtersPass(app()));
        $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 1 callbacks.')->assertSuccessful();
        $this->assertDatabaseCount(self::EVENTS, 0);
        $this->assertDatabaseCount(self::DIAL, 0);
    }

    public function test_idle_schedule_ages_handset_rings_from_occurrence_and_callbacks_from_creation(): void
    {
        config(['features.enable_caller_id_pruning' => true]);
        Http::preventStrayRequests();
        $event = collect(app(Schedule::class)->events())->sole(
            fn ($event) => str_contains($event->command ?? '', 'caller-id:prune')
        );
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        $this->freezeSecond();
        $company = Company::create(['name' => 'Synthetic retention', 'product_type' => 'pos', 'ntn' => 'FAKE-RET']);
        DB::table('companies')->where('id', $company->id)->update([
            'is_internal_account' => true, 'caller_id_enabled' => true, 'status' => 'approved',
        ]);
        $token = $company->id.'|synthetic-test-only';
        DB::table('pos_caller_devices')->insert([
            'company_id' => $company->id, 'token_hash' => hash('sha256', $token),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $when = now()->subHours(47);
        $this->withToken($token)->postJson('/api/caller-app/v1/ring', [
            'name' => 'Fictional only', 'uuid' => 'synthetic-delay', 'at' => $when->getTimestampMs(),
        ])->assertOk()->assertJson(['accepted' => true]);
        $ring = DB::table(self::EVENTS)->where('company_id', $company->id)->sole();
        $this->assertSame($when->toDateTimeString(), $ring->ring_at);
        $this->assertSame(now()->toDateTimeString(), $ring->created_at);
        foreach (['pending', 'dialed', 'expired', 'failed', 'delivered'] as $status) {
            $this->insertCallback($company->id, [
                'status' => $status, 'created_at' => $when, 'expires_at' => $when->copy()->addMinute(),
                'delivered_at' => $status === 'delivered' ? $when : null,
            ]);
        }

        $this->travel(1)->hour();
        $this->artisan('caller-id:prune')->expectsOutput('Removed 0 rings and 0 callbacks.')->assertSuccessful();
        $this->travel(1)->hour();
        $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 5 callbacks.')->assertSuccessful();
        $this->assertDatabaseMissing(self::EVENTS, ['id' => $ring->id]);
        $this->assertDatabaseMissing(self::DIAL, ['company_id' => $company->id]);
        $this->assertDatabaseHas('pos_caller_devices', ['company_id' => $company->id]);

        $this->insertCallback($company->id, ['created_at' => $when, 'expires_at' => $when->copy()->addMinute()]);
        $this->withToken($token)->getJson('/api/caller-app/v1/dial-requests?notif=1')
            ->assertOk()->assertJsonPath('requests', []);
        $this->assertDatabaseHas(self::DIAL, ['company_id' => $company->id, 'status' => 'expired']);
        $this->artisan('caller-id:prune')->expectsOutput('Removed 0 rings and 1 callbacks.')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_bounded_repeatable_batches_keep_fresh_and_active_rows_across_companies(): void
    {
        config(['features.enable_caller_id_pruning' => true]);
        $this->freezeSecond();
        $old = now()->subDays(3);
        $companies = [
            Company::create(['name' => 'Synthetic A', 'product_type' => 'pos', 'ntn' => 'FAKE-A'])->id,
            Company::create(['name' => 'Synthetic B', 'product_type' => 'pos', 'ntn' => 'FAKE-B'])->id,
        ];
        foreach ($companies as $company) {
            DB::table(self::EVENTS)->insert(['company_id' => $company, 'ring_at' => $old, 'created_at' => $old]);
            DB::table(self::EVENTS)->insert(['company_id' => $company, 'ring_at' => now(), 'created_at' => now()]);
            DB::table('pos_customers')->insert(['company_id' => $company, 'name' => 'Synthetic', 'created_at' => $old]);
            $this->insertCallback($company, ['created_at' => $old, 'expires_at' => $old]);
            $this->insertCallback($company, ['created_at' => now()]);
            $this->insertCallback($company, ['created_at' => $old, 'expires_at' => now()->addMinute()]);
            $this->insertCallback($company, ['created_at' => $old, 'status' => 'delivered', 'delivered_at' => now()]);
            $this->insertCallback($company, ['created_at' => null]);
        }

        DB::enableQueryLog();
        foreach ($companies as $company) {
            $this->artisan('caller-id:prune --limit=1')->expectsOutput('Removed 1 rings and 1 callbacks.')->assertSuccessful();
            $this->assertDatabaseMissing(self::EVENTS, ['company_id' => $company, 'ring_at' => $old]);
            $this->assertDatabaseHas(self::EVENTS, ['company_id' => $company, 'ring_at' => now()]);
            $this->assertSame(4, DB::table(self::DIAL)->where('company_id', $company)->count());
            $this->assertDatabaseHas('pos_customers', ['company_id' => $company, 'name' => 'Synthetic']);
        }
        $this->artisan('caller-id:prune')->expectsOutput('Removed 0 rings and 0 callbacks.')->assertSuccessful();
        foreach (DB::getQueryLog() as $entry) {
            if (preg_match('/^(delete|insert|update)/i', $entry['query'])) {
                $this->assertMatchesRegularExpression('/^delete from ["`]pos_caller_(events|dial_requests)["`]/i', $entry['query']);
            }
        }
    }

    public function test_sparse_windows_advance_across_holes_and_wrap_even_with_new_inserts(): void
    {
        config(['features.enable_caller_id_pruning' => true]);
        $this->freezeSecond();
        $company = Company::create(['name' => 'Window', 'product_type' => 'pos', 'ntn' => 'FAKE-WIN']);
        $insert = function ($id, $age) use ($company) {
            DB::table(self::EVENTS)->insert(['id' => $id, 'company_id' => $company->id,
                'ring_at' => $age, 'created_at' => now()]);
        };
        $insert(1, now());
        $insert(5000, now()->subDays(3));
        $insert(5001, now()->subDays(3));
        $insert(900000, now()->subDays(3));
        $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 0 callbacks.')->assertSuccessful();
        $this->assertDatabaseMissing(self::EVENTS, ['id' => 5000]);
        $this->assertDatabaseHas(self::EVENTS, ['id' => 5001]);
        $insert(900001, now()->subDays(3));
        DB::table(self::EVENTS)->where('id', 1)->update(['ring_at' => now()->subDays(3)]);
        foreach ([5001, 900000, 1, 900001] as $id) {
            $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 0 callbacks.')->assertSuccessful();
            $this->assertDatabaseMissing(self::EVENTS, ['id' => $id]);
        }
    }

    public function test_missing_tables_and_legacy_occurrence_fallback(): void
    {
        config(['features.enable_caller_id_pruning' => true]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Legacy schema fixture requires in-memory SQLite.');
        }
        Schema::drop(self::DIAL);
        Schema::drop(self::EVENTS);
        $this->artisan('caller-id:prune')->expectsOutput('Removed 0 rings and 0 callbacks.')->assertSuccessful();
        Schema::create(self::EVENTS, function ($table) {
            $table->id();
            $table->timestamp('created_at')->nullable();
        });
        foreach ([now()->subDays(3), now(), null] as $created) {
            DB::table(self::EVENTS)->insert(['created_at' => $created]);
        }
        $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 0 callbacks.')->assertSuccessful();
        Schema::table(self::EVENTS, fn ($table) => $table->dateTime('ring_at')->nullable());
        DB::table(self::EVENTS)->insert(['created_at' => now()->subDays(3)]);
        $this->artisan('caller-id:prune')->expectsOutput('Removed 1 rings and 0 callbacks.')->assertSuccessful();
        $this->assertDatabaseCount(self::EVENTS, 2);
    }

    private function insertCallback(int $company, array $attributes): void
    {
        DB::table(self::DIAL)->insert($attributes + [
            'company_id' => $company, 'phone' => 'synthetic', 'dial_digits' => 'synthetic',
        ]);
    }
}
