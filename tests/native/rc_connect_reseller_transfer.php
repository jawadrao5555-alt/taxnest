<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\Franchise;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

function proof(bool $ok, string $why): void
{
    if (! $ok) {
        throw new RuntimeException($why);
    }
}

$run = bin2hex(random_bytes(6));
$franchises = [];
foreach (['a', 'b'] as $tag) {
    $franchises[] = Franchise::create(['name' => "Sandbox reseller $tag $run", 'email' => "sandbox-$tag-$run@example.test",
        'status' => 'active', 'password' => 'fixture-only', 'commission_rate' => 0])->id;
}
[$a,$b] = $franchises;
$company = Company::create(['name' => 'Sandbox reseller company '.$run, 'ntn' => (string) random_int(9000000, 9999999),
    'franchise_id' => $a, 'product_type' => 'fbrpos', 'status' => 'approved', 'company_status' => 'active']);
$key = (string) Str::uuid();
DB::table('connect_reseller_profiles')->insert(['franchise_id' => $a, 'state' => 'approved', 'generation' => 1, 'created_at' => now(), 'updated_at' => now()]);
DB::table('connect_reseller_assignments')->insert(['company_id' => $company->id, 'franchise_id' => $a, 'profile_generation' => 1,
    'assignment_key' => $key, 'capability' => 'branch_names.read', 'granted_at' => now()]);
$grantIds = [];
foreach ([$key, null] as $i => $epoch) {
    $bid = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => "Sandbox $run $i", 'code' => substr($run, 0, 6).$i, 'is_active' => true]);
    $grantIds[] = DB::table('connect_partner_branch_grants')->insertGetId(['company_id' => $company->id, 'franchise_id' => $a,
        'branch_id' => $bid, 'granted_at' => now(), 'reseller_assignment_key' => $epoch]);
}
$assign = fn () => DB::table('connect_reseller_assignments')->where('company_id', $company->id)->value('revoked_at');
$grant = fn ($i) => DB::table('connect_partner_branch_grants')->where('id', $grantIds[$i])->value('revoked_at');
$change = fn ($id) => DB::table('companies')->where('id', $company->id)->update(['franchise_id' => $id]);
$events = fn () => DB::table('connect_reseller_events')->where('company_id', $company->id)->where('event', 'company_reassigned')->count();
DB::beginTransaction();
try {
    $change($b);
    proof($assign() !== null && $grant(0) !== null && $events() === 1, 'Transfer did not atomically revoke the scoped authorization.');
} finally {
    DB::rollBack();
}
proof($assign() === null && $grant(0) === null && $events() === 0, 'Rolled-back transfer changed access or history.');
$change($b);
$change($a);
proof($assign() !== null && $grant(0) !== null && $events() === 1, 'Returning to the old reseller restored stale consent.');
proof($grant(1) === null, 'A historical registration-only consent changed.');
$migration = require database_path('migrations/2027_01_01_000149_create_connect_reseller_profiles.php');
try {
    $migration->down();
    throw new LogicException('Rollback unexpectedly discarded evidence.');
} catch (RuntimeException $e) {
    proof(str_contains($e->getMessage(), 'Retain reseller'), 'Unexpected rollback refusal.');
}
proof(Schema::hasTable('connect_reseller_profiles') && $events() === 1, 'Rollback destroyed reseller evidence.');
Http::assertNothingSent();
echo "PASS CONNECT-RESELLER-TRANSFER MariaDB trigger invalidated assignment and fresh consent on A-to-B-to-A, preserved legacy consent, and rolled back atomically.\n";
