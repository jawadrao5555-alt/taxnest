<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminAuth;
use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AdminTestEmailRecipientTest extends TestCase
{
    use RefreshDatabase;

    private function signInAs(string $role = 'admin'): AdminUser
    {
        $admin = AdminUser::create([
            'name' => 'Test Administrator',
            'email' => 'admin@example.test',
            'password' => 'local-test-password',
            'role' => $role,
        ]);

        $this->withoutMiddleware(AdminAuth::class);
        $this->actingAs($admin, 'admin');
        Event::fake([MessageSent::class]);

        return $admin;
    }

    public function test_test_email_uses_the_requested_recipient_for_one_send(): void
    {
        $admin = $this->signInAs();

        $this->post(route('saas.admin.settings.test-email'), [
            'test_recipient' => 'diagnostics@example.test',
        ])->assertSessionHas('success');

        Event::assertDispatched(MessageSent::class, fn (MessageSent $event) =>
            $event->message->getTo()[0]->getAddress() === 'diagnostics@example.test'
        );
        $this->assertSame('admin@example.test', $admin->fresh()->email);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'Test email sent',
        ]);
    }

    public function test_blank_recipient_uses_the_admin_email(): void
    {
        $this->signInAs();

        $this->post(route('saas.admin.settings.test-email'), [
            'test_recipient' => '',
        ])->assertSessionHas('success');

        Event::assertDispatched(MessageSent::class, fn (MessageSent $event) =>
            $event->message->getTo()[0]->getAddress() === 'admin@example.test'
        );
    }

    public function test_invalid_recipient_is_rejected_before_sending(): void
    {
        $this->signInAs();

        $this->post(route('saas.admin.settings.test-email'), [
            'test_recipient' => 'one@example.test,two@example.test',
        ])->assertSessionHasErrors('test_recipient');

        Event::assertNotDispatched(MessageSent::class);
    }

    public function test_viewer_cannot_send_to_a_custom_recipient(): void
    {
        $this->signInAs('viewer');

        $this->post(route('saas.admin.settings.test-email'), [
            'test_recipient' => 'diagnostics@example.test',
        ])->assertForbidden();

        Event::assertNotDispatched(MessageSent::class);
    }
}
