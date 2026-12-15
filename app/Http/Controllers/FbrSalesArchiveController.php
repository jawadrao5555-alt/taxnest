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
        ]);
        $explicit = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $key = PosReconciliationArchive::fbrSalesScopeKey($company, $actor, $branch, $explicit);
        abort_if($key === null, 403);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        $current = new FbrPosController();
        $id = PosReconciliationArchive::capture([
            'company_id' => $company->id, 'actor_id' => $actor->id, 'branch_id' => $branch, 'scope_key' => $key,
            'date_from' => $data['from'], 'date_to' => $data['to'], 'tab' => 'sales', 'source' => 'fbr-sales',
            'cashier_scope' => in_array($actor->pos_role, ['pos_cashier', 'local_viewer'], true) ? (string) $actor->id : 'report-policy',
            'filters' => json_encode(['branch_id' => $explicit], JSON_THROW_ON_ERROR),
            'source_complete' => true, 'gap_count' => 0,
        ], static function (callable $emit) use ($request, $from, $to, $current) {
            PosFinancialHistory::consistentReportRead(static function () use ($request, $from, $to, $current, $emit) {
                foreach ($current->fbrSalesExportRows($request, $from, $to, typed: true) as $row) $emit($row);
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
            ->where('source', 'fbr-sales')->where('expires_at', '>', now())->first();
        abort_unless($row, 404);
        $filters = json_decode($row->filters ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $explicit = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $key = PosReconciliationArchive::fbrSalesScopeKey($company, $actor, $branch, $explicit);
        abort_unless($key !== null && hash_equals($row->scope_key, $key), 404);

        return $row;
    }
}
