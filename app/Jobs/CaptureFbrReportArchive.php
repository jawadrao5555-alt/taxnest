<?php

namespace App\Jobs;

use App\Http\Controllers\FbrPosController;
use App\Services\FbrReportArchiveScope;
use App\Services\PosFinancialHistory;
use App\Services\PosReconciliationArchive;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CaptureFbrReportArchive implements ShouldQueue
{
    use Queueable;

    private const SOURCES = ['fbr-sales', 'fbr-tax'];
    public const CAPTURE_TIMEOUT = 300;

    public $tries = 3;
    public $timeout = self::CAPTURE_TIMEOUT;

    public function __construct(public string $archiveId)
    {
    }

    public function handle(): void
    {
        if (!PosReconciliationArchive::processQueuedReport($this->archiveId, self::SOURCES, static function (object $report): void {
            PosReconciliationArchive::captureQueuedReport($report, static function (callable $emit) use ($report): void {
                $filters = json_decode($report->filters, true, flags: JSON_THROW_ON_ERROR);
                $scope = FbrReportArchiveScope::fromAuthorizedArchive($report, $filters);
                $controller = new FbrPosController();
                $request = Request::create('/fbr-pos/tax-reports', 'GET', array_filter([
                    'date_from' => $report->date_from,
                    'date_to' => $report->date_to,
                    'branch_id' => $filters['branch_id'] ?? null,
                    'bill_type' => $filters['bill_type'] ?? null,
                ], static fn ($value) => $value !== null));
                PosFinancialHistory::consistentReportRead(static function () use ($report, $scope, $controller, $request, $emit): void {
                    $rows = $report->source === 'fbr-tax'
                        ? $controller->fbrTaxSummaryExportRows($request, typed: true, archiveScope: $scope)
                        : $controller->fbrSalesExportRows($request, Carbon::parse($report->date_from)->startOfDay(),
                            Carbon::parse($report->date_to)->endOfDay(), typed: true, archiveScope: $scope);
                    foreach ($rows as $row) $emit($row);
                });
            });
        })) {
            $this->release(30);
            return;
        }

        if (DB::table(PosReconciliationArchive::TABLE)->where('id', $this->archiveId)
            ->whereIn('source', self::SOURCES)->where('status', 'building')
            ->where('expires_at', '>', now())->exists()) {
            BuildPosReconciliationArchive::dispatch($this->archiveId)->onConnection($this->connection);
        }
    }

    public function failed(?\Throwable $error): void
    {
        PosReconciliationArchive::processQueuedReport($this->archiveId, self::SOURCES, static function (object $report): void {
            PosReconciliationArchive::finishQueuedReport($report, 'failed');
        });
    }
}
