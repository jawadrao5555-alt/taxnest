<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\PricingPlan;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\DiSellingPacking;
use App\Services\FbrService;
use App\Services\IntegrityHashService;
use App\Services\InvoicePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DiSellingPackingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->company = Company::create(['name' => 'Synthetic packing buyer', 'ntn' => 'DIPACKTEST',
            'product_type' => 'di', 'status' => 'approved', 'company_status' => 'active', 'province' => 'Punjab']);
        $this->key = 'dik_'.$this->company->id.'_packing_test';
        $this->company->forceFill(['di_api_key_hash' => hash('sha256', $this->key)])->save();
        $plan = PricingPlan::create(['name' => 'Kaarobar', 'product_type' => 'di', 'price' => 1000,
            'invoice_limit' => -1, 'is_trial' => false]);
        Subscription::create(['company_id' => $this->company->id, 'pricing_plan_id' => $plan->id,
            'active' => true, 'start_date' => now()->subDay(), 'end_date' => now()->addYear()]);
    }

    public static function examples(): array
    {
        return [
            'DAP bag' => ['KG', 'Bori 50 KG', '50', '1', '5000', 50, 100, 5000],
            'rice bags' => ['KG', 'Bag 25 KG', '25', '2', '2500', 50, 100, 5000],
            'carton twelve half litres' => ['LTR', 'Carton 12 x 500 ml', '6', '3', '6000', 18, 1000, 18000],
            'one and half litre bottles' => ['LTR', 'Bottle 1.5 litre', '1.5', '2', '1500', 3, 1000, 3000],
            'biscuit box' => ['PCS', 'Box 12 pieces', '12', '1', '120', 12, 10, 120],
            'nonterminating base rate' => ['PCS', 'Box 12 pieces', '12', '1', '100', 12, 8.333333, 100],
        ];
    }

    #[DataProvider('examples')]
    public function test_actual_api_persists_matching_packing_base_quantity_and_fiscal_totals(string $uom, string $label,
        string $factor, string $qty, string $price, float $baseQty, float $basePrice, float $value): void
    {
        [$product, $pack] = $this->product($uom, $label, $factor);
        $input = $this->payload($product, $pack, $qty, $price);
        $this->withHeader('Authorization', 'Bearer '.$this->key)->postJson('/api/di/v1/invoices', $input)->assertCreated();
        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $item = $invoice->items()->sole();
        $this->assertEquals($baseQty, $item->quantity);
        $this->assertEquals($basePrice, $item->price);
        $this->assertEquals($value, $invoice->total_value_excluding_st);
        $this->assertSame($qty, $item->selling_snapshot['selling_quantity']);
        $this->assertSame($factor, $item->selling_snapshot['factor']);
        $payload = app(FbrService::class)->buildPayload($invoice->load('items', 'company'), true);
        $this->assertEquals($baseQty, $payload['items'][0]['quantity']);
        $this->assertEquals($value, $payload['items'][0]['valueSalesExcludingST']);
        $this->assertEquals($invoice->total_amount, $payload['items'][0]['totalValues']);
        Http::assertNothingSent();
    }

    public function test_api_retry_reuses_original_snapshot_after_pack_definition_changes_and_rejects_changed_request(): void
    {
        [$product, $pack] = $this->product('KG', '25 KG bag', '25');
        $input = $this->payload($product, $pack, '2', '2500');
        $api = $this->withHeader('Authorization', 'Bearer '.$this->key);
        $api->postJson('/api/di/v1/invoices', $input)->assertCreated();
        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $snapshot = $invoice->items()->sole()->selling_snapshot;
        $product->update(['selling_packings' => DiSellingPacking::definitions([['label' => '50 KG bag', 'factor' => '50']], 'KG')]);
        $api->postJson('/api/di/v1/invoices', $input)->assertOk();
        $this->assertSame($snapshot, $invoice->items()->sole()->selling_snapshot);
        $input['items'][0]['selling_packing_id'] = $product->selling_packings[0]['id'];
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(409);
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_foreign_product_or_incompatible_fiscal_unit_is_refused_without_invoice(): void
    {
        [$product, $pack] = $this->product('KG', 'Bag', '25');
        $input = $this->payload($product, $pack, '1', '2500');
        $input['items'][0]['default_uom'] = 'Liter';
        $api = $this->withHeader('Authorization', 'Bearer '.$this->key);
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        $other = Company::create(['name' => 'Other tenant', 'ntn' => 'DIPACKOTHER', 'product_type' => 'di']);
        $product->update(['company_id' => $other->id]);
        $input['items'][0]['default_uom'] = 'KG';
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_inclusive_standard_and_third_schedule_rates_reconcile_without_live_fiscal_calls(): void
    {
        [$product, $pack] = $this->product('PCS', 'Twelve unit box', '12');
        foreach (['standard' => ['118', null, 118], '3rd_schedule' => ['143.20', '240', 143.2]] as $schedule => [$price, $mrp, $total]) {
            $input = $this->payload($product, $pack, '1', $price);
            $input['items'][0]['price_includes_tax'] = true;
            $input['items'][0]['schedule_type'] = $schedule;
            if ($mrp !== null) {
                $input['items'][0]['mrp'] = $mrp;
            }
            $this->withHeader('Authorization', 'Bearer '.$this->key)->postJson('/api/di/v1/invoices', $input)->assertCreated();
            $invoice = Invoice::withoutGlobalScopes()->where('client_reference', $input['client_reference'])->sole();
            $this->assertEquals($total, $invoice->total_amount);
            $this->assertEquals(100, $invoice->total_value_excluding_st);
            $payload = app(FbrService::class)->buildPayload($invoice->load('items', 'company'), true);
            $this->assertEquals($total, $payload['items'][0]['totalValues']);
        }
        Http::assertNothingSent();
    }

    #[DataProvider('specialRates')]
    public function test_special_rates_reconcile_packed_and_direct_drafts_with_the_pdf_and_fbr_payload(
        string $schedule, string $hs, string $gross, ?float $retailPrice, float $tax, float $fed,
        float $notifiedValue, string $scenario, string $rateLabel
    ): void {
        $this->travelTo(now()->setDate(2026, 11, 27));
        $this->company->update(['fbr_environment' => 'sandbox']);
        [$product, $pack] = $this->product('KG', '5 kg pack', '5');
        $product->update(['hs_code' => $hs]);

        foreach ([true, false] as $packed) {
            $input = $this->payload($product, $pack, '0.5', $gross);
            $input['invoice_date'] = '2026-11-27';
            $line = &$input['items'][0];
            $line['schedule_type'] = $schedule;
            if (!$packed) {
                $line['petroleum_levy'] = '0.00';
            }
            $line['tax_rate'] = 0;
            $line['tax'] = 0;
            if ($packed) {
                $line['price_includes_tax'] = true;
                $line['mrp'] = $retailPrice === null ? null : $retailPrice * 5;
            } else {
                unset($line['selling_packing_id']);
                $line['quantity'] = '2.5';
                $line['price'] = '400';
                $line['mrp'] = $retailPrice;
            }
            unset($line);

            $this->withHeader('Authorization', 'Bearer '.$this->key)->postJson('/api/di/v1/invoices', $input)->assertCreated();
            $invoice = Invoice::withoutGlobalScopes()->where('client_reference', $input['client_reference'])->sole()->load('items', 'company');
            $item = $invoice->items->sole();
            $this->assertSame(2.5, $item->quantity);
            $this->assertSame(18.0, $item->tax_rate);
            $this->assertSame($tax, $item->tax);
            $this->assertSame($fed, $item->di_federal_excise);
            $this->assertEquals(1000, $invoice->total_value_excluding_st);
            $this->assertEquals(1000 + $fed + $tax, $invoice->total_amount);

            $service = app(FbrService::class);
            $payload = $service->buildPayload($invoice, true);
            $this->assertSame($scenario, $payload['scenarioId']);
            $this->assertSame($rateLabel, $payload['items'][0]['rate']);
            $this->assertSame($tax, $payload['items'][0]['salesTaxApplicable']);
            $this->assertSame($fed, $payload['items'][0]['fedPayable']);
            $this->assertSame($notifiedValue, $payload['items'][0]['fixedNotifiedValueOrRetailPrice']);
            $this->assertEquals($invoice->total_amount, $payload['items'][0]['totalValues']);
            $this->assertSame($scenario === 'SN022' ? '56' : '', $payload['items'][0]['sroItemSerialNo']);
            $invoice->company->fbr_environment = 'production';
            $production = $service->buildPayload($invoice, true);
            $this->assertArrayNotHasKey('scenarioId', $production);
            if ($scenario === 'SN021') {
                $this->assertSame('Cement /Concrete Block', $item->sale_type);
            }
            $this->assertSame($item->sale_type, $payload['items'][0]['saleType']);
            $this->assertSame($item->sale_type, $production['items'][0]['saleType']);
            $this->assertSame($payload['items'], $production['items']);

            $html = view('invoice.pdf-bw', InvoicePdfService::buildData($invoice))->render();
            $this->assertStringContainsString($rateLabel, $html);
            $this->assertStringContainsString(number_format(1000 + $fed + $tax, 2), $html);
            $fed === 0.0 ? $this->assertStringNotContainsString('Federal Excise Duty</td>', $html)
                : $this->assertStringContainsString('Federal Excise Duty</td>', $html);
        }
        Http::assertNothingSent();
    }

    public static function specialRates(): array
    {
        return [
            'mixed sales tax' => ['di_potassium_kg', '2829.1910', '2660', null, 330.0, 0.0, 0.0, 'SN022', '18% along with rupees 60 per kilogram'],
            'bulk cement' => ['di_cement_kg', '2523.2900', '2383.60', null, 181.8, 10.0, 0.0, 'SN021', 'Rs.4'],
            'retail-packed cement' => ['di_cement_retail_kg', '2523.2900', '2470', 500.0, 225.0, 10.0, 1250.0, 'SN021', 'Rs.4'],
        ];
    }

    public function test_special_rates_reject_an_incompatible_hs_unit_date_or_missing_retail_price(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 27));
        [$product, $pack] = $this->product('KG', '5 kg pack', '5');
        $input = $this->payload($product, $pack, '1', '500');
        unset($input['items'][0]['selling_packing_id'], $input['items'][0]['product_id']);
        $input['invoice_date'] = '2026-11-27';
        $input['items'][0]['schedule_type'] = 'di_potassium_kg';
        $api = $this->withHeader('Authorization', 'Bearer '.$this->key);
        $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();

        foreach (['2829X1910', '2829..1910', '282.91910'] as $invalidHs) {
            $input['items'][0]['hs_code'] = $invalidHs;
            $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();
        }
        $input['items'][0]['hs_code'] = '28291910';
        $this->assertTrue(\App\Services\DiSpecialTax::matchesHs(
            \App\Services\DiSpecialTax::RULES['di_potassium_kg'], '28291910'
        ));
        $input['items'][0]['petroleum_levy'] = '0.01';
        $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();
        unset($input['items'][0]['petroleum_levy']);

        $input['items'][0]['hs_code'] = '2829.1910';
        $input['items'][0]['default_uom'] = 'Liter';
        $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();
        $input['items'][0]['default_uom'] = 'KG';
        $input['invoice_date'] = '2026-06-30';
        $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();

        $input['invoice_date'] = '2026-11-27';
        $input['items'][0]['hs_code'] = '2523.2900';
        $input['items'][0]['schedule_type'] = 'di_cement_retail_kg';
        $api->postJson('/api/di/v1/invoices', $input)->assertUnprocessable();
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_packing_return_uses_original_conversion_after_catalogue_edit_and_blocks_excess(): void
    {
        [$product, $pack] = $this->product('KG', '25 KG bag', '25');
        $sale = $this->payload($product, $pack, '2', '2500');
        $api = $this->withHeader('Authorization', 'Bearer '.$this->key);
        $api->postJson('/api/di/v1/invoices', $sale)->assertCreated();
        $invoice = Invoice::withoutGlobalScopes()->where('client_reference', $sale['client_reference'])->sole();
        $invoice->update(['status' => 'locked']);
        $original = $invoice->items()->sole();
        $product->update(['selling_packings' => DiSellingPacking::definitions([['label' => '50 KG bag', 'factor' => '50']], 'KG')]);
        $input = $this->payload($product, $pack, '1', '2500');
        $input['document_type'] = 'Credit Note';
        $input['reference_invoice_number'] = $invoice->invoice_number;
        $input['items'][0]['source_invoice_item_id'] = $original->id;
        $input['items'][0]['mrp'] = '';
        $tampered = $input;
        $tampered['items'][0]['mrp'] = '3000';
        $api->postJson('/api/di/v1/invoices', $tampered)->assertStatus(422);
        $api->postJson('/api/di/v1/invoices', $input)->assertCreated();
        $return = Invoice::withoutGlobalScopes()->where('client_reference', $input['client_reference'])->sole();
        $this->assertEquals(25, $return->items()->sole()->quantity);
        $this->assertSame('25', $return->items()->sole()->selling_snapshot['factor']);
        foreach ([$invoice, $return] as $document) {
            $document->load('items', 'company');
            $data = \App\Services\InvoicePdfService::buildData($document);
            $html = view('invoice.pdf-bw', $data)->render();
            $quantity = $document->is($invoice) ? '2' : '1';
            $this->assertStringContainsString($quantity.' × 25 KG bag', $html);
            $this->assertStringNotContainsString('50 KG bag', $html);
        }
        $input['client_reference'] = 'excess-packing-return';
        $input['items'][0]['quantity'] = '2';
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertSame($original->selling_snapshot, $invoice->items()->sole()->selling_snapshot);
        $owner = \App\Models\User::create(['name' => 'Synthetic return owner', 'email' => 'packing-return@test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true, 'company_id' => $this->company->id]);
        $this->actingAs($owner)->post('/invoice/'.$return->id.'/duplicate')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->where('document_type', 'Credit Note')->count());
        $this->post('/invoice/'.$return->id.'/duplicate')->assertSessionHasErrors('items');
        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->where('document_type', 'Credit Note')->count());

    }

    public function test_current_proof_covers_packing_snapshot_and_legacy_hashes_are_preserved(): void
    {
        [$product, $pack] = $this->product('KG', '25 KG bag', '25');
        $input = $this->payload($product, $pack, '1', '2500');
        $this->withHeader('Authorization', 'Bearer '.$this->key)->postJson('/api/di/v1/invoices', $input)->assertCreated();
        $invoice = Invoice::withoutGlobalScopes()->where('client_reference', $input['client_reference'])->sole();
        $invoice->integrity_hash = IntegrityHashService::generate($invoice);
        $invoice->save();
        $hash = $invoice->integrity_hash;
        $this->assertSame('verified_current', IntegrityHashService::verificationStatus($invoice));
        $invoice->update(['status' => 'locked']);
        $owner = \App\Models\User::create(['name' => 'Synthetic proof owner', 'email' => 'packing-proof@test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true, 'company_id' => $this->company->id]);
        $this->actingAs($owner)->get('/invoice/'.$invoice->id)->assertOk()
            ->assertSee('Editing locked')->assertSee('Current proof verified')
            ->assertSee('data-integrity-status="verified_current"', false)
            ->assertSee('current original proof verified')->assertSee('FBR acceptance evidence unavailable');
        $item = $invoice->items()->sole();
        $snapshot = $item->selling_snapshot;
        $snapshot['factor'] = '50';
        $item->update(['selling_snapshot' => $snapshot]);
        $this->assertSame('failed', IntegrityHashService::verificationStatus($invoice));
        $this->get('/invoice/'.$invoice->id)->assertOk()->assertSee('stored data differs from its original proof')
            ->assertSee('Editing locked')->assertSee('Integrity check FAILED')
            ->assertDontSee('Current proof verified')->assertDontSee('SHA256 Protected');
        $this->assertSame($snapshot, $item->fresh()->selling_snapshot);
        $this->assertSame($hash, $invoice->fresh()->integrity_hash);
        $method = new \ReflectionMethod(IntegrityHashService::class, 'generateVersion');
        foreach ([2, 3] as $version) {
            $legacyHash = $method->invoke(null, $invoice->load('items'), $version);
            $invoice->update(['integrity_hash' => $legacyHash]);
            $this->assertSame('verified_legacy_v'.$version, IntegrityHashService::verificationStatus($invoice));
            $this->get('/invoice/'.$invoice->id)->assertOk()->assertSee('Legacy proof only')
                ->assertSee('limited coverage')->assertDontSee('Current proof verified')->assertDontSee('SHA256 Protected');
            $this->assertSame($legacyHash, $invoice->fresh()->integrity_hash);
        }
        $invoice->update(['integrity_hash' => null]);
        $this->get('/invoice/'.$invoice->id)->assertOk()->assertSee('Original proof missing')
            ->assertSee('Editing locked')->assertDontSee('Current proof verified')->assertDontSee('SHA256 Protected');
        $this->assertNull($invoice->fresh()->integrity_hash);
        $this->assertSame('locked', $invoice->fresh()->status);
    }

    public function test_unrepresentable_precision_and_excessive_amount_are_refused(): void
    {
        [$product, $pack] = $this->product('KG', 'Micropack', '0.000001');
        $input = $this->payload($product, $pack, '0.0001', '100');
        $api = $this->withHeader('Authorization', 'Bearer '.$this->key);
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        [$product, $pack] = $this->product('KG', 'Large packing', '1');
        $input = $this->payload($product, $pack, '100', '999999999999.99');
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        $input = $this->payload($product, $pack, '1', '100');
        $input['items'][0]['mrp'] = '999999999999.999999';
        $api->postJson('/api/di/v1/invoices', $input)->assertStatus(422);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_packing_barcode_search_returns_only_current_company_and_exact_packing(): void
    {
        [$product] = $this->product('KG', 'Searchable bag', '25');
        $packings = DiSellingPacking::definitions([['label' => 'Barcode bag', 'factor' => '25', 'barcode' => 'SYN-BAG-25']], 'KG');
        $product->update(['selling_packings' => $packings]);
        $other = Company::create(['name' => 'Synthetic foreign packing company', 'ntn' => 'FOREIGNPACK', 'product_type' => 'di']);
        Product::withoutGlobalScopes()->create(['company_id' => $other->id, 'name' => 'Foreign barcode product',
            'hs_code' => '33049900', 'uom' => 'KG', 'is_active' => true, 'selling_packings' => $packings]);
        app()->instance('currentCompanyId', $this->company->id);
        $response = app(\App\Http\Controllers\ProductController::class)->search(
            \Illuminate\Http\Request::create('/products/search', 'GET', ['q' => 'SYN-BAG-25']));
        $rows = $response->getData(true);
        $this->assertCount(1, $rows);
        $this->assertSame($product->id, $rows[0]['id']);
        $this->assertSame($packings[0]['id'], $rows[0]['matched_packing_id']);
        $this->assertSame('25', $rows[0]['selling_packings'][0]['factor']);
    }

    public function test_draft_header_edit_preserves_original_packing_after_catalogue_changes(): void
    {
        [$product, $pack] = $this->product('KG', 'Original bag', '25');
        $input = $this->payload($product, $pack, '2', '2500');
        $this->withHeader('Authorization', 'Bearer '.$this->key)->postJson('/api/di/v1/invoices', $input)->assertCreated();
        $invoice = Invoice::withoutGlobalScopes()->where('client_reference', $input['client_reference'])->sole();
        $line = $invoice->items()->sole();
        $original = $line->selling_snapshot;
        $product->update(['selling_packings' => []]);
        $owner = \App\Models\User::create(['name' => 'Synthetic packing owner', 'email' => 'packing-owner@test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true, 'company_id' => $this->company->id]);
        $edit = $input;
        unset($edit['mode'], $edit['client_reference']);
        $edit['buyer_address'] = 'Corrected synthetic address';
        $edit['items'] = [array_merge($line->only(['hs_code', 'description', 'default_uom', 'quantity', 'price', 'tax', 'tax_rate', 'schedule_type', 'mrp']),
            ['invoice_item_id' => $line->id])];
        $this->actingAs($owner)->put('/invoice/'.$invoice->id, $edit)->assertSessionHasNoErrors()->assertRedirect('/invoice/'.$invoice->id);
        $this->assertSame($original, $invoice->fresh()->items()->sole()->selling_snapshot);
        $this->assertEquals(50, $invoice->fresh()->items()->sole()->quantity);
        $this->assertEquals(5900, $invoice->fresh()->total_amount);
        $this->assertSame('Corrected synthetic address', $invoice->fresh()->buyer_address);
        Http::assertNothingSent();
    }

    public function test_product_packing_form_accepts_optional_blank_id_and_barcode(): void
    {
        $owner = \App\Models\User::create(['name' => 'Synthetic product owner', 'email' => 'packing-product@test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true, 'company_id' => $this->company->id]);
        $this->actingAs($owner)->post('/products', ['name' => 'Synthetic browser packing product', 'hs_code' => '99010000',
            'schedule_type' => 'standard', 'default_tax_rate' => '18', 'default_price' => '100', 'mrp' => '100',
            'uom' => 'Kilograms', 'selling_packings_present' => '1',
            'selling_packings' => [['id' => '', 'label' => '25 KG bag', 'factor' => '25', 'price' => '2500', 'barcode' => '']]])
            ->assertSessionHasNoErrors()->assertRedirect('/products');
        $product = Product::withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $this->assertSame('25', $product->selling_packings[0]['factor']);
        $this->assertSame('Kilograms', $product->selling_packings[0]['base_uom']);
    }

    private function product(string $uom, string $label, string $factor): array
    {
        $packings = DiSellingPacking::definitions([['label' => $label, 'factor' => $factor]], $uom);
        $product = Product::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Synthetic packing product',
            'hs_code' => '33049900', 'uom' => $uom, 'default_price' => 100, 'default_tax_rate' => 18,
            'schedule_type' => 'standard', 'is_active' => true, 'selling_packings' => $packings]);

        return [$product, $packings[0]];
    }

    private function payload(Product $product, array $pack, string $qty, string $price): array
    {
        return ['client_reference' => 'packing-'.bin2hex(random_bytes(8)), 'mode' => 'draft',
            'buyer_name' => 'Synthetic buyer', 'buyer_address' => 'Lahore', 'document_type' => 'Sale Invoice',
            'destination_province' => 'Punjab', 'items' => [['product_id' => $product->id,
                'selling_packing_id' => $pack['id'], 'hs_code' => $product->hs_code, 'default_uom' => $product->uom,
                'description' => $product->name, 'quantity' => $qty, 'price' => $price,
                'tax' => round((float) $qty * (float) $price * 0.18, 2), 'tax_rate' => 18, 'schedule_type' => 'standard']]];
    }
}
