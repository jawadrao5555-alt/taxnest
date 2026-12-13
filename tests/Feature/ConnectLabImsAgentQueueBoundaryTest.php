<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Services\LabImsTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConnectLabImsAgentQueueBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sandbox_pilot_cannot_release_production_connect_jobs(): void
    {
        Http::fake();
        $company = Company::create([
            'name' => 'Fictional IMS queue', 'ntn' => '9990644', 'product_type' => 'erps',
            'health_org_type' => 'lab', 'erps_vertical' => 'health', 'status' => 'approved',
            'company_status' => 'active',
        ]);
        $branch = DB::table('branches')->insertGetId([
            'company_id' => $company->id, 'name' => 'Fictional lab branch', 'code' => 'LAB-Q',
            'is_active' => true,
        ]);

        $native = $this->reservation($company->id, $branch, 'production', 'native');
        $vendor = $this->reservation($company->id, $branch, 'production', 'vendor');
        $production = $this->reservation($company->id, $branch, 'production', LabImsTransport::SOURCE_CONNECT);
        $legacyProduction = $this->reservation($company->id, $branch, 'production', 'vendor', 'production');
        $sandbox = $this->reservation($company->id, $branch, 'sandbox', LabImsTransport::SOURCE_CONNECT);
        $legacySandbox = $this->reservation($company->id, $branch, 'sandbox', 'vendor', 'sandbox');
        $wrongEnvironment = $this->reservation($company->id, $branch, 'sandbox', 'vendor', 'production');
        $otherDevice = $this->reservation($company->id, $branch, 'sandbox', 'native', null, 'other-fixture-device');
        $available = fn () => LabImsTransport::restrictAgentDispatch(DB::table('lab_ims_dispatch_links')
            ->where('company_id', $company->id)->where('branch_id', $branch)->where('device_uid', 'fixture-device'));

        config(['taxnest-connect.enabled' => true, 'taxnest-connect.lab_ims_pilot' => true]);
        self::assertSame([$native, $vendor, $sandbox, $legacySandbox], $available()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        foreach ([$production, $legacyProduction, $wrongEnvironment, $otherDevice] as $id) {
            self::assertFalse($available()->where('id', $id)->exists());
        }

        config(['taxnest-connect.lab_ims_pilot' => false]);
        self::assertSame([$native, $vendor], $available()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertDatabaseCount('lab_ims_dispatch_links', 8);
        $this->assertDatabaseCount('connect_ims_links', 3);
        Http::assertNothingSent();
    }

    private function reservation(int $company, int $branch, string $environment, string $source,
        ?string $mirrorEnvironment = null, string $device = 'fixture-device'): int
    {
        $reference = (string) Str::uuid();
        $invoiceNumber = 'SYN-'.$reference;
        $transaction = FbrPosTransaction::create([
            'company_id' => $company, 'branch_id' => $branch, 'invoice_number' => $invoiceNumber,
            'invoice_mode' => 'local', 'status' => 'completed', 'transaction_type' => 'sale',
            'fbr_status' => 'local', 'payment_method' => 'cash', 'subtotal' => 10, 'tax_amount' => 0,
            'total_amount' => 10, 'cash_received' => 10,
        ]);
        $digest = hash('sha256', $reference);
        $id = DB::table('lab_ims_dispatch_links')->insertGetId([
            'company_id' => $company, 'branch_id' => $branch, 'environment' => $environment, 'source' => $source,
            'source_hash' => $digest, 'payload_hash' => $digest, 'pos_id' => '999644', 'device_uid' => $device,
            'transaction_id' => $transaction->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($mirrorEnvironment !== null) {
            DB::table('connect_ims_links')->insert([
                'reference' => $reference, 'company_id' => $company, 'branch_id' => $branch,
                'environment' => $mirrorEnvironment, 'dispatch_link_id' => $id, 'transaction_id' => $transaction->id,
                'mirror_invoice_number' => $invoiceNumber, 'frozen_digest' => $digest, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return (int) $id;
    }
}
