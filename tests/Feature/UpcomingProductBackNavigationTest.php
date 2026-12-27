<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\UpcomingProduct;
use App\Models\UpcomingProductInterest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpcomingProductBackNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_back_keeps_product_page_separate_from_interest_filters_and_pages(): void
    {
        $this->actingAs(AdminUser::create([
            'name' => 'Synthetic admin', 'role' => 'super_admin',
            'email' => 'navigation@example.test', 'password' => 'FixtureOnly!294',
        ]), 'admin');

        for ($i = 1; $i <= 26; $i++) {
            $product = UpcomingProduct::create([
                'name' => "Example $i", 'slug' => "nav-example-$i", 'sort_order' => $i,
                'introduction' => 'Synthetic', 'status' => 'upcoming', 'concept' => 'general',
                'benefits' => ['Example'], 'features' => ['Example'], 'industries' => ['Example'],
            ]);
        }

        $prefix = 'saas.admin.upcoming-products.';
        $page = intdiv(UpcomingProduct::count() - 1, 25) + 1;
        $product = UpcomingProduct::orderByDesc('sort_order')->orderByDesc('id')->firstOrFail();
        $index = route($prefix.'index', ['page' => $page]);
        $list = $this->get($index)->assertOk();
        $back = 'href="'.$index.'">Back to Upcoming Products</a>';
        foreach (['create', 'edit', 'interests'] as $action) {
            $params = $action === 'create' ? [] : ['product' => $product];
            $url = route($prefix.$action, $params + ['products_page' => $page]);
            $list->assertSee('href="'.$url.'"', false);
            $this->get($url)->assertOk()->assertSee($back, false);
        }

        $purpose = array_key_first(UpcomingProductInterest::PURPOSES);
        $this->get(route($prefix.'interests', [
            'product' => $product, 'products_page' => $page, 'purpose' => $purpose, 'page' => 3,
        ]))->assertOk()->assertSee($back, false)
            ->assertSee('name="products_page" value="'.$page.'"', false)
            ->assertSee('value="'.$purpose.'" selected', false);

        foreach ([null, -2, 'invalid', ['2']] as $badPage) {
            $this->get(route($prefix.'create', ['products_page' => $badPage]))
                ->assertOk()->assertSee('href="'.route($prefix.'index').'">Back to Upcoming Products</a>', false);
        }
    }
}
