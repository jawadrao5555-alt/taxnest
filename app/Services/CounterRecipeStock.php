<?php

namespace App\Services;

use App\Models\{Ingredient, IngredientMovement, InventoryMovement};
use Illuminate\Support\Facades\DB;

/** Escrow uses the same base-unit recipe and branch balances as InventoryService. */
final class CounterRecipeStock
{
    public static function current(int $company, int $product): array
    {
        $parts = [];
        $rows = DB::table('product_recipes')->where('company_id',$company)
            ->where('product_id',$product)->where('is_active',true)->orderBy('ingredient_id')->get();
        foreach ($rows as $row) {
            $qty = (new \App\Models\ProductRecipe)->newFromBuilder((array)$row)->effectiveQuantity();
            if ($qty <= 0 || round($qty,4) !== $qty || $row->recipe_version < 1) PosPromotions::stale();
            $parts[] = ['stock_id'=>'ingredient-'.$row->ingredient_id,'quantity'=>$qty,'version'=>(int)$row->recipe_version];
        }
        return $parts;
    }

    public static function frozen(object $lot): array
    {
        return json_decode($lot->recipe_parts ?? '[]',true,512,JSON_THROW_ON_ERROR);
    }

    public static function move(array $parts, int $company, ?int $branch, int $delta, int $user, int $lot): void
    {
        foreach ($parts as $part) {
            $id = (int)substr($part['stock_id'],strlen('ingredient-'));
            $ingredient = Ingredient::where('company_id',$company)->whereKey($id)->lockForUpdate()->first();
            $rows = DB::table('ingredient_stocks')->where('company_id',$company)->where('ingredient_id',$id)
                ->when($branch !== null,fn($q)=>$q->where('branch_id',$branch))->lockForUpdate()->limit(2)->get();
            if (!$ingredient || !$ingredient->is_active || $rows->count() !== 1 || ($branch === null && $rows->first()->branch_id !== null)) PosPromotions::stale();
            $balance = $rows->first();
            $qty = round($delta * $part['quantity'],4);
            $local = round($balance->quantity + $qty,4);
            $total = round($ingredient->current_stock + $qty,4);
            if ($local < 0 || $total < 0 || !$qty) PosPromotions::stale();
            DB::table('ingredient_stocks')->where('id',$balance->id)->update(['quantity'=>$local,'updated_at'=>now()]);
            $ingredient->update(['current_stock'=>$total]);
            if ((float)$ingredient->refresh()->current_stock !== $total) PosPromotions::stale();
            IngredientMovement::create(['company_id'=>$company,'branch_id'=>$branch,'ingredient_id'=>$id,
                'type'=>$delta < 0 ? InventoryMovement::TYPE_TRANSFER_OUT : InventoryMovement::TYPE_TRANSFER_IN,
                'quantity'=>abs($qty),'balance_after'=>$local,'reference_type'=>'counter_offer',
                'reference_id'=>$lot,'snapshot'=>$part,'created_by'=>$user]);
        }
    }
}
