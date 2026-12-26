<?php

namespace Tests\Feature;

use App\Models\{AdminUser, MadadgarMessage};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MadadgarAdminTranscriptTest extends TestCase
{
    use RefreshDatabase;

    public function test_rendered_links_and_legacy_bookmarks_resolve_one_company_and_user_only(): void
    {
        $this->actingAs(AdminUser::create([
            'name' => 'Synthetic support',
            'email' => 'transcripts@example.test',
            'password' => bcrypt('SyntheticOnly123!'),
            'role' => 'support',
        ]), 'admin');
        $sid = 'f002d07b-a8ab-4836-bb14-c53758edd396';
        $path = '/admin/madadgar-chats';
        $legacy = $path.'?session='.$sid;
        $groups = [[501, 601, 'First transcript'], [501, 602, 'Second transcript'], [502, 603, 'Third transcript']];
        foreach ($groups as [$company, $user, $body]) {
            MadadgarMessage::create([
                'company_id' => $company, 'user_id' => $user, 'session_id' => $sid,
                'role' => 'user', 'content' => $body,
            ]);
            if ($user === 601) {
                $this->get($legacy)->assertOk()->assertSeeText($body);
            }
        }

        $list = $this->get($path)->assertOk();
        foreach ($groups as [$company, $user, $body]) {
            $link = route('admin.madadgar-chats', ['session' => $sid, 'company_id' => $company, 'user_id' => $user]);
            $list->assertSee('href="'.e($link).'"', false);
            $response = $this->get($link)->assertOk()->assertSeeText($body);
            $this->assertSame([$body], $response->viewData('activeMessages')->pluck('content')->all());
            $this->assertSame(1, substr_count($response->getContent(), 'bg-purple-50 dark:bg-purple-900/10'));
        }

        foreach (['', '&company_id=501', '&user_id=601', '&company_id=502&user_id=601',
            '&company_id=501&user_id=', '&company_id[]=501&user_id=601'] as $suffix) {
            $this->get($legacy.$suffix)->assertRedirect('/admin/dashboard')->assertSessionHas('error');
            $this->getJson($legacy.$suffix)->assertNotFound()->assertExactJson(['error' => 'Resource not found.']);
        }
    }
}
