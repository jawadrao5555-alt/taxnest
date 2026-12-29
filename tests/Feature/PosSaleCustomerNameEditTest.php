<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PosCustomer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PosSaleCustomerNameEditTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $name, string $productType = 'pos'): Company
    {
        return Company::create([
            'name' => $name,
            'ntn' => (string) random_int(100000000, 999999999),
            'email' => uniqid('customer-edit-', true) . '@test.pk',
            'status' => 'approved',
            'company_status' => 'active',
            'product_type' => $productType,
            'pos_integration_mode' => $productType === 'fbrpos' ? 'fbr' : 'pra',
            'fbr_pos_enabled' => $productType === 'fbrpos',
            'is_internal_account' => true,
        ]);
    }

    private function user(Company $company, string $role = 'pos_cashier'): User
    {
        return User::create([
            'name' => 'Sale User',
            'email' => uniqid('sale-user-', true) . '@test.pk',
            'password' => Hash::make('Secret@12345'),
            'company_id' => $company->id,
            'role' => $role === 'pos_admin' ? 'company_admin' : 'staff',
            'pos_role' => $role,
            'is_active' => true,
        ]);
    }

    private function customer(Company $company, string $name, string $phone): PosCustomer
    {
        return PosCustomer::create([
            'company_id' => $company->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => true,
        ]);
    }

    public function test_imported_customer_delivery_address_scopes_survive_fresh_phone_lookups(): void
    {
        $shop = $this->company('Fixture');
        $admin = $this->user($shop, 'pos_admin');
        $foreign = $this->customer($this->company('Other shop'), 'Fixture', '03000000058');
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('fixture.csv',
            "\xEF\xBB\xBFName,Phone,Address\nFixture,03000000058,Original\nFixture,03000000059,Other\n");
        $this->actingAs($admin, 'pos')->post('/pos/customers/import', ['file' => $file])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
        $customer = PosCustomer::where('company_id', $shop->id)->where('phone', '03000000058')->sole();
        $id = $customer->id;
        $lookup = '/pos/restaurant/api/customer-lookup?phone='.rawurlencode('+92 300 0000058');
        $book = '/pos/api/customer-addresses';
        $list = $book.'?customer_id='.$id;
        $default = "/pos/customers/{$id}/addresses/0";
        $change = ['expected_address' => 'Original', 'expected_label' => null, 'address' => 'New gate'];
        $identity = ['id' => $id, 'name' => 'Fixture', 'phone' => '03000000058'];
        $change['checkout_identity'] = $identity;
        $preflight = ['phone' => $identity['phone'], 'check_default_address' => true];
        $this->postJson('/pos/api/customers/resolve', $preflight)
            ->assertOk()->assertJsonPath('can_update_default_address', true)->assertJsonPath('matches.0.id', $id);
        $this->getJson($lookup)->assertOk()->assertJsonPath('customer.id', $id)->assertJsonPath('customer.address', 'Original');
        $this->patchJson("/pos/api/customers/{$id}/name", [
            'name' => 'Fixture', 'expected_name' => 'Fixture', 'expected_phone' => '03000000058',
        ])->assertOk()->assertJsonPath('customer.address', 'Original');
        $this->postJson($book, ['customer_id' => $foreign->id, 'address' => 'Wrong'])->assertNotFound();
        $this->getJson($book.'?customer_id='.$foreign->id)->assertOk()->assertJsonCount(0, 'addresses');
        $this->actingAs($this->user($shop), 'pos')->patchJson($default, $change)->assertRedirect(route('pos.dashboard'));
        $this->postJson('/pos/api/customers/resolve', $preflight)->assertOk()->assertJsonPath('can_update_default_address', false);
        $this->assertSame('Original', $customer->fresh()->address);
        $added = $this->postJson($book, ['customer_id' => $id, 'address' => 'Side gate'])
            ->assertOk()->assertJsonPath('success', true)->json('address.id');
        $this->assertGreaterThan(0, $added);
        $this->getJson($lookup)->assertOk()->assertJsonPath('customer.address', 'Original');
        $this->getJson($list)->assertOk()->assertJsonPath('addresses.0.id', 0)
            ->assertJsonPath('addresses.0.address', 'Original')->assertJsonPath('addresses.1.address', 'Side gate');
        $this->actingAs($admin, 'pos');
        // Simulate a role change after login without refreshing the authenticated object.
        \Illuminate\Support\Facades\DB::table('users')->where('id', $admin->id)
            ->update(['role' => 'staff', 'pos_role' => 'pos_cashier']);
        $this->postJson('/pos/api/customers/resolve', $preflight)
            ->assertOk()->assertJsonPath('can_update_default_address', false);
        $this->patchJson($default, $change)->assertForbidden();
        $this->assertSame('Original', $customer->fresh()->address);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $admin->id)
            ->update(['role' => 'company_admin', 'pos_role' => 'pos_admin']);
        $this->actingAs($admin->fresh(), 'pos');
        $this->patchJson("/pos/customers/{$foreign->id}/addresses/0", $change)->assertNotFound();
        foreach ([['id' => $foreign->id], ['phone' => '03000000059'], ['name' => 'Stale']] as $wrong) {
            $this->patchJson($default, ['checkout_identity' => $wrong + $identity] + $change)->assertConflict();
        }
        $this->patchJson($default, ['address' => 'SIDE GATE'] + $change)->assertUnprocessable();
        $customer->update(['is_active' => false]);
        $this->patchJson($default, $change)->assertConflict();
        $customer->update(['is_active' => true]);
        $this->patchJson($default, $change)->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('customer_id', $id)->assertJsonPath('address.id', 0)
            ->assertJsonPath('address.address', 'New gate');
        $this->patchJson($default, $change)->assertConflict();
        $this->patchJson("/pos/customers/{$id}/addresses/{$added}", [
            'expected_address' => 'Side gate', 'expected_label' => null, 'address' => 'Annex',
        ])->assertOk();
        $this->assertSame('New gate', $customer->fresh()->address);
        $this->assertNull($foreign->fresh()->address);
        $this->assertDatabaseHas('pos_customers', ['company_id' => $shop->id, 'phone' => '03000000059', 'address' => 'Other']);
        $this->getJson($lookup)->assertOk()->assertJsonPath('customer.id', $id)->assertJsonPath('customer.address', 'New gate');
        $this->getJson($list)->assertOk()->assertJsonPath('addresses.0.address', 'New gate')
            ->assertJsonPath('addresses.1.address', 'Annex');
        $this->customer($shop, 'Shared', '923000000058');
        $this->patchJson($default, ['expected_address' => 'New gate', 'address' => 'Wrong'] + $change)->assertConflict();
        $this->assertSame('New gate', $customer->fresh()->address);
        $this->getJson($lookup)->assertOk()->assertJsonPath('found', false)->assertJsonPath('ambiguous', true);
    }

    public function test_cashier_can_correct_customer_name_but_cannot_change_phone(): void
    {
        $company = $this->company('PRA Shop');
        $cashier = $this->user($company);
        $customer = $this->customer($company, 'XYZ', '03001234567');

        $this->actingAs($cashier, 'pos')
            ->patchJson(route('pos.api.customers.name', $customer->id), [
                'name' => 'Ahmed Khan',
                'phone' => '03009999999',
            ])
            ->assertOk()
            ->assertJsonPath('customer.name', 'Ahmed Khan')
            ->assertJsonPath('customer.phone', '03001234567')
            ->assertHeader('Cache-Control', 'no-store, private');

        $customer->refresh();
        $this->assertSame('Ahmed Khan', $customer->name);
        $this->assertSame('03001234567', $customer->phone);
    }

    public function test_customer_name_edit_is_company_scoped_and_rejects_blank_names(): void
    {
        $company = $this->company('Own Shop');
        $other = $this->company('Other Shop');
        $cashier = $this->user($company);
        $foreignCustomer = $this->customer($other, 'Foreign XYZ', '03002222222');

        $this->actingAs($cashier, 'pos')
            ->patchJson(route('pos.api.customers.name', $foreignCustomer->id), ['name' => 'Hijacked'])
            ->assertNotFound();
        $this->assertSame('Foreign XYZ', $foreignCustomer->fresh()->name);

        $ownCustomer = $this->customer($company, 'Own XYZ', '03001111111');
        $this->actingAs($cashier, 'pos')
            ->patchJson(route('pos.api.customers.name', $ownCustomer->id), ['name' => '   '])
            ->assertStatus(422);
        $this->assertSame('Own XYZ', $ownCustomer->fresh()->name);
    }

    public function test_fbr_sale_route_uses_the_same_name_only_update_handler(): void
    {
        $company = $this->company('FBR Shop', 'fbrpos');
        $cashier = $this->user($company);
        $customer = $this->customer($company, 'AX', '03003333333');

        $this->actingAs($cashier, 'fbrpos')
            ->patchJson(route('fbrpos.api.customers.name', $customer->id), ['name' => 'Ali Raza'])
            ->assertOk()
            ->assertJsonPath('customer.name', 'Ali Raza');

        $this->assertSame('Ali Raza', $customer->fresh()->name);
    }

    public function test_explicit_contact_correction_preserves_identity_and_old_bill_snapshot(): void
    {
        $company = $this->company('Contact correction');
        $customer = $this->customer($company, 'Original name', '03000000000');
        $bill = \App\Models\PosTransaction::create([
            'company_id' => $company->id, 'customer_id' => $customer->id,
            'invoice_number' => 'FIXTURE-CONTACT-1', 'invoice_mode' => 'local', 'pra_status' => 'local',
            'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
            'subtotal' => 100, 'tax_amount' => 0, 'total_amount' => 100,
            'payment_method' => 'cash', 'status' => 'completed',
        ]);
        $before = $bill->fresh()->getAttributes();
        $this->actingAs($this->user($company), 'pos')->patchJson(route('pos.api.customers.contact', $customer->id), [
            'name' => 'Corrected name', 'phone' => '03000000001', 'expected_phone' => '03000000000',
        ])->assertOk()->assertJsonPath('customer.id', $customer->id)->assertJsonPath('customer.phone', '03000000001')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, PosCustomer::where('company_id', $company->id)->count());
        $this->assertSame('Corrected name', $customer->fresh()->name);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id, 'entity_id' => $customer->id,
            'action' => 'pos_customer_contact_changed',
        ]);
    }

    public function test_provisional_edit_preserves_same_customer_snapshot_but_can_change_selected_customer(): void
    {
        $company = $this->company('Provisional customer snapshot');
        $company->update(['pra_reporting_enabled' => false, 'pos_setup_completed' => true]);
        $plan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic POS plan', 'product_type' => 'pos', 'price' => 1, 'invoice_limit' => -1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $owner = $this->user($company, 'pos_admin');
        $first = $this->customer($company, 'Synthetic Ali', '03340000111');
        $second = $this->customer($company, 'Synthetic Ali', '03340000222');
        $bill = \App\Models\PosTransaction::create([
            'company_id' => $company->id, 'customer_id' => $first->id,
            'invoice_number' => 'L-034', 'invoice_mode' => 'local', 'pra_status' => 'local',
            'customer_name' => $first->name, 'customer_phone' => $first->phone,
            'order_type' => 'delivery', 'delivery_address' => 'Saved synthetic address',
            'subtotal' => 100, 'tax_amount' => 0, 'total_amount' => 100,
            'payment_method' => 'cash', 'status' => 'completed',
        ]);
        $actor = $this->actingAs($owner, 'pos');
        $actor->patchJson(route('pos.api.customers.contact', $first->id), [
            'name' => $first->name, 'phone' => '03340000333', 'expected_phone' => '03340000111',
        ])->assertOk();
        $actor->get(route('pos.invoice.create', ['edit_bill' => $bill->id]))->assertOk()
            ->assertViewHas('editBillForJs', fn ($data) => $data['customer_phone'] === '03340000111');
        $payload = [
            'items' => [['type' => 'manual', 'name' => 'Synthetic meal', 'quantity' => 2, 'unit_price' => 100, '_manual' => true]],
            'payment_method' => 'cash', 'discount_type' => 'amount', 'customer_id' => $first->id,
            'customer_name' => $first->name, 'customer_phone' => '03340000111',
        ];
        $actor->putJson(route('pos.transaction.update', $bill->id), $payload)->assertOk();
        $this->assertSame('03340000111', $bill->fresh()->customer_phone);
        $actor->putJson(route('pos.transaction.update', $bill->id), array_replace($payload, [
            'customer_phone' => $first->fresh()->phone,
        ]))->assertOk();
        $this->assertSame('03340000111', $bill->fresh()->customer_phone);
        $this->assertSame('Saved synthetic address', $bill->fresh()->delivery_address);

        $actor->putJson(route('pos.transaction.update', $bill->id), array_replace($payload, [
            'customer_id' => $second->id, 'customer_phone' => $second->phone,
            'delivery_address' => 'Second synthetic address',
        ]))->assertOk();
        $this->assertSame($second->id, $bill->fresh()->customer_id);
        $this->assertSame('03340000222', $bill->fresh()->customer_phone);
        $this->assertSame('Second synthetic address', $bill->fresh()->delivery_address);
        $this->assertSame('03340000333', $first->fresh()->phone);
        $this->assertSame('03340000222', $second->fresh()->phone);
    }

    public function test_checkout_and_reprint_keep_customer_snapshot_and_reject_foreign_links(): void
    {
        $company = $this->company('Customer snapshot')->fresh();
        $company->update(['pra_reporting_enabled' => false, 'receipt_paper_size' => '58mm']);
        $plan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic POS plan', 'product_type' => 'pos', 'price' => 1, 'invoice_limit' => -1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $owner = $this->user($company, 'pos_admin');
        $customer = $this->customer($company, 'Synthetic buyer', '03340000111');
        $foreign = $this->customer($this->company('Foreign snapshot shop'), 'Foreign buyer', '03340000222');
        $payload = [
            'items' => [['type' => 'manual', 'name' => 'Synthetic meal', 'quantity' => 1, 'unit_price' => 1300, '_manual' => true]],
            'payment_method' => 'cash', 'discount_type' => 'amount', 'order_type' => 'takeaway',
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
        ];

        $this->actingAs($owner, 'pos')
            ->postJson(route('pos.invoice.store'), array_replace($payload, ['customer_id' => $foreign->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $transactionId = $this->postJson(route('pos.invoice.store'), $payload)
            ->assertOk()->assertJsonPath('success', true)->json('transaction_id');
        $this->assertDatabaseHas('pos_transactions', [
            'id' => $transactionId, 'company_id' => $company->id, 'customer_id' => $customer->id,
            'customer_name' => 'Synthetic buyer', 'customer_phone' => '03340000111', 'order_type' => 'takeaway',
        ]);
        $this->get(route('pos.receipt', $transactionId))->assertOk()->assertSee('03340000111');
        $customer->update(['phone' => '03340000999']);
        $this->get(route('pos.receipt', $transactionId))->assertOk()->assertSee('03340000111')->assertDontSee('03340000999');
        $this->assertSame('03340000222', $foreign->fresh()->phone);
    }

    public function test_same_name_customers_keep_distinct_snapshots_in_all_order_types(): void
    {
        foreach (['pos' => '/pos', 'fbrpos' => '/fbr-pos'] as $guard => $prefix) {
            $company = $this->company('Synthetic same-name '.$guard, $guard);
            $company->update(['pra_reporting_enabled' => false, 'fbr_reporting_enabled' => false]);
            $plan = \App\Models\PricingPlan::create([
                'name' => 'Synthetic same-name plan '.$guard, 'product_type' => $guard,
                'price' => 1, 'invoice_limit' => -1, 'is_trial' => false,
            ]);
            \App\Models\Subscription::create([
                'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
                'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
            ]);
            $this->actingAs($this->user($company, 'pos_admin'), $guard);
            $api = $prefix.($guard === 'pos' ? '/restaurant/api' : '/api');
            $profiles = [];
            foreach ([
                ['XYZ', '03340000111', 'Synthetic lane A'], ['XYZ', '03340000222', 'Synthetic lane B'],
                ['Ali', '03340000333', 'Synthetic lane C'], ['Ali', '03340000444', 'Synthetic lane D'],
            ] as [$name, $phone, $address]) {
                $profile = $this->postJson($api.'/customer-store', [
                    'name' => $name, 'phone' => $phone, 'address' => $address,
                ])->assertOk()->assertJsonPath('customer.phone', $phone)->json('customer');
                $profiles[] = $profile;
            }
            [$a, $b] = $profiles;
            $this->assertNotSame($a['id'], $b['id']);
            $this->getJson($api.'/customer-lookup?phone='.urlencode('+92 334 0000111'))
                ->assertOk()->assertJsonPath('customer.id', $a['id']);
            $this->postJson($api.'/customer-store', [
                'name' => 'XYZ', 'phone' => '+92 334 0000111', 'address' => 'Do not replace',
            ])->assertOk()->assertJsonPath('existing', true)->assertJsonPath('customer.id', $a['id'])
                ->assertJsonPath('customer.address', $a['address']);

            foreach ($profiles as $index => $profile) {
                $other = $profiles[$index ^ 1];
                $nameUrl = $prefix.'/api/customers/'.$profile['id'].'/name';
                $this->patchJson($nameUrl, ['name' => 'Temporary'])->assertOk();
                $this->patchJson($nameUrl, ['name' => $profile['name'], 'phone' => $other['phone']])->assertOk();
                foreach (['delivery', 'takeaway', 'dine_in'] as $type) {
                    $item = $guard === 'pos' ? ['name' => 'Synthetic meal', 'type' => 'manual', '_manual' => true]
                        : ['item_name' => 'Synthetic meal'];
                    $address = $type === 'delivery' ? $profile['address'] : null;
                    $payload = [
                        'items' => [$item + ['unit_price' => 1300, 'quantity' => 1, 'is_tax_exempt' => true]],
                        'payment_method' => 'cash', 'cash_received' => 1300, 'order_type' => $type,
                        'customer_id' => $profile['id'], 'customer_name' => $profile['name'],
                        'customer_phone' => $profile['phone'], 'delivery_address' => $address,
                    ];
                    if ($guard === 'pos') {
                        $payload['discount_type'] = 'amount';
                    }
                    $store = $prefix.($guard === 'pos' ? '/invoice/store' : '/store');
                    if ($type === 'delivery') {
                        $table = $guard === 'pos' ? 'pos_transactions' : 'fbr_pos_transactions';
                        $count = \Illuminate\Support\Facades\DB::table($table)->where('company_id', $company->id)->count();
                        $this->postJson($store, array_replace($payload, ['customer_phone' => $other['phone']]))
                            ->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
                        $this->assertSame($count, \Illuminate\Support\Facades\DB::table($table)->where('company_id', $company->id)->count());
                    }
                    $transactionId = $this->postJson($store, $payload)->assertOk()
                        ->assertJsonPath('success', true)->json('transaction_id');
                    $this->assertDatabaseHas($guard === 'pos' ? 'pos_transactions' : 'fbr_pos_transactions', [
                        'id' => $transactionId, 'company_id' => $company->id, 'customer_id' => $profile['id'],
                        'customer_phone' => $profile['phone'], 'customer_name' => $profile['name'],
                        'order_type' => $type, 'delivery_address' => $address,
                    ]);
                    for ($print = 0; $print < 2; $print++) {
                        $this->get($prefix.'/transaction/'.$transactionId.'/receipt')->assertOk()
                            ->assertSee($profile['name'])->assertSee($profile['phone'])->assertDontSee($other['phone']);
                    }
                }
                $this->assertDatabaseHas('pos_customers', [
                    'id' => $profile['id'], 'company_id' => $company->id, 'name' => $profile['name'],
                    'phone' => $profile['phone'], 'address' => $profile['address'],
                ]);
                if ($guard === 'pos') {
                    $this->get($prefix.'/customers/'.$profile['id'].'/history')->assertOk()
                        ->assertViewHas('transactions', fn ($transactions) => $transactions->count() === 3);
                } else {
                    $this->getJson($api.'/customer-history/'.$profile['id'])->assertOk()->assertJsonCount(3, 'recent_orders');
                }
            }

            $this->customer($company, 'Shared phone profile', '+92 334 0000111');
            $this->getJson($api.'/customer-lookup?phone='.$a['phone'])
                ->assertOk()->assertJsonPath('ambiguous', true)->assertJsonPath('found', false);
            $this->postJson($api.'/customer-store', ['name' => 'XYZ', 'phone' => $a['phone']])
                ->assertConflict()->assertJsonPath('success', false);
            $this->assertSame(5, PosCustomer::where('company_id', $company->id)->count());
        }
    }

    public function test_pra_and_fbr_profile_phone_edits_validate_and_log_the_change(): void
    {
        foreach (['pos' => 'pos', 'fbrpos' => 'fbrpos'] as $guard => $product) {
            $company = $this->company('Customer profile '.$guard, $product);
            $owner = $this->user($company, 'pos_admin');
            $customer = $this->customer($company, 'Synthetic profile', '03340000111');
            $this->customer($company, 'Another profile', '+92 334 0000222');
            $uri = route($guard.'.customers.update', $customer->id);
            $profile = ['name' => 'Synthetic profile', 'type' => 'unregistered'];

            $this->actingAs($owner, $guard)->putJson($uri, $profile + ['phone' => '0334-0000222'])
                ->assertUnprocessable()->assertJsonValidationErrors('phone');
            $this->putJson($uri, $profile + ['phone' => '123'])
                ->assertUnprocessable()->assertJsonValidationErrors('phone');
            $this->assertSame('03340000111', $customer->fresh()->phone);

            $this->putJson($uri, $profile + ['phone' => '03340000333'])->assertRedirect();
            $this->assertSame('03340000333', $customer->fresh()->phone);
            $this->assertDatabaseHas('audit_logs', [
                'company_id' => $company->id, 'user_id' => $owner->id, 'entity_id' => $customer->id,
                'action' => 'pos_customer_contact_changed',
            ]);
        }
    }

    public function test_contact_correction_rejects_normalized_duplicate_and_stale_identity_without_partial_write(): void
    {
        $company = $this->company('Contact collisions');
        $customer = $this->customer($company, 'Original', '03000000000');
        $this->customer($company, 'Other', '+92 300 0000001');
        $this->actingAs($this->user($company), 'pos')->patchJson(route('pos.api.customers.contact', $customer->id), [
            'name' => 'Do not save', 'phone' => '0300-0000001', 'expected_phone' => '03000000000',
        ])->assertUnprocessable();
        $this->assertSame('Original', $customer->fresh()->name);
        $this->patchJson(route('pos.api.customers.contact', $customer->id), [
            'name' => 'Do not save', 'phone' => '03000000002', 'expected_phone' => 'stale',
        ])->assertStatus(409);
        $this->assertSame('03000000000', $customer->fresh()->phone);
    }

    public function test_contact_correction_is_company_scoped_and_allows_another_tenant_to_use_same_phone(): void
    {
        $own = $this->company('Own contact shop'); $foreign = $this->company('Other contact shop');
        $customer = $this->customer($own, 'Own', '03000000000');
        $other = $this->customer($foreign, 'Other', '03000000001');
        $this->actingAs($this->user($own), 'pos')->patchJson(route('pos.api.customers.contact', $other->id), [
            'name' => 'Wrong tenant', 'phone' => '03000000003', 'expected_phone' => $other->phone,
        ])->assertNotFound();
        $this->patchJson(route('pos.api.customers.contact', $customer->id), [
            'name' => 'Own corrected', 'phone' => $other->phone, 'expected_phone' => $customer->phone,
        ])->assertOk();
        $this->assertSame('Other', $other->fresh()->name);
        $this->patchJson(route('pos.api.customers.contact', $customer->id), [
            'name' => 'Do not save', 'phone' => 'invalid', 'expected_phone' => $other->phone,
        ])->assertUnprocessable();
    }

    public function test_corrected_digit_returns_the_exact_active_owner_without_moving_or_renaming_either_profile(): void
    {
        foreach (['pos', 'fbrpos'] as $guard) {
            $shop = $this->company('One digit '.$guard, $guard);
            $this->actingAs($this->user($shop, 'pos_admin'), $guard);
            $a = $this->customer($shop, 'Same name', '03000000059');
            $b = $this->customer($shop, 'Same name', '+92 300 0000058');
            $b->update(['address' => 'Second lane', 'cnic' => 'Private']);
            $this->customer($this->company('Unrelated '.$guard), 'Foreign', '03000000058');

            foreach ([[$a, $b, '0300-0000058'], [$b, $a, '00923000000059']] as [$source, $owner, $typed]) {
                $this->postJson(route($guard.'.api.customers.resolve'), ['phone' => $typed])
                    ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                    ->assertJsonPath('status', 'matched')->assertJsonPath('can_edit_phone', true)
                    ->assertJsonCount(1, 'matches')->assertJsonPath('matches.0.id', $owner->id)
                    ->assertJsonPath('matches.0.total_orders', 0)
                    ->assertJsonMissingPath('matches.0.cnic')->assertJsonMissingPath('matches.0.khata_balance');
                $this->patchJson(route($guard.'.api.customers.contact', $source->id), [
                    'name' => 'Do not rename either row', 'phone' => $typed,
                    'expected_phone' => $source->phone, 'expected_name' => $source->name,
                ])->assertUnprocessable()->assertJsonPath('success', false)
                    ->assertJsonPath('status', 'matched')->assertJsonPath('matches.0.id', $owner->id);
                $this->assertSame('Same name', $source->fresh()->name);
                $this->assertSame($source->phone, $source->fresh()->phone);
                $this->assertSame('Same name', $owner->fresh()->name);
            }
            $this->assertSame('Second lane', $b->fresh()->address);
            $this->assertSame(2, PosCustomer::where('company_id', $shop->id)->count());
        }
    }

    public function test_strict_new_customer_rechecks_ownership_and_never_reports_an_existing_profile_as_new(): void
    {
        foreach (['pos', 'fbrpos'] as $guard) {
            $shop = $this->company('Create '.$guard, $guard);
            $this->actingAs($this->user($shop), $guard);
            $original = $this->customer($shop, 'Same', '03000000058');
            $foreign = $this->customer($this->company('Other '.$guard), 'Elsewhere', '03000000059');
            $resolve = route($guard.'.api.customers.resolve');
            $create = route($guard.'.api.customers.create');
            if ($guard === 'fbrpos') {
                $this->postJson($create, ['phone' => '03000000050'])->assertUnprocessable()->assertJsonValidationErrors('name');
                $this->postJson($create, ['phone' => '0 3 0 0 0 0 0 0 0 5 0', 'name' => 'Long contact'])
                    ->assertUnprocessable()->assertJsonValidationErrors('phone');
            }
            foreach (['030', '0300000005', '0300bad0059', '00000000000000000'] as $invalid) {
                $this->postJson($resolve, ['phone' => $invalid])->assertUnprocessable();
                $this->postJson($create, ['phone' => $invalid, 'name' => 'Invalid'])->assertUnprocessable();
            }
            $this->postJson($resolve, ['phone' => $foreign->phone])->assertOk()
                ->assertJsonPath('status', 'available')->assertJsonCount(0, 'matches')
                ->assertJsonPath('can_edit_phone', $guard === 'pos');
            $id = $this->postJson($create, [
                'phone' => $foreign->phone, 'name' => 'Same', 'address' => 'New address',
                'company_id' => $foreign->company_id, 'customer_id' => $original->id,
            ])->assertOk()->assertJsonPath('success', true)->json('customer.id');
            $this->assertNotSame($original->id, $id);
            $this->assertNotSame($foreign->id, $id);

            // A stale second terminal still believes this phone is available.
            $this->postJson($create, [
                'phone' => '+92 300 0000059', 'name' => 'Wrong', 'address' => 'Wrong',
            ])->assertUnprocessable()->assertJsonPath('status', 'matched')
                ->assertJsonPath('matches.0.id', $id)->assertJsonPath('matches.0.address', 'New address')
                ->assertJsonMissingPath('customer')->assertJsonPath('success', false);
            $this->assertSame(2, PosCustomer::where('company_id', $shop->id)->count());
            $this->assertSame('03000000058', $original->fresh()->phone);
            $this->assertSame('Elsewhere', $foreign->fresh()->name);
            $this->assertDatabaseHas('pos_customers', ['company_id' => $shop->id, 'id' => $id, 'name' => 'Same', 'address' => 'New address']);
        }
    }

    public function test_inactive_or_shared_phone_never_auto_selects_and_only_active_rows_can_be_chosen(): void
    {
        foreach (['pos', 'fbrpos'] as $guard) {
            $shop = $this->company('Shared '.$guard, $guard);
            $this->actingAs($this->user($shop), $guard);
            $inactive = $this->customer($shop, 'Inactive', '03000000058');
            $inactive->update(['is_active' => false]);
            $resolve = route($guard.'.api.customers.resolve');
            $create = route($guard.'.api.customers.create');
            $body = ['phone' => '03000000058', 'name' => 'New'];
            $this->postJson($resolve, $body)->assertOk()->assertJsonPath('status', 'inactive')
                ->assertJsonCount(0, 'matches')->assertJsonPath('manage_url', null);
            $this->postJson($create, $body)->assertUnprocessable()->assertJsonPath('status', 'inactive');
            $this->actingAs($this->user($shop, 'pos_admin'), $guard)
                ->postJson($resolve, $body)->assertOk()
                ->assertJsonPath('manage_url', route($guard.'.customers', ['q' => $inactive->phone], false));
            $one = $this->customer($shop, 'One', '+92 300 0000058');
            $this->postJson($resolve, $body)->assertOk()->assertJsonPath('status', 'ambiguous')
                ->assertJsonCount(1, 'matches')->assertJsonPath('matches.0.id', $one->id);
            $this->customer($shop, 'Two', '0300-0000058');
            $three = $this->customer($shop, 'Three', '03000000058');
            $this->postJson($create, $body)->assertUnprocessable()->assertJsonPath('status', 'ambiguous')
                ->assertJsonCount(3, 'matches')->assertJsonPath('matches.2.id', $three->id);
            $this->assertFalse($inactive->fresh()->is_active);
        }
    }

    public function test_contact_permissions_stale_checks_and_name_only_correction_for_legacy_profiles(): void
    {
        $shop = $this->company('FBR scope', 'fbrpos');
        $customer = $this->customer($shop, 'Original', '03000000058');
        $contact = route('fbrpos.api.customers.contact', $customer->id);
        $name = route('fbrpos.api.customers.name', $customer->id);
        $change = ['name' => 'Updated', 'phone' => '03000000059', 'expected_name' => 'Original', 'expected_phone' => $customer->phone];
        $this->actingAs($this->user($shop), 'fbrpos')->patchJson($contact, $change)->assertForbidden();
        $this->patchJson($name, ['name' => 'Updated', 'expected_phone' => '03000000057'])->assertConflict();
        $admin = $this->user($shop, 'pos_admin');
        $this->actingAs($admin, 'fbrpos')->patchJson($contact, ['expected_name' => 'Stale'] + $change)->assertConflict();
        $this->assertSame('Original', $customer->fresh()->name);
        $this->patchJson($contact, $change)->assertOk()->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.phone', '03000000059');
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $shop->id, 'user_id' => $admin->id, 'entity_id' => $customer->id,
            'action' => 'pos_customer_contact_changed',
        ]);
        $this->patchJson($contact, $change)->assertConflict();
        $customer->update(['phone' => null]);
        $cashier = $this->user($shop);
        $this->actingAs($cashier, 'fbrpos')->patchJson($name, ['name' => 'Name only', 'expected_phone' => null, 'phone' => '03000000050'])
            ->assertOk()->assertJsonPath('customer.phone', null)->assertJsonPath('customer.name', 'Name only');
        $event = \App\Models\AuditLog::where('company_id', $shop->id)->where('user_id', $cashier->id)
            ->where('entity_id', $customer->id)->where('action', 'pos_customer_contact_changed')->sole();
        $this->assertSame(['name' => 'Updated', 'phone' => null], $event->old_values);
        $this->assertSame(['name' => 'Name only', 'phone' => null], $event->new_values);
    }

    public function test_pra_customer_choices_lookup_and_search_count_each_billed_order_once(): void
    {
        $shop = $this->company('Single visit');
        $user = $this->user($shop, 'pos_admin');
        $customer = $this->customer($shop, 'Delivery', '03000000058');
        $sale = [
            'company_id' => $shop->id, 'customer_id' => $customer->id, 'created_by' => $user->id,
            'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
            'order_type' => 'delivery', 'status' => 'completed', 'payment_method' => 'cash',
            'subtotal' => 100, 'tax_amount' => 0, 'total_amount' => 100,
        ];
        $bill = \App\Models\PosTransaction::create($sale + [
            'invoice_number' => 'SINGLE-VISIT', 'invoice_mode' => 'local', 'pra_status' => 'local',
        ]);
        \App\Models\RestaurantOrder::create($sale + ['order_number' => 'ONE', 'pos_transaction_id' => $bill->id]);
        \App\Models\RestaurantOrder::create($sale + ['order_number' => 'TWO', 'pos_transaction_id' => null]);
        $this->actingAs($user, 'pos')
            ->postJson('/pos/api/customers/resolve', ['phone' => $customer->phone])
            ->assertOk()->assertJsonPath('matches.0.total_orders', 2);
        $this->getJson('/pos/restaurant/api/customer-lookup?phone='.$customer->phone)
            ->assertOk()->assertJsonPath('stats.total_orders', 2);
        $this->getJson('/pos/restaurant/api/customer-search?q='.$customer->phone)
            ->assertOk()->assertJsonPath('customers.0.stats.total_orders', 2);
        $this->postJson('/pos/api/customers/create', ['phone' => '03000000059'])
            ->assertOk()->assertJsonPath('customer.name', '03000000059');
    }

    public function test_pra_sale_preload_and_search_exclude_inactive_rows_without_hiding_active_shared_owners(): void
    {
        $shop = $this->company('Active customer list');
        $shop->update(['pra_reporting_enabled' => false, 'pos_setup_completed' => true]);
        $plan = \App\Models\PricingPlan::create([
            'name' => 'Synthetic POS plan', 'product_type' => 'pos', 'price' => 1, 'invoice_limit' => -1, 'is_trial' => false,
        ]);
        \App\Models\Subscription::create([
            'company_id' => $shop->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $one = $this->customer($shop, 'First', '03000000058');
        $two = $this->customer($shop, 'Second', '+92 300 0000058');
        $this->customer($this->company('Other shop'), 'Foreign', '03000000058');
        $deleted = $this->customer($shop, 'Deleted', '03000000058');
        $deleted->delete();
        $inactive = $this->customer($shop, 'Inactive', '03000000058');
        $inactive->update(['is_active' => false]);
        // The 500 row cap applies to selectable customers, not the entire CRM.
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = ['company_id' => $shop->id, 'name' => 'Disabled '.$i,
                'phone' => sprintf('0310%07d', $i), 'is_active' => false];
        }
        foreach (array_chunk($rows, 100) as $batch) {
            PosCustomer::insert($batch);
        }
        $this->actingAs($this->user($shop, 'pos_admin'), 'pos')->get(route('pos.v2.invoice.create'))
            ->assertOk()->assertViewHas('customersTruncated', false)
            ->assertViewHas('customers', fn ($rows) => $rows->modelKeys() === [$one->id, $two->id]);
        $this->getJson('/pos/restaurant/api/customer-search?q='.$one->phone)->assertOk()
            ->assertJsonPath('ambiguous', true)->assertJsonCount(2, 'customers')
            ->assertJsonPath('customers.0.id', $one->id)->assertJsonPath('customers.1.id', $two->id);
        $this->getJson('/pos/restaurant/api/customer-lookup?phone='.$one->phone)->assertOk()
            ->assertJsonPath('ambiguous', true)->assertJsonPath('found', false);
        foreach ([$deleted, $inactive] as $unavailable) {
            try {
                \App\Services\PosCustomerPhoneIdentity::assertSelectionPhone($shop->id, $unavailable->id, $one->phone);
                $this->fail('A stale customer selection was accepted');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('customer_id', $error->errors());
            }
        }
        \App\Services\PosCustomerPhoneIdentity::assertSelectionPhone($shop->id, $two->id, $one->phone);
    }

    public function test_every_sale_screen_exposes_a_discoverable_name_edit_action(): void
    {
        $pra = file_get_contents(resource_path('views/pos/partials/sale-customer-box.blade.php'));
        $praScript = file_get_contents(resource_path('views/pos/universal.blade.php'));
        $fbr = file_get_contents(resource_path('views/fbr-pos/universal.blade.php'));
        $restaurant = file_get_contents(resource_path('views/pos/restaurant/pos.blade.php'));

        $this->assertStringContainsString('@click.stop="editCustomerName(cr)"', $pra);
        $this->assertStringContainsString("<span>{{ __('pos.edit') }}</span>", $pra);
        $this->assertStringContainsString('/pos/api/customers/', $praScript);
        $this->assertStringContainsString('@click.stop="editCustomerName(cr)"', $fbr);
        $this->assertStringContainsString("<span>{{ __('pos.edit') }}</span>", $fbr);
        $this->assertStringContainsString('/fbr-pos/api/customers/', $fbr);
        $this->assertStringContainsString('@click.stop="editCustomerName(cr)"', $restaurant);
        $this->assertStringContainsString("<span>{{ __('pos.edit') }}</span>", $restaurant);
        $this->assertStringContainsString('/pos/api/customers/', $restaurant);
    }
}
