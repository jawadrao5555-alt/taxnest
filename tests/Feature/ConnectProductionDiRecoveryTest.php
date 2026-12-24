<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FbrLog;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\FbrService;
use App\Services\IntegrityHashService;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativeDiSandboxBinding;
use App\Services\TaxNestConnect\ProductionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ConnectProductionDiRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/connect/v1/production/fbr_di';

    public function test_current_key_recovers_only_its_verified_original_without_network_or_ledger_writes(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $company = Company::create([
            'name' => 'Synthetic DI seller', 'ntn' => '4000093', 'product_type' => 'di', 'province' => 'Punjab',
            'address' => 'Synthetic address', 'status' => 'approved', 'company_status' => 'active',
        ]);
        $company->forceFill(['fbr_environment' => 'production'])->save();
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Original branch', 'is_active' => true]);
        $other = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Unrelated branch', 'is_active' => true]);
        $token = 'tn_live_'.str_repeat('a', 64);
        $otherToken = 'tn_live_'.str_repeat('b', 64);
        foreach ([$branch => $token, $other => $otherToken] as $scope => $key) {
            DB::table('connect_api_grants')->insert(ProductionGrant::scope($company->id, $scope)
                + ['token_hash' => hash('sha256', $key), 'generation' => 1]);
        }
        $id = 'QA-ORIGINAL';
        $identity = new InvoiceIdentity($company->id, $branch, 'production', 'fbr_di', $id);
        $inbox = app(InvoiceInbox::class)->receive($identity, ['external_invoice_id' => $id, 'amount' => '1.00'], true);

        $headers = ['Authorization' => 'Bearer '.$token, 'X-Connect-External-Invoice-Id' => $id];
        $url = self::API.'/invoices/recovery';
        $this->getJson($url, $headers)->assertNotFound();
        config(['connect-developer.production_management' => true]);
        $this->getJson(self::API.'/capabilities', $headers)->assertOk()->assertJsonPath('dispatch_enabled', false);
        $this->getJson($url, array_replace($headers, ['Authorization' => 'Bearer '.$otherToken]))->assertNotFound();
        $this->getJson($url, array_replace($headers, ['Authorization' => 'Bearer tn_sandbox_'.str_repeat('a', 64)]))->assertUnauthorized();
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('status', 'verification_pending')->assertJsonMissingPath('diagnostic');
        $withDiagnostic = $headers + ['X-Connect-Diagnostics' => '1'];
        $this->getJson($url, $withDiagnostic)->assertOk()->assertJsonPath('diagnostic.reason', 'outcome_unverified');
        $this->getJson($url, array_replace($withDiagnostic, ['Authorization' => 'Bearer '.$otherToken]))
            ->assertNotFound()->assertJsonMissingPath('diagnostic');
        $this->postJson($url, [], $headers)->assertStatus(405);

        $native = Invoice::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branch, 'invoice_number' => 'NATIVE-ORIGINAL',
            'buyer_name' => 'Synthetic buyer', 'total_amount' => 1, 'source' => NativeDiSandboxBinding::SOURCE,
            'client_reference' => NativeDiSandboxBinding::nativeReference($identity),
            'di_api_request_hash' => $inbox->payload_hash, 'submitted_at' => now(),
            'fiscal_submission_environment' => 'production',
        ]);
        $native->items()->create([
            'hs_code' => '1234.5678', 'schedule_type' => 'standard', 'description' => 'Synthetic item',
            'quantity' => 1, 'price' => 1, 'tax' => 0, 'tax_rate' => 0, 'default_uom' => 'Numbers, pieces, units',
        ]);
        DB::table('connect_di_links')->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $native->id, 'created_at' => now()]);
        $native->refresh()->load('items');
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $wire = app(FbrService::class)->buildPayload($native, true);
        $native->fiscal_payload_hash = hash('sha256', json_encode($wire, $flags | JSON_PRESERVE_ZERO_FRACTION));
        $number = 'QA-FBR-016054';
        DiFiscalSubmissionState::accepted($native, $number, 'production', 'fbr_authoritative_acknowledgement');
        $native->integrity_hash = IntegrityHashService::generate($native);
        $native->saveQuietly();
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('fiscal_number', null);

        FbrLog::create([
            'invoice_id' => $native->id, 'status' => 'success', 'environment_used' => 'production',
            'request_payload' => json_encode(['redacted' => true, 'payload_sha256' => hash('sha256', json_encode($wire, $flags))]),
            'response_payload' => json_encode(['redacted' => true, 'invoiceNumber' => $number, 'response_sha256' => hash('sha256', 'synthetic reply')]),
        ]);
        // GET must preserve the saved original and billing evidence, including existing rows.
        $saved = \Tests\Support\ConnectRecoverySnapshot::capture();
        $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('status', 'accepted')->assertJsonPath('fiscal_number', $number)->assertJsonPath('qr_payload', $number)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee('Synthetic buyer');
        $this->assertSame($saved, \Tests\Support\ConnectRecoverySnapshot::capture());
        $this->assertDatabaseCount('connect_accepted_usage', 0);

        $rotated = 'tn_live_'.str_repeat('c', 64);
        DB::table('connect_api_grants')->where(ProductionGrant::scope($company->id, $branch))
            ->update(['token_hash' => hash('sha256', $rotated), 'generation' => 2]);
        $this->getJson($url, $headers)->assertUnauthorized();
        $this->getJson($url, array_replace($headers, ['Authorization' => 'Bearer '.$rotated]))
            ->assertOk()->assertJsonPath('fiscal_number', $number);
        Http::assertNothingSent();
    }
}
