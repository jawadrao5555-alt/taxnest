<?php

namespace App\Services;

use App\Models\{AgentCoreScopeLease, Company, PosAgentDevice, User};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Assignment consumes an existing paired grant. It never issues or renews a lease. */
final class CounterOfferDelegate
{
    public static function choices(Company $company, AgentCoreScopeLease $primary, string $journal, string $day,
        ?string $only = null, bool $replay = false): array
    {
        if (!$company->restaurant_mode || !$company->inventory_enabled || !PosPromotions::enabled($company)
            || $company->product_type !== 'pos' || $company->status !== 'approved' || $company->company_status !== 'active'
            || !Schema::hasColumn('pos_counter_offer_units','delegate_lease_id')
            || !Schema::hasTable('pos_counter_offer_holds')
            || !Schema::hasColumns('agent_core_scope_leases',['cashier_drawer','cashier_journal','cashier_ticket_hash','cashier_client_uid'])
            || (int)$primary->company_id !== (int)$company->id || $primary->cashier_client_uid !== null
            || !$primary->signing_secret || array_diff(['order.hold','order.line.add','order.line.correct','order.settle'],$primary->allowed_actions ?? [])) return [];
        $branch = (int)$primary->branch_id;
        $host = $primary->device_uid;
        $owner = User::where('company_id',$company->id)->find($primary->user_id);
        if (!$owner || !$owner->is_active || $owner->role !== 'company_admin'
            || !PosAccessService::localCoreActionAllowed($owner,$company,'order.line.correct')
            || !PosAgentDevice::where('company_id',$company->id)->where('device_uid',$host)->exists()
            || !DB::table('pos_counter_writer_days')->where(['company_id'=>$company->id,'branch_id'=>$branch,
                'device_uid'=>$host,'journal_id'=>$journal,'business_date'=>$day])->when(!$replay,fn($q)=>$q->whereNull('challenge')->whereNull('sealed_lease_id'))->exists()) return [];

        $leases = app(AgentCoreScopeLeaseService::class);
        try {
            $leases->assertRenewable($company,$owner,$branch,$host,(string)$primary->id);
            if (!$branch) AgentCoreHeadOffice::assertEligible($company,$owner);
        } catch (ValidationException) {
            return [];
        }
        $paired = AgentCoreScopeLease::where('company_id',$company->id)->where('branch_id',$branch)
            ->where('device_uid',$host)->where('cashier_journal',$journal)->whereNotNull('cashier_drawer')
            ->whereNotNull('cashier_client_uid')->whereNull('revoked_at')->where('expires_at','>',now())
            ->when($only !== null,fn ($q)=>$q->whereKey($only))->get();
        $drawers = PosCounterDrawer::counters($company->id);
        // Match pairing's no-reuse rule even if conflicting rows predate the current grant.
        [$opens] = PosBusinessDay::windowFor($company->id,$day,$day);
        $issued = AgentCoreScopeLease::where('company_id',$company->id)->where('expires_at','>=',$opens)
            ->get(['id','user_id','device_uid','cashier_client_uid','cashier_drawer']);
        $eligible = [];
        foreach ($paired as $peer) {
            $client = $peer->cashier_client_uid;
            $drawer = (int)$peer->cashier_drawer;
            if ($issued->contains(fn ($other) => !$other->is($peer) && (
                $other->device_uid === $client || $other->cashier_client_uid === $client
                || (int)$other->user_id === (int)$peer->user_id
                || ($other->cashier_drawer !== null && (int)$other->cashier_drawer === $drawer)
            ))) continue;
            $actor = User::where('company_id',$company->id)->find($peer->user_id);
            if (!$actor || !$actor->is_active || !$actor->isPosCashier() || $actor->is($owner)
                || ($branch && (int)$actor->default_branch_id !== $branch)
                || !$client || $client === $host || !$peer->signing_secret
                || !preg_match('/^[a-f0-9]{64}$/D',(string)$peer->cashier_ticket_hash)
                || $peer->allowed_actions !== ['order.hold','order.settle']
                || !PosAccessService::localCoreActionAllowed($actor,$company,'order.hold')
                || !PosAgentDevice::where('company_id',$company->id)->where('device_uid',$client)->exists()
                || ($drawer ? (!$drawers->has($drawer) || !PosCounterDrawer::ready()
                    || PosCounterDrawer::isClosed($company->id,$drawer,$day)) : $drawers->isNotEmpty())) continue;
            try {
                $leases->assertRenewable($company,$actor,$branch,$host,(string)$peer->id);
                if (!$branch) AgentCoreHeadOffice::assertEligible($company,$actor);
            } catch (ValidationException) {
                continue;
            }
            $eligible[$peer->id] = ['lease_id'=>(string)$peer->id,'user_id'=>(string)$actor->id,
                'client'=>$client,'drawer'=>$drawer ? (string)$drawer : '','name'=>(string)$actor->name];
        }
        return $eligible;
    }

    /** Recheck a previously signed grant against its immutable lot and both live leases. */
    public static function assertGrant(Company $company, array $quote): void
    {
        $delegate = $quote['delegate'] ?? null;
        if (!is_array($delegate) || !is_string($delegate['lease_id'] ?? null) || !ctype_digit($delegate['lease_id'])) PosPromotions::stale();
        $primary = AgentCoreScopeLease::where('company_id',$company->id)->find($quote['cash_lease']);
        if (!$primary) PosPromotions::stale();
        $peer = self::choices($company,$primary,$quote['journal'],$quote['day'],$delegate['lease_id'],true)[$delegate['lease_id']] ?? null;
        if (!$peer) PosPromotions::stale();
        unset($peer['name']);
        $peer['primary_user'] = (string)$primary->user_id;
        if (AgentCoreEventInboxService::canonicalJson($peer) !== AgentCoreEventInboxService::canonicalJson($delegate)
            || !DB::table('pos_counter_offer_units as l')->join('pos_counter_writer_days as w','w.id','=','l.writer_id')
                ->where(['l.id'=>$quote['lot'],'l.product_id'=>$quote['product_id'],'l.lease_id'=>$primary->id,
                    'l.delegate_lease_id'=>$peer['lease_id'],'w.journal_id'=>$quote['journal'],'w.business_date'=>$quote['day'],
                    'w.company_id'=>$company->id,'w.branch_id'=>$primary->branch_id,'w.device_uid'=>$primary->device_uid])
                ->whereNull('l.released_at')->whereNull('l.sale_uuid')->exists()) PosPromotions::stale();
    }
}
