<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ConnectAdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/taxnest-connect';

    public function test_only_the_super_admin_guard_can_use_the_connect_overview(): void
    {
        $this->get(self::URL)->assertRedirect();
        config(['taxnest-connect.enabled' => true]);
        $this->actingAs($this->admin('admin'), 'admin')->get(self::URL)->assertForbidden();
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->withSession(['impersonation.readonly' => true])->get(self::URL)->assertForbidden();
    }

    public function test_overview_is_default_off_even_for_super_admin_and_cannot_mutate(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')->get(self::URL)->assertNotFound();
        config(['taxnest-connect.enabled' => true]);
        $this->post(self::URL)->assertStatus(405);
    }

    public function test_overview_handles_missing_foundation_without_leaking_data(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin');
        config(['taxnest-connect.enabled' => true]);
        $expectedMessage = Schema::hasTable('connect_api_grants') && Schema::hasTable('connect_invoice_inbox')
            ? 'Invoice inbox'
            : 'Connect foundation migrations are not available.';
        $response = $this->get(self::URL)->assertOk()->assertSee($expectedMessage)
            ->assertSee('Sandbox records only.')
            ->assertDontSee('token_hash')->assertDontSee('payload_encrypted')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->getJson(self::URL.'?branch=7')->assertUnprocessable()->assertJsonValidationErrors('company');
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create([
            'name' => 'Fictional Connect operator',
            'email' => $role.'-connect-overview@example.test',
            'password' => 'synthetic-only-password',
            'role' => $role,
        ]);
    }
}
