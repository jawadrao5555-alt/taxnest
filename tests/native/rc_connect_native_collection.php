<?php

declare(strict_types=1);

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TaxNestConnect\ApiGrant;
use App\Services\TaxNestConnect\FrozenInvoiceSource;
use App\Services\TaxNestConnect\NativeCollectionBinding as Binding;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
if (is_file(dirname(__DIR__, 2).'/.env')) {
    fwrite(STDERR, "Refusing a checkout with application secrets.\n");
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
Http::fake();
$app->detectEnvironment(fn () => 'testing');
config(['taxnest-connect.enabled' => true, 'taxnest-connect-native-collection.enabled' => true]);

function demand(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}
function profileFor(array $f): void
{
    config(['taxnest-connect-native-collection.profiles' => [$f['company'].':'.$f['branch'] => $f['profile']]]);
}
function buildFacility(string $purpose, string $nonce): array
{
    $school = $purpose === Binding::SCHOOL;
    $type = $school ? 'education' : 'hospital';
    $head = $school ? 'tuition' : 'consultation';
    $company = Company::create(['name' => 'Synthetic native collection', 'ntn' => 'Q'.$nonce, 'product_type' => 'fbrpos',
        'pos_type' => $type, 'business_category' => $type, 'status' => 'approved', 'company_status' => 'active',
        'agent_enabled' => true, 'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true, 'fbr_pos_id' => '765432',
        'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => 'sandbox']);
    $plan = PricingPlan::create(['name' => 'Synthetic native QA', 'price' => 100, 'product_type' => 'fbrpos', 'invoice_limit' => -1]);
    Subscription::create(['company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(), 'active' => true, 'override_type' => 'lifetime']);
    $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic branch', 'code' => 'T155', 'is_active' => true]);
    $owner = User::create(['company_id' => $company->id, 'name' => 'Synthetic owner', 'email' => $nonce.'@example.invalid',
        'password' => bin2hex(random_bytes(16)), 'role' => 'company_admin', 'pos_role' => 'pos_admin', 'is_active' => true]);
    $admin = AdminUser::create(['name' => 'Synthetic reviewer', 'email' => 'r'.$nonce.'@example.invalid',
        'password' => bin2hex(random_bytes(16)), 'role' => 'super_admin']);
    $device = 'synthetic-'.$nonce;
    DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
    DB::table('fbr_pos_identities')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'pos_id' => '765432', 'device_uid' => $device]);
    $proof = DB::table('reviewed_device_proofs')->insertGetId(['company_id' => $company->id, 'device_uid' => $device,
        'pos_id' => '765432', 'environment' => 'sandbox', 'action' => 'approve', 'actor_id' => $admin->id,
        'evidence_reference' => 'TEST-ONLY', 'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Fixture', 'created_at' => now()]);
    DB::table($school ? 'school_fee_heads' : 'hospital_services')->insert(['company_id' => $company->id, 'code' => $head,
        'label' => 'Synthetic line', 'active' => true, 'ims_pct_code' => '12345678', 'ims_tax_rate' => '16.00']
        + ($school ? [] : ['service_head' => $head, 'rate_paisa' => 11600]));
    $profile = ['purpose' => $purpose, 'settlement' => 'single_full_payment', 'approval_reference' => 'SYNTHETIC',
        'proof_id' => $proof, 'pos_id' => '765432', 'device_uid' => $device, 'heads' => [$head => ['pct' => '12345678', 'rate' => '16.00']]];
    auth('admin')->setUser($admin);
    $token = app(ApiGrant::class)->change($company->id, $branch, 'sandbox', 'fbr_pos', 'issue');
    demand(is_string($token) && strlen($token) > 0, 'Synthetic service credential was not available.');

    return ['company' => $company->id, 'owner' => $owner->id, 'branch' => $branch, 'purpose' => $purpose, 'profile' => $profile, 'token' => $token];
}

// Reuse the HTTP contract and the exact native form used by the feature tests.
// There is no PHPUnit test setup: the guarded native connection stays in place.
$http = new class('nativeCollectionMariaDb') extends Illuminate\Foundation\Testing\TestCase
{
    use Tests\Concerns\BuildsConnectNativeCollections {
        nativeForm as public form;
        postNative as public payment;
    }

    public function mount($app): void
    {
        $this->app = $app;
    }
};
$http->mount($app);
function perform($http, array $f, string $phase): array
{
    profileFor($f);
    if ($phase === 'reserve') {
        $r = $http->postJson('/api/connect/v1/native-payment-bindings', $f['input'], ['Authorization' => 'Bearer '.$f['token']]);
    } else {
        $r = $http->payment(['owner' => User::findOrFail($f['owner']), 'purpose' => $f['purpose'], 'branch' => $f['branch']],
            $http->form($f['purpose'], $f['branch'], $f['input'], $f['binding'] ?? null));
    }
    demand($r->status() === 200, 'Unexpected '.$phase.' HTTP status '.$r->status().'.');

    return $r->json();
}
function race($http, string $dir, string $phase, array $f): array
{
    $run = basename($dir);
    file_put_contents($dir.'/input.json', json_encode($f, JSON_THROW_ON_ERROR));
    chmod($dir.'/input.json', 0600);
    $procs = [];
    try {
        foreach (['a', 'b'] as $side) {
            $p = new Process([PHP_BINARY, __FILE__, 'worker', $run, $phase, $side], base_path());
            $p->setTimeout(45);
            $p->start();
            $procs[] = $p;
        }
        $limit = microtime(true) + 30;
        while (! is_file("$dir/$phase.a.ready") || ! is_file("$dir/$phase.b.ready")) {
            foreach ($procs as $p) {
                if (! $p->isRunning()) {
                    throw new RuntimeException('Worker did not reach the barrier.');
                }
            }
            demand(microtime(true) < $limit, 'Timed out before the two-process barrier.');
            usleep(10000);
        }
        touch("$dir/$phase.go");
        foreach ($procs as $p) {
            demand($p->wait() === 0, 'Native worker failed after barrier: '.$p->getErrorOutput());
        }

        return array_map(fn ($s) => json_decode(file_get_contents("$dir/$phase.$s.result"), true, flags: JSON_THROW_ON_ERROR), ['a', 'b']);
    } finally {
        foreach ($procs as $p) {
            if ($p->isRunning()) {
                $p->stop(1);
            }
        }
        @unlink($dir.'/input.json');
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$ignore,$worker,$run,$phase,$side] = $argv;
    demand((bool) preg_match('/^native-collection-[a-f0-9]{16}$/D', $run)
        && in_array($phase, ['reserve', 'collect'], true) && in_array($side, ['a', 'b'], true), 'Invalid worker request.');
    $dir = $barrierDir.'/'.$run;
    demand(realpath($dir) === $dir, 'Invalid worker directory.');
    $f = json_decode(file_get_contents($dir.'/input.json'), true, flags: JSON_THROW_ON_ERROR);
    touch("$dir/$phase.$side.ready");
    for ($i = 0; $i < 3000 && ! is_file("$dir/$phase.go"); $i++) {
        usleep(10000);
    }
    demand(is_file("$dir/$phase.go"), 'Timed out waiting for peer.');
    // Force a distinct database clock so legacy ON UPDATE timestamp columns cannot
    // hide payment-time drift just because reservation and mirror happen in one second.
    DB::statement('SET SESSION timestamp = 1700000000');
    $result = perform($http, $f, $phase);
    Http::assertNothingSent();
    file_put_contents("$dir/$phase.$side.result", json_encode($phase === 'reserve' ? $result['binding_reference'] : $result['receipt_id'], JSON_THROW_ON_ERROR));
    exit(0);
}

$migration = require database_path('migrations/2027_01_01_000155_bind_connect_native_payments.php');
$markers = ['school_fee_receipts', 'hospital_payments', 'fbr_pos_transactions'];
$legacy = [];
$facilities = [];
foreach ([Binding::SCHOOL, Binding::HOSPITAL] as $purpose) {
    $f = buildFacility($purpose, bin2hex(random_bytes(5)));
    $facilities[] = $f;
    $f['input'] = ['external_invoice_id' => 'QA-BASE-'.Str::random(16), 'native_request_key' => (string) Str::uuid(), 'purpose' => $purpose];
    $receipt = perform($http, $f, 'collect')['receipt_id'];
    $table = $purpose === Binding::SCHOOL ? $markers[0] : $markers[1];
    $row = DB::table($table)->where('id', $receipt)->first();
    demand($row->connect_collection_intent_id === null && $row->fbr_pos_transaction_id !== null, 'Ordinary native payment changed.');
    $legacy[$table] = $receipt;
    $legacy[$markers[2]] = $row->fbr_pos_transaction_id;
}
demand(! DB::table(Binding::TABLE)->exists(), 'Run in a fresh RC schema without previously bound payments.');
foreach ($markers as $t) {
    $row = fn () => DB::table($t)->where('id', $legacy[$t]);
    $row()->update(['connect_collection_intent_id' => (string) Str::uuid()]);
    $before = serialize($row()->first());
    try {
        $migration->down();
        throw new LogicException('Expected marked native evidence to stop rollback.');
    } catch (RuntimeException $e) {
        demand(str_contains($e->getMessage(), 'Retain the native Connect'), 'Unexpected migration refusal.');
    }
    demand($before === serialize($row()->first()), 'Rollback altered a retained native row.');
    foreach ($markers as $other) {
        demand(Schema::hasColumn($other, 'connect_collection_intent_id'), 'Partial migration rollback occurred.');
    }
    $row()->update(['connect_collection_intent_id' => null]);
}
$baseline = [];
foreach ($markers as $t) {
    $baseline[$t] = (array) DB::table($t)->where('id', $legacy[$t])->first();
}
$migration->down();
demand(! Schema::hasTable(Binding::TABLE), 'Empty sidecar did not roll back.');
foreach ($markers as $t) {
    demand(! Schema::hasColumn($t, 'connect_collection_intent_id'), 'Unexpected remaining native mark.');
    $want = $baseline[$t];
    unset($want['connect_collection_intent_id']);
    demand((array) DB::table($t)->where('id', $legacy[$t])->first() === $want, 'Rollback altered pre-existing native data.');
}
$migration->up();
foreach ($markers as $t) {
    demand((array) DB::table($t)->where('id', $legacy[$t])->first() === $baseline[$t], 'Reapply altered pre-existing native data.');
}

foreach ($facilities as $f) {
    $dir = $barrierDir.'/native-collection-'.bin2hex(random_bytes(8));
    demand(mkdir($dir, 0700), 'Worker directory unavailable.');
    try {
        $f['input'] = ['external_invoice_id' => 'QA-BIND-'.Str::random(16), 'native_request_key' => (string) Str::uuid(), 'purpose' => $f['purpose']];
        [$a,$b] = race($http, $dir, 'reserve', $f);
        demand(Str::isUuid($a) && $a === $b, 'Competing reservations produced distinct originals.');
        $f['binding'] = $a;
        [$a,$b] = race($http, $dir, 'collect', $f);
        demand((int) $a > 0 && (int) $a === (int) $b, 'Competing native collections created two payments.');
        $binding = DB::table(Binding::TABLE)->where('id', $f['binding'])->sole();
        $table = $f['purpose'] === Binding::SCHOOL ? $markers[0] : $markers[1];
        demand($binding->state === 'bound' && (int) $binding->source_id === (int) $a, 'Native payment never bound.');
        demand(DB::table($table)->where('company_id', $f['company'])->count() === 2, 'Ordinary or bound payment count changed.');
        foreach ([$table, $markers[2]] as $t) {
            demand(DB::table($t)->where('connect_collection_intent_id', $f['binding'])->count() === 1, 'Expected one native mark.');
        }
        demand(DB::table('connect_invoice_inbox')->where('company_id', $f['company'])->count() === 1, 'Expected one frozen original.');
        $source = fn () => DB::table($table)->where('id', $a);
        $receipt = $source()->sole();
        $original = FrozenInvoiceSource::read(DB::table('connect_invoice_inbox')->where('id', $binding->inbox_id)->sole());
        $issuedAt = Carbon\CarbonImmutable::parse($receipt->collected_at, config('app.timezone'))->timezone('Asia/Karachi')->format('Y-m-d\TH:i:sP');
        demand($original && $original['issued_at'] === $issuedAt, 'Native payment timestamp changed after binding.');
        if ($f['purpose'] === Binding::HOSPITAL) {
            $void = $http->actingAs(User::findOrFail($f['owner']), 'fbrpos')
                ->withSession([App\Services\BranchContextService::SESSION_KEY => $f['branch']])
                ->postJson('/fbr-pos/hospital/invoices/'.$receipt->invoice_id.'/correct',
                    ['action' => 'void', 'expected_branch_key' => $f['branch'], 'reason' => 'Synthetic fiscal reversal check']);
            demand($void->status() === 409 && $source()->count() === 1
                && ! DB::table('hospital_invoice_corrections')->where('invoice_id', $receipt->invoice_id)->exists(),
                'A bound fiscal payment entered the local invoice void path.');
        }
        $prior = serialize($binding);
        try {
            $migration->down();
            throw new LogicException('Expected retained binding to stop rollback.');
        } catch (RuntimeException $e) {
            demand(str_contains($e->getMessage(), 'Retain native Connect'), 'Unexpected retained-binding refusal.');
        }
        demand($prior === serialize(DB::table(Binding::TABLE)->where('id',$f['binding'])->sole()),'Retained binding mutated.');
    } finally {
        foreach (glob($dir.'/*') as $path) {
            unlink($path);
        }rmdir($dir);
    }
}
Http::assertNothingSent();
echo "PASS CONNECT-NATIVE-COLLECTION two School and Hospital worker pairs each retained one bound native payment, one mirror and original, safe schema rollback and ordinary native receipts.\n";
