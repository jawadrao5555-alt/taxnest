<?php

// ── Float→JSON precision must match on web AND CLI ────────────────────────
// The live host ships serialize_precision=100 in the *CLI* php.ini while the
// web SAPI uses -1. json_encode then turns 360.81 into
// 360.81000000000000227373675443232059478759765625 in anything a queue worker
// or artisan command sends. FBR's DI API divides salesTaxApplicable by
// valueSalesExcludingST to check the declared rate; with those trailing digits
// it lands on 18.001164% instead of 18% and rejects the line with
// "[0077] Valid SRO/Schedule No. is mandatory where rate is not 18%".
// The very same invoice submitted from the browser passes, which is what made
// this look like bad invoice data instead of a serialisation setting.
// -1 = shortest round-trip representation, i.e. exactly what the browser sends.
ini_set('serialize_precision', '-1');

use App\Support\DatabaseDown;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/website-clients.php',
            __DIR__.'/../routes/upcoming-products.php',
            __DIR__.'/../routes/connect-developer.php',
        ],
        api: __DIR__.'/../routes/dastak.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Keep pasted TSV/CSV edge delimiters for strict import validation.
        $middleware->trimStrings(except: [fn ($request) => $request->is('health/lab/transfer')]);

        // Cloudflare in front of the origin: restore the real visitor IP from
        // CF-Connecting-IP (only when the peer is a genuine CF edge, or the
        // host's remoteip layer already restored it — spoof-safe either way).
        // Must run BEFORE TrustProxies / everything else.
        $middleware->prepend(\App\Http\Middleware\TrustCloudflare::class);
        $middleware->prepend(\App\Http\Middleware\ConnectPrivateReceiptIngress::class);
        // Trust proxies for PROTO only — deliberately NOT X-Forwarded-For/
        // Host/Port/Prefix. Client IP must come from REMOTE_ADDR alone
        // (TrustCloudflare sets it for Cloudflare traffic), and host/port/
        // prefix always derive from the real Host header / connection, so a
        // direct-origin caller cannot poison ip(), generated absolute URLs,
        // or signed URLs with forged forwarded headers. TrustCloudflare
        // additionally strips X-Forwarded-Proto from public non-Cloudflare
        // peers, so proto trust effectively covers only Cloudflare and the
        // local dev preview proxy (which needs it for secure cookies).
        $middleware->trustProxies(at: '*', headers:
            \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        );
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        // Cookie-session POS panel is CSRF-exempt (WebView/Kotlin). This
        // rejects browser-labelled cross-site writes; missing headers pass.
        $middleware->append(\App\Http\Middleware\RejectCrossSitePosWrites::class);
        // Slow-request telemetry: near-zero overhead on fast requests; logs
        // >2s requests to storage/logs/slow-requests-*.log in terminate().
        $middleware->append(\App\Http\Middleware\SlowRequestLogger::class);
        $middleware->preventRequestForgery(except: [
            'pos/*',
            'api/agent/*',
            'api/rider-app/*',
            'api/caller-app/*',
            'api/di/*',            // DI invoice push API (Task 1231) — stateless Bearer-key JSON
            'api/live-ops/*',      // Live Ops runner API — X-Live-Ops-Token (Actions only)

            'webhooks/whatsapp/*', // Meta WA Cloud API status callbacks
            'bio-sync/*/iclock/*', // Biometric device ADMS push (no browser session)
            'iclock/*',            // Root ADMS push for domain-only firmware (K50/K40 — SN-identified)
        ]);
        $middleware->alias([
            'company' => \App\Http\Middleware\CompanyIsolation::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'rate_limit_company' => \App\Http\Middleware\RateLimitByCompany::class,
            'pos.auth' => \App\Http\Middleware\PosAuth::class,
            'fbrpos.auth' => \App\Http\Middleware\FbrPosAuth::class,
            // Healthcare ERP panel (Task 1547) — panel gate, module gate, capability gate.
            'health.auth' => \App\Http\Middleware\HealthAuth::class,
            'health.module' => \App\Http\Middleware\HealthModuleEnabled::class,
            'health.can' => \App\Http\Middleware\HealthCan::class,
            'admin.auth' => \App\Http\Middleware\AdminAuth::class,
            'agent.auth' => \App\Http\Middleware\AgentAuth::class,
            'agent.core.enabled' => \App\Http\Middleware\AgentCoreEnabled::class,
            'di.api' => \App\Http\Middleware\DiApiAuth::class,
            'franchise.auth' => \App\Http\Middleware\FranchiseAuth::class,
            'agent.portal.auth' => \App\Http\Middleware\AgentPortalAuth::class,
            'plan.limit' => \App\Http\Middleware\CheckPlanLimit::class,
            'company.approval' => \App\Http\Middleware\CheckCompanyApproval::class,
            'restaurant.only' => \App\Http\Middleware\RestaurantOnly::class,
            'feature' => \App\Http\Middleware\FeatureEnabled::class,
        ]);

        $middleware->web(prepend: [
            \App\Http\Middleware\PublicDomainTrial::class,
            \App\Http\Middleware\DesktopCounterSession::class,
        ]);

        // VIEW-ONLY "View as Company" enforcement. Must sit on the web group (runs
        // AFTER StartSession) — a global append would run before sessions boot and
        // silently no-op.
        $middleware->web(append: [
            \App\Http\Middleware\ConnectPosCsrf::class,
            \App\Http\Middleware\RestoreSessionBoundary::class,
            \App\Http\Middleware\CanonicalGuestEntry::class,
            \App\Http\Middleware\CompanySessionGeneration::class,
            \App\Http\Middleware\ReadOnlyImpersonation::class,
            \App\Http\Middleware\LogImpersonatedWrites::class,
            // Consultant "switch into client": re-validates client consent on
            // every request while the switch flag is set; forces exit when the
            // link is revoked mid-session. Same StartSession constraint as above.
            \App\Http\Middleware\ConsultantSwitchGuard::class,
            \App\Http\Middleware\TwoStepWebSession::class,
            \App\Http\Middleware\SetPosLocale::class,
            // "NEW" nishan ki yaadasht (ZFC, 1 Sep 2026): jis page par naya switch
            // baitha hai woh khulte hi us feature ka nishan khamosh. Cookie likhta
            // hai, is liye EncryptCookies/AddQueuedCookiesToResponse ke baad — yani
            // web group par, global append par nahi.
            \App\Http\Middleware\MarkNewFeaturesSeen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_key', 'sandbox_token', 'production_token', 'fbr_pos_token', 'fbr_access_code', 'developer_code', 'developer_email', 'workspace_id']);
        // ── DB unreachable (shared-host MySQL blips) → friendly fail-fast page ──
        // ONLY connection failures are intercepted (DatabaseDown gate); every
        // ordinary query error returns null here and keeps default handling.
        // The db-down view is fully self-contained — NO auth()/session/DB calls
        // (the DB is down while it renders). 503 + Retry-After so clients and
        // crawlers treat it as temporary.
        //
        // Deploy-window exception (Task 736): the 15 Aug 2026 ~04:49 UTC "503
        // burst" during a deploy was THIS renderable (content-negotiated
        // 2037B HTML / 603B JSON bodies in the access log — a maintenance 503
        // serves one uniform body), fired when a concurrent recovery briefly
        // broke the DB config while the deploy lock was held. If a deploy is
        // in progress (lock at ~/.taxnest-deploy.lock held by flock), browsers
        // get the friendly 200 "Updating…" page instead of a 503. JSON/API
        // clients keep the honest 503 (desktop agents must never mistake a
        // down window for success).
        $deployInProgress = function (): bool {
            $lockFile = dirname(base_path()) . '/.taxnest-deploy.lock';
            if (! is_file($lockFile)) {
                return false;
            }
            $fh = @fopen($lockFile, 'r');
            if (! $fh) {
                return false;
            }
            $free = flock($fh, LOCK_SH | LOCK_NB); // deploy scripts hold LOCK_EX
            if ($free) {
                flock($fh, LOCK_UN);
            }
            fclose($fh);
            return ! $free;
        };
        $dbDownResponse = function (\Throwable $e, $request) use ($deployInProgress) {
            if (! DatabaseDown::isConnectionFailure($e)) {
                return null;
            }
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => __('pos.db_down_title') . ' — ' . __('pos.db_down_body'),
                    'db_down' => true,
                ], 503, ['Retry-After' => '15']);
            }
            if ($deployInProgress()) {
                return response()->view('errors.deploying', [], 200, ['Refresh' => '4']);
            }
            return response()->view('errors.db-down', [], 503, ['Retry-After' => '15']);
        };
        $exceptions->renderable(fn (QueryException $e, $request) => $dbDownResponse($e, $request));
        $exceptions->renderable(fn (\PDOException $e, $request) => $dbDownResponse($e, $request));

        $exceptions->renderable(function (NotFoundHttpException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Resource not found.'], 404);
            }

            $previous = $e->getPrevious();
            $modelName = 'Page';
            if ($previous instanceof ModelNotFoundException) {
                $model = class_basename($previous->getModel());
                $modelName = match($model) {
                    'Invoice' => 'Invoice',
                    'Product' => 'Product',
                    'Company' => 'Company',
                    'Branch' => 'Branch',
                    'CustomerProfile' => 'Customer Profile',
                    default => $model,
                };
            }

            $message = "{$modelName} not found or has been deleted.";
            $path = $request->path();

            // Keep each panel isolated — a POS / FBR-POS / admin not-found must never
            // dump the user onto the Digital Invoice dashboard (cross-panel leak when
            // multiple guards share one session). Redirect within the active panel.
            if (str_starts_with($path, 'pos/') || $path === 'pos') {
                return redirect(auth('pos')->check() ? '/pos/dashboard' : '/pos/login')->with('error', $message);
            }
            if (str_starts_with($path, 'fbr-pos/') || $path === 'fbr-pos') {
                return redirect(auth('fbrpos')->check() ? '/fbr-pos/dashboard' : '/fbr-pos/login')->with('error', $message);
            }
            if ($vertical = \App\Support\NestErps::verticalForPath($path)) {
                $guard = \App\Support\NestErps::guardFor($vertical);
                $destination = auth($guard)->check() ? 'dashboard_path' : 'login_path';

                return redirect(\App\Support\NestErps::verticalValue($vertical, $destination))->with('error', $message);
            }
            if (str_starts_with($path, 'admin/') || $path === 'admin') {
                return redirect(auth('admin')->check() ? '/admin/dashboard' : '/admin/login')->with('error', $message);
            }

            $redirectTo = auth()->check() ? '/dashboard' : '/';
            return redirect($redirectTo)->with('error', $message);
        });

        $exceptions->renderable(function (MethodNotAllowedHttpException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Method not allowed.'], 405);
            }

            $redirectTo = auth()->check() ? '/dashboard' : '/';
            return redirect($redirectTo)->with('error', 'This page cannot be accessed directly.');
        });

        // CSRF token failures (419 "Page Expired"). Laravel's prepareException()
        // converts the underlying TokenMismatchException into a generic HttpException(419)
        // BEFORE the render callbacks run, so a callback type-hinted on
        // TokenMismatchException never fires — we must catch the HttpException and gate on
        // the 419 status here. Anything that is not a 419 is passed through untouched
        // (return null → the framework's default handling / other callbacks take over).
        $exceptions->renderable(function (HttpException $e, $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }

            if ($request->expectsJson()) {
                return response()->json(['error' => 'Session expired. Please refresh and try again.'], 419);
            }

            $path = $request->path();
            if (str_starts_with($path, 'admin/') || str_starts_with($path, 'admin')) {
                if (auth('admin')->check()) {
                    return redirect()->back()->with('error', 'Your session expired. Please try again.');
                }
                return redirect('/admin/login')->with('error', 'Session expired. Please log in again.');
            }
            if (str_starts_with($path, 'pos/') || str_starts_with($path, 'pos')) {
                if (auth('pos')->check()) {
                    return redirect()->back()->with('error', 'Your session expired. Please try again.');
                }
                return redirect('/pos/login')->with('error', 'Session expired. Please log in again.');
            }
            if (str_starts_with($path, 'fbr-pos/') || str_starts_with($path, 'fbr-pos')) {
                if (auth('fbrpos')->check()) {
                    return redirect()->back()->with('error', 'Your session expired. Please try again.');
                }
                return redirect('/fbr-pos/login')->with('error', 'Session expired. Please log in again.');
            }
            if (str_starts_with($path, 'health/') || str_starts_with($path, 'health')) {
                if (auth('health')->check()) {
                    return redirect()->back()->with('error', 'Your session expired. Please try again.');
                }
                return redirect('/health/login')->with('error', 'Session expired. Please log in again.');
            }

            if (\App\Support\NestErps::verticalForPath($path) === \App\Support\NestErps::SCHOOL) {
                if (auth(\App\Support\SchoolErpPanel::GUARD)->check()) {
                    return redirect()->back()->with('error', 'Your session expired. Please try again.');
                }

                return redirect(\App\Support\SchoolErpPanel::LOGIN_PATH)->with('error', 'Session expired. Please log in again.');
            }

            if (auth()->check()) {
                return redirect()->back()->with('error', 'Your session expired. Please try again.');
            }
            return redirect('/login')->with('error', 'Session expired. Please log in again.');
        });
    })->create();
