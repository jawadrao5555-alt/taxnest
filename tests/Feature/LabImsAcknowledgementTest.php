<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Services\LabImsAcknowledgement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LabImsAcknowledgementTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_projection_requires_a_scope_bound_agent_acknowledgement(): void
    {
        $company = Company::create(['name' => 'Synthetic Lab', 'ntn' => '9990051', 'product_type' => 'erps', 'health_org_type' => 'lab']);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic East', 'code' => 'QA-51', 'is_active' => true,
        ]);
        $reference = 'LAB-QA-INV-001';
        $bill = new FbrPosTransaction([
            'company_id' => $company->id, 'branch_id' => $branch, 'invoice_number' => $reference,
            'invoice_mode' => 'fbr', 'status' => 'completed', 'transaction_type' => 'sale', 'fbr_status' => 'pending',
        ]);
        $bill->forceFill([
            'fbr_requested_environment_snapshot' => 'sandbox', 'fbr_identity_captured_at' => now(),
            'fbr_pos_id_snapshot' => '999999', 'fbr_device_uid_snapshot' => 'qa-ims-fake-device',
        ])->save();
        $svc = app(LabImsAcknowledgement::class);
        $read = fn () => $svc->lookup($company->id, $branch, $bill->id, $reference, 'sandbox');
        $this->assertNull($read()['qr_payload']);
        $bill->update(['fbr_status' => 'verification_pending']);
        $this->assertSame('verification_pending', $read()['status']);
        $this->assertNull($read()['fiscal_number']);

        $evidence = app(FbrPosSubmissionEvidenceService::class);
        $evidence->recordDispatch($company, $bill, '1.13.42', 'qa-ims-fake-device', 'synthetic-claim');
        $bill->update(['fbr_status' => 'submitted', 'fbr_invoice_number' => 'SYNTHETIC-IMS-51', 'fbr_response_code' => '100']);
        $this->assertNull($read()['qr_payload']);
        $evidence->recordResult($company, $bill, ['Code' => '100'], '100', 'MISATTRIBUTED-51', 'local_accepted');
        $this->assertNull($read()['qr_payload']);
        $evidence->recordResult($company, $bill, ['Code' => '100'], '100', 'SYNTHETIC-IMS-51', 'local_accepted');

        $this->assertSame([
            'status' => 'ims_local_accepted', 'fiscal_number' => 'SYNTHETIC-IMS-51',
            'qr_payload' => 'SYNTHETIC-IMS-51', 'central_verification' => 'unknown',
        ], $read());
        $this->assertNull($svc->lookup($company->id + 1, $branch, $bill->id, $reference, 'sandbox')['fiscal_number']);
        $this->assertNull($svc->lookup($company->id, $branch + 1, $bill->id, $reference, 'sandbox')['fiscal_number']);
        $this->assertNull($svc->lookup($company->id, $branch, $bill->id, 'OTHER-REFERENCE', 'sandbox')['fiscal_number']);
        $this->assertNull($svc->lookup($company->id, $branch, $bill->id, $reference, 'production')['fiscal_number']);
        DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('transaction_id', $bill->id)->update(['device_uid' => 'another-qa-device']);
        $this->assertNull($read()['fiscal_number']);
    }
}
