<?php

namespace App\Jobs;

use App\Http\Controllers\WhtReportController;
use App\Services\PosFinancialHistory;
use App\Services\PosReconciliationArchive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CaptureDiReportArchive implements ShouldQueue
{
    use Queueable;

    public const CAPTURE_TIMEOUT = 300;

    public $tries = 3;
    public $timeout = self::CAPTURE_TIMEOUT;

    public function __construct(public string $archiveId)
    {
    }

    public function handle(): void
    {
        if (!PosReconciliationArchive::processQueuedReport($this->archiveId, ['di-wht', 'di-annual'], static function (object $report): void {
            PosReconciliationArchive::captureQueuedReport($report, static function (callable $emit) use ($report): void {
                $fields = json_decode($report->filters, true, flags: JSON_THROW_ON_ERROR);
                $fields['status'] = $report->tab;
                if ($report->source === 'di-wht') {
                    $fields['from_date'] = $report->date_from;
                    $fields['to_date'] = $report->date_to;
                } else {
                    $fields['year'] = (int) substr($report->date_from, 0, 4);
                }
                $request = Request::create('/reports/archives', 'GET', $fields);
                PosFinancialHistory::consistentReportRead(static function () use ($report, $request, $emit): void {
                    foreach ((new WhtReportController())->sealedReportRows($request, $report->source, (int) $report->company_id) as $row) {
                        $emit($row);
                    }
                });
            });
        })) {
            $this->release(30);
            return;
        }

        // A failed follow-on enqueue can retry without recapturing sealed data.
        if (DB::table(PosReconciliationArchive::TABLE)->where('id', $this->archiveId)
            ->whereIn('source', ['di-wht', 'di-annual'])->where('status', 'building')
            ->where('expires_at', '>', now())->exists()) {
            BuildPosReconciliationArchive::dispatch($this->archiveId)->onConnection($this->connection);
        }
    }

    public function failed(?\Throwable $error): void
    {
        PosReconciliationArchive::processQueuedReport($this->archiveId, ['di-wht', 'di-annual'], static function (object $report): void {
            PosReconciliationArchive::finishQueuedReport($report, 'failed');
        });
    }
}
