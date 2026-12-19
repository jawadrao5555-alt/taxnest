<?php

namespace Tests\Unit;

use App\Services\TaxNestConnect\DeveloperInvoiceDiagnostic;
use Tests\TestCase;

final class ConnectDeveloperInvoiceDiagnosticTest extends TestCase
{
    public function test_diagnostics_are_opt_in_allowlisted_and_require_acceptance_evidence(): void
    {
        config(['taxnest-connect.ims_production_dispatch' => false]);
        $pending = ['status' => 'received', 'service' => 'fbr_pos', 'fiscal_number' => null];
        $this->assertSame($pending, DeveloperInvoiceDiagnostic::include($pending, false));
        $diagnostic = static fn (array $values): array => DeveloperInvoiceDiagnostic::include(array_replace(
            $pending, $values
        ), true)['diagnostic'];
        $this->assertSame('dispatch_paused', $diagnostic([])['reason']);
        $this->assertSame('taxnest', $diagnostic([])['source']);
        $this->assertSame('unknown', $diagnostic(['status' => 'unrecognized'])['source']);
        $this->assertSame('unknown', $diagnostic(['status' => 'ims_local_accepted'])['reason']);
        $this->assertSame('ims_local_only', $diagnostic(['status' => 'ims_local_accepted', 'fiscal_number' => 'SYNTHETIC'])['reason']);
        $this->assertSame('central_confirmed', $diagnostic([
            'status' => 'ims_local_accepted', 'fiscal_number' => 'SYNTHETIC', 'central_verification' => 'independently_reviewed',
        ])['reason']);
        $rejected = $diagnostic(['status' => 'ims_rejected', 'error' => 'Secret provider response']);
        $this->assertSame('ims_rejected', $rejected['reason']);
        $this->assertSame('local_ims', $rejected['source']);
        $this->assertSame('provider', $diagnostic(['status' => 'rejected', 'service' => 'fbr_di'])['source']);
        $this->assertSame('pending', $diagnostic(['status' => 'verification_pending'])['source']);
        $this->assertStringNotContainsString('Secret provider response', json_encode($rejected));
        $this->assertSame('outcome_unverified', $diagnostic(['status' => 'verification_pending'])['reason']);
    }
}
