<?php

declare(strict_types=1);

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$report = [
    'timestamp' => '2026-12-09T03:23:00Z',
    'data' => [
        'database_health' => ['connection_ok' => true],
        'queue_worker_health' => ['heartbeat_stale' => false, 'heartbeat_at' => '2026-12-09T03:22:00+00:00', 'heartbeat_availability' => 'measured'],
        'scheduler_health' => ['heartbeat_stale' => false, 'heartbeat_at' => '2026-12-09T03:22:00+00:00', 'heartbeat_availability' => 'measured'],
        'overall' => [
            'reasons' => ['critical' => [], 'attention' => ['One listed shop needs review.']],
            'unknown' => ['FBR POS and DI company-level evidence needs a company selection.'],
            'recommended_owner_actions' => ['Open the flagged company and compare its dated evidence.'],
        ],
    ],
];
$dailyEvidence = [
    'samples' => [[
        'coverage_status' => 'Healthy',
        'observed' => 1,
        'expected' => 1,
        'missing' => 0,
        'last_verified_at' => '2026-12-09 08:15:00 Asia/Karachi',
    ]],
    'history' => ['days' => [[
        'ok' => 1,
        'failed' => 0,
        'missing' => 0,
    ]]],
];

if (isset($argv[1])) {
    $dailyEvidence['history'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
}

if (isset($argv[2])) {
    $dailyEvidence['samples'] = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
}

if (isset($argv[3])) {
    $report['data']['queue_worker_health'] = $report['data']['scheduler_health'] =
        json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
}

echo view('saas-admin.live-ops.daily-status-board', compact('report', 'dailyEvidence'))->render();
