<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\CompanyGroup;
use App\Models\CompanyGroupMember;
use App\Models\CompanyIdentityKey;
use App\Models\Franchise;
use App\Models\SupportCase;
use App\Services\CompanyGroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminSearchAndReviewListsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        self::assertSame('testing', config('app.env'));
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertEmpty(config('database.connections.sqlite.url'));
        self::assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    private function loginFor(string $url): AdminUser
    {
        $this->get($url)->assertRedirect('/admin/login');
        $actor = AdminUser::create([
            'name' => 'Fixture Operator', 'role' => 'super_admin',
            'email' => 'lists@example.invalid', 'password' => Hash::make(Str::random(48)),
        ]);
        $this->actingAs($actor, 'admin');

        return $actor;
    }

    public function test_phone_lookup_adds_only_exact_normalized_phone_keys(): void
    {
        $url = route('saas.admin.groups');
        $actor = $this->loginFor($url);
        CompanyGroupService::flushSchemaCache();
        $number = '3004827316';
        self::assertSame($number, CompanyGroupService::normalizeValue('phone', '+92 300 4827316'));
        self::assertNull(CompanyGroupService::normalizeValue('phone', '03001234567'));
        $ids = [];
        foreach ([['phone', $number], ['ntn', $number], ['phone', '8'.$number]] as $i => [$type, $key]) {
            $company = Company::withoutEvents(fn () => Company::create([
                'name' => 'Office '.$i, 'ntn' => 'LST000'.$i, 'product_type' => 'di',
                'phone' => $i === 0 ? $number : null,
            ]));
            $group = CompanyGroup::create(['code' => 'GRP-L0'.$i, 'name' => 'List '.$i]);
            $ids[] = $group->id;
            CompanyGroupMember::create(['company_id' => $company->id, 'company_group_id' => $group->id,
                'match_type' => 'seed', 'strength' => 'seed', 'is_manual' => false]);
            CompanyIdentityKey::create(['company_id' => $company->id, 'key_type' => $type, 'key_value' => $key]);
        }
        $state = fn () => [
            DB::table('company_group_members')->orderBy('company_id')->get()->toJson(),
            DB::table('company_identity_keys')->orderBy('company_id')->get()->toJson(),
        ];
        $before = $state();
        $all = array_reverse($ids);
        $resync = 'action="'.route('saas.admin.groups.resync').'"';
        foreach (['support' => false, 'viewer' => false, 'admin' => true, 'super_admin' => true] as $role => $canManage) {
            DB::table('admin_users')->where('id', $actor->id)->update(['role' => $role]);
            $this->actingAs($actor->fresh(), 'admin');
            foreach ([
                ['0300-4827316', [$ids[0]]], ['+92 300 4827316', [$ids[0]]],
                ['0092 (300) 4827316', [$ids[0]]], ['083004827316', [$ids[2]]],
                [$number, $all], ['4827', $all], ['0', $all], ['Ref03004827316', []],
                ['03004827317', []], ['03004827316'.str_repeat('8', 200), []],
            ] as [$query, $expected]) {
                $page = $this->get($url.'?q='.rawurlencode($query))->assertOk()
                    ->assertViewHas('q', $query)->assertViewHas('canManageCompanyLifecycle', $canManage);
                self::assertSame($expected, $page->viewData('groups')->getCollection()->modelKeys());
                self::assertSame($canManage, str_contains($page->getContent(), $resync));
                foreach ($expected as $id) {
                    $page->assertSee('href="'.route('saas.admin.groups.show', $id).'"', false);
                }
            }
        }
        self::assertSame($before, $state());
    }

    public function test_only_live_pending_reviews_consume_the_twenty_slots(): void
    {
        $url = route('saas.admin.franchises');
        $actor = $this->loginFor($url);
        $office = Franchise::create(['name' => 'Sample Branch', 'email' => 'office@example.invalid',
            'phone' => '111', 'status' => 'active', 'commission_rate' => 5, 'password' => Str::random(48)]);
        $base = now()->subHours(2);
        $ids = [];
        $seed = function (int $i) use (&$ids, $office, $base): void {
            $status = [23 => 'approved', 24 => 'rejected'][$i] ?? 'pending';
            $company = Company::create(['name' => 'Review '.$i, 'ntn' => 'RVW000'.$i,
                'product_type' => 'di', 'franchise_id' => $office->id]);
            $ids[$i] = $company->id;
            DB::table('companies')->where('id', $company->id)->update([
                'status' => $status, 'company_status' => $status === 'approved' ? 'active' : $status,
                'deleted_at' => $i >= 3 && $i <= 22 ? now()->subMinute() : null,
            ]);
            if ($i !== 25) {
                $at = $base->copy()->addMinutes($i);
                DB::table('franchise_company_approvals')->insert(['company_id' => $company->id,
                    'franchise_id' => $office->id, 'approved_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
            }
        };
        $history = fn () => DB::table('franchise_company_approvals')->orderBy('id')->get()->toJson();
        $check = function (array $expected, bool $manage) use ($office, $url, &$ids) {
            $page = $this->get($url)->assertOk();
            $rows = $page->viewData('approvals');
            self::assertSame($expected, $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
            self::assertSame([$office->name], $rows->pluck('franchise_name')->unique()->values()->all());
            $link = fn ($id) => 'href="'.route('saas.admin.companies.show', $id).'"';
            $page->assertSeeInOrder(array_map($link, $expected), false);
            foreach (array_diff($ids, $expected) as $excluded) {
                $page->assertDontSee($link($excluded), false);
            }
            self::assertSame($manage, str_contains($page->getContent(), 'action="'.route('saas.admin.franchises.toggle', $office->id).'"'));
        };
        foreach (range(1, 25) as $slot) {
            $seed($slot);
        }
        $snapshot = $history();
        $check([$ids[2], $ids[1]], true);
        DB::table('companies')->where('id', $ids[22])->update(['deleted_at' => null]);
        $check([$ids[22], $ids[2], $ids[1]], true);
        self::assertSame($snapshot, $history());
        foreach (range(26, 46) as $slot) {
            $seed($slot);
        }
        $snapshot = $history();
        $expected = array_slice(array_reverse($ids), 0, 20);
        $check($expected, true);
        DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'support']);
        $check($expected, false);
        $this->actingAs($actor->fresh(), 'admin');
        $check($expected, false);
        self::assertSame($snapshot, $history());
    }

    private function links(string $html, string $selector): array
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $out = [];
        foreach ((new \DOMXPath($doc))->query($selector) as $link) {
            $label = trim($link->textContent);
            self::assertArrayNotHasKey($label, $out);
            $href = $link->getAttribute('href');
            self::assertSame(route('saas.admin.support-cases'), explode('?', $href, 2)[0]);
            $out[$label] = $href;
        }

        return $out;
    }

    public function test_support_status_links_and_first_page_retain_scope(): void
    {
        $url = route('saas.admin.support-cases');
        $actor = $this->loginFor($url);
        $uid = 0;
        foreach (['Maple', 'Ash'] as $name) {
            $company = Company::create(['name' => $name, 'ntn' => 'CASE'.$name, 'product_type' => 'di']);
            $ids[$name] = $company->id;
            foreach (['open', 'resolved', 'reopened'] as $status) {
                SupportCase::create(['company_id' => $company->id, 'opened_by_admin_id' => $actor->id,
                    'assigned_admin_id' => $actor->id, 'source_box' => 'inbox', 'source_uid' => ++$uid,
                    'subject' => $name.'-'.$status, 'status' => $status, 'priority' => SupportCase::PRIORITY_NORMAL,
                    'opened_at' => now()]);
            }
        }
        DB::table('companies')->where('id', $ids['Maple'])->update(['account_code' => 'TN93571']);
        DB::table('company_product_ids')->insert(['company_id' => $ids['Ash'], 'series' => 'P', 'serial' => 93572, 'code' => 'P93572']);
        foreach ([['0', []], ['', ['Maple', 'Ash']], [(string) $ids['Maple'], ['Maple']],
            ['00'.$ids['Ash'], ['Ash']], ['TN93571', ['Maple']], ['p93572', ['Ash']]] as [$scope, $names]) {
            $start = $this->get($url.'?status=open&page=2&company_id='.$scope)->assertOk();
            $tabs = $this->links($start->getContent(), '//nav[@aria-label="Support case status"]//a');
            self::assertEqualsCanonicalizing(['All', 'Open', 'Resolved', 'Reopened'], array_keys($tabs));
            foreach ($tabs as $label => $href) {
                parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
                $status = $label === 'All' ? null : strtolower($label);
                self::assertSame($scope === '' ? null : $scope, $params['company_id'] ?? null);
                self::assertSame($status, $params['status'] ?? null);
                self::assertArrayNotHasKey('page', $params);
                $page = $this->get($href)->assertOk();
                $expected = [];
                foreach ($names as $name) {
                    foreach ($status === null ? ['open', 'resolved', 'reopened'] : [$status] as $key) {
                        $expected[] = $name.'-'.$key;
                        $page->assertSeeText($name.'-'.$key);
                    }
                }
                self::assertEqualsCanonicalizing($expected, $page->viewData('cases')->pluck('subject')->all());
                self::assertSame(count($expected), $page->viewData('cases')->total());
                foreach (array_diff(['Maple', 'Ash'], $names) as $other) {
                    $page->assertDontSeeText($other.'-');
                }
            }
        }
        $stale = $this->get($url.'?status=resolved&company_id='.$ids['Maple'].'&page=2')->assertOk()
            ->assertSeeText('No support cases on this page.')->assertDontSeeText('No support cases in this view.');
        $links = $this->links($stale->getContent(), '//a[normalize-space(.)="View first page"]');
        self::assertCount(1, $links);
        $href = $links['View first page'];
        parse_str(parse_url($href, PHP_URL_QUERY), $params);
        self::assertSame('1', $params['page']);
        self::assertSame('resolved', $params['status']);
        self::assertSame((string) $ids['Maple'], $params['company_id']);
        $this->get($href)->assertOk()->assertSeeText('Maple-resolved')->assertDontSeeText('Ash-')
            ->assertDontSeeText('Maple-open')->assertDontSeeText('Maple-reopened')->assertDontSeeText('View first page');
        $this->get($url.'?company_id=0&page=2')->assertOk()->assertSeeText('No support cases in this view.')
            ->assertDontSeeText('View first page');
        foreach (['support', 'admin', 'viewer'] as $role) {
            DB::table('admin_users')->where('id', $actor->id)->update(['role' => $role]);
            $this->get($url)->assertForbidden()->assertDontSeeText('Maple-');
        }
    }
}
