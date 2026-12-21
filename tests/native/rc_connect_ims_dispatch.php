<?php
declare(strict_types=1);

use Tests\Concerns\ConnectLabFixture;
use App\Services\TaxNestConnect\ProductionImsDispatch;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Contracts\Console\Kernel;
use App\Services\TaxNestConnect\UniversalImsPlan;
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
if (getenv('TAXNEST_RC_NO_EXTERNAL_FISCAL') !== '1' || getenv('APP_ENV') !== 'rc-mariadb' || ! getenv('LD_PRELOAD') || (! $unix && ! $tcp)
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
// Only the Laravel instance should exercise the fixture runtime; APP_ENV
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
    $dir = $barrierDir.'/ims-connect-'.$run;
    $app->instance('env', 'production');
    config(['connect-developer.production_management' => true, 'lab-ims.production_enabled' => true,
        'taxnest-connect.ims_production_dispatch' => true,
        'taxnest-connect-billing.production_purchase_enabled' => true,
        'taxnest-connect-billing.production_usage_enabled' => true,
        'taxnest-connect-billing.production_purchase_company_ids' => $cid,
        'lab-ims-vendor.fiscal.service_maps' => ['production' => [$cid => [$bid => [
            'QA-SVC' => ['pct' => '12345678', 'rate' => '16.00', 'name' => 'Test Service'],
        ]]]]]);
    $payload = UniversalImsPlan::normalize(json_decode(file_get_contents($dir.'/input'), true, 32, JSON_THROW_ON_ERROR));
    touch($dir.'/ready-'.$which);
    awaitFile($dir.'/start');
    [$row, $created] = ProductionGrant::run('tn_live_'.str_repeat('c', 64), 'fbr_pos',
        fn ($grant) => ProductionImsDispatch::submit($grant, $payload));
    file_put_contents($dir.'/result-'.$which, json_encode([$row->reference, $created], JSON_THROW_ON_ERROR));
    exit(0);
}

$seed = new class { use ConnectLabFixture; };
$fixture = $seed->fixture();
$company = $fixture['company'];
$branch = $fixture['branch'];
$run = bin2hex(random_bytes(8));
$dir = $barrierDir.'/ims-connect-'.$run;
check(mkdir($dir, 0700), 'Failed to create barrier directory.');
file_put_contents($dir.'/input', json_encode($fixture['invoice'], JSON_THROW_ON_ERROR));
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
    [$a, $createdA] = json_decode(file_get_contents($dir.'/result-a'), true, 4, JSON_THROW_ON_ERROR);
    [$b, $createdB] = json_decode(file_get_contents($dir.'/result-b'), true, 4, JSON_THROW_ON_ERROR);
    check($a === $b && $createdA !== $createdB, 'Expected one reservation and one original read.');
    foreach (['connect_invoice_inbox', 'connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions'] as $table) {
        check(DB::table($table)->where('company_id', $company->id)->count() === 1, 'Duplicate or missing '.$table);
    }
    echo "PASS CONNECT-IMS two workers, one original and one Agent queue entry.\n";
} finally {
    foreach ($workers as $p) if ($p->isRunning()) $p->stop();
    foreach (glob($dir.'/*') ?: [] as $path) unlink($path);
    rmdir($dir);
}
