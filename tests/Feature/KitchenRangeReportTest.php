<?php

namespace Tests\Feature;

use App\Models\{Company, User, Subscription};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KitchenRangeReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_kitchen_range_includes_every_row_but_pages_details_and_isolates_tenants(): void
    {
        $company = fn ($name) => Company::forceCreate([
            'name'=>$name, 'ntn'=>uniqid(), 'email'=>uniqid().'@test.invalid',
            'product_type'=>'pos', 'status'=>'approved', 'company_status'=>'active',
            'restaurant_mode'=>true, 'business_category'=>'restaurant', 'is_internal_account'=>true,
            'inventory_enabled'=>true,'feature_flags'=>['recipes'=>true,'inventory'=>true,'kitchen'=>true,'kot'=>true],
        ]);
        $shop=$company('Kitchen');
        $other=$company('Other');
        Subscription::create(['company_id'=>$shop->id,'active'=>true,'override_type'=>'lifetime',
            'billing_cycle'=>'annual','start_date'=>now()]);
        $owner=User::forceCreate(['name'=>'Kitchen owner','email'=>'owner@kitchen.invalid',
            'company_id'=>$shop->id,'password'=>bcrypt('SyntheticOnly123!'),'role'=>'company_admin',
            'pos_role'=>'admin','is_active'=>true]);
        $from='2026-04-02';
        $to='2026-04-03';
        $url=route('pos.restaurant.kitchen-report',compact('from','to'));
        $this->get($url)->assertRedirect();
        $this->actingAs($owner,'pos');
        for ($n=1;$n<=504;$n++) {
            $date=match ($n) {
                1 => "$from 00:00:00",
                503 => '2026-04-04 00:00:00',
                default => "$to 23:59:59",
            };
            $scope=['company_id'=>$n===504 ? $other->id : $shop->id,'created_at'=>$date];
            $id=DB::table('ingredients')->insertGetId($scope+['name'=>"Item $n",'unit'=>$n===1?'pc':'kg',
                'cost_per_unit'=>999,'is_active'=>true,'min_stock_level'=>5,'current_stock'=>1]);
            $tx=DB::table('pos_transactions')->insertGetId($scope+['invoice_number'=>"RETURN-$n",'transaction_type'=>'return']);
            DB::table('pos_transaction_items')->insert(['transaction_id'=>$tx,'item_name'=>"Dish $n",
                'quantity'=>1,'subtotal'=>-5,'created_at'=>$date,'return_disposition'=>'wastage']);
            DB::table('ingredient_movements')->insert($scope+['type'=>'recipe_sale','quantity'=>-2,'ingredient_id'=>$id]);
            DB::table('recipe_consumptions')->insert($scope+['ingredient_id'=>$id,'transaction_id'=>$tx,
                'quantity'=>2,'unit_cost'=>$n===1 ? null : 3]);
            if ($n===1) DB::table('ingredient_movements')->insert($scope+[
                'type'=>'recipe_return','quantity'=>1,'ingredient_id'=>$id]);
        }
        $response=$this->get($url)->assertOk()->assertSee('Incomplete (1 movements without frozen cost)')
            ->assertSee('-1,002.0000 kg')->assertSee('-2.0000 pc')->assertSee('1.0000 pc')
            ->assertDontSee('RETURN-503')->assertDontSee('RETURN-504');
        foreach (['foodCost'=>502,'movements'=>503,'wastage'=>502,'lowStock'=>503,'praReturns'=>502] as $key=>$total) {
            $rows=$response->viewData($key);
            self::assertSame($total,$rows->total());
            self::assertCount(50,$rows);
            self::assertStringContainsString('from='.$from,$rows->nextPageUrl());
        }
        self::assertEquals(3006,$response->viewData('foodCostTotal'));
        self::assertEquals(-2510,$response->viewData('wastageValue'));
        self::assertEquals(502,$response->viewData('returnTotal'));
        $this->get($url.'&cost_page=11&waste_page=11&pra_page=11&movement_page=11')->assertOk()
            ->assertSee('RETURN-1<',false)->assertSee('Dish 1<',false)
            ->assertViewHas('foodCostTotal',fn ($value)=>$value==3006)
            ->assertViewHas('wastageValue',fn ($value)=>$value==-2510);
        self::assertDatabaseCount('ingredient_movements',505);
        self::assertDatabaseCount('pos_transactions',504);
    }
}
