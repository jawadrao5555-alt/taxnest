<?php

namespace Tests\Feature;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use App\Models\HrPayrollPeriod;
use App\Models\User;
use App\Services\HrDastakProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HrDastakExchangeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/hr/dastak/v1/exchange';
    private HrOrganization $org;
    private HrEmployee $staff;
    private User $owner;
    private string $token;
    private string $payKey;
    private array $p;
    private array $header;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 07:00:00', 'UTC'));
        $this->org = HrOrganization::create(['name' => 'Fictional office', 'timezone' => 'Asia/Karachi']);
        $this->owner = $this->member('owner');
        $this->staff = $this->org->employees()->create(['employee_number' => 'HR-1', 'full_name' => 'Test staff',
            'status' => 'active', 'joined_on' => '2026-01-01']);
        $this->token = bin2hex(random_bytes(32));
        $this->payKey = bin2hex(random_bytes(32));
        $this->p = [
            'organization_id' => $this->org->id, 'linked_company_id' => null,
            'site' => 'TEST-01', 'source_id' => 'gate-01', 'from' => '2026-11-01', 'until' => '2026-12-31',
            'approvals' => true, 'payroll' => true, 'actor_id' => $this->owner->id,
            'token_sha256' => hash('sha256', $this->token), 'salary_token_sha256' => hash('sha256', $this->payKey),
            'bindings' => [['employee_id' => $this->staff->id, 'person' => 1, 'number' => 'HR-1', 'code' => 'RS-1']],
        ];
        config(['dastak.profiles' => [$this->org->id => $this->p]]);
        $this->header = array_intersect_key($this->p, array_flip(['organization_id', 'linked_company_id', 'site', 'source_id']))
            + ['mapping_hash' => HrDastakProfile::mappingHash($this->p)];
        $this->postJson('/api/hr/dastak/v1/sync', $this->header + ['events' => []],
            ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }

    public function test_http_worker_decision_and_payroll_are_applied_only_in_the_enrolled_workspace(): void
    {
        $process = proc_open(['python3', '-B', base_path('tools/dastak/exchange_fixture.py')],
            [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 15);
            $write = static function (array $data) use ($pipes) {
                fwrite($pipes[0], json_encode($data, JSON_THROW_ON_ERROR)."\n");
                fflush($pipes[0]);
            };
            $mapping = array_intersect_key($this->p, array_flip(['organization_id','linked_company_id','site','from','until','bindings']));
            $write([$mapping, $this->token, $this->payKey]);
            foreach ([$this->token, $this->token, $this->token, $this->payKey, $this->payKey] as $index => $secret) {
                [$path, $raw] = json_decode((string) fgets($pipes[1]), true, 16, JSON_THROW_ON_ERROR);
                $this->assertSame(self::URL, $path);
                $response = $this->call('POST', $path, [], [], [], [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                ], $raw)->assertOk();
                if ($index === 0) {
                    $this->actingAs($this->owner, 'hr')->get($this->screen())->assertOk()
                        ->assertSee('بینک / office')->assertSee('Out for 5 min')->assertSee('Approve');
                    $this->decide($this->owner, 'approved', 'Approved')->assertRedirect();
                    $this->get($this->screen())->assertSee('Awaiting office confirmation');
                }
                $write($response->json());
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $code = proc_close($process);
        }
        $this->assertSame(0, $code);
        $this->assertDatabaseHas('hr_dastak_outings', ['state' => 'approved', 'decided_by' => $this->owner->id]);
        $this->assertDatabaseCount('hr_dastak_outings', 1);
        $this->assertDatabaseCount('hr_dastak_salaries', 1);
        $period = HrPayrollPeriod::where('organization_id', $this->org->id)->sole();
        $this->assertFalse($period->isApproved());
        $this->assertSame(5012500, (int) $period->lines()->sole()->net_minor);
        $this->assertNotNull(DB::table('hr_dastak_sources')->value('salary_complete_utc'));
    }

    public function test_decision_waits_for_confirmation_and_cannot_be_overwritten_on_retry(): void
    {
        $item = $this->requestItem();
        $this->send($item)->assertOk()->assertJsonPath('decision', null);
        $this->decide($this->owner, 'rejected', '')->assertSessionHasErrors('note');
        $admin = $this->member('hr_admin');
        $this->decide($admin, 'rejected', 'Please wait')->assertRedirect()->assertSessionHasNoErrors();
        $this->decide($this->owner, 'approved', '')->assertSessionHasErrors('decision');
        foreach ([1, 2] as $attempt) {
            $this->send($item)->assertOk()->assertJsonPath('decision.accept', false)
                ->assertJsonPath('decision.note', 'Please wait');
        }
        $this->send(array_replace($item, ['minutes' => 45]))->assertStatus(409);
        $this->send(array_replace($item, ['state' => 'approved', 'decided' => '11:45:00']))->assertOk();
        $this->get($this->screen())->assertSee('Office Approved · Review');
        $this->send($item)->assertStatus(409);
        $this->assertDatabaseHas('hr_dastak_outings', ['state' => 'approved', 'decision' => 'rejected']);
    }

    public function test_extensions_are_linked_to_their_exact_approved_request_and_timed_out_requests_stay_closed(): void
    {
        $exit = $this->requestItem();
        $extension = array_replace($exit, ['kind' => 'extension', 'parent' => 1, 'minutes' => 37, 'requested' => '11:55:00']);
        $this->send($extension)->assertStatus(409);
        $this->send(array_replace($exit, ['state' => 'approved', 'decided' => '11:48:00']))->assertOk();
        $this->send($extension)->assertOk();
        $this->actingAs($this->owner, 'hr')->get($this->screen())->assertOk()->assertSee('Extend by 37 min');
        $this->decide($this->owner, 'approved', '')->assertRedirect()->assertSessionHasNoErrors();
        $this->send($extension)->assertJsonPath('decision.accept', true);
        $this->send(array_replace($extension, ['state' => 'expired']))->assertOk();
        $this->assertDatabaseCount('hr_dastak_outings', 2);
        $this->assertDatabaseCount('hr_attendance_punches', 0);
    }

    public function test_self_approval_unauthorized_roles_and_stale_decisions_are_denied(): void
    {
        $this->send($this->requestItem())->assertOk();
        $this->decide($this->member('employee'), 'approved', '')->assertForbidden();
        $this->staff->update(['user_id' => $this->owner->id]);
        $this->decide($this->owner, 'approved', '')->assertForbidden();
        $admin = $this->member('hr_admin');
        $this->travel(4)->minutes();
        $this->decide($admin, 'approved', '')->assertSessionHasErrors('decision');
        $this->assertNull(DB::table('hr_dastak_outings')->value('decision'));
    }

    public function test_credential_separation_scope_limits_and_opt_in_are_enforced(): void
    {
        $item = $this->requestItem();
        $this->send(['kind' => 'salary_complete'])->assertUnauthorized();
        $this->send($item, $this->payKey)->assertUnauthorized();
        $this->send($item, null, ['site' => 'OTHER'])->assertForbidden();
        $this->send($item, null, ['receipt' => str_repeat('a', 64)])->assertUnprocessable();
        $this->send(array_replace($item, ['employee_id' => $this->staff->id + 3]))->assertForbidden();
        $this->send(array_replace($item, ['minutes' => 0]))->assertUnprocessable();
        $this->send(array_replace($item, ['minutes' => 1440]))->assertUnprocessable();
        config(['dastak.profiles.'.$this->org->id.'.approvals' => false]);
        $this->send($item)->assertForbidden();
        config(['dastak.profiles.'.$this->org->id.'.salary_token_sha256' => $this->p['token_sha256']]);
        $this->send(['kind' => 'salary_complete'])->assertUnauthorized();
        $this->assertDatabaseCount('hr_dastak_outings', 0);
    }

    private function member(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->org->memberships()->create(['user_id' => $user->id, 'role' => $role, 'active' => true]);
        return $user;
    }

    private function screen(): string
    {
        return route('hr.dastak.index', ['organization' => $this->org->id]);
    }

    private function decide(User $actor, string $decision, string $note): TestResponse
    {
        $row = DB::table('hr_dastak_outings')->orderByDesc('id')->first();
        $version = $row->request_hash;
        return $this->actingAs($actor, 'hr')->post(route('hr.dastak.decide',
            ['organization' => $this->org->id, 'outing' => $row->id]), compact('version', 'decision', 'note'));
    }

    private function requestItem(): array
    {
        return ['kind' => 'exit', 'id' => 1, 'parent' => 0, 'person' => 1, 'employee_id' => $this->staff->id,
            'day' => '2026-12-01', 'requested' => '11:42:00', 'expires' => 61200, 'minutes' => 5,
            'purpose' => 'Office work', 'reason' => 'Deposit', 'state' => 'pending', 'decided' => '', 'note' => ''];
    }

    private function send(array $item, ?string $key = null, array $overrides = []): TestResponse
    {
        ksort($item);
        $receipt = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
        return $this->postJson(self::URL, array_replace($this->header + compact('item', 'receipt'), $overrides),
            ['Authorization' => 'Bearer '.($key ?? $this->token)]);
    }
}
