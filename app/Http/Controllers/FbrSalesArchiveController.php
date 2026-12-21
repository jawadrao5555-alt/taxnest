<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\BranchContextService;
use App\Services\PosFinancialHistory;
use App\Services\PosReconciliationArchive;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FbrSalesArchiveController extends PosController
{
    use \App\Http\Controllers\Concerns\FbrPlanGate;

    protected function archiveRoutePrefix(): string
    {
        return 'fbrpos.sales-archive';
    }

    private function fbrArchiveActor(): array
    {
        abort_unless(Schema::hasTable(PosReconciliationArchive::TABLE), 503);
        $actor = auth('fbrpos')->user();
        abort_unless($actor && (int) $actor->company_id === (int) app('currentCompanyId'), 403);
        $company = Company::findOrFail($actor->company_id);
        return [$company, $actor, app(BranchContextService::class)->getActiveBranchId()];
    }

    public function createReconciliationArchive(Request $request)
    {
        if ($r = $this->fbrPlanGate('reports_enabled')) return $r;
        [$company, $actor, $branch] = $this->fbrArchiveActor();
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', 'in:fbr-sales,fbr-tax'],
            'bill_type' => ['nullable', 'in:sales,returns'],
        ]);
        $source = $data['source'] ?? 'fbr-sales';
        abort_if($source === 'fbr-sales' && isset($data['bill_type']), 422);
        $explicit = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $key = PosReconciliationArchive::fbrSalesScopeKey($company, $actor, $branch, $explicit, $source);
        abort_if($key === null, 403);
        $scope = [
            'company_id' => $company->id, 'actor_id' => $actor->id, 'branch_id' => $branch, 'scope_key' => $key,
            'date_from' => $data['from'], 'date_to' => $data['to'], 'tab' => $source === 'fbr-tax' ? 'summary' : 'sales', 'source' => $source,
            'cashier_scope' => in_array($actor->pos_role, ['pos_cashier', 'local_viewer'], true) ? (string) $actor->id : 'report-policy',
            'filters' => json_encode(['branch_id' => $explicit, 'bill_type' => $data['bill_type'] ?? null], JSON_THROW_ON_ERROR),
            'source_complete' => true, 'gap_count' => 0,
        ];
        if (PosReconciliationArchive::supportsQueuedFbrCapture()) {
            $id = PosReconciliationArchive::queueFbrCapture($scope);
            return redirect()->route($this->archiveRoutePrefix().'.status', $id);
        }

        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        $current = new FbrPosController();
        $taxRequest = Request::create('/fbr-pos/tax-reports', 'GET', array_filter([
            'date_from' => $data['from'], 'date_to' => $data['to'], 'branch_id' => $explicit,
            'bill_type' => $data['bill_type'] ?? null,
        ], static fn ($value) => $value !== null));
        $id = PosReconciliationArchive::capture($scope, static function (callable $emit) use ($request, $from, $to, $current, $source, $taxRequest) {
            PosFinancialHistory::consistentReportRead(static function () use ($request, $from, $to, $current, $source, $taxRequest, $emit) {
                $rows = $source === 'fbr-tax' ? $current->fbrTaxSummaryExportRows($taxRequest, typed: true)
                    : $current->fbrSalesExportRows($request, $from, $to, typed: true);
                foreach ($rows as $row) $emit($row);
            });
        });
        try {
            if (config('queue.default') !== 'sync') \App\Jobs\BuildPosReconciliationArchive::dispatch($id);
        } catch (\Throwable $error) {
            report($error);
        }

        return redirect()->route($this->archiveRoutePrefix().'.status', $id);
    }

    protected function scopedReconciliationArchive(string $archive): object
    {
        [$company, $actor, $branch] = $this->fbrArchiveActor();
        $row = DB::table(PosReconciliationArchive::TABLE)->where('id', $archive)
            ->where('company_id', $company->id)->where('actor_id', $actor->id)
            ->whereIn('source', ['fbr-sales', 'fbr-tax'])->where('expires_at', '>', now())->first();
        abort_unless($row, 404);
        $filters = json_decode($row->filters ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $explicit = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $key = PosReconciliationArchive::fbrSalesScopeKey($company, $actor, $branch, $explicit, $row->source);
        abort_unless($key !== null && hash_equals($row->scope_key, $key), 404);

        return $row;
    }
}
