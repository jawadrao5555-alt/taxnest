<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PosCustomer;
use App\Services\PosCustomerPhoneIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosCustomerSelectionPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $ntn): int
    {
        return (int) Company::create([
            'name' => 'Synthetic POS', 'ntn' => $ntn, 'email' => $ntn.'@example.test',
            'product_type' => 'pos', 'status' => 'approved', 'company_status' => 'active',
        ])->id;
    }

    private function customer(int $companyId, ?string $phone): PosCustomer
    {
        return PosCustomer::create(['company_id' => $companyId, 'name' => 'Same Name', 'phone' => $phone]);
    }

    public function test_normalized_match_guest_and_no_phone_profile_pass_without_mutation(): void
    {
        $companyId = $this->company('100000001');
        $customer = $this->customer($companyId, '0300-0000001');
        $withoutPhone = $this->customer($companyId, null);

        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $customer->id, '+92 300 0000001');
        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, null, '03000000002');
        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $withoutPhone->id, null);
        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $withoutPhone->id, '03000000002');

        $this->assertSame('0300-0000001', $customer->fresh()->phone);
        $this->assertNull($withoutPhone->fresh()->phone);
    }

    public function test_a_trusted_same_selection_survives_contact_correction_but_new_selection_is_checked(): void
    {
        $companyId = $this->company('100000001');
        $customer = $this->customer($companyId, '03000000001');
        $differentCustomer = $this->customer($companyId, '03000000002');
        $saved = (object) ['company_id' => $companyId, 'customer_id' => $customer->id, 'customer_phone' => '03000000003'];

        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $customer->id, $saved->customer_phone, $saved);
        $this->assertSame('03000000003', $saved->customer_phone);
        PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $differentCustomer->id, '03000000002', $saved);

        try {
            PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $differentCustomer->id, $saved->customer_phone, $saved);
            self::fail('An explicit different customer must not inherit the saved phone exception.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('customer_phone', $error->errors());
        }
    }

    public function test_foreign_customer_cannot_be_selected(): void
    {
        $companyId = $this->company('100000001');
        $otherCompanyId = $this->company('100000002');
        $foreign = $this->customer($otherCompanyId, '03000000001');
        $foreignSaved = (object) ['company_id' => $otherCompanyId, 'customer_id' => $foreign->id];

        try {
            PosCustomerPhoneIdentity::assertSelectionPhone($companyId, $foreign->id, $foreign->phone, $foreignSaved);
            self::fail('Foreign saved snapshots do not make the customer selectable.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('customer_id', $error->errors());
        }
    }
}
