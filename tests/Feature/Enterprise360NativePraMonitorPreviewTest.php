<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDayCloseReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Enterprise360NativePraMonitorPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'enterprise360:preview-monitor';

    private const BUSINESS_DATE = '2026-11-12';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-13 06:00:00', 'Asia/Karachi'));
    }

    public function test_local_owner_preview_reads_the_exact_frozen_amount_from_its_own_company(): void
    {
        $company = $this->company('One');
        $owner = $this->user($company);
        $foreign = $this->company('Two');
        $this->report($company, '1042.17');
        $this->report($foreign, '9341.22');

        DB::enableQueryLog();
        try {
            $result = $this->preview($owner);
            foreach (DB::getQueryLog() as $query) {
                self::assertStringStartsWith('select', strtolower(ltrim($query['query'])));
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertSame('complete', $result['coverage']);
        self::assertSame('104217', $result['net_paisa']);
        self::assertSame([$company->id], array_column($result['installations'], 'installation_id'));
        self::assertSame(self::BUSINESS_DATE, $result['business_date']);
        self::assertSame('PRA POS frozen Z-report totals', $result['source']);
        self::assertDatabaseCount('pos_day_close_reports', 2);
    }

    public function test_absent_close_or_branch_coverage_withholds_the_total_while_a_frozen_zero_is_known(): void
    {
        $company = $this->company('One');
        $owner = $this->user($company);

        $missing = $this->preview($owner);
        self::assertSame('unavailable', $missing['coverage']);
        self::assertNull($missing['net_paisa']);
        self::assertSame('unknown', $missing['installations'][0]['status']);

        $this->report($company, '0.00');
        $zero = $this->preview($owner);
        self::assertSame('complete', $zero['coverage']);
        self::assertSame('0', $zero['net_paisa']);

        Branch::create(['company_id' => $company->id, 'name' => 'Synthetic outlet', 'code' => 'QA']);
        $branch = $this->preview($owner);
        self::assertSame('unavailable', $branch['coverage']);
        self::assertNull($branch['net_paisa']);
    }

    public function test_inactive_staff_and_owners_outside_pra_pos_do_not_receive_evidence(): void
    {
        $company = $this->company('One');
        $this->report($company, '48.00');
        $staff = $this->user($company, 'employee');
        $inactive = $this->user($company, 'company_admin', false);
        $otherProduct = $this->user($this->company('DI', 'di'));

        foreach ([$staff, $inactive, $otherProduct] as $user) {
            $this->artisan(self::COMMAND, ['--owner-id' => $user->id, '--date' => self::BUSINESS_DATE])
                ->expectsOutput('The selected user must be an active PRA POS company owner.')
                ->assertFailed();
        }
    }

    public function test_open_future_and_invalid_days_are_rejected_before_reading_a_close(): void
    {
        $owner = $this->user($this->company('One'));

        foreach (['2026-11-13', '2026-11-14', '2026-02-30'] as $date) {
            $this->artisan(self::COMMAND, ['--owner-id' => $owner->id, '--date' => $date])
                ->expectsOutput('Choose a past business date in YYYY-MM-DD format.')
                ->assertFailed();
        }
    }

    private function company(string $name, string $product = 'pos'): Company
    {
        return Company::create([
            'name' => 'Synthetic Monitor '.$name,
            'ntn' => 'SYNTH-MON-'.$name,
            'product_type' => $product,
            'status' => 'approved',
            'company_status' => 'active',
        ]);
    }

    private function user(Company $company, string $role = 'company_admin', bool $active = true): User
    {
        return User::factory()->create(['company_id' => $company->id, 'role' => $role, 'is_active' => $active]);
    }

    private function report(Company $company, string $amount): void
    {
        PosDayCloseReport::create([
            'company_id' => $company->id,
            'branch_id' => PosDayCloseReport::NO_BRANCH,
            'report_date' => self::BUSINESS_DATE,
            'report_number' => 'QA-Z-00001',
            'total_amount' => $amount,
        ]);
    }

    private function preview(User $actor): array
    {
        self::assertSame(0, Artisan::call(self::COMMAND, [
            '--owner-id' => $actor->id,
            '--date' => self::BUSINESS_DATE,
        ]));

        return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_one_saved_day_requires_both_owners_and_revocation_preserves_native_history(): void
    {
        $source = $this->company('Source');
        $viewer = $this->company('Viewer');
        $owner = $this->user($source);
        $reader = $this->user($viewer);
        $other = $this->user($viewer);
        $this->report($source, '42.03');
        $this->report($viewer, '990.00');
        $links = app(\App\Services\Enterprise360\OwnerMonitorLink::class);
        $this->actingAs($owner);
        $id = $links->invite($viewer->id, $reader->id, self::BUSINESS_DATE, now()->addHour());
        $this->denied(fn () => $links->accept($id));
        $this->actingAs($other);
        $this->denied(fn () => $links->accept($id));
        $this->denied(fn () => $links->revoke($id));
        $this->actingAs($reader);
        $this->denied(fn () => $links->read($id));
        $links->accept($id);
        $links->accept($id);
        $result = $links->read($id);
        self::assertSame('4203', $result['net_paisa']);
        self::assertSame([$source->id], array_column($result['installations'], 'installation_id'));
        self::assertSame('99000', $this->preview($reader)['net_paisa']);
        $owner->update(['is_active' => false]);
        $this->denied(fn () => $links->read($id));
        $this->actingAs($reader);
        $links->revoke($id);
        $owner->update(['is_active' => true]);
        $this->actingAs($owner);
        $links->revoke($id);
        $this->actingAs($reader);
        $this->denied(fn () => $links->read($id));
        $this->denied(fn () => $links->accept($id));
        $this->assertDatabaseHas('enterprise_monitor_links', ['id' => $id, 'revoked_by' => $reader->id]);
        $this->assertDatabaseCount('pos_day_close_reports', 2);
    }

    public function test_link_rechecks_branch_coverage_scope_and_exact_expiry(): void
    {
        $source = $this->company('Source');
        $viewer = $this->company('Viewer');
        $owner = $this->user($source);
        $reader = $this->user($viewer);
        $this->report($source, '0.00');
        $links = app(\App\Services\Enterprise360\OwnerMonitorLink::class);
        $this->actingAs($owner);
        $this->denied(fn () => $links->invite($source->id, $reader->id, self::BUSINESS_DATE, now()->addHour()));
        $expires = now()->addHour();
        $id = $links->invite($viewer->id, $reader->id, self::BUSINESS_DATE, $expires);
        $this->actingAs($reader);
        $links->accept($id);
        self::assertSame('0', $links->read($id)['net_paisa']);
        Branch::create(['company_id' => $source->id, 'name' => 'Synthetic outlet', 'code' => 'QA']);
        self::assertNull($links->read($id)['net_paisa']);
        $this->travelTo($expires);
        $this->denied(fn () => $links->read($id));
        $this->denied(fn () => $links->accept($id));
    }

    public function test_delegated_sessions_cannot_supply_either_owners_consent_or_read_or_revoke(): void
    {
        $source = $this->company('Source');
        $viewer = $this->company('Viewer');
        $owner = $this->user($source);
        $reader = $this->user($viewer);
        $this->report($source, '42.03');
        $links = app(\App\Services\Enterprise360\OwnerMonitorLink::class);
        $invite = fn () => $links->invite($viewer->id, $reader->id, self::BUSINESS_DATE, now()->addHour());

        foreach (['impersonation', \App\Services\ConsultantService::SESSION_KEY] as $key) {
            $this->actingAs($owner);
            session()->put($key, ['readonly' => false]);
            $this->denied($invite);
            session()->forget($key);
            $id = $invite();
            $this->actingAs($reader);
            session()->put($key, ['readonly' => false]);
            $this->denied(fn () => $links->accept($id));
            $this->assertDatabaseHas('enterprise_monitor_links', ['id' => $id, 'accepted_at' => null]);
            session()->forget($key);
            $links->accept($id);
            session()->put($key, ['readonly' => true]);
            $this->denied(fn () => $links->read($id));
            $this->denied(fn () => $links->revoke($id));
            session()->forget($key);
            self::assertSame('4203', $links->read($id)['net_paisa']);
            $this->actingAs($owner);
            $links->revoke($id);
            $this->actingAs($reader);
            $this->denied(fn () => $links->read($id));
        }
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected scoped owner denial.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            self::assertTrue(true);
        }
    }
}
