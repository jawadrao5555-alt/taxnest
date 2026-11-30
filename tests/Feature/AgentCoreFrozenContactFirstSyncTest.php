<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\PosCustomer;
use App\Models\User;
use App\Services\BranchContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentCoreFrozenContactFirstSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_historical_contact_syncs_but_unproven_frozen_contact_requires_review(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(14, 0));
        Http::fake();
        $company = Company::create([
            'name' => 'Synthetic Agent replay shop', 'ntn' => Str::random(12),
            'email' => Str::uuid().'@shop.test', 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'pos',
            'is_internal_account' => true, 'pra_reporting_enabled' => false,
        ]);
        $company->forceFill([
            'agent_api_key' => 'synthetic-day-close-key', 'agent_enabled' => true,
            'agent_core_enabled' => true,
            'pos_dayclose_provisional_action' => 'delete', 'pos_dayclose_final_local_action' => 'delete',
        ])->save();
        $stamp = now();
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic counter branch', 'is_active' => true,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'role' => 'company_admin', 'pos_role' => 'pos_admin',
            'default_branch_id' => $branch, 'is_active' => true,
        ]);
        DB::table('subscriptions')->insert([
            'company_id' => $company->id, 'active' => true, 'start_date' => $stamp->toDateString(),
            'override_type' => 'lifetime', 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);
        foreach (['synthetic-counter-a'] as $device) {
            DB::table('pos_agent_devices')->insert([
                'company_id' => $company->id, 'device_uid' => $device,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        }
        DB::table('saas_local_bill_retention')->insert(['company_id' => $company->id, 'retain' => false]);

        $customer = PosCustomer::create([
            'company_id' => $company->id, 'name' => 'Synthetic Contact', 'phone' => '03001234567',
            'is_active' => true,
        ]);

        $event = [
            'event_id' => 'initial-synthetic-sale', 'event_type' => 'sale.created',
            'idempotency_key' => 'initial-synthetic-sale-key', 'occurred_at' => $stamp->toIso8601String(),
            'scope' => [
                'company_id' => (string) $company->id, 'branch_id' => (string) $branch,
                'device_id' => 'synthetic-counter-a', 'user_id' => (string) $actor->id,
            ],
            'payload' => [
                'schema' => 'pra.manual-immediate.v1',
                'sale' => [
                    'offline_uuid' => (string) Str::uuid(),
                    'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
                    'items' => [['type' => 'manual', 'name' => 'Synthetic Meal', 'quantity' => 1,
                        'unit_price' => 100, '_manual' => true, 'is_tax_exempt' => true]],
                    'payment_method' => 'cash', 'discount_type' => 'amount', 'discount_value' => 0,
                    'cash_received' => 100, 'totals' => ['total_amount' => 100],
                ],
            ],
        ];
        $send = fn (array $event) => $this->withToken('synthetic-day-close-key')->postJson('/api/agent/v2/events', [
            'version' => 1, 'device_uid' => $event['scope']['device_id'], 'events' => [$event],
        ]);
        $this->travelTo($stamp->copy()->addMinute());
        $this->actingAs($actor, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->patchJson(route('pos.api.customers.contact', $customer->id), [
                'name' => 'Synthetic Contact corrected', 'expected_phone' => '03001234567', 'phone' => '03111234567',
            ])->assertOk();
        $audit = AuditLog::where('company_id', $company->id)->where('entity_type', 'PosCustomer')
            ->where('action', 'pos_customer_contact_changed')->where('entity_id', $customer->id)->sole();
        $this->assertSame('03001234567', $audit->old_values['phone']);
        $this->assertSame('03111234567', $audit->new_values['phone']);
        $this->assertSame($actor->id, (int) $audit->user_id);

        $accepted = $send($event)->assertOk()->assertJsonPath('acknowledged_ids.0', $event['event_id'])
            ->assertJsonPath('results.0.status', 'projected')->json('results.0');
        $this->assertDatabaseHas('pos_transactions', [
            'id' => $accepted['transaction_id'], 'company_id' => $company->id, 'branch_id' => $branch,
            'customer_id' => $customer->id, 'customer_name' => 'Synthetic Contact', 'customer_phone' => '03001234567',
        ]);
        $this->assertDatabaseHas('pos_payments', ['transaction_id' => $accepted['transaction_id'], 'amount' => 100]);
        $this->assertSame($accepted, $send($event)->assertOk()->json('results.0'));

        $unknown = $event;
        $unknown['event_id'] = 'unproven-synthetic-sale';
        $unknown['idempotency_key'] = 'unproven-synthetic-sale-key';
        $unknown['payload']['sale']['offline_uuid'] = (string) Str::uuid();
        $unknown['payload']['sale']['customer_phone'] = '03221234567';
        $response = $send($unknown)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonCount(0, 'rejected')
            ->assertJsonPath('results.0.status', 'reconciliation-required')
            ->assertJsonPath('results.0.dependency', 'customer-contact-review')
            ->assertJsonMissingPath('results.0.transaction_id');
        $this->assertSame($response->json('results.0'), $send($unknown)->assertOk()->json('results.0'));
        $this->assertSame(1, DB::table('pos_transactions')->where('company_id', $company->id)->count());
        $this->assertSame(1, DB::table('pos_sale_replays')->where('company_id', $company->id)->count());
        $this->assertSame('03111234567', $customer->fresh()->phone);
        Http::assertNothingSent();
    }
}
