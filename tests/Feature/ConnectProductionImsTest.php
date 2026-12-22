<?php

namespace Tests\Feature;

use App\Services\TaxNestConnect\ImsCentralReview;
use App\Support\QrImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectLabFixture;
use Tests\TestCase;

final class ConnectProductionImsTest extends TestCase
{
    use RefreshDatabase, ConnectLabFixture;

    private const API = '/api/lab-ims/fiscal/v1/invoices';

    private const URL = '/api/connect/v1/production/fbr_pos/invoices';

    public function test_original_agent_timeout_late_acceptance_recovery_receipt_and_replay(): void
    {
        extract($this->fixture());
        $read = ['Authorization' => $headers['Authorization'], 'X-Connect-External-Invoice-Id' => $invoice['external_invoice_id']];
        $this->postJson(self::URL, $invoice, ['Authorization' => $headers['Authorization']])->assertUnprocessable();
        $invalid = array_replace($invoice, ['external_invoice_id' => 'non-public value']);
        $this->postJson(self::URL, $invalid, $headers + ['X-Connect-Diagnostics' => '1'])
            ->assertUnprocessable()->assertJsonPath('diagnostic.source', 'request')
            ->assertJsonPath('diagnostic.fields.external_invoice_id', 'Use the original ID and the documented format.')
            ->assertDontSee('non-public value');
        $this->postJson(self::URL, $invalid, array_replace($headers, [
            'Authorization' => 'Bearer wrong-key', 'X-Connect-Diagnostics' => '1',
        ]))->assertUnauthorized()->assertJsonMissingPath('diagnostic');
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $ref = $this->postJson(self::URL, $invoice, $headers)->assertStatus(202)->assertJsonPath('fiscal_number', null)->json('reference');
        $this->assertNotEmpty($ref);
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('reference', $ref);
        $this->postJson(self::URL, array_replace($invoice, ['payment_method' => 'card']), $headers)->assertConflict();
        $this->getJson(self::URL.'/receipt', $read)->assertConflict();
        $this->getJson($poll.'-wrong', $agent)->assertJsonPath('count', 0);
        config(['taxnest-connect.ims_production_dispatch' => false]);
        $this->getJson($poll, $agent)->assertJsonPath('count', 0);
        config(['taxnest-connect.ims_production_dispatch' => true]);
        $job = $this->getJson($poll, $agent)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('invoices.0.payload.TotalBillAmount', 116)->json('invoices.0');
        $this->travel(4)->minutes();
        $this->getJson($poll, $agent)->assertJsonPath('count', 0);
        $this->getJson(self::URL.'/recovery', $read)->assertOk()->assertJsonPath('reference', $ref)
            ->assertJsonPath('status', 'verification_pending')->assertJsonPath('qr_payload', null);
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('reference', $ref);
        $number = '9999992611301234564520';
        $callback = ['transaction_id' => $job['transaction_id'], 'device_uid' => $device, 'submission_claim' => $job['submission_claim'],
            'success' => true, 'pra_invoice_number' => $number, 'response' => ['Code' => '100', 'InvoiceNumber' => $number]];
        $this->postJson('/api/agent/submit-result', array_replace($callback, ['submission_claim' => str_repeat('a', 64)]), $agent)->assertConflict();
        $this->postJson('/api/agent/submit-result', $callback, $agent)->assertOk();
        $this->postJson('/api/agent/submit-result', $callback, $agent)->assertOk();
        $this->getJson(self::URL.'/recovery', $read)->assertOk()->assertJsonPath('status', 'ims_local_accepted')
            ->assertJsonPath('reference', $ref)->assertJsonPath('fiscal_number', $number)
            ->assertJsonPath('qr_payload', $number)->assertJsonPath('reported', false);
        $this->getJson(self::URL.'/recovery', $read + ['X-Connect-Diagnostics' => '1'])
            ->assertOk()->assertJsonPath('diagnostic.reason', 'ims_local_only')->assertJsonPath('reported', false);
        $this->get(self::URL.'/receipt', $read)->assertOk()->assertSee(QrImage::dataUri($number), false)->assertSee($number)->assertDontSee('Sandbox');
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('fiscal_number', $number);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->assertDatabaseCount('connect_ims_links', 1);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 1);
        $row = DB::table('connect_invoice_inbox')->sole();
        $pair = sodium_crypto_sign_keypair();
        config(['taxnest-connect.ims_review_public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);
        $hash = hash('sha256', 'synthetic-independent-check');
        $signature = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($row, $number, $hash),
            sodium_crypto_sign_secretkey($pair)));
        self::assertFalse(ImsCentralReview::reconcile($ref, hash('sha256', 'another'), $signature));
        DB::table('fbr_pos_submission_evidence')->update(['central_verification_state' => 'verified']);
        $this->getJson(self::URL.'/recovery', $read)->assertJsonPath('reported', false);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        self::assertTrue(ImsCentralReview::reconcile($ref, $hash, $signature));
        self::assertTrue(ImsCentralReview::reconcile($ref, $hash, $signature));
        // GET must preserve the saved original and billing evidence, including existing rows.
        $saved = \Tests\Support\ConnectRecoverySnapshot::capture(ims: true);
        $this->getJson(self::URL.'/recovery', $read)->assertJsonPath('reported', true);
        $this->assertSame($saved, \Tests\Support\ConnectRecoverySnapshot::capture(ims: true));
        $this->assertDatabaseCount('connect_accepted_usage', 1);
        $this->assertDatabaseHas('connect_accepted_usage', ['inbox_id' => $row->id, 'charge_minor' => 0]);
        $this->assertDatabaseCount('connect_ims_central_reviews', 1);
        $invoice['external_invoice_id'] = 'SECOND';
        $next = $this->postJson(self::URL, $invoice, $headers)->assertStatus(202)->json('reference');
        $job = $this->getJson($poll, $agent)->assertJsonPath('count', 1)->json('invoices.0');
        $number = '9999992611301234564521';
        $callback = ['transaction_id' => $job['transaction_id'], 'device_uid' => $device, 'submission_claim' => $job['submission_claim'],
            'success' => true, 'pra_invoice_number' => $number, 'response' => ['Code' => '100', 'InvoiceNumber' => $number]];
        $this->postJson('/api/agent/submit-result', $callback, $agent)->assertOk();
        self::assertFalse(ImsCentralReview::reconcile($next, $hash, $signature));
        $this->assertDatabaseCount('connect_accepted_usage', 1);
        $second = DB::table('connect_invoice_inbox')->where('reference', $next)->sole();
        $hash = hash('sha256', 'second-independent-check');
        $signature = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($second, $number, $hash),
            sodium_crypto_sign_secretkey($pair)));
        self::assertTrue(ImsCentralReview::reconcile($next, $hash, $signature));
        self::assertTrue(ImsCentralReview::reconcile($next, $hash, $signature));
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('reference', $next);
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        $this->assertDatabaseHas('connect_accepted_usage', ['inbox_id' => $second->id, 'charge_minor' => 145]);
        // Preserve both the included and the billable acceptance, including
        // their original review evidence and timestamps, across key rotation.
        $reviewsBefore = DB::table('connect_ims_central_reviews')->orderBy('inbox_id')->get()->all();
        $usageBefore = DB::table('connect_accepted_usage')->orderBy('inbox_id')->get()->all();
        $inboxBefore = DB::table('connect_invoice_inbox')->orderBy('id')->get()->all();
        $oldKey = base64_encode(sodium_crypto_sign_publickey($pair));
        $newPair = sodium_crypto_sign_keypair();
        $newKey = base64_encode(sodium_crypto_sign_publickey($newPair));
        $secondRead = ['Authorization' => $headers['Authorization'], 'X-Connect-External-Invoice-Id' => 'SECOND'];

        config(['taxnest-connect.ims_review_public_key' => $newKey]);
        // Without preserving the outgoing trust anchor, a historical review
        // cannot be trusted merely because its inbox or billing row exists.
        $this->getJson(self::URL.'/recovery', $secondRead)->assertJsonPath('reported', false);
        config(['taxnest-connect.ims_review_retired_public_keys' => ['not-a-key', $oldKey]]);
        $this->getJson(self::URL.'/recovery', $read)->assertJsonPath('reported', true);
        $this->getJson(self::URL.'/recovery', $secondRead)->assertJsonPath('reported', true)
            ->assertJsonPath('central_verification', 'independently_reviewed')
            ->assertJsonPath('fiscal_number', $number)->assertJsonPath('qr_payload', $number);
        $this->get(self::URL.'/receipt', $secondRead)->assertOk()->assertSee(QrImage::dataUri($number), false)->assertSee($number);
        self::assertTrue(ImsCentralReview::reconcile($next, $hash, $signature)); // Exact historical retry.
        $freshSignature = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($second, $number, $hash),
            sodium_crypto_sign_secretkey($newPair)));
        self::assertTrue(ImsCentralReview::reconcile($next, $hash, $freshSignature)); // Active retry, no rewrite.
        self::assertFalse(ImsCentralReview::reconcile($next, hash('sha256', 'different-evidence'), $freshSignature));
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('reference', $next);
        self::assertEquals($reviewsBefore, DB::table('connect_ims_central_reviews')->orderBy('inbox_id')->get()->all());
        self::assertEquals($usageBefore, DB::table('connect_accepted_usage')->orderBy('inbox_id')->get()->all());
        self::assertEquals($inboxBefore, DB::table('connect_invoice_inbox')->orderBy('id')->get()->all());
        $this->assertPaidStatement($company, 'fbr_pos_ims');

        // A correctly signed *new* original must still be refused when only
        // the retired signer attests it. The same frozen original is accepted
        // once under the new signer, without another fiscal submission.
        $invoice['external_invoice_id'] = 'THIRD';
        $thirdRef = $this->postJson(self::URL, $invoice, $headers)->assertStatus(202)->json('reference');
        $job = $this->getJson($poll, $agent)->assertJsonPath('count', 1)->json('invoices.0');
        $thirdNumber = '9999992611301234564522';
        $this->postJson('/api/agent/submit-result', ['transaction_id' => $job['transaction_id'], 'device_uid' => $device,
            'submission_claim' => $job['submission_claim'], 'success' => true, 'pra_invoice_number' => $thirdNumber,
            'response' => ['Code' => '100', 'InvoiceNumber' => $thirdNumber]], $agent)->assertOk();
        $third = DB::table('connect_invoice_inbox')->where('reference', $thirdRef)->sole();
        $thirdHash = hash('sha256', 'third-independent-check');
        $retiredSignature = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($third, $thirdNumber, $thirdHash),
            sodium_crypto_sign_secretkey($pair)));
        self::assertFalse(ImsCentralReview::reconcile($thirdRef, $thirdHash, $retiredSignature));
        $thirdRead = ['Authorization' => $headers['Authorization'], 'X-Connect-External-Invoice-Id' => 'THIRD'];
        $this->getJson(self::URL.'/recovery', $thirdRead)->assertJsonPath('reported', false);
        $this->assertDatabaseCount('connect_accepted_usage', 2);
        $this->assertDatabaseCount('connect_ims_central_reviews', 2);
        // Scope binding is preserved across rotation: a signature for a
        // different company cannot authorize this invoice even with the active signer.
        $otherScope = clone $third;
        $otherScope->company_id++;
        $wrongScope = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($otherScope, $thirdNumber, $thirdHash),
            sodium_crypto_sign_secretkey($newPair)));
        self::assertFalse(ImsCentralReview::reconcile($thirdRef, $thirdHash, $wrongScope));
        $newSignature = base64_encode(sodium_crypto_sign_detached(ImsCentralReview::message($third, $thirdNumber, $thirdHash),
            sodium_crypto_sign_secretkey($newPair)));
        self::assertTrue(ImsCentralReview::reconcile($thirdRef, $thirdHash, $newSignature));
        self::assertTrue(ImsCentralReview::reconcile($thirdRef, $thirdHash, $newSignature));
        self::assertFalse(ImsCentralReview::reconcile($thirdRef, $thirdHash, $retiredSignature));
        $this->getJson(self::URL.'/recovery', $thirdRead)->assertJsonPath('reported', true)
            ->assertJsonPath('fiscal_number', $thirdNumber);
        $this->postJson(self::URL, $invoice, $headers)->assertOk()->assertJsonPath('reference', $thirdRef);
        $this->getJson($poll, $agent)->assertJsonPath('count', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 3);
        $this->assertDatabaseCount('connect_ims_central_reviews', 3);
        $this->assertDatabaseCount('connect_accepted_usage', 3);
        $this->assertDatabaseHas('connect_accepted_usage', ['inbox_id' => $third->id, 'ordinal' => 3, 'charge_minor' => 145]);
        self::assertSame(290, (int) DB::table('connect_accepted_usage')->sum('charge_minor'));
        Http::assertNothingSent();
    }

    public function test_native_and_connect_cannot_both_dispatch_even_after_cutover(): void
    {
        extract($this->fixture());
        $native = 'labims_'.str_repeat('d', 64);
        $scope = ['company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'production'];
        $grants = DB::table('lab_ims_fiscal_vendor_grants');
        $grants->insert($scope + ['token_hash' => hash('sha256', $native), 'generation' => 1]);
        $this->postJson(self::URL, $invoice, $headers)->assertConflict();
        $auth = ['Authorization' => 'Bearer '.$native];
        $this->postJson(self::API, $this->invoice(), $auth)->assertStatus(202);
        $grants->where($scope)->update(['token_hash' => null]);
        $this->postJson(self::URL, $invoice, $headers)->assertConflict();
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $invoice['external_invoice_id'] = 'OTHER';
        $this->postJson(self::URL, $invoice, $headers)->assertStatus(202);
        $grants->update(['token_hash' => hash('sha256', $native)]);
        $this->postJson(self::API, array_replace($this->invoice(), ['external_invoice_id' => 'OTHER']), $auth)->assertConflict();
        $this->assertDatabaseCount('fbr_pos_transactions', 2);
        $this->assertDatabaseCount('lab_ims_dispatch_links', 2);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
    }

    public function test_branch_environment_and_changed_original_cannot_release_or_recover(): void
    {
        extract($this->fixture());
        $this->postJson(self::URL, $invoice, $headers)->assertStatus(202);
        $other = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Other', 'code' => 'OTHER', 'is_active' => true]);
        $key = 'tn_live_'.str_repeat('f', 64);
        DB::table('connect_api_grants')->insert(['company_id' => $company->id, 'branch_id' => $other,
            'service' => 'fbr_pos', 'environment' => 'production', 'token_hash' => hash('sha256', $key), 'generation' => 1]);
        $read = ['X-Connect-External-Invoice-Id' => $invoice['external_invoice_id']];
        $this->getJson(self::URL.'/recovery', $read + ['Authorization' => 'Bearer '.$key])->assertNotFound();
        DB::table('connect_api_grants')->where('branch_id', $other)->update(['environment' => 'sandbox']);
        $this->getJson(self::URL.'/recovery', $read + ['Authorization' => 'Bearer '.$key])->assertUnauthorized();
        DB::table('fbr_pos_transactions')->update(['total_amount' => 999]);
        $this->getJson($poll, $agent)->assertJsonPath('count', 0);
        DB::table('connect_invoice_inbox')->update(['payload_hash' => str_repeat('1', 64)]);
        $this->getJson(self::URL.'/recovery', $read + $headers)->assertConflict();
        $this->postJson(self::URL, $invoice, $headers)->assertConflict();
        $this->assertDatabaseCount('fbr_pos_transactions', 1);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
    }
}
