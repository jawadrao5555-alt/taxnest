<?php

namespace App\Http\Middleware;

use App\Services\BranchContextService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs outside EncryptCookies so it can bind the actual fresh Set-Cookie
 * ciphertext to the same enrolled login. No cookie grants access to a route.
 */
final class DesktopCounterSession
{
    private const SCOPE = 'desktop_counter_resume_scope';
    private const COOKIE = 'tn_counter_proof';

    public static function enroll(Request $request, array $scope): ?array
    {
        if (!$request->hasSession() || !$request->isSecure()) return null;
        $session = $request->session();
        $scope['selection'] = $session->get(BranchContextService::SESSION_KEY);
        $session->put(self::SCOPE, $scope);

        return ['name' => $session->getName(), 'key' => self::key($request, $scope)];
    }

    public static function matchesEnrollment(Request $request, array $scope, string $leaseId, string $proof): bool
    {
        if (!$request->isSecure() || !$request->hasSession() || !ctype_digit($leaseId)) return false;
        $session = $request->session();
        $scope['selection'] = $session->get(BranchContextService::SESSION_KEY);

        return $session->get(self::SCOPE) === $scope
            && (string) $session->get(auth('pos')->getName()) === $scope['user_id']
            && hash_equals(hash_hmac('sha256', 'renew:'.$leaseId, self::key($request, $scope)), $proof);
    }

    private static function key(Request $request, array $scope): string
    {
        return hash_hmac('sha256', json_encode([
            'desktop-counter-resume-v1', $request->session()->getId(), $scope,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->hasSession() || !$request->isSecure()) return $response;
        $session = $request->session();
        $scope = $session->get(self::SCOPE);
        if (!is_array($scope) || empty($scope['device_id']) || empty($scope['user_id'])
            || (string) $session->get(auth('pos')->getName()) !== (string) $scope['user_id']
            || $session->get(BranchContextService::SESSION_KEY) !== ($scope['selection'] ?? null)
            || in_array($response->getStatusCode(), [401, 403, 419], true)) {
            return $response;
        }

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== $session->getName() || !$cookie->isHttpOnly()
                || !$cookie->getValue() || $cookie->getExpiresTime() <= time()) continue;
            $proof = hash_hmac('sha256', $cookie->getValue(), self::key($request, $scope));
            $response->headers->setCookie(new Cookie(
                self::COOKIE, $proof, $cookie->getExpiresTime(), $cookie->getPath(),
                $cookie->getDomain(), true, true, false, 'strict'
            ));
        }
        return $response;
    }
}
