<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class AdminGroupDetachConfirmationTest extends TestCase
{
    public function test_multiline_name_preserves_detach_confirmation(): void
    {
        $source = file_get_contents(resource_path('views/saas-admin/groups/show.blade.php'));
        $this->assertSame(1, preg_match_all(
            '~@if\(\$canManageCompanyLifecycle\)\s*<form[^>]*saas\.admin\.groups\.detach.*?</form>\s*@endif~s',
            $source, $blocks
        ));
        $group = (object) ['id' => 37];
        foreach (["Cedar\nLabs", "Cedar\r\nLabs", "O'Neil & \"Co\"", 'A\\B', 'نمونہ', '<sample>'] as $i => $name) {
            $company = (object) ['id' => 111 + $i, 'name' => $name];
            foreach (['viewer', 'admin'] as $role) {
                $actor = new AdminUser(['role' => $role]);
                $canManageCompanyLifecycle = $actor->canManageCompanyLifecycle();
                $html = trim(Blade::render($blocks[0][0], compact('group', 'company', 'canManageCompanyLifecycle')));
                if ($role === 'viewer') {
                    $this->assertSame('', $html);
                    continue;
                }
                $action = route('saas.admin.groups.detach', [$group->id, $company->id]);
                $this->assertStringContainsString('method="POST" action="'.e($action).'"', $html);
                $this->assertStringContainsString('name="_token"', $html);
                $this->assertSame(1, substr_count($html, 'onsubmit="return confirm(this.dataset.detachPrompt);"'));
                $this->assertStringContainsString('data-detach-prompt="Detach '.e($name).' from this group? It will not be re-added automatically."', $html);
            }
        }
    }
}
