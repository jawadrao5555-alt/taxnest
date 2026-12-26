<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HealthCharge;
use App\Models\HealthDepartment;
use App\Models\HealthDoctor;
use App\Models\HealthLabOrder;
use App\Models\HealthLabTest;
use App\Models\HealthPatient;
use App\Models\HealthVisit;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Services\HealthLabReferenceRange;
use App\Services\HealthModuleService;
use App\Services\HealthScopeService;
use App\Support\NestErps;
use App\Support\PosLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class HealthLabWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        HealthScopeService::forget();
    }

    public function test_shared_lab_intake_recollection_and_verified_report_preserve_order_and_revision_history(): void
    {
        $company = $this->makeWorkspace('lab', 'LAB-WORKFLOW');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $technician = $this->staff($company, 'health_lab_tech');
        $verifier = $this->staff($company, 'health_lab_supervisor');
        $patient = $this->patient($company, 'DEMO-001');
        $this->actingAs($owner, 'health');

        $this->get(route('health.lab'))->assertOk()->assertSee('New laboratory order');
        $this->post(route('health.lab.catalogue.store'), [
            'code' => 'demo-panel', 'name' => 'Synthetic panel', 'price' => '1250.25', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));

        $test = HealthLabTest::query()->sole();
        $this->assertSame('DEMO-PANEL', $test->code);
        $this->assertSame(125025, $test->price_paisa);
        $this->get(route('health.lab.orders.create', ['q' => $patient->mrn]))
            ->assertOk()->assertSee($patient->name)->assertSee('Synthetic panel');

        $data = ['patient_id' => $patient->id, 'test_ids' => [$test->id], 'request_key' => (string) Str::uuid()];
        $this->post(route('health.lab.orders.store'), $data)->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $orderUrl = route('health.lab.orders.show', $order);
        $this->post(route('health.lab.orders.store'), $data)->assertRedirect($orderUrl);
        $this->assertDatabaseCount('health_lab_orders', 1);
        $this->assertDatabaseCount('health_lab_specimens', 1);
        $collectionQueue = route('health.lab', ['stage' => 'collection']);
        $resultQueue = route('health.lab', ['stage' => 'result']);
        $verificationQueue = route('health.lab', ['stage' => 'verification']);
        $this->get($collectionQueue)->assertOk()->assertSee('Awaiting collection')->assertSee($order->order_no);
        $this->get($resultQueue)->assertOk()->assertDontSee($order->order_no);
        $this->getJson(route('health.lab', ['stage' => 'unknown']))->assertUnprocessable()->assertJsonValidationErrors('stage');

        $otherPatient = $this->patient($company, 'DEMO-002');
        $this->postJson(route('health.lab.orders.store'), array_replace($data, ['patient_id' => $otherPatient->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('request_key');

        $this->patch(route('health.lab.catalogue.update', $test), [
            'code' => 'DEMO-PANEL', 'name' => 'Updated synthetic panel', 'price' => '1500.00', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $item = $order->items()->sole();
        $this->assertSame('Synthetic panel', $item->test_name);
        $this->assertSame(125025, $item->price_paisa);

        $billingUrl = route('health.lab.orders.billing', $order);
        $this->post($billingUrl)->assertRedirect($orderUrl);
        $this->post($billingUrl)->assertRedirect($orderUrl);
        $charge = HealthCharge::query()->sole();
        $this->assertSame(HealthCharge::SOURCE_LAB_ORDER, $charge->source_type);
        $this->assertSame($order->id, $charge->source_id);
        $this->assertSame('1250.25', $charge->unit_price);
        $this->assertSame($patient->id, $charge->health_patient_id);

        $initial = $item->specimens()->sole();
        $args = [$order, $item];
        $report = route('health.lab.orders.report', $order);
        $this->getJson($report)->assertNotFound();

        $this->actingAs($technician, 'health');
        $this->postJson($billingUrl)->assertForbidden();
        $this->get($orderUrl)->assertOk()->assertSee($initial->barcode);
        $label = $this->get(route('health.lab.orders.label', [...$args, $initial]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $label->getContent());
        $this->postJson(route('health.lab.orders.result', $args), [
            'specimen_id' => $initial->id, 'expected_revision' => 0, 'expected_version' => 0, 'value' => 'Draft',
        ])->assertUnprocessable()->assertJsonValidationErrors('specimen');

        $this->post(route('health.lab.orders.collect', $args), ['specimen_id' => $initial->id])->assertRedirect($orderUrl);
        $this->post(route('health.lab.orders.collect', $args), ['specimen_id' => $initial->id])->assertRedirect($orderUrl);
        $this->get($collectionQueue)->assertOk()->assertDontSee($order->order_no);
        $this->get($resultQueue)->assertOk()->assertSee($order->order_no);
        $this->post(route('health.lab.orders.reject', $args), [
            'specimen_id' => $initial->id, 'reason' => 'Fixture rejection',
        ])->assertRedirect($orderUrl);
        $replacement = $item->specimens()->firstOrFail();
        $this->assertSame(2, $replacement->sequence);
        $this->assertSame('rejected', $initial->fresh()->status);
        $this->get(route('health.lab', ['q' => $initial->barcode]))->assertOk()->assertDontSee($order->order_no);
        $this->get(route('health.lab', ['q' => $replacement->barcode]))->assertOk()->assertSee($order->order_no);
        $this->get(route('health.lab', ['stage' => 'collection', 'q' => $replacement->barcode]))
            ->assertOk()->assertSee($order->order_no);
        $this->get($resultQueue)->assertOk()->assertDontSee($order->order_no);
        $this->getJson(route('health.lab.orders.label', [...$args, $initial]))->assertNotFound();
        $this->postJson(route('health.lab.orders.collect', $args), ['specimen_id' => $initial->id])
            ->assertUnprocessable()->assertJsonValidationErrors('specimen');

        $this->post(route('health.lab.orders.collect', $args), ['specimen_id' => $replacement->id])->assertRedirect($orderUrl);
        $transport = route('health.lab.orders.transport', $args);
        $dispatch = ['specimen_id' => $replacement->id, 'operation' => 'dispatch', 'destination' => 'Fixture centre'];
        $receive = ['specimen_id' => $replacement->id, 'operation' => 'receive'];
        $queue = route('health.lab', ['stage' => 'transport', 'q' => $replacement->barcode]);
        $this->postJson($transport, $receive)->assertUnprocessable();
        $this->postJson($transport, ['specimen_id' => $initial->id] + $dispatch)->assertUnprocessable();
        $this->post($transport, $dispatch)->assertRedirect($orderUrl);
        $this->post($transport, $dispatch)->assertRedirect($orderUrl);
        $this->postJson($transport, ['destination' => 'Changed'] + $dispatch)->assertUnprocessable();
        $this->get($queue)->assertOk()->assertSee($order->order_no);
        $this->get($resultQueue)->assertOk()->assertDontSee($order->order_no);
        $this->get($orderUrl)->assertOk()->assertSee('Fixture centre');
        $this->postJson(route('health.lab.orders.reject', $args), $receive + ['reason' => 'In transit'])
            ->assertUnprocessable();
        $result = ['specimen_id' => $replacement->id, 'expected_revision' => 0, 'expected_version' => 0, 'value' => 'First synthetic value'];
        $this->postJson(route('health.lab.orders.result', $args), $result)->assertUnprocessable();
        $this->post($transport, $receive)->assertRedirect($orderUrl);
        $this->post($transport, $receive)->assertRedirect($orderUrl);
        $this->postJson($transport, $dispatch)->assertUnprocessable();
        $this->assertEquals($technician->id, $replacement->fresh()->transport_received_by);
        $this->get($queue)->assertOk()->assertDontSee($order->order_no);
        $this->get($resultQueue)->assertOk()->assertSee($order->order_no);
        $this->post(route('health.lab.orders.result', $args), $result)->assertRedirect($orderUrl);
        $draft = $item->results()->sole();
        $this->get($resultQueue)->assertOk()->assertDontSee($order->order_no);
        $this->get($verificationQueue)->assertOk()->assertSee($order->order_no)->assertDontSee('First synthetic value');
        $this->get($orderUrl)->assertOk()->assertSee('First synthetic value')->assertDontSee('Verify result');
        $this->postJson(route('health.lab.orders.verify', $args), ['result_id' => $draft->id, 'result_version' => 1])->assertForbidden();

        $this->post(route('health.lab.orders.result', $args), array_replace($result, [
            'expected_revision' => 1, 'expected_version' => 1, 'value' => 'Edited synthetic value', 'reference' => '0',
        ]))->assertRedirect($orderUrl);
        $this->postJson(route('health.lab.orders.result', $args), array_replace($result, [
            'expected_revision' => 1, 'expected_version' => 1, 'value' => 'Superseded edit',
        ]))->assertUnprocessable()->assertJsonValidationErrors('expected_revision');

        $this->actingAs($verifier, 'health');
        $this->get($orderUrl)->assertOk()->assertSee('Edited synthetic value')->assertSee('Verify result')
            ->assertSee(__('lab_workflow.reference').' 0');
        $this->postJson(route('health.lab.orders.verify', $args), ['result_id' => $draft->id, 'result_version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('result');
        $this->post(route('health.lab.orders.verify', $args), ['result_id' => $draft->id, 'result_version' => 2])->assertRedirect($orderUrl);
        $this->get($verificationQueue)->assertOk()->assertDontSee($order->order_no);
        $original = $draft->fresh();
        $this->assertEquals($verifier->id, $original->verified_by);
        $this->getJson($report.'?layout=custom-html')->assertUnprocessable();
        $this->get($report.'?layout=compact&accent=teal')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf = $this->get($report)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));

        $originalStorage = app()->storagePath();
        $brokenMpdfStorage = $originalStorage.'/framework/testing/lab-pdf-'.Str::uuid();
        File::ensureDirectoryExists($brokenMpdfStorage.'/app');
        File::put($brokenMpdfStorage.'/app/mpdf', 'A file prevents mPDF from opening its cache directory.');
        try {
            app()->useStoragePath($brokenMpdfStorage);
            $verifier->update(['language' => PosLocale::ROMAN_URDU]);
            $fallbackReport = $this->get($report)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $fallbackReport->getContent());
            $this->assertStringContainsString('no-store', (string) $fallbackReport->headers->get('Cache-Control'));
            $this->assertStringStartsWith('inline', (string) $fallbackReport->headers->get('Content-Disposition'));

            $verifier->update(['language' => PosLocale::URDU_SCRIPT]);
            $fallbackPrint = $this->get($report.'?layout=large&accent=teal')->assertOk()
                ->assertSee('font-size: 13pt', false)->assertSee('#115e59', false)
                ->assertSee('dir="rtl"', false)->assertSee('Edited synthetic value')
                ->assertSee(__('lab_workflow.report', [], PosLocale::URDU_SCRIPT))
                ->assertSee(__('lab_workflow.reference', [], PosLocale::URDU_SCRIPT).' 0')
                ->assertSee('window.print()', false);
            $this->assertStringContainsString('no-store', (string) $fallbackPrint->headers->get('Cache-Control'));

            $this->actingAs($technician, 'health');
            $labelUrl = route('health.lab.orders.label', [...$args, $replacement]);
            $fallbackLabel = $this->get($labelUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $fallbackLabel->getContent());
            $this->assertStringContainsString('no-store', (string) $fallbackLabel->headers->get('Cache-Control'));
            $this->assertStringStartsWith('inline', (string) $fallbackLabel->headers->get('Content-Disposition'));
        } finally {
            app()->useStoragePath($originalStorage);
            $verifier->update(['language' => PosLocale::ENGLISH]);
            File::deleteDirectory($brokenMpdfStorage);
        }

        $this->actingAs($owner, 'health');
        $amend = array_replace($result, [
            'expected_revision' => 1, 'expected_version' => 2, 'value' => 'Amended synthetic value',
        ]);
        $this->postJson(route('health.lab.orders.result', $args), $amend)
            ->assertUnprocessable()->assertJsonValidationErrors('amendment_reason');
        $this->post(route('health.lab.orders.result', $args), $amend + ['amendment_reason' => 'Fixture amendment'])->assertRedirect($orderUrl);
        $amended = $item->results()->firstOrFail();
        $this->get($report)->assertOk();
        $this->get($verificationQueue)->assertOk()->assertSee($order->order_no)->assertSee('1 of 1 verified')
            ->assertDontSee('Amended synthetic value');
        $this->postJson(route('health.lab.orders.verify', $args), ['result_id' => $amended->id, 'result_version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('result');

        $this->actingAs($verifier, 'health');
        $this->post(route('health.lab.orders.verify', $args), ['result_id' => $amended->id, 'result_version' => 1])->assertRedirect($orderUrl);
        $this->get($verificationQueue)->assertOk()->assertDontSee($order->order_no);
        $this->assertSame('Edited synthetic value', $draft->fresh()->value);
        $this->assertSame('Amended synthetic value', $amended->fresh()->value);
        $this->assertEquals($verifier->id, $amended->fresh()->verified_by);
        $this->assertDatabaseCount('health_lab_results', 2);
    }

    public function test_hospital_lab_respects_branch_company_confidentiality_and_the_same_entitlement(): void
    {
        $company = $this->makeWorkspace('hospital', 'LAB-HOSPITAL');
        $other = $this->makeWorkspace('lab', 'LAB-FOREIGN');
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true, 'is_head_office' => true]);
        $secondary = Branch::create(['company_id' => $company->id, 'name' => 'Second', 'is_active' => true]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $outside = $this->staff($other, HealthAccessService::ROLE_OWNER);
        $secondTech = $this->staff($company, 'health_lab_tech');
        $frontDesk = $this->staff($company, 'health_receptionist');
        DB::table('branch_user')->insert(['branch_id' => $secondary->id, 'user_id' => $secondTech->id]);

        $patient = $this->patient($company, 'HOSPITAL-01', $branch);
        $confidential = $this->patient($company, 'HOSPITAL-02', $branch, true);
        $test = HealthLabTest::create(['company_id' => $company->id, 'code' => 'DEMO', 'name' => 'Synthetic test', 'price_paisa' => 10000, 'is_active' => true]);
        $foreignTest = HealthLabTest::create(['company_id' => $other->id, 'code' => 'DEMO', 'name' => 'Other synthetic test', 'price_paisa' => 10000, 'is_active' => true]);

        $this->actingAs($owner, 'health');
        $data = ['patient_id' => $patient->id, 'branch_id' => $branch->id, 'request_key' => (string) Str::uuid()];
        $this->postJson(route('health.lab.orders.store'), $data + ['test_ids' => [$foreignTest->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('test_ids');
        $this->post(route('health.lab.orders.store'), $data + ['test_ids' => [$test->id]])->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $this->post(route('health.lab.orders.store'), array_replace($data, [
            'patient_id' => $confidential->id, 'request_key' => (string) Str::uuid(), 'test_ids' => [$test->id],
        ]))->assertRedirect();
        $private = HealthLabOrder::query()->where('health_patient_id', $confidential->id)->sole();
        $this->get(route('health.lab'))->assertOk()->assertSee($order->order_no)->assertSee($private->order_no);
        $queue = route('health.lab', ['stage' => 'collection']);
        $this->get($queue)->assertOk()->assertSee($order->order_no)->assertSee($private->order_no);

        $sampleItem = $order->items()->sole();
        $transport = route('health.lab.orders.transport', [$order, $sampleItem]);
        $dispatch = ['operation' => 'dispatch', 'destination' => 'Fixture centre',
            'specimen_id' => $sampleItem->specimens()->sole()->id];
        $this->actingAs($outside, 'health');
        $this->postJson($transport, $dispatch)->assertNotFound();
        $this->get($queue)->assertOk()->assertDontSee($order->order_no)->assertDontSee($private->order_no);
        $this->getJson(route('health.lab.orders.show', $order))->assertNotFound();
        $this->getJson(route('health.lab.catalogue.edit', $test))->assertNotFound();

        $this->actingAs($secondTech, 'health');
        $this->postJson($transport, $dispatch)->assertNotFound();
        $this->get($queue)->assertOk()->assertDontSee($order->order_no);
        $this->get(route('health.lab'))->assertOk()->assertDontSee($order->order_no);
        $this->getJson(route('health.lab.orders.show', $order))->assertNotFound();
        $this->postJson(route('health.lab.orders.collect', [$order, $order->items()->firstOrFail()]), [
            'specimen_id' => $order->items()->firstOrFail()->specimens()->firstOrFail()->id,
        ])->assertNotFound();

        $this->actingAs($frontDesk, 'health');
        $this->get($queue)->assertOk()->assertSee($order->order_no)->assertDontSee($private->order_no);
        $this->get(route('health.lab'))->assertOk()->assertSee($order->order_no)->assertDontSee($private->order_no);
        $this->getJson(route('health.lab.orders.show', $private))->assertNotFound();
        $this->get(route('health.lab.orders.report', $order))->assertForbidden();
        $this->postJson(route('health.lab.orders.billing', $order))->assertForbidden();

        $this->actingAs($owner, 'health');
        $company->update(['health_modules' => json_encode(['accounts'])]);
        HealthModuleService::forget();
        $this->get($queue)->assertForbidden();
        $this->get(route('health.lab.orders.show', $order))->assertForbidden();
    }

    public function test_scanned_barcode_must_belong_to_the_item_at_the_worklist_stage(): void
    {
        $company = $this->makeWorkspace('lab', 'LAB-WORKLIST-BARCODE');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'SCOPED-SCAN');
        $testIds = [];
        foreach (['SCAN-A', 'SCAN-B'] as $code) {
            $testIds[] = HealthLabTest::create([
                'company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic '.$code,
                'price_paisa' => 1000, 'is_active' => true,
            ])->id;
        }
        $this->actingAs($owner, 'health');
        $this->post(route('health.lab.orders.store'), [
            'patient_id' => $patient->id, 'test_ids' => $testIds, 'request_key' => (string) Str::uuid(),
        ])->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        [$first, $second] = $order->items()->oldest('id')->get()->all();
        $collected = $first->specimens()->sole();
        $pending = $second->specimens()->sole();
        $this->post(route('health.lab.orders.collect', [$order, $first]), ['specimen_id' => $collected->id])
            ->assertRedirect(route('health.lab.orders.show', $order));

        $worklist = fn (string $stage, string $query) => $this->get(route('health.lab', [
            'stage' => $stage, 'q' => $query,
        ]))->assertOk();
        $worklist('collection', $collected->barcode)->assertDontSee($order->order_no);
        $worklist('collection', $pending->barcode)->assertSee($order->order_no);
        $worklist('result', $pending->barcode)->assertDontSee($order->order_no);
        $worklist('result', $collected->barcode)->assertSee($order->order_no);
        $worklist('collection', $order->order_no)->assertSee($order->order_no);
        $worklist('collection', $patient->mrn)->assertSee($order->order_no);
    }

    public function test_lab_worklist_pagination_keeps_search_stage_and_branch_scope(): void
    {
        $company = $this->makeWorkspace('hospital', 'LAB-WORKLIST-PAGES');
        $main = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);
        $other = Branch::create(['company_id' => $company->id, 'name' => 'Other', 'is_active' => true]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $technician = $this->staff($company, 'health_lab_tech');
        DB::table('branch_user')->insert(['branch_id' => $main->id, 'user_id' => $technician->id]);

        $patient = $this->patient($company, 'PAGE-QA', $main);
        $unmatched = $this->patient($company, 'PAGE-OTHER', $main);
        $outsideBranch = $this->patient($company, 'PAGE-BRANCH', $other);
        $created = now()->toDateTimeString();
        for ($i = 0; $i < 21; $i++) {
            $this->operationsOrder($owner, $patient, $created);
        }
        $eligibleIds = HealthLabOrder::query()->where('health_patient_id', $patient->id)->latest('id')->pluck('id')->all();
        $this->operationsOrder($owner, $patient, $created, verified: true);
        $this->operationsOrder($owner, $unmatched, $created);
        $this->operationsOrder($owner, $outsideBranch, $created);

        $this->actingAs($technician, 'health');
        $filters = ['stage' => 'collection', 'q' => 'page-qa'];
        $page = $this->get(route('health.lab', $filters))->assertOk()->viewData('orders');
        $this->assertSame(21, $page->total());
        $this->assertSame(array_slice($eligibleIds, 0, 20), $page->getCollection()->modelKeys());

        $next = $page->nextPageUrl();
        $this->assertNotNull($next);
        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);
        $this->assertEquals($filters + ['page' => '2'], $query);
        $lastPage = $this->get($next)->assertOk()->viewData('orders');
        $this->assertSame(array_slice($eligibleIds, 20), $lastPage->getCollection()->modelKeys());

        $unfiltered = $this->get(route('health.lab', ['stage' => 'collection']))->assertOk()->viewData('orders');
        $this->assertSame(22, $unfiltered->total(), 'The technician must not see another branch in the queue count');
    }

    public function test_opd_visit_links_a_lab_order_with_the_scoped_encounter_context(): void
    {
        $company = $this->makeWorkspace('hospital', 'LAB-OPD', ['lab', 'accounts', 'opd']);
        $foreign = $this->makeWorkspace('hospital', 'LAB-OPD-FOREIGN', ['lab', 'opd']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);
        $second = Branch::create(['company_id' => $company->id, 'name' => 'Second', 'is_active' => true]);
        $dept = HealthDepartment::create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'Outpatient', 'type' => 'opd', 'is_active' => true,
        ]);
        $doctor = $this->staff($company, 'health_doctor');
        $doctor->forceFill(['health_department_id' => $dept->id])->save();
        $practitioner = HealthDoctor::create(['company_id' => $company->id, 'user_id' => $doctor->id, 'name' => $doctor->name]);
        $nurse = $this->staff($company, 'health_nurse');
        $nurse->forceFill(['health_department_id' => $dept->id])->save();
        $otherDoctor = $this->staff($company, 'health_doctor');
        $otherDoctor->forceFill(['health_department_id' => $dept->id])->save();
        DB::table('branch_user')->insert([
            ['branch_id' => $branch->id, 'user_id' => $doctor->id],
            ['branch_id' => $branch->id, 'user_id' => $nurse->id],
            ['branch_id' => $second->id, 'user_id' => $otherDoctor->id],
        ]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $foreignOwner = $this->staff($foreign, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'LAB-OPD-001', $branch);
        $otherPatient = $this->patient($company, 'LAB-OPD-002', $branch);
        $test = HealthLabTest::create([
            'company_id' => $company->id, 'code' => 'OPD-DEMO', 'name' => 'Synthetic OPD test',
            'price_paisa' => 12000, 'is_active' => true,
        ]);
        $visit = HealthVisit::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'health_department_id' => $dept->id,
            'health_patient_id' => $patient->id, 'health_doctor_id' => $practitioner->id,
            'visit_no' => 'OPD-VISIT-LAB', 'visit_date' => today(), 'visit_type' => 'new',
            'status' => HealthVisit::STATUS_IN_CONSULTATION,
        ]);

        $visitUrl = route('health.clinical.visit', $visit);
        $createUrl = route('health.lab.orders.create', ['visit_id' => $visit->id]);
        $storeUrl = route('health.lab.orders.store');
        $intake = ['visit_id' => $visit->id, 'patient_id' => $patient->id,
            'test_ids' => [$test->id], 'request_key' => (string) Str::uuid()];

        $this->actingAs($doctor, 'health');
        $this->get($visitUrl)->assertOk()->assertSee($createUrl);
        $this->get($createUrl)->assertOk()->assertSee($patient->mrn)->assertDontSee($otherPatient->mrn);
        $this->postJson($storeUrl, array_replace($intake, ['patient_id' => $otherPatient->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->postJson($storeUrl, $intake + ['branch_id' => $second->id])
            ->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->post($storeUrl, $intake)->assertRedirect();

        $order = HealthLabOrder::query()->sole();
        $this->assertEquals($visit->id, $order->health_visit_id);
        $this->assertEquals($patient->id, $order->health_patient_id);
        $this->assertEquals($branch->id, $order->branch_id);
        $this->assertEquals($dept->id, $order->health_department_id);
        $this->get($visitUrl)->assertOk()->assertSee($order->order_no);
        $this->get(route('health.lab.orders.show', $order))->assertOk()->assertSee($visitUrl);

        $this->actingAs($otherDoctor, 'health');
        $this->getJson($createUrl)->assertNotFound();
        $this->postJson($storeUrl, $intake)->assertNotFound();

        $this->actingAs($foreignOwner, 'health');
        $this->getJson($createUrl)->assertNotFound();
        $this->postJson($storeUrl, $intake)->assertNotFound();

        $this->actingAs($nurse, 'health');
        $this->get($visitUrl)->assertOk()->assertSee($order->order_no)->assertDontSee($createUrl);
        $this->getJson($createUrl)->assertForbidden();

        $this->actingAs($owner, 'health');
        $this->post(route('health.lab.orders.billing', $order))->assertRedirect(route('health.lab.orders.show', $order));
        $this->assertSame($visit->id, HealthCharge::query()->sole()->health_visit_id);
        $visit->update(['status' => HealthVisit::STATUS_CANCELLED]);
        $this->get($visitUrl)->assertOk()->assertSee($order->order_no)->assertDontSee($createUrl);
        $this->getJson($createUrl)->assertNotFound();
    }

    public function test_lab_operations_uses_one_scoped_nonclinical_summary_for_the_page_and_csv(): void
    {
        $company = $this->makeWorkspace('hospital', 'LAB-OPERATIONS');
        $foreign = $this->makeWorkspace('lab', 'LAB-OPERATIONS-OTHER');
        $branch = Branch::create(['company_id' => $company->id, 'name' => '=Synthetic main', 'is_active' => true]);
        $second = Branch::create(['company_id' => $company->id, 'name' => 'Secondary private branch', 'is_active' => true]);
        $foreignBranch = Branch::create(['company_id' => $foreign->id, 'name' => 'Foreign branch', 'is_active' => true]);
        $department = HealthDepartment::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Synthetic section', 'type' => 'lab', 'is_active' => true,
        ]);
        $anotherDepartment = HealthDepartment::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Another section', 'type' => 'lab', 'is_active' => true,
        ]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $supervisor = $this->staff($company, 'health_lab_supervisor');
        $technician = $this->staff($company, 'health_lab_tech');
        $foreignOwner = $this->staff($foreign, HealthAccessService::ROLE_OWNER);
        $supervisor->forceFill(['health_department_id' => $department->id])->save();
        DB::table('branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $supervisor->id]);
        $patient = $this->patient($company, 'ADMIN-DEMO-001', $branch);
        $confidential = $this->patient($company, 'ADMIN-DEMO-002', $branch, true);
        $otherPatient = $this->patient($company, 'ADMIN-DEMO-003', $second);
        $foreignPatient = $this->patient($foreign, 'ADMIN-DEMO-004', $foreignBranch);
        $this->operationsOrder($owner, $patient, '2026-08-01 00:00:00', $department->id, true);
        $this->operationsOrder($owner, $patient, '2026-08-02 23:59:59', $department->id);
        $this->operationsOrder($owner, $patient, '2026-08-03 00:00:00', $department->id);
        $this->operationsOrder($owner, $patient, '2026-08-02 00:00:00', $anotherDepartment->id);
        $this->operationsOrder($owner, $confidential, '2026-08-02 00:00:00', $department->id);
        $this->operationsOrder($owner, $otherPatient, '2026-08-01 00:00:00');
        $this->operationsOrder($foreignOwner, $foreignPatient, '2026-08-01 00:00:00');

        $filters = ['from' => '2026-08-01', 'through' => '2026-08-02'];
        $url = route('health.lab.operations', $filters);
        $exportUrl = route('health.lab.operations.export', $filters);
        $this->actingAs($supervisor, 'health');
        $this->get(route('health.lab'))->assertOk()->assertSee('Laboratory operations');
        $page = $this->get($url)->assertOk()->assertSee('=Synthetic main')->assertDontSee('Secondary private branch')
            ->assertDontSee($patient->mrn)->assertDontSee($confidential->mrn);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $row = $page->viewData('rows')->sole();
        $this->assertSame([2, 1, 1, 2, 1, 1], array_map('intval', [
            $row->orders, $row->ready_orders, $row->open_orders,
            $row->ordered_tests, $row->verified_tests, $row->rejected_specimens,
        ]));
        $response = $this->get($exportUrl)->assertOk()->assertDownload('laboratory-operations-2026-08-01-2026-08-02.csv');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("2026-08-01,2026-08-02,{$branch->id},\"'=Synthetic main\",2,1,1,2,1,1", $csv);
        foreach ([$patient->mrn, $confidential->mrn, 'Synthetic result text', 'Secondary private branch', 'Foreign branch'] as $private) {
            $this->assertStringNotContainsString($private, $csv);
        }
        $this->assertDatabaseHas('health_audit_events', ['company_id' => $company->id, 'event' => 'lab.operations_exported']);
        $this->getJson(route('health.lab.operations', $filters + ['branch_id' => $second->id]))->assertForbidden();
        $this->getJson(route('health.lab.operations.export', $filters + ['branch_id' => $foreignBranch->id]))->assertForbidden();
        $this->getJson(route('health.lab.operations', ['from' => '2026-08-01']))->assertUnprocessable()->assertJsonValidationErrors('through');
        $this->getJson(route('health.lab.operations', ['from' => '2026-01-01', 'through' => '2026-08-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('through');

        $this->actingAs($technician, 'health');
        $this->get(route('health.lab'))->assertOk()->assertDontSee('Laboratory operations');
        $this->getJson($url)->assertForbidden();
        $this->getJson($exportUrl)->assertForbidden();

        $this->actingAs($owner, 'health');
        $selectedBranch = $this->get(route('health.lab.operations', $filters + ['branch_id' => $second->id]))->assertOk();
        $this->assertEquals($second->id, $selectedBranch->viewData('rows')->sole()->branch_id);
        $this->assertSame(1, (int) $selectedBranch->viewData('rows')->sole()->orders);

        $this->actingAs($foreignOwner, 'health');
        $standalone = $this->get($url)->assertOk()->assertSee('Foreign branch')->assertDontSee('=Synthetic main');
        $this->assertSame(1, (int) $standalone->viewData('rows')->sole()->orders);
        $foreign->update(['health_modules' => json_encode(['accounts'])]);
        HealthModuleService::forget();
        $this->getJson($exportUrl)->assertForbidden();
    }

    public function test_lab_costs_freeze_at_order_placement_and_stay_visible_only_to_authorized_finance_roles(): void
    {
        $company = $this->makeWorkspace('lab', 'LAB-COSTING');
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Costing branch', 'is_active' => true]);
        $second = Branch::create(['company_id' => $company->id, 'name' => 'Other costing branch', 'is_active' => true]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $admin = $this->staff($company, 'health_admin');
        $accountant = $this->staff($company, 'health_accountant');
        $supervisor = $this->staff($company, 'health_lab_supervisor');
        DB::table('branch_user')->insert(['branch_id' => $branch->id, 'user_id' => $accountant->id]);
        $patient = $this->patient($company, 'COST-QA-01', $branch);
        $otherPatient = $this->patient($company, 'COST-QA-02', $second);
        $fixture = ['code' => 'COST-QA', 'name' => 'Fictional costed test', 'price' => '900.00', 'is_active' => true];
        $this->operationsOrder($owner, $patient, now()->toDateTimeString());
        $this->operationsOrder($owner, $otherPatient, now()->toDateTimeString());

        $this->actingAs($owner, 'health');
        $this->get(route('health.lab.catalogue'))->assertOk()->assertSee('Estimated cost per test (PKR)');
        $this->postJson(route('health.lab.catalogue.store'), $fixture + ['unit_cost' => '10.501'])
            ->assertUnprocessable()->assertJsonValidationErrors('unit_cost');
        $this->post(route('health.lab.catalogue.store'), $fixture + ['unit_cost' => '125.51'])
            ->assertRedirect(route('health.lab.catalogue'));
        $test = HealthLabTest::query()->sole();
        $request = ['patient_id' => $patient->id, 'branch_id' => $branch->id, 'test_ids' => [$test->id]];
        $place = function (int $expectedCost) use ($request) {
            $this->post(route('health.lab.orders.store'), $request + ['request_key' => (string) Str::uuid()])->assertRedirect();
            $item = HealthLabOrder::query()->latest('id')->firstOrFail()->items()->sole();
            $this->assertSame($expectedCost, $item->unit_cost_paisa);
            $this->assertSame(90000, $item->price_paisa);
            $this->assertArrayNotHasKey('unit_cost_paisa', $item->toArray());

            return $item;
        };
        $first = $place(12551);
        $this->patch(route('health.lab.catalogue.update', $test), $fixture + ['unit_cost' => '25.09'])
            ->assertRedirect(route('health.lab.catalogue'));
        $place(2509);
        $this->assertSame(12551, $first->fresh()->unit_cost_paisa);
        $this->assertDatabaseHas('health_audit_events', ['company_id' => $company->id, 'event' => 'lab.catalogue_cost_changed']);

        $this->actingAs($admin, 'health');
        $this->get(route('health.lab.catalogue.edit', $test))->assertOk()->assertDontSee('Estimated cost per test');
        $this->patchJson(route('health.lab.catalogue.update', $test), $fixture + ['unit_cost' => null])->assertForbidden();
        $this->patch(route('health.lab.catalogue.update', $test), $fixture)->assertRedirect(route('health.lab.catalogue'));
        $this->assertSame(2509, $test->fresh()->unit_cost_paisa);
        $this->getJson(route('health.lab.costs'))->assertForbidden();

        $this->actingAs($supervisor, 'health');
        $this->getJson(route('health.lab.costs'))->assertForbidden();
        $this->get(route('health.lab.operations'))->assertOk()->assertDontSee('Recorded cost estimates')->assertDontSee('150.60');
        $this->assertStringNotContainsString('150.60', $this->get(route('health.lab.operations.export'))->streamedContent());

        $this->actingAs($accountant, 'health');
        $summary = $this->get(route('health.lab.costs'))->assertOk()
            ->assertSee('PKR 150.60')->assertDontSee($patient->mrn)->assertDontSee('Other costing branch');
        $row = $summary->viewData('rows')->sole();
        $this->assertSame([15060, 2, 1], array_map('intval', [$row->known_cost_paisa, $row->costed_tests, $row->uncosted_tests]));
        $this->getJson(route('health.lab.costs', ['branch_id' => $second->id]))->assertForbidden();
        $this->getJson(route('health.lab'))->assertForbidden();

        $this->actingAs($owner, 'health');
        $unknown = $this->get(route('health.lab.costs', ['branch_id' => $second->id]))->assertOk()->assertSee('Unrecorded');
        $this->assertNull($unknown->viewData('rows')->sole()->known_cost_paisa);
    }

    private function operationsOrder(User $owner, HealthPatient $patient, string $created, ?int $department = null, bool $verified = false): void
    {
        $order = HealthLabOrder::create([
            'company_id' => $owner->company_id, 'branch_id' => $patient->branch_id, 'health_department_id' => $department,
            'health_patient_id' => $patient->id, 'order_no' => Str::random(12), 'request_key' => (string) Str::uuid(),
            'request_fingerprint' => str_repeat('a', 64), 'ordered_by' => $owner->id,
        ]);
        $order->forceFill(['created_at' => $created])->save();
        $item = $order->items()->create([
            'company_id' => $owner->company_id, 'health_lab_test_id' => 1,
            'test_code' => 'DEMO', 'test_name' => 'Synthetic report fixture', 'price_paisa' => 1000,
        ]);
        $item->specimens()->create([
            'company_id' => $owner->company_id, 'sequence' => 1, 'barcode' => Str::random(20),
            'status' => $verified ? 'rejected' : 'pending',
        ]);
        if (!$verified) {
            return;
        }
        $specimen = $item->specimens()->create([
            'company_id' => $owner->company_id, 'sequence' => 2, 'barcode' => Str::random(20), 'status' => 'collected',
        ]);
        foreach ([1, 2] as $revision) {
            $item->results()->create([
                'company_id' => $owner->company_id, 'health_lab_specimen_id' => $specimen->id, 'revision' => $revision,
                'value' => 'Synthetic result text', 'entered_by' => $owner->id, 'verified_at' => $revision === 1 ? now() : null,
            ]);
        }
    }

    public function test_test_panel_intake_deduplicates_and_freezes_group_and_rates_across_retries(): void
    {
        $company = $this->makeWorkspace('lab', 'PANEL-LAB');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'SYN-PANEL');
        $first = HealthLabTest::create(['company_id' => $company->id, 'code' => 'DEMO-A', 'name' => 'Fictional test A', 'price_paisa' => 10250, 'is_active' => true]);
        $second = HealthLabTest::create(['company_id' => $company->id, 'code' => 'DEMO-B', 'name' => 'Fictional test B', 'price_paisa' => 21975, 'is_active' => true]);
        $this->actingAs($owner, 'health');
        $panelData = ['code' => 'demo-group', 'name' => 'Synthetic group', 'is_active' => true, 'test_ids' => [$first->id, $second->id]];
        $this->get(route('health.lab.catalogue'))->assertOk()->assertSee(route('health.lab.panels'));
        $this->get(route('health.lab.panels'))->assertOk()->assertSee('Create test panel');
        $this->post(route('health.lab.panels.store'), $panelData)->assertRedirect(route('health.lab.panels'));
        $panel = \App\Models\HealthLabTestPanel::query()->sole();
        $this->assertSame('DEMO-GROUP', $panel->code);
        $this->get(route('health.lab.orders.create'))->assertOk()->assertSee('Synthetic group')->assertSee('322.25');

        $request = [
            'patient_id' => $patient->id, 'panel_id' => $panel->id,
            'test_ids' => [$first->id], 'request_key' => (string) Str::uuid(),
        ];
        $this->post(route('health.lab.orders.store'), $request)->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $show = route('health.lab.orders.show', $order);
        $this->get($show)->assertOk()->assertSee('Synthetic group')->assertSee('322.25');
        $this->assertSame(32225, (int) $order->items()->sum('price_paisa'));
        $this->assertDatabaseCount('health_lab_order_items', 2);
        $this->assertDatabaseCount('health_lab_specimens', 2);

        $this->patch(route('health.lab.panels.update', $panel), array_replace($panelData, [
            'code' => 'replacement', 'name' => 'Replacement name', 'test_ids' => [$second->id],
        ]))->assertRedirect(route('health.lab.panels'));
        $first->update(['price_paisa' => 50000]);
        // Existing retries continue to resolve the frozen record even after a panel changes.
        $this->post(route('health.lab.orders.store'), $request)->assertRedirect($show);
        $this->postJson(route('health.lab.orders.store'), array_replace($request, ['panel_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->assertDatabaseCount('health_lab_orders', 1);
        $this->assertSame('DEMO-GROUP', $order->fresh()->panel_code);
        $this->assertSame('Synthetic group', $order->fresh()->panel_name);
        $this->post(route('health.lab.orders.billing', $order))->assertRedirect($show);
        $this->post(route('health.lab.orders.billing', $order))->assertRedirect($show);
        $this->assertSame(['102.50', '219.75'], HealthCharge::query()->orderBy('id')->get()->pluck('unit_price')->all());
    }

    public function test_test_panel_enforces_role_catalogue_tenant_and_inactive_test_boundaries(): void
    {
        $local = $this->makeWorkspace('hospital', 'PANEL-HOSPITAL');
        $foreign = $this->makeWorkspace('lab', 'OTHER-PANEL-LAB');
        $owner = $this->staff($local, HealthAccessService::ROLE_OWNER);
        $reception = $this->staff($local, 'health_receptionist');
        $patient = $this->patient($local, 'SYN-HOSPITAL-PANEL');
        $test = HealthLabTest::create(['company_id' => $local->id, 'code' => 'OWN', 'name' => 'Hospital test', 'price_paisa' => 9900, 'is_active' => true]);
        $other = HealthLabTest::create(['company_id' => $foreign->id, 'code' => 'OTHER', 'name' => 'Foreign test', 'price_paisa' => 1, 'is_active' => true]);
        $foreignPanel = \App\Models\HealthLabTestPanel::create(['company_id' => $foreign->id, 'code' => 'OTHER', 'name' => 'Foreign panel', 'is_active' => true]);
        $foreignPanel->tests()->attach($other);
        $this->actingAs($owner, 'health');
        $panelData = ['code' => 'hospital-group', 'name' => 'Hospital synthetic group', 'is_active' => true, 'test_ids' => [$test->id]];
        $this->postJson(route('health.lab.panels.store'), array_replace($panelData, ['test_ids' => [$other->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('test_ids');
        $this->getJson(route('health.lab.panels.edit', $foreignPanel))->assertNotFound();
        $this->post(route('health.lab.panels.store'), $panelData)->assertRedirect();
        $panel = \App\Models\HealthLabTestPanel::query()->where('company_id', $local->id)->sole();

        $this->actingAs($reception, 'health');
        $this->postJson(route('health.lab.panels.store'), $panelData)->assertForbidden();
        $this->get(route('health.lab.orders.create'))->assertOk()->assertSee('Hospital synthetic group')->assertDontSee('Foreign panel');
        $this->postJson(route('health.lab.orders.store'), [
            'patient_id' => $patient->id, 'panel_id' => $foreignPanel->id, 'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('panel_id');

        // An invalid member must fail safely, never bill a partial panel.
        $test->update(['is_active' => false]);
        $this->get(route('health.lab.orders.create'))->assertOk()->assertDontSee('Hospital synthetic group');
        $this->postJson(route('health.lab.orders.store'), [
            'patient_id' => $patient->id, 'panel_id' => $panel->id, 'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('test_ids');
        $this->assertDatabaseCount('health_lab_orders', 0);
        $this->assertDatabaseCount('health_charges', 0);
    }

    public function test_test_panel_intake_enforces_the_combined_limit_before_creating_an_order(): void
    {
        $company = $this->makeWorkspace('lab', 'PANEL-LIMIT');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'SYN-PANEL-LIMIT');
        $testIds = collect(range(1, 31))->map(fn (int $number) => HealthLabTest::create([
            'company_id' => $company->id,
            'code' => 'LIMIT-'.$number,
            'name' => 'Fictional panel member '.$number,
            'price_paisa' => 100,
            'is_active' => true,
        ])->id);

        $this->actingAs($owner, 'health');
        $this->post(route('health.lab.panels.store'), [
            'code' => 'LIMIT', 'name' => 'Maximum-size panel', 'is_active' => true, 'test_ids' => $testIds->take(30)->all(),
        ])->assertRedirect(route('health.lab.panels'));
        $panel = \App\Models\HealthLabTestPanel::query()->sole();
        $request = ['patient_id' => $patient->id, 'panel_id' => $panel->id, 'request_key' => (string) Str::uuid()];

        $this->postJson(route('health.lab.orders.store'), $request + ['test_ids' => [$testIds->last()]])
            ->assertUnprocessable()->assertJsonValidationErrors('test_ids');
        $this->assertDatabaseCount('health_lab_orders', 0);
        $this->assertDatabaseCount('health_lab_order_items', 0);
        $this->assertDatabaseCount('health_lab_specimens', 0);
        $this->assertDatabaseCount('health_charges', 0);

        $this->post(route('health.lab.orders.store'), $request)->assertRedirect();
        $this->assertDatabaseCount('health_lab_orders', 1);
        $this->assertDatabaseCount('health_lab_order_items', 30);
        $this->assertDatabaseCount('health_lab_specimens', 30);
    }

    public function test_collection_centre_intake_preserves_the_recorded_centre_after_renaming_and_disabling(): void
    {
        $company = $this->makeWorkspace('lab', 'CENTRE-LAB');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'SYN-CENTRE-LAB');
        $test = HealthLabTest::create(['company_id' => $company->id, 'code' => 'DEMO', 'name' => 'Synthetic test', 'price_paisa' => 100, 'is_active' => true]);
        $this->actingAs($owner, 'health');
        $centresUrl = route('health.lab.collection-centres');
        $form = ['code' => 'central', 'name' => 'Original collection desk', 'is_active' => true];
        $this->get(route('health.lab.catalogue'))->assertOk()->assertSee($centresUrl);
        $this->get($centresUrl)->assertOk()->assertSee('Collection centres');
        $this->post(route('health.lab.collection-centres.store'), $form)->assertRedirect($centresUrl);
        $centreId = DB::table('health_lab_collection_centres')->value('id');
        $this->postJson(route('health.lab.collection-centres.store'), $form)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->get(route('health.lab.orders.create'))->assertOk()->assertSee('Original collection desk');

        $request = [
            'patient_id' => $patient->id, 'test_ids' => [$test->id], 'collection_centre_id' => $centreId,
            'request_key' => (string) Str::uuid(),
        ];
        $this->post(route('health.lab.orders.store'), $request)->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $show = route('health.lab.orders.show', $order);
        $this->assertSame('CENTRAL', $order->collection_centre_code);
        $this->assertSame('Original collection desk', $order->collection_centre_name);

        $this->get(route('health.lab.collection-centres.edit', $centreId))->assertOk()->assertSee('Original collection desk');
        $this->patch(route('health.lab.collection-centres.update', $centreId), array_replace($form, [
            'code' => 'new-name', 'name' => 'Renamed collection desk', 'is_active' => false,
        ]))->assertRedirect($centresUrl);
        $this->get(route('health.lab.orders.create'))->assertOk()->assertDontSee('Renamed collection desk');
        $this->post(route('health.lab.orders.store'), $request)->assertRedirect($show);
        $this->get($show)->assertOk()->assertSee('Original collection desk')->assertDontSee('Renamed collection desk');
        $this->postJson(route('health.lab.orders.store'), array_replace($request, ['collection_centre_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->postJson(route('health.lab.orders.store'), array_replace($request, ['request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('collection_centre_id');
        $this->assertDatabaseCount('health_lab_orders', 1);
        $this->assertDatabaseCount('health_lab_specimens', 1);
        $this->assertDatabaseCount('health_charges', 0);
    }

    public function test_hospital_collection_centres_respect_company_branch_and_catalogue_permissions(): void
    {
        $company = $this->makeWorkspace('hospital', 'CENTRE-HOSPITAL');
        $other = $this->makeWorkspace('lab', 'CENTRE-OTHER');
        $main = Branch::create(['company_id' => $company->id, 'name' => 'Hospital main', 'is_active' => true, 'is_head_office' => true]);
        $second = Branch::create(['company_id' => $company->id, 'name' => 'Hospital second', 'is_active' => true]);
        $otherBranch = Branch::create(['company_id' => $other->id, 'name' => 'Foreign branch', 'is_active' => true]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $otherOwner = $this->staff($other, HealthAccessService::ROLE_OWNER);
        $reception = $this->staff($company, 'health_receptionist');
        DB::table('branch_user')->insert(['branch_id' => $main->id, 'user_id' => $reception->id]);
        $patient = $this->patient($company, 'SYN-CENTRE-HOSPITAL', $main);
        $test = HealthLabTest::create(['company_id' => $company->id, 'code' => 'DEMO', 'name' => 'Hospital test', 'price_paisa' => 100, 'is_active' => true]);

        $storeCentre = route('health.lab.collection-centres.store');
        $form = ['is_active' => true];
        $this->actingAs($otherOwner, 'health')->post($storeCentre, $form + ['code' => 'FOREIGN', 'name' => 'Foreign collection desk', 'branch_id' => $otherBranch->id])->assertRedirect();
        $this->actingAs($owner, 'health')->postJson($storeCentre, $form + ['code' => 'WRONG', 'name' => 'Wrong', 'branch_id' => $otherBranch->id])
            ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->post($storeCentre, $form + ['code' => 'MAIN', 'name' => 'Main collection desk', 'branch_id' => $main->id])->assertRedirect();
        $this->post($storeCentre, $form + ['code' => 'SECOND', 'name' => 'Second collection desk', 'branch_id' => $second->id])->assertRedirect();
        $centres = DB::table('health_lab_collection_centres')->pluck('id', 'code');
        $this->get(route('health.lab.collection-centres'))->assertOk()->assertDontSee('Foreign collection desk');
        $this->getJson(route('health.lab.collection-centres.edit', $centres['FOREIGN']))->assertNotFound();

        $this->actingAs($reception, 'health')->postJson($storeCentre, $form)->assertForbidden();
        $this->get(route('health.lab.orders.create'))->assertOk()->assertSee('Main collection desk')
            ->assertDontSee('Second collection desk')->assertDontSee('Foreign collection desk');
        $request = ['patient_id' => $patient->id, 'branch_id' => $main->id, 'test_ids' => [$test->id], 'request_key' => (string) Str::uuid()];
        foreach (['SECOND', 'FOREIGN'] as $code) {
            $this->postJson(route('health.lab.orders.store'), $request + ['collection_centre_id' => $centres[$code]])
                ->assertUnprocessable()->assertJsonValidationErrors('collection_centre_id');
        }
        $this->assertDatabaseCount('health_lab_orders', 0);
        $this->post(route('health.lab.orders.store'), $request + ['collection_centre_id' => $centres['MAIN']])->assertRedirect();
        $this->assertDatabaseHas('health_lab_orders', ['company_id' => $company->id, 'branch_id' => $main->id, 'collection_centre_code' => 'MAIN']);
    }

    public function test_validated_numeric_ranges_are_tenant_scoped_frozen_and_interpreted_exactly(): void
    {
        $company = $this->makeWorkspace('lab', 'RANGE-LAB');
        $foreign = $this->makeWorkspace('lab', 'RANGE-FOREIGN');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $foreignOwner = $this->staff($foreign, HealthAccessService::ROLE_OWNER);
        $technician = $this->staff($company, 'health_lab_tech');
        $verifier = $this->staff($company, 'health_lab_supervisor');
        $patient = $this->patient($company, 'RANGE-001');
        $catalogue = route('health.lab.catalogue');
        $form = [
            'code' => 'range-demo',
            'name' => 'Synthetic numeric range',
            'price' => '250.00',
            'range_low' => '10',
            'range_high' => '20',
            'critical_low' => '5',
            'critical_high' => '30',
            'range_unit' => 'mmol/L',
            'is_active' => true,
        ];

        $this->actingAs($owner, 'health');
        $this->postJson(route('health.lab.catalogue.store'), array_replace($form, ['range_high' => '9']))
            ->assertUnprocessable()->assertJsonValidationErrors('range_high');
        $this->postJson(route('health.lab.catalogue.store'), array_replace($form, ['critical_high' => '20']))
            ->assertUnprocessable()->assertJsonValidationErrors('critical_high');
        $this->post(route('health.lab.catalogue.store'), $form)->assertRedirect($catalogue);

        $test = HealthLabTest::query()->sole();
        $this->assertSame([
            'low' => '10', 'high' => '20', 'critical_low' => '5', 'critical_high' => '30', 'unit' => 'mmol/L',
        ], $test->reference_range);
        $this->get($catalogue)->assertOk()->assertSee('10–20')->assertSee('mmol/L');

        $this->actingAs($foreignOwner, 'health');
        $this->getJson(route('health.lab.catalogue.edit', $test))->assertNotFound();

        $this->actingAs($owner, 'health');
        $this->post(route('health.lab.orders.store'), [
            'patient_id' => $patient->id,
            'test_ids' => [$test->id],
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $item = $order->items()->sole();
        $specimen = $item->specimens()->sole();
        $this->assertSame($test->reference_range, $item->reference_range);

        $this->patch(route('health.lab.catalogue.update', $test), array_replace($form, [
            'range_low' => '100', 'range_high' => '200', 'critical_low' => '50', 'critical_high' => '300',
        ]))->assertRedirect($catalogue);
        $this->assertSame('10', $item->fresh()->reference_range['low']);

        $this->actingAs($technician, 'health');
        $args = [$order, $item];
        $this->post(route('health.lab.orders.collect', $args), ['specimen_id' => $specimen->id])->assertRedirect();
        $this->postJson(route('health.lab.orders.result', $args), [
            'specimen_id' => $specimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
            'value' => 'not numeric',
        ])->assertUnprocessable()->assertJsonValidationErrors('value');
        $this->post(route('health.lab.orders.result', $args), [
            'specimen_id' => $specimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
            'value' => '30',
            'unit' => 'wrong unit',
            'reference' => 'wrong range',
        ])->assertRedirect();

        $result = $item->results()->sole();
        $this->assertSame('critical_high', $result->interpretation);
        $this->assertSame('mmol/L', $result->unit);
        $this->assertSame('10 – 20', $result->reference);
        $show = route('health.lab.orders.show', $order);
        $this->get($show)->assertOk()->assertSee('Critical high result');

        $this->actingAs($verifier, 'health');
        $this->post(route('health.lab.orders.verify', $args), [
            'result_id' => $result->id,
            'result_version' => 1,
        ])->assertRedirect($show);
        $this->assertDatabaseHas('notifications', [
            'company_id' => $company->id,
            'type' => 'health_lab_critical_'.$result->id.'_revision_1',
            'read' => false,
        ]);
        DB::table('notifications')->insert([
            'company_id' => $foreign->id,
            'type' => 'health_lab_critical_'.$result->id.'_revision_1',
            'title' => 'Synthetic foreign collision',
            'message' => 'Must remain tenant isolated.',
            'read' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->get($show)->assertOk()
            ->assertSee('Verified critical result')
            ->assertSee('Acknowledge critical result');
        $this->get(route('health.dashboard'))->assertOk()
            ->assertSee('Critical laboratory result requires acknowledgement')
            ->assertSee($order->order_no)
            ->assertDontSee($patient->name);

        $acknowledgement = route('health.lab.orders.critical-acknowledgement', $args);
        $acknowledgementData = ['result_id' => $result->id, 'result_version' => 1];
        $this->actingAs($foreignOwner, 'health')->postJson($acknowledgement, $acknowledgementData)->assertNotFound();
        $this->actingAs($technician, 'health')->post($acknowledgement, $acknowledgementData)->assertForbidden();
        $this->actingAs($verifier, 'health')->postJson($acknowledgement, array_replace(
            $acknowledgementData,
            ['result_version' => 2]
        ))->assertUnprocessable()->assertJsonValidationErrors('result');
        $this->actingAs($verifier, 'health')->post($acknowledgement, $acknowledgementData)->assertRedirect($show);
        $result->refresh();
        $this->assertNotNull($result->critical_acknowledged_at);
        $this->assertSame($verifier->id, $result->critical_acknowledged_by);
        $this->assertSame($verifier->name, $result->critical_acknowledger_name);
        $this->assertDatabaseHas('notifications', [
            'company_id' => $company->id,
            'type' => 'health_lab_critical_'.$result->id.'_revision_1',
            'read' => true,
        ]);
        $this->assertDatabaseHas('notifications', [
            'company_id' => $foreign->id,
            'type' => 'health_lab_critical_'.$result->id.'_revision_1',
            'read' => false,
        ]);
        $this->assertDatabaseHas('health_audit_events', [
            'company_id' => $company->id,
            'event' => 'lab.critical_acknowledged',
        ]);
        $this->post($acknowledgement, $acknowledgementData)->assertRedirect($show);
        $this->assertSame(1, DB::table('notifications')->where('company_id', $company->id)
            ->where('type', 'health_lab_critical_'.$result->id.'_revision_1')->count());
        $this->assertSame(1, DB::table('health_audit_events')
            ->where('company_id', $company->id)->where('event', 'lab.critical_acknowledged')->count());
        $this->get($show)->assertOk()->assertSee('Acknowledged by '.$verifier->name);
        $this->get(route('health.dashboard'))->assertOk()
            ->assertDontSee('Critical laboratory result requires acknowledgement');

        $this->actingAs($technician, 'health')->post(route('health.lab.orders.result', $args), [
            'specimen_id' => $specimen->id,
            'expected_revision' => 1,
            'expected_version' => 1,
            'value' => '15',
            'amendment_reason' => 'Synthetic corrected reading',
        ])->assertRedirect();
        $normal = $item->results()->first();
        $this->assertSame(2, $normal->revision);
        $this->assertSame('normal', $normal->interpretation);
        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', $args), [
            'result_id' => $normal->id,
            'result_version' => 1,
        ])->assertRedirect($show);
        $this->assertDatabaseMissing('notifications', [
            'company_id' => $company->id,
            'type' => 'health_lab_critical_'.$normal->id.'_revision_2',
        ]);
        $this->postJson($acknowledgement, [
            'result_id' => $normal->id,
            'result_version' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('result');
        $this->get(route('health.lab.orders.report', $order))->assertOk();
    }

    public function test_age_and_sex_ranges_use_exact_demographics_freeze_boundaries_and_fail_closed(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        try {
            $company = $this->makeWorkspace('lab', 'DEMOGRAPHIC-RANGE');
            $foreign = $this->makeWorkspace('lab', 'DEMOGRAPHIC-FOREIGN');
            $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
            $minor = $this->patient($company, 'DEM-17');
            $minor->update(['gender' => 'male', 'date_of_birth' => '2008-12-08']);
            $adult = $this->patient($company, 'DEM-18');
            $adult->update(['gender' => 'male', 'date_of_birth' => '2008-12-07']);
            $approximate = $this->patient($company, 'DEM-APPROX');
            $approximate->update(['gender' => 'male', 'age_years' => 18, 'date_of_birth' => null]);
            $unsupported = $this->patient($company, 'DEM-OTHER');
            $unsupported->update(['gender' => 'other', 'date_of_birth' => '2000-01-01']);
            $missingSex = $this->patient($company, 'DEM-NO-SEX');
            $missingSex->update(['gender' => null, 'date_of_birth' => '2000-01-01']);
            $legacyPatient = $this->patient($company, 'DEM-LEGACY');
            $foreignTest = HealthLabTest::withoutGlobalScopes()->create([
                'company_id' => $foreign->id,
                'code' => 'FOREIGN-RANGE',
                'name' => 'Foreign demographic test',
                'price_paisa' => 100,
                'reference_range' => ['low' => '1', 'high' => '2', 'critical_low' => null, 'critical_high' => null, 'unit' => 'x'],
                'is_active' => true,
            ]);

            $rules = [
                ['sex' => 'male', 'min_age_years' => '0', 'max_age_years' => '17', 'low' => '10', 'high' => '20', 'critical_low' => '5', 'critical_high' => '25'],
                ['sex' => 'male', 'min_age_years' => '18', 'max_age_years' => '64', 'low' => '20', 'high' => '30', 'critical_low' => '15', 'critical_high' => '35'],
                ['sex' => 'female', 'min_age_years' => '0', 'max_age_years' => '130', 'low' => '12', 'high' => '22', 'critical_low' => '6', 'critical_high' => '28'],
            ];
            $form = [
                'code' => 'demographic-demo',
                'name' => 'Synthetic demographic range',
                'price' => '100.00',
                'range_low' => '1',
                'range_high' => '99',
                'critical_low' => '0',
                'critical_high' => '100',
                'range_unit' => 'mmol/L',
                'demographic_rules' => $rules,
                'is_active' => true,
            ];

            $this->actingAs($owner, 'health');
            $overlap = $rules;
            $overlap[1]['min_age_years'] = '17';
            $this->postJson(route('health.lab.catalogue.store'), array_replace($form, ['demographic_rules' => $overlap]))
                ->assertUnprocessable()->assertJsonValidationErrors('demographic_rules');
            $this->post(route('health.lab.catalogue.store'), $form)->assertRedirect(route('health.lab.catalogue'));
            $test = HealthLabTest::query()->where('code', 'DEMOGRAPHIC-DEMO')->sole();
            $this->assertCount(3, $test->reference_range['demographic_rules']);
            $this->get(route('health.lab.catalogue'))->assertOk()->assertSee('3 demographic rules');

            foreach ([$minor, $adult] as $patient) {
                $this->post(route('health.lab.orders.store'), [
                    'patient_id' => $patient->id,
                    'test_ids' => [$test->id],
                    'request_key' => (string) Str::uuid(),
                ])->assertRedirect();
            }
            $minorItem = HealthLabOrder::query()->where('health_patient_id', $minor->id)->sole()->items()->sole();
            $adultItem = HealthLabOrder::query()->where('health_patient_id', $adult->id)->sole()->items()->sole();
            $this->assertSame('10', $minorItem->reference_range['low']);
            $this->assertSame(17, $minorItem->reference_range['demographic_rule']['age_years_at_order']);
            $this->assertSame('20', $adultItem->reference_range['low']);
            $this->assertSame(18, $adultItem->reference_range['demographic_rule']['age_years_at_order']);
            $this->assertArrayNotHasKey('demographic_rules', $adultItem->reference_range);
            $this->assertArrayNotHasKey('date_of_birth', $adultItem->reference_range['demographic_rule']);
            $this->assertSame([
                'interpretation' => 'critical_high', 'reference' => '20 – 30', 'unit' => 'mmol/L',
            ], HealthLabReferenceRange::interpret($adultItem->reference_range, '35'));

            $changed = $rules;
            $changed[1] = array_replace($changed[1], ['low' => '200', 'high' => '300', 'critical_low' => '150', 'critical_high' => '350']);
            $this->patch(route('health.lab.catalogue.update', $test), array_replace($form, [
                'demographic_rules' => $changed,
            ]))->assertRedirect(route('health.lab.catalogue'));
            $this->assertSame('20', $adultItem->fresh()->reference_range['low']);

            foreach ([$approximate, $unsupported, $missingSex] as $patient) {
                $this->postJson(route('health.lab.orders.store'), [
                    'patient_id' => $patient->id,
                    'test_ids' => [$test->id],
                    'request_key' => (string) Str::uuid(),
                ])->assertUnprocessable()->assertJsonValidationErrors('test_ids');
            }
            $this->postJson(route('health.lab.orders.store'), [
                'patient_id' => $adult->id,
                'test_ids' => [$foreignTest->id],
                'request_key' => (string) Str::uuid(),
            ])->assertUnprocessable()->assertJsonValidationErrors('test_ids');
            $this->assertDatabaseCount('health_lab_orders', 2);

            $legacyForm = array_replace($form, [
                'code' => 'legacy-generic', 'name' => 'Legacy generic range', 'demographic_rules' => [],
            ]);
            $this->post(route('health.lab.catalogue.store'), $legacyForm)->assertRedirect(route('health.lab.catalogue'));
            $legacy = HealthLabTest::query()->where('code', 'LEGACY-GENERIC')->sole();
            $this->post(route('health.lab.orders.store'), [
                'patient_id' => $legacyPatient->id,
                'test_ids' => [$legacy->id],
                'request_key' => (string) Str::uuid(),
            ])->assertRedirect();
            $legacyItem = HealthLabOrder::query()->where('health_patient_id', $legacyPatient->id)->sole()->items()->sole();
            $this->assertSame($legacy->reference_range, $legacyItem->reference_range);
            $this->assertArrayNotHasKey('demographic_rule', $legacyItem->reference_range);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_derived_formula_freezes_sources_requires_verified_inputs_and_blocks_stale_reports(): void
    {
        $company = $this->makeWorkspace('lab', 'FORMULA-LAB');
        $foreign = $this->makeWorkspace('lab', 'FORMULA-FOREIGN');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $technician = $this->staff($company, 'health_lab_tech');
        $verifier = $this->staff($company, 'health_lab_supervisor');
        $patient = $this->patient($company, 'FORMULA-001');
        HealthLabTest::withoutGlobalScopes()->create([
            'company_id' => $foreign->id,
            'code' => 'FOREIGN',
            'name' => 'Foreign source',
            'price_paisa' => 100,
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'health');
        foreach ([['A', 'Synthetic source A'], ['102', 'Synthetic source 102']] as [$code, $name]) {
            $this->post(route('health.lab.catalogue.store'), [
                'code' => $code, 'name' => $name, 'price' => '10.00', 'is_active' => true,
            ])->assertRedirect(route('health.lab.catalogue'));
        }
        $this->postJson(route('health.lab.catalogue.store'), [
            'code' => 'BAD', 'name' => 'Foreign formula', 'price' => '10.00',
            'formula_expression' => '{FOREIGN} + 1', 'formula_scale' => 2, 'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('formula_expression');

        $this->post(route('health.lab.catalogue.store'), [
            'code' => 'DERIVED', 'name' => 'Synthetic derived result', 'price' => '15.00',
            'range_low' => '5', 'range_high' => '12', 'critical_low' => '2', 'critical_high' => '20',
            'range_unit' => 'mmol/L',
            'formula_expression' => '({A} + {102}) / 2', 'formula_scale' => 2, 'formula_unit' => 'mmol/L',
            'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $tests = HealthLabTest::query()->whereIn('code', ['A', '102', 'DERIVED'])->get()->keyBy('code');
        $derived = $tests['DERIVED'];
        $this->assertSame([['code' => 'A', 'test_id' => $tests['A']->id], ['code' => '102', 'test_id' => $tests['102']->id]],
            $derived->formula_definition['dependencies']);
        $this->get(route('health.lab.catalogue'))->assertOk()
            ->assertSee('Derived formula')->assertSee('({A} + {102}) / 2');

        $this->postJson(route('health.lab.catalogue.store'), [
            'code' => 'NESTED', 'name' => 'Nested formula', 'price' => '10.00',
            'formula_expression' => '{DERIVED} + 1', 'formula_scale' => 2, 'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('formula_expression');
        $this->postJson(route('health.lab.orders.store'), [
            'patient_id' => $patient->id,
            'test_ids' => [$derived->id],
            'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('test_ids');

        // A catalogue rename must not freeze a formula whose displayed source
        // code no longer identifies the selected test. Other tenants are never
        // consulted while resolving the frozen dependency IDs.
        $this->patch(route('health.lab.catalogue.update', $tests['A']), [
            'code' => 'A-RENAMED', 'name' => 'Synthetic source A', 'price' => '10.00', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $this->postJson(route('health.lab.orders.store'), [
            'patient_id' => $patient->id,
            'test_ids' => $tests->pluck('id')->all(),
            'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('test_ids');
        $this->assertDatabaseCount('health_lab_orders', 0);
        $this->patch(route('health.lab.catalogue.update', $tests['A']), [
            'code' => 'A', 'name' => 'Synthetic source A', 'price' => '10.00', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));

        $this->post(route('health.lab.orders.store'), [
            'patient_id' => $patient->id,
            'test_ids' => $tests->pluck('id')->all(),
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect();
        $order = HealthLabOrder::query()->sole();
        $items = $order->items()->get()->keyBy('test_code');
        $formulaItem = $items['DERIVED'];
        $this->assertSame($derived->formula_definition, $formulaItem->formula_definition);

        $this->patch(route('health.lab.catalogue.update', $derived), [
            'code' => 'DERIVED', 'name' => 'Synthetic derived result', 'price' => '15.00',
            'formula_expression' => '{A} + {102}', 'formula_scale' => 3, 'formula_unit' => 'changed',
            'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $this->assertSame('({A} + {102}) / 2', $formulaItem->fresh()->formula_definition['expression']);

        $this->actingAs($technician, 'health');
        foreach ($items as $item) {
            $specimen = $item->specimens()->sole();
            $this->post(route('health.lab.orders.collect', [$order, $item]), [
                'specimen_id' => $specimen->id,
            ])->assertRedirect();
        }
        $formulaSpecimen = $formulaItem->specimens()->sole();
        $formulaRoute = route('health.lab.orders.formula', [$order, $formulaItem]);
        $this->postJson(route('health.lab.orders.result', [$order, $formulaItem]), [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
            'value' => '99',
        ])->assertUnprocessable()->assertJsonValidationErrors('value');
        $this->postJson($formulaRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('formula');

        foreach (['A' => '10', '102' => '4'] as $code => $value) {
            $item = $items[$code];
            $specimen = $item->specimens()->sole();
            $this->post(route('health.lab.orders.result', [$order, $item]), [
                'specimen_id' => $specimen->id,
                'expected_revision' => 0,
                'expected_version' => 0,
                'value' => $value,
            ])->assertRedirect();
            $draft = $item->results()->sole();
            $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', [$order, $item]), [
                'result_id' => $draft->id,
                'result_version' => 1,
            ])->assertRedirect();
            $this->actingAs($technician, 'health');
        }

        $transportRoute = route('health.lab.orders.transport', [$order, $formulaItem]);
        $this->post($transportRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'operation' => 'dispatch',
            'destination' => 'Formula fixture centre',
        ])->assertRedirect();
        $this->postJson($formulaRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('specimen');
        $this->assertFalse($formulaItem->results()->exists());
        $this->post($transportRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'operation' => 'receive',
        ])->assertRedirect();

        $calculation = [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 0,
            'expected_version' => 0,
        ];
        // A retained verification timestamp cannot substitute for the source item's specimen.
        $sourceSample = $items['A']->specimens()->sole();
        $sourceResult = DB::table('health_lab_results')->where('id', $items['A']->results()->sole()->id);
        $sourceResult->update(['health_lab_specimen_id' => $items['102']->specimens()->sole()->id]);
        $this->postJson($formulaRoute, $calculation)->assertUnprocessable()->assertJsonValidationErrors('formula');
        $this->assertFalse($formulaItem->results()->exists());
        $sourceResult->update(['health_lab_specimen_id' => $sourceSample->id]);

        $this->post($formulaRoute, $calculation)->assertRedirect();
        $formula = $formulaItem->results()->sole();
        $this->assertSame('7.00', $formula->value);
        $this->assertSame('mmol/L', $formula->unit);
        $this->assertSame('normal', $formula->interpretation);
        $snapshot = json_encode($formula->formula_snapshot, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($patient->name, $snapshot);
        $this->assertStringNotContainsString($patient->mrn, $snapshot);
        $this->assertStringNotContainsString('date_of_birth', $snapshot);
        $this->post($formulaRoute, array_replace($calculation, [
            'expected_revision' => 1, 'expected_version' => 1,
        ]))->assertRedirect();
        $this->assertSame(1, $formulaItem->results()->count());
        $this->assertSame(1, $formula->fresh()->version);

        // Recheck the inputs at independent verification, even when the frozen value is unchanged.
        $retainedSample = DB::table('health_lab_specimens')->where('id', $sourceSample->id);
        $retainedSample->update(['transport_sent_at' => now()]);
        $this->actingAs($verifier, 'health')->postJson(route('health.lab.orders.verify', [$order, $formulaItem]), [
            'result_id' => $formula->id, 'result_version' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('formula');
        $this->assertNull($formula->fresh()->verified_at);
        $retainedSample->update(['transport_received_at' => now()]);

        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', [$order, $formulaItem]), [
            'result_id' => $formula->id, 'result_version' => 1,
        ])->assertRedirect();
        $report = route('health.lab.orders.report', $order);
        $this->get($report)->assertOk();

        $this->actingAs($technician, 'health');
        $sourceA = $items['A'];
        $this->post(route('health.lab.orders.result', [$order, $sourceA]), [
            'specimen_id' => $sourceA->specimens()->sole()->id,
            'expected_revision' => 1, 'expected_version' => 1, 'value' => '14',
            'amendment_reason' => 'Synthetic corrected source A',
        ])->assertRedirect();
        $sourceARevision = $sourceA->results()->first();
        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', [$order, $sourceA]), [
            'result_id' => $sourceARevision->id, 'result_version' => 1,
        ])->assertRedirect();
        $this->get($report)->assertStatus(409);

        $this->actingAs($technician, 'health')->post($formulaRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 1, 'expected_version' => 1,
            'amendment_reason' => 'Source A was corrected',
        ])->assertRedirect();
        $formulaRevision = $formulaItem->results()->first();
        $this->assertSame(2, $formulaRevision->revision);
        $this->assertSame('9.00', $formulaRevision->value);

        $sourceB = $items['102'];
        $this->post(route('health.lab.orders.result', [$order, $sourceB]), [
            'specimen_id' => $sourceB->specimens()->sole()->id,
            'expected_revision' => 1, 'expected_version' => 1, 'value' => '6',
            'amendment_reason' => 'Synthetic corrected source 102',
        ])->assertRedirect();
        $sourceBRevision = $sourceB->results()->first();
        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', [$order, $sourceB]), [
            'result_id' => $sourceBRevision->id, 'result_version' => 1,
        ])->assertRedirect();
        $this->postJson(route('health.lab.orders.verify', [$order, $formulaItem]), [
            'result_id' => $formulaRevision->id, 'result_version' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('result');

        $this->actingAs($technician, 'health')->post($formulaRoute, [
            'specimen_id' => $formulaSpecimen->id,
            'expected_revision' => 2, 'expected_version' => 1,
            'amendment_reason' => 'Source 102 was corrected',
        ])->assertRedirect();
        $formulaRevision->refresh();
        $this->assertSame(2, $formulaRevision->version);
        $this->assertSame('10.00', $formulaRevision->value);
        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', [$order, $formulaItem]), [
            'result_id' => $formulaRevision->id, 'result_version' => 2,
        ])->assertRedirect();
        $this->get($report)->assertOk();
        $this->assertDatabaseHas('health_audit_events', [
            'company_id' => $company->id,
            'event' => 'lab.formula_calculated',
        ]);
    }

    public function test_saved_report_preset_versions_are_immutable_branch_scoped_and_never_change_results(): void
    {
        $company = $this->makeWorkspace('lab', 'LAB-REPORT-PRESETS');
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Preset branch', 'is_active' => true]);
        $remote = Branch::create(['company_id' => $company->id, 'name' => 'Other branch', 'is_active' => true]);
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $technician = $this->staff($company, 'health_lab_tech');
        $verifier = $this->staff($company, 'health_lab_supervisor');
        DB::table('branch_user')->insert([
            ['branch_id' => $branch->id, 'user_id' => $technician->id],
            ['branch_id' => $branch->id, 'user_id' => $verifier->id],
        ]);
        $patient = $this->patient($company, 'PRESET-LOCAL', $branch);
        $remotePatient = $this->patient($company, 'PRESET-REMOTE', $remote);
        $this->actingAs($owner, 'health')->post(route('health.lab.catalogue.store'), [
            'code' => 'preset-test', 'name' => 'Synthetic private test', 'price' => '10.00', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $test = HealthLabTest::query()->sole();
        foreach ([[$patient, $branch], [$remotePatient, $remote]] as [$subject, $location]) {
            $this->post(route('health.lab.orders.store'), [
                'patient_id' => $subject->id, 'branch_id' => $location->id,
                'test_ids' => [$test->id], 'request_key' => (string) Str::uuid(),
            ])->assertRedirect();
        }

        $order = HealthLabOrder::query()->where('branch_id', $branch->id)->sole();
        $remoteOrder = HealthLabOrder::query()->where('branch_id', $remote->id)->sole();
        $orderUrl = route('health.lab.orders.show', $order);
        $save = route('health.lab.orders.report-preset', $order);
        $report = route('health.lab.orders.report', $order);
        $v1 = ['expected_version' => 0, 'layout' => 'compact', 'accent' => 'teal'];
        $this->actingAs($technician, 'health')->postJson($save, $v1)->assertForbidden();
        $this->actingAs($owner, 'health')->post($save, $v1)->assertRedirect($orderUrl);
        $this->post($save, $v1)->assertRedirect($orderUrl);
        $this->assertDatabaseCount('health_lab_report_preset_versions', 1);
        $this->postJson($save, array_replace($v1, ['accent' => 'navy']))
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->post($save, ['expected_version' => 1, 'layout' => 'large', 'accent' => 'navy'])
            ->assertRedirect($orderUrl);
        $presets = DB::table('health_lab_report_preset_versions')->orderBy('version')->get();
        $this->assertCount(2, $presets);
        $this->assertSame('compact', $presets[0]->layout);
        $this->assertSame('teal', $presets[0]->accent);
        $this->assertSame('large', $presets[1]->layout);
        $this->assertSame('navy', $presets[1]->accent);
        $firstId = (int) $presets[0]->id;
        $this->getJson($report.'?preset_version_id='.$firstId)->assertNotFound();
        $item = $order->items()->sole();
        $specimenId = $item->specimens()->sole()->id;
        $args = [$order, $item];
        $this->actingAs($technician, 'health')->post(route('health.lab.orders.collect', $args), [
            'specimen_id' => $specimenId,
        ])->assertRedirect($orderUrl);
        $this->post(route('health.lab.orders.result', $args), [
            'specimen_id' => $specimenId, 'expected_revision' => 0, 'expected_version' => 0, 'value' => 'Unchanged clinical result',
        ])->assertRedirect($orderUrl);
        $result = $item->results()->sole();
        $this->actingAs($verifier, 'health')->post(route('health.lab.orders.verify', $args), [
            'result_id' => $result->id, 'result_version' => $result->version,
        ])->assertRedirect($orderUrl);
        $this->get($orderUrl)->assertOk()->assertSee('Saved branch report preset');
        $this->get($report.'?preset_version_id='.$firstId)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson($report.'?preset_version_id='.$firstId.'&accent=navy')
            ->assertUnprocessable()->assertJsonValidationErrors('preset_version_id');
        $this->assertSame('Unchanged clinical result', $result->fresh()->value);
        // Make the second branch's report valid before trying the first branch's preset.
        // A 404 caused by an unverified result would not prove preset isolation.
        // Distinct staff with established remote assignments avoid changing a memoized
        // branch list inside Laravel's single-process feature-test session.
        $remoteTechnician = $this->staff($company, 'health_lab_tech');
        $remoteVerifier = $this->staff($company, 'health_lab_supervisor');
        DB::table('branch_user')->insert([
            ['branch_id' => $remote->id, 'user_id' => $remoteTechnician->id],
            ['branch_id' => $remote->id, 'user_id' => $remoteVerifier->id],
        ]);
        $remoteItem = $remoteOrder->items()->sole();
        $remoteSpecimen = $remoteItem->specimens()->sole();
        $remoteArgs = [$remoteOrder, $remoteItem];
        $remoteOrderUrl = route('health.lab.orders.show', $remoteOrder);
        $remoteReport = route('health.lab.orders.report', $remoteOrder);

        $this->actingAs($remoteTechnician, 'health')->post(route('health.lab.orders.collect', $remoteArgs), [
            'specimen_id' => $remoteSpecimen->id,
        ])->assertRedirect($remoteOrderUrl);
        $this->post(route('health.lab.orders.result', $remoteArgs), [
            'specimen_id' => $remoteSpecimen->id, 'expected_revision' => 0, 'expected_version' => 0,
            'value' => 'Separate synthetic branch result',
        ])->assertRedirect($remoteOrderUrl);
        $remoteResult = $remoteItem->results()->sole();
        $this->actingAs($remoteVerifier, 'health')->post(route('health.lab.orders.verify', $remoteArgs), [
            'result_id' => $remoteResult->id, 'result_version' => $remoteResult->version,
        ])->assertRedirect($remoteOrderUrl);
        $this->get($remoteReport)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson($remoteReport.'?preset_version_id='.$firstId)->assertNotFound();

        // The existing verified PDF must become inaccessible when the same patient is made confidential.
        // Use a role already proven to have both branch access and lab.report, not an unprivileged login.
        DB::table('health_patients')->where('id', $remotePatient->id)->where('company_id', $company->id)
            ->update(['is_confidential' => true]);
        $exports = fn (): int => DB::table('health_audit_events')->where('company_id', $company->id)
            ->where('event', 'lab.report_opened')->where('entity_id', $remoteOrder->id)->count();
        $exportCount = $exports();
        $this->getJson($remoteReport)->assertNotFound();
        $this->assertSame($exportCount, $exports());
        $pdf = $this->actingAs($owner, 'health')->get($remoteReport)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->assertSame($exportCount + 1, $exports());
        $this->assertNotNull($remoteResult->fresh()->verified_at);

        $otherCompany = $this->makeWorkspace('lab', 'LAB-REPORT-PRESETS-FOREIGN');
        $otherOwner = $this->staff($otherCompany, HealthAccessService::ROLE_OWNER);
        $this->actingAs($otherOwner, 'health')->getJson($report.'?preset_version_id='.$firstId)->assertNotFound();
        $this->postJson($save, ['expected_version' => 2, 'layout' => 'standard', 'accent' => 'plain'])->assertNotFound();
        $this->assertDatabaseCount('health_lab_results', 2);

        $migration = require database_path('migrations/2027_01_02_130500_create_health_lab_report_preset_versions.php');
        try {
            $migration->down();
            $this->fail('Rollback unexpectedly dropped saved report presets.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Retain saved laboratory report preset versions.', $exception->getMessage());
        }
        $this->assertDatabaseCount('health_lab_report_preset_versions', 2);
    }

    public function test_lab_report_requires_its_patient_and_the_verified_items_own_current_specimen(): void
    {
        $company = $this->makeWorkspace('lab', 'LAB-REPORT-LINK');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $patient = $this->patient($company, 'REPORT-001');
        $otherPatient = $this->patient($company, 'REPORT-002');
        $foreign = $this->patient($this->makeWorkspace('lab', 'LAB-OTHER-LINK'), 'REPORT-001');
        $this->actingAs($owner, 'health');
        $this->operationsOrder($owner, $patient, now()->toDateTimeString(), verified: true);
        $this->operationsOrder($owner, $otherPatient, now()->toDateTimeString(), verified: true);
        $order = HealthLabOrder::query()->where('health_patient_id', $patient->id)->sole();
        $other = HealthLabOrder::query()->where('health_patient_id', $otherPatient->id)->sole();
        $item = $order->items()->sole();
        $specimen = $item->specimens()->firstOrFail();
        $result = $item->results()->whereNotNull('verified_at')->sole();
        $report = route('health.lab.orders.report', $order);
        $exports = fn () => DB::table('health_audit_events')->where('company_id', $company->id)
            ->where('event', 'lab.report_opened')->where('entity_id', $order->id)->count();
        // The fixture includes a newer draft. The previous verified version remains printable.
        $this->get($report)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $count = $exports();

        // Simulate inconsistent retained links. No fallback to a different sample or patient.
        $saved = DB::table('health_lab_results')->where('id', $result->id);
        $saved->update(['health_lab_specimen_id' => $other->items()->sole()->specimens()->firstOrFail()->id]);
        $this->getJson($report)->assertNotFound();
        $saved->update(['health_lab_specimen_id' => $specimen->id]);
        DB::table('health_lab_specimens')->where('id', $specimen->id)->update(['transport_sent_at' => now()]);
        $this->getJson($report)->assertNotFound();
        DB::table('health_lab_specimens')->where('id', $specimen->id)->update(['transport_received_at' => now()]);
        DB::table('health_lab_orders')->where('id', $order->id)->update(['health_patient_id' => $foreign->id]);
        $this->getJson($report)->assertNotFound()->assertDontSee($foreign->name);
        $this->getJson(route('health.lab.orders.show', $order))->assertNotFound();
        $this->assertSame($count, $exports());

        DB::table('health_lab_orders')->where('id', $order->id)->update(['health_patient_id' => $patient->id]);
        $this->get($report)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($count + 1, $exports());
        $this->assertSame('Synthetic result text', $result->fresh()->value);
    }

    private function makeWorkspace(string $type, string $name, array $modules = ['lab', 'accounts']): Company
    {
        $company = Company::create([
            'name' => $name,
            'ntn' => $name,
            'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH,
            'status' => 'approved',
            'company_status' => 'active',
            'health_org_type' => $type,
            'health_modules' => json_encode($modules),
        ]);
        $plan = PricingPlan::create([
            'name' => 'Synthetic '.$name,
            'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH,
            'price' => 50000,
            'invoice_limit' => -1,
            'health_modules' => json_encode($modules),
        ]);
        Subscription::create([
            'company_id' => $company->id,
            'pricing_plan_id' => $plan->id,
            'active' => true,
            'start_date' => now()->subDay(),
            'end_date' => now()->addMonth(),
        ]);

        return $company;
    }

    private function staff(Company $company, string $role): User
    {
        return User::create([
            'company_id' => $company->id,
            'health_role' => $role,
            'name' => 'Synthetic '.$role,
            'language' => 'en',
            'email' => Str::uuid().'@example.test',
            'password' => 'local-test-only',
            'is_active' => true,
        ]);
    }

    private function patient(Company $company, string $mrn, ?Branch $branch = null, bool $confidential = false): HealthPatient
    {
        return HealthPatient::create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'mrn' => $mrn,
            'name' => 'Synthetic patient '.$mrn,
            'is_active' => true,
            'is_confidential' => $confidential,
        ]);
    }
}
