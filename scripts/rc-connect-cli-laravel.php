<?php

/**
 * Test-only cross-process smoke. Run from a disposable checkout:
 *   bash scripts/rc-safe-run -- php scripts/rc-connect-cli-laravel.php
 * Do not expose this script as a web-root entry point.
 */

use App\Models\AdminUser;
use App\Models\Company;
use App\Services\TaxNestConnect\ApiGrant;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

if (getenv('RC_SAFE_RUN') !== '1' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
    || ! getenv('LD_PRELOAD') || ! getenv('APP_CONFIG_CACHE') || file_exists(getenv('APP_CONFIG_CACHE'))
    || ! getenv('APP_ROUTES_CACHE') || file_exists(getenv('APP_ROUTES_CACHE'))
    || ! getenv('APP_EVENTS_CACHE') || file_exists(getenv('APP_EVENTS_CACHE'))
    || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(403);
    exit(2);
}

function insist(bool $condition, string $step): void
{
    if (! $condition) {
        throw new RuntimeException($step);
    }
}

$root = dirname(__DIR__);
foreach (['.env', '.env.testing', '.env.local', '.env.production', '.env.backup'] as $name) {
    if (file_exists($root.'/'.$name) || is_link($root.'/'.$name)) {
        http_response_code(403);
        exit(2);
    }
}
require $root.'/vendor/autoload.php';

function fixtureApp(string $root, string $directory, bool $server): Illuminate\Foundation\Application
{
    $app = require $root.'/bootstrap/app.php';
    $app->useStoragePath($directory.'/storage');
    $app->make($server ? HttpKernel::class : ConsoleKernel::class)->bootstrap();
    insist($app->environment('testing'), 'testing environment');
    config([
        'app.debug' => false,
        'logging.default' => 'null',
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $directory.'/invoices.sqlite',
        'database.connections.sqlite.url' => null,
        'taxnest-connect.enabled' => true,
        'taxnest-connect.lab_ims_pilot' => false,
        'lab-ims.sandbox_enabled' => false,
        'lab-ims-vendor.fiscal.sandbox_enabled' => false,
    ]);
    DB::purge('sqlite');
    if ($server) {
        Http::preventStrayRequests();
    }

    return $app;
}

if (PHP_SAPI === 'cli-server') {
    $directory = (string) getenv('CONNECT_SOCKET_FIXTURE_DIR');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $allowedRoute = ($method === 'POST' && $uri === '/api/connect/v1/invoices')
        || ($method === 'GET' && preg_match(
            '~\A/api/connect/v1/(capabilities|invoices/(recovery|[0-9a-f-]{36}))\z~',
            $uri,
        ) === 1);
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
        || realpath($directory) !== $directory
        || ! str_starts_with($directory, sys_get_temp_dir().'/connect-cli-')
        || ! is_file($directory.'/invoices.sqlite') || ! $allowedRoute) {
        http_response_code(403);
        exit;
    }
    fixtureApp($root, $directory, true)->handleRequest(Request::capture());
    return;
}

insist(! getenv('CONNECT_SOCKET_FIXTURE_DIR'), 'fresh safe-run defaults');
$directory = sys_get_temp_dir().'/connect-cli-'.bin2hex(random_bytes(12));
umask(0077);
$server = null;
$step = 'initialize disposable database';

