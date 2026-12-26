<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PosRiderClaimCancellation
{
    public static function allowed(?User $actor, int $company): bool
    {
        if (! $actor || ! $actor->is_active || (int) $actor->company_id !== $company) {
            return false;
        }
        if ($actor->isCompanyAdmin()) {
            return true;
        }
        if (! $actor->isPosManager()) {
            return false;
        }
        // Board visibility via the no-delivery-staff fallback is not authority.
        $access = PosAccessService::customSet($actor);

        return $access === null || in_array('deliveries', $access, true);
    }

    public static function cancel(Request $request, int $company, User $actor, int $id, $scopedBills): array
    {
        $data = $request->validate([
            'offline_claim' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'cash_finding' => 'required|in:verified_no_cash',
            'evidence_source' => 'required|in:signed_rider_statement,documented_delivery_review',
            'evidence_reference' => ['required', 'string', 'regex:/^(?=.*[0-9])[A-Za-z0-9][-A-Za-z0-9_]{5,63}$/D'],
            'reason' => 'required|string|max:500',
        ]);
        abort_if(array_diff(array_keys($request->except('_token')), array_keys($data)) || blank(trim($data['reason'])), 422);
        abort_unless(Schema::hasTable('pos_rider_claim_cancellations') && Schema::hasTable('pos_rider_handovers')
            && Schema::hasTable('pos_delivery_completions') && PosDeliveryAccount::ready(), 503);

        return DB::transaction(function () use ($company, $actor, $id, $scopedBills, $data) {
            Company::whereKey($company)->lockForUpdate()->firstOrFail();
            $user = User::where('company_id', $company)->lockForUpdate()->find($actor->id);
            abort_unless(self::allowed($user, $company)
                && $user->posBillingScopeExplicit() === $actor->posBillingScopeExplicit(), 403);
            $bill = $scopedBills->where('company_id', $company)->lockForUpdate()->findOrFail($id);
            $record = [
                'company_id' => $company, 'transaction_id' => $id, 'cancelled_by' => (int) $user->id,
                'claim_digest' => $data['offline_claim'], 'cash_finding' => $data['cash_finding'],
                'evidence_source' => $data['evidence_source'],
                'evidence_reference' => strtoupper($data['evidence_reference']),
                'reason' => trim($data['reason']),
            ];
            $ledger = DB::table('pos_rider_claim_cancellations')->where('company_id', $company);
            $prior = (clone $ledger)->where('claim_digest', $data['offline_claim'])->lockForUpdate()->first();
            if ($prior) {
                foreach ($record as $field => $value) {
                    abort_unless((string) $prior->$field === (string) $value, 409);
                }

                return ['duplicate' => true, 'decision_id' => $prior->id];
            }
            $original = PosRiderHandover::expiredUncollectedClaim($bill, $company, $data['offline_claim'], (int) round($bill->total_amount * 100));
            abort_if($ledger->where('evidence_reference', $record['evidence_reference'])->exists(), 409);
            $revision = (string) Str::uuid();
            $decision = DB::table('pos_rider_claim_cancellations')->insertGetId($record + [
                'rider_id' => $bill->rider_id, 'original_claim' => $original,
                'replacement_revision' => $revision, 'created_at' => now(),
                'authority' => $user->isCompanyAdmin() ? 'company_admin' : 'pos_manager',
            ]);
            // Fence the old device without changing the rider, delivery, fiscal bill or cash ledger.
            $bill->forceFill(['offline_rider_claim' => null, 'rider_assignment_revision' => $revision])->saveOrFail();

            return ['duplicate' => false, 'decision_id' => $decision];
        });
    }
}
