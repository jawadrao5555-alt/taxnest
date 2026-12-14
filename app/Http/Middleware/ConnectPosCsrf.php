<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/** The POS WebView exemption does not extend to browser-based Connect owner actions. */
class ConnectPosCsrf extends VerifyCsrfToken
{
    protected $addHttpCookie = false;

    public function handle($request, Closure $next)
    {
        return $request->is('pos/connect', 'pos/connect/*')
            ? parent::handle($request, $next) : $next($request);
    }

    public function getExcludedPaths(): array
    {
        return [];
    }
}
