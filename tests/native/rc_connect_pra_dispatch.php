<?php
declare(strict_types=1);

use App\Models\Company;
use App\Services\TaxNestConnect\NativePraSandboxAttempt;
use App\Services\TaxNestConnect\NativePraSandboxDispatch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

$db = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
$matched = preg_match('/^taxnest_rc_([a-z0-9_]+)_full$/D', $db, $match);
$barrierDir = $matched ? '/tmp/taxnest-rc-mariadb-'.$match[1].'/run' : '';
$unix = $matched && $socket === $barrierDir.'/mariadb.sock';
$tcp = $matched && getenv('RC_PRA_LOOPBACK_TCP') === '1' && getenv('TAXNEST_RC_NO_EXTERNAL_FISCAL') === '1'
    && $socket === '' && getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === '33141';
if (getenv('APP_ENV') !== 'rc-mariadb' || ! getenv('LD_PRELOAD') || (! $unix && ! $tcp)
    || ! is_dir($barrierDir) || realpath($barrierDir) !== $barrierDir) {
    fwrite(STDERR, "Refusing non-disposable database.\n");
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== $db
    || config('database.connections.mysql.unix_socket') !== $socket
    || ($tcp && (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '33141'))) {
    throw new RuntimeException('Refusing effective DB configuration.');
}
Http::preventStrayRequests();
// The disposable database and preloaded egress guard were checked above.
// Only the Laravel instance should exercise the sandbox runtime; APP_ENV
// remains rc-mariadb so every child must pass those same isolation checks.
$app->instance('env', 'testing');

function check(bool $ok, string $message): void
{
    if (! $ok) throw new RuntimeException($message);
}
function awaitFile(string $file): void
{
    for ($i = 0; $i < 1500; $i++) {
        if (is_file($file)) return;
        usleep(20000);
    }
    throw new RuntimeException('Timed out waiting for concurrent worker.');
}

if (($argv[1] ?? null) === 'worker') {
    [, , $cid, $bid, $run, $which] = $argv;
    check(ctype_digit($cid) && ctype_digit($bid) && preg_match('/^[a-f0-9]{16}$/D', $run) === 1
        && in_array($which, ['a', 'b'], true), 'Invalid worker args.');
    $dir = $barrierDir.'/pra-connect-'.$run;
    $token = 'tn_sandbox_'.hash('sha256', $run);
    $external = 'PRA-RACE-'.$run;
    config(['taxnest-connect.enabled' => true, 'taxnest-connect.pra_cloud_sandbox' => true,
        'taxnest-connect.pra_sandbox_profiles' => [$cid.':'.$bid => [
            'pos_id' => 12345, 'services' => ['SERVICE' => ['name' => 'Fake service', 'pct' => '12345678', 'rate' => '16.00']],
        ]]]);
    Http::fake(function (Request $req) use ($dir, $which, $run) {
        check(DB::transactionLevel() === 0 && $req['POSID'] === 12345, 'Uncommitted or misrouted POST.');
        file_put_contents($dir.'/sends', $which.PHP_EOL, FILE_APPEND | LOCK_EX);
        touch($dir.'/sending');
        awaitFile($dir.'/status-read');
        return Http::response(['Code' => '100', 'InvoiceNumber' => 'QA-12345-'.$run]);
    });
    touch($dir.'/ready-'.$which);
    awaitFile($dir.'/start');
    $input = ['schema_version' => 'connect-ims-v1', 'external_invoice_id' => $external,
        'issued_at' => '2026-12-03T09:00:00+00:00', 'currency' => 'PKR',
        'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '16.00',
        'invoice_total' => '116.00', 'received_amount' => '116.00', 'payment_method' => 'cash',
        'lines' => [['item_type' => 'service', 'item_code' => 'SERVICE', 'item_name' => 'Fake',
            'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '16.00',
            'discount_amount' => '0.00', 'tax_amount' => '16.00', 'line_total' => '116.00']]];
    $receipt = app(NativePraSandboxDispatch::class)->submit($token, $input);
    if ($receipt['status'] === 'verification_pending') {
        awaitFile($dir.'/sending');
        check($receipt['fiscal_number'] === null, 'Premature fiscal number.');
        touch($dir.'/status-read');
    }
    file_put_contents($dir.'/result-'.$which, $receipt['status']);
    exit(0);
}

$run = bin2hex(random_bytes(8));
$company = Company::create(['ntn' => 'QA-'.$run, 'name' => 'Synthetic PRA race', 'product_type' => 'pos',
    'status' => 'approved', 'company_status' => 'active', 'pra_environment' => 'sandbox',
    'pra_reporting_enabled' => true, 'pra_pos_id' => '12345', 'pra_connection_mode' => 'cloud', 'agent_enabled' => false]);
$branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Fake branch',
    'code' => 'P'.substr($run, 0, 8), 'is_active' => true]);
$token = 'tn_sandbox_'.hash('sha256', $run);
DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $branch,
    'service' => 'pra_eims', 'environment' => 'sandbox', 'token_hash' => hash('sha256', $token)]);
$dir = $barrierDir.'/pra-connect-'.$run;
check(mkdir($dir, 0700), 'Failed to create barrier directory.');
$workers = [];
try {
    foreach (['a', 'b'] as $name) {
        $worker = new Process([PHP_BINARY, __FILE__, 'worker', (string) $company->id, (string) $branch, $run, $name]);
        $worker->setTimeout(75);
        $worker->start();
        $workers[] = $worker;
    }
    awaitFile($dir.'/ready-a');
    awaitFile($dir.'/ready-b');
    touch($dir.'/start');
    foreach ($workers as $worker) {
        $worker->wait();
        check($worker->isSuccessful(), 'Worker failed: '.$worker->getErrorOutput());
    }
    $results = [file_get_contents($dir.'/result-a'), file_get_contents($dir.'/result-b')];
    sort($results);
    check($results === ['pra_accepted', 'verification_pending'], 'Expected one sender and one status reader.');
    check(count(file($dir.'/sends')) === 1, 'Unexpected HTTP send count.');
    $saved = app(NativePraSandboxAttempt::class)->recover($token, 'PRA-RACE-'.$run);
    check($saved['status'] === 'pra_accepted' && $saved['fiscal_number'] === 'QA-12345-'.$run, 'Lost original receipt.');
    echo "PASS: two concurrent MariaDB/PRA workers, one committed reservation and sandbox HTTP fake, one pending read, one saved original receipt.\n";
} finally {
    foreach ($workers as $p) if ($p->isRunning()) $p->stop();
    foreach (glob($dir.'/*') ?: [] as $path) unlink($path);
    rmdir($dir);
}
