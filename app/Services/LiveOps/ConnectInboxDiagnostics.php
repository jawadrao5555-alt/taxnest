<?php

namespace App\Services\LiveOps;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConnectInboxDiagnostics
{
    private const SERVICES = [
        'fbr_pos' => 'IMS',
        'fbr_di' => 'FBR DI',
        'pra_eims' => 'PRA EIMS',
    ];

    private const ENVIRONMENTS = ['sandbox', 'production'];

    private const SAMPLE_LIMIT = 100;

    public function read(int $company, int $branch, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! Schema::hasColumns('connect_invoice_inbox', [
            'id', 'company_id', 'branch_id', 'service', 'environment', 'status', 'created_at',
        ])) {
            return ['state' => 'unavailable', 'routes' => []];
        }

        if ($branch < 1 || ! DB::table('branches')->where('id', $branch)->where('company_id', $company)->exists()) {
            return ['state' => 'unavailable', 'routes' => []];
        }

        $routes = [];
        foreach (self::SERVICES as $service => $label) {
            foreach (self::ENVIRONMENTS as $environment) {
                $sample = DB::table('connect_invoice_inbox')
                    ->where('company_id', $company)->where('branch_id', $branch)
                    ->where('service', $service)->where('environment', $environment)
                    ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                    ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SAMPLE_LIMIT + 1)
                    ->get(['status', 'created_at']);

                $counts = ['received' => 0, 'queued' => 0, 'other_unverified' => 0];
                $oldestQueued = null;
                foreach ($sample->take(self::SAMPLE_LIMIT) as $row) {
                    $bucket = in_array($row->status, ['received', 'queued'], true) ? $row->status : 'other_unverified';
                    $counts[$bucket]++;
                    if ($bucket === 'queued') {
                        $oldestQueued = $row->created_at;
                    }
                }

                $routes[] = [
                    'service' => $label,
                    'environment' => $environment,
                    'counts' => $counts,
                    'oldest_sampled_queue_entry_at' => $oldestQueued,
                    'truncated' => $sample->count() > self::SAMPLE_LIMIT,
                ];
            }
        }

        return ['state' => 'sampled', 'routes' => $routes];
    }
}
