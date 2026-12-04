<?php
declare(strict_types=1);

use App\Models\Company;
use App\Models\AdminUser;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use App\Services\TaxNestConnect\CustomDomainTxt;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

$db = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
$matched = preg_match('/^taxnest_rc_([a-z0-9_]+)_full$/D', $db, $match);
$barrierDir = $matched ? '/tmp/taxnest-rc-mariadb-'.$match[1].'/run' : '';
$unix = $matched && $socket === $barrierDir.'/mariadb.sock';
$tcp = $matched && (getenv('RC_CONNECT_LOOPBACK_TCP') === '1' || getenv('RC_PRA_LOOPBACK_TCP') === '1') && getenv('TAXNEST_RC_NO_EXTERNAL_FISCAL') === '1'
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


// The harness verified the RC environment and fixed disposable connection first.
// Exercise the application sandbox gate with an injected TXT resolver; never open DNS or HTTP.
$app->detectEnvironment(fn () => 'testing');
config(['taxnest-connect.enabled' => true, 'taxnest-connect-domains.enabled' => true]);
if (($argv[1] ?? null) === 'worker') {
    [, , $run, $which] = $argv;
    check(preg_match('/^[a-f0-9]{16}$/D', $run) === 1 && in_array($which, ['a', 'b'], true), 'Invalid worker parameters.');
    $dir = $barrierDir.'/domain-connect-'.$run;
    $fixture = json_decode(file_get_contents($dir.'/fixture-'.$which), true, flags: JSON_THROW_ON_ERROR);
    $app->instance(CustomDomainTxt::class, new class($fixture, $dir, $which) extends CustomDomainTxt {
        public function __construct(private array $fixture, private string $dir, private string $which) {}
        public function records(string $absoluteName): array {
            check(DB::transactionLevel() === 0 && $absoluteName === $this->fixture['name'], 'Wrong DNS owner or database lock held.');
            touch($this->dir.'/ready-'.$this->which);
            awaitFile($this->dir.'/both-proofs-read');
            return [['host' => $absoluteName, 'type' => 'TXT', 'class' => 'IN', 'txt' => $this->fixture['value']]];
        }
    });
    try {
        app(CustomDomainEnrollment::class)->verify(AdminUser::findOrFail($fixture['admin']), $fixture['company'],
            $fixture['branch'], $fixture['domain'], 1);
        $result = 'verified';
    } catch (HttpException $e) {
        check($e->getStatusCode() === 409, 'Unexpected verification failure.');
        $result = 'conflict';
    }
    file_put_contents($dir.'/result-'.$which, $result);
    exit(0);
}

$run = bin2hex(random_bytes(8));
$host = 'race-'.$run.'.merchant.co.uk';
$dir = $barrierDir.'/domain-connect-'.$run;
check(mkdir($dir, 0700), 'Failed to prepare worker barriers.');
$workers = [];
try {
    foreach (['a', 'b'] as $which) {
        $company = Company::create(['ntn' => 'DC-'.$run.$which, 'name' => 'Synthetic domain claim',
            'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Fixture',
            'code' => $which.substr($run, 0, 8), 'is_active' => true]);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'fixture-'.$run.$which,
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        $operator = AdminUser::create(['name' => 'Fixture operator', 'email' => $run.$which.'@example.invalid',
            'password' => bin2hex(random_bytes(16)), 'role' => 'super_admin']);
        $proof = app(CustomDomainEnrollment::class)->issue($operator, $company->id, $branch, $host);
        $domain = DB::table('connect_custom_domains')->where('hostname', $host)->where('company_id', $company->id)->value('id');
        file_put_contents($dir.'/fixture-'.$which, json_encode($proof + ['domain' => $domain, 'admin' => $operator->id,
            'company' => $company->id, 'branch' => $branch], JSON_THROW_ON_ERROR));
        $worker = new Process([PHP_BINARY, __FILE__, 'worker', $run, $which]);
        $worker->setTimeout(75);
        $worker->start();
        $workers[] = $worker;
    }
    awaitFile($dir.'/ready-a');
    awaitFile($dir.'/ready-b');
    touch($dir.'/both-proofs-read');
    foreach ($workers as $worker) {
        $worker->wait();
        check($worker->isSuccessful(), 'Worker failed. '.$worker->getErrorOutput().$worker->getOutput());
    }
    $results = [file_get_contents($dir.'/result-a'),file_get_contents($dir.'/result-b')];
    sort($results);
    check($results === ['conflict', 'verified'], 'Expected a single verified holder.');
    $q = DB::table('connect_custom_domains')->where('hostname', $host);
    check((clone $q)->where('verified_host', $host)->where('state', 'verified')->count() === 1
        && (clone $q)->whereNull('verified_host')->where('state', 'pending')->count() === 1, 'Invalid tenant isolation after race.');
    echo "PASS: two competing tenant DNS proof snapshots in MariaDB yielded exactly one verified hostname. No external DNS.\n";
} finally {
    foreach ($workers as $worker) if ($worker->isRunning()) $worker->stop();
    foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
    rmdir($dir);
}
