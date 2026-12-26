<?php

namespace App\Services;

use App\Models\{AgentCoreScopeLease, Company, InventoryMovement, InventoryStock, PosProduct, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Each allocated product lot belongs to one primary journal and cannot be overdrawn. */
final class CounterOfferStock
{
    private const TABLE = 'pos_counter_offer_units';

    public static function allocate(User $owner, array $input): void
    {
        DB::transaction(function () use ($owner, $input) {
            $company = Company::whereKey($owner->company_id)->lockForUpdate()->firstOrFail();
            $lease = AgentCoreScopeLease::whereKey($input['lease_id'])->where('company_id',$company->id)
                ->where('user_id',$owner->id)->whereNull('revoked_at')->lockForUpdate()->firstOrFail();
            // Zero belongs only to the authenticated journal. Inventory uses
            // one explicit company-scoped NULL balance, never a company total.
            $wire = (int)$lease->branch_id;
            if ($wire === 0) {
                if ((string)$lease->branch_id !== '0') PosPromotions::stale();
                AgentCoreHeadOffice::assertEligible($company,$owner);
            }
            $branch = $wire ?: null;
            abort_unless($owner->role === 'company_admin' && $owner->is_active && $company->inventory_enabled
                && PosPromotions::enabled($company)
                && in_array('order.settle', $lease->allowed_actions ?? [], true)
                && $wire >= 0 && app(BranchContextService::class)->getActiveBranchId() === $branch
                && in_array('order.line.add', $lease->allowed_actions ?? [], true)
                && hash_equals($lease->token_hash, hash('sha256',$input['lease_token'])),403);
            app(AgentCoreScopeLeaseService::class)->assertRenewable($company,$owner,$wire,$lease->device_uid,(string)$lease->id);
            $writer = self::writer($lease,$input['journal'],PosBusinessDay::current($company->id));
            if (!$writer || $writer->challenge || $writer->sealed_lease_id ||
                \App\Models\PosDayCloseReport::where('company_id',$company->id)->forBranch($branch)
                    ->whereDate('report_date',$writer->business_date)->exists()) PosPromotions::stale();
            $delegate = $input['delegate_lease_id'] ?? null;
            if ($delegate !== null && (!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$delegate)
                || !isset(CounterOfferDelegate::choices($company,$lease,$input['journal'],$writer->business_date,(string)$delegate)[$delegate]))) {
                PosPromotions::stale();
            }
            $product = PosProduct::where('company_id',$company->id)->whereKey($input['product_id'])->lockForUpdate()->firstOrFail();
            $offer = PosPromotions::quotes($company,[$product])[$product->id] ?? null;
            // No current offer: a regular-priced companion still needs its own
            // exact stock reservation. A stale promotional price cannot fall back.
            $offer ??= ['version'=>'regular-v1','percent'=>0,'unit_price'=>$product->price];
            $basis = (int) round(\App\Models\PosTaxRule::getRateForMethod('cash',$company)*100);
            if (!$product->is_active || $product->is_third_schedule
                || (!$product->is_tax_exempt && ($basis < 1 || $basis > 10000))
                || ($product->branch_id !== null && (int)$product->branch_id !== $branch)
                || $input['version'] !== $offer['version'] || (float)$input['price'] !== (float)$offer['unit_price']
                || (float)$input['percent'] !== (float)$offer['percent'] || $offer['percent'] < 0 || $offer['percent'] >= 100
            ) PosPromotions::stale();
            $parts = CounterRecipeStock::current($company->id,$product->id);
            $units = (int)$input['units'];
            $net = round($units*$product->price-round($units*$product->price*$offer['percent']/100,2),2);
            if ($units < 1 || $units > 9999 || $net <= 0 || $net !== round($net)) PosPromotions::stale();
            $stock = $parts ? null : self::balance($company->id,$branch,$product->id);
            $key = ['lease_id'=>$lease->id,'product_id'=>$product->id];
            $lot = DB::table(self::TABLE)->where($key)->first();
            if ($lot) {
                if ((string)($lot->delegate_lease_id ?? '') !== (string)$delegate || CounterRecipeStock::frozen($lot) != $parts || $lot->writer_id != $writer->id || $lot->units != $units || $lot->offer_version !== $offer['version']
                    || (float)$lot->price !== (float)$product->price || $lot->released_at !== null || $lot->sale_uuid !== null) PosPromotions::stale();
                return;
            }
            // An independent disconnected journal could still hold unreported
            // kitchen stock. Paired cashiers all share this writer.
            $roster = app(PosCounterWriterDay::class)->status($company->id,$branch,$writer->business_date);
            if (($roster['total'] ?? null) !== 1 || (!$parts && $stock->quantity < $units) ||
                DB::table('restaurant_orders as o')->join('restaurant_order_items as i','i.order_id','=','o.id')
                    ->where('o.company_id',$company->id)->whereIn('o.status',['held','preparing','ready'])
                    ->when(!$parts,fn($q)=>$q->where('i.item_type','product')->where('i.item_id',$product->id))->exists()) PosPromotions::stale();
            if ($delegate !== null) $key['delegate_lease_id'] = $delegate;
            $id = DB::table(self::TABLE)->insertGetId($key + ['writer_id'=>$writer->id,'stock_id'=>$stock?->id,
                'partial_allowed'=>true,'recipe_parts'=>$parts ? json_encode($parts,JSON_THROW_ON_ERROR) : null,
                'units'=>$units,'offer_version'=>$offer['version'],'price'=>$product->price,'percent'=>$offer['percent'],
                'created_at'=>now(),'updated_at'=>now()]);
            if ($parts) CounterRecipeStock::move($parts,$company->id,$branch,-$units,$owner->id,$id);
            else self::move($stock,-$units,$owner->id,$id);
        });
    }

    private static function balance(int $company, ?int $branch, int $product): InventoryStock
    {
        $rows = InventoryStock::where('company_id',$company)->where('product_id',$product)
            ->when($branch !== null,fn($q)=>$q->where('branch_id',$branch))->lockForUpdate()->limit(2)->get();
        if ($rows->count() !== 1 || ($branch === null && $rows->first()->branch_id !== null)) PosPromotions::stale();
        return $rows->first();
    }

    private static function writer(AgentCoreScopeLease $lease, string $journal, string $day): ?object
    {
        return DB::table('pos_counter_writer_days')->where(['company_id'=>$lease->company_id,'branch_id'=>$lease->branch_id,
            'device_uid'=>$lease->device_uid,'journal_id'=>$journal,'business_date'=>$day])->first();
    }

    public static function lots(AgentCoreScopeLease $lease, string $journal, string $day): array
    {
        if (!Schema::hasTable(self::TABLE)) return [];
        $writer = self::writer($lease,$journal,$day);
        if (!$writer || $writer->challenge) return [];
        return DB::table(self::TABLE)->where('writer_id',$writer->id)->where('lease_id',$lease->id)
            ->whereNull('released_at')->whereNull('sale_uuid')->get()->keyBy('product_id')->all();
    }

    private static function pending(int $lot): int
    {
        if (!Schema::hasTable('pos_counter_offer_holds')) return 0;
        return (int) DB::table('pos_counter_offer_holds')->where('lot_id',$lot)
            ->whereNull('settled_at')->lockForUpdate()->get(['units'])->sum('units');
    }

    public static function reserveHeld(int $order, array $offer): void
    {
        $lot = DB::table(self::TABLE)->where('id',$offer['lot'])->where('lease_id',$offer['cash_lease'])
            ->where('product_id',$offer['product_id'])->whereNull('released_at')->whereNull('sale_uuid')
            ->lockForUpdate()->first();
        if (!$lot || (string)($lot->delegate_lease_id ?? '') !== ($offer['delegate']['lease_id'] ?? '')
            || !$lot->partial_allowed || $lot->offer_version !== $offer['version']
            || $lot->units != $offer['units'] || CounterRecipeStock::frozen($lot) != ($offer['recipe'] ?? [])
            || $offer['quantity'] < 1 || $offer['quantity'] + self::pending($lot->id)
                + DB::table('pos_counter_offer_debits')->where('lot_id',$lot->id)->lockForUpdate()->get(['units'])->sum('units') > $lot->units) {
            PosPromotions::stale();
        }
        DB::table('pos_counter_offer_holds')->insert(['lot_id'=>$lot->id,'order_id'=>$order,
            'units'=>$offer['quantity'],'created_at'=>now()]);
    }

    // Replace the active reservation only after both kitchen claims are resolved.
    public static function releaseHeld(int $order, array $offers): void
    {
        $expected = array_column($offers,'quantity','lot');
        ksort($expected);
        foreach ($expected as $lot=>$units) {
            DB::table(self::TABLE)->where('id',$lot)->lockForUpdate()->firstOrFail();
            if (DB::table('pos_counter_offer_holds')->where('order_id',$order)->where('lot_id',$lot)
                ->whereNull('settled_at')->where('units',$units)->update(['settled_at'=>now()]) !== 1) {
                PosPromotions::stale();
            }
        }
    }

    // Restore escrow inside the same transaction as the ordinary inventory sale debit.
    public static function redeem(array $offers, array $sale, int $user, int $company, ?int $branch): void
    {
        if ($branch === null) {
            AgentCoreHeadOffice::assertEligible(Company::findOrFail($company),User::where('company_id',$company)->findOrFail($user));
        }
        foreach ($offers as $index=>$offer) {
            $delegate = $offer['delegate'] ?? null;
            if ($delegate !== null) {
                if (empty($sale['order_id']) || ($delegate['user_id'] ?? null) !== (string)$user
                    || ($delegate['drawer'] ?? null) !== (string)($sale['terminal_id'] ?? '')
                    || ($delegate['drawer'] ?? null) !== (string)($sale['payment']['terminal_id'] ?? '')) PosPromotions::stale();
                CounterOfferDelegate::assertGrant(Company::findOrFail($company),$offer);
            }
            if ($branch === null && (($offer['head_office'] ?? null) !== true ||
                !AgentCoreScopeLease::whereKey($offer['cash_lease'])->where('user_id',$delegate['primary_user'] ?? $user)
                    ->where('company_id',$company)->where('branch_id',0)->exists())) PosPromotions::stale();
            $lot = DB::table(self::TABLE)->where('id',$offer['lot'])->where('lease_id',$offer['cash_lease'])
                ->where('product_id',$offer['product_id'])->lockForUpdate()->first();
            $units = $sale['items'][$index]['quantity'];
            if (!$lot || (string)($lot->delegate_lease_id ?? '') !== ($delegate['lease_id'] ?? '')
                || $lot->released_at !== null || $lot->sale_uuid !== null || $lot->units != $offer['units']
                || ($units !== (int)$lot->units && (!$lot->partial_allowed || ($offer['partial_allowed'] ?? false) !== true))
                || $lot->offer_version !== $offer['version'] || !is_int($units) || $units < 1
                || CounterRecipeStock::frozen($lot) != ($offer['recipe'] ?? [])) PosPromotions::stale();
            $debits = DB::table('pos_counter_offer_debits')->where('lot_id',$lot->id);
            $left = $lot->units - $debits->lockForUpdate()->get(['units'])->sum('units') - $units;
            if ($left < self::pending($lot->id)) PosPromotions::stale();
            if ($left < 0 || $debits->where('sale_uuid',$sale['offline_uuid'])->exists()) PosPromotions::stale();
            self::restore($lot,$company,$branch,$units,$user);
            DB::table('pos_counter_offer_debits')->insert(['lot_id'=>$lot->id,'units'=>$units,
                'sale_uuid'=>$sale['offline_uuid'],'created_at'=>now()]);
            if (!$left) DB::table(self::TABLE)->where('id',$lot->id)->update(['sale_uuid'=>$sale['offline_uuid'],'updated_at'=>now()]);
        }
    }

    private static function restore(object $lot, int $company, ?int $branch, int $units, int $user): void
    {
        if ($units < 1) PosPromotions::stale();
        if ($parts = CounterRecipeStock::frozen($lot)) {
            CounterRecipeStock::move($parts,$company,$branch,$units,$user,$lot->id);
            return;
        }
        $stock = self::balance($company,$branch,$lot->product_id);
        if ((int)$stock->id !== (int)$lot->stock_id) PosPromotions::stale();
        self::move($stock,$units,$user,$lot->id);
    }

    /** Called inside the winning Day Close transaction under the company lock. */
    public static function releaseUnused(int $company, ?int $branch, string $day): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        $wire = $branch ?? 0;
        $writers = DB::table('pos_counter_writer_days')->where(['company_id'=>$company,'branch_id'=>$wire,
            'business_date'=>$day])->whereNotNull('challenge')->whereNotNull('sealed_lease_id')->pluck('id');
        $lots = DB::table(self::TABLE)->whereIn('writer_id',$writers)->whereNull('released_at')
            ->whereNull('sale_uuid')->orderBy('id')->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if (self::pending($lot->id)) PosPromotions::stale();
            $lease = AgentCoreScopeLease::whereKey($lot->lease_id)->where('company_id',$company)
                ->where('branch_id',$wire)->firstOrFail();
            if ($wire === 0) {
                AgentCoreHeadOffice::assertEligible(Company::findOrFail($company),User::where('company_id',$company)->findOrFail($lease->user_id));
            }
            $remaining = $lot->units - DB::table('pos_counter_offer_debits')->where('lot_id',$lot->id)->sum('units');
            self::restore($lot,$company,$wire ?: null,$remaining,$lease->user_id);
            DB::table(self::TABLE)->where('id',$lot->id)->update(['released_at'=>now(),'updated_at'=>now()]);
        }
    }

    private static function move(InventoryStock $stock, int $delta, int $user, int $lot): void
    {
        $stock->quantity += $delta;
        $stock->save();
        BranchStockService::syncProductMirror($stock->company_id,$stock->product_id);
        InventoryMovement::create(['company_id'=>$stock->company_id, 'branch_id'=>$stock->branch_id,
            'product_id'=>$stock->product_id, 'quantity'=>abs($delta), 'balance_after'=>$stock->quantity,
            'type'=>$delta < 0 ? InventoryMovement::TYPE_TRANSFER_OUT : InventoryMovement::TYPE_TRANSFER_IN,
            'unit_price'=>0,'total_price'=>0,'reference_type'=>'counter_offer','reference_id'=>$lot,'created_by'=>$user]);
    }
}
