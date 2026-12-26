<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FranchiseContactRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_contact_reopens_without_password_or_rate(): void
    {
        $actor = AdminUser::create([
            'name' => 'Fixture', 'role' => 'super_admin',
            'email' => 'fixture@example.test', 'password' => 'SyntheticOnly!839',
        ]);
        $index = route('saas.admin.franchises');
        $this->actingAs($actor, 'admin')->from($index)
            ->post(route('saas.admin.franchises.store'), [
                '_franchise_create' => '1', 'name' => 'Example "West"',
                'email' => 'draft@example.test', 'phone' => str_repeat('7', 31),
                'password' => 'NeverRender!939', 'commission_rate' => '12.34',
            ])->assertRedirect($index)->assertSessionHasErrors('phone');

        $page = $this->get($index)->assertOk()
            ->assertSee('showForm: true', false)
            ->assertSee('value="Example &quot;West&quot;"', false)
            ->assertSee('value="draft@example.test"', false)
            ->assertSee('value="'.str_repeat('7', 31).'"', false)
            ->assertDontSee('NeverRender!939', false)
            ->assertDontSee('value="12.34"', false);
        $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*name="password"[^>]*value=/i', $page->getContent());
        $this->assertDatabaseMissing('franchises', ['email' => 'draft@example.test']);
    }

    public function test_cached_super_admin_cannot_see_create_or_toggle_after_downgrade(): void
    {
        $actor = AdminUser::create([
            'name' => 'Fixture', 'role' => 'super_admin',
            'email' => 'fixture@example.test', 'password' => 'SyntheticOnly!839',
        ]);
        $this->actingAs($actor, 'admin');
        AdminUser::whereKey($actor->id)->update(['role' => 'support']);
        $this->assertTrue($actor->isSuperAdmin());
        $row = (object) [
            'id' => 91, 'name' => 'Demo', 'email' => 'row@example.test', 'phone' => null,
            'commission_rate' => 0, 'companies_count' => 0, 'status' => 'active',
        ];
        $this->view('saas-admin.franchises', [
            'franchises' => collect([$row]), 'balances' => [], 'approvals' => collect(),
        ])->assertSee('row@example.test')
            ->assertDontSee('id="create-franchise"', false)
            ->assertDontSee(route('saas.admin.franchises.toggle', 91), false);
    }
}
