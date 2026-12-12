<?php

namespace Tests\Feature;

use App\Models\FbrPosTransaction;
use App\Services\CollectionFbrSubmission;
use App\Services\FbrPosAgentClaim;
use App\Services\FbrPosIdentity;
use App\Services\FbrPosOwnerReconciliation;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Services\TaxNestConnect\NativeCollectionBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\BuildsConnectNativeCollections;
use Tests\TestCase;

/** All authority and device responses here are synthetic; no provider/device is contacted. */
final class ConnectNativeCollectionAgentTest extends TestCase
{
    use RefreshDatabase, BuildsConnectNativeCollections;

    public static function purposes(): array
    {
        return [[NativeCollectionBinding::SCHOOL], [NativeCollectionBinding::HOSPITAL]];
    }

    private function payment(string $purpose): array
    {
        $f = $this->fixture($purpose);
        $input = array_replace($this->reserveInput($purpose), ['external_invoice_id' => '765432EXT0000155']);
        $binding = $this->postJson('/api/connect/v1/native-payment-bindings', $input, $f['vendor'])
            ->assertOk()->json('binding_reference');
        $this->postNative($f, $this->nativeForm($purpose, $f['branch'], $input, $binding))->assertOk();
        $bill = FbrPosTransaction::sole();
        $record = DB::table('connect_invoice_inbox')->sole();
        $f['headers'] = $f['vendor'] + ['X-Connect-External-Invoice-Id' => $input['external_invoice_id'],
            'X-Connect-Company-Id' => (string) $f['company']->id, 'X-Connect-Device-Uid' => $f['device']];
        return [$f, $bill, $record, $binding];
    }

