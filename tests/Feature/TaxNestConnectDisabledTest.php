<?php

namespace Tests\Feature;

use Tests\TestCase;

final class TaxNestConnectDisabledTest extends TestCase
{
    public function test_disabled_intake_and_status_are_unavailable(): void
    {
        config(['taxnest-connect.enabled' => false]);
        $this->postJson('/api/connect/v1/invoices', [])->assertNotFound();
        $this->getJson('/api/connect/v1/invoices/11111111-1111-4111-8111-111111111111')->assertNotFound();
    }
}
