<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminSuggestionNoteRoundTripTest extends TestCase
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

    public function test_status_change_preserves_existing_multiline_customer_note(): void
    {
        $actor = AdminUser::create(['name' => 'Fixture', 'email' => 'fixture@example.invalid',
            'role' => 'admin', 'password' => 'unused']);
        $note = "First\n\nSecond </textarea> & more";
        $id = DB::table('feature_suggestions')->insertGetId([
            'company_id' => 901, 'user_id' => 902, 'product' => 'pos', 'title' => 'Synthetic',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = '/admin/feature-suggestions/'.$id.'/status';
        $this->actingAs($actor, 'admin')->post($url, ['status' => 'planned', 'admin_note' => $note])
            ->assertRedirect()->assertSessionHasNoErrors();
        $page = $this->get('/admin/feature-suggestions?status=planned')->assertOk();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $nodes = (new \DOMXPath($doc))->query('//form[@action="'.$url.'"]/textarea[@name="admin_note"]');
        self::assertSame(1, $nodes->length);
        self::assertSame($note, $nodes->item(0)->textContent);
        $this->post($url, ['status' => 'completed', 'admin_note' => $nodes->item(0)->textContent])
            ->assertRedirect()->assertSessionHasNoErrors();
        DB::table('admin_users')->where('id', $actor->id)->update(['role' => 'support']);
        $this->actingAs($actor, 'admin')->post($url, ['status' => 'planned', 'admin_note' => 'Denied'])->assertForbidden();
        $this->assertDatabaseHas('feature_suggestions', ['id' => $id, 'status' => 'completed', 'admin_note' => $note]);
    }

    public function test_form_line_endings_preserve_the_logical_note_limit(): void
    {
        $actor = AdminUser::create(['name' => 'Fixture', 'email' => 'boundary@example.invalid',
            'role' => 'admin', 'password' => 'unused']);
        $this->actingAs($actor, 'admin');
        $cases = [];
        foreach ([999, 1000, 1001] as $n) {
            $lf = str_repeat('x', $n - 2)."\nZ";
            $cases[] = [str_replace("\n", "\r\n", $lf), $lf, $n > 1000];
            $cases[] = [$lf, $lf, $n > 1000];
            $single = str_repeat('s', $n);
            $cases[] = [$single, $single, $n > 1000];
        }
        $cases[] = [str_repeat("x\r\n", 499).'yz', str_repeat("x\n", 499).'yz', false];
        $cases[] = [" a  b\tc\r\n\r\nd ", "a  b\tc\n\nd", false];
        $cases[] = ["a\rb", "a\rb", false];
        $cases[] = ['0', '0', false];
        $cases[] = ['', null, false];
        $cases[] = [" \t\r\n ", null, false];
        $cases[] = [['unexpected'], null, true];
        foreach ($cases as [$sent, $expected, $invalid]) {
            $id = DB::table('feature_suggestions')->insertGetId([
                'company_id' => 901, 'user_id' => 902, 'product' => 'pos', 'title' => 'Boundary',
                'status' => 'pending', 'admin_note' => 'Original', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $wire = http_build_query(['status' => 'planned', 'admin_note' => $sent]);
            parse_str($wire, $form);
            self::assertSame($sent, $form['admin_note']);
            $response = $this->post('/admin/feature-suggestions/'.$id.'/status', $form)->assertRedirect();
            if ($invalid) {
                $response->assertSessionHasErrors('admin_note');
            } else {
                $response->assertSessionHasNoErrors();
            }
            $this->assertDatabaseHas('feature_suggestions', [
                'id' => $id, 'status' => $invalid ? 'pending' : 'planned',
                'admin_note' => $invalid ? 'Original' : $expected,
            ]);
        }
    }
}
