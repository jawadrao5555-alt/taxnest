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