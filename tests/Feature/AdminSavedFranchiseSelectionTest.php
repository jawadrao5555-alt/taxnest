<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class AdminSavedFranchiseSelectionTest extends TestCase
{
    public function test_missing_franchise_is_distinct_from_explicit_none(): void
    {
        $view = file_get_contents(resource_path('views/saas-admin/companies/edit.blade.php'));
        $start = strpos($view, '<select name="franchise_id"');
        $fragment = substr($view, $start, strpos($view, '</select>', $start) + 9 - $start);
        $company = (object) ['franchise_id' => 17];
        $franchises = collect([(object) ['id' => 29, 'name' => 'Example']]);
        $render = fn () => Blade::render($fragment, ['company' => $company, 'franchises' => $franchises]);
        $this->assertStringContainsString('<option disabled selected>', $render());
        // Standalone Blade rendering skips the web StartSession middleware.
        request()->setLaravelSession(app('session.store'));
        session()->flashInput(['franchise_id' => null]);
        $this->assertStringNotContainsString('disabled selected', $render());
        session()->flashInput(['franchise_id' => '29']);
        $this->assertStringContainsString('value="29" selected', $render());
        session()->flashInput(['franchise_id' => '99']);
        $this->assertStringContainsString('disabled selected', $render());
    }
}
