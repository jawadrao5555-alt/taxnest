<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ConnectStandaloneWhiteLabelTest extends TestCase
{
    use RefreshDatabase;

    public static function profiles(): array
    {
        return [['education', 'school-fees'], ['hospital', 'hospital']];
    }

    #[DataProvider('profiles')]
    public function test_standalone_paid_owner_can_stage_art_and_manage_private_receipt_domains_without_retail_access(string $profile, string $workspace): void
    {
        $this->withoutVite();
        Http::fake();
        $company = Company::forceCreate(['ntn' => '9991150', 'name' => 'Synthetic collections', 'status' => 'approved',
            'company_status' => 'active', 'product_type' => 'fbrpos', 'fbr_pos_enabled' => true, 'pos_type' => $profile]);
        $branch = DB::table('branches')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic campus', 'code' => 'WEST', 'is_active' => true]);
        $owner = User::factory()->create(['company_id' => $company->id, 'default_branch_id' => $branch, 'is_active' => true,
            'role' => 'company_admin', 'pos_role' => 'pos_admin']);
        $this->actingAs($owner, 'fbrpos')->withSession([BranchContextService::SESSION_KEY => $branch]);
        $settings = '/fbr-pos/'.$workspace.'/settings';
        $art = route('connect.receipt-brand.fbrpos.owner', [], false);
        $domains = route('fbrpos.connect.domains.index', $branch, false);
        $this->get($settings)->assertOk()->assertDontSee($art, false)->assertDontSee($domains, false);
        config(['taxnest-connect.enabled' => true, 'taxnest-connect-branding.receipts_enabled' => true,
            'taxnest-connect-domains.enabled' => true]);
        $this->getJson($art)->assertForbidden();
        $this->postJson($domains, ['hostname' => 'receipts.tn-collections-qa.pk'])->assertForbidden();
        DB::table('scoped_product_entitlements')->insert(['scope_type' => 'company_installation', 'scope_id' => $company->id,
            'product_key' => 'taxnest_connect', 'module_key' => 'white_label', 'source_reference' => 'qa-paid-profile',
            'starts_at_epoch' => now()->subDay()->timestamp, 'ends_at_epoch' => now()->addDay()->timestamp]);
        $this->get($settings)->assertOk()->assertSee($art, false)->assertSee($domains, false);
        $this->get($art)->assertOk()->assertSee('Submit artwork for review');
        $file = UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC'));
        $this->post($art, ['selected_branch' => (string) $branch, 'display_name' => 'Synthetic receipt',
            'accent' => '#332255', 'logo' => $file])->assertRedirect();
        $this->assertDatabaseHas('connect_receipt_brand_versions', ['company_id' => $company->id, 'branch_id' => $branch, 'state' => 'staged']);
        $this->get($domains)->assertOk()->assertSee('Create challenge');
        $this->post($domains, ['hostname' => 'receipts.tn-collections-qa.pk'])->assertOk()->assertSee('Publish this TXT record');
        $domain = DB::table('connect_custom_domains')->sole();
        $this->post($domains.'/'.$domain->id.'/rotate', ['generation' => $domain->generation])->assertOk();
        $generation = DB::table('connect_custom_domains')->value('generation');
        $this->assertGreaterThan($domain->generation, $generation);
        $this->get('/fbr-pos/products')->assertRedirect('/fbr-pos/'.$workspace);
        $owner->forceFill(['pos_role' => 'pos_cashier'])->save();
        $this->actingAs($owner->fresh(), 'fbrpos');
        $this->getJson($art)->assertForbidden();
        $this->postJson($domains.'/'.$domain->id.'/revoke', ['generation' => $generation])->assertForbidden();
        $owner->forceFill(['pos_role' => 'pos_admin'])->save();
        $this->actingAs($owner->fresh(), 'fbrpos');
        DB::table('scoped_product_entitlements')->update(['ends_at_epoch' => now()->subSecond()->timestamp]);
        $this->getJson($art)->assertForbidden();
        $this->postJson($domains, ['hostname' => 'second.tn-collections-qa.pk'])->assertForbidden();
        $this->post($domains.'/'.$domain->id.'/revoke', ['generation' => $generation])->assertOk();
        $this->assertDatabaseHas('connect_custom_domains', ['id' => $domain->id, 'state' => 'revoked']);
        $this->assertDatabaseCount('connect_invoice_inbox', 0);
        $this->assertDatabaseCount('connect_api_grants', 0);
        Http::assertNothingSent();
    }
}
