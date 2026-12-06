<?php

namespace App\Services\LiveOps;

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stored receipt status only. A diagnostic never queues or retrieves a fiscal submission. */
final class CollectionReceiptDiagnostics
{
    private const LIMIT = 15;

    public function read(Company $company, array $scope): array
    {
        $school = $company->isSchoolFeePilot();
        $table = $school ? 'school_fee_receipts' : 'hospital_payments';
        $category = $school ? 'school' : 'hospital';
        $columns = ['id', 'company_id', 'branch_id', 'collected_at', 'fiscal_route_snapshot', 'fbr_status', 'fbr_pos_transaction_id'];

        $result = ['state' => 'Missing', 'total' => null, 'receipts' => []];
        if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns)) {
            return $result;
        }

        try {
            $query = DB::table($table)->where('company_id', $company->id)
                ->where('collected_at', '>=', $scope['date_from'].' 00:00:00')
                ->where('collected_at', '<', Carbon::parse($scope['date_to'])->addDay()->toDateString().' 00:00:00');
            if (isset($scope['branch_id'])) {
                $query->where('branch_id', $scope['branch_id']);
            }
            $total = $query->count();
            $receipts = $query->orderByDesc('collected_at')->orderByDesc('id')->limit(self::LIMIT)
                ->get($columns)->map(fn (object $row) => [
                    'id' => (int) $row->id,
                    'at' => $row->collected_at,
                    'status' => $this->status($row, (int) $company->id, $category),
                ])->all();
        } catch (QueryException) {
            return $result;
        }

        return [
            'state' => $total === 0 ? 'Measured zero' : 'Measured',
            'total' => $total,
            'receipts' => $receipts,
        ];
    }

    private function status(object $row, int $companyId, string $category): string
    {
        $snapshot = json_decode($row->fiscal_route_snapshot ?? 'null', true);
        if (!is_array($snapshot) || ($snapshot['company_id'] ?? null) !== $companyId
            || ($snapshot['category'] ?? null) !== $category) {
            return 'Original route missing';
        }
        if (($snapshot['route'] ?? null) === 'off') {
            return 'Not applicable · local-only receipt';
        }
        if (($snapshot['route'] ?? null) !== 'ims' || ($snapshot['eligible'] ?? false) !== true) {
            return 'Unsupported receipt route';
        }

        return match ($row->fbr_status) {
            'submitted' => 'Stored submission',
            'failed' => 'Stored failure',
            'config_error' => 'Configuration error',
            'verification_pending' => 'Verification pending',
            'pending', 'queued' => $row->fbr_pos_transaction_id ? 'Awaiting fiscal status' : 'Fiscal queue entry missing',
            null, '' => $row->fbr_pos_transaction_id ? 'Fiscal status missing' : 'Fiscal queue entry missing',
            default => 'Unknown fiscal status',
        };
    }
}
