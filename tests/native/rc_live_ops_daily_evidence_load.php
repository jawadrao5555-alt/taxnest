<?php

declare(strict_types=1);

$database = getenv('DB_DATABASE') ?: '';
$socket = getenv('DB_SOCKET') ?: '';
if (getenv('APP_ENV') !== 'rc-mariadb' || ! getenv('LD_PRELOAD')
    || ! preg_match('/^taxnest_rc_[a-z0-9_]+_full$/D', $database)
    || ! preg_match('#^/tmp/taxnest-rc-mariadb-[a-z0-9_]+/run/mariadb.sock$#D', $socket)) {
    fwrite(STDERR, "FAIL unsafe Daily Ops load target\n");
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Company;
use App\Services\LiveOps\AdminDailyEvidence;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$verify = static function (array $report): void {
    $expected = [
        'pos.sales' => ['Limited', 5000],
        'di.sales' => ['Recorded', 1200],
        'fbrpos.sales' => ['Recorded', 800],
        'health.platform_audit' => ['Recorded', 400],
    ];
    foreach ($expected as $source => [$state, $count]) {
        $actual = $report['sources'][$source] ?? null;
        if (($actual['state'] ?? null) !== $state || (int) ($actual['count'] ?? -1) !== $count) {
            throw new RuntimeException("Daily Ops source mismatch: {$source}");
        }
    }
    if (str_contains(json_encode($report), 'PRIVATE')) {
        throw new RuntimeException('Daily Ops exposed a non-shareable marker.');
    }
};

if (($argv[1] ?? '') === 'worker') {
    [$from, $to, $barrier, $index] = array_slice($argv, 2);
    if (! ctype_digit($index) || ! str_starts_with($barrier, dirname($socket).'/daily-evidence-')) {
        throw new RuntimeException('Unsafe Daily Ops worker identity.');
    }
    file_put_contents($barrier.'.ready-'.$index, 'ready');
    $until = microtime(true) + 20;
    while (! is_file($barrier)) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Daily Ops worker barrier timeout.');
        }
        usleep(10000);
    }

    $reader = app(AdminDailyEvidence::class);
    $verify($reader->read(['date_from' => $from, 'date_to' => $to]));
    $durations = [];
    $queries = [];
    for ($run = 0; $run < 3; $run++) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $started = hrtime(true);
        try {
            $report = $reader->read(['date_from' => $from, 'date_to' => $to]);
            $durations[] = (hrtime(true) - $started) / 1_000_000;
            $queries[] = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $verify($report);
    }
    file_put_contents($barrier.'.result-'.$index, json_encode(compact('durations', 'queries'), JSON_THROW_ON_ERROR));
    exit(0);
}

$suffix = bin2hex(random_bytes(8));
$from = '2034-06-25';
$to = '2034-07-01';
$stamp = $to.' 12:00:00';
$sparseStamp = $from.' 12:00:00';
$companies = [];
$processes = [];
$barrier = dirname($socket).'/daily-evidence-'.$suffix;

$insertChunks = static function (string $table, array $rows): void {
    foreach (array_chunk($rows, 250) as $chunk) {
        DB::table($table)->insert($chunk);
    }
};

