<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\TaxNestConnect\InvoiceIdentity;
use App\Services\TaxNestConnect\InvoiceInbox;
use App\Services\TaxNestConnect\NativePraSandboxAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxNestConnectNativePraSandboxAttemptTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_committed_claim_stays_held_across_recovery_and_process_restart(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true]);
        [$company, , $token] = $this->scope();
        $original = $this->record($company, 'VENDOR-7', true);
        $before = (array) $original;

        $first = app(NativePraSandboxAttempt::class);
        self::assertTrue($first->reserve($token, 'VENDOR-7', 123, 'qa-pra-original'));
        $firstAttempt = (array) DB::table('connect_pra_attempts')->first();
        unset($first); // The claim is persisted, not in a worker's memory.
        $retry = app(NativePraSandboxAttempt::class);

        self::assertFalse($retry->reserve($token, 'VENDOR-7', 123, 'qa-pra-original'));
        $this->assertDenied(409, fn () => $retry->reserve($token, 'VENDOR-7', 123, 'qa-pra-replacement'));
        $this->assertDenied(409, fn () => $retry->reserve($token, 'VENDOR-7', 456, 'qa-pra-original'));
        self::assertSame([
            'reference' => $original->reference, 'environment' => 'sandbox', 'service' => 'pra_eims',
            'status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null,
        ], $retry->recover($token, 'VENDOR-7'));

        // Later configuration edits must not re-route or erase the original attempt.
        $company->update(['pra_pos_id' => '456', 'pra_environment' => 'production']);
        $this->assertDenied(409, fn () => $retry->reserve($token, 'VENDOR-7', 456, 'qa-pra-original'));
        self::assertSame('verification_pending', $retry->recover($token, 'VENDOR-7')['status']);
        $company->update(['pra_environment' => 'sandbox']);
        $this->assertDenied(409, fn () => $retry->reserve($token, 'VENDOR-7', 456, 'qa-pra-original'));

        self::assertSame($before, (array) DB::table('connect_invoice_inbox')->find($original->id));
        self::assertSame($firstAttempt, (array) DB::table('connect_pra_attempts')->first());
        $this->assertDatabaseCount('connect_pra_attempts', 1);
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('pra_logs', 0);
        Http::assertNothingSent();
    }

    public function test_scope_and_unique_provider_pair_prevent_duplicate_claims(): void
    {
        Http::fake();
        config(['taxnest-connect.enabled' => true]);
        [$company, $branch, $token] = $this->scope();
        [$foreign, $foreignBranch, $foreignToken] = $this->scope(2);
        [, $secondBranch, $secondToken] = $this->scope(3, $company);
        $this->record($company, 'SAME-VENDOR-REF', true, $branch);
        $this->record($foreign, 'OTHER-VENDOR-REF', true, $foreignBranch);
        $this->record($company, 'SECOND-BRANCH-REF', true, $secondBranch);
        $attempt = app(NativePraSandboxAttempt::class);

        $this->assertDenied(404, fn () => $attempt->recover($foreignToken, 'SAME-VENDOR-REF'));
        $this->assertDenied(404, fn () => $attempt->recover($secondToken, 'SAME-VENDOR-REF'));
        self::assertTrue($attempt->reserve($token, 'SAME-VENDOR-REF', 123, 'qa-PrA-original'));
        $this->assertDenied(409, fn () => $attempt->reserve($foreignToken, 'OTHER-VENDOR-REF', 123, 'QA-pra-original'));
        $this->assertDenied(409, fn () => $attempt->reserve($secondToken, 'SECOND-BRANCH-REF', 123, 'qa-PrA-original'));
        self::assertTrue($attempt->reserve($secondToken, 'SECOND-BRANCH-REF', 123, 'qa-PrA-other'));

        DB::table('connect_api_grants')->where('branch_id', $branch)->update(['token_hash' => null]);
        $this->assertDenied(401, fn () => $attempt->recover($token, 'SAME-VENDOR-REF'));
        DB::table('branches')->where('id', $foreignBranch)->update(['is_active' => false]);
        $this->assertDenied(401, fn () => $attempt->recover($foreignToken, 'OTHER-VENDOR-REF'));
        $this->assertDatabaseCount('connect_pra_attempts', 2);
        Http::assertNothingSent();
    }

    public function test_unintended_and_tampered_originals_never_get_a_claim(): void
    {
        Http::fake();
        [$company, , $token] = $this->scope();
        $this->record($company, 'INTAKE-ONLY', false);
        $tampered = $this->record($company, 'TAMPERED', true);
        $attempt = app(NativePraSandboxAttempt::class);
        $this->assertDenied(404, fn () => $attempt->recover($token, 'INTAKE-ONLY'));
        config(['taxnest-connect.enabled' => true]);

        self::assertSame('received', $attempt->recover($token, 'INTAKE-ONLY')['status']);
        $this->assertDenied(409, fn () => $attempt->reserve($token, 'INTAKE-ONLY', 123, 'qa-PrA-new'));
        $inbox = DB::table('connect_invoice_inbox')->where('id', $tampered->id);
        foreach (['invalid-ciphertext', Crypt::encryptString('{"external_invoice_id":"TAMPERED","total":"999.00"}')] as $encrypted) {
            (clone $inbox)->update(['payload_encrypted' => $encrypted]);
            $this->assertDenied(404, fn () => $attempt->reserve($token, 'TAMPERED', 123, 'qa-PrA-new'));
            $this->assertDenied(404, fn () => $attempt->recover($token, 'TAMPERED'));
        }
        $this->assertDatabaseCount('connect_pra_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_missing_grant_generation_and_non_sandbox_runtime_cannot_reserve_a_new_original(): void
    {
        config(['taxnest-connect.enabled' => true]);
        [$company, $branch, $token] = $this->scope();
        $this->record($company, 'FIRST', true);
        $this->record($company, 'SECOND', true);
        $attempts = app(NativePraSandboxAttempt::class);
        self::assertTrue($attempts->reserve($token, 'FIRST', 123, 'FIRST-CLAIM'));
        $grant = DB::table('connect_api_grants')->where('branch_id', $branch);
        $grant->update(['generation' => 0]);
        $this->assertDenied(401, fn () => $attempts->recover($token, 'FIRST'));
        $this->assertDenied(401, fn () => $attempts->reserve($token, 'SECOND', 123, 'SECOND-CLAIM'));
        $grant->update(['generation' => 1]);
        $this->app->instance('env', 'production');
        try {
            $this->assertDenied(404, fn () => $attempts->reserve($token, 'SECOND', 123, 'SECOND-CLAIM'));
            self::assertSame('verification_pending', $attempts->recover($token, 'FIRST')['status']);
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertDatabaseCount('connect_pra_attempts', 1);
        $this->assertDatabaseCount('connect_accepted_usage', 0);
        Http::assertNothingSent();
    }

    private function scope(int $n = 1, ?Company $company = null): array
    {
        $company ??= Company::create([
            'name' => 'Fictional company '.$n, 'ntn' => '999098'.$n, 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active', 'pra_environment' => 'sandbox', 'pra_pos_id' => '123',
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'QA branch', 'code' => 'QA-PRA-'.$n, 'is_active' => true,
        ]);
        $token = 'tn_sandbox_'.str_repeat((string) $n, 64);
        DB::table('connect_api_grants')->insert([
            'company_id' => $company->id, 'branch_id' => $branch, 'environment' => 'sandbox',
            'service' => 'pra_eims', 'token_hash' => hash('sha256', $token), 'generation' => 1,
        ]);

        return [$company, $branch, $token];
    }

    private function record(Company $company, string $external, bool $intended, ?int $branch = null): object
    {
        $branch ??= (int) DB::table('branches')->where('company_id', $company->id)->value('id');
        $identity = new InvoiceIdentity($company->id, $branch, 'sandbox', 'pra_eims', $external);

        return app(InvoiceInbox::class)->receive($identity, ['external_invoice_id' => $external, 'total' => '100.00'], $intended);
    }

    private function assertDenied(int $status, callable $call): void
    {
        try {
            $call();
            self::fail('Expected deny.');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }
}
