<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class AdminSavedProvinceTest extends TestCase
{
    public function test_existing_province_round_trips_without_renaming_it(): void
    {
        $source = file_get_contents(resource_path('views/saas-admin/companies/edit.blade.php'));
        $start = strpos($source, '<select name="province"');
        $fragment = substr($source, $start, strpos($source, '</select>', $start) + 9 - $start);
        $render = fn ($value) => Blade::render($fragment, ['company' => (object) ['province' => $value]]);
        foreach (['Khyber Pakhtunkhwa', 'Azad Kashmir', 'Gilgit-Baltistan', 'FATA', 'Punjab', 'KPK', 'A & B'] as $value) {
            $html = $render($value);
            $this->assertSame(1, substr_count($html, 'value="'.e($value).'"'));
            $this->assertStringContainsString('value="'.e($value).'" selected', $html);
        }
        $this->assertSame(8, substr_count($render(null), '<option'));
        // Standalone Blade rendering skips the web StartSession middleware.
        request()->setLaravelSession(app('session.store'));
        session()->flashInput(['province' => 'Sindh']);
        $this->assertStringContainsString('value="Sindh" selected', $render('Azad Kashmir'));
        session()->flashInput(['province' => null]);
        $this->assertStringNotContainsString(' selected', $render('Azad Kashmir'));
    }
}
