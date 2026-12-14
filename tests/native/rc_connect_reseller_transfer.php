<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\Franchise;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\TaxNestConnect\{PartnerArt,ReceiptBrand};
use Symfony\Component\Process\Process;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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

// Only the process-local feature gates change. The validated, network-isolated RC database cannot be redirected.
$app->detectEnvironment(fn () => 'testing');
config(['taxnest-connect.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true,
    'taxnest-connect-partner.enabled' => true, 'taxnest-connect-partner.reseller_sandbox' => true,
    'taxnest-connect-partner.artwork_sandbox' => true]);
function artBarrier(string $path): void {
    for ($i = 0; $i < 2000; $i++) {
        if (is_file($path)) return;
        usleep(10000);
    }
    throw new RuntimeException('Timed out at partner artwork review barrier.');
}
if (($argv[1] ?? null) === 'review') {
    [$script, $mode, $run, $company, $branch, $version, $reviewer] = $argv;
    proof(preg_match('/^[a-f0-9]{12}$/D', $run) === 1 && ctype_digit($company) && ctype_digit($branch)
        && ctype_digit($reviewer) && Str::isUuid($version), 'Invalid private worker arguments.');
    $dir = $barrierDir.'/art-'.$run;
    DB::transaction(function () use ($company, $branch, $version, $reviewer, $dir) {
        proof(DB::table('connect_receipt_brand_versions')->where('id', $version)->where('state', 'staged')->exists(), 'Missing stale snapshot.');
        touch($dir.'/snapshot'); artBarrier($dir.'/changed');
        $c = Company::whereKey($company)->lockForUpdate()->firstOrFail();
        proof(DB::table('branches')->where('company_id', $c->id)->where('id', $branch)->lockForUpdate()->first() !== null, 'Missing fixture branch.');
        try {
            ReceiptBrand::review((int) $company, (int) $branch, (int) $reviewer, $version, 'approve');
        } catch (HttpExceptionInterface $e) {
            proof($e->getStatusCode() === 409, 'Incorrect stale proposal denial.');
            return;
        }
        throw new RuntimeException('Stale partner artwork was approved.');
    });
    exit(0);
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
$company->forceFill(['fbr_pos_enabled' => true])->save();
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
$branch = DB::table('connect_partner_branch_grants')->where('id', $grantIds[0])->value('branch_id');
$owner = User::create(['company_id' => $company->id, 'name' => "Fixture $run", 'email' => "art-$run@example.test",
    'password' => 'fixture', 'role' => 'company_admin', 'is_active' => true, 'product_type' => 'fbrpos']);
$reviewer = AdminUser::create(['role' => 'super_admin', 'name' => 'Fixture', 'email' => "review-$run@example.test", 'password' => 'fixture']);
$nonce = (string)Str::uuid();
DB::table('connect_partner_branch_grants')->where('id', $grantIds[0])->update(['art_consent_nonce' => $nonce]);
DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
    'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'starts_at_epoch' => now()->subDay()->timestamp,
    'ends_at_epoch' => now()->addDay()->timestamp, 'source_reference' => 'native-'.$run]);
DB::transaction(fn () => PartnerArt::grant($company, (int)$branch, $owner, $key, $nonce));
$d = DB::table(PartnerArt::TABLE)->where('consent_nonce', $nonce)->first();
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC');
DB::transaction(fn () => ReceiptBrand::stage($company->id, (int)$branch, null, 'Sandbox image', '#123abc', $png, $d));
$version = ReceiptBrand::versions($company->id, (int)$branch)->where('partner_delegation_id', $d->id)->value('id');
$staleReview = function (callable $changeState) use ($barrierDir, $company, $branch, $version, $reviewer): void {
    $exercise = bin2hex(random_bytes(6));
    $dir = $barrierDir.'/art-'.$exercise;
    proof(mkdir($dir, 0700), 'Missing worker directory.');
    $worker = new Process([PHP_BINARY, __FILE__, 'review', $exercise, (string)$company->id, (string)$branch, $version, (string)$reviewer->id]);
    try {
        $worker->setTimeout(40); $worker->start();
        artBarrier($dir.'/snapshot');
        $changeState();
        touch($dir.'/changed');
        $worker->wait();
        proof($worker->isSuccessful(), 'Second database worker failed. '.$worker->getErrorOutput());
        proof(ReceiptBrand::versions($company->id, (int)$branch)->where('id', $version)->where('state', 'staged')->exists(),
            'Retained artwork state changed.');
    } finally {
        if ($worker->isRunning()) $worker->stop();
        foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
        @rmdir($dir);
    }
};
$staleReview(fn () => DB::transaction(function () use ($company, $run) {
    Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
    DB::table('scoped_product_entitlements')->where('source_reference', 'native-'.$run)->update(['revoked_at_epoch' => now()->timestamp]);
}));
DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
    'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'starts_at_epoch' => now()->timestamp,
    'ends_at_epoch' => now()->addDay()->timestamp, 'source_reference' => 'native-replacement-'.$run]);
$staleReview(function () use ($change, $a, $b) {
    $change($b);
    $change($a);
});
echo "PASS CONNECT-PARTNER-ART-TRANSFER MariaDB second reviewers could not approve stale artwork after paid term revocation or A-to-B-to-A.\n";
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
