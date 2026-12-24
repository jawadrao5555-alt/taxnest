<?php

namespace Tests\Feature;

use App\Models\{AdminUser, Company, SupportCase};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class CallerDialPurgeTest extends TestCase
{
    use RefreshDatabase;

    private function companyWithCallbacks(string $code): Company
    {
        $company = Company::create(['name' => 'Synthetic '.$code, 'ntn' => $code, 'product_type' => 'pos']);
        foreach (['pending', 'dialed', 'expired'] as $status) {
            DB::table('pos_caller_dial_requests')->insert([
                'company_id' => $company->id, 'phone' => 'fictional', 'dial_digits' => 'fictional',
                'caller_name' => 'Synthetic caller', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $company;
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create(['name' => 'Synthetic reviewer', 'email' => $role.'@example.test',
            'password' => 'synthetic', 'role' => $role]);
    }

    public function test_only_authorized_purge_removes_target_callbacks_and_preserves_support_evidence(): void
    {
        Http::preventStrayRequests();
        $target = $this->companyWithCallbacks('DIAL-TARGET');
        $peer = $this->companyWithCallbacks('DIAL-PEER');
        $actor = $this->admin('admin');
        $case = SupportCase::create(['company_id' => $target->id, 'source_box' => 'inbox', 'source_uid' => 1801,
            'subject' => 'Synthetic retained case', 'status' => 'open', 'opened_at' => now(), 'assigned_admin_id' => $actor->id]);
        $url = '/admin/bin/'.$target->id.'/destroy';
        $target->delete();
        $this->actingAs($actor, 'admin')->delete($url)->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseCount('pos_caller_dial_requests', 6);
        $this->travel(Company::BIN_HOLD_DAYS + 1)->days();
        $this->actingAs($this->admin('support'), 'admin')->deleteJson($url)->assertForbidden();
        $this->assertDatabaseCount('pos_caller_dial_requests', 6);

        $this->actingAs($actor, 'admin')->delete($url)->assertRedirect()->assertSessionHas('success');
        $this->assertFalse(Company::withTrashed()->whereKey($target->id)->exists());
        $this->assertDatabaseMissing('pos_caller_dial_requests', ['company_id' => $target->id]);
        $this->assertSame(3, DB::table('pos_caller_dial_requests')->where('company_id', $peer->id)->count());
        $this->assertSame((int) $target->id, (int) $case->refresh()->company_id_snapshot);
        $this->assertNull($case->company_id);
        Http::assertNothingSent();
    }

    public function test_late_purge_failure_restores_callbacks_in_the_same_transaction(): void
    {
        $target = $this->companyWithCallbacks('DIAL-ROLLBACK');
        $target->delete();
        $this->travel(Company::BIN_HOLD_DAYS + 1)->days();
        Company::forceDeleting(function (Company $company) use ($target) {
            if ($company->is($target)) {
                $this->assertDatabaseMissing('pos_caller_dial_requests', ['company_id' => $target->id]);
                throw new \RuntimeException('Synthetic late purge failure');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->admin('admin'), 'admin')->delete('/admin/bin/'.$target->id.'/destroy');
            $this->fail('Expected purge rollback');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic late purge failure', $exception->getMessage());
        }
        $this->assertTrue(Company::onlyTrashed()->whereKey($target->id)->exists());
        $this->assertSame(3, DB::table('pos_caller_dial_requests')->where('company_id', $target->id)->count());
    }
}
