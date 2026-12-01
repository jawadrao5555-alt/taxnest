<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentCoreSaleDayCloseReplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_lost_ack_and_equivalent_retry_do_not_recreate_a_day_closed_bill(): void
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
        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic other branch', 'is_active' => true,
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
        foreach (['synthetic-counter-a', 'synthetic-counter-b'] as $device) {
            DB::table('pos_agent_devices')->insert([
                'company_id' => $company->id, 'device_uid' => $device,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
        }
        DB::table('saas_local_bill_retention')->insert(['company_id' => $company->id, 'retain' => false]);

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
        $first = $send($event)->assertOk()->assertJsonPath('results.0.status', 'projected')->json('results.0');
        $id = $first['transaction_id'];
        $reference = $first['invoice_number'];
        $this->assertDatabaseHas('pos_transactions', ['id' => $id, 'branch_id' => $branch]);
        $this->assertDatabaseHas('pos_payments', ['transaction_id' => $id, 'amount' => 100]);

        $this->actingAs($actor, 'pos')->withSession([BranchContextService::SESSION_KEY => $branch])
            ->from('/pos/day-close')->post('/pos/day-close', ['date' => '2026-11-29'])->assertSessionHas('success');
        $this->assertDatabaseMissing('pos_transactions', ['id' => $id]);
        $this->assertDatabaseMissing('pos_payments', ['transaction_id' => $id]);
        $this->assertDatabaseMissing('saas_local_bill_records', ['company_id' => $company->id]);
        $dayReports = DB::table('pos_day_close_reports')->where('company_id', $company->id)->get()->all();
        $markers = DB::table('pos_sale_replays')->where('company_id', $company->id)->get()->all();
        $this->assertCount(1, $dayReports);
        $this->assertCount(1, $markers);

        $this->travelTo($stamp->addDay());
        $send($event)->assertOk()->assertJsonPath('duplicate_count', 1)->assertJsonPath('results.0', $first);
        $changed = $event;
        $changed['payload']['sale']['items'][0]['name'] = 'Different same-total line';
        $send($changed)->assertConflict();
        $alternate = $event;
        $alternate['event_id'] = 'alternate-synthetic-sale';
        $alternate['idempotency_key'] = 'alternate-synthetic-sale-key';
        $alternate['scope']['device_id'] = 'synthetic-counter-b';
        $send($alternate)->assertOk()->assertJsonPath('acknowledged_ids.0', $alternate['event_id'])
            ->assertJsonPath('results.0.replayed', true)
            ->assertJsonPath('results.0.receipt_unavailable', true)
            ->assertJsonPath('results.0.transaction_id', $id)
            ->assertJsonPath('results.0.invoice_number', $reference);

        $changedContents = $alternate;
        $changedContents['event_id'] = 'changed-contents-synthetic-sale';
        $changedContents['idempotency_key'] = 'changed-contents-synthetic-sale-key';
        $changedContents['payload']['sale']['items'][0]['name'] = 'Different same-total line';
        $send($changedContents)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id')
            ->assertJsonMissingPath('results.0.invoice_number');

        $changedAmount = $alternate;
        $changedAmount['event_id'] = 'changed-amount-synthetic-sale';
        $changedAmount['idempotency_key'] = 'changed-amount-synthetic-sale-key';
        $changedAmount['payload']['sale']['items'][0]['unit_price'] = 110;
        $changedAmount['payload']['sale']['totals']['total_amount'] = 110;
        $send($changedAmount)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id');

        $foreignBranch = $alternate;
        $foreignBranch['event_id'] = 'other-branch-synthetic-sale';
        $foreignBranch['idempotency_key'] = 'other-branch-synthetic-sale-key';
        $foreignBranch['scope']['branch_id'] = (string) $otherBranch;
        $send($foreignBranch)->assertOk()->assertJsonCount(0, 'acknowledged_ids')
            ->assertJsonPath('results.0.status', 'rejected')
            ->assertJsonMissingPath('results.0.transaction_id')
            ->assertJsonMissingPath('results.0.invoice_number');

        $this->assertDatabaseMissing('pos_transactions', ['company_id' => $company->id]);
        $this->assertDatabaseMissing('pos_payments', ['transaction_id' => $id]);
        $this->assertEquals($dayReports, DB::table('pos_day_close_reports')->where('company_id', $company->id)->get()->all());
        $this->assertEquals($markers, DB::table('pos_sale_replays')->where('company_id', $company->id)->get()->all());
        Http::assertNothingSent();
    }
}
