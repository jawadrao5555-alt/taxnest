<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\SupportCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminSupportCasePaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_equal_update_times_preserve_every_scoped_case_across_pages(): void
    {
        $actor = AdminUser::create([
            'name' => 'Fixture Operator', 'email' => 'pager@example.invalid',
            'password' => Hash::make(Str::random(64)), 'role' => 'super_admin',
        ]);
        $this->actingAs($actor, 'admin');
        $company = Company::create(['name' => 'Pager A', 'ntn' => uniqid('CAP'), 'product_type' => 'di']);
        $other = Company::create(['name' => 'Pager B', 'ntn' => uniqid('CAP'), 'product_type' => 'di']);
        $stamp = now()->setMicrosecond(0);
        $make = function (Company $tenant, int $uid, string $status, string $subject) use ($actor, $stamp): int {
            $case = new SupportCase([
                'company_id' => $tenant->id, 'assigned_admin_id' => $actor->id,
                'opened_by_admin_id' => $actor->id, 'source_box' => 'inbox',
                'source_uid' => $uid, 'subject' => $subject, 'status' => $status,
                'priority' => SupportCase::PRIORITY_NORMAL, 'opened_at' => $stamp,
            ]);
            $case->created_at = $stamp;
            $case->updated_at = $stamp;
            $case->saveOrFail();

            return (int) $case->id;
        };

        $ids = [];
        foreach (range(1, 51) as $n) {
            $ids[] = $make($company, $n, SupportCase::STATUS_OPEN, sprintf('Scoped-%03d', $n));
        }
        $make($other, 52, SupportCase::STATUS_OPEN, 'Foreign-only');
        $make($company, 53, SupportCase::STATUS_RESOLVED, 'Resolved-only');
        $make($company, 54, SupportCase::STATUS_REOPENED, 'Reopened-only');
        $this->assertSame(1, SupportCase::whereKey($ids)->distinct()->count('updated_at'));
        rsort($ids, SORT_NUMERIC);
        $url = route('saas.admin.support-cases', ['company_id' => $company->id, 'status' => 'open']);
        $seen = [];
        foreach ([1, 2] as $page) {
            $db = DB::connection();
            $db->flushQueryLog();
            $db->enableQueryLog();
            try {
                $response = $this->get($url)->assertOk()->assertViewIs('saas-admin.support-inbox.cases-index');
                $queries = $db->getQueryLog();
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            // Check the executed list SELECT even if the test engine happens to return ties in ID order.
            $ordered = false;
            foreach ($queries as $query) {
                $sql = strtolower(str_replace(['"', chr(96), '[', ']'], '', $query['query']));
                if (preg_match('/^\s*select\s+\*\s+from\s+support_cases\b.*\blimit\s+50(?:\s+offset\s+\d+)?\s*$/s', $sql)
                    && preg_match('/\bfrom\s+support_cases\b.*\border\s+by\s+(?:support_cases\.)?updated_at\s+desc\s*,\s*(?:support_cases\.)?id\s+desc\b/s', $sql)) {
                    $ordered = true;
                    break;
                }
            }
            $this->assertTrue($ordered, "Missing deterministic support case ordering on page $page");
            $cases = $response->viewData('cases');
            $this->assertSame(51, $cases->total());
            $this->assertSame($page, $cases->currentPage());
            $actual = array_map('intval', $cases->getCollection()->pluck('id')->all());
            $this->assertSame(array_slice($ids, ($page - 1) * 50, 50), $actual);
            array_push($seen, ...$actual);
            $response->assertDontSeeText('Foreign-only')->assertDontSeeText('Resolved-only')
                ->assertDontSeeText('Reopened-only')->assertSeeTextInOrder($cases->pluck('subject')->all());
            foreach ($actual as $id) {
                $response->assertSee('href="'.e(route('saas.admin.support-cases.show', $id)).'"', false);
            }
            if ($page === 1) {
                $url = $cases->nextPageUrl();
                $this->assertNotNull($url);
                $response->assertSee($url);
                parse_str(parse_url($url, PHP_URL_QUERY), $query);
                $this->assertSame((string) $company->id, $query['company_id']);
                $this->assertSame('open', $query['status']);
                $this->assertSame('2', $query['page']);
            } else {
                $this->assertNull($cases->nextPageUrl());
            }
        }
        $this->assertSame($ids, $seen);
        $this->assertCount(51, array_unique($seen));

        // A smaller ID with a newer update must outrank every tied row.
        $newest = $ids[50];
        DB::table('support_cases')->where('id', $newest)->update(['updated_at' => $stamp->copy()->addMinute()]);
        $firstUrl = route('saas.admin.support-cases', ['company_id' => $company->id, 'status' => 'open']);
        $first = $this->get($firstUrl)->assertOk()->viewData('cases');
        $this->assertSame(array_merge([$newest], array_slice($ids, 0, 49)),
            array_map('intval', $first->getCollection()->pluck('id')->all()));

        // Archived-company history is intentionally included via withTrashed().
        DB::table('companies')->where('id', $other->id)->update(['deleted_at' => $stamp]);
        $archive = $this->get(route('saas.admin.support-cases', ['company_id' => $other->id, 'status' => 'open']))
            ->assertOk()->assertSeeText('Foreign-only')->assertDontSeeText('Scoped-001');
        $this->assertSame(1, $archive->viewData('cases')->total());

        // Keep the original authenticated session while changing the persisted role.
        foreach (['support', 'admin', 'viewer'] as $role) {
            DB::table('admin_users')->where('id', $actor->id)->update(['role' => $role]);
            $this->get($url)->assertForbidden()->assertDontSeeText('Scoped-001')->assertDontSeeText('Foreign-only');
        }
    }
}
