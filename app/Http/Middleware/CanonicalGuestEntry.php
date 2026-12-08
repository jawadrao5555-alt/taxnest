<?php

namespace App\Http\Middleware;

use App\Support\TaxNestDownloads;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CanonicalGuestEntry
{
    private const PATHS = [
        '/login', '/register', '/admin/login',
        '/pos/login', '/pos/register', '/fbr-pos/login', '/fbr-pos/register',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();

        // Keep signed or parameterized links, existing sessions and app WebViews
        // on their current origin while the compatibility bridge is still active.
        if (!$request->isMethod('GET')
            || !in_array($path, self::PATHS, true)
            || !TaxNestDownloads::isAlias()
            || $request->header('Sec-Fetch-Mode') !== 'navigate'
            || $request->header('Sec-Fetch-Dest') !== 'document'
            || $request->server('QUERY_STRING', '') !== ''
            || preg_match('/NestPOSDesktop|Electron\/|;\s*wv\)|\bVersion\/4\.0\b/i', $request->userAgent() ?? '')
        ) {
            return $next($request);
        }

        foreach (['web', 'admin', 'pos', 'fbrpos'] as $guard) {
            if (Auth::guard($guard)->check()) {
                return $next($request);
            }
        }

        return redirect()->away('https://taxnest.pk'.$path, 302, ['Cache-Control' => 'no-store, private']);
    }
}
