<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Models\PricingPlan;
use App\Models\Subscription;
use App\Services\FbrProspectiveQuotaRetention;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class TaxNestConnectPilotTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/connect/v1/invoices';

    private bool $universal = false;

    public static function invoiceSchemas(): array
    {
        return ['legacy Lab vendor' => [false], 'universal IMS' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invoiceSchemas')]
    public function test_synthetic_pilot_replay_claim_timeout_and_acknowledgement(bool $universal): void
    {
        $this->exercisePilot($universal);
    }

    public function test_saved_native_original_blocks_connect_cutover_without_resending(): void
    {
        $this->exercisePilot(false, true);
    }

    private function exercisePilot(bool $universal, bool $nativeCutover = false): void
    {
        $this->universal = $universal;
        Http::fake();
        $this->withoutVite();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-30T00:05:00+05:00'));
        $environment = 'sandbox';

        $device = 'synthetic-device-452';
        $agentSecret = 'synthetic-agent-key-452-not-live';
        $company = Company::create([
            'name' => 'Synthetic Vendor Lab', 'ntn' => '9990452', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'health_modules' => json_encode(['lab', 'accounts']),
            'print_paper_size' => $environment === 'sandbox' ? 'thermal58' : 'thermal',
            'company_status' => 'active', 'fbr_pos_enabled' => true, 'fbr_reporting_enabled' => true,
            'fbr_connection_mode' => 'fiscal_device', 'fbr_pos_environment' => $environment, 'agent_enabled' => true,
        ]);
        $plan = PricingPlan::create([
            'name' => 'Synthetic Lab IMS plan', 'product_type' => 'erps', 'erps_vertical' => 'health',
            'price' => 50000, 'invoice_limit' => -1, 'health_modules' => json_encode(['lab', 'accounts']),
        ]);
        Subscription::create([
            'company_id' => $company->id, 'pricing_plan_id' => $plan->id, 'active' => true,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic Branch', 'code' => 'QA452', 'is_active' => true,
        ]);
        DB::table('companies')->where('id', $company->id)->update([
            'invoice_limit_override' => 2,
            'agent_api_key' => $agentSecret, 'agent_api_key_hash' => hash('sha256', $agentSecret),
        ]);
        DB::table('lab_ims_onboarding_requests')->insert(['company_id' => $company->id, 'branch_id' => $branch, 'setup_case' => 'SYNTHETIC-TRACKER', 'authorized_environment' => $environment]);
        DB::table('fbr_pos_identities')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0, 'pos_id' => '999999', 'device_uid' => $device,
        ]);
        $owner = AdminUser::create(['name' => 'Test Owner', 'email' => 'qa-fiscal-452@example.test', 'password' => 'synthetic-only', 'role' => 'super_admin']);
        DB::table('pos_agent_devices')->insert(['company_id' => $company->id, 'device_uid' => $device]);
        DB::table('reviewed_device_proofs')->insert([
            'company_id' => $company->id, 'device_uid' => $device, 'pos_id' => '999999', 'environment' => $environment,
            'action' => 'approve', 'actor_id' => $owner->id, 'evidence_reference' => 'QA ONLY',
            'evidence_sha256' => str_repeat('a', 64), 'review_note' => 'Synthetic route test only.', 'created_at' => now(),
        ]);
        $this->actingAs($owner, 'admin');
        $regularSale = FbrPosTransaction::create([
            'company_id' => $company->id, 'branch_id' => $branch, 'invoice_number' => 'QA-REGULAR-452',
            'invoice_mode' => 'local', 'status' => 'completed', 'transaction_type' => 'sale',
            'fbr_status' => 'local', 'payment_method' => 'cash', 'subtotal' => 100, 'tax_amount' => 0,
            'total_amount' => 100, 'cash_received' => 100,
        ]);
        $this->assertOrdinaryPosQuotaLeavesOneSlot($company);

        config([
            'taxnest-connect.enabled' => true,
            'taxnest-connect.lab_ims_pilot' => true,
            'lab-ims.sandbox_enabled' => true,
            'lab-ims-vendor.fiscal.sandbox_enabled' => false,
            'taxnest-connect.lab_service_maps' => [$company->id => [$branch => [
                'QA-SVC' => ['pct' => '12345678', 'rate' => '16.00', 'name' => 'Test Service'],
            ]]],
        ]);
        $grantUrl = "/admin/companies/{$company->id}/branches/{$branch}/connect/sandbox/credential/";
        $token = $this->postJson($grantUrl.'issue')->assertOk()->json('token');
        $vendor = ['Authorization' => 'Bearer '.$token];
        $agent = ['Authorization' => 'Bearer '.$agentSecret];

        if ($nativeCutover) {
            $invoice = $this->invoice();
            $this->getJson('/api/connect/v1/capabilities', $vendor)->assertOk()->assertJsonPath('ims_submission_supported', true);
            config([
                'lab-ims-vendor.fiscal.sandbox_enabled' => true,
                'lab-ims-vendor.fiscal.service_maps' => ['sandbox' => [$company->id => [$branch => [
                    'QA-SVC' => ['pct' => '12345678', 'rate' => '16.00', 'name' => 'Test Service'],
                ]]]],
            ]);
            $native = app(\App\Services\LabIms\VendorFiscal::class);
            $nativeToken = $native->credential($company->id, $branch, 'sandbox', 'issue');
            self::assertIsString($nativeToken);
            [$original, $created] = $native->submit($nativeToken, $invoice);
            self::assertTrue($created);
            self::assertNull($original['fiscal_number']);
            self::assertNull($original['qr_payload']);
            config(['lab-ims-vendor.fiscal.sandbox_enabled' => false]);
            $before = $this->fiscalState();
            $this->getJson('/api/connect/v1/capabilities', $vendor)->assertOk()->assertJsonPath('ims_submission_supported', false);
            $this->postJson(self::API, $invoice, $vendor)->assertConflict();
            $this->postJson(self::API, [...$invoice, 'payment_method' => 'card'], $vendor)->assertConflict();
            $this->getJson('/api/connect/v1/invoices/recovery', $vendor + ['X-Connect-External-Invoice-Id' => $invoice['external_invoice_id']])->assertNotFound();
            self::assertSame($original, $native->lookup($nativeToken, $original['reference']));
            self::assertSame($before, $this->fiscalState());
            $this->assertDatabaseCount('lab_ims_fiscal_vendor_invoices', 1);
            $this->assertDatabaseCount('connect_invoice_inbox', 0);
            Http::assertNothingSent();

            return;
        }

        $this->postJson(self::API, $this->invoice(), ['Authorization' => 'Bearer invalid'])->assertUnauthorized();

        if ($universal) {
            $invoice = $this->invoice();
            $explicit = $vendor + ['X-Connect-Mode' => 'ims-submit', 'X-Connect-Device-Uid' => $device, 'X-Connect-Company-Id' => (string) $company->id];
            $this->postJson(self::API, $invoice, $vendor + ['X-Connect-Mode' => 'ims-submit'])->assertConflict();
            $this->postJson(self::API, $invoice, array_replace($explicit, ['X-Connect-Device-Uid' => 'other-counter']))->assertConflict();
            $this->getJson('/api/connect/v1/capabilities', $vendor)->assertOk()->assertJsonPath('ims_submission_supported', true);
            $this->postJson(self::API, ['external_invoice_id' => 'NO-SCHEMA'], $explicit)->assertUnprocessable();
            foreach ([
                ['item_type' => 'goods'],
                ['item_code' => 'QA-UNAPPROVED'],
                ['pct_code' => '11111111'],
            ] as $badLine) {
                $invalid = $invoice;
                $invalid['lines'][0] = array_replace($invalid['lines'][0], $badLine);
                $this->postJson(self::API, $invalid, $vendor)->assertUnprocessable();
            }
            $this->postJson(self::API, [...$invoice, 'received_amount' => '100.00'], $vendor)->assertUnprocessable();
            config(['taxnest-connect.lab_ims_pilot' => false]);
            $this->postJson(self::API, $invoice, $vendor)->assertUnprocessable();
            $this->postJson(self::API, $invoice, $explicit)->assertConflict();
            $this->getJson('/api/connect/v1/capabilities', $vendor)->assertOk()->assertJsonPath('ims_submission_supported', false);
            config(['taxnest-connect.lab_ims_pilot' => true]);
            $this->assertDatabaseCount('connect_invoice_inbox', 0);
            $this->assertDatabaseCount('connect_ims_links', 0);
            $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
        }

        $reference = $this->postJson(self::API, $this->invoice(), $universal ? $explicit : $vendor)->assertStatus(202)
            ->assertJsonPath('status', 'pending')->assertJsonPath('reported', false)
            ->assertJsonPath('fiscal_number', null)->json('reference');
        $this->postJson(self::API, $this->invoice(), $vendor)->assertStatus(202)->assertJsonPath('reference', $reference);
        $this->postJson(self::API, [...$this->invoice(), 'payment_method' => 'card'], $vendor)->assertConflict();
        $this->assertDatabaseCount('connect_invoice_inbox', 1);
        $this->assertDatabaseCount('connect_ims_links', 1);
        $this->assertDatabaseCount('fbr_pos_transactions', 2);

        $this->assertOrdinaryPosQuotaLeavesOneSlot($company);

        $from = now()->startOfMonth();
        $this->assertSame(2, DB::table('fbr_pos_transactions')->where('company_id', $company->id)
            ->where('status', 'completed')->where('transaction_type', 'sale')
            ->whereBetween('created_at', [$from, now()->endOfMonth()])->count());
        try {
            DB::transaction(function () use ($company, $from): void {
                Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                FbrProspectiveQuotaRetention::assertCapacity($company->id, ['from' => $from, 'limit' => 1]);
            });
            $this->fail('The ordinary POS sale must still consume its quota slot.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('subscription', $error->errors());
        }

        $rotated = $this->postJson($grantUrl.'rotate')->assertOk()->json('token');
        $this->getJson(self::API.'/'.$reference, $vendor)->assertUnauthorized();
        $vendor = ['Authorization' => 'Bearer '.$rotated];
        $this->getJson(self::API.'/'.$reference, $vendor)->assertOk();
        $pollUrl = '/api/agent/pending-invoices?device_uid='.$device;
        $connectLink = DB::table('connect_ims_links')->where('reference', $reference)->first();
        $dispatchLink = DB::table('lab_ims_dispatch_links')->where('id', $connectLink->dispatch_link_id);
        $this->assertSame('connect', $dispatchLink->value('source'));
        // Both the current origin and earlier correlated draft mirrors must pause.
        // The Lab branch itself stays authorized and the Agent has not claimed yet.
        foreach (['connect', 'vendor'] as $origin) {
            (clone $dispatchLink)->update(['source' => $origin]);
            foreach (['taxnest-connect.lab_ims_pilot', 'taxnest-connect.enabled'] as $switch) {
                config([$switch => false]);
                $beforePause = $this->fiscalState();
                $this->getJson($pollUrl, $agent)->assertOk()->assertJsonPath('count', 0);
                $this->assertSame($beforePause, $this->fiscalState());
                $this->assertDatabaseMissing('fbr_pos_submission_evidence', [
                    'transaction_id' => $connectLink->transaction_id,
                ]);
                config([$switch => true]);
            }
        }
        $dispatchLink->update(['source' => 'connect']);
        $poll = $this->getJson($pollUrl, $agent)->assertOk()->assertJsonPath('count', 1);
        $mirror = FbrPosTransaction::findOrFail($connectLink->transaction_id);
        $this->assertSame('2026-11-29 23:55:00', $mirror->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-29', (string) $mirror->business_date);
        $this->assertSame('2026-11-29 23:55:00', $poll->json('invoices.0.payload.DateTime'));
        $this->assertSame($connectLink->mirror_invoice_number, $poll->json('invoices.0.payload.USIN'));
        $this->assertNotSame($this->invoice()['external_invoice_id'], $poll->json('invoices.0.payload.USIN'));
        $this->assertEquals(100, $poll->json('invoices.0.payload.TotalSaleValue'));
        $this->assertEquals(10, $poll->json('invoices.0.payload.Items.0.Discount'));
        $this->assertEquals(0, $poll->json('invoices.0.payload.Discount'));
        config(['taxnest-connect.lab_ims_pilot' => false]);

        if ($universal) {
            $payload = $poll->json('invoices.0.payload');
            $this->assertEquals(116, $payload['TotalBillAmount']);
            $this->assertEquals(16, $payload['Items'][0]['TaxCharged']);
            $this->assertSame('12345678', $payload['Items'][0]['PCTCode']);
            $this->assertSame('Test Service', $payload['Items'][0]['ItemName']);
        }
        $callback = [
            'transaction_id' => $poll->json('invoices.0.transaction_id'),
            'device_uid' => $device,
            'submission_claim' => $poll->json('invoices.0.submission_claim'),
        ];
        $callbackUrl = '/api/agent/submit-result';
        $this->postJson($callbackUrl, $callback + ['success' => false, 'outcome_unknown' => true, 'error' => 'Synthetic timeout'], $agent)
            ->assertOk()->assertJsonPath('verification_pending', true);
        $this->getJson(self::API.'/'.$reference, $vendor)->assertOk()->assertJsonPath('status', 'verification_pending')
            ->assertJsonPath('qr_payload', null);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);
        $number = '9999992611301234564520';
        $this->postJson($callbackUrl, $callback + ['success' => true, 'pra_invoice_number' => $number,
            'response' => ['Code' => '100', 'InvoiceNumber' => $number]], $agent)->assertOk();
        config(['taxnest-connect.lab_ims_pilot' => true]);
        $this->assertOrdinaryPosQuotaLeavesOneSlot($company);
        $this->assertDatabaseHas('fbr_pos_transactions', ['id' => $regularSale->id, 'fbr_status' => 'local']);
        $this->assertDatabaseHas('connect_invoice_inbox', ['reference' => $reference, 'status' => 'queued']);
        $ops = app(\App\Services\LiveOps\ConnectInboxDiagnostics::class)->read($company->id, $branch, now(), now());
        $ims = collect($ops['routes'])->first(fn ($row) => $row['service'] === 'IMS' && $row['environment'] === 'sandbox');
        self::assertSame(['local_accepted' => 1, 'local_rejected' => 0, 'unverified' => 0], $ims['connect_lab_proof']);
        self::assertSame(0, $ops['native_lab_proof']['sandbox']['local_accepted']);
        self::assertStringNotContainsString($number, json_encode($ops, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($reference, json_encode($ops, JSON_THROW_ON_ERROR));
        $receiptUrl = self::API.'/'.$reference;
        $recoveryUrl = self::API.'/recovery';
        $recoveryHeader = ['X-Connect-External-Invoice-Id' => $this->invoice()['external_invoice_id']];
        $receipt = [
            'reference' => $reference, 'environment' => 'sandbox', 'service' => 'fbr_pos',
            'status' => 'ims_local_accepted', 'fiscal_number' => $number, 'qr_payload' => $number,
            'central_verification' => 'unknown', 'reported' => false,
        ];
        // Repeated print lookups may return only the stable public receipt projection.
        // They never queue the Agent or expose internal ids, source payload or device details.
        foreach ([1, 2] as $read) {
            $result = $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson($receipt);
            self::assertStringContainsString('no-store', $result->headers->get('Cache-Control', ''));
        }
        $otherBranch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Other synthetic branch', 'code' => 'QA452B', 'is_active' => true,
        ]);
        $otherToken = $this->postJson("/admin/companies/{$company->id}/branches/{$otherBranch}/connect/sandbox/credential/issue")
            ->assertOk()->json('token');
        $this->getJson($receiptUrl, ['Authorization' => 'Bearer '.$otherToken])->assertNotFound();

        $capabilitiesUrl = '/api/connect/v1/capabilities';
        $expectedContract = [
            'local_acknowledgement' => [
                'status' => $receipt['status'],
                'may_expose_saved_fiscal_number_and_qr' => true,
                'implies_central_reporting' => false,
            ],
            'uncertain_result' => [
                'status' => 'verification_pending',
                'recovery_method' => 'GET',
                'recovery_path' => $recoveryUrl,
                'external_id_header' => array_key_first($recoveryHeader),
                'automatic_resubmission' => false,
            ],
            'sandbox_commercial_metering_eligible' => false,
        ];
        $this->getJson($capabilitiesUrl)->assertUnauthorized()->assertJsonMissingPath('receipt_status_contract');
        $beforeCapabilities = $this->fiscalState();
        $capabilities = $this->getJson($capabilitiesUrl, $vendor)->assertOk()
            ->assertJsonPath('external_invoice_recovery_supported', true)
            ->assertJsonPath('fiscal_dispatch', 'potentially_enabled');
        self::assertSame($expectedContract, $capabilities->json('receipt_status_contract'));
        self::assertStringContainsString('no-store', $capabilities->headers->get('Cache-Control', ''));
        $this->assertSame($beforeCapabilities, $this->fiscalState());
        $this->getJson($recoveryUrl)->assertUnauthorized();
        $this->getJson($recoveryUrl, $vendor)->assertUnprocessable();
        $this->getJson($recoveryUrl, $vendor + ['X-Connect-External-Invoice-Id' => 'QA-452-001, QA-452-002'])
            ->assertUnprocessable();
        $unknown = $this->getJson($recoveryUrl, $vendor + ['X-Connect-External-Invoice-Id' => 'QA-452-UNKNOWN'])
            ->assertNotFound();
        $foreign = $this->getJson($recoveryUrl, ['Authorization' => 'Bearer '.$otherToken] + $recoveryHeader)
            ->assertNotFound()->assertExactJson($unknown->json());
        self::assertStringContainsString('no-store', $foreign->headers->get('Cache-Control', ''));
        $beforeRecovery = $this->fiscalState();
        for ($read = 0; $read < 2; $read++) {
            $result = $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($receipt);
            self::assertStringContainsString('no-store', $result->headers->get('Cache-Control', ''));
        }
        $this->assertSame($beforeRecovery, $this->fiscalState());

        // A stored Code 100 and matching hash still cannot turn an echoed nonfiscal ID into a QR.
        $uncertainOriginal = array_replace($receipt, [
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ]);
        $mirrorRow = DB::table('fbr_pos_transactions')->where('id', $connectLink->transaction_id);
        $nativeEvidence = DB::table('fbr_pos_submission_evidence')->where('transaction_id', $connectLink->transaction_id);
        foreach ([$this->invoice()['external_invoice_id'], $connectLink->mirror_invoice_number, $reference,
            (string) $mirror->fbr_pos_id_snapshot] as $echo) {
            $mirrorRow->update(['fbr_invoice_number' => $echo]);
            $nativeEvidence->update(['fiscal_number_fingerprint' => hash('sha256', $echo)]);
            $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($uncertainOriginal);
        }
        $mirrorRow->update(['fbr_invoice_number' => $number]);
        $nativeEvidence->update(['fiscal_number_fingerprint' => hash('sha256', $number)]);
        $otherTransaction = DB::table('fbr_pos_transactions')->where('id', $regularSale->id);
        $otherBefore = (array) $otherTransaction->first(['fbr_invoice_number', 'fbr_pos_id_snapshot', 'fbr_requested_environment_snapshot']);
        $otherTransaction->update(['fbr_invoice_number' => $number, 'fbr_pos_id_snapshot' => $mirror->fbr_pos_id_snapshot,
            'fbr_requested_environment_snapshot' => 'sandbox']);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($uncertainOriginal);
        $otherTransaction->update(['fbr_requested_environment_snapshot' => 'production']);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($receipt);
        $otherTransaction->update($otherBefore);
        $originalRoute = DB::table('lab_ims_dispatch_links')->where('id', $connectLink->dispatch_link_id);
        $originalRoute->update(['device_uid' => 'synthetic-reassigned-device']);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($uncertainOriginal);
        $originalRoute->update(['device_uid' => $device]);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($receipt);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);

        // A malformed correlation must never release otherwise valid fiscal evidence.
        $correlation = static fn () => DB::table('connect_ims_links')->where('reference', $reference);
        $savedLink = (array) $correlation()->first();
        $digest = $savedLink['frozen_digest'];
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $digest);
        self::assertSame(1, $correlation()->delete());
        $uncertain = array_replace($receipt, [
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ]);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($uncertain);
        $this->postJson(self::API, $this->invoice(), $vendor)->assertStatus(202)->assertExactJson($uncertain);
        $this->assertDatabaseCount('connect_ims_links', 0);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);
        // Restoring a stale inbox snapshot and losing BOTH correlations must
        // never authorize a second native mirror or provider attempt.
        $nativeRow = (array) DB::table('lab_ims_dispatch_links')->find($savedLink['dispatch_link_id']);
        self::assertArrayHasKey('company_id', $nativeRow);
        DB::table('lab_ims_dispatch_links')->where('id', $nativeRow['id'])->delete();
        $stale = DB::table('connect_invoice_inbox')->where('reference', $reference);
        $stale->update(['status' => 'received']);
        $this->postJson(self::API, $this->invoice(), $universal ? array_replace($explicit, $vendor) : $vendor)
            ->assertStatus(202)->assertExactJson($uncertain);
        $this->assertDatabaseCount('connect_ims_links', 0);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 2);
        $this->getJson($pollUrl, $agent)->assertOk()->assertJsonPath('count', 0);
        $stale->update(['status' => 'queued']);
        DB::table('lab_ims_dispatch_links')->insert($nativeRow);
        DB::table('connect_ims_links')->insert($savedLink);
        self::assertSame($digest, $correlation()->value('frozen_digest'));
        self::assertSame(1, $correlation()->update(['frozen_digest' => str_repeat('0', 64)]));
        $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson(array_replace($receipt, [
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ]));
        self::assertSame(1, $correlation()->update(['frozen_digest' => $digest]));
        self::assertSame($digest, $correlation()->value('frozen_digest'));
        $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson($receipt);
        // Correlation alone is not enough: the original intake must have authorized dispatch.
        $inbox = DB::table('connect_invoice_inbox')->where('reference', $reference);
        $inbox->update(['dispatch_intended' => false]);
        $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson(array_replace($receipt, [
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ]));
        $inbox->update(['dispatch_intended' => true]);
        // Missing/tampered source proof must withhold receipt marks, even with
        // intact Agent evidence. Restore the original and demonstrate read-only recovery.
        $source = (array) (clone $inbox)->first();
        foreach (['payload_hash', 'identity_hash', 'payload_encrypted'] as $field) {
            $inbox->update([$field => str_repeat('0', 64)]);
            $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson($uncertain);
            $inbox->update([$field => $source[$field]]);
        }
        $state = $this->fiscalState();
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($receipt);
        self::assertSame($state, $this->fiscalState());
        config(['taxnest-connect.lab_ims_pilot' => false]);
        $capabilities = $this->getJson($capabilitiesUrl, $vendor)->assertOk()->assertJsonPath('fiscal_dispatch', 'off');
        self::assertSame($expectedContract, $capabilities->json('receipt_status_contract'));
        $this->getJson($receiptUrl, $vendor)->assertOk()->assertExactJson($receipt);
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertOk()->assertExactJson($receipt);
        $this->getJson($pollUrl, $agent)->assertJsonPath('count', 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 1);
        $this->assertDatabaseCount('connect_ims_links', 1);
        $this->assertDatabaseCount('lab_ims_fiscal_vendor_invoices', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 2);
        // The Lab owner can read the same original through the protected
        // portal, even while dispatch is paused, without a vendor credential.
        if ($universal) {
            config(['connect-developer.preview' => true, 'taxnest-connect.enabled' => false]);
            $ownerUser = \App\Models\User::create(['name' => 'Synthetic Lab owner', 'email' => 'qa-portal-525@example.test',
                'password' => 'fictional', 'company_id' => $company->id, 'health_role' => 'health_owner', 'is_active' => true]);
            $this->actingAs($ownerUser, 'health')->withSession([\App\Services\BranchContextService::SESSION_KEY => $branch]);
            \App\Support\QrImage::fake();
            try {
                $this->post('/connect/developer/lab-sandbox/original', [
                    'selected_branch' => (string)$branch, 'external_invoice_id' => $this->invoice()['external_invoice_id'],
                ])->assertOk()->assertSee($number)->assertSee('Central verification unconfirmed')->assertDontSee($rotated)
                    ->assertSee('Saved sandbox fiscal QR');
                self::assertSame([$number], \App\Support\QrImage::recorded());
            } finally {
                \App\Support\QrImage::resetFake();
            }
            config(['taxnest-connect.enabled' => true]);
            $this->actingAs($owner, 'admin');
        }
        $this->postJson($grantUrl.'revoke')->assertOk();
        $this->getJson(self::API.'/'.$reference, $vendor)->assertUnauthorized();
        $this->getJson($recoveryUrl, $vendor + $recoveryHeader)->assertUnauthorized();
        $this->getJson($capabilitiesUrl, $vendor)->assertUnauthorized()->assertJsonMissingPath('receipt_status_contract');
        Http::assertNothingSent();
    }

    private function assertOrdinaryPosQuotaLeavesOneSlot(Company $company): void
    {
        $this->assertSame(['allowed' => true, 'remaining' => 1], PlanLimitService::canCreateFbrPosBill($company->id));
        DB::transaction(function () use ($company): void {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            FbrProspectiveQuotaRetention::assertCapacity($company->id, ['from' => now()->startOfMonth(), 'limit' => 2]);
        });
    }

    private function fiscalState(): array
    {
        return array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)->all(),
            ['connect_invoice_inbox', 'connect_ims_links', 'lab_ims_dispatch_links', 'fbr_pos_transactions']);
    }

    private function invoice(): array
    {
        $invoice = [
            'external_invoice_id' => 'QA-452-001',
            'issued_at' => '2026-11-29T18:55:00+00:00',
            'currency' => 'PKR',
            'lines' => [['service_code' => 'QA-SVC', 'quantity' => '1.000', 'unit_price' => '110.00',
                'discount_amount' => '10.00', 'tax_amount' => '16.00', 'line_total' => '116.00']],
            'subtotal' => '110.00', 'discount_amount' => '10.00', 'tax_amount' => '16.00',
            'invoice_total' => '116.00', 'received_amount' => '116.00', 'payment_method' => 'cash',
        ];
        if ($this->universal) {
            $invoice['schema_version'] = 'connect-ims-v1';
            unset($invoice['lines'][0]['service_code']);
            $invoice['lines'][0] += ['item_code' => 'QA-SVC', 'item_type' => 'service',
                'item_name' => 'Vendor label not a fiscal classification', 'tax_rate' => '16.00'];
        }

        return $invoice;
    }
}
