<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class AdminCompanyAddressTest extends TestCase
{
    public function test_saved_and_rejected_addresses_keep_internal_line_breaks(): void
    {
        $source = file_get_contents(resource_path('views/saas-admin/companies/edit.blade.php'));
        $this->assertSame(1, preg_match('~<textarea name="address".*?</textarea>~s', $source, $match));
        $company = (object) ['address' => "Suite 2\nNorth Road"];
        $render = fn () => Blade::render($match[0], ['company' => $company]);
        $this->assertStringContainsString(">Suite 2\nNorth Road</textarea>", $render());
        $draft = "A & B\n</textarea><b>Example</b>";
        // Standalone Blade rendering skips the web StartSession middleware.
        request()->setLaravelSession(app('session.store'));
        session()->flashInput(['address' => $draft]);
        $this->assertStringContainsString('>'.e($draft).'</textarea>', $render());
        session()->flashInput(['address' => null]);
        $this->assertStringContainsString('></textarea>', $render());
    }
}
