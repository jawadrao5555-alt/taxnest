<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\SupportCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminSupportCaseOwnerSelectionTest extends TestCase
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

    public function test_case_with_ineligible_owner_requires_explicit_replacement(): void
    {
        $actor = AdminUser::create(['name' => 'Alpha', 'role' => 'super_admin', 'email' => 'alpha@example.invalid', 'password' => 'unused']);
        $owner = AdminUser::create(['name' => 'Beta', 'role' => 'admin', 'email' => 'beta@example.invalid', 'password' => 'unused']);
        $company = Company::create(['name' => 'Fixture', 'product_type' => 'di', 'ntn' => '1234567']);
        $case = SupportCase::create([
            'company_id' => $company->id, 'assigned_admin_id' => $owner->id, 'opened_by_admin_id' => $actor->id,
            'source_box' => 'INBOX', 'source_uid' => 4321, 'source_message_id' => 'fixture@example.invalid',
            'subject' => 'Synthetic', 'status' => 'open', 'priority' => 'normal', 'opened_at' => now(),
        ]);
        $show = route('saas.admin.support-cases.show', $case);
        $assign = route('saas.admin.support-inbox.case.assign', $case);
        $selector = function () use ($show) {
            $html = $this->get($show)->assertOk()->getContent();
            $doc = new \DOMDocument();
            $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            return new \DOMXPath($doc);
        };
        $this->actingAs($actor, 'admin');
        $options = '//select[@id="case-owner" and @required]/option';
        self::assertSame((string) $owner->id, $selector()->evaluate("string({$options}[@selected]/@value)"));
        $renderMessage = function (array $old) use ($case) {
            session()->put('_old_input', $old);
            $html = view('saas-admin.support-inbox.show', [
                'box' => 'inbox', 'supportCase' => $case->fresh(), 'supportCompanies' => collect(),
                'supportOwners' => AdminUser::whereIn('role', ['admin', 'super_admin'])->orderBy('name')->get(),
                'caseDraft' => [], 'replyDraft' => null,
                'message' => [
                    'subject' => 'Synthetic', 'uid' => 4321, 'from_name' => 'Fixture',
                    'from_email' => 'fixture@example.invalid', 'to_email' => 'support@example.invalid',
                    'date' => null, 'message_id' => 'fixture@example.invalid', 'references' => '',
                    'html' => '', 'text' => '', 'attachments' => [],
                ],
            ])->render();
            session()->forget('_old_input');
            $doc = new \DOMDocument();
            $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $x = new \DOMXPath($doc);
            $path = '//select[@id="support-owner" and @required]/option';
            self::assertSame(1, $x->query($path.'[1][@value="" and not(@disabled)]')->length);
            self::assertLessThanOrEqual(1, $x->query($path.'[@selected]')->length);
            return $x->evaluate('string('.$path.'[@selected]/@value)');
        };
        self::assertSame((string) $owner->id, $renderMessage([]));
        foreach ([$actor->id, (string) $actor->id] as $id) {
            self::assertSame((string) $actor->id, $renderMessage(['assigned_admin_id' => $id]));
        }
        foreach ([[17], [], true, false, null, '', '0', -1, 1.5, '17oops', $actor->id.'oops',
            '0'.$owner->id, '+'.$owner->id, ' '.$owner->id, $owner->id.'.0', '999999999999999999999'] as $bad) {
            self::assertSame('', $renderMessage(['assigned_admin_id' => $bad]));
        }
        $this->withSession(['_old_input' => ['assigned_admin_id' => [17]]]);
        self::assertSame((string) $owner->id, $selector()->evaluate("string({$options}[@selected]/@value)"));
        $this->post($assign, ['assigned_admin_id' => $owner->id, 'priority' => 'high'])->assertRedirect();
        self::assertSame($owner->id, (int) $case->fresh()->assigned_admin_id);
        self::assertSame('high', $case->fresh()->priority);
        DB::table('admin_users')->where('id', $owner->id)->update(['role' => 'support']);
        self::assertSame('', $renderMessage([]));
        self::assertSame('', $renderMessage(['assigned_admin_id' => $owner->id]));
        $x = $selector();
        self::assertSame(1, $x->query($options.'[1][@value="" and not(@disabled)]')->length);
        self::assertSame(0, $x->query($options.'[@selected]')->length);
        $this->postJson($assign, ['assigned_admin_id' => '', 'priority' => 'urgent'])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_admin_id');
        $this->postJson($assign, ['assigned_admin_id' => $owner->id])->assertNotFound();
        self::assertSame('high', $case->fresh()->priority);
        self::assertSame($owner->id, (int) $case->fresh()->assigned_admin_id);
        $this->post($assign, ['assigned_admin_id' => $actor->id, 'priority' => 'high'])->assertRedirect();
        self::assertSame($actor->id, (int) $case->fresh()->assigned_admin_id);
        DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'admin']);
        $this->actingAs($actor, 'admin')->postJson($assign, ['assigned_admin_id' => $actor->id, 'priority' => 'low'])->assertForbidden();
        self::assertSame('high', $case->fresh()->priority);
    }
}
