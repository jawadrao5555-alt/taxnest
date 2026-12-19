<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait ConnectGrantReviewFixture
{
    private function reviewConnectGrant(int $company, int $branch, string $service, int $generation = 1): void
    {
        DB::table('connect_production_key_requests')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $company, 'branch_id' => $branch,
            'owner_id' => 1, 'reviewed_by' => 1, 'service' => $service,
            'action' => $generation === 1 ? 'issue' : 'rotate', 'generation' => $generation - 1,
            'status' => 'approved', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
