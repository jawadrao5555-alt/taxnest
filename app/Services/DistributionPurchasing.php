<?php

namespace App\Services;

use App\Models\{Company, Supplier, User};
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One immutable item per purchase order. A receipt is posted only with
 * its supplier invoice. Credit notes always reference that exact receipt.
 * All values are integer minor units per base unit in the stated currency.
 */
final class DistributionPurchasing
{
    public function __construct(private DistributionStockLedger $stock) {}

    public function order(User $actor, int $supplier, int $warehouse, int $unit, string $ordered,
        int $unitMinor, string $currency, string $number, string $key): object
    {
        return $this->post($actor,'order',$number,$key,compact('supplier','warehouse','unit','ordered','unitMinor','currency'));
    }

    public function receive(User $actor, int $order, string $received, string $damaged, ?string $expiry,
        int $invoiceMinor, string $invoice, string $key): object
    {
        return $this->post($actor,'receipt',$invoice,$key,compact('order','received','damaged','expiry','invoiceMinor'));
    }

    public function credit(User $actor, int $receipt, int $baseUnits, int $creditMinor,
        string $creditNote, string $key): object
    {
        return $this->post($actor,'credit',$creditNote,$key,compact('receipt','baseUnits','creditMinor'));
    }

    private function scope(User $actor): int
    {
        $id=(int)$actor->company_id;
        abort_unless($id && $actor->exists && (!app()->bound('currentCompanyId') || (int)app('currentCompanyId')===$id),403);
        // Serialize supplier document identities even across different warehouses.
        abort_unless(Company::whereKey($id)->where('company_status','active')->lockForUpdate()->first(),403);
        abort_unless(User::whereKey($actor->id)->where('company_id',$id)->where('role','company_admin')
            ->where('is_active',true)->lockForUpdate()->first(),403);
        return $id;
    }

    public function payableMinor(User $actor, int $supplier, string $currency): string
    {
        return DB::transaction(function () use ($actor,$supplier,$currency) {
            $company=$this->scope($actor);
            abort_unless(Supplier::where('company_id',$company)->whereKey($supplier)->exists(),404);
            $balance=BigInteger::zero();
            foreach (DB::table('distribution_purchase_documents')->where('company_id',$company)
                ->where('supplier_id',$supplier)->where('currency',$currency)->select('payable_minor')->cursor() as $entry) {
                $balance=$balance->plus((string)$entry->payable_minor);
            }
            return (string)$balance;
        });
    }

    private function post(User $actor, string $kind, string $reference, string $key, array $input): object
    {
        $reference=strtoupper(trim($reference));
        $key=strtolower($key);
        if (!Str::isUuid($key) || !preg_match('/^[A-Z0-9][A-Z0-9.\/_-]{0,63}$/D',$reference)) self::invalid();
        $digest=hash('sha256',json_encode([$actor->id,$kind,$reference,$input],JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($actor,$kind,$reference,$key,$digest,$input) {
            $company=$this->scope($actor);
            $docs=fn()=>DB::table('distribution_purchase_documents')->where('company_id',$company);
            if ($existing=$docs()->where('request_key',$key)->lockForUpdate()->first()) {
                if (!hash_equals($existing->request_hash,$digest)) self::invalid();
                return $existing;
            }
            $parent=null;
            if ($kind==='order') {
                ['supplier'=>$supplier,'warehouse'=>$warehouse,'unit'=>$unit,'unitMinor'=>$price,'currency'=>$currency]=$input;
                if ($price<=0 || !preg_match('/^[A-Z]{3}$/D',$currency)) self::invalid();
            } else {
                $parent=$docs()->where('id',$input['order'] ?? $input['receipt'])
                    ->where('kind',$kind==='receipt'?'order':'receipt')->lockForUpdate()->first();
                abort_unless($parent,404);
                $supplier=$parent->supplier_id;
                $warehouse=$parent->warehouse_id;
                $unit=$parent->unit_id;
                $price=(int)$parent->unit_minor;
                $currency=$parent->currency;
            }
            abort_unless(Supplier::whereKey($supplier)->where('company_id',$company)->where('is_active',true)
                ->lockForUpdate()->first(),404);
            if ($docs()->where('supplier_id',$supplier)->where('kind',$kind)->where('reference',$reference)->exists()) self::invalid();
            abort_unless(DB::table('distribution_warehouses')->where('company_id',$company)->where('id',$warehouse)
                ->lockForUpdate()->first(),404);
            $units=fn()=>DB::table('distribution_item_units')->where('company_id',$company);
            $conversion=$units()->where('id',$unit)->lockForUpdate()->first();
            abort_unless($conversion,404);
            $factor=(int)$conversion->base_units_per_unit;
            $item=(int)$conversion->item_id;
            if ($parent && ((int)$parent->factor!==$factor || (int)$parent->item_id!==$item)) self::invalid();
            $damaged=0;
            $expiry=null;
            if ($kind==='credit') {
                $quantity=$input['baseUnits'];
                $expiry=$parent->expiry;
            } else {
                $line=$this->stock->previewGoodsReceipt($actor,$warehouse,[[
                    'unit_id'=>(int)$unit,'ordered'=>$input['ordered'] ?? '1',
                    'received'=>$input['received'] ?? '0','damaged'=>$input['damaged'] ?? '0',
                ]])[0];
                $quantity=$kind==='order'?$line['ordered_base_units']:$line['accepted_base_units'];
                $damaged=$line['damaged_base_units'];
                $expiry=$input['expiry'] ?? null;
                if ($expiry!==null) {
                    $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$expiry);
                    if (!$date || $date->format('Y-m-d')!==$expiry || $expiry<=today()->toDateString()) self::invalid();
                }
            }
            if ($quantity<1 || $quantity>999999999999) self::invalid();
            try { $amount=BigInteger::of($quantity)->multipliedBy($price)->toInt(); }
            catch (MathException) { self::invalid(); }
            $movement=null;
            if ($parent) {
                $posted=(int)$docs()->where('parent_id',$parent->id)->sum('base_units');
                if ($quantity>$parent->base_units-$posted || $damaged>$parent->base_units-$posted-$quantity ||
                    $amount!==($input['invoiceMinor'] ?? $input['creditMinor'])) self::invalid();
                // Require a real base unit. Never round a partial pack to force a posting.
                $base=$units()->where('item_id',$item)->where('base_units_per_unit',1)
                    ->orderBy('id')->lockForUpdate()->first();
                if (!$base) self::invalid();
                $signed=$kind==='credit'?-$quantity:$quantity;
                $movement=$this->stock->record($actor,$warehouse,$base->id,(string)$signed,(string)Str::uuid());
            }
            $id=$docs()->insertGetId([
                'company_id'=>$company,'supplier_id'=>$supplier,'warehouse_id'=>$warehouse,'item_id'=>$item,
                'unit_id'=>$unit,'factor'=>$factor,'recorded_by'=>$actor->id,'kind'=>$kind,'reference'=>$reference,
                'request_key'=>$key,'request_hash'=>$digest,'parent_id'=>$parent?->id,'movement_id'=>$movement?->id,
                'base_units'=>$quantity,'damaged_units'=>$damaged,'expiry'=>$expiry,'currency'=>$currency,
                'unit_minor'=>$price,'payable_minor'=>match($kind){'order'=>0,'credit'=>-$amount,default=>$amount},
                'created_at'=>now(),
            ]);
            return $docs()->where('id',$id)->first();
        },3);
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['document'=>'Check the original reference, conversion, remaining quantity, expiry and exact supplier amount.']);
    }
}
