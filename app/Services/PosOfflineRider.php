<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PosRider;
use App\Models\PosTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PosOfflineRider
{
    public const WAIT = 'Reconcile the assigned rider’s offline cash before changing this delivery.';

    public static function enabled(): bool
    {
        return Schema::hasColumn('pos_transactions', 'offline_rider_claim');
    }

    public static function pending(int $company, ?int $branch, string $date): bool
    {
        return self::enabled() && DB::table('pos_transactions')->where('company_id', $company)
            ->whereDate('business_date', $date)->whereNotNull('offline_rider_claim')
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->exists();
    }

    private static function scope(PosTransaction $bill, PosRider $rider, string $key): array
    {
        return [
            'company' => (int) $bill->company_id, 'outlet' => $bill->branch_id,
            'day' => (string) $bill->getRawOriginal('business_date'), 'bill' => (int) $bill->id,
            'revision' => $bill->rider_assignment_revision, 'rider' => (int) $rider->id,
            'amount' => (int) round($bill->total_amount * 100),
            'binding' => hash('sha256', $rider->app_token.'|'.$key),
        ];
    }

    // One original row is the mutex. A lost grant response can only be recovered
    // by the same authenticated app installation with its pre-saved nonce.
    public static function reserve(PosRider $rider, int $id, string $revision, string $key, int $amount): array
    {
        abort_unless(self::enabled() && PosDeliveryAccount::ready() && Schema::hasTable('pos_delivery_completions')
            && Schema::hasTable('pos_day_close_reports') && Schema::hasTable('pos_customer_places'), 503);

        return DB::transaction(function () use ($rider, $id, $revision, $key, $amount) {
            Company::whereKey($rider->company_id)->lockForUpdate()->firstOrFail();
            $actor = PosRider::where('company_id', $rider->company_id)->lockForUpdate()->findOrFail($rider->id);
            abort_unless($actor->is_active && $actor->on_duty && $actor->app_token === $rider->app_token, 403);
            $bill = PosTransaction::where('company_id', $rider->company_id)->where('rider_id', $rider->id)
                ->lockForUpdate()->findOrFail($id);
            $scope = self::scope($bill, $rider, $key);
            abort_unless($bill->delivery_status === 'assigned' && $bill->status === 'completed'
                && $bill->order_type === 'delivery' && ! $bill->has_delivery_items && ! $bill->is_archived
                && $bill->transaction_type !== 'return' && $bill->payment_method === 'cash'
                && $bill->pra_status === 'submitted' && filled($bill->pra_invoice_number)
                && ! $bill->rider_settlement_id && ! (float) $bill->rider_partial_paid && ! (float) $bill->delivery_credit_amount
                && $amount > 0 && $amount === $scope['amount'] && $bill->rider_collection_amount === null
                && $scope['revision'] === $revision && $scope['day'] === PosBusinessDay::current($bill->company_id)
                && ! DB::table('pos_day_close_reports')->where('company_id', $bill->company_id)->whereDate('report_date', $scope['day'])->exists()
                && ! DB::table('pos_delivery_accounts')->where('transaction_id', $id)->exists()
                && ! DB::table('pos_delivery_completions')->where('transaction_id', $id)->exists(), 409);
            if ($bill->offline_rider_claim !== null) {
                $grant = json_decode($bill->offline_rider_claim, true, 512, JSON_THROW_ON_ERROR);
                abort_unless($grant['scope'] === $scope, 409);
            } else {
                $grant = ['scope' => $scope, 'issued_ms' => now()->getTimestampMs(), 'until_ms' => now()->addHours(8)->getTimestampMs()];
                DB::table('pos_transactions')->where('id', $id)->update(['offline_rider_claim' => json_encode($grant, JSON_THROW_ON_ERROR)]);
            }

            // Expiration stops new work. It never releases a possible cash collection.
            return ['ok' => true, 'issued_ms' => $grant['issued_ms'], 'until_ms' => $grant['until_ms']];
        });
    }

    public static function verify(PosTransaction $bill, PosRider $rider, array $data): ?int
    {
        if ($bill->offline_rider_claim === null) {
            abort_if(isset($data['offline_key']) || isset($data['departed_ms']), 409);

            return null;
        }
        $grant = json_decode($bill->offline_rider_claim, true, 512, JSON_THROW_ON_ERROR);
        $key = $data['offline_key'] ?? null;
        $left = $data['departed_ms'] ?? null;
        $received = $data['received_amount'] ?? null;
        abort_unless(is_string($key) && is_numeric($left) && is_numeric($received)
            && $grant['scope'] === self::scope($bill, $rider, $key)
            && $bill->delivery_status === 'assigned' && $bill->payment_method === 'cash'
            && $bill->status === 'completed' && $bill->order_type === 'delivery' && ! $bill->has_delivery_items
            && ! (float) $bill->rider_partial_paid && ! (float) $bill->delivery_credit_amount
            && $bill->rider_collection_amount === null && ! $bill->rider_settlement_id
            && ! $bill->is_archived && $bill->pra_status === 'submitted' && filled($bill->pra_invoice_number)
            && (int) round($received * 100) === $grant['scope']['amount']
            && ($data['assignment_revision'] ?? null) === $grant['scope']['revision']
            && $left >= $grant['issued_ms'] && $left <= ($data['captured_at'] ?? 0)
            && $data['captured_at'] <= $grant['until_ms'], 409);

        return (int) $left;
    }
}
