<?php

namespace Tests\Feature;

use App\Services\TaxNestConnect\{FrozenInvoiceSource, InvoiceIdentity, NativeCollectionBinding};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, DB, Http, Schema};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ConnectNativeCollectionBindingTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\BuildsConnectNativeCollections;

    private const RESERVE = '/api/connect/v1/native-payment-bindings';

    public static function purposes(): array
    {
        return [['school_payment_received'], ['hospital_payment_received']];
    }

    #[DataProvider('purposes')]
    public function test_optional_field_is_limited_to_the_reviewed_branch_owner_and_purpose(string $purpose): void
    {
        $f = $this->fixture($purpose);
        $this->actingAs($f['owner'], 'fbrpos');
        $render = fn (int $branch) => view('connect-developer.native-collection-confirm', ['company' => $f['company'],
            'connectBranch' => $branch, 'connectPurpose' => $purpose, 'connectRequestKey' => 'synthetic-request-key'])->render();
        $this->assertStringContainsString('synthetic-request-key', $render($f['branch']));
        $this->assertStringNotContainsString('connect_binding_reference', $render($f['branch'] + 1));
        $f['owner']->forceFill(['pos_role' => 'cashier'])->save();
        $this->assertStringNotContainsString('connect_binding_reference', $render($f['branch']));
        $f['owner']->forceFill(['pos_role' => 'pos_admin'])->save();
        config(['taxnest-connect-native-collection.enabled' => false]);
        $this->assertStringNotContainsString('connect_binding_reference', $render($f['branch']));
    }

    #[DataProvider('purposes')]
    public function test_original_full_owner_payment_binds_one_native_mirror_and_one_private_external_reference(string $purpose): void
    {
        $f = $this->fixture($purpose);
        $input = $this->reserveInput($purpose);
        $binding = $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk()->assertJsonPath('state', 'reserved')
            ->assertJsonPath('dispatch', false)->json('binding_reference');
        $this->assertTrue(Str::isUuid($binding));
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk()->assertJsonPath('binding_reference', $binding);
        $this->postJson(self::RESERVE, array_replace($input, ['native_request_key' => (string) Str::uuid()]), $f['vendor'])->assertConflict();
        $this->postJson(self::RESERVE, array_replace($input, ['external_invoice_id' => 'DIFFERENT']), $f['vendor'])->assertConflict();
        $form = $this->nativeForm($purpose, $f['branch'], $input, $binding);
        $id = $this->postNative($f, $form)->assertOk()->assertJsonPath('success', true)->json('receipt_id');
        $this->postNative($f, $form)->assertOk()->assertJsonPath('receipt_id', $id);
        $this->postNative($f, array_replace($form, ['connect_binding_reference' => (string) Str::uuid()]))->assertConflict();
        $sourceTable = $purpose === NativeCollectionBinding::SCHOOL ? 'school_fee_receipts' : 'hospital_payments';
        $source = DB::table($sourceTable)->sole();
        $mirror = DB::table('fbr_pos_transactions')->sole();
        $inbox = DB::table('connect_invoice_inbox')->sole();
        $b = DB::table(NativeCollectionBinding::TABLE)->sole();
        $this->assertSame($binding, $b->id);
        $this->assertSame('bound', $b->state);
        $this->assertSame($binding, $source->connect_collection_intent_id);
        $this->assertSame($binding, $mirror->connect_collection_intent_id);
        $this->assertEquals($id, $b->source_id);
        $this->assertEquals($id, $source->id);
        $this->assertEquals($inbox->id, $b->inbox_id);
        $this->assertEquals($mirror->id, $source->fbr_pos_transaction_id);
        $this->assertEquals($mirror->id, $b->mirror_id);
        $this->assertSame($input['native_request_key'], $source->request_key);
        $this->assertSame($input['external_invoice_id'], Crypt::decryptString($b->external_encrypted));
        $this->assertCount(4, array_unique([$binding, $source->request_key, $inbox->reference, $input['external_invoice_id']]));
        $identity = new InvoiceIdentity($f['company']->id, $f['branch'], 'sandbox', 'fbr_pos', $input['external_invoice_id']);
        $payload = FrozenInvoiceSource::read($inbox, $identity);
        $this->assertNotNull($payload);
        $this->assertSame($purpose, $payload['purpose']);
        $this->assertSame('connect-native-payment-v1', $payload['schema_version']);
        $this->assertSame('116.00', $payload['invoice_total']);
        $this->assertSame('100.00', $payload['subtotal']);
        $this->assertSame('16.00', $payload['tax_amount']);
        $this->assertSame([['item_code' => $f['head'], 'quantity' => '1.000', 'pct_code' => '12345678', 'tax_rate' => '16.00', 'line_total' => '116.00']], $payload['lines']);
        foreach (['PRIVATE-', 'PRIVATE PERSON', 'Private Catalogue Label', $source->request_key, $f['device']] as $private) {
            $this->assertStringNotContainsString($private, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $this->assertNull($mirror->fbr_invoice_number);
        $this->assertNull($source->fbr_qr_payload);
        $this->getJson('/api/connect/v1/invoices/'.$inbox->reference, $f['vendor'])->assertOk()
            ->assertJsonPath('status', 'verification_pending')->assertJsonPath('fiscal_number', null)->assertJsonPath('qr_payload', null);
        $this->assertDatabaseCount('fbr_pos_transaction_items', 1);
        Http::assertNothingSent();
    }
    #[DataProvider('purposes')]
    public function test_only_the_reviewed_full_single_payment_event_can_finalize(string $purpose): void
    {
        $f = $this->fixture($purpose);
        $input = $this->reserveInput($purpose);
        $binding = $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk()->json('binding_reference');
        $form = $this->nativeForm($purpose, $f['branch'], $input, $binding);
        // The native ledger may accept installments, but the explicitly paired Connect event cannot.
        $this->postNative($f, array_replace($form, ['amount' => '58.00']))->assertConflict();
        $this->postNative($f, array_replace($form, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->postNative($f, array_replace($form, ['payment_method' => 'bank', 'payment_reference' => 'PRIVATE-ACCOUNT-REF']))->assertConflict();
        $this->postNative($f, array_replace($form, ['expected_branch_key' => $f['branch'] + 1]))->assertUnprocessable();
        $catalogue = DB::table($f['catalogue'])->where('company_id', $f['company']->id)->where('code', $f['head']);
        $catalogue->update(['ims_pct_code' => '11112222']);
        $this->postNative($f, $form)->assertConflict();
        $catalogue->update(['ims_pct_code' => '12345678', 'ims_tax_rate' => null]);
        $this->postNative($f, $form)->assertConflict();
        $catalogue->update(['ims_tax_rate' => '16.00']);
        $secondBranch = DB::table('branches')->insertGetId(['company_id' => $f['company']->id, 'name' => 'Other', 'code' => 'QOTHER', 'is_active' => true]);
        $this->postNative(array_replace($f, ['branch' => $secondBranch]), array_replace($form, ['expected_branch_key' => $secondBranch]))->assertConflict();
        $config = 'taxnest-connect-native-collection.profiles';
        $key = $f['company']->id.':'.$f['branch'];
        config([$config => [$key => array_replace($f['profile'], ['approval_reference' => 'OTHER-APPROVAL'])]]);
        $this->postNative($f, $form)->assertConflict();
        config([$config => [$key => $f['profile']]]);
        $review = DB::table('reviewed_device_proofs')->where('id', $f['profile']['proof_id']);
        $review->update(['action' => 'revoke']);
        $this->postNative($f, $form)->assertConflict();
        $review->update(['action' => 'approve']);
        $grant = DB::table('connect_api_grants')->where('company_id', $f['company']->id)->where('branch_id', $f['branch']);
        $grant->increment('generation');
        $this->postNative($f, $form)->assertConflict();
        $grant->decrement('generation');
        $this->travel(21)->minutes();
        $this->postNative($f, $form)->assertConflict();
        $this->assertDatabaseHas(NativeCollectionBinding::TABLE, ['id' => $binding, 'state' => 'reserved', 'source_id' => null, 'mirror_id' => null]);
        foreach (['connect_invoice_inbox', 'fbr_pos_transactions', 'school_fee_receipts', 'hospital_payments', 'school_fee_accounts', 'hospital_invoices'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    public function test_reservation_requires_the_right_machine_grant_and_supported_event_and_accepts_no_caller_scope(): void
    {
        $f = $this->fixture(NativeCollectionBinding::SCHOOL);
        $input = $this->reserveInput($f['purpose']);
        $this->postJson(self::RESERVE, $input)->assertUnauthorized();
        $this->postJson(self::RESERVE, $input, $f['agent'])->assertUnauthorized();
        $this->postJson(self::RESERVE, $input, $f['vendor'] + ['Cookie' => 'synthetic=ignored'])->assertBadRequest();
        $this->postJson(self::RESERVE.'?test=1', $input, $f['vendor'])->assertBadRequest();
        $this->postJson(self::RESERVE, $input + ['branch_id' => $f['branch'], 'amount' => '100'], $f['vendor'])->assertUnprocessable();
        $this->postJson(self::RESERVE, array_replace($input, ['purpose' => 'hospital_bill_issued']), $f['vendor'])->assertUnprocessable();
        $this->postJson(self::RESERVE, array_replace($input, ['purpose' => NativeCollectionBinding::HOSPITAL]), $f['vendor'])->assertConflict();
        $key = $f['company']->id.':'.$f['branch'];
        config(['taxnest-connect-native-collection.profiles' => [$key => array_replace($f['profile'], ['settlement' => 'installment'])]]);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertConflict();
        config(['taxnest-connect-native-collection.profiles' => []]);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertConflict();
        config(['taxnest-connect-native-collection.profiles' => [$key => $f['profile']]]);
        // Another authorized vendor cannot present the operator's key as a fiscal proof in another branch.
        $branch = DB::table('branches')->insertGetId(['company_id' => $f['company']->id, 'name' => 'Unreviewed', 'code' => 'QUNREV', 'is_active' => true]);
        $token = $this->postJson("/admin/companies/{$f['company']->id}/branches/{$branch}/connect/sandbox/credential/issue")->assertOk()->json('token');
        $this->postJson(self::RESERVE, $input, ['Authorization' => 'Bearer '.$token])->assertConflict();
        $this->assertDatabaseCount(NativeCollectionBinding::TABLE, 0);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('purposes')]
    public function test_off_leaves_ordinary_native_ledger_available_and_never_binds_historical_receipt(string $purpose): void
    {
        $f = $this->fixture($purpose);
        $input = $this->reserveInput($purpose);
        $form = $this->nativeForm($purpose, $f['branch'], $input);
        config(['taxnest-connect-native-collection.enabled' => false]);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertNotFound();
        $this->postNative($f, $form)->assertOk()->assertJsonPath('success', true);
        $table = $purpose === NativeCollectionBinding::SCHOOL ? 'school_fee_receipts' : 'hospital_payments';
        $this->assertNull(DB::table($table)->sole()->connect_collection_intent_id);
        $this->assertNull(DB::table('fbr_pos_transactions')->sole()->connect_collection_intent_id);
        config(['taxnest-connect-native-collection.enabled' => true]);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertConflict();
        $another = $this->reserveInput($purpose);
        $binding = $this->postJson(self::RESERVE, $another, $f['vendor'])->assertOk()->json('binding_reference');
        $this->postNative($f, $form + ['connect_binding_reference' => $binding])->assertConflict();
        $this->assertNull(DB::table($table)->sole()->connect_collection_intent_id);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();
    }

    public function test_only_direct_company_owner_may_confirm_the_bound_native_event(): void
    {
        $f = $this->fixture(NativeCollectionBinding::HOSPITAL);
        $input = $this->reserveInput($f['purpose']);
        $binding = $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk()->json('binding_reference');
        $form = $this->nativeForm($f['purpose'], $f['branch'], $input, $binding);
        $this->withSession(['impersonation' => ['readonly' => false]]);
        $this->postNative($f, $form)->assertForbidden();
        session()->forget('impersonation');
        $consultant = \App\Models\User::factory()->create(['is_active' => true]);
        DB::table('consultant_profiles')->insert(['user_id' => $consultant->id, 'referral_code' => 'QA-NATIVE', 'status' => 'active']);
        DB::table('consultant_client_links')->insert(['consultant_user_id' => $consultant->id, 'company_id' => $f['company']->id, 'status' => 'active']);
        $this->actingAs($f['owner'], 'web')->withSession([\App\Services\ConsultantService::SESSION_KEY => [
            'consultant_user_id' => $consultant->id, 'client_user_id' => $f['owner']->id, 'client_company_id' => $f['company']->id,
        ]]);
        $this->postNative($f, $form)->assertForbidden();
        session()->forget(\App\Services\ConsultantService::SESSION_KEY);
        $f['owner']->forceFill(['role' => 'employee', 'pos_role' => 'pos_cashier'])->save();
        DB::table('branch_user')->insert(['branch_id' => $f['branch'], 'user_id' => $f['owner']->id]);
        $this->postNative($f, $form)->assertForbidden();
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('hospital_payments', 0);
        Http::assertNothingSent();
    }

    public function test_migration_refuses_retained_reservation_and_orphan_native_mark_and_reapplies_when_empty(): void
    {
        $f = $this->fixture(NativeCollectionBinding::SCHOOL);
        $input = $this->reserveInput($f['purpose']);
        $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk();
        $migration = require database_path('migrations/2027_01_01_000155_bind_connect_native_payments.php');
        try {
            $migration->down();
            $this->fail('Retained binding must block rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Retain native Connect', $e->getMessage());
        }
        $this->assertDatabaseCount(NativeCollectionBinding::TABLE, 1);
        DB::table(NativeCollectionBinding::TABLE)->delete();
        $this->postNative($f, $this->nativeForm($f['purpose'], $f['branch'], $input))->assertOk();
        DB::table('school_fee_receipts')->update(['connect_collection_intent_id' => (string) Str::uuid()]);
        try {
            $migration->down();
            $this->fail('Orphan native source mark must block rollback.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Retain the native Connect', $e->getMessage());
        }
        DB::table('school_fee_receipts')->update(['connect_collection_intent_id' => null]);
        $migration->down();
        $this->assertFalse(Schema::hasTable(NativeCollectionBinding::TABLE));
        foreach (['school_fee_receipts', 'hospital_payments', 'fbr_pos_transactions'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'connect_collection_intent_id'));
        }
        $migration->up();
        $this->assertTrue(Schema::hasTable(NativeCollectionBinding::TABLE));
        foreach (['school_fee_receipts', 'hospital_payments', 'fbr_pos_transactions'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'connect_collection_intent_id'));
        }
        $this->assertDatabaseCount('school_fee_receipts', 1);
        Http::assertNothingSent();
    }

    #[DataProvider('purposes')]
    public function test_damaged_source_links_never_recreate_mirror_or_copy_an_unverified_number(string $purpose): void
    {
        $f = $this->fixture($purpose);
        $input = $this->reserveInput($purpose);
        $binding = $this->postJson(self::RESERVE, $input, $f['vendor'])->assertOk()->json('binding_reference');
        $form = $this->nativeForm($purpose, $f['branch'], $input, $binding);
        $sourceId = $this->postNative($f, $form)->assertOk()->json('receipt_id');
        $school = $purpose === NativeCollectionBinding::SCHOOL;
        $table = $school ? 'school_fee_receipts' : 'hospital_payments';
        $service = $school ? \App\Services\SchoolFeeImsService::class : \App\Services\HospitalPaymentImsService::class;
        $company = $f['company']->id;
        $source = fn () => DB::table($table)->where('id', $sourceId);
        $mirrorId = $source()->value('fbr_pos_transaction_id');
        $number = '7654322612041111111111';
        $claimed = ['fbr_invoice_number' => $number, 'fbr_status' => 'submitted', 'fbr_response_code' => '100'];
        DB::table('fbr_pos_transactions')->where('id', $mirrorId)->update($claimed);
        $service::reconcileReceipt($company, $sourceId);
        $this->assertNull($source()->value('fbr_invoice_number'));
        $this->assertNull($source()->value('fbr_qr_payload'));

        $source()->update(['fbr_pos_transaction_id' => null]);
        $result = $service::queueFinalizedReceipt($company, $sourceId);
        $this->assertFalse($result['queued']);
        $source()->update(['connect_collection_intent_id' => null]);
        $this->assertFalse($service::queueFinalizedReceipt($company, $sourceId)['queued']);
        $this->assertDatabaseCount('fbr_pos_transactions', 1);

        $unbound = $this->nativeForm($purpose, $f['branch'], $this->reserveInput($purpose));
        $otherSource = $this->postNative($f, $unbound)->assertOk()->json('receipt_id');
        $otherMirror = DB::table($table)->where('id', $otherSource)->value('fbr_pos_transaction_id');
        $this->assertNotEquals($mirrorId, $otherMirror);
        DB::table('fbr_pos_transactions')->where('id', $otherMirror)->update($claimed);
        $source()->update(['fbr_pos_transaction_id' => $otherMirror]);
        // A missing source marker does not turn an existing immutable binding into a legacy payment.
        $service::reconcileReceipt($company, $sourceId);
        $this->assertNull($source()->value('fbr_invoice_number'));
        $this->assertNull($source()->value('fbr_qr_payload'));
        // Reclassifying the company cannot turn a marked mirror into a direct legacy POS send.
        DB::table('companies')->where('id', $company)->update(['pos_type' => 'retail', 'business_category' => 'retail', 'fbr_connection_mode' => 'api']);
        $boundBill = \App\Models\FbrPosTransaction::withoutGlobalScopes()->findOrFail($mirrorId);
        $this->assertSame('blocked', app(\App\Services\FbrService::class)->submitFbrPosTransaction($boundBill)['status']);
        DB::table('fbr_pos_transactions')->where('id', $mirrorId)->update(['fbr_status' => 'offline', 'fbr_invoice_number' => null, 'fbr_auto_retry_count' => 2]);
        (new \App\Jobs\RetryFbrPosSubmissionJob($mirrorId))->handle();
        (new \App\Jobs\SyncFbrPosOfflineInvoicesJob())->handle();
        $this->getJson('/fbr-pos/api/failed-bills')->assertOk()->assertJsonPath('count', 0);
        $this->postJson('/fbr-pos/api/failed-bills/'.$mirrorId.'/retry', ['manual' => true])->assertConflict();
        $this->assertDatabaseHas('fbr_pos_transactions', ['id' => $mirrorId, 'fbr_status' => 'offline', 'fbr_auto_retry_count' => 2]);
        $reference = DB::table('connect_invoice_inbox')->sole()->reference;
        $this->getJson('/api/connect/v1/invoices/'.$reference, $f['vendor'])->assertOk()->assertJsonPath('status', 'verification_pending')
            ->assertJsonPath('fiscal_number', null)->assertJsonPath('qr_payload', null);
        $this->assertDatabaseCount('fbr_pos_transactions', 2);
        Http::assertNothingSent();
    }
}
