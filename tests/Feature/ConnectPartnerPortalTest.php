<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Franchise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConnectPartnerPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_franchise_login_and_explicit_enablement_are_required(): void
    {
        $url = route('franchise.connect.customers');
        config(['taxnest-connect-partner.enabled' => true]);
        $this->get($url)->assertRedirect('/franchise/login');

        config(['taxnest-connect-partner.enabled' => false]);
        $this->actingAs($this->franchise('first'), 'franchise')->get($url)->assertNotFound();
    }

    public function test_assigned_companies_can_be_filtered_and_registration_metadata_is_private(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $mine = $this->franchise('own');
        $other = $this->franchise('other');
        $pending = $this->company($mine, 'Fictional pending customer', 'pending');
        $approved = $this->company($mine, 'Fictional approved customer', 'approved');
        $unrelated = $this->company($other, 'Unrelated customer', 'pending');
        $archived = $this->company($mine, 'Archived customer', 'pending');
        Company::query()->whereKey($archived->id)->update(['deleted_at' => now()]);

        $this->actingAs($mine, 'franchise')
            ->get(route('franchise.connect.customers', ['review' => 'pending', 'franchise_id' => $other->id]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($pending->name)
            ->assertDontSee($approved->name)
            ->assertDontSee($unrelated->name)
            ->assertDontSee($archived->name)
            ->assertDontSee($pending->email);

        $this->get(route('franchise.connect.customers.show', $pending->id))
            ->assertOk()->assertSee($pending->name)->assertDontSee($pending->email);
        $this->get(route('franchise.connect.customers.show', $unrelated->id))->assertNotFound();
        $this->get(route('franchise.connect.customers.show', $archived->id))->assertNotFound();
        $this->post(route('franchise.connect.customers.show', $pending->id))->assertMethodNotAllowed();

        Company::query()->whereKey($pending->id)->update(['franchise_id' => $other->id]);
        $this->get(route('franchise.connect.customers.show', $pending->id))->assertNotFound();
    }

    public function test_suspended_franchise_cannot_access_connect_portal(): void
    {
        config(['taxnest-connect-partner.enabled' => true]);
        $franchise = $this->franchise('suspended');
        $franchise->update(['status' => 'inactive']);

        $this->actingAs($franchise, 'franchise')
            ->get(route('franchise.connect.customers'))
            ->assertRedirect('/franchise/login');
    }

    private function franchise(string $label): Franchise
    {
        return Franchise::query()->create([
            'name' => 'Synthetic '.$label,
            'email' => $label.'@example.test',
            'password' => 'fictional-test-password',
            'status' => 'active',
            'commission_rate' => 0,
        ]);
    }

    private function company(Franchise $franchise, string $name, string $status): Company
    {
        $company = new Company();
        $company->forceFill([
            'name' => $name,
            'email' => fake()->unique()->safeEmail(),
            'franchise_id' => $franchise->id,
            'product_type' => 'fbrpos',
            'status' => $status,
        ])->save();

        return $company;
    }
}
