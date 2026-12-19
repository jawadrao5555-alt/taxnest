<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\PosFinancialHistory;
use App\Services\PosReconciliationArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** DI tenant archives retain the report's existing whole-company scope, not a POS branch or guard. */
final class DiReportArchiveController extends PosController
{
    protected function archiveRoutePrefix(): string
    {
        return 'reports.archive';
    }

    private function diActor(): array
    {
        abort_unless(Schema::hasTable(PosReconciliationArchive::TABLE), 503);
        $actor = auth('web')->user();
        abort_unless($actor && (int) $actor->company_id === (int) app('currentCompanyId'), 403);
        return [Company::findOrFail($actor->company_id), $actor];
    }

    public function createReconciliationArchive(Request $request)
    {
        [$company, $actor] = $this->diActor();
        $fields = $request->validate([
            'source' => ['required', 'in:di-wht,di-annual'],
            'status' => ['required', 'in:production,draft'],
            'view' => ['required', 'in:whole,partywise'],
            'party' => ['nullable', 'string', 'max:255'],
            'from_date' => ['required_if:source,di-wht', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['required_if:source,di-wht', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'year' => ['required_if:source,di-annual', 'nullable', 'integer', 'between:1000,9999'],
        ]);
        $source = $fields['source'];
        $status = $fields['status'];
        $key = PosReconciliationArchive::diScopeKey($company, $actor, $source, $status);
        abort_if($key === null, 403);
        $period = $source === 'di-wht' ? [$fields['from_date'], $fields['to_date']]
            : [sprintf('%04d-01-01', $fields['year']), sprintf('%04d-12-31', $fields['year'])];
        $scope = [
            'company_id' => $company->id, 'actor_id' => $actor->id, 'branch_id' => null, 'scope_key' => $key,
            'date_from' => $period[0], 'date_to' => $period[1], 'tab' => $status, 'source' => $source,
            'cashier_scope' => 'di-company-report', 'filters' => json_encode($fields, JSON_THROW_ON_ERROR),
            'source_complete' => true, 'gap_count' => 0,
        ];
        if (PosReconciliationArchive::supportsQueuedDiCapture()) {
            $id = PosReconciliationArchive::queueDiCapture($scope);

            return redirect()->route($this->archiveRoutePrefix().'.status', $id);
        }
        // Keep the existing archive path where admission and enqueue cannot commit atomically.
        $capture = Request::create('/reports/archives', 'GET', $fields);
        $id = PosReconciliationArchive::capture($scope, static function (callable $emit) use ($capture, $source) {
            PosFinancialHistory::consistentReportRead(static function () use ($capture, $source, $emit) {
                foreach ((new WhtReportController())->sealedReportRows($capture, $source) as $row) $emit($row);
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
        [$company, $actor] = $this->diActor();
        $row = DB::table(PosReconciliationArchive::TABLE)->where('id', $archive)
            ->where('company_id', $company->id)->where('actor_id', $actor->id)
            ->whereIn('source', ['di-wht', 'di-annual'])->where('expires_at', '>', now())->first();
        abort_unless($row, 404);
        $key = PosReconciliationArchive::diScopeKey($company, $actor, $row->source, $row->tab);
        abort_unless($key !== null && hash_equals($row->scope_key, $key), 404);

        return $row;
    }
}
