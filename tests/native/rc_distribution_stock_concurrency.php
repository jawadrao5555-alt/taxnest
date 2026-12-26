<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\User;
use App\Services\DistributionStockLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$database = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
if (!preg_match('/^taxnest_rc_[a-z0-9_]+_full$/D', $database)
    || !str_starts_with($socket, '/tmp/taxnest-rc-mariadb-')
    || getenv('APP_ENV') !== 'rc-mariadb' || !getenv('LD_PRELOAD')) {
    fwrite(STDERR, "Unsafe native Distribution target\n");
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function requireProof(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$ledger = app(DistributionStockLedger::class);
if (($argv[1] ?? '') === 'worker') {
    [, , $actorId, $source, $destination, $unit, $key, $barrier, $side] = $argv;
    requireProof(str_starts_with($barrier, dirname($socket).'/distribution-start-') && in_array($side, ['a', 'b'], true), 'Invalid native barrier');
    $actor = User::findOrFail((int) $actorId);
    touch($barrier.'.'.$side);
    $until = microtime(true) + 15;
    while (!is_file($barrier)) {
        requireProof(microtime(true) < $until, 'Transfer worker barrier timed out');
        usleep(10_000);
    }
    try {
        $pair = $ledger->transfer($actor, (int) $source, (int) $destination, (int) $unit, '7', $key);
        echo json_encode(['key' => $key, 'debit' => $pair['debit']->id, 'credit' => $pair['credit']->id], JSON_THROW_ON_ERROR);
    } catch (ValidationException $error) {
        requireProof(($error->errors()['quantity'][0] ?? null) === 'There is not enough stock at this warehouse.', 'Unexpected transfer validation error');
        echo json_encode(['key' => $key, 'insufficient' => true], JSON_THROW_ON_ERROR);
    }
    exit(0);
}

$company = Company::create([
    'name' => 'Synthetic native Distribution', 'ntn' => 'RC-DIST-'.Str::lower(Str::random(8)),
    'email' => Str::lower(Str::random(16)).'@example.test', 'product_type' => 'di',
    'status' => 'approved', 'company_status' => 'active',
]);
$tenant = ['company_id' => $company->id];
$actor = User::factory()->create($tenant + ['role' => 'company_admin', 'is_active' => true]);
$source = DB::table('distribution_warehouses')->insertGetId($tenant + ['code' => 'SOURCE', 'name' => 'Synthetic source']);
$destination = DB::table('distribution_warehouses')->insertGetId($tenant + ['code' => 'DEST', 'name' => 'Synthetic destination']);
$item = DB::table('distribution_items')->insertGetId($tenant + ['sku' => 'SYNTH', 'name' => 'Synthetic item', 'base_unit' => 'piece']);
$unit = DB::table('distribution_item_units')->insertGetId($tenant + ['item_id' => $item, 'code' => 'piece', 'base_units_per_unit' => 1]);
$ledger->record($actor, $source, $unit, '10', (string) Str::uuid());

// DS-02 is advisory only: native fractional pack conversion is exact and
// a net-exact item still surfaces the damage without updating the ledger.
$pack = DB::table('distribution_item_units')->insertGetId($tenant + [
    'item_id' => $item, 'code' => 'pack', 'base_units_per_unit' => 12,
]);
$proposal = [
    ['unit_id' => $pack, 'ordered' => '1.5', 'received' => '2', 'damaged' => '0.5'],
    ['unit_id' => $unit, 'ordered' => '2', 'received' => '2', 'damaged' => '0'],
];
$preview = $ledger->reconcileGoodsReceipt($actor, $source, $proposal);
requireProof(($preview['items'][0]['ordered_base_units'] ?? null) === 20, 'Native receipt preview did not convert packs exactly');
requireProof(($preview['items'][0]['accepted_base_units'] ?? null) === 20, 'Native receipt preview did not exclude damage exactly');
requireProof(($preview['items'][0]['received_variance_base_units'] ?? null) === 6, 'Native receipt preview lost the gross variance');
requireProof(($preview['exceptions'][0]['damaged_base_units'] ?? null) === 6, 'Native receipt preview suppressed net-exact damage');
requireProof(($preview['supplier_review'][0]['short'] ?? null) === 0 && ($preview['review_line_numbers'] ?? null) === [1],
    'Native receipt preview lost original damage evidence or double counted shortage');
requireProof($ledger->reconcileGoodsReceipt($actor, $source, $proposal) === $preview, 'Native repeated receipt preview changed its output');
requireProof(DB::table('distribution_stock_movements')->where($tenant)->count() === 1
    && DB::table('distribution_stock_transfers')->where($tenant)->count() === 0
    && $ledger->stockAt($actor, $source, $item)['quantity_base_units'] === 10, 'Read-only receipt preview changed the ledger');
echo "PASS: native DS-02 receipt preview preserves exact damaged pack evidence without ledger writes\n";

$barrier = dirname($socket).'/distribution-start-'.bin2hex(random_bytes(8));
$workers = [];
try {
    foreach (['a', 'b'] as $side) {
        $worker = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, 'worker', (string) $actor->id, (string) $source, (string) $destination, (string) $unit, (string) Str::uuid(), $barrier, $side]);
        $worker->setTimeout(30);
        $worker->start();
        $workers[] = $worker;
    }
    $until = microtime(true) + 15;
    while (!is_file($barrier.'.a') || !is_file($barrier.'.b')) {
        requireProof(microtime(true) < $until, 'Transfer workers did not both become ready');
        usleep(10_000);
    }
    touch($barrier);
    $results = [];
    foreach ($workers as $worker) {
        $worker->wait();
        requireProof($worker->isSuccessful(), 'Native transfer worker failed: '.$worker->getErrorOutput());
        $results[] = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
    $accepted = array_values(array_filter($results, fn (array $row): bool => isset($row['debit'], $row['credit'])));
    $denied = array_values(array_filter($results, fn (array $row): bool => ($row['insufficient'] ?? false) === true));
    requireProof(count($accepted) === 1 && count($denied) === 1, 'Concurrent transfers exceeded or failed to post available stock');
    $replay = $ledger->transfer($actor, $source, $destination, $unit, '7', $accepted[0]['key']);
    requireProof($replay['debit']->id === $accepted[0]['debit'] && $replay['credit']->id === $accepted[0]['credit'], 'Transfer replay changed movement IDs');
    requireProof($ledger->stockAt($actor, $source, $item)['quantity_base_units'] === 3, 'Source balance is not exactly three');
    requireProof($ledger->stockAt($actor, $destination, $item)['quantity_base_units'] === 7, 'Destination balance is not exactly seven');
    requireProof(DB::table('distribution_stock_movements')->where($tenant)->count() === 3, 'Transfer or replay posted extra movements');
    requireProof(DB::table('distribution_stock_transfers')->where($tenant)->count() === 1, 'Transfer or replay posted extra transfer rows');
    echo "PASS: native Distribution competing transfers preserve exact stock and replay the original movement pair\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }
    }
    foreach ([$barrier, $barrier.'.a', $barrier.'.b'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}

\Tests\Support\DistributionPurchaseRecovery::verify($actor, $source, $item, $unit);
echo "PASS: native Distribution interrupted receipt and credit reconcile after retry\n";
