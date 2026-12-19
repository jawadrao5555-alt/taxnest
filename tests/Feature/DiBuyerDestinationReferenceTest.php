<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\DiFbrReferences;
use App\Services\FbrService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class DiBuyerDestinationReferenceTest extends TestCase
{
    private function invoice(string $environment = 'production', string $destination = 'Islamabad Capital Territory'): Invoice
    {
        $company = new Company;
        $company->id = 415;
        $company->fbr_environment = $environment;
        $company->fbr_registration_no = '1234567';
        $company->fbr_business_name = 'Synthetic Seller';
        $company->address = 'Synthetic Lodhran address';

        $invoice = new Invoice;
        $invoice->setRelation('company', $company);
        $invoice->destination_province = $destination;
        $invoice->supplier_province = 'Punjab';
        $invoice->invoice_date = '2026-11-30';
        $invoice->document_type = 'Sale Invoice';
        $invoice->buyer_registration_type = 'Unregistered';
        $invoice->total_value_excluding_st = 1000;
        $invoice->total_sales_tax = 50;
        $invoice->total_amount = 1050;

        $item = new InvoiceItem;
        $item->schedule_type = 'services';
        $item->sale_type = 'Services';
        $item->hs_code = '9815.6000';
        $item->description = 'Synthetic service';
        $item->quantity = 1;
        $item->price = 1000;
        $item->tax_rate = 5;
        $item->tax = 50;
        $item->default_uom = 'Others';
        $item->sro_schedule_no = 'ICTO TABLE I';
        $item->serial_no = '1(ii)(ii)(a)';
        $invoice->setRelation('items', collect([$item]));

        return $invoice;
    }

    private function service(array|string $provinces): FbrService
    {
        config(['cache.default' => 'array']);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($provinces) {
            $this->assertSame('GET', $request->method());

            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/pdi/v1/provinces' => Http::response($provinces, 200, ['Content-Type' => 'application/json']),
                '/pdi/v2/HS_UOM' => Http::response([['uoM_ID' => 17, 'description' => 'Others']]),
                '/pdi/v1/transtypecode' => Http::response([['transaction_type_id' => 2, 'transaction_desc' => 'Services']]),
                '/pdi/v2/SaleTypeToRate' => Http::response([['rate_id' => 3, 'rate_desc' => '5%']]),
                '/pdi/v1/SroSchedule' => Http::response([['sro_id' => 4, 'sro_desc' => 'ICTO TABLE I']]),
                '/pdi/v2/SROItem' => Http::response([['sro_item_id' => 6, 'sro_item_desc' => '1(ii)(ii)(a)']]),
                default => throw new \RuntimeException('Unexpected FBR reference request'),
            };
        });
        $service = Mockery::mock(FbrService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('resolveDiToken')->andReturn('synthetic-di-token');
        $this->app->instance(DiFbrReferences::class, new DiFbrReferences($service));

        return $service;
    }

    public function test_production_validation_uses_the_same_buyer_label_as_the_shared_submission_payload(): void
    {
        $service = $this->service([
            ['stateProvinceCode' => 7, 'stateProvinceDesc' => 'PUNJAB'],
            ['stateProvinceCode' => 5, 'stateProvinceDesc' => 'CAPITAL TERRITORY'],
        ]);
        $invoice = $this->invoice();
        $item = $invoice->items[0];
        $item->price = 45000;
        $item->mrp = 45000;
        $item->tax = 2250;
        $invoice->total_value_excluding_st = 45000;
        $invoice->total_sales_tax = 2250;
        $invoice->total_amount = 47250;
        $outbound = $service->buildPayload($invoice);
        $service->shouldReceive('sendDirectToFbr')->once()->withArgs(
            fn ($url, $token, $body, $id) => str_ends_with($url, '/validateinvoicedata')
                && $token === 'synthetic-di-token' && $id === 0 && json_decode($body, true) === $outbound
        )->andReturn([
            'http_code' => 200,
            'body' => json_encode(['validationResponse' => ['statusCode' => '00', 'status' => 'Valid',
                'invoiceStatuses' => [['itemSNo' => '1', 'statusCode' => '00', 'status' => 'Valid']]]]),
        ]);

        $this->assertSame('valid', $service->validateOnly($invoice)['status']);
        $this->assertSame('CAPITAL TERRITORY', $outbound['buyerProvince']);
        $this->assertSame('Punjab', $outbound['sellerProvince']);
        Http::assertSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v2/SaleTypeToRate'
            && str_contains($r->url(), 'originationSupplier=7'));
        $this->assertSame('Islamabad Capital Territory', $invoice->destination_province);
        $this->assertSame('Islamabad Capital Territory', $service->buildPayload($invoice, localOnly: true)['buyerProvince']);
        $this->assertSame('2026-11-30', (string) $outbound['invoiceDate']);
        $line = $outbound['items'][0];
        $this->assertSame('Services', $line['saleType']);
        $this->assertSame('ICTO TABLE I', $line['sroScheduleNo']);
        $this->assertSame('1(ii)(ii)(a)', $line['sroItemSerialNo']);
        $this->assertSame('5%', $line['rate']);
        $this->assertSame('9815.6000', $line['hsCode']);
        $this->assertSame('Others', $line['uoM']);
        $this->assertSame(1.0, $line['quantity']);
        $this->assertSame(0.0, $line['fixedNotifiedValueOrRetailPrice']);
        $this->assertSame(45000.0, $line['valueSalesExcludingST']);
        $this->assertSame(2250.0, $line['salesTaxApplicable']);
        $this->assertSame(47250.0, $line['totalValues']);
    }

    public function test_third_schedule_notified_price_is_not_zeroed(): void
    {
        $invoice = $this->invoice();
        $item = $invoice->items[0];
        $item->schedule_type = '3rd_schedule';
        $item->sale_type = '3rd Schedule Goods';
        $item->hs_code = '2202.1010';
        $item->quantity = 2;
        $item->mrp = 1500;
        $item->tax_rate = 18;

        $line = (new FbrService)->buildPayload($invoice, localOnly: true)['items'][0];

        $this->assertSame(3000.0, $line['fixedNotifiedValueOrRetailPrice']);
        $this->assertSame(2000.0, $line['valueSalesExcludingST']);
        $this->assertSame(540.0, $line['salesTaxApplicable']);
    }

    public function test_missing_ambiguous_or_malformed_catalogue_cannot_post_a_guessed_province(): void
    {
        foreach ([
            [],
            '{}',
            [
                ['stateProvinceCode' => 5, 'stateProvinceDesc' => 'CAPITAL TERRITORY'],
                ['stateProvinceCode' => 5, 'stateProvinceDesc' => 'Islamabad Capital Territory'],
            ],
        ] as $rows) {
            \Illuminate\Support\Facades\Cache::flush();
            $service = $this->service($rows);
            $service->shouldNotReceive('sendDirectToFbr');
            $result = $service->validateOnly($this->invoice());
            $this->assertSame('invalid', $result['status']);
            $this->assertSame('', $result['payload']['buyerProvince']);
            $this->assertStringContainsString('FBR could not confirm the Islamabad destination', implode(' ', $result['errors']));
        }
    }

    public function test_other_provinces_sandbox_and_local_preview_do_not_request_the_province_catalogue(): void
    {
        $service = $this->service([]);
        $this->assertSame('Sindh', $service->buildPayload($this->invoice(destination: 'Sindh'))['buyerProvince']);
        $this->assertSame('Islamabad Capital Territory', $service->buildPayload($this->invoice('sandbox'))['buyerProvince']);
        $this->assertSame('Islamabad Capital Territory', $service->buildPayload($this->invoice(), localOnly: true)['buyerProvince']);
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/provinces');
    }
}
