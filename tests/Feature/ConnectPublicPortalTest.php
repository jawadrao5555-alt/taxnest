<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ConnectPublicPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_find_public_docs_in_production_without_opening_the_old_preview(): void
    {
        $this->app->instance('env', 'production');
        config(['connect-developer.preview' => true, 'connect-developer.production_management' => false]);

        $this->get('/')->assertOk()->assertSee(route('connect.public.index'));
        $this->get('/connect')->assertOk()->assertSee('Developer Portal')->assertSee('DEMO-001')
            ->assertSee('Production key management is not open')
            ->assertDontSee('Lab IMS owner workspace');
        $this->get(route('connect.public.readonly-client'))->assertOk()->assertDownload('production-readonly.mjs')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['/connect/developer', '/connect/developer/external'] as $legacy) {
            // The production HTML handler redirects missing legacy pages to
            // the public home; its JSON response must still deny as not found.
            $this->get($legacy)->assertRedirect('/');
            $this->getJson($legacy)->assertNotFound()->assertExactJson(['error' => 'Resource not found.']);
        }
        $this->assertGuest('admin');
        $this->assertDatabaseCount('connect_public_access_requests', 0);
    }

    public function test_public_request_is_bounded_idempotent_and_does_not_issue_credentials(): void
    {
        Http::fake();
        $input = ['email' => 'Example@sample.test', 'service' => 'fbr_pos', 'consent' => '1'];
        $this->post('/connect/access-requests', $input + ['status' => 'reviewed', 'company_id' => 45])
            ->assertRedirect(route('connect.public.index').'#request')->assertStatus(303);
        $this->get('/connect')->assertSee('No production access was issued. If this was your first request');
        $this->post('/connect/access-requests', ['email' => 'example@sample.test'] + $input)
            ->assertRedirect(route('connect.public.index').'#request')->assertStatus(303);
        $this->post('/connect/access-requests', ['service' => 'other'] + $input)->assertSessionHasErrors('service');
        $this->post('/connect/access-requests', ['consent' => '0'] + $input)->assertSessionHasErrors('consent');

        $this->assertDatabaseHas('connect_public_access_requests', [
            'email' => 'example@sample.test', 'service' => 'fbr_pos', 'status' => 'pending', 'reviewed_by' => null,
        ]);
        $this->assertDatabaseCount('connect_public_access_requests', 1);
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
        $this->get('/connect')->assertDontSee('example@sample.test');
    }

    public function test_super_admin_can_review_interest_without_changing_production_access(): void
    {
        $this->app->instance('env', 'production');
        config(['connect-developer.production_management' => false, 'taxnest-connect.enabled' => false]);
        $queue = '/admin/connect/access-requests';
        $review = $queue.'/1/reviewed';
        $this->get($queue)->assertRedirect('/admin/login');
        // Setting the application environment to production enables normal
        // CSRF checks. Prove the protected handler's role denial separately.
        $csrf = str_repeat('x', 40);
        $this->withSession(['_token' => $csrf])->post('/connect/access-requests', [
            '_token' => $csrf, 'email' => 'sample@example.test', 'service' => 'fbr_di', 'consent' => '1',
        ])->assertStatus(303);
        $this->actingAs($this->admin('admin'), 'admin')->get($queue)->assertForbidden()
            ->assertDontSee('sample@example.test');
        $this->withSession(['_token' => $csrf])->post($review, ['_token' => $csrf])->assertForbidden();
        $this->assertDatabaseHas('connect_public_access_requests', [
            'id' => 1, 'status' => 'pending', 'reviewed_by' => null,
        ]);
        $owner = $this->admin('super_admin');
        $this->actingAs($owner, 'admin')->get('/admin/taxnest-connect?company=98765&branch=435')
            ->assertOk()->assertSee('Production key management is off')
            ->assertSee(route('connect.public.admin.queue'));
        $private = $this->get($queue)->assertOk()->assertSee('sample@example.test');
        $this->assertStringContainsString('no-store', $private->headers->get('Cache-Control'));
        $this->withSession(['_token' => $csrf])->post($review, ['_token' => $csrf])
            ->assertRedirect($queue)->assertStatus(303);
        $this->withSession(['_token' => $csrf])->post($queue.'/1/declined', ['_token' => $csrf])->assertStatus(409);
        $this->assertDatabaseHas('connect_public_access_requests', ['id' => 1, 'status' => 'reviewed', 'reviewed_by' => $owner->id]);
        $this->assertDatabaseCount('connect_api_grants', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->withSession(['impersonation' => true])->get($queue)->assertForbidden();
    }

    public function test_repeat_after_decline_uses_the_same_neutral_guest_confirmation(): void
    {
        $request = ['email' => 'guest@example.test', 'service' => 'pra_eims', 'consent' => '1'];
        $this->post('/connect/access-requests', $request)->assertStatus(303);
        $notice = 'No production access was issued. If this was your first request';
        $this->get('/connect')->assertSee($notice);
        $admin = $this->admin('super_admin');
        $this->actingAs($admin, 'admin')->post('/admin/connect/access-requests/1/declined')->assertStatus(303);
        auth('admin')->logout();

        $this->post('/connect/access-requests', $request)->assertStatus(303);
        $this->get('/connect')->assertSee($notice)->assertDontSee($request['email'])
            ->assertDontSee('Declined');
        $this->assertDatabaseCount('connect_public_access_requests', 1);
        $this->assertDatabaseHas('connect_public_access_requests', [
            'email' => $request['email'], 'status' => 'declined', 'reviewed_by' => $admin->id,
        ]);
    }

    private function admin(string $role): AdminUser
    {
        return AdminUser::create([
            'name' => 'Synthetic reviewer', 'email' => $role.'-connect-public@example.test',
            'password' => 'synthetic-only-password', 'role' => $role,
        ]);
    }
}
