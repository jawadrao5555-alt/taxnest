<?php

namespace Tests\Feature;

use App\Models\{Branch, Company, InventoryMovement, InventoryStock, Product, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryRowHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $code): Company
    {
        return Company::create(['name'=>"Synthetic $code", 'ntn'=>$code, 'product_type'=>'di',
            'status'=>'approved', 'company_status'=>'active', 'province'=>'Punjab', 'inventory_enabled'=>true]);
    }

    private function actor(Company $company, string $role, ?int $branch = null): User
    {
        $user = User::create(['company_id'=>$company->id, 'role'=>str_starts_with($role, 'pos_') ? 'employee' : $role,
            'pos_role'=>str_starts_with($role, 'pos_') ? $role : null, 'name'=>"Fixture $role",
            'email'=>"$role@history.invalid", 'password'=>'unused', 'is_active'=>true]);
        $user->forceFill(['default_branch_id'=>$branch])->save();
        return $user->fresh();
    }

    private function product(Company $company, string $name): Product
    {
        return Product::create(['company_id'=>$company->id, 'name'=>$name, 'hs_code'=>'33049900',
            'uom'=>'KG', 'default_price'=>100, 'default_tax_rate'=>18, 'schedule_type'=>'standard', 'is_active'=>true]);
    }

    private function stock(Product $product, ?int $branch, int $qty): InventoryStock
    {
        return InventoryStock::create(['company_id'=>$product->company_id, 'product_id'=>$product->id,
            'branch_id'=>$branch, 'quantity'=>$qty]);
    }

    private function record(InventoryStock $row, string $reference): int
    {
        return InventoryMovement::create(['company_id'=>$row->company_id, 'product_id'=>$row->product_id,
            'branch_id'=>$row->branch_id, 'type'=>'opening', 'quantity'=>1, 'balance_after'=>$row->quantity,
            'reference_number'=>$reference, 'unit_price'=>1, 'total_price'=>1])->id;
    }

    private function url(InventoryStock $row): string
    {
        return route('inventory.product-movements', ['productId'=>$row->product_id,
            'stock_id'=>$row->id, 'history_branch'=>$row->branch_id ?? 'none']);
    }

    private function fixtures(): array
    {
        Http::preventStrayRequests();
        $org = $this->tenant('ROW001');
        $product = $this->product($org, 'Sample A');
        $rows = [];
        foreach (['East'=>12, 'West'=>61] as $name=>$qty) {
            $branch = Branch::create(['company_id'=>$org->id, 'name'=>$name, 'code'=>$name,
                'is_active'=>true, 'is_head_office'=>$name === 'East']);
            $rows[] = $this->stock($product, $branch->id, $qty);
        }
        return [$org, $product, ...$rows, $this->stock($product, null, 0)];
    }

    private function balances(): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['inventory_stocks', 'inventory_movements']);
    }

    private function document($response): \DOMXPath
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        return new \DOMXPath($dom);
    }

    private function rowLink($response, InventoryStock $stock, bool $visible = true): ?string
    {
        $xpath = $this->document($response);
        $product = $stock->product->name;
        $branch = $stock->branch_id === null ? 'Unassigned' : $stock->branch->name;
        $rows = [];
        foreach ($xpath->query('//table/tbody/tr') as $tr) {
            $cells = $xpath->query('./td', $tr);
            if ($cells->length >= 4 && trim($cells->item(0)->textContent) === $product
                && trim($cells->item(2)->textContent) === $branch) {
                $rows[] = $tr;
            }
        }
        $this->assertCount(1, $rows, "Expected a single $product / $branch row");
        $this->assertSame((string)$stock->quantity, trim($xpath->evaluate('string(./td[4])', $rows[0])));
        $links = $xpath->query('.//a[@title="View History"]', $rows[0]);
        $this->assertCount($visible ? 1 : 0, $links, "History action on $product / $branch");
        if (!$visible) {
            return null;
        }
        $href = $links->item(0)->getAttribute('href');
        $this->assertSame($this->url($stock), $href, "Wrong history target on $product / $branch");
        return $href;
    }

    private function choice($response, InventoryStock $stock): string
    {
        $label = $stock->branch_id === null ? 'Unassigned' : 'Branch #'.$stock->branch_id;
        $links = $this->document($response)->query("//li/a[normalize-space(.)='$label']");
        $this->assertCount(1, $links);
        $href = $links->item(0)->getAttribute('href');
        $this->assertSame($this->url($stock), $href);
        return $href;
    }

    private function pagerLink($response, bool $first = false): string
    {
        $links = $this->document($response)->query($first
            ? '//a[normalize-space(.)="View first page"]' : '//a[@rel="next"]');
        $this->assertGreaterThan(0, $links->length);
        $page = $response->viewData('movements');
        $expected = $first ? $page->url(1) : $page->nextPageUrl();
        foreach ($links as $link) {
            $this->assertSame($expected, $link->getAttribute('href'));
        }
        return $links->item(0)->getAttribute('href');
    }

    private function assertRow($response, InventoryStock $row, array $ids): void
    {
        $response->assertOk();
        $stock = $response->viewData('stock');
        $this->assertSame($row->id, $stock->id);
        $this->assertSame($row->fresh()->quantity, $stock->quantity);
        $this->assertSame($row->branch_id, $stock->branch_id);
        $this->assertSame($ids, $response->viewData('movements')->getCollection()->modelKeys());
    }

    public function test_selected_row_and_tied_dates_keep_exact_ids_and_quantity_across_pages(): void
    {
        $this->freezeTime();
        [$org, $product, $east, $west, $main] = $this->fixtures();
        $id = $this->record($east, 'EAST-ONLY');
        $this->record($main, 'UNASSIGNED-ONLY');
        $foreign = $this->tenant('ROW099');
        $other = $this->stock($this->product($org, 'Other SKU'), $west->branch_id, 14);
        $this->record($other, 'WRONG-PRODUCT');
        // Synthetic inconsistent FK pair: both referenced IDs exist, tenant differs.
        InventoryMovement::create(['company_id'=>$foreign->id, 'product_id'=>$product->id,
            'branch_id'=>$west->branch_id, 'type'=>'opening', 'quantity'=>1, 'balance_after'=>900,
            'reference_number'=>'WRONG-TENANT']);
        $ids = [];
        foreach (range(1, 31) as $n) {
            $ids[] = $this->record($west, "WEST-$n!");
        }
        $ids = array_reverse($ids);
        $before = $this->balances();
        $this->actingAs($this->actor($org, 'company_admin'));
        $index = $this->get(route('inventory.index'))->assertOk();
        $this->assertRow($this->get($this->rowLink($index, $east)), $east, [$id]);
        $westLink = $this->rowLink($index, $west);
        $first = $this->get($westLink);
        $this->assertRow($first, $west, array_slice($ids, 0, 30));
        $first->assertDontSee('WRONG-TENANT')->assertDontSee('WRONG-PRODUCT')->assertDontSee('EAST-ONLY')->assertDontSee('UNASSIGNED-ONLY');
        $page = $first->viewData('movements');
        $this->assertSame(31, $page->total());
        $next = $this->pagerLink($first);
        parse_str(parse_url($next, PHP_URL_QUERY), $query);
        $this->assertSame((string)$west->id, $query['stock_id']);
        $this->assertSame((string)$west->branch_id, $query['history_branch']);
        $this->assertSame('2', $query['page']);
        $this->assertRow($this->get($next)->assertSee('WEST-1!'), $west, [$ids[30]]);
        $stale = $this->get($westLink.'&page=99')->assertSee('View first page');
        $back = $this->pagerLink($stale, true);
        $this->assertRow($this->get($back), $west, array_slice($ids, 0, 30));
        $this->assertSame($before, $this->balances());
    }

    public function test_legacy_bookmark_offers_only_current_authorized_choices_and_no_mixed_data(): void
    {
        [$org, $product, $east, $west, $main] = $this->fixtures();
        $id = $this->record($east, 'EAST-ONLY');
        $this->record($west, 'WEST-ONLY');
        $this->record($main, 'MAIN-ONLY');
        $legacy = route('inventory.product-movements', $product->id);
        $this->getJson($legacy)->assertUnauthorized();
        $this->getJson($this->url($west))->assertUnauthorized();
        $this->actingAs($this->actor($org, 'pos_admin'));
        $all = $this->get($legacy)->assertOk()->assertViewMissing('stock')->assertViewMissing('movements');
        foreach ([$east, $west, $main] as $row) {
            $this->choice($all, $row);
        }
        $this->actingAs($this->actor($org, 'pos_cashier', $east->branch_id));
        $legacyPage = $this->get($legacy.'?page=2')->assertOk()->assertViewMissing('movements')
            ->assertDontSee('WEST-ONLY')->assertDontSee('EAST-ONLY')->assertDontSee('MAIN-ONLY');
        $this->assertRow($this->get($this->choice($legacyPage, $east)), $east, [$id]);
        $index = $this->get(route('inventory.index'))->assertOk();
        foreach ([$west, $main] as $denied) {
            $this->rowLink($index, $denied, false);
            $index->assertDontSee($this->url($denied));
            $legacyPage->assertDontSee($this->url($denied));
            $this->get($this->url($denied))->assertNotFound();
        }
    }

    public function test_manager_assignment_is_checked_again_on_next_page(): void
    {
        [$org, $product, $east, $west] = $this->fixtures();
        $manager = $this->actor($org, 'pos_manager');
        DB::table('branch_user')->insert(['user_id'=>$manager->id, 'branch_id'=>$west->branch_id, 'access_level'=>'read_only']);
        foreach (range(1,31) as $n) {
            $this->record($west, 'PRIVATE-'.$n);
        }
        $this->actingAs($manager);
        $this->get($this->url($east))->assertNotFound();
        $index = $this->get(route('inventory.index'))->assertOk();
        $page = $this->get($this->rowLink($index, $west))->assertOk();
        $next = $this->pagerLink($page);
        DB::table('branch_user')->where('user_id', $manager->id)->delete();
        $this->get($next)->assertNotFound()->assertDontSee('PRIVATE-1');
        $this->get(route('inventory.product-movements', $product->id))->assertOk()
            ->assertSee('No authorized stock row')->assertViewMissing('movements');
    }

    public function test_manager_falls_back_only_to_active_default_after_last_pivot_is_removed(): void
    {
        [$org, $product, $east, $west, $main] = $this->fixtures();
        $manager = $this->actor($org, 'pos_manager', $east->branch_id);
        DB::table('branch_user')->insert(['user_id'=>$manager->id, 'branch_id'=>$west->branch_id, 'access_level'=>'read_only']);
        $eastId = $this->record($east, 'DEFAULT-EAST');
        $this->freezeTime();
        $ids = [];
        foreach (range(1, 31) as $n) {
            $ids[] = $this->record($west, "PIVOT-WEST-$n!");
        }
        $before = $this->balances();
        $this->actingAs($manager);
        $index = $this->get(route('inventory.index'))->assertOk();
        $this->rowLink($index, $east, false);
        $this->get($this->url($east))->assertNotFound();
        $westHref = $this->rowLink($index, $west);
        $page = $this->get($westHref)->assertOk();
        $this->assertRow($page, $west, array_slice(array_reverse($ids), 0, 30));
        $next = $this->pagerLink($page);
        $this->assertRow($this->get($next), $west, [$ids[0]]);

        DB::table('branch_user')->where('user_id', $manager->id)->where('branch_id', $west->branch_id)->delete();
        $this->get($next)->assertNotFound()->assertDontSee('PIVOT-WEST-1!');
        $this->get($westHref)->assertNotFound();
        $index = $this->get(route('inventory.index'))->assertOk();
        $this->rowLink($index, $west, false);
        $this->rowLink($index, $main, false);
        $eastHref = $this->rowLink($index, $east);
        $this->assertRow($this->get($eastHref)->assertSee('DEFAULT-EAST')->assertDontSee('PIVOT-WEST-'), $east, [$eastId]);
        $legacy = $this->get(route('inventory.product-movements', $product->id))->assertOk()
            ->assertViewMissing('movements')->assertDontSee($westHref)->assertDontSee($this->url($main));
        $this->assertRow($this->get($this->choice($legacy, $east)), $east, [$eastId]);

        Branch::whereKey($east->branch_id)->update(['is_active'=>false]);
        $this->get($eastHref)->assertNotFound();
        $this->get($westHref)->assertNotFound();
        $this->get(route('inventory.product-movements', $product->id))->assertOk()
            ->assertSee('No authorized stock row')->assertViewMissing('movements');
        $this->assertSame($before, $this->balances());
    }

    public function test_zero_and_empty_are_distinct_and_null_scope_is_not_guessed(): void
    {
        [$org, $product, $east, $west, $main] = $this->fixtures();
        $this->actingAs($this->actor($org, 'company_admin'));
        $index = $this->get(route('inventory.index'))->assertOk();
        $this->assertRow($this->get($this->rowLink($index, $main))->assertSee('No movements recorded for this stock row.'), $main, []);
        $id = $this->record($main, 'NULL-ONLY');
        $this->assertRow($this->get($this->url($main))->assertSee('NULL-ONLY'), $main, [$id]);
        $east->update(['quantity'=>0]);
        $eastId = $this->record($east, 'ZERO-BALANCE');
        $zero = $this->get($this->url($east))->assertSee('ZERO-BALANCE');
        $this->assertRow($zero, $east, [$eastId]);
        $this->assertMatchesRegularExpression('~<p class="text-2xl font-bold [^"]+">0</p>~', $zero->getContent());
        $other = $this->stock($product, null, 82);
        $before = $this->balances();
        foreach ([$this->url($main), $this->url($other), route('inventory.product-movements', $product->id)] as $url) {
            $this->get($url)->assertOk()->assertSee('need reconciliation')->assertDontSee('NULL-ONLY')
                ->assertViewMissing('stock')->assertViewMissing('movements');
        }
        $this->assertSame($before, $this->balances());
    }

    public function test_branchless_company_can_follow_one_unassigned_row_only(): void
    {
        $org = $this->tenant('ROW003');
        $product = $this->product($org, 'Legacy');
        $row = $this->stock($product, null, 23);
        $id = $this->record($row, 'LEGACY');
        $this->actingAs($this->actor($org, 'employee'));
        $legacy = $this->get(route('inventory.product-movements', $product->id))->assertOk();
        $this->assertRow($this->get($this->choice($legacy, $row)), $row, [$id]);
    }

    public function test_tenant_product_branch_and_stale_selection_never_fall_back(): void
    {
        [$org, $product, $east, $west] = $this->fixtures();
        $foreign = $this->tenant('ROW002');
        $outside = $this->stock($this->product($foreign, 'Foreign'), null, 77);
        $other = $this->stock($this->product($org, 'Other'), null, 52);
        $foreignBranch = Branch::create(['company_id'=>$foreign->id,'name'=>'Outside','code'=>'OUT','is_active'=>true]);
        $bad = $this->stock($product, $foreignBranch->id, 76);
        $this->actingAs($this->actor($org, 'company_admin'));
        $base = route('inventory.product-movements', $product->id);
        $this->get($this->url($outside))->assertNotFound();
        $this->get($this->url($bad))->assertNotFound();
        foreach ([$outside->id, $other->id, 999999] as $id) {
            $this->get($base."?stock_id=$id&history_branch=none")->assertNotFound();
        }
        foreach (['stock_id=', 'stock_id=0&history_branch=none', 'stock_id[]=1', 'history_branch=none', 'stock_id='.$east->id] as $badInput) {
            $this->getJson($base.'?'.$badInput)->assertUnprocessable();
        }
        $this->get($base.'?stock_id='.$east->id.'&history_branch='.$west->branch_id)->assertNotFound();
        Branch::whereKey($west->branch_id)->update(['is_active'=>false]);
        $this->get($this->url($west))->assertNotFound();
        $this->get($base)->assertDontSee($this->url($west));
        $old = $this->url($east);
        $east->delete();
        $this->stock($product, $east->branch_id, 999);
        $this->get($old)->assertNotFound();
    }

    public function test_a_deleted_branch_does_not_merge_histories_or_redirect_old_links(): void
    {
        [$org, $product, $east, $west, $main] = $this->fixtures();
        $this->record($main, 'LEGACY-ONLY');
        $this->record($west, 'WEST-ONLY');
        $this->actingAs($this->actor($org, 'company_admin'));
        $old = $this->url($west);
        $this->get($old)->assertOk()->assertSee('WEST-ONLY')->assertDontSee('LEGACY-ONLY');
        DB::table('branches')->where('id', $west->branch_id)->delete();
        $this->assertNull($west->fresh()->branch_id);
        $before = $this->balances();
        $this->get($old)->assertNotFound();
        foreach ([$main, $west->fresh()] as $row) {
            $this->get($this->url($row))->assertOk()->assertSee('need reconciliation')
                ->assertDontSee('WEST-ONLY')->assertDontSee('LEGACY-ONLY')
                ->assertViewMissing('stock')->assertViewMissing('movements');
        }
        $this->assertSame($before, $this->balances());
    }

    public function test_single_stock_product_history_renders_one_existing_movement(): void
    {
        Http::preventStrayRequests();
        $org = $this->tenant('ROW004');
        $product = $this->product($org, 'Legacy');
        $row = $this->stock($product, null, 23);
        $id = $this->record($row, 'LEGACY');
        $this->actingAs($this->actor($org, 'company_admin'));
        $before = $this->balances();
        $page = $this->get(route('inventory.product-movements', $product->id))->assertOk();
        $this->assertSame($before, $this->balances());
        $this->assertSame(1, $this->document($page)->query('//tbody/tr[td[normalize-space(.)="LEGACY"]]')->length);
        $this->assertRow($page, $row, [$id]);
    }

    public function test_single_stock_bookmark_requires_active_authorized_branch(): void
    {
        Http::preventStrayRequests();
        $org = $this->tenant('ROW005');
        $product = $this->product($org, 'Scoped');
        $east = Branch::create(['company_id'=>$org->id, 'name'=>'East', 'code'=>'East', 'is_active'=>true]);
        $west = Branch::create(['company_id'=>$org->id, 'name'=>'West', 'code'=>'West', 'is_active'=>true]);
        $row = $this->stock($product, $east->id, 0);
        $id = $this->record($row, 'EAST-ONLY');
        $before = $this->balances();
        $legacy = route('inventory.product-movements', $product->id);
        $this->actingAs($this->actor($org, 'pos_cashier', $west->id));
        $this->get($legacy)->assertOk()->assertViewMissing('movements')->assertDontSee('EAST-ONLY');
        $this->actingAs($this->actor($org, 'pos_manager', $east->id));
        $this->assertRow($this->get($legacy)->assertSee('EAST-ONLY'), $row, [$id]);
        $this->get($legacy.'?page=2')->assertViewMissing('movements');
        Branch::whereKey($east->id)->update(['is_active'=>false]);
        $this->get($legacy)->assertOk()->assertViewMissing('movements')->assertDontSee('EAST-ONLY');
        $this->assertSame($before, $this->balances());
    }
}
