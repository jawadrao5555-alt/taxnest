<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Fiscal clients must receive machine-readable errors even with a bare Accept header.
        // Scope by path before routing so malformed references and throttled calls are covered.
        $connectApi = $request->is('api/connect/v1', 'api/connect/v1/*');
        if ($connectApi) {
            $request->headers->set('Accept', 'application/json');
        }
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        // The Connect overview can contain tenant selectors in its URL.
        $privateOverview = $request->routeIs('saas.admin.connect-overview');
        $privateResponse = $privateOverview || $connectApi || $request->routeIs('connect.admin.credential', 'connect.admin.service-credential', 'connect.lab-setup.*',
            'connect.developer.*', 'admin.connect.*', '*.connect.purchase.*', 'franchise.connect.*',
            'connect.branding.*', 'connect.receipt-brand.*', 'connect.reseller.*', '*.connect.domains.*', '*.connect.branding.*');
        $response->headers->set('Referrer-Policy', ($privateResponse || $response->headers->get('Referrer-Policy') === 'no-referrer') ? 'no-referrer' : 'strict-origin-when-cross-origin');

        $contentType = $response->headers->get('Content-Type', '');
        if ($privateResponse || str_contains($contentType, 'text/html')) {
            $response->headers->set('Cache-Control', ($privateResponse ? 'private, ' : '').'no-cache, no-store, must-revalidate');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
        }

        if (app()->environment('production')) {
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
            if (! $response->headers->has('Content-Security-Policy') || ! $request->routeIs('connect.fiscal.pra-receipt', 'connect.fiscal.di-receipt', 'connect.fiscal.ims-receipt', 'connect.fiscal.domain-receipt')) {
                $response->headers->set('Content-Security-Policy',
                    "default-src 'self' https:; " .
                    "script-src 'self' 'unsafe-inline' 'unsafe-eval' https:; " .
                    "style-src 'self' 'unsafe-inline' https:; " .
                    "font-src 'self' https: data:; " .
                    "img-src 'self' data: blob: https:; " .
                    "connect-src 'self' https: wss:; " .
                    "frame-ancestors *"
                );
            }
        }

        return $response;
    }
}
