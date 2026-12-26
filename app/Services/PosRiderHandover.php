<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PosDayCloseReport;
use App\Models\PosRider;
use App\Models\PosTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Evidence for one counted rider settlement. Never issues another collection right. */
final class PosRiderHandover
{
    public static function lock(Request $request, int $company, PosRider $rider, $scopedBills): array
    {
        $user = auth('pos')->user();
        abort_unless($user && $user->is_active, 403);

        abort_unless(Schema::hasTable('pos_rider_handovers') && PosDeliveryAccount::ready()
            && Schema::hasTable('pos_delivery_completions'), 503);
        $data = $request->validate([
            'offline_claim' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'bill_ids' => 'required|array|list|size:1',
            'bill_ids.0' => 'required|integer|min:1',
            'received_amount' => 'required|numeric|decimal:0,2|gt:0',
            'handover_reference' => ['required', 'string', 'regex:/^[A-Za-z0-9][-A-Za-z0-9_]{5,63}$/D'],
            'counted_original_cash' => 'accepted',
        ]);
        abort_if($request->boolean('settle_all') || $request->hasAny(['bill_selection', 'notes', 'expected_outstanding']), 422);
        $reference = strtoupper($data['handover_reference']);
        $amount = (int) round($data['received_amount'] * 100);
        Company::whereKey($company)->lockForUpdate()->firstOrFail();
        PosDeliveryAccount::authorizeCollector($company, $user->id);
        $bill = $scopedBills->where('company_id', $company)->where('rider_id', $rider->id)
            ->lockForUpdate()->findOrFail($data['bill_ids'][0]);
        $audit = DB::table('pos_rider_handovers')->where('company_id', $company)
            ->where('transaction_id', $bill->id)->lockForUpdate()->first();
        if ($audit) {
            abort_unless((int) $bill->rider_settlement_id === (int) $audit->settlement_id
                && (int) $audit->rider_id === (int) $rider->id && (int) $audit->counted_by === (int) $user->id
                && $reference === $audit->reference && (int) $audit->amount_cents === $amount
                && hash_equals(hash('sha256', $audit->original_claim), $data['offline_claim']), 409);

            return ['duplicate' => true, 'settlement_id' => $audit->settlement_id];
        }

        $original = self::expiredUncollectedClaim($bill, $company, $data['offline_claim'], $amount);
        abort_if(DB::table('pos_rider_handovers')->where('company_id', $company)->where('reference', $reference)->exists(), 409);

        return ['transaction_id' => $bill->id, 'company_id' => $company, 'rider_id' => $rider->id,
            'counted_by' => $user->id, 'reference' => $reference, 'amount_cents' => $amount,
            'original_claim' => $original, 'created_at' => now()];
    }

    /** Both mutually exclusive decisions must hold the same company and delivery locks. */
    public static function expiredUncollectedClaim(PosTransaction $bill, int $company, string $digest, int $amount): string
    {
        $original = $bill->offline_rider_claim;
        abort_unless(is_string($original) && hash_equals(hash('sha256', $original), $digest), 409);
        $grant = json_decode($original, true);
        $scope = $grant['scope'] ?? [];
        // A revoked session cannot stop a disconnected handset. Wait through the
        // original capture window even if its session has already been revoked.
        abort_unless(is_int($grant['issued_ms'] ?? null) && $grant['issued_ms'] > 0
            && is_int($grant['until_ms'] ?? null) && $grant['until_ms'] > $grant['issued_ms']
            && is_string($scope['binding'] ?? null) && strlen($scope['binding']) === 64
            && $bill->rider_id && $bill->transaction_type !== 'return' && ! $bill->offline_rider_departed_ms
            && $amount > 0 && now()->getTimestampMs() > $grant['until_ms']
            && ($scope['company'] ?? null) === $company && ($scope['rider'] ?? null) === (int) $bill->rider_id
            && ($scope['bill'] ?? null) === (int) $bill->id && array_key_exists('outlet', $scope)
            && $scope['outlet'] === $bill->branch_id && ($scope['day'] ?? null) === $bill->getRawOriginal('business_date')
            && filled($bill->rider_assignment_revision) && ($scope['revision'] ?? null) === $bill->rider_assignment_revision
            && ($scope['amount'] ?? null) === $amount && $amount === (int) round($bill->total_amount * 100)
            && $bill->delivery_status === 'assigned' && $bill->status === 'completed' && ! $bill->is_archived
            && $bill->order_type === 'delivery' && ! $bill->has_delivery_items && $bill->payment_method === 'cash'
            && $bill->pra_status === 'submitted' && filled($bill->pra_invoice_number)
            && ! $bill->rider_settlement_id && $bill->rider_collection_amount === null
            && ! (float) $bill->rider_partial_paid && ! (float) $bill->delivery_credit_amount, 409);
        $day = PosBusinessDay::current($company);
        abort_if(DB::table('pos_day_close_reports')->where('company_id', $company)
            ->whereIn('report_date', [$day, $scope['day']])->when(Schema::hasColumn('pos_day_close_reports', 'branch_id'),
                fn ($query) => $query->where(fn ($rows) => $rows->whereNull('branch_id')
                    ->orWhere('branch_id', PosDayCloseReport::NO_BRANCH)
                    ->orWhere('branch_id', $bill->branch_id)))->exists()
            || PosCounterDrawer::closes($company, $bill->branch_id, $day)->has(PosCounterDrawer::SHOP_DRAWER)
            || DB::table('pos_delivery_accounts')->where('transaction_id', $bill->id)->exists()
            || DB::table('pos_delivery_completions')->where('transaction_id', $bill->id)->exists()
            || DB::table('pos_rider_handovers')->where('transaction_id', $bill->id)->exists(), 409);

        return $original;
    }

    public static function finish(array $audit, PosTransaction $bill, PosRider $rider, int $settlementId): void
    {
        abort_unless($audit['transaction_id'] === $bill->id && $audit['original_claim'] === $bill->offline_rider_claim, 409);
        PosDeliveryAccount::record($bill, $rider, number_format($audit['amount_cents'] / 100, 2, '.', ''));
        DB::table('pos_rider_handovers')->insert($audit + ['settlement_id' => $settlementId]);
        $bill->forceFill(['offline_rider_claim' => null])->saveOrFail();
    }
}
