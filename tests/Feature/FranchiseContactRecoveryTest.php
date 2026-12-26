<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Franchise;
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
        $row = Franchise::create([
            'name' => 'Demo', 'email' => 'row@example.test', 'phone' => null,
            'commission_rate' => 0, 'status' => 'active', 'password' => 'SyntheticOnly!839',
        ]);
        $index = route('saas.admin.franchises');
        $toggle = route('saas.admin.franchises.toggle', $row->id);
        $this->actingAs($actor, 'admin')->get($index)->assertOk()
            ->assertSee('row@example.test')
            ->assertSee('id="create-franchise"', false)
            ->assertSee($toggle, false);

        AdminUser::whereKey($actor->id)->update(['role' => 'support']);
        $this->assertTrue($actor->isSuperAdmin());
        $this->assertFalse($actor->fresh()->isSuperAdmin());
        $this->actingAs($actor, 'admin')->get($index)->assertOk()
            ->assertSee('row@example.test')
            ->assertDontSee('id="create-franchise"', false)
            ->assertDontSee($toggle, false);
    }
}