try {
    insist(mkdir($directory.'/storage/framework/views', 0700, true)
        && mkdir($directory.'/storage/logs', 0700)
        && touch($directory.'/invoices.sqlite'), $step);
    $app = fixtureApp($root, $directory, false);
    insist($app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]) === 0, $step);
    $company = Company::create([
        'name' => 'Synthetic Connect Socket Lab', 'ntn' => '9991701', 'product_type' => 'erps',
        'health_org_type' => 'lab', 'erps_vertical' => 'health',
        'status' => 'approved', 'company_status' => 'active',
    ]);
    $branch = DB::table('branches')->insertGetId([
        'company_id' => $company->id, 'name' => 'Synthetic socket branch',
        'code' => 'CS1', 'is_active' => true,
    ]);
    Auth::guard('admin')->setUser(AdminUser::create([
        'name' => 'Synthetic Socket Admin', 'email' => 'qa-connect-socket@example.test',
        'password' => 'fictional-only', 'role' => 'super_admin',
    ]));
    $change = fn (string $action) => $app->make(ApiGrant::class)
        ->change($company->id, $branch, 'sandbox', 'fbr_pos', $action);
    $token = $change('issue');
    $otherBranch = DB::table('branches')->insertGetId([
        'company_id' => $company->id, 'name' => 'Separate synthetic branch',
        'code' => 'CS2', 'is_active' => true,
    ]);
    $otherToken = $app->make(ApiGrant::class)->change($company->id, $otherBranch, 'sandbox', 'fbr_pos', 'issue');

    $step = 'start authenticated numeric-loopback listener';
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    insist(is_resource($socket), $step);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    insist(is_string($address) && preg_match('/\A127\.0\.0\.1:[0-9]+\z/', $address) === 1, $step);
    $origin = 'http://'.$address;
    $server = new Process([PHP_BINARY, '-S', $address, '-t', $directory, __FILE__], $root, [
        'CONNECT_SOCKET_FIXTURE_DIR' => $directory,
        'PHP_CLI_SERVER_WORKERS' => false,
    ]);
    $server->disableOutput();
    $server->start();

    // The fixture only performs requests to the freshly started numeric-loopback origin.
    $http = fn (string $value) => Http::withToken($value)->acceptJson()->withOptions([
        'allow_redirects' => false,
    ])->connectTimeout(1)->timeout(3)->withHeaders(['X-Connect-Mode' => 'intake-only']);
    $api = $origin.'/api/connect/v1';
    $ready = false;
    for ($attempt = 0; $attempt < 30 && $server->isRunning(); $attempt++) {
        try {
            $response = $http($token)->get($api.'/capabilities');
            $ready = $response->ok() && $response->json('fiscal_dispatch') === 'off'
                && $response->json('intake_only_ready') === true
                && $response->json('production_supported') === false;
            break;
        } catch (Illuminate\Http\Client\ConnectionException) {
            usleep(100000);
        }
    }
    insist($ready && $server->isRunning(), $step);

    $step = 'seed one fictional invoice through actual HTTP intake';
    $seed = $http($token)->post($api.'/invoices', [
        'external_invoice_id' => 'DEMO-SOCKET-PREFLIGHT',
        'issued_at' => now()->toIso8601String(),
        'currency' => 'PKR',
        'lines' => [['service_code' => 'SYNTHETIC-QA', 'quantity' => '1.000', 'unit_price' => '100.00',
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'line_total' => '100.00']],
        'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00',
        'invoice_total' => '100.00', 'received_amount' => '100.00', 'payment_method' => 'cash',
    ]);
    $known = $seed->json('reference');
    insist($seed->status() === 202 && is_string($known) && $seed->json('status') === 'received', $step);

    $cli = function (string $value, array $arguments) use ($root): Process {
        $process = new Process(['node', $root.'/examples/taxnest-connect-demo/demo.mjs', ...$arguments],
            $root, ['CONNECT_DEMO_SANDBOX_TOKEN' => $value], timeout: 15);
        $process->run();

        return $process;
    };
    $redacted = fn (array $receipt, string $reference): bool => $receipt === [
        'reference' => $reference, 'status' => 'received', 'reported' => false,
        'central_verification' => 'unknown', 'has_fiscal_number' => false, 'has_qr_payload' => false,
    ];

    $step = 'run Agent Local API relay against isolated Laravel';
    $agent = new Process(['node', $root.'/scripts/rc-connect-local-relay.cjs', $origin], $root,
        ['CONNECT_LOCAL_QA_TOKEN' => $token], timeout: 15);
    $agent->run();
    insist($agent->isSuccessful() && trim($agent->getOutput()) === 'LOCAL RELAY PASS', $step);
    insist(DB::table('connect_invoice_inbox')->where('dispatch_intended', false)->count() === 2
        && DB::table('connect_ims_links')->count() === 0 && DB::table('fbr_pos_transactions')->count() === 0, $step);
    fwrite(STDOUT, "Agent Local API to isolated Laravel passed: exact replay, changed conflict, original recovery, zero fiscal dispatch.\n");
    $step = 'run one CLI submission with built-in exact-payload replay';
    $id = 'DEMO-SOCKET-CLI';
    $submit = $cli($token, ['--local-sandbox', $origin, $id, $known]);
    insist($submit->isSuccessful() && ! str_contains($submit->getOutput().$submit->getErrorOutput(), $token), $step);
    $receipt = json_decode($submit->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $reference = $receipt['reference'] ?? null;
    insist(is_string($reference) && $reference !== $known && $redacted($receipt, $reference), $step);

    $step = 'keep original reference and external-ID lookup isolated by branch';
    insist($http($otherToken)->get($api.'/invoices/'.$reference)->status() === 404
        && $http($otherToken)->withHeaders(['X-Connect-External-Invoice-Id' => $id])
            ->get($api.'/invoices/recovery')->status() === 404, $step);

    $step = 'rotate key, deny previous key, recover unchanged reference through CLI';
    $rotated = $change('rotate');
    insist($rotated !== $token, $step);
    $args = ['--local-recover', $origin, $id, $reference];
    $old = $cli($token, $args);
    insist($old->getExitCode() === 1 && trim($old->getOutput()) === ''
        && ! str_contains($old->getErrorOutput(), $token)
        && $http($token)->get($api.'/capabilities')->status() === 401, $step);
    $same = $cli($rotated, $args);
    insist($same->isSuccessful() && ! str_contains($same->getOutput().$same->getErrorOutput(), $rotated)
        && json_decode($same->getOutput(), true, flags: JSON_THROW_ON_ERROR) === $receipt, $step);

    $step = 'revoke key and confirm no additional invoice or fiscal dispatch';
    $change('revoke');
    $revoked = $cli($rotated, $args);
    insist($revoked->getExitCode() === 1 && trim($revoked->getOutput()) === ''
        && ! str_contains($revoked->getErrorOutput(), $rotated)
        && $http($rotated)->get($api.'/capabilities')->status() === 401, $step);
    insist(DB::table('connect_invoice_inbox')->count() === 3
        && DB::table('connect_invoice_inbox')->where('reference', $reference)->count() === 1
        && ! DB::table('connect_invoice_inbox')->where('dispatch_intended', true)->exists(), $step);
    foreach (['connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions'] as $table) {
        insist(DB::table($table)->count() === 0, $step);
    }

    fwrite(STDOUT, "Connect CLI to isolated Laravel: intake replay, rotate, original recovery, revoke; no dispatch.\n");
    $exit = 0;
} catch (Throwable) {
    // Never emit HTTP bodies, subprocess stderr, token-bearing headers, or credential values.
    fwrite(STDERR, 'Connect CLI socket smoke failed: '.$step.".\n");
    $exit = 1;
} finally {
    $server?->stop(1);
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
}
exit($exit);
