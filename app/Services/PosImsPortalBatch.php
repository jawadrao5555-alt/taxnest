<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PosImsSubmission;
use Illuminate\Support\Facades\DB;

/** Match an owner-reviewed Live report against existing acknowledgements. No fiscal transport. */
final class PosImsPortalBatch
{
    public function __construct(private PosImsReportingService $reporting) {}

    public function preview(int $companyId, array $rows): array
    {
        return $this->matchRows($companyId, $rows, false);
    }

    /** The caller binds the reviewed report digest and IDs to the owner and company. */
    public function apply(int $companyId, int $actor, array $rows, string $digest, array $expectedIds): int
    {
        abort_unless($actor > 0 && preg_match('/^[a-f0-9]{64}$/D', $digest), 422);

        return DB::transaction(function () use ($companyId, $actor, $rows, $digest, $expectedIds) {
            Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            $results = $this->matchRows($companyId, $rows, true);
            $ids = array_column(array_filter($results, fn ($row) => $row['status'] === 'match'), 'id');
            sort($ids);
            sort($expectedIds);
            abort_unless($ids && $ids === $expectedIds, 409, 'The matching invoices changed. Preview the report again.');

            foreach ($results as $i => $result) {
                if ($result['status'] !== 'match') {
                    continue;
                }
                $evidence = $rows[$i];
                $evidence['pos_id'] = (int) $evidence['pos_id'];
                $evidence['confirm_portal'] = true;
                $evidence['evidence_note'] = 'Owner reviewed the eFBR Live report and confirmed the matching invoices.';
                $this->reporting->reconcilePortal($companyId, $result['id'], $actor, $evidence, $digest);
            }

            return count($ids);
        });
    }

    private function matchRows(int $companyId, array $rows, bool $lock): array
    {
        abort_unless(array_is_list($rows) && count($rows) <= PosImsPortalReport::MAX_ROWS, 422);
        $query = PosImsSubmission::where('company_id', $companyId)
            ->where('environment', 'production')
            ->whereIn('fiscal_number', array_column($rows, 'fiscal_number'))
            ->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $records = $query->get(['id', 'state', 'fiscal_number', 'payload'])
            ->groupBy(fn ($record) => strtoupper($record->fiscal_number));

        $references = $identities = [];
        foreach ($rows as $i => $row) {
            $references[$i] = strtoupper($row['fiscal_number']);
            $identities[$i] = implode('|', [(int) $row['pos_id'], $row['invoice_date'], $row['usin'], $row['invoice_type']]);
        }
        $counts = array_count_values($references);
        $identityCounts = array_count_values($identities);
        $results = [];
        foreach ($rows as $i => $row) {
            $key = $references[$i];
            $candidates = $records->get($key);
            $id = null;
            $status = 'conflict';
            if ($counts[$key] === 1 && $identityCounts[$identities[$i]] === 1) {
                if (!$candidates) {
                    $status = 'unmatched';
                } elseif ($candidates->count() === 1) {
                    $record = $candidates->first();
                    if ($record->fiscal_number === $row['fiscal_number'] && self::agrees($row, $record->payload ?? [])) {
                        $status = match ($record->state) {
                            'local_accepted' => 'match',
                            'accepted' => 'already',
                            default => 'conflict',
                        };
                        if ($status === 'match') {
                            $id = (int) $record->id;
                        }
                    }
                }
            }
            $results[] = ['number' => $row['fiscal_number'], 'usin' => $row['usin'], 'status' => $status, 'id' => $id];
        }

        return $results;
    }

    public static function agrees(array $row, array $payload): bool
    {
        if ($row['environment'] !== 'production'
            || !ImsNumberOnlyAcknowledgement::matchesPosId($row['fiscal_number'], (string) $row['pos_id'])
            || (int) $row['pos_id'] !== (int) ($payload['POSID'] ?? 0)
            || $row['usin'] !== ($payload['USIN'] ?? null)
            || $row['invoice_date'] !== substr($payload['DateTime'] ?? '', 0, 10)
            || (string) $row['invoice_type'] !== (string) ($payload['InvoiceType'] ?? '')) {
            return false;
        }
        // The customer receipt may include a separate POS fee. Only compare the frozen IMS amounts.
        foreach (['sale_value' => 'TotalSaleValue', 'tax_charged' => 'TotalTaxCharged',
            'total_amount' => 'TotalBillAmount', 'quantity' => 'TotalQuantity',
            'discount' => 'Discount', 'further_tax' => 'FurtherTax'] as $input => $field) {
            $value = self::decimal($row[$input] ?? null);
            if ($value === null || $value !== self::decimal($payload[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** Exact decimal equality without converting null to zero or rounding a near miss. */
    private static function decimal(mixed $value): ?string
    {
        if (!is_numeric($value) || !preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', (string) $value, $parts)) {
            return null;
        }

        return (ltrim($parts[1], '0') ?: '0').'.'.rtrim($parts[2] ?? '', '0');
    }
}
