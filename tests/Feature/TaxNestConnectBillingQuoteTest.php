<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaxNestConnectBillingQuoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_gate_and_existing_admin_permission_are_enforced(): void
    {
        $manager = $this->administrator('super_admin');
        $this->actingAs($manager, 'admin')->getJson($this->routeFor(1))->assertNotFound();

        config(['taxnest-connect-billing.enabled' => true]);
        $this->actingAs($this->administrator('support'), 'admin')
            ->postJson($this->routeFor(1), $this->offer())->assertForbidden();
        $this->actingAs($manager, 'admin')->withSession(['impersonation.readonly' => true])
            ->getJson($this->routeFor(1))->assertForbidden();
        $this->assertDatabaseCount('connect_billing_quotes', 0);
    }

    public function test_tenant_scoped_retries_preserve_price_and_do_not_activate_billing(): void
    {
        config(['taxnest-connect-billing.enabled' => true]);
        $actor = $this->administrator('super_admin');
        $this->actingAs($actor, 'admin');
        $firstCompany = Company::create(['name' => 'Synthetic Connect East', 'ntn' => '9990511', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved', 'company_status' => 'active'])->id;
        $secondCompany = Company::create(['name' => 'Synthetic Connect West', 'ntn' => '9990512', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved', 'company_status' => 'active'])->id;
        $plan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic existing plan', 'product_type' => 'erps', 'price' => 500,
            'invoice_limit' => 50, 'user_limit' => 1, 'branch_limit' => 1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $firstCompany, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
            'purchase_snapshot' => ['version' => 'fixture', 'price' => 500],
        ]);
        $existingSubscriptions = DB::table('subscriptions')->orderBy('id')->get()->toArray();

        $offer = $this->offer();
        $path = $this->routeFor($firstCompany);
        $issued = $this->postJson($path, $offer)->assertCreated()
            ->assertJsonPath('terms.quoted_total_minor', 9000)
            ->assertJsonPath('activation', 'not_available');
        $reference = $issued->json('reference');
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()
            ->assertJsonPath('billing_cycle', 'quarterly')
            ->assertJsonPath('existing_product_subscription.phase', 'active')
            ->assertJsonPath('existing_product_subscription.changed', false)
            ->assertJsonPath('quote_state', 'valid')
            ->assertJsonPath('activation.status', 'blocked');
        $this->getJson($this->routeFor($secondCompany).'/'.$reference.'/preflight')->assertNotFound();
        $this->travel(31)->days();
        $this->getJson($path.'/'.$reference.'/preflight')->assertOk()->assertJsonPath('quote_state', 'expired')
            ->assertJsonPath('activation.status', 'blocked');
        $this->postJson($path, $offer)->assertOk()->assertJsonPath('reference', $reference);
        $this->travelBack();

        $this->postJson($path, array_replace($offer, ['discount_minor' => 999]))->assertConflict();
        $this->getJson($this->routeFor($secondCompany))->assertOk()->assertJsonCount(0, 'quotes');
        $second = $this->postJson($this->routeFor($secondCompany), $offer)->assertCreated();
        $this->assertNotSame($reference, $second->json('reference'));
        $this->assertDatabaseCount('connect_billing_quotes', 2);
        $this->assertDatabaseHas('connect_billing_quotes', [
            'company_id' => $firstCompany, 'created_by_admin_id' => $actor->id, 'reference' => $reference,
        ]);
        $this->assertEquals($existingSubscriptions, DB::table('subscriptions')->orderBy('id')->get()->toArray());
    }

    private function administrator(string $role): AdminUser
    {
        return AdminUser::query()->create([
            'name' => 'Synthetic billing tester',
            'email' => $role.'-billing@example.test',
            'password' => 'fictional-password-for-local-test',
            'role' => $role,
        ]);
    }

    private function routeFor(int $company): string
    {
        return '/admin/connect/billing/companies/'.$company.'/quotes';
    }

    private function offer(): array
    {
        return [
            'request_id' => Str::uuid()->toString(), 'service' => 'fbr_pos_ims',
            'term_months' => 3, 'subtotal_minor' => 10000, 'discount_minor' => 1000,
            'invoice_allowance' => 100, 'overage_unit_minor' => 50,
            'expires_on' => today()->addDays(30)->toDateString(),
        ];
    }
}