try {
    foreach (['pos', 'di', 'fbrpos', 'erps'] as $product) {
        $companies[$product] = Company::create([
            'name' => 'Synthetic Daily Ops '.$product.' '.$suffix,
            'ntn' => strtoupper(substr($product, 0, 3)).$suffix,
            'product_type' => $product,
        ]);
    }
    DB::table('companies')->where('id', $companies['erps']->id)->update(['erps_vertical' => 'health']);

    $rows = [];
    for ($i = 0; $i < 5001; $i++) {
        $rows[] = [
            'company_id' => $companies['pos']->id,
            'invoice_number' => 'RC-DAILY-POS-'.$suffix.'-'.$i,
            'status' => 'completed',
            'subtotal' => 1,
            'total_amount' => 1,
            'payment_method' => 'cash',
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];
    }
    $insertChunks('pos_transactions', $rows);
    $insertChunks('pos_transactions', [[
        'company_id' => $companies['pos']->id,
        'invoice_number' => 'RC-DAILY-POS-SPARSE-'.$suffix,
        'status' => 'completed',
        'subtotal' => 1,
        'total_amount' => 1,
        'payment_method' => 'cash',
        'created_at' => $sparseStamp,
        'updated_at' => $sparseStamp,
    ]]);

    $rows = [];
    for ($i = 0; $i < 1200; $i++) {
        $rows[] = [
            'company_id' => $companies['di']->id,
            'invoice_number' => 'RC-DAILY-DI-'.$suffix.'-'.$i,
            'status' => 'draft',
            'buyer_name' => 'Synthetic buyer',
            'total_amount' => 1,
            'created_at' => $i % 2 ? $stamp : $sparseStamp,
            'updated_at' => $stamp,
        ];
    }
    $insertChunks('invoices', $rows);

    $rows = [];
    for ($i = 0; $i < 800; $i++) {
        $rows[] = [
            'company_id' => $companies['fbrpos']->id,
            'invoice_number' => 'RC-DAILY-FBR-'.$suffix.'-'.$i,
            'status' => 'completed',
            'subtotal' => 1,
            'total_amount' => 1,
            'payment_method' => 'cash',
            'created_at' => $i % 2 ? $stamp : $sparseStamp,
            'updated_at' => $stamp,
        ];
    }
    $insertChunks('fbr_pos_transactions', $rows);

    $rows = [];
    for ($i = 0; $i < 400; $i++) {
        $rows[] = [
            'company_id' => $companies['erps']->id,
            'action' => 'synthetic_daily_read',
            'entity_type' => 'synthetic',
            'entity_id' => $i + 1,
            'sha256_hash' => hash('sha256', $suffix.'-'.$i),
            'created_at' => $i % 2 ? $stamp : $sparseStamp,
        ];
    }
    $insertChunks('audit_logs', $rows);

    $plan = DB::select('EXPLAIN SELECT created_at FROM pos_transactions WHERE company_id = ? AND created_at >= ? AND created_at < ? LIMIT 5001', [
        $companies['pos']->id, $from.' 00:00:00', '2034-07-02 00:00:00',
    ]);
    if (! isset($plan[0]) || empty($plan[0]->key) || (int) $plan[0]->rows > 7000) {
        throw new RuntimeException('Daily Ops POS date scope did not use a bounded MariaDB index plan.');
    }

    foreach ([1, 2, 3] as $index) {
        $process = new Process([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, 'worker', $from, $to, $barrier, (string) $index]);
        $process->setTimeout(45);
        $process->start();
        $processes[] = $process;
    }
    $until = microtime(true) + 20;
    while (count(glob($barrier.'.ready-*')) !== count($processes)) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Daily Ops workers did not reach the barrier.');
        }
        usleep(10000);
    }
    file_put_contents($barrier, 'go');

    $durations = [];
    $queryCounts = [];
    foreach ($processes as $index => $process) {
        $process->wait();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Daily Ops worker failed: '.$process->getErrorOutput());
        }
        $result = json_decode(file_get_contents($barrier.'.result-'.($index + 1)), true, flags: JSON_THROW_ON_ERROR);
        array_push($durations, ...$result['durations']);
        array_push($queryCounts, ...$result['queries']);
    }
    sort($durations);
    $p95 = $durations[(int) ceil(count($durations) * 0.95) - 1];
    if ($p95 > 4000 || max($queryCounts) > 100) {
        throw new RuntimeException('Daily Ops concurrent MariaDB read exceeded its bounded acceptance envelope.');
    }
    printf("PASS: native Daily Ops 7-day multi-product concurrent reads use an indexed bounded plan; p95=%.2fms max_queries=%d\n", $p95, max($queryCounts));
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    foreach (glob($barrier.'*') ?: [] as $file) {
        @unlink($file);
    }
    if ($companies !== []) {
        $ids = array_map(static fn (Company $company): int => (int) $company->id, $companies);
        DB::table('audit_logs')->whereIn('company_id', $ids)->delete();
        DB::table('fbr_pos_transactions')->whereIn('company_id', $ids)->delete();
        DB::table('invoices')->whereIn('company_id', $ids)->delete();
        DB::table('pos_transactions')->whereIn('company_id', $ids)->delete();
        DB::table('companies')->whereIn('id', $ids)->delete();
    }
}
