<?php

namespace Tests\Feature;

use App\Models\{AdminUser, Company, ConsultantCommission, ConsultantProfile, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConsultantPayoutDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_payout_rows_and_totals_keep_paisa_without_changing_the_ledger(): void
    {
        $admin = AdminUser::create(['name' => 'Synthetic admin', 'email' => 'totals@example.test',
            'password' => 'synthetic', 'role' => 'admin']);
        $company = Company::create(['name' => 'Synthetic company', 'ntn' => 'TEST-LEDGER', 'product_type' => 'di']);
        $user = User::create(['company_id' => $company->id, 'name' => 'Test consultant',
            'email' => 'display@example.test', 'password' => 'synthetic', 'role' => 'company_admin']);
        ConsultantProfile::create(['user_id' => $user->id, 'referral_code' => 'TESTABC',
            'status' => 'active', 'commission_rate' => 10]);
        foreach (['pending', 'pending', 'paid'] as $status) {
            ConsultantCommission::create(['consultant_user_id' => $user->id, 'company_name' => 'Fictional payer',
                'base_amount' => '123.40', 'rate_percent' => '10.00', 'amount' => '12.34',
                'status' => $status, 'paid_at' => $status === 'paid' ? now() : null]);
        }

        $before = ConsultantCommission::orderBy('id')->get()->toArray();
        $page = $this->actingAs($admin, 'admin')->get('/admin/consultants')->assertOk()
            ->assertSeeText('Rs 24.68 total')->assertSeeText('Pending total Rs 24.68')
            ->assertSeeText('base 123.40 @ 10%')->assertSee('>24.68</td>', false);
        // Two pending lines, a paid line and the consultant's paid total.
        $this->assertSame(4, substr_count($page->getContent(), '>12.34</td>'));
        $this->assertSame($before, ConsultantCommission::orderBy('id')->get()->toArray());
    }
}
