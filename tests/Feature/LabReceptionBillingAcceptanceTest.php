<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HealthBill;
use App\Models\HealthCashierShift;
use App\Models\HealthCharge;
use App\Models\HealthJournal;
use App\Models\HealthLabOrder;
use App\Models\HealthLabTest;
use App\Models\HealthPatient;
use App\Models\HealthPayment;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\HealthAccessService;
use App\Services\HealthBillingService;
use App\Services\HealthScopeService;
use App\Support\NestErps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LabReceptionBillingAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        HealthScopeService::forget();
    }

    public function test_reception_orders_full_and_partial_settlements_refund_and_cash_close(): void
    {
        [$company, $owner, $patient, $test] = $this->labReception();
        $this->actingAs($owner, 'health');
        $this->post(route('health.accounts.settings.update'), [
            'fiscal_year_start_month' => 7, 'auto_post_enabled' => true, 'doctor_share_basis' => 'billed',
        ])->assertSessionHas('success');
        $this->post(route('health.billing.shifts.open'), ['opening_float' => '200.00'])->assertSessionHas('success');
        $shift = HealthCashierShift::where('company_id', $company->id)->sole();

        $partial = $this->raiseLabBill($patient, $test);
        $this->post(route('health.billing.bills.pay', $partial), ['amount' => '400.00', 'method' => 'cash'])
            ->assertSessionHas('success');
        $this->assertSame('600.00', $partial->fresh()->outstanding_amount);
        $this->get(route('health.billing.receipt', [$partial, 'size' => '58']))->assertOk()->assertSee('400.00');
        $this->post(route('health.billing.bills.pay', $partial), [
            'amount' => '600.00', 'method' => 'card', 'reference' => 'SYN-CARD-01',
        ])->assertSessionHas('success');
        $this->assertSame(HealthBill::STATUS_SETTLED, $partial->fresh()->status);
        $this->assertSame('0.00', $partial->fresh()->outstanding_amount);

        $full = $this->raiseLabBill($patient, $test);
        $this->post(route('health.billing.bills.pay', $full), ['amount' => '1000.00', 'method' => 'cash'])
            ->assertSessionHas('success');
        $this->assertSame(HealthBill::STATUS_SETTLED, $full->fresh()->status);
        $reception = $this->staff($company, 'health_receptionist');
        $this->actingAs($reception, 'health')->postJson(route('health.billing.bills.refund', $full), [
            'amount' => '120.00', 'method' => 'cash',
        ])->assertForbidden();

        $this->actingAs($owner, 'health');
        $this->post(route('health.billing.bills.refund', $full), [
            'amount' => '120.00', 'method' => 'cash', 'reference' => 'SYN-REFUND-01',
        ])->assertSessionHas('success');
        $this->assertSame('120.00', $full->fresh()->refunded_amount);
        $this->assertSame('120.00', $full->fresh()->outstanding_amount);
        $this->assertSame('120.00', HealthPayment::where('company_id', $company->id)
            ->where('kind', HealthPayment::KIND_REFUND)->sole()->amount);
        $this->assertSame(6, HealthJournal::where('company_id', $company->id)->count());
        $this->assertSame(4, HealthJournal::where('company_id', $company->id)
            ->where('source_type', HealthJournal::SRC_PAYMENT)->count());
        $parts = $partial->payments()->orderBy('id')->pluck('receipt_no')->all();
        $this->assertCount(2, array_unique($parts));
        $this->get(route('health.billing.receipt', [$partial, 'size' => '58']))->assertOk()->assertSee($parts[0])->assertSee($parts[1]);
        $this->get(route('health.billing.receipt', [$partial, 'size' => '80']))->assertOk()->assertSee($parts[0])->assertSee($parts[1]);

        $this->post(route('health.billing.shifts.close', $shift), ['counted_cash' => '1480.00'])
            ->assertSessionHas('success');
        $this->assertSame('1480.00', $shift->fresh()->expected_cash);
        $this->assertSame('0.00', $shift->fresh()->variance);
        $this->get(route('health.billing.day-close'))->assertOk()->assertViewHas('summary', fn ($summary) =>
            $summary['bill_count'] === 2 && $summary['billed'] === 2000.0 && $summary['outstanding'] === 120.0
            && $summary['payments']['in'] === 2000.0 && $summary['payments']['out'] === 120.0
            && $summary['fbr']['filed'] === 0);
        Http::assertNothingSent();
    }

    public function test_refund_rechecks_available_amount_when_the_bill_snapshot_is_stale(): void
    {
        [$company, $owner, $patient, $test] = $this->labReception();
        $this->actingAs($owner, 'health');
        $bill = $this->raiseLabBill($patient, $test);
        $this->post(route('health.billing.bills.pay', $bill), ['amount' => '1000.00', 'method' => 'cash'])
            ->assertSessionHas('success');

        $olderBillView = $bill->fresh();
        $this->post(route('health.billing.bills.refund', $bill), ['amount' => '600.00', 'method' => 'cash'])
            ->assertSessionHas('success');
        // The second counter already loaded its view before the first committed.
        $decision = HealthBillingService::refund($olderBillView, 600, ['method' => 'cash'], $owner);
        $this->assertSame(['ok' => false, 'reason' => 'exceeds_refundable'], $decision);
        $this->assertSame('600.00', $bill->fresh()->refunded_amount);
        $this->assertSame(1, HealthPayment::where('company_id', $company->id)->where('kind', HealthPayment::KIND_REFUND)->count());
    }

    public function test_registration_from_lab_returns_to_intake_with_the_new_patient_selected(): void
    {
        [$company, , $existing, $test] = $this->labReception();
        $this->actingAs($this->staff($company, 'health_receptionist'), 'health');
        $registration = route('health.patients.create', ['lab_intake' => 1]);

        $this->get(route('health.lab.orders.create'))->assertOk()->assertSee($registration, false);
        $this->get($registration)->assertOk()->assertSee('name="lab_intake" value="1"', false);
        $response = $this->post(route('health.patients.store'), [
            'name' => 'New Fictional Lab Patient', 'lab_intake' => '1',
        ])->assertSessionHas('success');
        $new = HealthPatient::where('company_id', $company->id)->whereKeyNot($existing->id)->sole();
        $intake = route('health.lab.orders.create', ['patient_id' => $new->id]);
        $response->assertRedirect($intake);

        $form = $this->get($intake)->assertOk()->assertViewHas('selectedPatientId', $new->id)
            ->assertSee('value="'.$new->id.'" selected', false)->assertDontSee($existing->mrn);
        $this->post(route('health.lab.orders.store'), [
            'patient_id' => $new->id, 'test_ids' => [$test->id], 'request_key' => $form->viewData('requestKey'),
        ])->assertSessionHas('success');
        $this->assertSame($new->id, HealthLabOrder::where('company_id', $company->id)->sole()->health_patient_id);
    }

    public function test_lab_intake_cannot_preselect_an_inaccessible_or_inactive_patient(): void
    {
        [$company, , $existing] = $this->labReception();
        $frontDesk = $this->staff($company, 'health_receptionist');
        $assigned = Branch::create(['company_id' => $company->id, 'name' => 'Reception', 'is_active' => true]);
        $other = Branch::create(['company_id' => $company->id, 'name' => 'Other', 'is_active' => true]);
        DB::table('branch_user')->insert(['branch_id' => $assigned->id, 'user_id' => $frontDesk->id]);
        $foreign = Company::create(['name' => 'Other Fictional Company', 'ntn' => 'LAB-OTHER-TEST']);

        $this->actingAs($frontDesk, 'health');
        $this->get(route('health.lab.orders.create', ['patient_id' => $existing->id]))->assertOk();
        foreach ([
            ['company_id' => $foreign->id],
            ['branch_id' => $other->id],
            ['is_confidential' => true],
            ['is_active' => false],
        ] as $overrides) {
            $patient = HealthPatient::create($overrides + [
                'company_id' => $company->id, 'name' => 'Unavailable Fixture', 'mrn' => (string) Str::uuid(), 'is_active' => true,
            ]);
            $this->getJson(route('health.lab.orders.create', ['patient_id' => $patient->id]))->assertNotFound();
        }
    }

    private function labReception(): array
    {
        $modules = json_encode(['lab', 'accounts']);
        $company = Company::create([
            'name' => 'Fictional Laboratory', 'ntn' => 'LAB-RECEIPTS-TEST', 'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH, 'status' => 'approved', 'company_status' => 'active',
            'health_org_type' => 'lab', 'health_modules' => $modules, 'fbr_reporting_enabled' => false,
        ]);
        $plan = PricingPlan::create([
            'name' => 'Fictional Lab package', 'product_type' => NestErps::PRODUCT_TYPE,
            NestErps::VERTICAL_COLUMN => NestErps::HEALTH, 'price' => 15000, 'invoice_limit' => -1, 'health_modules' => $modules,
        ]);
        Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id,
            'active' => true, 'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $reception = $this->staff($company, 'health_receptionist');
        $owner = $this->staff($company, HealthAccessService::ROLE_OWNER);
        $this->actingAs($reception, 'health');
        $this->get(route('health.patients.create'))->assertOk();
        $registration = $this->post(route('health.patients.store'), ['name' => 'Fictional Lab Patient'])->assertSessionHas('success');
        $patient = HealthPatient::where('company_id', $company->id)->sole();
        $registration->assertRedirect(route('health.patients.show', $patient));
        $this->get(route('health.lab.orders.create', ['q' => $patient->mrn]))
            ->assertOk()->assertSee($patient->mrn);
        $this->actingAs($owner, 'health');
        $this->post(route('health.lab.catalogue.store'), [
            'code' => 'SYN-REFUND-CHECK', 'name' => 'Fictional test', 'price' => '1000.00', 'is_active' => true,
        ])->assertRedirect(route('health.lab.catalogue'));
        $test = HealthLabTest::where('company_id', $company->id)->sole();

        return [$company, $owner, $patient, $test];
    }

    private function raiseLabBill(HealthPatient $patient, HealthLabTest $test): HealthBill
    {
        $data = ['patient_id' => $patient->id, 'test_ids' => [$test->id], 'request_key' => (string) Str::uuid()];
        $operator = auth('health')->user();
        $reception = $this->staff($operator->company, 'health_receptionist');
        $this->actingAs($reception, 'health')->post(route('health.lab.orders.store'), $data)->assertSessionHas('success');
        $order = HealthLabOrder::where('request_key', $data['request_key'])->sole();
        $this->actingAs($operator, 'health')->post(route('health.lab.orders.billing', $order))->assertSessionHas('success');
        $this->post(route('health.lab.orders.billing', $order))->assertSessionHas('success');
        $charge = HealthCharge::where('source_type', HealthCharge::SOURCE_LAB_ORDER)->where('source_id', $order->id)->sole();
        $this->post(route('health.billing.bills.store', $patient), ['charge_ids' => [$charge->id]])->assertSessionHas('success');
        $bill = HealthBill::findOrFail($charge->fresh()->health_bill_id);
        $this->post(route('health.billing.bills.finalize', $bill))->assertSessionHas('success');

        return $bill->fresh();
    }

    private function staff(Company $company, string $role): User
    {
        return User::create([
            'company_id' => $company->id, 'health_role' => $role,
            'name' => 'Fictional '.$role, 'language' => 'en',
            'email' => Str::uuid().'@example.invalid', 'password' => 'Fictional-1-only', 'is_active' => true,
        ]);
    }
}
