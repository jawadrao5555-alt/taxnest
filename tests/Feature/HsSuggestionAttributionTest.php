<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\HsCodeMapping;
use App\Models\HsMappingResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HsSuggestionAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_attribution_is_absent_but_shared_reference_remains(): void
    {
        $actors = [];
        foreach (['A', 'B'] as $i => $tag) {
            $tenant = Company::create([
                'name' => 'FICTIONAL-HS-'.$tag.'-CANARY',
                'ntn' => '250013'.$i, 'email' => 'fixture-'.$tag.'@example.test',
                'product_type' => 'di', 'company_status' => 'active', 'status' => 'approved',
                'onboarding_completed' => true, 'is_internal_account' => true,
            ]);
            $actors[] = User::factory()->create([
                'company_id' => $tenant->id, 'role' => 'company_admin', 'is_active' => true,
            ]);
        }
        $code = '9999.9999';
        $shared = HsCodeMapping::create([
            'hs_code' => $code, 'label' => 'Shared reference fixture',
            'notes' => 'Shared taxonomy guidance',
            'sale_type' => 'Fixture base', 'tax_rate' => 0, 'buyer_type' => null,
            'is_active' => true, 'priority' => 1, 'sro_applicable' => false,
            'serial_number_applicable' => false, 'mrp_required' => false,
        ]);
        $this->assertNotSame($actors[0]->company_id, $actors[1]->company_id);
        $variantIds = [];
        foreach ($actors as $i => $writer) {
            $this->flushSession();
            $this->actingAs($writer, 'web')->postJson('/api/hs-mapping-response', [
                'hs_code_mapping_id' => $shared->id, 'hs_code' => $code, 'action' => 'custom',
                'custom_values' => [
                    'sale_type' => 'Fixture variant '.$i, 'tax_rate' => 0, 'buyer_type' => 'registered',
                ],
            ])->assertOk()->assertJsonPath('status', 'recorded');
            $this->assertTrue(HsMappingResponse::where([
                'company_id' => $writer->company_id, 'user_id' => $writer->id,
                'hs_code_mapping_id' => $shared->id, 'action' => 'custom',
            ])->exists());
            // A recorded response alone does not prove the custom mapping was created.
            $variant = HsCodeMapping::query()->where([
                'hs_code' => $code, 'sale_type' => 'Fixture variant '.$i,
                'buyer_type' => 'registered', 'tax_rate' => 0,
                'is_active' => true, 'created_by' => $writer->id,
            ])->sole();
            $this->assertSame('Company Custom: '.$writer->company->name, $variant->label);
            $this->assertStringContainsString('Company ID: '.$writer->company_id.',', $variant->notes);
            $variantIds[] = (int) $variant->id;
        }
        $this->assertCount(3, array_unique([(int) $shared->id, ...$variantIds]));
        $this->assertSame(2, HsCodeMapping::whereIn('id', $variantIds)->where('is_active', true)->count());
        $stored = HsCodeMapping::whereIn('id', $variantIds)->orderBy('id')->get(['label', 'notes'])->toArray();
        $leaks = [];
        foreach ($actors as $i => $reader) {
            $other = $actors[1 - $i]->company;
            $this->assertNotSame($reader->company_id, $other->id);
            foreach (['', '?buyer_type=registered', '?buyer_type=unregistered'] as $query) {
                $this->flushSession();
                $result = $this->actingAs($reader, 'web')
                    ->getJson('/api/hs-mapping-suggestions/'.$code.$query)->assertOk();
                $this->assertSame($reader->company_id, app('currentCompanyId'));
                $rows = collect($result->json('mappings'));
                $this->assertSame('Shared reference fixture', $rows->firstWhere('id', $shared->id)['label'] ?? null);
                $this->assertSame('Shared taxonomy guidance', $rows->firstWhere('id', $shared->id)['notes'] ?? null);
                if ($query !== '?buyer_type=unregistered') {
                    foreach ($variantIds as $index => $variantId) {
                        $suggestion = $rows->firstWhere('id', $variantId);
                        $this->assertNotNull($suggestion);
                        $this->assertSame('Fixture variant '.$index, $suggestion['sale_type']);
                        $this->assertSame('registered', $suggestion['buyer_type']);
                        $this->assertSame('Company Custom', $suggestion['label']);
                        $this->assertArrayHasKey('notes', $suggestion);
                        $this->assertNull($suggestion['notes']);
                    }
                    $this->assertContains($variantIds[$i], $rows->pluck('id')->map(fn ($id) => (int) $id)->all());
                }
                if ($query === '?buyer_type=unregistered') {
                    $this->assertFalse($rows->contains('buyer_type', 'registered'));
                    $this->assertSame([], array_values(array_intersect($variantIds, $rows->pluck('id')->all())));
                }
                foreach ($rows as $row) {
                    foreach ($row as $field => $value) {
                        if (is_string($value) && (str_contains($value, $other->name)
                            || str_contains($value, 'Company ID: '.$other->id.','))) {
                            $leaks[] = [$i, $query, $field];
                        }
                    }
                }
            }
        }
        $this->assertSame($stored, HsCodeMapping::whereIn('id', $variantIds)->orderBy('id')->get(['label', 'notes'])->toArray());
        $this->assertSame([], $leaks, 'Foreign company attribution in suggestions');
    }
}
