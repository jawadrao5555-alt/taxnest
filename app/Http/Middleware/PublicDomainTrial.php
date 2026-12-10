<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final class PublicDomainTrial
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getRealMethod(), ['GET', 'HEAD'], true)
            || $request->query->has('signature')
            || preg_match('/NestPOSDesktop|Electron\/|;\s*wv\)|\bVersion\/4\.0\b/i', $request->userAgent() ?? '')) {
            return $next($request);
        }

        $host = $request->getHost();
        if (! in_array($host, ['taxnest.com.pk', 'www.taxnest.com.pk', 'www.taxnest.pk'], true)) {
            return $next($request);
        }

        // Apache already handles both legacy homepages permanently.
        // Keep this trial independent of the bridge, app sessions and downloads.
        $uri = $request->getRequestUri();
        $path = explode('?', $uri, 2)[0];
        $wwwHome = $host === 'www.taxnest.pk' && $path === '/';
        if (! $wwwHome && ! preg_match('~^/(compare|product-guide|our-clients)/?$~D', $path)) {
            return $next($request);
        }

        return new RedirectResponse('https://taxnest.pk'.$uri, 302, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
