<?php

namespace Tests\Feature;

use App\Models\HrOrganization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class HrShiftPickerTest extends TestCase
{
    use RefreshDatabase;

    public function test_shift_form_requires_an_active_employee_on_the_visible_directory_page(): void
    {
        $local = $this->workspace('Local fixture');
        $other = $this->workspace('Other fixture');
        $admin = $this->member($local, 'hr_admin');
        $manager = $this->member($local, 'manager');
        $employee = $this->member($local, 'employee');
        $outside = $this->member($other, 'hr_admin');
        $other->employees()->create(['employee_number' => '000', 'full_name' => 'Foreign fixture', 'status' => 'active']);
        $filters = ['from' => '2026-01-01', 'to' => '2026-01-07', 'attendance' => 'team'];
        $url = route('hr.organizations.show', ['organization' => $local->id] + $filters);
        $action = 'action="'.e(route('hr.shifts.store', ['organization' => $local->id])).'"';
        $message = 'No active employees on this directory page.';
        $this->actingAs($admin, 'hr')->get($url)->assertOk()->assertDontSee($action, false)->assertDontSeeText($message);
        for ($i = 1; $i <= 25; $i++) {
            $local->employees()->create(['employee_number' => sprintf('%03d', $i),
                'full_name' => 'Inactive '.$i, 'status' => 'inactive']);
        }
        $this->get($url)->assertOk()->assertSeeText($message)->assertDontSee($action, false)
            ->assertDontSeeText('Next employee page');
        $active = $local->employees()->create(['employee_number' => '026', 'full_name' => 'Active & eligible', 'status' => 'active']);
        $page = $this->get($url)->assertOk()->assertSeeText($message)->assertDontSee($action, false)
            ->assertDontSeeText('Foreign fixture')->assertDontSeeText('Previous employee page');
        $next = $page->viewData('employees')->nextPageUrl();
        parse_str(parse_url($next, PHP_URL_QUERY), $query);
        $this->assertSame($filters + ['employees_page' => '2'], $query);
        $page->assertSee('href="'.e($next).'#shift-title"', false);
        $check = function ($page) use ($action, $active) {
            $page->assertOk()->assertSee($action, false)->assertDontSeeText('Foreign fixture');
            $form = explode('</form>', explode($action, $page->getContent(), 2)[1], 2)[0];
            $this->assertSame(1, preg_match('~<select name="employee_id" required>(.*?)</select>~s', $form, $match));
            $this->assertStringNotContainsString('selected', $match[1]);
            preg_match_all('~<option value="([^"]*)"~', $match[1], $options);
            $this->assertSame(['', (string) $active->id], $options[1]);
            $this->assertStringContainsString('Active &amp; eligible (026)', $match[1]);
        };
        $check($this->get($next));
        $local->employees()->create(['employee_number' => '027', 'full_name' => 'Inactive last', 'status' => 'inactive']);
        $check($this->get($next));
        foreach ([$manager, $employee] as $reader) {
            $this->actingAs($reader, 'hr')->get($next)->assertOk()->assertDontSee($action, false)->assertDontSeeText($message);
        }
        $this->actingAs($outside, 'hr')->getJson($url)->assertForbidden();
        $active->update(['status' => 'inactive']);
        $this->actingAs($admin, 'hr')->get($next)->assertOk()->assertSeeText($message)
            ->assertSeeText('Previous employee page')->assertDontSeeText('Next employee page')->assertDontSee($action, false);
    }

    private function workspace(string $name): HrOrganization
    {
        return HrOrganization::create(['name' => $name, 'timezone' => 'Asia/Karachi']);
    }

    private function member(HrOrganization $workspace, string $role): User
    {
        $member = User::factory()->create(['is_active' => true]);
        $workspace->memberships()->create(['user_id' => $member->id, 'role' => $role, 'active' => true]);

        return $member;
    }
}
