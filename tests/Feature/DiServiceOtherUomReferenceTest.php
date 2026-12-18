<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\DiFbrReferences;
use App\Services\FbrService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class DiServiceOtherUomReferenceTest extends TestCase
{
    private function fixture(array|string $hsUnits, array|string $general, int $hsStatus = 200, bool $includeStandardService = false): array
    {
        config(['cache.default' => 'array']);
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($hsUnits, $general, $hsStatus, $includeStandardService) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            return match ($path) {
                '/pdi/v2/HS_UOM' => Http::response($hsUnits, $hsStatus, ['Content-Type' => 'application/json']),
                '/pdi/v1/uom' => Http::response($general, 200, ['Content-Type' => 'application/json']),
                '/pdi/v1/provinces' => Http::response([['stateProvinceCode' => 1, 'stateProvinceDesc' => 'Punjab']]),
                '/pdi/v1/transtypecode' => Http::response([
                    ['transaction_type_id' => 2, 'transaction_desc' => 'Services'],
                    ...($includeStandardService ? [['transaction_type_id' => 6, 'transaction_desc' => 'Services at standard rate']] : []),
                ]),
                '/pdi/v2/SaleTypeToRate' => Http::response([['rate_id' => 3, 'rate_desc' => '5%']]),
                '/pdi/v1/SroSchedule' => Http::response([['sro_id' => 4, 'sro_desc' => 'Example schedule']]),
                '/pdi/v2/SROItem' => Http::response([['sro_item_id' => 5, 'sro_item_desc' => '11']]),
                default => throw new \RuntimeException('Unexpected reference request: '.$path),
            };
        });
        $service = Mockery::mock(FbrService::class)->makePartial();
        $service->shouldReceive('resolveDiToken')->andReturn('local-fixture-token');
        $company = new Company;
        $company->id = 123;
        $company->fbr_environment = 'production';
        return [new DiFbrReferences($service), $company];
    }

    private function payload(string $unit = 'Others', string $hs = '9815.6000'): array
    {
        return ['hsCode' => $hs, 'saleType' => 'Services', 'rate' => '5%',
            'sroScheduleNo' => 'Example schedule', 'sroItemSerialNo' => '11', 'uoM' => $unit];
    }

    public function test_empty_service_hs_mapping_uses_only_official_others_candidate(): void
    {
        [$refs, $company] = $this->fixture([], [
            ['uoM_ID' => 17, 'description' => 'Others'],
            ['uoM_ID' => 13, 'description' => 'KG'],
        ]);
        $this->assertSame([], $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        $this->assertContains('The reporting unit is not confirmed for this HS code.',
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload('KG')));
        $this->assertContains('The reporting unit is not confirmed for this HS code.',
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload('Others', '2201.1000')));
        Http::assertSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_production_payload_retains_selected_service_label_and_reference_pair(): void
    {
        $company = new Company;
        $company->fbr_environment = 'production';
        $company->fbr_registration_no = '1234567';
        $company->fbr_business_name = 'Fixture seller';
        $invoice = new Invoice;
        $invoice->setRelation('company', $company);
        $invoice->invoice_date = '2026-11-30';
        $invoice->document_type = 'Sale Invoice';
        $invoice->buyer_registration_type = 'Unregistered';
        $plain = new InvoiceItem;
        $plain->schedule_type = 'services';
        $plain->sale_type = 'Services';
        $plain->default_uom = 'Others';
        $plain->tax_rate = 5;
        $plain->sro_schedule_no = 'ICTO TABLE I';
        $plain->serial_no = '1(ii)(ii)(a)';
        $standard = clone $plain;
        $standard->sale_type = 'Services at standard rate';
        $invoice->setRelation('items', collect([$plain, $standard]));

        $items = app(FbrService::class)->buildPayload($invoice, localOnly: true)['items'];
        $this->assertSame(['Services', 'Services at standard rate'], array_column($items, 'saleType'));
        $this->assertSame(['ICTO TABLE I', 'ICTO TABLE I'], array_column($items, 'sroScheduleNo'));
        $this->assertSame(['1(ii)(ii)(a)', '1(ii)(ii)(a)'], array_column($items, 'sroItemSerialNo'));
        $this->assertSame(['5%', '5%'], array_column($items, 'rate'));
    }

    public function test_production_service_labels_use_distinct_provider_ids(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 17, 'description' => 'Others']], 200, true);
        $payload = $this->payload();
        $this->assertSame([], $refs->errors($company, '2026-11-30', 'Punjab', $payload));
        $payload['saleType'] = 'Services at standard rate';
        $this->assertSame([], $refs->errors($company, '2026-11-30', 'Punjab', $payload));

        $calls = Http::recorded(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v2/SaleTypeToRate');
        $ids = $calls->map(function (array $pair) {
            parse_str(parse_url($pair[0]->url(), PHP_URL_QUERY), $query);
            return $query['transTypeId'] ?? null;
        })->all();
        $this->assertSame(['2', '6'], $ids);
    }

    public function test_missing_production_service_label_is_never_replaced(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 17, 'description' => 'Others']]);
        $payload = $this->payload();
        $payload['saleType'] = 'Services at standard rate';

        $this->assertSame(['The selected service sale type is not uniquely confirmed by FBR. No alternative sale type was selected.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $payload));
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v2/SaleTypeToRate');
    }

    public function test_entered_schedule_and_serial_are_checked_without_fallback(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 17, 'description' => 'Others']]);
        $payload = $this->payload();
        $payload['sroItemSerialNo'] = '1(ii)(ii)(a)';
        $this->assertSame(['The serial is not confirmed for this Schedule/SRO.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $payload));

        $payload['sroScheduleNo'] = 'ICTO TABLE I';
        $this->assertContains('The Schedule/SRO is not confirmed for this rate.',
            $refs->errors($company, '2026-11-30', 'Punjab', $payload));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_nonempty_hs_mapping_remains_authoritative(): void
    {
        [$refs, $company] = $this->fixture([['uoM_ID' => 13, 'description' => 'KG']],
            [['uoM_ID' => 17, 'description' => 'Others']]);
        $this->assertSame([], $refs->errors($company, '2026-11-30', 'Punjab', $this->payload('KG')));
        $this->assertContains('The reporting unit is not confirmed for this HS code.',
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
    }

    public function test_unavailable_hs_mapping_is_not_treated_as_empty(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 17, 'description' => 'Others']], 500);
        $this->assertSame(['FBR references could not be verified. Keep the draft and retry the lookup before submitting.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
    }

    public function test_empty_object_hs_mapping_does_not_trigger_general_catalogue(): void
    {
        $this->assertObjectHsMappingUnavailable('{}');
    }

    public function test_numeric_key_object_hs_mapping_does_not_supply_others(): void
    {
        $this->assertObjectHsMappingUnavailable('{"0":{"uoM_ID":17,"description":"Others"}}');
    }

    private function assertObjectHsMappingUnavailable(string $object): void
    {
        [$refs, $company] = $this->fixture($object, [['uoM_ID' => 17, 'description' => 'Others']]);
        $this->assertSame(['FBR references could not be verified. Keep the draft and retry the lookup before submitting.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
    }

    public function test_pre_fix_cached_empty_result_cannot_trigger_the_general_catalogue(): void
    {
        [$refs, $company] = $this->fixture('{}', [['uoM_ID' => 17, 'description' => 'Others']]);
        $oldKey = 'di-fbr-ref:'.hash('sha256', json_encode([
            [123, 'production', hash('sha256', 'local-fixture-token')],
            'v2/HS_UOM', ['hs_code' => '9815.6000', 'annexure_id' => 3],
        ], JSON_THROW_ON_ERROR));
        Cache::put($oldKey, [], now()->addHour());

        $this->assertSame(['FBR references could not be verified. Keep the draft and retry the lookup before submitting.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        Http::assertSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v2/HS_UOM');
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
    }

    public function test_object_general_catalogue_cannot_supply_others_candidate(): void
    {
        [$refs, $company] = $this->fixture([], '{"0":{"uoM_ID":17,"description":"Others"}}');
        $this->assertSame(['FBR references could not be verified. Keep the draft and retry the lookup before submitting.'],
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
    }

    public function test_missing_global_others_remains_blocked(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 13, 'description' => 'KG']]);
        $this->assertContains('The reporting unit is not confirmed for this HS code.',
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
    }

    public function test_ambiguous_global_others_remains_blocked(): void
    {
        [$refs, $company] = $this->fixture([], [
            ['uoM_ID' => 17, 'description' => 'Others'],
            ['uoM_ID' => 18, 'description' => 'Others'],
        ]);
        $this->assertContains('The reporting unit is not confirmed for this HS code.',
            $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
    }

    public function test_reference_cache_is_company_scoped(): void
    {
        [$refs, $company] = $this->fixture([], [['uoM_ID' => 17, 'description' => 'Others']]);
        $this->assertSame([], $refs->errors($company, '2026-11-30', 'Punjab', $this->payload()));
        $other = clone $company;
        $other->id = 456;
        $this->assertSame([], $refs->errors($other, '2026-11-30', 'Punjab', $this->payload()));
        $calls = Http::recorded(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/pdi/v1/uom');
        $this->assertCount(2, $calls);
    }
}
