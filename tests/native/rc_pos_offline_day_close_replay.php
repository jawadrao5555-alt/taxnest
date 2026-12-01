<?php

declare(strict_types=1);

use App\Http\Controllers\PosController;
use App\Models\Company;
use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

$database = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
if (!preg_match('/^taxnest_rc_[a-z0-9_]+_full$/D', $database)
    || !preg_match('#^/tmp/taxnest-rc-mariadb-[a-z0-9_]+/run/mariadb\.sock$#D', $socket)
    || getenv('APP_ENV') !== 'rc-mariadb' || !getenv('LD_PRELOAD')) {
    fwrite(STDERR, "Unsafe native POS offline replay target\n");
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();
Http::fake();

function proof(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function submit(int $userId, array $payload): JsonResponse
{
    $user = User::findOrFail($userId);
    auth('pos')->setUser($user);
    app()->instance('currentCompanyId', $user->company_id);
    app()->instance('currentBranchGuard', 'pos');
    $request = Request::create('/pos/invoice/store', 'POST', $payload, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);
    $response = app(PosController::class)->storeInvoice($request);
    proof($response instanceof JsonResponse, 'Offline sync did not use JSON');
    return $response;
}

function snapshot(int $companyId, int $productId): array
{
    $rows = [];
    foreach ([
        'pos_transactions', 'pos_day_close_reports', 'saas_local_bill_records', 'pos_deleted_history_totals',
        'inventory_stocks', 'inventory_movements', 'pra_logs', 'pos_print_jobs',
    ] as $table) {
        $rows[$table] = DB::table($table)->where('company_id', $companyId)->orderBy('id')->get()->all();
    }
    // The disposable database is otherwise idle while the two workers race.
    $rows['retry_markers'] = DB::table('pos_sale_replays')->where('company_id', $companyId)->orderBy('retry_hash')->get()->all();
    $rows['payments'] = DB::table('pos_payments')->count();
    $rows['lines'] = DB::table('pos_transaction_items')->count();
    $rows['stock_mirror'] = PosProduct::findOrFail($productId)->stock_quantity;
    return $rows;
}

if (($argv[1] ?? '') === 'worker') {
    [, , $fixture, $side] = $argv;
    proof(str_starts_with($fixture, dirname($socket).'/pos-replay-')
        && in_array($side, ['a', 'b'], true), 'Invalid POS replay barrier');
    $data = json_decode(file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
    Carbon::setTestNow(Carbon::parse('2026-11-30 14:00:00', 'Asia/Karachi'));
    touch($fixture.'.ready-'.$side);
    $deadline = microtime(true) + 20;
    while (!is_file($fixture.'.go')) {
        proof(microtime(true) < $deadline, 'POS replay worker barrier timed out');
        usleep(10_000);
    }
    $response = submit($data['actors'][$side], $data['payload']);
    Http::assertNothingSent();
    echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getData(true)], JSON_THROW_ON_ERROR);
    exit(0);
}

Carbon::setTestNow(Carbon::parse('2026-11-29 14:00:00', 'Asia/Karachi'));
$suffix = Str::lower(Str::random(9));
$company = Company::create([
    'name' => 'Synthetic native POS local replay',
    'ntn' => 'REPLAY'.$suffix,
    'email' => $suffix.'@pos-replay.invalid',
    'status' => 'approved',
    'company_status' => 'active',
    'product_type' => 'pos',
    'is_internal_account' => true,
    'pra_reporting_enabled' => false,
    'pos_integration_mode' => 'pra',
    'inventory_enabled' => true,
]);
$company->forceFill([
    'pos_dayclose_provisional_action' => 'delete',
    'pos_dayclose_final_local_action' => 'delete',
])->save();
$actor = User::factory()->create([
    'company_id' => $company->id,
    'role' => 'company_admin',
    'pos_role' => 'pos_admin',
    'is_active' => true,
]);
$otherCounter = User::factory()->create([
    'company_id' => $company->id,
    'role' => 'company_admin',
    'pos_role' => 'pos_admin',
    'is_active' => true,
]);
DB::table('subscriptions')->insert([
    'company_id' => $company->id,
    'active' => true,
    'start_date' => now()->toDateString(),
    'override_type' => 'lifetime',
    'created_at' => now(),
    'updated_at' => now(),
]);
$product = PosProduct::create([
    'company_id' => $company->id,
    'name' => 'Synthetic retained stock item',
    'price' => 150,
    'stock_quantity' => 20,
    'is_active' => true,
]);
DB::table('inventory_stocks')->insert([
    'company_id' => $company->id,
    'product_id' => $product->id,
    'quantity' => 20,
    'created_at' => now(),
    'updated_at' => now(),
]);
$payload = [
    'offline_uuid' => (string) Str::uuid(),
    'offline_queued_at' => now()->subMinutes(10)->toIso8601String(),
    'items' => [[
        'type' => 'product',
        'item_id' => $product->id,
        'name' => $product->name,
        'unit_price' => 150,
        'quantity' => 2,
    ]],
    'discount_type' => 'amount',
    'discount_value' => 0,
    'payment_method' => 'cash',
    'cash_received' => 400,
    'save_as_provisional' => true,
];
$first = submit((int) $actor->id, $payload);
$original = $first->getData(true);
proof($first->getStatusCode() === 200 && ($original['success'] ?? false) === true && !empty($original['transaction_id']), 'Initial offline cash sync failed');
$originalId = (int) $original['transaction_id'];
proof(DB::table('pos_transactions')->where('id', $originalId)->where('status', 'completed')->where('invoice_mode', 'local')
    ->where('business_date', '2026-11-29')->exists(), 'Original paid Local transaction missing');
proof(DB::table('pos_payments')->where('transaction_id', $originalId)->where('payment_method', 'cash')->count() === 1, 'Initial payment missing');
proof((int) $product->fresh()->stock_quantity === 18, 'Original bill did not deduct two stock units');
proof(DB::table('inventory_movements')->where('company_id', $company->id)->where('reference_id', $originalId)->where('type', 'sale')->count() === 1, 'Original sale movement missing');

$closed = app(PosController::class)->performDayClose((int) $company->id, '2026-11-29', (int) $actor->id);
proof($closed['status'] === 'created' && (int) $closed['deleted'] === 1, 'Day Close did not delete the original cash bill');
proof(!DB::table('pos_transactions')->where('id', $originalId)->exists()
    && !DB::table('pos_payments')->where('transaction_id', $originalId)->exists()
    && !DB::table('pos_transaction_items')->where('transaction_id', $originalId)->exists(), 'Original live bill, payment or items survived Delete');
$before = snapshot((int) $company->id, (int) $product->id);
proof(count($before['pos_day_close_reports']) === 1 && count($before['pos_deleted_history_totals']) === 1
    && count($before['saas_local_bill_records']) === 1 && count($before['retry_markers']) === 1, 'Frozen close/history/retained record missing');
$report = $before['pos_day_close_reports'][0];
$summary = json_decode($report->local_summary, true, 512, JSON_THROW_ON_ERROR);
proof((int) $report->deleted_provisional_count === 1
    && (float) $summary['provisional']['amount'] === (float) $original['total_amount'], 'Frozen local cash evidence is incorrect');

$fixture = dirname($socket).'/pos-replay-'.bin2hex(random_bytes(8));
$workers = [];
try {
    file_put_contents($fixture, json_encode(['actors' => ['a' => (int) $actor->id, 'b' => (int) $otherCounter->id], 'payload' => $payload], JSON_THROW_ON_ERROR));
    chmod($fixture, 0600);
    foreach (['a', 'b'] as $side) {
        $worker = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, 'worker', $fixture, $side]);
        $worker->setTimeout(30);
        $worker->start();
        $workers[] = $worker;
    }
    $deadline = microtime(true) + 20;
    while (!is_file($fixture.'.ready-a') || !is_file($fixture.'.ready-b')) {
        proof(microtime(true) < $deadline, 'Both POS workers did not reach barrier');
        usleep(10_000);
    }
    touch($fixture.'.go');
    foreach ($workers as $worker) {
        $worker->wait();
        proof($worker->isSuccessful(), 'POS retry worker failed: '.$worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $reply = $result['body'];
        proof($result['status'] === 200 && ($reply['success'] ?? false) === true && ($reply['replayed'] ?? false) === true
            && ($reply['receipt_unavailable'] ?? false) === true
            && (int) ($reply['transaction_id'] ?? 0) === $originalId
            && ($reply['invoice_number'] ?? null) === $original['invoice_number']
            && empty($reply['receipt_url']) && empty($reply['share_url'])
            && empty($reply['auto_print']) && empty($reply['kot_pending']), 'Late concurrent retry did not acknowledge the original deleted receipt');
    }
    proof($before == snapshot((int) $company->id, (int) $product->id), 'Late retries changed sale/payment/history/stock/fiscal/print evidence');
    Http::assertNothingSent();
    echo "PASS: native POS simultaneous retries acknowledge the original deleted Local cash bill without sale payment close history inventory fiscal or print mutations\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }
    }
    foreach (['', '.ready-a', '.ready-b', '.go'] as $suffix) {
        if (is_file($fixture.$suffix)) {
            unlink($fixture.$suffix);
        }
    }
}
