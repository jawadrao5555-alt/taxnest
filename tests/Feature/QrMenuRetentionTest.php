<?php
namespace Tests\Feature;

use App\Models\{Company,User,Subscription};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QrMenuRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unavailable_pins_need_deliberate_pruning_at_capacity(): void
    {
        $shop=Company::forceCreate(['name'=>'QR shop','ntn'=>uniqid(),'email'=>'shop@qr.invalid',
            'product_type'=>'pos','status'=>'approved','company_status'=>'active','is_internal_account'=>true]);
        Subscription::create(['company_id'=>$shop->id,'active'=>true,'override_type'=>'lifetime',
            'billing_cycle'=>'annual','start_date'=>now()]);
        $owner=User::forceCreate(['name'=>'QR owner','email'=>'owner@qr.invalid','company_id'=>$shop->id,
            'password'=>bcrypt('SyntheticOnly123!'),'role'=>'company_admin','pos_role'=>'admin','is_active'=>true]);
        $this->actingAs($owner,'pos');
        $ids=[];
        for ($i=0;$i<=300;$i++) {
            $ids[]=DB::table('pos_products')->insertGetId(['company_id'=>$shop->id,
                'name'=>"QR item $i",'price'=>10,'is_active'=>$i!==0]);
            if ($i<300) DB::table('pos_menu_items')->insert(['company_id'=>$shop->id,
                'pos_product_id'=>$ids[$i],'sort_order'=>$i,'is_active'=>true]);
        }
        $picker=fn()=>$this->get('/pos/business-profile')->assertOk();
        $page=$picker()->assertSee('prune_unavailable')->assertSee('setMatching(true)');
        self::assertSame([$ids[0]],$page->viewData('ppUnavailable'));
        self::assertSame(array_slice($ids,1,299),$page->viewData('ppSelectedIds'));
        $submit=fn($body)=>$this->post('/pos/public-profile/menu',['pm_present'=>1]+$body);
        $bulk=['menu_state'=>$page->viewData('ppMenuState'),'menu_product_ids'=>array_slice($ids,1)];
        $submit($bulk)->assertSessionHasErrors('menu_product_ids');
        $submit(['prune_unavailable'=>1]+$bulk)->assertSessionHas('success');
        self::assertDatabaseCount('pos_menu_items',300);
        self::assertDatabaseMissing('pos_menu_items',['pos_product_id'=>$ids[0]]);
        self::assertDatabaseHas('pos_menu_items',['pos_product_id'=>$ids[300]]);
        $current=$picker()->viewData('ppMenuState');
        DB::table('pos_products')->where('id',$ids[1])->update(['is_active'=>false]);
        $submit(['prune_unavailable'=>1,'menu_state'=>$current])->assertSessionHasErrors('menu_product_ids');
        $submit(['menu_product_ids'=>[$ids[2]]])->assertSessionHas('success');
        self::assertDatabaseCount('pos_menu_items',2);
        self::assertSame([$ids[2]],$picker()->viewData('ppSelectedIds'));
        $submit(['prune_unavailable'=>1])->assertSessionHasErrors('menu_product_ids');
        $submit(['menu_state'=>$picker()->viewData('ppMenuState'),'prune_unavailable'=>1])->assertSessionHas('success');
        self::assertDatabaseCount('pos_menu_items',0);
    }
}
