<?php

namespace Tests\Feature;

use App\Models\AgentCoreEvent;
use App\Models\Company;
use App\Services\AgentCoreProjectorRegistry;
use App\Services\AgentCoreProjectionService;
use App\Services\AgentCoreRestaurantProjector;
use App\Services\KotPrintService;
use App\Services\AgentCoreSaleProjector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class AgentCoreRestaurantProjectorTest extends TestCase
{
    private Company $company;
    private AgentCoreRestaurantProjector $projector;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        $this->schema();
        $now = now();
        foreach ([1, 2] as $id) DB::table('companies')->insert(['id' => $id, 'name' => "C{$id}", 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[10, 1], [11, 1], [20, 2]] as [$id, $company]) DB::table('users')->insert([
            'id' => $id, 'company_id' => $company, 'name' => "U{$id}", 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('pos_products')->insert(['id' => 50, 'company_id' => 1, 'name' => 'Burger', 'category' => 'Grill', 'price' => 5, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('pos_deals')->insert(['id' => 77, 'company_id' => 1, 'name' => 'Burger Combo', 'price' => 15, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[70, 1, '1'], [71, 1, '2'], [72, 2, 'X']] as [$id, $company, $number]) DB::table('restaurant_tables')->insert([
            'id' => $id, 'company_id' => $company, 'table_number' => $number, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->company = Company::findOrFail(1);
        $this->projector = app(AgentCoreRestaurantProjector::class);
    }

    public function test_order_table_claim_cancel_and_revision_rules(): void
    {
        $this->assertSame('projected', $this->projectCommand('open', 'order.opened', 1, [
            'business_date' => '2026-10-06', 'table_id' => 70,
            'lines' => [['line_id' => 501, 'item_type' => 'product', 'item_id' => 50, 'quantity' => 2]],
        ])->status);
        $this->assertDatabaseHas('restaurant_tables', ['id' => 70, 'status' => 'occupied']);
        $this->assertSame('projected', $this->projectCommand('claim', 'order.claimed', 2)->status);
        $loser = $this->projectCommand('loser', 'order.claimed', 3, [], ['company_id' => '1', 'branch_id' => '3', 'user_id' => '11']);
        $this->assertSame('already_claimed', $loser->result['code']);
        $gap = $this->projectCommand('gap', 'order.cancelled', 5);
        $this->assertSame('retryable', $gap->status);
        $this->assertSame('aggregate-revision:counter:100:4', $gap->dependency);
        $this->assertSame('projected', $this->projectCommand('cancel', 'order.cancelled', 4)->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => 100, 'status' => 'cancelled']);
        $this->assertDatabaseHas('restaurant_tables', ['id' => 70, 'status' => 'available', 'occupied_since' => null]);
    }

    public function test_printed_pair_cannot_be_replaced_by_ordinary_amendment_or_whole_cancel(): void
    {
        $line = ['line_id'=>501, 'item_type'=>'product', 'item_id'=>50, 'quantity'=>2];
        $this->assertSame('projected', $this->projectCommand('open', 'order.opened', 1, [
            'business_date'=>'2026-10-06', 'table_id'=>70, 'lines'=>[$line],
        ])->status);
        $this->assertSame([501], $this->projectCommand('printed', 'kot.printed', 2)->result['printed_line_ids']);
        $line['quantity'] = 1;
        $amend = $this->projectCommand('replace', 'order.amended', 3, ['lines'=>[$line]]);
        $this->assertSame('kot_lines_immutable', $amend->result['code']);
        $cancel = $this->projectCommand('whole', 'order.cancelled', 4);
        $this->assertSame('kot_lines_immutable', $cancel->result['code'] ?? $cancel->status);
        $this->assertDatabaseHas('restaurant_order_items', ['id'=>501,'quantity'=>2]);
        $this->assertDatabaseHas('restaurant_tables', ['id'=>70,'status'=>'occupied']);
    }

    public function test_shift_is_tenant_scoped_and_preserves_occupied_timer(): void
    {
        $this->projectCommand('open', 'order.opened', 1, ['business_date' => '2026-10-06', 'table_id' => 70,
            'lines' => [['item_type' => 'product', 'item_id' => 50, 'quantity' => 1]]]);
        $since = DB::table('restaurant_tables')->where('id', 70)->value('occupied_since');
        $this->assertSame('projected', $this->projectCommand('shift', 'table.shifted', 2, ['target_table_id' => 71])->status);
        $this->assertSame($since, DB::table('restaurant_tables')->where('id', 71)->value('occupied_since'));
        $this->assertSame('table_conflict', $this->projectCommand('foreign', 'table.shifted', 3, ['target_table_id' => 72])->result['code']);
    }

    public function test_amend_assign_and_release_use_the_same_locked_order_lifecycle(): void
    {
        $this->projectCommand('open', 'order.opened', 1, ['business_date' => '2026-10-06',
            'lines' => [['item_type' => 'product', 'item_id' => 50, 'quantity' => 1]]]);
        $amended = $this->projectCommand('amend', 'order.amended', 2, ['lines' => [
            ['item_type' => 'product', 'item_id' => 50, 'quantity' => 3],
        ]]);
        $this->assertSame('projected', $amended->status);
        $this->assertSame(15.0, (float) DB::table('restaurant_orders')->where('id', 100)->value('subtotal'));
        $this->assertSame('projected', $this->projectCommand('assign', 'table.assigned', 3, ['table_id' => 70])->status);
        $this->assertSame('projected', $this->projectCommand('release', 'table.released', 4)->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => 100, 'table_id' => null]);
        $this->assertDatabaseHas('restaurant_tables', ['id' => 70, 'status' => 'available']);
    }

    public function test_optional_cashier_policy_blocks_queued_confirmation_without_closing_order(): void
    {
        (require database_path('migrations/2026_11_16_120000_create_pos_online_payment_policies_table.php'))->up();
        DB::table('pos_online_payment_policies')->insert(['company_id' => 1, 'user_id' => 10, 'requires_approval' => true, 'updated_by' => 11]);
        $this->projectCommand('open-policy', 'order.opened', 1, ['business_date' => '2026-10-06',
            'lines' => [['item_type' => 'product', 'item_id' => 50, 'quantity' => 1]]]);
        DB::table('restaurant_orders')->where('id', 100)->update(['online_payment_awaited_at' => now()]);
        $blocked = $this->projectCommand('policy-blocked', 'order.settled', 2, [
            'transaction_id' => 900, 'business_date' => '2026-10-06', 'online_payment_confirmed' => true,
        ]);
        $this->assertSame('rejected', $blocked->status);
        $this->assertSame('online_payment_admin_approval_required', $blocked->result['code']);
        $this->assertDatabaseHas('restaurant_orders', ['id' => 100, 'status' => 'held']);
        $this->assertSame(0, DB::table('pos_transactions')->count());
    }

    public function test_atomic_settlement_enforces_online_gate_branch_and_business_date(): void
    {
        $this->projectCommand('open', 'order.opened', 1, ['business_date' => '2026-10-06',
            'lines' => [['item_type' => 'product', 'item_id' => 50, 'quantity' => 1]]]);
        DB::table('restaurant_orders')->where('id', 100)->update(['online_payment_awaited_at' => now()]);
        DB::table('pos_transactions')->insert([
            'id' => 900, 'company_id' => 1, 'branch_id' => 3, 'business_date' => '2026-10-06',
            'invoice_number' => 'INV-900', 'payment_method' => 'qr_payment', 'subtotal' => 5,
            'tax_amount' => 0, 'total_amount' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $blocked = $this->projectCommand('blocked', 'order.settled', 2, ['transaction_id' => 900, 'business_date' => '2026-10-06']);
        $this->assertSame('online_payment_awaited', $blocked->result['code']);
        $settled = $this->projectCommand('settled', 'order.settled', 3, [
            'transaction_id' => 900, 'business_date' => '2026-10-06', 'online_payment_confirmed' => true,
        ]);
        $this->assertSame('projected', $settled->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => 100, 'status' => 'completed', 'pos_transaction_id' => 900]);
    }

    public function test_kot_printed_respects_hidden_lines_and_station_routing(): void
    {
        DB::table('pos_stations')->insert(['id' => 80, 'company_id' => 1, 'name' => 'Grill',
            'categories' => json_encode(['Grill']), 'created_at' => now(), 'updated_at' => now()]);
        $this->projectCommand('open', 'order.opened', 1, ['business_date' => '2026-10-06', 'order_type' => 'delivery', 'lines' => [
            ['line_id' => 501, 'item_type' => 'product', 'item_id' => 50, 'quantity' => 1],
            ['line_id' => 502, 'item_type' => 'manual', 'name' => 'Delivery Charges', 'quantity' => 1, 'unit_price_cents' => 100, 'skip_kitchen' => true],
        ]]);
        $outcome = $this->projectCommand('printed', 'kot.printed', 2, ['station_id' => 80]);
        $this->assertSame([501], $outcome->result['printed_line_ids']);
        $this->assertNotNull(DB::table('restaurant_order_items')->where('id', 501)->value('kot_printed_at'));
        $this->assertNull(DB::table('restaurant_order_items')->where('id', 502)->value('kot_printed_at'));
        $requested = $this->projectCommand('requested', 'kot.requested', 3, ['delta' => true]);
        $this->assertSame('rejected', $requested->status);
        $this->assertSame('kot_unavailable', $requested->result['code']);
    }

    public function test_head_office_repeats_never_accept_an_arbitrary_line_or_client_price(): void
    {
        $scope = ['company_id' => '1', 'branch_id' => '0', 'user_id' => '10', '_lease_id' => 'prime'];
        $this->company->restaurant_mode = true;
        $repeat = ['business_date' => '2026-10-06', 'repeat_line_id' => 'original'];
        foreach ([['line_id' => 'new'], $repeat + ['unit_price_cents' => 1],
            $repeat + ['product_id' => '51'], $repeat + ['quantity' => 2]] as $i => $data) {
            $outcome = $this->projectCommand('office-add-'.$i, 'order.line.add', 2, $data, $scope);
            $this->assertSame('rejected', $outcome->status);
            $this->assertSame('repeat_conflict', $outcome->result['code']);
        }
        $this->company->restaurant_mode = false;
        $this->assertSame('repeat_conflict', $this->projectCommand('no-restaurant', 'order.line.add', 2, $repeat, $scope)->result['code']);
        $this->assertDatabaseCount('restaurant_order_items', 0);
    }

    public static function originalInstructions(): array
    {
        return [[null], ['No nuts']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('originalInstructions')]
    public function test_recalled_single_unit_is_added_once_with_its_own_delta_ticket(?string $instructions): void
    {
        $this->enableCloudKot();
        $scope = ['company_id' => '1', 'branch_id' => '3', 'user_id' => '10', '_lease_id' => 'prime'];
        $aggregate = 'repeat-original';
        $line = ['line_id' => 'original-line', 'item_type' => 'product', 'product_id' => '50', 'name' => 'Burger',
            'quantity' => 1, 'unit_price_cents' => 500, 'tax_snapshot' => ['rate_basis_points' => 0, 'exempt' => true],
            'recipe_snapshot' => [], 'has_recipe' => false, 'deal_snapshot' => [], 'direct_consumption_snapshot' => []];
        if ($instructions !== null) $line['special_notes'] = $instructions;
        $snapshot = ['order_id' => $aggregate, 'order_type' => 'takeaway', 'business_date' => '2026-10-06',
            'lines' => [$line], 'totals' => ['gross_subtotal_cents' => 500, 'subtotal_cents' => 500,
                'total_cents' => 500, 'tax_cents' => 0, 'discount_cents' => 0, 'item_discount_cents' => 0]];
        foreach (['counter_offer','held_offer_policy','promotion_snapshot','promotion_quote','replacement_line'] as $i=>$field) {
            $invalid = $snapshot;
            $invalid['lines'][0][$field] = ['cash_proof'=>'cash-only','valid_before_ms'=>now()->addMinute()->getTimestampMs()];
            $denied = $this->projectCommand('no-held-grant-'.$i,'order.hold',1,['order_snapshot'=>$invalid],$scope,$aggregate);
            $this->assertSame('held_terms_unavailable',$denied->result['code']);
            $this->assertDatabaseCount('restaurant_orders',0);
            $this->assertDatabaseCount('pos_print_jobs',0);
        }
        $hold = $this->projectCommand('initial', 'order.hold', 1, [
            'order_snapshot' => $snapshot, 'handoff_policy' => 'confirm_before_retry',
            'kot_document' => ['kind' => 'kot', 'order_id' => $aggregate, 'order_type' => 'takeaway',
                'lines' => [['line_id' => 'original-line', 'name' => 'Burger', 'quantity' => 1, 'special_notes' => $instructions]]],
        ], $scope, $aggregate);
        $this->assertSame('projected', $hold->status, json_encode($hold->result));
        $orderId = $hold->result['order_id'];
        $items = fn () => DB::table('restaurant_order_items')->where('order_id', $orderId)->orderBy('id')->get();
        $original = $items()->first()->id;
        $data = ['business_date' => '2026-10-06', 'repeat_line_id' => 'original-line'];
        $this->assertSame('rejected', $this->projectCommand('missing-ack', 'order.line.add', 2, $data, $scope, $aggregate)->status);
        $this->assertDatabaseCount('pos_print_jobs', 1);
        $this->assertSame('projected', $this->projectPrintAck('original-print', 'print.complete', 1, $aggregate)->status);
        foreach (['replacement_product_id'=>51,'unit_price_cents'=>1,'tax_snapshot'=>[],
            'substitution'=>['replacement'=>51],'counter_offer'=>['cash_proof'=>'cash-only'],
            'held_offer_policy'=>['signed'=>true]] as $key=>$value) {
            $denied=$this->projectCommand('not-a-repeat-'.$key,'order.line.add',2,$data+[$key=>$value],$scope,$aggregate);
            $this->assertSame('repeat_conflict',$denied->result['code']);
            $this->assertCount(1,$items());
            $this->assertDatabaseCount('pos_print_jobs',1);
        }
        $source = DB::table('restaurant_order_items')->where('id', $original);
        foreach (['item_id'=>51, 'unit_price'=>6, 'special_notes'=>'Edited after Hold'] as $field=>$changed) {
            $saved = $items()->first()->$field;
            $source->update([$field=>$changed]);
            $this->assertSame('rejected', $this->projectCommand('drift-'.$field, 'order.line.add', 2, $data, $scope, $aggregate)->status);
            $this->assertCount(1, $items());
            $this->assertDatabaseCount('pos_print_jobs', 1);
            $source->update([$field=>$saved]);
        }
        foreach ([null, '2', true, -1, 0, 1.5, 3] as $key => $quantity) {
            $invalid = $this->projectCommand('invalid-count-'.$key, 'order.line.add', 2,
                $data + ['repeat_quantity'=>$quantity], $scope, $aggregate);
            $this->assertSame('rejected', $invalid->status);
            $this->assertCount(1, $items());
            $this->assertDatabaseCount('pos_print_jobs', 1);
        }
        foreach (["Bad\nline", '<tag>', '', str_repeat('a', 81), true] as $index => $note) {
            $this->assertSame('rejected', $this->projectCommand('invalid-note-'.$index, 'order.line.add', 2,
                $data + ['addition_note' => $note], $scope, $aggregate)->status);
            $this->assertCount(1, $items());
            $this->assertDatabaseCount('pos_print_jobs', 1);
        }
        if ($instructions !== null) {
            $this->assertSame('rejected', $this->projectCommand('replace-note', 'order.line.add', 2,
                $data + ['addition_note' => 'No salt'], $scope, $aggregate)->status);
            $this->assertDatabaseCount('pos_print_jobs', 1);
        }
        $data['addition_note'] = $instructions === null ? 'No salt' : $instructions.', No salt';
        $added = $this->projectCommand('additional', 'order.line.add', 2, $data, $scope, $aggregate);
        $this->assertSame('projected', $added->status, json_encode($added->result));
        $this->assertSame('rejected', $this->projectCommand('stale', 'order.line.add', 2, $data, $scope, $aggregate)->status);
        $this->assertSame([$original, $added->result['order_item_id']], $items()->pluck('id')->all());
        $this->assertNotNull($items()->first()->kot_printed_at);
        $this->assertNull($items()->last()->kot_printed_at);
        $this->assertSame($data['addition_note'], $items()->last()->special_notes);
        $this->assertSame($instructions, $items()->first()->special_notes);
        $ticket = 'extra-'.substr(hash('sha256', $aggregate.'|2'), 0, 32);
        $mapping = fn ($type,$key)=>\App\Models\AgentCoreAggregateMapping::where('local_type',$type)
            ->where('local_aggregate_id',$key)->sole()->metadata;
        $frozen = $mapping('restaurant_order',$aggregate)['amended_snapshot'];
        $sale = ['items'=>$frozen['lines'],'order_id'=>$aggregate,'payment_method'=>'cash',
            'business_date'=>$frozen['business_date'],'totals'=>$frozen['totals']];
        $pending = $this->projectCommand('partial-print','order.settle',3,['sale_snapshot'=>$sale,
            'business_date'=>$sale['business_date']],$scope,$aggregate);
        $this->assertSame('sale_snapshot_conflict',$pending->result['code']);
        $this->assertDatabaseCount('pos_transactions',0);
        $this->assertNull($mapping('restaurant_addition',$ticket)['print_ack_event']);
        $ack = $this->projectPrintAck('additional-print', 'print.complete', 1, $ticket);
        $this->assertSame('additional-print',$mapping('restaurant_addition',$ticket)['print_ack_event']);
        $this->assertSame('projected',$this->projectPrintAck('additional-confirmed-again','print.complete',2,$ticket)->status);
        $this->assertSame('additional-print',$mapping('restaurant_addition',$ticket)['print_ack_event']);
        $this->assertSame($snapshot,$mapping('restaurant_order',$aggregate)['order_snapshot']);
        $this->assertSame('projected', $ack->status, json_encode($ack->result));
        $this->assertNotNull($items()->last()->kot_printed_at);
        $this->assertEquals(10, DB::table('restaurant_orders')->where('id', $orderId)->value('total_amount'));
        $this->assertDatabaseCount('pos_print_jobs', 2);
    }

    public function test_signed_recalled_delta_cannot_skip_a_blocked_prior_edit_or_replay_a_printed_line(): void
    {
        $scope = ['company_id' => '1', 'branch_id' => '3', 'user_id' => '10', '_lease_id' => 12];
        $order = 'recalled-branch-3';
        $opened = $this->projectCommand('first', 'order.open', 1, [
            'business_date' => '2026-10-06',
            'lines' => [['line_id' => 501, 'item_type' => 'product', 'item_id' => 50, 'quantity' => 2]],
        ], $scope, $order);
        $id = $opened->result['order_id'];
        $original = DB::table('restaurant_order_items')->where('order_id', $id)->first();
        DB::table('restaurant_order_items')->where('id', $original->id)->update(['kot_printed_at' => now()]);
        $line = ['line_id' => 'extra', 'product_id' => 50, 'name' => 'Burger', 'quantity' => 1,
            'unit_price_cents' => 500, 'tax_snapshot' => [], 'recipe_snapshot' => []];
        $this->assertSame('projected', $this->projectCommand('second', 'order.line.add', 2, $line, $scope, $order)->status);
        $this->assertSame(1, DB::table('restaurant_order_items')->where('order_id', $id)->whereNull('kot_printed_at')->count());
        $this->assertSame('already_exists', $this->projectCommand('repeat', 'order.line.add', 3, $line, $scope, $order)->result['code']);
        AgentCoreEvent::where('event_id', 'repeat')->update(['projection_status' => 'reconciliation-required']);
        $late = $this->projectCommand('late', 'order.line.add', 4, ['line_id' => 'another'] + $line, $scope, $order);
        $this->assertSame('retryable', $late->status);
        $this->assertSame('aggregate-revision:counter:'.$order.':3', $late->dependency);
        $this->assertSame(2, DB::table('restaurant_order_items')->where('order_id', $id)->count());
        $this->assertSame(1, DB::table('restaurant_order_items')->where('order_id', $id)->whereNotNull('kot_printed_at')->count());
    }

    public function test_node_shaped_string_aggregate_maps_across_delta_revisions(): void
    {
        $aggregate = 'order-local-01HZX9QK';
        $opened = $this->projectThroughRegistry('node-open', 'order.open', 1, [
            'business_date' => '2026-10-06', 'table_id' => null,
        ], $aggregate);
        $this->assertSame('projected', $opened->status);
        $serverOrderId = $opened->result['order_id'];
        $this->assertIsInt($serverOrderId);

        $added = $this->projectThroughRegistry('node-add', 'order.line.add', 2, [
            'line_id' => 'line-local-burger', 'product_id' => 50, 'name' => 'Burger',
            'quantity' => 2, 'unit_price_cents' => 500, 'tax_snapshot' => [], 'recipe_snapshot' => [],
        ], $aggregate);
        $this->assertSame('projected', $added->status);
        $this->assertDatabaseHas('restaurant_order_items', ['order_id' => $serverOrderId, 'quantity' => 2, 'subtotal' => 10]);

        $consumed = $this->projectThroughRegistry('node-consume', 'order.line.consume', 3, [
            'line_id' => 'line-local-burger',
        ], $aggregate);
        $this->assertSame('projected', $consumed->status);
        $this->assertTrue($consumed->result['consumed']);
        $this->assertDatabaseHas('agent_core_aggregate_mappings', [
            'company_id' => 1, 'branch_id' => 3, 'local_type' => 'restaurant_order',
            'local_aggregate_id' => $aggregate, 'cloud_id' => $serverOrderId,
        ]);
        $this->assertSame(2, DB::table('agent_core_aggregate_mappings')->count());

        $claimed = $this->projectCommand('node-claim', 'order.claim', 4, [], null, $aggregate);
        $this->assertSame('projected', $claimed->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $serverOrderId, 'assigned_cashier_id' => 10]);

        $waiting = $this->projectCommand('node-settle', 'order.settle', 5, [
            'total_cents' => 1000, 'tax_cents' => 0, 'discount_cents' => 0, 'payment' => ['method' => 'cash'],
        ], null, $aggregate);
        $this->assertSame('rejected', $waiting->status);
        $this->assertSame('sale_snapshot_required', $waiting->result['code']);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $serverOrderId, 'status' => 'held', 'pos_transaction_id' => null]);
    }

    public function test_out_of_order_string_aggregate_waits_instead_of_becoming_terminal(): void
    {
        $waiting = $this->projectCommand('early-line', 'order.line.add', 2, [
            'line_id' => 'early', 'product_id' => 50, 'quantity' => 1, 'unit_price_cents' => 500,
        ], null, 'order-not-uploaded-yet');
        $this->assertSame('retryable', $waiting->status);
        $this->assertSame('aggregate-revision:counter:order-not-uploaded-yet:1', $waiting->dependency);
    }

    public function test_node_table_claim_and_release_resolve_local_order_mapping(): void
    {
        $orderAggregate = 'order-for-table-local';
        $opened = $this->projectCommand('table-order-open', 'order.open', 1, [
            'business_date' => '2026-10-06',
        ], null, $orderAggregate);
        $claimed = $this->projectCommand('node-table-claim', 'table.claim', 1, [
            'order_id' => $orderAggregate,
        ], null, '70');
        $this->assertSame('projected', $claimed->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $opened->result['order_id'], 'table_id' => 70]);

        $released = $this->projectCommand('node-table-release', 'table.release', 2, [], null, '70');
        $this->assertSame('projected', $released->status);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $opened->result['order_id'], 'table_id' => null]);
    }

    public function test_canonical_settlement_projects_authoritative_sale_and_binds_transaction_atomically(): void
    {
        $aggregate = 'order-cloud-settlement';
        $opened = $this->projectCommand('cloud-open', 'order.open', 1, ['business_date' => '2026-10-06'], null, $aggregate);
        $this->projectCommand('cloud-line', 'order.line.add', 2, [
            'line_id' => 'cloud-line-1', 'product_id' => 50, 'name' => 'Burger',
            'quantity' => 1, 'unit_price_cents' => 500,
        ], null, $aggregate);

        $sales = Mockery::mock(AgentCoreSaleProjector::class);
        $sales->shouldReceive('project')->once()->withArgs(function ($company, $device, $wire): bool {
            $this->assertSame('counter', $device);
            $this->assertSame('pra.manual-immediate.v1', $wire['payload']['schema']);
            $this->assertSame('settlement-offline-0001', $wire['payload']['sale']['offline_uuid']);
            DB::table('pos_transactions')->insert([
                'id' => 901, 'company_id' => 1, 'branch_id' => 3, 'business_date' => '2026-10-06',
                'invoice_number' => 'INV-901', 'payment_method' => 'cash', 'subtotal' => 5,
                'tax_amount' => 0, 'total_amount' => 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return true;
        })->andReturn([
            'status' => 'projected', 'transaction_id' => 901, 'invoice_number' => 'INV-901',
            'pra_status' => null, 'replayed' => false,
        ]);
        $this->app->instance(AgentCoreSaleProjector::class, $sales);
        $this->projector = app(AgentCoreRestaurantProjector::class);

        $settled = $this->projectThroughRegistry('cloud-settle', 'order.settle', 3, [
            'sale_snapshot' => $this->saleSnapshot('settlement-offline-0001'),
        ], $aggregate);
        $this->assertSame('projected', $settled->status);
        $this->assertSame(901, $settled->result['transaction_id']);
        $this->assertDatabaseHas('restaurant_orders', [
            'id' => $opened->result['order_id'], 'status' => 'completed', 'pos_transaction_id' => 901,
        ]);
        $this->assertDatabaseHas('agent_core_aggregate_mappings', [
            'local_type' => 'restaurant_sale', 'local_aggregate_id' => $aggregate,
            'cloud_type' => 'pos_transaction', 'cloud_id' => 901,
        ]);

        // A lost HTTP response causes the identical inbox event to be retried.
        // ProjectionService must replay the committed result without another sale.
        $replayed = app(AgentCoreProjectionService::class)->project($this->company, 'counter', [
            'event_id' => 'cloud-settle', 'event_type' => 'order.settled',
            'occurred_at' => '2026-10-06T12:00:00Z', 'idempotency_key' => 'idem-cloud-settle',
            'payload' => [
                'schema' => 'local-core.order.v1', 'command_type' => 'order.settle',
                'aggregate_id' => $aggregate, 'aggregate_revision' => 3,
                'data' => ['sale_snapshot' => $this->saleSnapshot('settlement-offline-0001')],
            ],
            'scope' => ['company_id' => '1', 'branch_id' => '3', 'device_id' => 'counter', 'user_id' => '10'],
        ]);
        $this->assertSame('projected', $replayed->status);
        $this->assertSame(901, $replayed->result['transaction_id']);
        $this->assertSame(1, DB::table('pos_transactions')->where('id', 901)->count());
    }

    public function test_sale_rejection_rolls_back_transaction_mapping_and_order_settlement(): void
    {
        $aggregate = 'order-payment-rejected';
        $opened = $this->projectCommand('reject-open', 'order.open', 1, ['business_date' => '2026-10-06'], null, $aggregate);
        $this->projectCommand('reject-line', 'order.line.add', 2, [
            'line_id' => 'reject-line-1', 'product_id' => 50, 'name' => 'Burger',
            'quantity' => 1, 'unit_price_cents' => 500,
        ], null, $aggregate);

        $sales = Mockery::mock(AgentCoreSaleProjector::class);
        $sales->shouldReceive('project')->once()->andReturnUsing(function (): never {
            DB::table('pos_transactions')->insert([
                'id' => 902, 'company_id' => 1, 'branch_id' => 3, 'business_date' => '2026-10-06',
                'invoice_number' => 'INV-902', 'payment_method' => 'card', 'subtotal' => 5,
                'tax_amount' => 0, 'total_amount' => 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
            throw ValidationException::withMessages(['payload.sale' => ['Payment was rejected.']]);
        });
        $this->app->instance(AgentCoreSaleProjector::class, $sales);
        $this->projector = app(AgentCoreRestaurantProjector::class);

        $rejected = $this->projectThroughRegistry('reject-settle', 'order.settle', 3, [
            'sale_snapshot' => $this->saleSnapshot('settlement-offline-0002', 'card'),
        ], $aggregate);
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame('sale_rejected', $rejected->result['code']);
        $this->assertDatabaseMissing('pos_transactions', ['id' => 902]);
        $this->assertDatabaseHas('restaurant_orders', [
            'id' => $opened->result['order_id'], 'status' => 'held', 'pos_transaction_id' => null,
        ]);
        $this->assertDatabaseMissing('agent_core_aggregate_mappings', [
            'local_type' => 'restaurant_sale', 'local_aggregate_id' => $aggregate,
        ]);
    }

    public function test_inclusive_cash_replay_keeps_menu_total_and_reconciles_net_header_once(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->boolean('pos_tax_inclusive')->default(false));
        Schema::table('pos_transactions', fn (Blueprint $t) => $t->boolean('tax_inclusive')->default(false));
        DB::table('companies')->where('id', 1)->update(['pos_tax_inclusive' => true]);
        $this->company = Company::findOrFail(1);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/local-core-held-settlement.json')), true, 512, JSON_THROW_ON_ERROR);
        $aggregate = $fixture['aggregate_id'];
        $sale = $this->normalizedFixtureSale($fixture);
        $sale['payment_method'] = $sale['payment']['method'] = 'cash';
        $sale['items'] = [$sale['items'][0]];
        $sale['items'][0]['tax_snapshot']['inclusive'] = true;
        $sale['items'][0]['direct_consumption_snapshot'] ??= [];
        $sale['items'][0]['deal_snapshot'] ??= [];
        $sale['totals'] = [
            'subtotal_cents' => 1000, 'tax_cents' => 138, 'discount_cents' => 0, 'total_cents' => 1000,
            'subtotal' => 10, 'tax_amount' => 1.38, 'discount_amount' => 0, 'total_amount' => 10, 'tax_inclusive' => true,
        ];
        $snapshot = [
            'order_id' => $aggregate, 'business_date' => $sale['business_date'], 'order_type' => 'takeaway',
            'table_id' => null, 'lines' => $sale['items'], 'totals' => $sale['totals'],
        ];
        $bad = $snapshot;
        $bad['order_id'] = 'wrong-inclusive';
        $bad['totals']['tax_cents']++;
        $wrong = $this->projectThroughRegistry('wrong-rate', 'order.hold', 1, ['order_snapshot' => $bad], 'wrong-inclusive');
        $this->assertSame('rejected', $wrong->status);
        $this->assertSame(0, DB::table('restaurant_orders')->count());
        $opened = $this->projectThroughRegistry('inclusive-held', 'order.hold', 1, ['order_snapshot' => $snapshot], $aggregate);
        $this->assertSame('projected', $opened->status);
        $this->assertDatabaseHas('restaurant_orders', ['status' => 'held', 'total_amount' => 10, 'tax_amount' => 1.38]);
        $sales = Mockery::mock(AgentCoreSaleProjector::class);
        $sales->shouldReceive('project')->once()->andReturnUsing(function () use ($sale) {
            DB::table('pos_transactions')->insert([
                'id' => 904, 'company_id' => 1, 'branch_id' => 3, 'business_date' => $sale['business_date'],
                'invoice_number' => 'INV-904', 'payment_method' => 'cash', 'subtotal' => 8.62,
                'tax_inclusive' => true, 'tax_amount' => 1.38, 'total_amount' => 10,
            ]);
            return ['status' => 'projected', 'transaction_id' => 904];
        });
        $this->app->instance(AgentCoreSaleProjector::class, $sales);
        $this->projector = app(AgentCoreRestaurantProjector::class);
        $settled = $this->projectThroughRegistry('inclusive-paid', 'order.settle', 2, ['sale_snapshot' => $sale], $aggregate);
        $this->assertSame('projected', $settled->status);
        $this->assertDatabaseHas('restaurant_orders', ['status' => 'completed', 'total_amount' => 10, 'pos_transaction_id' => 904]);
    }

    public function test_shared_universal_fixture_projects_one_sale_and_completes_one_order(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/local-core-held-settlement.json')), true, 512, JSON_THROW_ON_ERROR);
        $aggregate = $fixture['aggregate_id'];
        $sale = $this->normalizedFixtureSale($fixture);
        $heldLines = array_map(function (array $line): array {
            $line['direct_consumption_snapshot'] ??= [];
            $line['deal_snapshot'] ??= [];
            return $line;
        }, $sale['items']);
        $opened = $this->projectThroughRegistry('fixture-held', 'order.hold', 1, [
            'order_snapshot' => [
                'order_id' => $aggregate, 'business_date' => $sale['business_date'],
                'order_type' => 'dine_in', 'table_id' => 70, 'lines' => $heldLines,
                'totals' => [
                    'subtotal_cents' => $sale['totals']['subtotal_cents'],
                    'discount_cents' => $sale['totals']['discount_cents'],
                    'tax_cents' => $sale['totals']['tax_cents'],
                    'total_cents' => $sale['totals']['total_cents'],
                ],
            ],
        ], $aggregate);

        $sales = Mockery::mock(AgentCoreSaleProjector::class);
        $sales->shouldReceive('project')->once()->withArgs(function ($company, $device, $wire) use ($sale): bool {
            $this->assertSame($sale, $wire['payload']['sale']);
            DB::table('pos_transactions')->insert([
                'id' => 903, 'company_id' => 1, 'branch_id' => 3, 'business_date' => $sale['business_date'],
                'invoice_number' => 'INV-903', 'payment_method' => 'card', 'subtotal' => 25,
                'tax_amount' => 3.84, 'total_amount' => 27.84, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return true;
        })->andReturn([
            'status' => 'projected', 'transaction_id' => 903, 'invoice_number' => 'INV-903',
            'pra_status' => null, 'replayed' => false,
        ]);
        $this->app->instance(AgentCoreSaleProjector::class, $sales);
        $this->projector = app(AgentCoreRestaurantProjector::class);

        $settled = $this->projectThroughRegistry('fixture-settle', 'order.settle', 2, [
            'sale_snapshot' => $sale,
        ], $aggregate);
        $this->assertSame('projected', $settled->status);
        $this->assertSame(1, DB::table('pos_transactions')->count());
        $this->assertSame(1, DB::table('restaurant_orders')->where('status', 'completed')->count());
        $this->assertDatabaseHas('restaurant_orders', [
            'id' => $opened->result['order_id'], 'status' => 'completed', 'pos_transaction_id' => 903,
        ]);
    }

    /**
     * Offline KOT (Sep 2026): a hold that carried a kot_document was already
     * printed by the shop PC. The cloud must stamp the kitchen lines as
     * printed so no second slip comes out when the net returns — while a
     * plain hold (no document) stays unprinted exactly as before.
     */
    /** Offline-hold fixture shared by the local KOT handoff tests. */
    private function offlineKotHold(string $aggregate, ?string $eventId = null, bool $guard = false): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/local-core-held-settlement.json')), true, 512, JSON_THROW_ON_ERROR);
        $sale = $this->normalizedFixtureSale($fixture);
        $heldLines = array_map(function (array $line): array {
            $line['direct_consumption_snapshot'] ??= [];
            $line['deal_snapshot'] ??= [];
            return $line;
        }, $sale['items']);
        $snapshot = [
            'order_id' => $aggregate, 'business_date' => $sale['business_date'],
            'order_type' => 'takeaway', 'table_id' => null, 'lines' => $heldLines,
            'totals' => [
                'subtotal_cents' => $sale['totals']['subtotal_cents'],
                'discount_cents' => $sale['totals']['discount_cents'],
                'tax_cents' => $sale['totals']['tax_cents'],
                'total_cents' => $sale['totals']['total_cents'],
            ],
        ];
        $kot = ['kind' => 'kot', 'order_id' => $aggregate, 'order_type' => 'takeaway',
            'lines' => array_map(fn (array $l) => ['line_id' => $l['line_id'], 'name' => $l['name'], 'quantity' => $l['quantity']], $heldLines)];
        $outcome = $this->projectThroughRegistry($eventId ?? ('hold-' . $aggregate), 'order.hold', 1, [
            'order_snapshot' => $snapshot, 'kot_document' => $kot,
            ...($guard ? ['handoff_policy' => 'confirm_before_retry'] : []),
        ], $aggregate);
        return ['outcome' => $outcome, 'snapshot' => $snapshot, 'kot' => $kot, 'lines' => $heldLines];
    }

    private function enableCloudKot(): void
    {
        DB::table('companies')->where('id', 1)->update([
            'pos_printer_settings' => json_encode(['silent_print_enabled' => true, 'kot_printer' => 'Kitchen-80']),
            'agent_enabled' => true, 'agent_last_seen' => now(),
        ]);
        $this->company = Company::findOrFail(1);
    }

    private function cloudKotJobs(int $orderId)
    {
        return DB::table('pos_print_jobs')->where('restaurant_order_id', $orderId)
            ->where('type', 'kot')->whereIn('status', ['pending', 'printing', 'done'])
            ->whereNull('claim_token')->orderBy('id')->get();
    }

    public function test_delayed_ack_after_handoff_cleanup_never_stamps_recalled_addition_or_prints_original_twice(): void
    {
        $this->enableCloudKot();
        $aggregate = 'recall-original';
        $hold = $this->offlineKotHold($aggregate);
        $orderId = $hold['outcome']->result['order_id'];
        $original = DB::table('restaurant_order_items')->where('order_id', $orderId)->orderBy('id')->pluck('id')->all();
        $added = $this->projectThroughRegistry('recalled-line', 'order.line.add', 2, [
            'line_id' => 'delta-burger', 'product_id' => 50, 'name' => 'Burger',
            'quantity' => 2, 'unit_price_cents' => 500, 'tax_snapshot' => [], 'recipe_snapshot' => [],
        ], $aggregate);
        $this->assertSame('projected', $added->status);
        $delta = $added->result['order_item_id'];
        $this->assertNotContains($delta, $original);
        // The cloud spool can be cleaned up before the shop PC reconnects.
        DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:'.$aggregate)->delete();
        $pending = KotPrintService::enqueueForOrder($this->company, \App\Models\RestaurantOrder::findOrFail($orderId), 10, true);
        $this->assertCount(1, $pending['job_ids']);
        $this->assertEqualsCanonicalizing([...$original, $delta], json_decode(DB::table('pos_print_jobs')->find($pending['job_ids'][0])->printed_item_ids, true));
        $ack = $this->projectPrintAck('original-ticket', 'print.complete', 1, $aggregate);
        $this->assertSame('projected', $ack->status);
        $this->assertSame([$delta], json_decode(DB::table('pos_print_jobs')->find($pending['job_ids'][0])->printed_item_ids, true));
        $this->assertEqualsCanonicalizing($original, $ack->result['printed_line_ids']);
        $again = $this->projectPrintAck('original-ticket-again', 'print.complete', 2, $aggregate);
        $this->assertSame([], $again->result['printed_line_ids']);
        $this->assertDatabaseHas('restaurant_order_items', ['id' => $delta, 'kot_printed_at' => null]);
        $order = \App\Models\RestaurantOrder::findOrFail($orderId);
        $job = KotPrintService::enqueueForOrder($this->company, $order, 10, true);
        $this->assertCount(1, $job['job_ids']);
        $this->assertSame([$delta], json_decode(DB::table('pos_print_jobs')->find($job['job_ids'][0])->printed_item_ids, true));
        // Idempotent dispatch returns the existing queue identity.
        DB::table('pos_print_jobs')->where('id', $job['job_ids'][0])->update(['status' => 'printing']);
        $this->assertSame($job['job_ids'], KotPrintService::enqueueForOrder($this->company, $order, 10, true)['job_ids']);
        $this->assertSame(1, DB::table('pos_print_jobs')->where('restaurant_order_id', $orderId)->count());
    }

    public function test_uncertain_local_handoff_denies_both_ordinary_replacement_and_cancellation(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('pending-pair');
        $orderId = $hold['outcome']->result['order_id'];
        $before = DB::table('restaurant_order_items')->where('order_id',$orderId)->orderBy('id')->get();
        $this->assertNotEmpty($before);
        $this->assertNull($before->first()->kot_printed_at);
        $replace = $this->projectCommand('replace', 'order.amended', 2, [
            'lines'=>[['item_type'=>'product','item_id'=>50,'quantity'=>1]],
        ],null,'pending-pair');
        $this->assertSame('kot_lines_immutable', $replace->result['code'] ?? $replace->status);
        $cancel = $this->projectCommand('whole', 'order.cancelled', 3, [], null, 'pending-pair');
        $this->assertSame('kot_lines_immutable', $cancel->result['code'] ?? $cancel->status);
        $this->assertEquals($before,DB::table('restaurant_order_items')->where('order_id',$orderId)->orderBy('id')->get());
    }

    public function test_hold_with_kot_document_opens_a_local_handoff_and_stamps_nothing_until_the_shop_pc_acks(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('offline-kot-1');
        $this->assertSame('projected', $hold['outcome']->status);
        $orderId = $hold['outcome']->result['order_id'];
        $lineCount = count($hold['lines']);

        // Cloud does NOT pretend the kitchen has the slip: no stamps yet.
        $this->assertNull(DB::table('restaurant_orders')->where('id', $orderId)->value('kot_sent_at'));
        $this->assertSame($lineCount, DB::table('restaurant_order_items')->where('order_id', $orderId)->whereNull('kot_printed_at')->count());
        $handoff = DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-1')->first();
        $this->assertNotNull($handoff, 'a local handoff row records that the shop PC owns this slip');
        $this->assertSame(KotPrintService::LOCAL_STATUS, $handoff->status);
        $this->assertSame((int) $orderId, (int) $handoff->restaurant_order_id);
        $this->assertCount($lineCount, json_decode($handoff->printed_item_ids, true));

        // While the handoff is fresh, EVERY cloud KOT enqueue path (counter
        // auto/full KOT, safety net, requestKot) prints nothing for these lines.
        $order = \App\Models\RestaurantOrder::findOrFail($orderId);
        $full = KotPrintService::enqueueForOrder($this->company, $order, 10, false);
        $delta = KotPrintService::enqueueForOrder($this->company, $order, 10, true);
        $this->assertSame([], $full['job_ids']);
        $this->assertSame('local_handoff', $full['reason']);
        $this->assertSame([], $delta['job_ids']);
        $this->assertCount(0, $this->cloudKotJobs($orderId));

        // Lost-ACK redelivery of the same hold: one order, one handoff row.
        $replay = $this->projectThroughRegistry('hold-replay', 'order.hold', 1, [
            'order_snapshot' => $hold['snapshot'], 'kot_document' => $hold['kot'],
        ], 'offline-kot-1');
        $this->assertNotSame('projected', $replay->status);
        $this->assertSame(1, DB::table('restaurant_orders')->count());
        $this->assertSame(1, DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-1')->count());

        // Durable ack from the shop PC (print.complete on the local kot job
        // aggregate): NOW the lines are stamped, exactly once, handoff done.
        $ack = $this->projectPrintAck('ack-1', 'print.complete', 1, 'offline-kot-1', ['printed_at_ms' => 1_790_000_000_000]);
        $this->assertSame('projected', $ack->status, json_encode([$ack->message ?? null, $ack->dependency ?? null, $ack->result]));
        $this->assertSame(0, DB::table('restaurant_order_items')->where('order_id', $orderId)->whereNull('kot_printed_at')->count());
        $this->assertSame(1, (int) DB::table('restaurant_order_items')->where('order_id', $orderId)->max('kot_batch_no'));
        $this->assertNotNull(DB::table('restaurant_orders')->where('id', $orderId)->value('kot_sent_at'));
        $this->assertSame('done', DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-1')->value('status'));
        $this->assertCount($lineCount, $ack->result['printed_line_ids']);

        // Ack replay (lost response) stamps nothing new and creates no cloud job.
        $again = $this->projectPrintAck('ack-1-again', 'print.complete', 1, 'offline-kot-1', ['printed_at_ms' => 1_790_000_000_000]);
        $this->assertNotSame('projected', $again->status);
        $this->assertCount(0, $this->cloudKotJobs($orderId));
        // Cloud paths after the ack: nothing unprinted → still no cloud slip.
        $after = KotPrintService::enqueueForOrder($this->company, $order->fresh(), 10, true);
        $this->assertSame([], $after['job_ids']);

        // A hold WITHOUT a kot_document behaves exactly as before.
        $plain = $this->projectThroughRegistry('plain-hold', 'order.hold', 1, [
            'order_snapshot' => array_merge($hold['snapshot'], ['order_id' => 'plain-hold-1']),
        ], 'plain-hold-1');
        $this->assertSame('projected', $plain->status);
        $this->assertNull(DB::table('restaurant_orders')->where('id', $plain->result['order_id'])->value('kot_sent_at'));
        $this->assertSame(0, DB::table('pos_print_jobs')->where('restaurant_order_id', $plain->result['order_id'])->count());
    }

    public function test_shop_pc_hand_back_prints_the_slip_through_the_cloud_exactly_once(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('offline-kot-2');
        $this->assertSame('projected', $hold['outcome']->status, json_encode([$hold['outcome']->message ?? null, $hold['outcome']->result]));
        $orderId = $hold['outcome']->result['order_id'];

        $back = $this->projectPrintAck('fail-2', 'print.fail', 1, 'offline-kot-2', ['terminal' => true, 'error' => 'local_kot_handoff_timeout']);
        $this->assertSame('projected', $back->status, $back->message ?? '');
        $this->assertSame('failed', DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-2')->value('status'));
        $jobs = $this->cloudKotJobs($orderId);
        $this->assertCount(1, $jobs, 'the cloud enqueues exactly one KOT for the handed-back slip');
        $this->assertSame('Kitchen-80', $jobs[0]->target_printer);
        $this->assertSame('delta=1', $jobs[0]->render_query);
        $this->assertCount(count($hold['lines']), json_decode($jobs[0]->printed_item_ids, true));
        $this->assertSame(count($hold['lines']), DB::table('restaurant_order_items')->where('order_id', $orderId)->whereNull('kot_printed_at')->count(),
            'lines are stamped by the agent at print-result time, never by the hand-back itself');

        // Counter safety net firing right after: dedupes into the same job.
        $order = \App\Models\RestaurantOrder::findOrFail($orderId);
        $again = KotPrintService::enqueueForOrder($this->company, $order, 10, true);
        $this->assertSame([$jobs[0]->id], $again['job_ids']);
        $this->assertCount(1, $this->cloudKotJobs($orderId));

        // A hand-back replay after the cloud already printed changes nothing.
        DB::table('pos_print_jobs')->where('id', $jobs[0]->id)->update(['status' => 'done']);
        DB::table('restaurant_order_items')->where('order_id', $orderId)->update(['kot_printed_at' => now(), 'kot_batch_no' => 1]);
        $replay = $this->projectPrintAck('fail-2-again', 'print.fail', 1, 'offline-kot-2', ['terminal' => true, 'error' => 'local_kot_handoff_timeout']);
        $this->assertNotSame('projected', $replay->status);
        $this->assertCount(1, $this->cloudKotJobs($orderId));
    }

    public function test_guarded_handoff_can_still_return_an_undispatched_job_once(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('guarded-return', null, true);
        $order = \App\Models\RestaurantOrder::findOrFail($hold['outcome']->result['order_id']);
        $this->assertNotEmpty(KotPrintService::uncertainLocalLineIds($this->company, $order));
        $reply = $this->projectPrintAck('guarded-none', 'print.fail', 1, 'guarded-return',
            ['terminal' => true, 'error' => 'local_kot_printer_unavailable']);
        $this->assertSame('projected', $reply->status);
        $this->assertSame([], KotPrintService::uncertainLocalLineIds($this->company, $order));
        $this->assertCount(1, $this->cloudKotJobs($order->id));
    }

    public function test_guarded_handoff_survives_timeout_and_late_ack_without_another_dispatch(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('guarded', null, true);
        $order = \App\Models\RestaurantOrder::findOrFail($hold['outcome']->result['order_id']);
        $this->assertNotEmpty(KotPrintService::uncertainLocalLineIds($this->company, $order));
        DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:guarded')
            ->update(['created_at' => now()->subSeconds(KotPrintService::LOCAL_HANDOFF_TIMEOUT_SECONDS + 5)]);
        $this->assertSame(1, KotPrintService::expireLocalHandoffs($this->company)['action_required']);
        $this->assertSame(0, KotPrintService::expireLocalHandoffs($this->company)['queued']);
        $this->assertNotEmpty(KotPrintService::uncertainLocalLineIds($this->company, $order));
        foreach ([true, false] as $delta) {
            $this->assertSame([], KotPrintService::enqueueForOrder($this->company, $order, 10, $delta)['job_ids']);
        }
        DB::transaction(fn () => KotPrintService::acknowledgeLocalHandoff($this->company, $order, 'guarded'));
        $this->assertSame([], KotPrintService::uncertainLocalLineIds($this->company, $order));
        $this->assertSame(0, $order->items()->whereNull('kot_printed_at')->count());
        $this->assertCount(0, $this->cloudKotJobs($order->id));
    }

    public function test_unacknowledged_handoff_expires_into_one_cloud_kot_and_a_late_ack_cannot_double_it(): void
    {
        $this->enableCloudKot();
        $hold = $this->offlineKotHold('offline-kot-3');
        $orderId = $hold['outcome']->result['order_id'];
        $order = \App\Models\RestaurantOrder::findOrFail($orderId);

        // Fresh handoff: expiry sweep leaves it alone, cloud stays silent.
        $fresh = KotPrintService::expireLocalHandoffs($this->company);
        $this->assertSame(0, $fresh['expired']);
        $this->assertSame(0, $fresh['queued']);
        $this->assertCount(0, $this->cloudKotJobs($orderId));

        // Agent died before printing (no ack ever): after the timeout the cloud
        // takes the slip back — exactly one normal cloud KOT.
        DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-3')
            ->update(['created_at' => now()->subSeconds(KotPrintService::LOCAL_HANDOFF_TIMEOUT_SECONDS + 5)]);
        $swept = KotPrintService::expireLocalHandoffs($this->company);
        $this->assertSame(1, $swept['expired']);
        $this->assertSame(1, $swept['queued']);
        $this->assertSame(KotPrintService::LOCAL_EXPIRED_STATUS, DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-3')->value('status'));
        $jobs = $this->cloudKotJobs($orderId);
        $this->assertCount(1, $jobs);
        // Second sweep: nothing left to expire, nothing new queued.
        $again = KotPrintService::expireLocalHandoffs($this->company);
        $this->assertSame(0, $again['expired']);
        $this->assertSame(0, $again['queued']);
        $this->assertCount(1, $this->cloudKotJobs($orderId));

        // Late ack from a resurrected agent: stamps the still-NULL lines, closes
        // the handoff AND voids the still-pending recovery job (the agent never
        // even claims it); it never creates another job. The render-level fence
        // for an already-claimed job lives in PosLocalKotHandoffRenderTest.
        $recoveryJobId = (int) $jobs->first()->id;
        $late = $this->projectPrintAck('late-ack-3', 'print.complete', 1, 'offline-kot-3', ['printed_at_ms' => 1_790_000_000_000]);
        $this->assertSame('projected', $late->status, $late->message ?? '');
        $this->assertSame([$recoveryJobId], $late->result['voided_job_ids'] ?? null, 'the pending recovery job is voided by the late ack');
        $this->assertSame(0, DB::table('restaurant_order_items')->where('order_id', $orderId)->whereNull('kot_printed_at')->count());
        $this->assertSame('done', DB::table('pos_print_jobs')->where('claim_token', 'ac:kot:offline-kot-3')->value('status'));
        $this->assertSame('done', DB::table('pos_print_jobs')->where('id', $recoveryJobId)->value('status'), 'voided = done without ever rendering');
        $this->assertCount(1, $this->cloudKotJobs($orderId), 'no new cloud KOT job is created by the late ack');
        $this->assertSame(0, $this->cloudKotJobs($orderId)->where('status', 'pending')->count(), 'no pending cloud KOT survives the late ack');
        $this->assertSame([], KotPrintService::enqueueForOrder($this->company, $order->fresh(), 10, true)['job_ids']);
        // A second ack (restarted agent re-drained): nothing more to stamp or void.
        $again = $this->projectPrintAck('late-ack-3b', 'print.complete', 2, 'offline-kot-3', ['printed_at_ms' => 1_790_000_000_000]);
        $this->assertSame('projected', $again->status);
        $this->assertSame([], $again->result['voided_job_ids']);
        $this->assertSame([], $again->result['printed_line_ids']);
    }

    /** print.complete / print.fail on the local kot job aggregate, as the agent's drain emits them. */
    private function projectPrintAck(string $id, string $command, int $revision, string $orderAggregate, array $extra = [])
    {
        $scope = ['company_id' => '1', 'branch_id' => '3', 'device_id' => 'counter', 'user_id' => '10'];
        $aggregate = 'kot:' . $orderAggregate;
        $data = array_merge(['kind' => 'kot', 'order_id' => $orderAggregate, 'claim_token' => 'local-claim'], $extra);
        $wire = [
            'event_id' => $id,
            'event_type' => $command === 'print.complete' ? 'print.completed' : 'print.requested',
            'occurred_at' => '2026-10-06T12:05:00Z',
            'idempotency_key' => "idem-{$id}",
            'payload' => [
                'schema' => 'local-core.print.v1', 'command_type' => $command,
                'aggregate_id' => $aggregate, 'aggregate_revision' => $revision, 'data' => $data,
            ],
            'scope' => $scope,
        ];
        $event = new AgentCoreEvent();
        $event->forceFill([
            'company_id' => 1, 'device_uid' => 'counter', 'event_id' => $id,
            'idempotency_key' => "idem-{$id}", 'event_type' => $wire['event_type'],
            'occurred_at' => $wire['occurred_at'], 'content_hash' => hash('sha256', $id),
            'event_scope' => $scope, 'payload' => $wire['payload'], 'projection_status' => 'received',
        ])->save();
        $outcome = app(AgentCoreProjectorRegistry::class)->project($this->company, 'counter', $event, $wire);
        if ($outcome->status === 'projected') {
            $event->update(['projection_status' => 'projected', 'projection_result' => $outcome->result]);
        }
        return $outcome;
    }

    public function test_table_shift_target_and_source_races_leave_both_tables_and_order_unchanged(): void
    {
        $aggregate = 'race-order';
        $opened = $this->projectCommand('race-open', 'order.open', 1, [
            'business_date' => '2026-10-06', 'table_id' => 70,
        ], null, $aggregate);
        $sourceSince = DB::table('restaurant_tables')->where('id', 70)->value('occupied_since');
        DB::table('restaurant_orders')->insert([
            'id' => 200, 'company_id' => 1, 'order_number' => 'RACE-200', 'table_id' => 71,
            'order_type' => 'dine_in', 'status' => 'held', 'source' => 'test',
            'subtotal' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'priority' => false, 'created_by' => 10, 'kot_print_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restaurant_tables')->where('id', 71)->update(['status' => 'occupied', 'occupied_since' => now()]);

        $targetRace = $this->projectCommand('race-target', 'table.shift', 1, [
            'order_id' => $aggregate, 'target_table_id' => 71,
        ], null, '70');
        $this->assertSame('table_conflict', $targetRace->result['code']);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $opened->result['order_id'], 'table_id' => 70]);
        $this->assertSame('occupied', DB::table('restaurant_tables')->where('id', 70)->value('status'));
        $this->assertSame($sourceSince, DB::table('restaurant_tables')->where('id', 70)->value('occupied_since'));
        $this->assertSame('occupied', DB::table('restaurant_tables')->where('id', 71)->value('status'));

        DB::table('restaurant_orders')->where('id', 200)->delete();
        DB::table('restaurant_orders')->where('id', $opened->result['order_id'])->update(['table_id' => 71]);
        DB::table('restaurant_tables')->where('id', 70)->update(['status' => 'available', 'occupied_since' => null]);
        $sourceRace = $this->projectCommand('race-source', 'table.shift', 2, [
            'order_id' => $aggregate, 'target_table_id' => 70,
        ], null, '70');
        $this->assertSame('table_conflict', $sourceRace->result['code']);
        $this->assertDatabaseHas('restaurant_orders', ['id' => $opened->result['order_id'], 'table_id' => 71]);
        $this->assertDatabaseHas('restaurant_tables', ['id' => 70, 'status' => 'available', 'occupied_since' => null]);
    }

    private function projectCommand(string $id, string $command, int $revision, array $data = [], ?array $scope = null, string $aggregate = '100')
    {
        $scope ??= ['company_id' => '1', 'branch_id' => '3', 'user_id' => '10'];
        $event = new AgentCoreEvent();
        $event->forceFill([
            'company_id' => 1, 'device_uid' => 'counter', 'event_id' => $id, 'idempotency_key' => "idem-{$id}",
            'event_type' => str_starts_with($command, 'kot.') ? 'kot.updated' : 'order.updated',
            'occurred_at' => now(), 'content_hash' => hash('sha256', $id), 'event_scope' => $scope,
            'payload' => ['schema' => 'local-core.order.v1', 'command_type' => $command, 'aggregate_id' => $aggregate, 'aggregate_revision' => $revision, 'data' => $data],
            'projection_status' => 'received',
        ])->save();
        $outcome = $this->projector->project($this->company, $event, $data, $scope);
        if ($outcome->status === 'projected') {
            $event->update(['projection_status' => 'projected', 'projection_result' => $outcome->result]);
        }
        return $outcome;
    }

    /**
     * Offline counter settlement (Sep 2026): a waiter/counter hold made on the
     * shop PC (shared held-order fixture: direct-consumption line + deal with a
     * recipe-backed component) is later recalled on the counter and settled
     * CASH from the frozen lines. tests/Fixtures/local-core-counter-settlement.json
     * is the exact sale the production client emits (generated by
     * pra-agent/test/local-core-counter-settle.test.js). The cloud must accept
     * it: held-snapshot match + the authoritative sale's immutable validation.
     */
    public function test_counter_settlement_of_a_shop_pc_hold_matches_the_frozen_lines_and_validates(): void
    {
        $hold = json_decode(file_get_contents(base_path('tests/Fixtures/local-core-held-order.json')), true, 512, JSON_THROW_ON_ERROR);
        $settle = json_decode(file_get_contents(base_path('tests/Fixtures/local-core-counter-settlement.json')), true, 512, JSON_THROW_ON_ERROR);
        $aggregate = $hold['aggregate_id'];
        $this->assertSame($aggregate, $settle['aggregate_id']);
        $sale = $settle['sale_snapshot'];
        DB::table('pos_products')->insert(['id' => 51, 'company_id' => 1, 'name' => 'Bottle', 'category' => 'Drinks', 'price' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $held = $this->projectThroughRegistry('counter-hold', 'order.hold', 1, [
            'order_snapshot' => $hold['snapshot'],
        ], $aggregate);
        $this->assertSame('projected', $held->status);

        // The authoritative sale projector's own immutable-line validation
        // (has_recipe/recipe_snapshot consistency, canonical tax_snapshot,
        // totals) must pass for the client-built settlement.
        $validate = new \ReflectionMethod(AgentCoreSaleProjector::class, 'validateInventorySaleSnapshot');
        $validate->invoke(app(AgentCoreSaleProjector::class), $this->company, $sale, []);

        $sales = Mockery::mock(AgentCoreSaleProjector::class);
        $sales->shouldReceive('project')->once()->withArgs(function ($company, $device, $wire) use ($sale, $hold): bool {
            $this->assertSame($sale, $wire['payload']['sale']);
            $this->assertSame('pra.manual-immediate.v1', $wire['payload']['schema']);
            $items = $wire['payload']['sale']['items'];
            $this->assertSame('ingredient-4', $items[1]['deal_snapshot'][0]['recipe_snapshot'][0]['stock_id']);
            $this->assertSame($hold['snapshot']['totals']['total_cents'], $items[0]['unit_price_cents'] * $items[0]['quantity']
                + $items[1]['unit_price_cents'] * $items[1]['quantity'] + $wire['payload']['sale']['totals']['tax_cents']);
            DB::table('pos_transactions')->insert([
                'id' => 904, 'company_id' => 1, 'branch_id' => 3, 'business_date' => $sale['business_date'],
                'invoice_number' => 'INV-904', 'payment_method' => 'cash', 'subtotal' => 16,
                'tax_amount' => 2.56, 'total_amount' => 18.56, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return true;
        })->andReturn([
            'status' => 'projected', 'transaction_id' => 904, 'invoice_number' => 'INV-904',
            'pra_status' => null, 'replayed' => false,
        ]);
        $this->app->instance(AgentCoreSaleProjector::class, $sales);
        $this->projector = app(AgentCoreRestaurantProjector::class);

        $settled = $this->projectThroughRegistry('counter-settle', 'order.settle', 2, [
            'sale_snapshot' => $sale, 'offline_uuid' => $sale['offline_uuid'], 'payment_method' => 'cash',
        ], $aggregate);
        $this->assertSame('projected', $settled->status, json_encode($settled->result));
        $this->assertDatabaseHas('restaurant_orders', [
            'id' => $held->result['order_id'], 'status' => 'completed', 'pos_transaction_id' => 904,
        ]);
        $this->assertSame(1, DB::table('pos_transactions')->count());

        // Cloud-side dedupe: the same settlement delivered twice (lost ACK) is
        // never a second sale.
        $again = $this->projectThroughRegistry('counter-settle-replay', 'order.settle', 2, [
            'sale_snapshot' => $sale, 'offline_uuid' => $sale['offline_uuid'], 'payment_method' => 'cash',
        ], $aggregate);
        $this->assertNotSame('projected', $again->status);
        $this->assertSame(1, DB::table('pos_transactions')->count());
    }

    private function projectThroughRegistry(string $id, string $command, int $revision, array $data, string $aggregate)
    {
        $scope = ['company_id' => '1', 'branch_id' => '3', 'device_id' => 'counter', 'user_id' => '10'];
        $wire = [
            'event_id' => $id,
            'event_type' => match ($command) {
                'order.open' => 'order.created',
                'order.hold' => 'order.held',
                'order.settle' => 'order.settled',
                default => 'order.updated',
            },
            'occurred_at' => '2026-10-06T12:00:00Z',
            'idempotency_key' => "idem-{$id}",
            'payload' => [
                'schema' => 'local-core.order.v1', 'command_type' => $command,
                'aggregate_id' => $aggregate, 'aggregate_revision' => $revision, 'data' => $data,
            ],
            'scope' => $scope,
        ];
        $event = new AgentCoreEvent();
        $event->forceFill([
            'company_id' => 1, 'device_uid' => 'counter', 'event_id' => $id,
            'idempotency_key' => "idem-{$id}", 'event_type' => $wire['event_type'],
            'occurred_at' => $wire['occurred_at'], 'content_hash' => hash('sha256', $id),
            'event_scope' => $scope, 'payload' => $wire['payload'], 'projection_status' => 'received',
        ])->save();
        $outcome = app(AgentCoreProjectorRegistry::class)->project($this->company, 'counter', $event, $wire);
        if ($outcome->status === 'projected') {
            $event->update(['projection_status' => 'projected', 'projection_result' => $outcome->result]);
        }
        return $outcome;
    }

    private function saleSnapshot(string $offlineUuid, string $payment = 'cash'): array
    {
        return [
            'offline_uuid' => $offlineUuid, 'payment_method' => $payment,
            'items' => [[
                'name' => 'Burger', 'quantity' => 1, 'unit_price' => 5,
                'line_total' => 5, 'type' => 'product', 'item_id' => 50,
                'is_tax_exempt' => false, '_manual' => false,
            ]],
            'totals' => [
                'subtotal' => 5, 'discount_amount' => 0, 'tax_amount' => 0,
                'total_amount' => 5, 'tax_inclusive' => false,
            ],
            'discount_type' => 'fixed', 'discount_value' => 0,
            'cash_received' => $payment === 'cash' ? 5 : null,
        ];
    }

    private function normalizedFixtureSale(array $fixture): array
    {
        $sale = $fixture['universal_input'];
        $expected = $fixture['normalized'];
        $sale['order_id'] = $fixture['aggregate_id'];
        $sale['items'][0] = array_replace($sale['items'][0], $expected['line'], [
            'unit_price' => $expected['line']['unit_price_cents'] / 100,
            'line_total' => $expected['line']['unit_price_cents'] * $expected['line']['quantity'] / 100,
        ]);
        $sale['items'][1] = array_replace($sale['items'][1], $expected['deal_line'], [
            'unit_price' => $expected['deal_line']['unit_price_cents'] / 100,
            'line_total' => $expected['deal_line']['unit_price_cents'] * $expected['deal_line']['quantity'] / 100,
        ]);
        $sale['totals'] = array_replace($sale['totals'], [
            'subtotal_cents' => $expected['subtotal_cents'],
            'tax_cents' => $expected['tax_cents'],
            'discount_cents' => $expected['discount_cents'],
            'total_cents' => $expected['total_cents'],
        ]);
        $sale['immutable_refs'] = [
            'order' => $sale['order_ref'], 'customer' => $sale['customer_ref'],
            'offline_uuid' => $sale['offline_uuid'],
        ];
        $sale['immutable_metadata'] = [
            'occurred_at_ms' => $sale['occurred_at_ms'], 'terminal_id' => $sale['terminal_id'],
            'delivery_address' => null, 'tax_pricing' => $sale['tax_pricing'],
        ];
        return $sale;
    }

    private function schema(): void
    {
        Schema::create('companies', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->json('pos_printer_settings')->nullable(),
            $t->boolean('agent_enabled')->default(false), $t->timestamp('agent_last_seen')->nullable(), $t->softDeletes(), $t->timestamps()]);
        Schema::create('pos_print_jobs', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('type', 10); $t->string('target_printer');
            $t->unsignedBigInteger('transaction_id')->nullable(); $t->unsignedBigInteger('restaurant_order_id')->nullable();
            $t->string('render_query')->nullable(); $t->string('status', 12)->default('pending'); $t->string('claim_token', 64)->nullable();
            $t->json('printed_item_ids')->nullable(); $t->text('error')->nullable(); $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedBigInteger('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('users', fn (Blueprint $t) => [$t->id(), $t->boolean('is_active')->default(true), $t->unsignedBigInteger('company_id'), $t->string('name'), $t->timestamps()]);
        Schema::create('agent_core_events', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('device_uid'); $t->string('event_id'); $t->string('idempotency_key');
            $t->string('event_type'); $t->timestamp('occurred_at')->nullable(); $t->json('payload'); $t->string('content_hash');
            $t->json('event_scope')->nullable(); $t->string('projection_status')->nullable(); $t->json('projection_result')->nullable();
            $t->text('projection_error')->nullable(); $t->string('projection_dependency')->nullable(); $t->unsignedInteger('projection_attempts')->default(0);
            $t->timestamp('projected_at')->nullable(); $t->boolean('legacy_backfilled')->default(false); $t->timestamps();
        });
        Schema::create('agent_core_aggregate_mappings', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('branch_id');
            $t->string('local_type', 32); $t->string('local_aggregate_id', 128);
            $t->string('cloud_type', 64); $t->unsignedBigInteger('cloud_id'); $t->json('metadata')->nullable();
            $t->timestamps(); $t->unique(['company_id', 'branch_id', 'local_type', 'local_aggregate_id']);
        });
        Schema::create('restaurant_tables', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('table_number'); $t->string('status')->default('available');
            $t->boolean('is_active')->default(true); $t->unsignedBigInteger('locked_by_user_id')->nullable();
            $t->timestamp('locked_at')->nullable(); $t->timestamp('occupied_since')->nullable(); $t->timestamps();
        });
        Schema::create('restaurant_orders', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('order_number')->unique(); $t->unsignedBigInteger('table_id')->nullable();
            $t->string('order_type')->default('dine_in'); $t->string('status')->default('held'); $t->string('source')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable(); $t->string('customer_name')->nullable(); $t->string('customer_phone')->nullable();
            $t->text('delivery_address')->nullable(); $t->decimal('subtotal', 15, 2)->default(0); $t->decimal('discount_amount', 15, 2)->default(0);
            $t->decimal('tax_amount', 15, 2)->default(0); $t->decimal('total_amount', 15, 2)->default(0); $t->string('payment_method')->nullable();
            $t->text('kitchen_notes')->nullable(); $t->boolean('priority')->default(false); $t->unsignedBigInteger('pos_transaction_id')->nullable();
            $t->unsignedBigInteger('created_by'); $t->unsignedBigInteger('assigned_cashier_id')->nullable(); $t->timestamp('kot_sent_at')->nullable();
            $t->unsignedInteger('kot_print_count')->default(0); $t->timestamp('online_payment_awaited_at')->nullable();
            $t->timestamp('cancelled_at')->nullable(); $t->unsignedBigInteger('cancelled_by')->nullable(); $t->timestamps();
        });
        Schema::create('restaurant_order_items', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('order_id'); $t->string('item_type'); $t->unsignedBigInteger('item_id')->nullable(); $t->string('item_name');
            $t->decimal('quantity', 10, 2); $t->decimal('unit_price', 15, 2); $t->decimal('subtotal', 15, 2); $t->text('special_notes')->nullable();
            $t->boolean('is_tax_exempt')->default(false); $t->boolean('skip_kitchen')->default(false); $t->timestamp('kot_printed_at')->nullable();
            $t->unsignedInteger('kot_batch_no')->nullable(); $t->timestamps();
        });
        Schema::create('pos_products', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->string('category')->nullable(); $t->decimal('price', 15, 2); $t->timestamps();
        });
        Schema::create('pos_services', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->decimal('price', 15, 2); $t->timestamps();
        });
        Schema::create('pos_deals', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->decimal('price', 15, 2);
            $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('pos_stations', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->json('categories'); $t->string('printer_name')->nullable();
            $t->boolean('is_active')->default(true); $t->integer('sort')->default(0); $t->timestamps();
        });
        Schema::create('pos_transactions', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('branch_id')->nullable(); $t->date('business_date')->nullable();
            $t->string('invoice_number'); $t->string('payment_method'); $t->decimal('subtotal', 15, 2); $t->decimal('tax_amount', 15, 2);
            $t->decimal('total_amount', 15, 2); $t->timestamps();
        });
    }
}