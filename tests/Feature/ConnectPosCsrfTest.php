<?php

namespace Tests\Feature;

use App\Http\Middleware\ConnectPosCsrf;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ConnectPosCsrfTest extends TestCase
{
    public function test_owner_actions_require_a_session_token_even_with_the_native_webview_exemption(): void
    {
        // Exercise the same middleware with the browser's real token rules in PHPUnit.
        $this->app->instance(ConnectPosCsrf::class, new class($this->app, $this->app->make(Encrypter::class)) extends ConnectPosCsrf {
            protected function runningUnitTests() { return false; }
        });
        Route::middleware('web')->post('pos/connect/qa-token-only', fn () => response()->noContent());
        Route::middleware('web')->post('pos/qa-existing-webview', fn () => response()->noContent());
        $token = str_repeat('q', 40);
        $this->withSession(['_token' => $token])->postJson('/pos/connect/qa-token-only')->assertStatus(419);
        $this->postJson('/pos/connect/qa-token-only', ['_token' => str_repeat('z', 40)])->assertStatus(419);
        $this->withSession(['_token' => $token])->postJson('/pos/connect/qa-token-only', [], ['X-CSRF-TOKEN' => $token])->assertNoContent();
        $this->postJson('/pos/qa-existing-webview')->assertNoContent();
        foreach (['/pos/connect/billing/quotes/'.'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'.'/proof', '/pos/connect/receipt-branding', '/pos/connect/branches/1/domains'] as $path) {
            $this->assertContains(ConnectPosCsrf::class, $this->app['router']->gatherRouteMiddleware(
                $this->app['router']->getRoutes()->match(Request::create($path,'POST'))));
        }
    }
}
