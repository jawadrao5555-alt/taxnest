<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ConnectDeveloperPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_defaults_to_unavailable_even_for_signed_in_user(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/connect/developer')
            ->assertNotFound();
    }

    public function test_enabled_preview_rejects_guest_and_uses_no_store_for_signed_in_user(): void
    {
        config(['connect-developer.preview' => true]);

        $this->get('/connect/developer')->assertForbidden();

        $response = $this->actingAs(User::factory()->create())
            ->get('/connect/developer')
            ->assertOk()
            ->assertSee('Sandbox contract preview only.')
            ->assertSee('GET /api/connect/v1/capabilities')
            ->assertSee('X-Connect-Mode: intake-only')
            ->assertSee('X-Connect-Mode: ims-preview')
            ->assertSee('POST /api/connect/v1/invoices')
            ->assertSee('GET /api/connect/v1/invoices/{reference}')
            ->assertSee('GET /api/connect/v1/invoices/recovery')
            ->assertSee('X-Connect-External-Invoice-Id')
            ->assertSee('external_invoice_recovery_supported: true')
            ->assertSee('it does not submit or retry an invoice.')
            ->assertSee('DEMO-INV-0001')
            ->assertSee('"fiscal_number": null')
            ->assertDontSee('tn_sandbox_');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_production_is_unavailable_even_if_preview_switch_is_on(): void
    {
        config(['connect-developer.preview' => true]);
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->actingAs(User::factory()->create())
                ->getJson('/connect/developer')
                ->assertNotFound();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }
}
