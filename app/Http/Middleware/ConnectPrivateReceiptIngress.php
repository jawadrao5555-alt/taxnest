<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A private HTTPS origin can serve the platform UI or a single machine-only receipt path per merchant host. */
final class ConnectPrivateReceiptIngress
{
    private const PATH = '#\A/api/connect/v1/(?:fbr_pos|fbr_di|pra_eims)/custom-domain/receipt\z#D';

    public function handle(Request $request, Closure $next): Response
    {
        $reads = config('taxnest-connect-domains.receipts_enabled') === true;
        $dedicated = config('taxnest-connect-private-ingress.enabled') === true;
        if (! app()->environment('local', 'testing', 'staging') ||
            (! $dedicated && ! (app()->environment('staging') && $reads))) {
            return $next($request);
        }

        // SSL_TLS_SNI and HTTPS must be written by the web server after TLS termination.
        // Never fall back to SERVER_NAME, X-Forwarded-Host, X-Forwarded-Proto, or a request header.
        $hosts = $request->headers->all('host');
        $sni = strtolower((string) $request->server->get('SSL_TLS_SNI'));
        $tls = strtolower((string) $request->server->get('HTTPS'));
        $base = parse_url((string) config('app.url'));
        if (! is_array($base) || ($base['scheme'] ?? null) !== 'https' || ($base['port'] ?? 443) !== 443
            || isset($base['user']) || isset($base['pass']) || isset($base['query']) || isset($base['fragment'])
            || ! in_array($base['path'] ?? '', ['', '/'], true) || ! $this->validDnsName($base['host'] ?? '')
            || count($hosts) !== 1 || ! in_array($tls, ['on', '1', 'true'], true)
            || ! preg_match('/\A([a-z0-9.-]+)(?::443)?\z/iD', $hosts[0], $parts)
            || ! $this->validDnsName($sni) || $sni !== strtolower($parts[1])) {
            return $this->deny();
        }

        // Prevent downstream consumers from trusting alternate authority, path, or scheme headers.
        foreach (['forwarded', 'x-forwarded-host', 'x-forwarded-port', 'x-forwarded-prefix', 'x-forwarded-proto',
                     'x-original-host', 'x-original-url', 'x-rewrite-url'] as $header) {
            $request->headers->remove($header);
        }
        if ($sni === strtolower($base['host'])) {
            return $next($request);
        }

        $target = (string) $request->server->get('REQUEST_URI');
        [$path] = explode('?', $target, 2);
        if (! $dedicated || ! $reads || config('taxnest-connect-domains.enabled') !== true || config('taxnest-connect.enabled') !== true
            || $request->getRealMethod() !== 'GET' || ! preg_match(self::PATH, $path)) {
            return $this->deny();
        }
        if ($target !== $path || (string) $request->server->get('QUERY_STRING') !== ''
            || $request->headers->has('cookie') || $request->cookies->count()
            || $request->headers->has('x-http-method-override') || $request->headers->has('transfer-encoding')
            || (string) $request->headers->get('content-length', '0') !== '0' || $request->getContent() !== '') {
            return $this->deny(400);
        }
        $auth = $request->headers->all('authorization');
        if (count($auth) !== 1 || strlen($auth[0]) > 4096 || ! preg_match('/\ABearer tn_receipt_[A-Za-z0-9+\/=]+\z/D', $auth[0])) {
            return $this->deny(401);
        }

        $request->headers->set('Accept', 'application/json');
        $response = $next($request);
        // Keep accidental fallback routes, redirects, session cookies and debug pages off custom names.
        if (! $request->routeIs('connect.fiscal.domain-receipt') || $response->isRedirection()
            || $response->headers->has('Location') || $response->headers->has('Set-Cookie')
            || $response->headers->getCookies() !== []) {
            return $this->deny();
        }
        if (! $response->isSuccessful()) {
            $status = $response->getStatusCode();
            return $this->deny(in_array($status, [400, 401, 403, 404, 409, 422, 429, 503], true) ? $status : 503);
        }
        if ($response->getStatusCode() !== 200 || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            || ! str_contains((string) $response->headers->get('Content-Security-Policy'), "default-src 'none'")) {
            return $this->deny();
        }

        return $response;
    }

    private function validDnsName(string $host): bool
    {
        return strlen($host) <= 253 && ! filter_var($host, FILTER_VALIDATE_IP)
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/iD', $host) === 1;
    }

    private function deny(int $status = 404): Response
    {
        return new Response('{"error":"Receipt request unavailable."}', $status, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Vary' => 'Host, Authorization',
        ]);
    }
}