    #[DataProvider('purposes')]
    public function test_one_dispatch_recovers_only_an_explicit_original_callback_after_flags_off(string $purpose): void
    {
        [$f, $bill, $record, $binding] = $this->payment($purpose);
        $nativeTable = $purpose === NativeCollectionBinding::SCHOOL ? 'school_fee_receipts' : 'hospital_payments';
        $sourceDate = DB::table($nativeTable)->where('fbr_pos_transaction_id', $bill->id)->value('collected_at');
        $this->assertNotNull($sourceDate);
        $this->travel(5)->seconds();
        $poll = '/api/agent/pending-invoices?device_uid='.$f['device'];
        $resultPath = '/api/agent/submit-result';
        $read = '/api/connect/v1/invoices/recovery';
        $evidence = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('transaction_id', $bill->id);
        $table = $purpose === NativeCollectionBinding::SCHOOL ? 'school_fee_receipts' : 'hospital_payments';
        $source = DB::table($table)->where('connect_collection_intent_id', $binding);
        $number = '7654322612041234567890';
        $ack = ['success' => true, 'requested_environment' => 'test', 'pra_invoice_number' => $number,
            'response' => ['Code' => 100, 'InvoiceNumber' => $number, 'Message' => 'PRIVATE-ECHO-MUST-NOT-BE-SAVED']];

        $this->assertFalse(CollectionFbrSubmission::canSubmit($bill));
        $this->assertNull(FbrPosAgentClaim::acquire($bill, $f['device']));
        $this->assertFalse(FbrPosAgentClaim::prepareRetry($bill));
        $this->getJson('/api/agent/pending-invoices?device_uid=other', $f['agent'])->assertOk()->assertJsonPath('count', 0);
        config(['taxnest-connect-native-collection.enabled' => false]);
        $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        config(['taxnest-connect-native-collection.enabled' => true]);
        $this->getJson($poll, $f['vendor'])->assertUnauthorized();
        $this->postJson($resultPath, ['transaction_id' => $bill->id, 'device_uid' => $f['device'],
            'submission_claim' => str_repeat('c', 64)] + $ack, $f['agent'])->assertConflict();
        $pollResult = $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('invoices.0.transaction_id', $bill->id)->assertJsonPath('invoices.0.requested_environment', 'sandbox')
            ->assertJsonPath('invoices.0.payload.Items.0.PCTCode', '12345678');
        $this->assertStringNotContainsString('PRIVATE-', $pollResult->getContent());
        $claim = $pollResult->json('invoices.0.submission_claim');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $claim);
        $cb = ['transaction_id' => $bill->id, 'device_uid' => $f['device'], 'submission_claim' => $claim];
        $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        $this->postJson($resultPath, array_diff_key($cb, ['submission_claim' => true]) + $ack, $f['agent'])->assertConflict();
        $this->postJson($resultPath, array_replace($cb, ['submission_claim' => str_repeat('b',64)]) + $ack, $f['agent'])->assertConflict();
        $this->postJson($resultPath, array_replace($cb, ['device_uid' => 'other']) + $ack, $f['agent'])->assertNotFound();
        $proof = (clone $evidence)->value('reviewed_device_proof_id');
        (clone $evidence)->update(['reviewed_device_proof_id' => null]);
        $this->postJson($resultPath, $cb + $ack, $f['agent'])->assertConflict();
        (clone $evidence)->update(['reviewed_device_proof_id' => $proof]);
        foreach ([
            ['success' => false, 'offline' => true, 'error' => 'PRIVATE UNKNOWN'],
            ['success' => true, 'pra_invoice_number' => $number, 'response' => ['InvoiceNumber' => $number]],
            ['success' => true, 'pra_invoice_number' => '765432EXT0000155', 'response' => ['Code' => '100', 'InvoiceNumber' => '765432EXT0000155']],
            array_replace($ack, ['client_environment' => 'production']),
        ] as $uncertain) {
            $this->postJson($resultPath, $cb + $uncertain, $f['agent'])->assertOk()->assertJsonPath('verification_pending', true);
            $this->assertNull((clone $source)->value('fbr_qr_payload'));
            $this->assertNull($bill->fresh()->fbr_invoice_number);
            $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        }
        $this->assertSame('verification_pending', (clone $evidence)->value('result_state'));
        $this->getJson($read, $f['headers'])->assertOk()->assertJsonPath('status', 'verification_pending')->assertJsonPath('qr_payload', null);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect-native-collection.enabled' => false]);
        DB::table('companies')->where('id', $f['company']->id)->update(['fbr_connection_mode' => 'cloud']);
        $this->postJson($resultPath, $cb + $ack, $f['agent'])->assertOk()->assertJsonPath('verification_pending', false);
        $this->postJson($resultPath, $cb + $ack, $f['agent'])->assertOk()->assertJsonPath('already_submitted', true);
        $this->assertSame($number, (clone $source)->value('fbr_qr_payload'));
        $this->assertSame($number, $bill->fresh()->fbr_invoice_number);
        $this->assertStringNotContainsString('PRIVATE-', json_encode($bill->fresh()->fbr_response));
        $this->assertSame(1, (int) (clone $evidence)->value('dispatch_count'));
        $this->assertSame('local_accepted', (clone $evidence)->value('result_state'));
        $this->assertSame('unknown', (clone $evidence)->value('central_verification_state'));
        $this->getJson($read, $f['headers'])->assertOk()->assertJsonPath('status', 'ims_local_accepted')
            ->assertJsonPath('fiscal_number', $number)->assertJsonPath('qr_payload', $number)->assertJsonPath('reported', false);
        // Business time remains the original receipt time across Agent state changes.
        $this->assertSame($sourceDate, DB::table($nativeTable)->where('fbr_pos_transaction_id', $bill->id)->value('collected_at'));
        DB::table(NativeCollectionBinding::TABLE)->where('id', $binding)->update(['fiscal_identity_hash' => null]);
        $this->postJson($resultPath, $cb + $ack, $f['agent'])->assertConflict();
        $this->getJson($read, $f['headers'])->assertOk()->assertJsonPath('qr_payload', null);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->assertDatabaseCount(FbrPosSubmissionEvidenceService::TABLE, 1);
        Http::assertNothingSent();
    }

    public function test_explicit_original_rejection_never_returns_to_an_ordinary_retry_selector(): void
    {
        [$f, $bill, $record] = $this->payment(NativeCollectionBinding::SCHOOL);
        $poll = '/api/agent/pending-invoices?device_uid='.$f['device'];
        $claim = $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 1)->json('invoices.0.submission_claim');
        $cb = ['transaction_id' => $bill->id, 'device_uid' => $f['device'], 'submission_claim' => $claim,
            'success' => false, 'response' => ['Code' => '102']];
        $this->postJson('/api/agent/submit-result', $cb, $f['agent'])->assertOk()->assertJsonPath('verification_pending', false);
        $this->assertSame('failed', $bill->fresh()->fbr_status);
        $this->assertSame('rejected', DB::table(FbrPosSubmissionEvidenceService::TABLE)->value('result_state'));
        $this->getJson('/api/connect/v1/invoices/'.$record->reference, $f['vendor'])
            ->assertOk()->assertJsonPath('status', 'ims_rejected')->assertJsonPath('qr_payload', null);
        $this->assertFalse(FbrPosAgentClaim::prepareRetry($bill->fresh()));
        $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        $this->travel(4)->minutes();
        $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        $this->assertSame('failed', $bill->fresh()->fbr_status);
        $this->assertNull($bill->fresh()->fbr_invoice_number);
        Http::assertNothingSent();
    }

    public function test_missing_native_links_do_not_enable_owner_reconciliation_rebinding_or_legacy_agent_send(): void
    {
        [$f, $bill, , $binding] = $this->payment(NativeCollectionBinding::HOSPITAL);
        $poll = '/api/agent/pending-invoices?device_uid='.$f['device'];
        DB::table(NativeCollectionBinding::TABLE)->where('id', $binding)->delete();
        $this->getJson($poll, $f['agent'])->assertOk()->assertJsonPath('count', 0);
        $this->assertNull(FbrPosAgentClaim::acquire($bill, $f['device']));
        $this->assertFalse(FbrPosAgentClaim::prepareRetry($bill));
        DB::table('companies')->where('id', $f['company']->id)->update(['business_category' => 'retail', 'pos_type' => 'retail']);
        $bill->forceFill(['fbr_status' => 'verification_pending'])->save();
        $resolve = fn () => app(FbrPosOwnerReconciliation::class)->resolve($f['owner'], $f['company']->id, $bill->id, [
            'request_key' => (string) Str::uuid(), 'fingerprint' => FbrPosOwnerReconciliation::fingerprint($bill),
            'decision' => 'accepted', 'evidence_source' => 'ims_log', 'evidence_reference' => 'SYNTHETIC',
            'environment' => 'sandbox', 'fiscal_number' => '765432TEST0001', 'confirmed' => true,
        ]);
        foreach ([$resolve, fn () => app(FbrPosIdentity::class)->rebind($f['owner'], $bill->id, 'different', '765432', 'SYNTHETIC')] as $action) {
            try { $action(); $this->fail('The lost Connect binding allowed a legacy mutation.'); }
            catch (HttpExceptionInterface $e) { $this->assertSame(409, $e->getStatusCode()); }
        }
        $this->postJson('/api/agent/submit-result', ['transaction_id' => $bill->id, 'device_uid' => $f['device'], 'success' => true,
            'pra_invoice_number' => '765432TEST0001', 'response' => ['Code' => '100', 'InvoiceNumber' => '765432TEST0001']], $f['agent'])->assertNotFound();
        $this->assertNull($bill->fresh()->fbr_invoice_number);
        $this->assertDatabaseCount(FbrPosSubmissionEvidenceService::TABLE, 0);
        Http::assertNothingSent();
    }
}
