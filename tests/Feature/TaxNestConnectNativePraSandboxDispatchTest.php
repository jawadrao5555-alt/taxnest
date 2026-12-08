<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\TaxNestConnect\NativePraSandboxAttempt;
use App\Services\TaxNestConnect\NativePraSandboxDispatch;
use App\Services\TaxNestConnect\NativePraSandboxOutcome;
use App\Services\TaxNestConnect\NativePraSandboxReceipt;
use chillerlan\QRCode\QRCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxNestConnectNativePraSandboxDispatchTest extends TestCase
{
    public function test_sandbox_submission_commits_before_io_and_only_recovers_the_original(): void
    {
        // A real commit is the contract under test. RefreshDatabase's wrapping
        // transaction would mask a send before the hold became durable.
        $this->artisan('migrate:fresh')->assertSuccessful();
        $holdMigration = require database_path('migrations/2027_01_01_000144_create_connect_pra_attempts.php');
        $outcomeMigration = require database_path('migrations/2027_01_01_000146_add_connect_pra_outcomes.php');
        $outcomeMigration->down();
        self::assertFalse(Schema::hasColumn('connect_pra_attempts', 'outcome_encrypted'));
        $holdMigration->down();
        self::assertFalse(Schema::hasTable('connect_pra_attempts'));
        $holdMigration->up();
        $outcomeMigration->up();
        self::assertTrue(Schema::hasColumns('connect_pra_attempts', ['request_encrypted', 'outcome_encrypted', 'fiscal_key']));
        $company = Company::create(['ntn' => '9990989', 'name' => 'Synthetic PRA', 'product_type' => 'pos',
            'status' => 'approved', 'company_status' => 'active', 'pra_environment' => 'sandbox',
            'pra_pos_id' => '123', 'pra_reporting_enabled' => true, 'agent_enabled' => false,
            'pra_connection_mode' => 'cloud']);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Synthetic branch', 'code' => 'QA-PRA-CLOUD', 'is_active' => true,
        ]);
        $profile = ['pos_id' => 123, 'services' => ['SVC' => ['pct' => '01234567', 'rate' => '16.00', 'name' => 'Approved service']]];
        $token = 'tn_sandbox_'.str_repeat('7', 64);
        $grant = DB::table('connect_api_grants')->insertGetId(['company_id' => $company->id,
            'branch_id' => $branch, 'environment' => 'sandbox', 'service' => 'pra_eims',
            'token_hash' => hash('sha256', $token)]);
        $invoice = ['schema_version' => 'connect-ims-v1', 'external_invoice_id' => 'EXT-1',
            'issued_at' => '2026-12-03T09:00:00+00:00', 'currency' => 'PKR',
            'subtotal' => '100.00', 'tax_amount' => '16.00', 'discount_amount' => '0.00',
            'invoice_total' => '116.00', 'received_amount' => '116.00', 'payment_method' => 'card',
            'lines' => [['item_type' => 'service', 'item_code' => 'SVC', 'item_name' => 'Guest description',
                'quantity' => '2.000', 'unit_price' => '50.00', 'tax_rate' => '16.00', 'tax_amount' => '16.00',
                'discount_amount' => '0.00', 'line_total' => '116.00']]];
        $reply = 'accept';
        $sends = 0;
        Http::fake(function (Request $request) use (&$reply, &$sends) {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('POST', $request->method());
            self::assertSame('https://ims.pral.com.pk/ims/sandbox/api/Live/PostData', $request->url());
            self::assertSame(123, $request['POSID']);
            self::assertStringStartsWith('TC-', $request['USIN']);
            $hold = DB::table('connect_pra_attempts')->where('merchant_reference', $request['USIN'])->first();
            self::assertSame(Crypt::decryptString($hold->request_encrypted), $request->body());
            self::assertSame('2026-12-03T14:00:00', $request['DateTime']);
            self::assertSame('Approved service', $request['Items'][0]['ItemName']);
            self::assertSame('01234567', $request['Items'][0]['PCTCode']);
            self::assertSame(116, $request['TotalBillAmount']);
            $sends++;
            return match ($reply) {
                'accept' => Http::response('{"Code":"100","InvoiceNumber":98765432100987654321}', 200, ['Content-Type' => 'application/json']),
                'reject' => Http::response(['Code' => '112']),
                'conflict' => Http::response(['Code' => '100', 'InvoiceNumber' => 'QA-PRA-222333', 'USIN' => 'OTHER']),
                'failure' => Http::response(['Code' => '100', 'InvoiceNumber' => 'QA-PRA-222333'], 503),
                'timeout' => throw new ConnectionException('Synthetic timeout'),
            };
        });
        $service = app(NativePraSandboxDispatch::class);
        $recover = fn ($external) => app(NativePraSandboxAttempt::class)->recover($token, $external);
        config(['taxnest-connect.enabled' => true]);
        $this->denied(404, fn () => $service->submit($token, $invoice));
        config(['taxnest-connect.pra_cloud_sandbox' => true]);
        $this->denied(409, fn () => $service->submit($token, $invoice));
        config(['taxnest-connect.pra_sandbox_profiles' => [$company->id.':'.$branch => $profile]]);
        $this->denied(401, fn () => $service->submit(null, $invoice));
        $this->denied(503, fn () => DB::transaction(fn () => $service->submit($token, $invoice)));
        foreach (['pra_environment' => 'production', 'pra_connection_mode' => 'fiscal_device',
            'pra_proxy_url' => 'https://invalid.test', 'pra_pos_id' => '456', 'pra_reporting_enabled' => false] as $key => $invalid) {
            $original = $company->$key;
            $company->forceFill([$key => $invalid])->save();
            $this->denied(409, fn () => $service->submit($token, $invoice));
            $company->forceFill([$key => $original])->save();
        }
        $bad = $invoice;
        $bad['lines'][0]['pct_code'] = '99999999';
        $this->denied(422, fn () => $service->submit($token, $bad));
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        Http::assertNothingSent();

        $profile['receipt_brand'] = ['name' => 'Reviewed Brand', 'accent' => '#5b247a'];
        config(['taxnest-connect.pra_sandbox_profiles' => [$company->id.':'.$branch => $profile]]);
        self::assertSame('TaxNest Connect', NativePraSandboxReceipt::brand($company, $branch)['name']);
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'qa-render-1',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        self::assertSame('Reviewed Brand', NativePraSandboxReceipt::brand($company, $branch)['name']);
        $receipt = $service->submit($token, $invoice);
        self::assertSame('pra_accepted', $receipt['status']);
        self::assertSame('98765432100987654321', $receipt['fiscal_number']);
        self::assertSame($receipt['fiscal_number'], $receipt['qr_payload']);
        $print = fn ($external) => app(NativePraSandboxAttempt::class)->receiptHtml($token, $external);
        $html = $print('EXT-1');
        self::assertStringContainsString('PRA sandbox receipt', $html);
        self::assertStringContainsString('Reviewed Brand', $html);
        self::assertStringContainsString('116.00', $html);
        self::assertStringContainsString('98765432100987654321', $html);
        self::assertSame(1, preg_match('/src="data:image\/png;base64,([A-Za-z0-9+\/=]+)"/', $html, $matches));
        $bytes = base64_decode($matches[1], true);
        self::assertIsString($bytes);
        self::assertSame('98765432100987654321', (string) (new QRCode)->readFromBlob($bytes));
        self::assertStringNotContainsString('Guest description', $html);
        self::assertStringNotContainsString($token, $html);
        $profile['receipt_brand'] = ['name' => 'Changed Brand', 'accent' => '#123456'];
        config(['taxnest-connect.pra_sandbox_profiles' => [$company->id.':'.$branch => $profile]]);
        DB::table('scoped_product_entitlements')->where('source_reference', 'qa-render-1')->update(['revoked_at_epoch' => now()->timestamp]);
        self::assertSame($html, $print('EXT-1'));
        self::assertSame($receipt, $recover('EXT-1'));
        self::assertSame($receipt, $service->submit($token, $invoice));
        $this->denied(409, fn () => $service->submit($token, array_replace($invoice, ['payment_method' => 'cash'])));
        self::assertSame(1, $sends);
        foreach (['reject' => 'provider_rejected', 'timeout' => 'verification_pending', 'conflict' => 'verification_pending',
            'failure' => 'verification_pending', 'accept' => 'verification_pending'] as $reply => $expected) {
            $next = array_replace($invoice, ['external_invoice_id' => 'OTHER-'.$reply]);
            $before = $sends;
            $state = $service->submit($token, $next);
            self::assertSame($expected, $state['status']);
            self::assertNull($state['fiscal_number']);
            self::assertNull($state['qr_payload']);
            self::assertSame($state, $recover($next['external_invoice_id']));
            $this->denied(409, fn () => $print($next['external_invoice_id']));
            self::assertSame($state, $service->submit($token, $next));
            self::assertSame($before + 1, $sends);
        }
        // An administrator/database restore lost an attempt. The old inbox
        // must never recreate its send permission.
        $orphan = DB::table('connect_invoice_inbox')->where('reference', $state['reference'])->value('id');
        DB::table('connect_pra_attempts')->where('inbox_id', $orphan)->delete();
        self::assertSame('verification_pending', $service->submit($token, $next)['status']);
        self::assertSame(6, $sends);
        config(['taxnest-connect.enabled' => false, 'taxnest-connect.pra_cloud_sandbox' => false]);
        $this->denied(404, fn () => $service->submit($token, $invoice));
        $company->update(['pra_environment' => 'production']);
        self::assertSame($receipt, $recover('EXT-1'));
        self::assertSame($html, $print('EXT-1'));
        $holds = DB::table('connect_pra_attempts');
        $first = (clone $holds)->orderBy('id')->first();
        $other = (clone $holds)->where('id', '!=', $first->id)->first();
        (clone $holds)->where('id', $first->id)->update(['request_encrypted' => $other->request_encrypted]);
        self::assertSame('verification_pending', $recover('EXT-1')['status']);
        $this->denied(409, fn () => $print('EXT-1'));
        (clone $holds)->where('id', $first->id)->update(['request_encrypted' => $first->request_encrypted]);
        self::assertSame($receipt, $recover('EXT-1'));
        $envelope = $first->outcome_encrypted;
        DB::table('connect_pra_attempts')->where('outcome_encrypted', null)->update(['outcome_encrypted' => $envelope]);
        self::assertSame('verification_pending', $recover('OTHER-timeout')['status']);
        DB::table('connect_api_grants')->where('id', $grant)->update(['token_hash' => null]);
        $this->denied(401, fn () => $recover('EXT-1'));
        $this->denied(401, fn () => $print('EXT-1'));
        foreach ([$outcomeMigration, $holdMigration] as $migration) {
            try {
                $migration->down();
                self::fail('Cannot erase the saved PRA evidence on rollback.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('exist', $e->getMessage());
            }
        }
        self::assertSame($first->outcome_encrypted, DB::table('connect_pra_attempts')->where('id', $first->id)->value('outcome_encrypted'));
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('pra_logs', 0);
        self::assertSame(6, $sends);
    }

    public function test_ambiguous_code_reference_or_identity_never_mints_a_receipt(): void
    {
        $payload = ['USIN' => 'TC-abc123', 'POSID' => 123];
        foreach (['9876543210123', '98765432100987654321'] as $digits) {
            self::assertSame($digits, NativePraSandboxOutcome::fromBody('{"Code":"100","InvoiceNumber":'.$digits.'}', $payload)['number']);
        }
        foreach (['1.23456e15', '9876543.0', '0', '-9876543', '9876543210123456789012345678901'] as $invalid) {
            self::assertNull(NativePraSandboxOutcome::fromBody('{"Code":"100","InvoiceNumber":'.$invalid.'}', $payload));
        }
        foreach ([
            null, [], ['Code' => 100], ['InvoiceNumber' => 'QA-PRA-123456'],
            ['Code' => 100, 'InvoiceNumber' => 'Error-000'], ['Code' => 500],
            ['Code' => '112', 'InvoiceNumber' => 'QA-PRA-123456'],
            ['Code' => '100', 'InvoiceNumber' => 'QA-PRA-123456', 'code' => '101'],
            ['Code' => '100', 'InvoiceNumber' => 'QA-PRA-123456', 'POSID' => '124'],
            ['Code' => '100', 'InvoiceNumber' => 'TC-abc123'],
        ] as $response) {
            self::assertNull(NativePraSandboxOutcome::interpret($response, $payload));
        }
    }

    private function denied(int $status, callable $action): void
    {
        try {
            $action();
            self::fail('The operation should have been denied.');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }
}
