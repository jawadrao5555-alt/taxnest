<?php

namespace Tests\Feature;

use Tests\TestCase;

class PosImsCustomerReceiptStatusTest extends TestCase
{
    public function test_matching_ims_acknowledgement_is_fiscalized_on_the_customer_slip_without_a_central_claim(): void
    {
        $html = $this->renderFiscalSlip('IMS accepted · central unverified', '209999FLHV1234567');

        $this->assertStringContainsString('Fiscalized · IMS accepted', $html);
        $this->assertStringContainsString('209999FLHV1234567', $html);
        $this->assertStringContainsString('alt="FBR fiscal QR"', $html);
        $this->assertStringNotContainsString('central check pending', $html);
        $this->assertStringNotContainsString('Central Verified', $html);
    }

    public function test_missing_acknowledgement_does_not_print_a_fiscal_qr_or_claim_acceptance(): void
    {
        $html = $this->renderFiscalSlip('Queued for Agent', null);

        $this->assertStringContainsString('Queued for Agent', $html);
        $this->assertStringNotContainsString('alt="FBR fiscal QR"', $html);
        $this->assertStringNotContainsString('Fiscalized · IMS accepted', $html);
    }

    private function renderFiscalSlip(string $state, ?string $reference): string
    {
        return view('pos.receipts._dual-fiscal', [
            'transaction' => (object) ['pra_status' => null, 'pra_invoice_number' => null],
            'fiscalQrSize' => 72,
            'federalFiscal' => [
                'label' => 'FBR POS',
                'environment' => 'PRODUCTION',
                'state' => $state,
                'reference' => $reference,
            ],
        ])->render();
    }
}
