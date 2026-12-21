<?php

namespace Tests\Feature;

use App\Http\Middleware\DiApiSubscriptionAccess;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\DiInvoiceMath;
use App\Services\FbrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The DI push API's create endpoint mirrored the panel's monthly quota check
 * but not the panel's FIRST check — SubscriptionAccessService::hasAccess()
 * (CheckPlanLimit step 1). An approved company whose plan had expired could
 * therefore keep creating invoices through its API key while its panel was
 * locked. These tests pin the gate on the billable endpoint and keep the
 * read-only status endpoint open for reconciliation.
 *
 * Run:
 *   php vendor/bin/phpunit tests/Feature/DiApiSubscriptionAccessTest.php --testdox
 */
class DiFinancialSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private string $apiKey;
    private PricingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'DI API Access Co',
            'ntn' => 'DIAPI-ACCESS-1',
            'product_type' => 'di',
            'status' => 'approved',
            'company_status' => 'active',
            'province' => 'Punjab',
        ]);

        $this->apiKey = "dik_{$this->company->id}_access_test";
        $this->company->forceFill(['di_api_key_hash' => hash('sha256', $this->apiKey)])->save();

        $this->plan = PricingPlan::create([
            'name' => 'DI Access Plan ' . $this->company->id,
            'product_type' => 'di',
            'price' => 5000,
            'is_trial' => false,
            'invoice_limit' => -1,
        ]);
    }

    /* ─────────────────────────── helpers ─────────────────────────── */

    private function subscription(array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'company_id' => $this->company->id,
            'pricing_plan_id' => $this->plan->id,
            'active' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'override_type' => 'none',
        ], $overrides));
    }

    private function api()
    {
        return $this->withHeader('Authorization', "Bearer {$this->apiKey}");
    }

    private function payload(string $reference): array
    {
        return [
            'client_reference' => $reference,
            'mode' => 'draft',
            'buyer_name' => 'API Buyer',
            'buyer_address' => 'Lahore',
            'document_type' => 'Sale Invoice',
            'destination_province' => 'Punjab',
            'items' => [[
                'hs_code' => '33049900',
                'description' => 'Shampoo 200ml',
                'quantity' => 1,
                'price' => 500,
                'tax' => 90,
                'schedule_type' => 'standard',
                'tax_rate' => 18,
            ]],
        ];
    }

    public function test_api_totals_include_further_tax_and_match_the_payload(): void
    {
        $this->subscription(); $payload = $this->payload('further-tax');
        $payload['items'][0]['further_tax'] = 20;
        $response = $this->api()->postJson('/api/di/v1/invoices', $payload)->assertStatus(201)->assertJsonPath('invoice.total_amount', 610);
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'items'])->findOrFail($response->json('invoice.id'));
        $fiscal = (new \App\Services\FbrService())->buildPayload($invoice);
        $this->assertSame(610.0, $fiscal['items'][0]['totalValues']);
        $pdf = \App\Services\InvoicePdfService::buildData($invoice);
        $this->assertSame(610.0, $pdf['net_receivable']);
        $this->assertSame([], \App\Services\DiInvoiceMath::snapshotErrors($invoice, $fiscal));
    }

    public function test_mrp_tax_base_does_not_replace_actual_sale_consideration(): void
    {
        $this->subscription(); $payload = $this->payload('mrp-sale');
        $payload['items'][0] = array_replace($payload['items'][0], ['price' => 80, 'tax' => 18, 'mrp' => 100, 'schedule_type' => '3rd_schedule']);
        $response = $this->api()->postJson('/api/di/v1/invoices', $payload)->assertStatus(201)->assertJsonPath('invoice.total_amount', 98);
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'items'])->findOrFail($response->json('invoice.id'));
        $fiscal = (new \App\Services\FbrService())->buildPayload($invoice);
        $this->assertSame(80.0, $fiscal['items'][0]['valueSalesExcludingST']);
        $this->assertSame(100.0, $fiscal['items'][0]['fixedNotifiedValueOrRetailPrice']);
        $this->assertSame(18.0, $fiscal['items'][0]['salesTaxApplicable']);
        $this->assertSame([], \App\Services\DiInvoiceMath::snapshotErrors($invoice, $fiscal));
    }

    public function test_conflicting_supplied_tax_is_rejected_before_creation(): void
    {
        $this->subscription(); $payload = $this->payload('wrong-tax'); $payload['items'][0]['tax'] = 0;
        $this->api()->postJson('/api/di/v1/invoices', $payload)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_historical_header_mismatch_requires_review_without_rewriting_it(): void
    {
        $this->subscription(); $response = $this->api()->postJson('/api/di/v1/invoices', $this->payload('historic'))->assertStatus(201);
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'items'])->findOrFail($response->json('invoice.id'));
        $invoice->total_amount = 1; $invoice->save();
        $fiscal = (new \App\Services\FbrService())->buildPayload($invoice);
        $this->assertNotEmpty(\App\Services\DiInvoiceMath::snapshotErrors($invoice, $fiscal));
        $this->assertSame('1', (string) $invoice->fresh()->total_amount);
    }
    public function test_panel_form_and_draft_save_share_the_mrp_calculation(): void
    {
        $this->subscription();
        $user = \App\Models\User::create(['name' => 'Fictional owner', 'email' => 'panel@di-test.invalid', 'password' => 'unused', 'role' => 'company_admin', 'is_active' => true, 'company_id' => $this->company->id]);
        $form = $this->actingAs($user)->get('/invoice/create');
        $this->assertSame(200, $form->getStatusCode(), (string) $form->headers->get('Location'));
        $payload = $this->payload('panel-mrp'); unset($payload['client_reference'], $payload['mode']);
        $payload['save_as_draft'] = '1';
        $payload['items'][0] = array_replace($payload['items'][0], ['price' => 80, 'tax' => 18, 'mrp' => 100, 'schedule_type' => '3rd_schedule']);
        $this->actingAs($user)->post('/invoice/store', $payload)->assertRedirect();
        $invoice = Invoice::withoutGlobalScopes()->sole();
        $this->assertSame(98.0, (float) $invoice->total_amount);
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->fbr_invoice_number);
    }

    public function test_api_preserves_discount_and_holds_submit_mode_as_a_draft(): void
    {
        Http::fake();
        $this->subscription();
        $payload = $this->payload('discount-submit');
        $payload['mode'] = 'submit';
        $payload['items'][0] = array_replace($payload['items'][0], [
            'price' => 1000, 'discount' => 100, 'tax' => 162,
        ]);

        $response = $this->api()->postJson('/api/di/v1/invoices', $payload)
            ->assertCreated()
            ->assertJsonPath('invoice.invoice_status', 'draft')
            ->assertJsonPath('invoice.total_sales_tax', 162)
            ->assertJsonPath('invoice.total_amount', 1062)
            ->assertJsonPath('invoice.fbr_invoice_number', null);
        $this->assertStringContainsString('trade discount', $response->json('fbr_submission_hold_reason'));
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'items'])->findOrFail($response->json('invoice.id'));
        $this->assertSame(100.0, (float) $invoice->items->sole()->discount);
        $this->assertFalse((bool) $invoice->is_fbr_processing);
        $fiscal = app(FbrService::class)->buildPayload($invoice, true);
        $this->assertSame(900.0, $fiscal['items'][0]['valueSalesExcludingST']);
        $this->assertSame(100.0, $fiscal['items'][0]['discount']);
        $this->assertSame(1062.0, $fiscal['items'][0]['totalValues']);
        $this->assertSame([], DiInvoiceMath::snapshotErrors($invoice, $fiscal));

        $payload['items'][0]['discount'] = '100.00';
        $this->api()->postJson('/api/di/v1/invoices', $payload)->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('invoice.id', $invoice->id)
            ->assertJsonPath('fbr_submission_hold_reason', $response->json('fbr_submission_hold_reason'));
        $payload['items'][0]['discount'] = '101.00';
        $this->api()->postJson('/api/di/v1/invoices', $payload)->assertConflict()
            ->assertJsonPath('error', 'client_reference_conflict');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_api_mrp_remains_the_tax_base_after_trade_discount(): void
    {
        Http::fake();
        $this->subscription();
        $payload = $this->payload('discount-mrp');
        $payload['items'][0] = array_replace($payload['items'][0], [
            'price' => 1000, 'discount' => 100, 'tax' => 216, 'mrp' => 1200, 'schedule_type' => '3rd_schedule',
        ]);
        unset($payload['items'][0]['tax_rate']);

        $response = $this->api()->postJson('/api/di/v1/invoices', $payload)
            ->assertCreated()
            ->assertJsonPath('invoice.total_amount', 1116)
            ->assertJsonPath('invoice.total_sales_tax', 216);
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'items'])->findOrFail($response->json('invoice.id'));
        $fiscal = app(FbrService::class)->buildPayload($invoice, true);
        $this->assertSame(900.0, $fiscal['items'][0]['valueSalesExcludingST']);
        $this->assertSame(1200.0, $fiscal['items'][0]['fixedNotifiedValueOrRetailPrice']);
        $this->assertSame(216.0, $fiscal['items'][0]['salesTaxApplicable']);
        $this->assertSame([], DiInvoiceMath::snapshotErrors($invoice, $fiscal));
        Http::assertNothingSent();
    }

    public function test_zero_discount_replays_a_reference_created_without_it(): void
    {
        $this->subscription();
        $payload = $this->payload('no-discount');
        $created = $this->api()->postJson('/api/di/v1/invoices', $payload)->assertCreated();
        $payload['items'][0]['discount'] = '0.00';
        $this->api()->postJson('/api/di/v1/invoices', $payload)->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('invoice.id', $created->json('invoice.id'));
    }

    public function test_company_number_and_issue_date_survive_panel_list_edit_and_print_without_replacing_the_fiscal_reference(): void
    {
        Http::fake();
        $this->subscription();
        $owner = User::create([
            'name' => 'Synthetic owner', 'email' => 'numbering@di-test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true,
            'company_id' => $this->company->id,
        ]);
        $payload = $this->payload('manual');
        unset($payload['client_reference'], $payload['mode']);
        $payload['company_invoice_number'] = 'INV/0007-A';
        $payload['invoice_date'] = '2025-11-14';
        $this->actingAs($owner)->get('/invoice/create')->assertOk()->assertSee('company_invoice_number');
        $this->post('/invoice/store', $payload)->assertSessionHasNoErrors()->assertRedirect('/invoices');
        $invoice = Invoice::withoutGlobalScopes()->with(['items', 'company'])->sole();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame('INV/0007-A', $invoice->invoice_number);
        $this->assertSame('D0001', $invoice->internal_invoice_number);
        $this->assertSame('2025-11-14', $invoice->invoice_date);
        $this->assertNull($invoice->fbr_invoice_number);
        $this->assertNull($invoice->reference_invoice_number);
        $this->get('/invoices?search=INV%2F0007-A')->assertOk()->assertSee('INV/0007-A');
        $this->get('/invoice/'.$invoice->id.'/edit')->assertOk()->assertSee('INV/0007-A');
        $html = view('invoice.pdf-bw', \App\Services\InvoicePdfService::buildData($invoice))->render();
        $this->assertStringContainsString('INV/0007-A', $html);
        $this->assertStringContainsString('14 Nov 2025', $html);
        $fiscal = (new FbrService())->buildPayload($invoice);
        $this->assertSame('2025-11-14', $fiscal['invoiceDate']);
        $this->assertStringEndsWith('DI00001', $fiscal['invoiceRefNo']);

        $this->post('/invoice/store', $payload)->assertSessionHasErrors('company_invoice_number');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count());
        $this->post('/invoice/'.$invoice->id.'/duplicate')->assertRedirect();
        $copy = Invoice::withoutGlobalScopes()->whereKeyNot($invoice->id)->sole();
        $this->assertSame('D0002', $copy->display_invoice_number);
        $this->assertFalse($copy->uses_company_invoice_number);
        Http::assertNothingSent();
    }

    public function test_panel_save_edit_duplicate_and_submit_keep_the_discounted_draft(): void
    {
        Http::fake();
        $this->subscription();
        $user = User::create([
            'name' => 'Fictional owner', 'email' => 'trade-discount@di-test.invalid',
            'password' => 'unused', 'role' => 'company_admin', 'is_active' => true,
            'company_id' => $this->company->id,
        ]);
        $payload = $this->payload('panel-discount');
        unset($payload['client_reference'], $payload['mode'], $payload['items'][0]['tax_rate']);
        $payload['items'][0] = array_replace($payload['items'][0], [
            'price' => 1000, 'discount' => 100, 'tax' => 162,
        ]);

        $this->actingAs($user)->get('/invoice/create')->assertOk()->assertSee('Trade Discount');
        $this->post('/invoice/store', $payload)->assertRedirect('/invoices');
        $invoice = Invoice::withoutGlobalScopes()->sole();
        $this->assertSame(100.0, (float) $invoice->items()->sole()->discount);
        $this->assertSame(1062.0, (float) $invoice->total_amount);
        $this->assertSame(18.0, (float) $invoice->items()->sole()->tax_rate);
        $this->get('/invoice/'.$invoice->id.'/edit')->assertOk()->assertSee('Trade Discount');

        $payload['items'][0] = array_replace($payload['items'][0], ['discount' => 200, 'tax' => 144, 'further_tax' => 10]);
        $this->put('/invoice/'.$invoice->id, $payload)->assertRedirect('/invoice/'.$invoice->id);
        $this->assertSame(200.0, (float) $invoice->items()->sole()->discount);
        $this->assertSame(954.0, (float) $invoice->fresh()->total_amount);

        $this->post('/invoice/'.$invoice->id.'/duplicate')->assertRedirect();
        $duplicate = Invoice::withoutGlobalScopes()->whereKeyNot($invoice->id)->sole();
        $this->assertSame(200.0, (float) $duplicate->items()->sole()->discount);
        $this->assertSame(10.0, (float) $duplicate->items()->sole()->further_tax);
        $this->assertSame(954.0, (float) $duplicate->total_amount);

        $this->postJson('/invoice/'.$invoice->id.'/submit')->assertUnprocessable()
            ->assertJsonPath('status', 'error');
        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertFalse((bool) $invoice->fresh()->is_fbr_processing);
        Http::assertNothingSent();
    }

    public function test_api_rejects_a_discount_that_clears_the_sale_value(): void
    {
        $this->subscription();
        $payload = $this->payload('full-discount');
        $payload['items'][0]['discount'] = 500;

        $this->api()->postJson('/api/di/v1/invoices', $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.discount');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }
}
