<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PosRider;
use App\Models\PosRiderSettlement;
use App\Models\PosTransaction;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PosShopCashSettlement
{
    public static function canReview(int $companyId, ?User $actor): bool
    {
        return $actor && (int) $actor->company_id === $companyId
            && ($actor->role === 'company_admin' || in_array($actor->pos_role, ['pos_admin', 'pos_manager', 'pos_cashier', 'pos_delivery'], true))
            && !session()->has('impersonation');
    }

    public static function authorize(int $companyId, ?User $actor): void
    {
        abort_unless(self::canReview($companyId, $actor), 403);
        abort_unless(Schema::hasColumn('pos_rider_settlements', 'receipt_key'), 503, 'Cash receipt update is not available yet.');
    }

    public static function eligible(int $companyId, User $actor)
    {
        self::authorize($companyId, $actor);
        $query = PosTransaction::withoutGlobalScope('hide_archived')->where('company_id', $companyId)
            ->whereNull('rider_id')->whereNull('rider_settlement_id')->where('payment_method', 'cash')
            ->where('status', 'completed')
            ->where(fn ($q) => $q->whereNull('transaction_type')->orWhere('transaction_type', 'sale'))
            ->where(fn ($q) => $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local'))
            ->where(fn ($q) => $q->whereNull('delivery_status')->orWhere('delivery_status', '!=', 'returned'))
            ->where(function ($q) {
                $q->where('order_type', 'delivery');
                if (Schema::hasColumn('pos_transactions', 'has_delivery_items')) $q->orWhere('has_delivery_items', true);
            })
            ->whereRaw(PosRider::remainingExpr('pos_transactions') . ' > 0');
        if (Schema::hasColumn('pos_transactions', 'branch_id')) app(BranchContextService::class)->applyToQuery($query);
        $scope = $actor->posBillingScopeExplicit();
        if ($scope === 'local') {
            $query->whereNull('pra_status')->whereNull('pra_invoice_number');
        } elseif ($scope === 'pra') {
            $query->where(fn ($q) => $q->whereNotNull('pra_status')->orWhereNotNull('pra_invoice_number'));
        }

        return $query;
    }

    public static function cashSummary(Builder $eligible): array
    {
        $remaining = PosRider::remainingExpr('pos_transactions');
        $row = (clone $eligible)->reorder()->toBase()
            ->selectRaw("COUNT(*) as bills, COALESCE(SUM(ROUND($remaining, 2)), 0) as amount")->first();

        return ['count' => (int) $row->bills, 'amount' => round((float) $row->amount, 2)];
    }

    /** Apply the same safe list filters used by the shop-cash screen. */
    public static function applyScopeFilters(Builder $query, array $filters): Builder
    {
        $filters = self::normalizeScopeFilters($filters);
        if ($filters['from'] !== null) $query->where('business_date', '>=', $filters['from']);
        if ($filters['to'] !== null) $query->where('business_date', '<=', $filters['to']);
        if ($filters['reference'] !== null) {
            $reference = strtr($filters['reference'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("invoice_number LIKE ? ESCAPE '!'", ['%'.$reference.'%']);
        }

        return $query;
    }

    private static function normalizeScopeFilters(array $filters): array
    {
        $date = static fn ($value) => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value)
            ? $value : null;
        $reference = isset($filters['reference']) && is_string($filters['reference'])
            ? trim($filters['reference']) : '';

        return [
            'from' => $date($filters['from'] ?? null),
            'to' => $date($filters['to'] ?? null),
            'reference' => $reference !== '' ? substr($reference, 0, 100) : null,
        ];
    }

    public static function previewAll(Builder $query, int $companyId, User $actor, array $filters = []): ?array
    {
        self::authorize($companyId, $actor);
        $bills = (clone $query)->reorder('id')->get();
        if ($bills->isEmpty()) {
            return null;
        }

        $selection = self::selection($bills);
        $summary = ['count' => $bills->count(), 'amount' => array_sum($selection) / 100, 'token' => null];
        if ($bills->pluck('branch_id')->unique()->count() !== 1) {
            return $summary;
        }

        $summary['token'] = Crypt::encryptString(json_encode([
            'purpose' => 'shop-cash-all',
            'company' => $companyId,
            'actor' => (int) $actor->id,
            'expires' => now()->addMinutes(20)->timestamp,
            'key' => (string) Str::uuid(),
            'ids' => array_keys($selection),
            'cents' => array_sum($selection),
            'digest' => self::fingerprint($selection),
            'scope' => self::normalizeScopeFilters($filters),
        ], JSON_THROW_ON_ERROR));

        return $summary;
    }

    public static function receiveAll(int $companyId, User $actor, string $token): PosRiderSettlement
    {
        self::authorize($companyId, $actor);
        try {
            $preview = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            $preview = [];
        }
        if (($preview['purpose'] ?? null) !== 'shop-cash-all' || $preview['company'] !== $companyId
            || $preview['actor'] !== (int) $actor->id || $preview['expires'] <= now()->timestamp) {
            throw ValidationException::withMessages(['settlement_preview' => 'The settlement preview is invalid or expired. Review the bills again.']);
        }

        return self::receive($companyId, $actor, $preview['ids'], $preview['cents'] / 100, $preview['key'], $preview['digest'], $preview['scope'] ?? []);
    }

    private static function selection(Collection $bills): array
    {
        return $bills->mapWithKeys(fn ($bill) => [
            (int) $bill->id => (int) round(PosRider::remainingAmount($bill) * 100),
        ])->all();
    }

    private static function fingerprint(array $selection): string
    {
        ksort($selection, SORT_NUMERIC);

        return hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
    }

    public static function receive(int $companyId, User $actor, array $ids, float $expectedAmount, string $key, ?string $previewFingerprint = null, array $filters = []): PosRiderSettlement
    {
        self::authorize($companyId, $actor);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if (!$ids || ($previewFingerprint === null && count($ids) > 200) || $expectedAmount <= 0 || !is_finite($expectedAmount)) {
            throw ValidationException::withMessages(['bill_ids' => 'Select eligible bills and confirm their exact cash amount.']);
        }

        $filters = self::normalizeScopeFilters($filters);

        return DB::transaction(function () use ($companyId, $actor, $ids, $expectedAmount, $key, $previewFingerprint, $filters) {
            // Serialize duplicate keys and day-close deletion before locking bills in ID order.
            Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            $prior = PosRiderSettlement::where('company_id', $companyId)->where('receipt_key', $key)->first();
            if ($prior) {
                $visible = PosRiderSettlement::where('company_id', $companyId)->whereKey($prior->id);
                app(BranchContextService::class)->applyToQuery($visible);
                abort_unless($visible->exists(), 403);
                $scope = $actor->posBillingScopeExplicit();
                abort_if($scope !== 'both' && collect($prior->allocation ?? [])->contains(fn ($row) => ($row['billing_scope'] ?? null) !== $scope), 403);
                $priorSelection = collect($prior->allocation ?? [])->mapWithKeys(fn ($row) => [
                    (int) $row['bill_id'] => (int) round((float) $row['amount'] * 100),
                ])->all();
                $priorIds = array_keys($priorSelection);
                sort($priorIds);
                if ($prior->receipt_kind !== 'shop' || (int) $prior->settled_by !== (int) $actor->id
                    || $priorIds !== $ids || abs((float) $prior->total_amount - $expectedAmount) > .001
                    || ($previewFingerprint !== null && $previewFingerprint !== self::fingerprint($priorSelection))) {
                    throw ValidationException::withMessages(['receipt_key' => 'This receipt request was already used for a different selection.']);
                }
                return $prior;
            }
            $openQuery = self::applyScopeFilters(self::eligible($companyId, $actor), $filters);
            $openBillCount = (clone $openQuery)->count();
            $bills = (clone $openQuery)->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $selection = self::selection($bills);
            $amount = array_sum($selection) / 100;
            if ($bills->count() !== count($ids) || abs($amount - $expectedAmount) > .001
                || ($previewFingerprint !== null && $previewFingerprint !== self::fingerprint($selection))) {
                throw ValidationException::withMessages(['bill_ids' => 'Selection changed or includes ineligible bills. Refresh the preview; no cash was recorded.']);
            }
            if ($bills->pluck('branch_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['bill_ids' => 'Receive cash for one branch at a time.']);
            }
            $businessDate = PosBusinessDay::current($companyId);
            $receiptData = [
                'company_id' => $companyId, 'rider_id' => null, 'settled_by' => $actor->id,
                'receipt_kind' => 'shop', 'receipt_key' => $key, 'panel' => 'pra',
                'business_date' => $businessDate,
                'branch_id' => $bills->first()->branch_id,
                'total_amount' => $amount, 'bill_count' => $bills->count(),
                'notes' => 'Cash received at shop for selected unassigned final delivery bills.',
                'allocation' => $bills->map(fn ($bill) => [
                    'bill_id' => (int) $bill->id, 'invoice_number' => $bill->invoice_number,
                    'amount' => PosRider::remainingAmount($bill), 'business_date' => $bill->business_date,
                    'branch_id' => $bill->branch_id, 'created_by' => $bill->created_by,
                    'billing_scope' => $bill->pra_status !== null || $bill->pra_invoice_number !== null ? 'pra' : 'local',
                ])->all(),
            ];
            if (Schema::hasColumn('pos_rider_settlements', 'scope_snapshot')) {
                $receiptData['scope_snapshot'] = [
                    'version' => 1,
                    'captured_at' => now()->toIso8601String(),
                    'source' => 'shop',
                    'panel' => 'pra',
                    'business_date' => $businessDate,
                    'billing_scope' => $actor->posBillingScopeExplicit(),
                    'selection_mode' => $previewFingerprint === null ? 'selected' : 'all_preview',
                    'open_bill_count' => (int) $openBillCount,
                    'selected_bill_count' => $bills->count(),
                    'date_from' => $filters['from'],
                    'date_to' => $filters['to'],
                    // The literal may contain a customer-facing reference and is
                    // intentionally not copied into admin diagnostics.
                    'reference_filtered' => $filters['reference'] !== null,
                ];
            }
            $receipt = PosRiderSettlement::create($receiptData);
            PosTransaction::withoutGlobalScope('hide_archived')->where('company_id', $companyId)->whereIntegerInRaw('id', $ids)
                ->update(['rider_settlement_id' => $receipt->id, 'rider_settled_at' => now()]);

            return $receipt;
        });
    }
}
