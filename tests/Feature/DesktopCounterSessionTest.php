<?php

namespace Tests\Feature;

use App\Http\Middleware\DesktopCounterSession;
use App\Services\BranchContextService;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Tests\TestCase;

class DesktopCounterSessionTest extends TestCase
{
    public function test_renewal_proof_is_bound_to_original_login_lease_and_exact_scope(): void
    {
        $request = Request::create('https://counter.invalid/pos/desktop/local-core-scope');
        $session = app('session.store');
        $request->setLaravelSession($session);
        $session->put(auth('pos')->getName(), 3);
        foreach (['0', '4'] as $branch) {
            $scope = ['company_id'=>'1', 'branch_id'=>$branch, 'device_id'=>'pc', 'user_id'=>'3'];
            $binding = DesktopCounterSession::enroll($request, $scope);
            $proof = hash_hmac('sha256', 'renew:17', $binding['key']);
            $this->assertTrue(DesktopCounterSession::matchesEnrollment($request, $scope, '17', $proof));
            foreach (array_keys($scope) as $key) {
                $this->assertFalse(DesktopCounterSession::matchesEnrollment($request, [$key=>'wrong'] + $scope, '17', $proof));
            }
            $this->assertFalse(DesktopCounterSession::matchesEnrollment($request, $scope, '18', $proof));
            $session->migrate();
            $this->assertFalse(DesktopCounterSession::matchesEnrollment($request, $scope, '17', $proof));
        }
    }

    public function test_only_the_original_enrolled_session_can_refresh_the_counter_proof(): void
    {
        config(['session.driver' => 'array', 'session.expire_on_close' => false, 'session.http_only' => true]);
        $jar = [];
        $binding = null;
        $guard = auth('pos')->getName();
        $round = function (string $action) use (&$jar, &$binding, $guard): bool {
            $request = Request::create('https://counter.invalid/pos/invoice/create', 'GET', [], $jar);
            $start = app(StartSession::class);
            $encrypt = app(EncryptCookies::class);
            $previous = $jar[config('session.cookie')] ?? null;
            // Bind by reference outside the arrow callbacks. Each arrow would
            // otherwise give the inner closure its own copy of $binding.
            $handle = function ($request) use ($action, &$binding, $guard) {
                $session = $request->session();
                if ($action === 'enroll') {
                    $session->put($guard, 3);
                    $session->put(BranchContextService::SESSION_KEY, 2);
                    $binding = DesktopCounterSession::enroll($request, [
                        'company_id' => '1', 'branch_id' => '2', 'user_id' => '3', 'device_id' => 'fixture-pc',
                    ]);
                }
                if ($action === 'switch') $session->put($guard, 4);
                if ($action === 'branch') $session->put(BranchContextService::SESSION_KEY, 5);
                if ($action === 'rotate-login') $session->regenerate();
                if ($action === 'logout') $session->invalidate();
                return response('fixture', $action === 'revoked' ? 403 : 200);
            };
            $response = (new DesktopCounterSession)->handle($request, fn ($request) =>
                $encrypt->handle($request, fn ($request) => $start->handle($request, $handle))
            );
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getName() === 'tn_counter_proof') {
                    $this->assertTrue($cookie->isHttpOnly() && $cookie->isSecure());
                }
                $jar[$cookie->getName()] = $cookie->getValue();
            }
            $this->assertTrue(is_array($binding), 'The original HTTPS enrollment must supply the proof binding.');
            $encrypted = $jar[config('session.cookie')];
            $this->assertTrue($previous !== $encrypted, 'A fresh Laravel response rotates the ciphertext.');
            return $binding && isset($jar['tn_counter_proof']) &&
                hash_equals(hash_hmac('sha256', $encrypted, $binding['key']), $jar['tn_counter_proof']);
        };

        foreach (['rotate-login', 'switch', 'branch', 'revoked', 'logout'] as $case) {
            $this->assertTrue($round('enroll'), 'Original login');
            $this->assertTrue($round('ordinary'), 'Same login with fresh ciphertext');
            $this->assertFalse($round($case), $case);
        }
    }
}
