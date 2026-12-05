<?php

namespace Tests\Feature;

use App\Models\{AdminUser, Company, PosImsProfile};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FbrPosSandboxProbeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://esp.fbr.gov.pk:8244/FBR/v1/api/Live/PostData';
    private const TOKEN = 'fixture-only-test-credential';
    private Company $company;
    private PosImsProfile $profile;
    private string $page;
    private array $form = ['confirm' => '1', 'pos_id' => '845102'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['pra_di_sandbox.enabled' => true, 'pra_di_sandbox.hosted_enabled' => false,
            'pra_di_sandbox.paid_addon_policy_starts_at' => null]);
        $this->company = $this->company('8419001');
        $this->profile = PosImsProfile::create([
            'company_id' => $this->company->id, 'enabled' => true, 'environment' => 'production',
            'connection_mode' => 'fiscal_device', 'production_pos_id' => '1234', 'production_token' => 'fixture-live-never-use',
            'sandbox_pos_id' => '845102', 'sandbox_token' => self::TOKEN,
        ]);
        $this->page = route('saas.admin.companies.fbr-pos-sandbox', $this->company->id);
    }

    private function company(string $ntn): Company
    {
        return Company::create(['name' => 'Demo '.$ntn, 'product_type' => 'pos', 'pos_integration_mode' => 'pra',
            'ntn' => $ntn, 'status' => 'approved', 'company_status' => 'active']);
    }

    private function admin(string $role = 'super_admin'): void
    {
        $this->actingAs(AdminUser::create(['name' => 'Demo admin', 'role' => $role,
            'email' => $role.'@probe.example.test', 'password' => 'fixture-password']), 'admin');
    }

    private function evidence(): object
    {
        return DB::table('fbr_pos_sandbox_probes')->where('company_id', $this->company->id)->firstOrFail();
    }

    public function test_only_the_selected_sandbox_receives_one_fresh_cash_invoice(): void
    {
        $other = $this->company('8419002');
        PosImsProfile::create(['company_id' => $other->id, 'sandbox_token' => 'other-sandbox', 'sandbox_pos_id' => '772211']);
        $before = $this->profile->fresh()->getRawOriginal();
        $this->admin();
        Http::fake([self::URL => Http::response(['Code' => 100, 'InvoiceNumber' => '000003715002'])]);
        $this->get($this->page)->assertOk()->assertSee('845102')->assertSee('Send Rs. 1')->assertDontSee(self::TOKEN);
        Http::assertNothingSent();
        $this->post($this->page, $this->form)->assertStatus(303)->assertRedirect($this->page);
        $this->post($this->page, $this->form)->assertStatus(303);
        $e = $this->evidence();
        Http::assertSent(function (Request $r) use ($e) {
            $p = $r->data();
            return $r->method() === 'POST' && $r->url() === self::URL
                && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $p['POSID'] === 845102 && $p['USIN'] === $e->usin && str_starts_with($p['USIN'], 'TN-SB-')
                && $p['InvoiceNumber'] === '' && $p['BuyerName'] === '' && $p['BuyerCNIC'] === ''
                && $p['InvoiceType'] === 1 && $p['PaymentMode'] === 1 && $p['TotalBillAmount'] == 1
                && $p['TotalSaleValue'] + $p['TotalTaxCharged'] == 1 && count($p['Items']) === 1
                && $p['Items'][0]['Quantity'] === 1 && $p['RefUSIN'] === null;
        });
        Http::assertSentCount(1);
        $this->assertSame('fiscalized', $e->outcome);
        $this->assertEquals(200, $e->http_status);
        $this->assertSame('100', $e->fbr_code);
        $this->assertSame('000003715002', $e->fiscal_number);
        $this->get($this->page)->assertOk()->assertSee('000003715002')->assertDontSee('type="submit" class="tn-admin-action', false);
        $this->get(route('saas.admin.companies.fbr-pos-sandbox', $other->id))->assertDontSee($e->usin);
        $this->assertSame($before, $this->profile->fresh()->getRawOriginal());
        $this->assertDatabaseCount('pos_ims_submissions', 0);
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('fbr_pos_sandbox_probes', 1);
    }

    #[DataProvider('unconfirmed')]
    public function test_actual_response_is_recorded_without_claiming_fiscalization(int $status, string $body, ?string $code, string $display): void
    {
        $this->admin();
        Http::fake([self::URL => Http::response($body, $status, ['Location' => 'https://example.invalid/never-follow'])]);
        $this->post($this->page, $this->form)->assertStatus(303);
        $e = $this->evidence();
        $this->assertEquals($status, $e->http_status);
        $this->assertSame($code, $e->fbr_code);
        $this->assertNull($e->fiscal_number);
        $this->assertSame('unconfirmed', $e->outcome);
        $this->assertStringContainsString($display, $e->response_body);
        $this->get($this->page)->assertOk()->assertSee($display)->assertDontSee(self::TOKEN);
        Http::assertSentCount(1);
    }

    public static function unconfirmed(): iterable
    {
        yield '112 is evidence only for this POS' => [200, '{"Code":112,"Response":"Not allowed"}', '112', 'Not allowed'];
        yield 'HTML error is escaped' => [401, '<b>Denied</b>', null, '<b>Denied</b>'];
        yield 'redirect is not acceptance' => [302, '{"Code":100,"InvoiceNumber":"12345678"}', '100', '12345678'];
        yield 'missing number' => [200, '{"Code":100}', '100', '{"Code":100}'];
        yield 'zeros are not a fiscal number' => [200, '{"Code":100,"InvoiceNumber":"000000"}', '100', '000000'];
        yield 'conflicting numbers' => [200, '{"Code":100,"InvoiceNumber":"123456","FBRInvoiceNumber":"987654"}', '100', '987654'];
        yield 'reflected token withheld' => [403, '{"error":"'.self::TOKEN.'"}', null, 'credential in response'];
        yield 'oversize' => [200, str_repeat('x', 16385), null, 'incomplete or non-text'];
    }

    public function test_connection_failure_or_an_existing_claim_cannot_replay(): void
    {
        $this->admin();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new \Illuminate\Http\Client\ConnectionException('fixture only');
        });
        $this->post($this->page, $this->form)->assertStatus(303);
        $this->post($this->page, $this->form)->assertStatus(303);
        $this->assertSame('no_response', $this->evidence()->outcome);
        $this->assertNull($this->evidence()->http_status);
        DB::table('fbr_pos_sandbox_probes')->where('company_id', $this->company->id)->update(['outcome' => 'reserved']);
        $this->post($this->page, $this->form)->assertStatus(303);
        $this->assertSame(1, $attempts);
    }

    public function test_wrong_pos_missing_credentials_and_override_inputs_cannot_send(): void
    {
        $this->admin();
        Http::fake();
        $this->postJson($this->page, ['pos_id' => '845102'])->assertUnprocessable();
        $this->postJson($this->page, $this->form + ['environment' => 'production'])->assertUnprocessable();
        $this->postJson($this->page, ['confirm' => '1', 'pos_id' => '99119'])->assertStatus(409);
        $this->profile->update(['sandbox_url' => 'https://example.invalid/unsuitable']);
        $this->postJson($this->page, $this->form)->assertUnprocessable()->assertJsonValidationErrors('sandbox_url');
        $this->profile->update(['sandbox_url' => null, 'sandbox_token' => null]);
        $this->get($this->page)->assertOk()->assertSee('before the test can run');
        $this->post($this->page, $this->form)->assertStatus(409);
        $this->company->update(['company_status' => 'suspended']);
        $this->postJson($this->page, $this->form)->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('fbr_pos_sandbox_probes', 0);
    }

    public function test_disabled_fiscal_setup_or_expired_entitlement_cannot_dispatch(): void
    {
        $this->admin();
        Http::fake();
        config(['pra_di_sandbox.enabled' => false]);
        $this->postJson($this->page, $this->form)->assertNotFound();
        config(['pra_di_sandbox.enabled' => true, 'pra_di_sandbox.paid_addon_policy_starts_at' => '2024-01-01']);
        $this->postJson($this->page, $this->form)->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('fbr_pos_sandbox_probes', 0);
    }

    public function test_a_competing_reservation_wins_before_any_http_request(): void
    {
        $this->admin();
        Http::fake();
        $inserted = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$inserted) {
            if ($inserted || !str_starts_with($sql, 'insert into "fbr_pos_sandbox_probes"')) return;
            $inserted = true;
            DB::table('fbr_pos_sandbox_probes')->insert([
                'company_id' => $this->company->id, 'admin_id' => auth('admin')->id(), 'pos_id' => '845102',
                'usin' => 'TN-SB-OTHER-WORKER', 'outcome' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->post($this->page, $this->form)->assertStatus(303);
        $this->assertTrue($inserted);
        $this->assertSame('TN-SB-OTHER-WORKER', $this->evidence()->usin);
        Http::assertNothingSent();
    }

    public function test_guest_and_non_owner_cannot_access_or_send(): void
    {
        Http::fake();
        $this->get($this->page)->assertRedirect();
        $this->post($this->page, $this->form)->assertRedirect();
        $this->admin('support');
        $this->get($this->page)->assertForbidden();
        $this->post($this->page, $this->form)->assertForbidden();
        Http::assertNothingSent();
    }
}
