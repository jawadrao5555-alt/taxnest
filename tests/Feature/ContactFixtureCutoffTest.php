<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\PosBusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ContactFixtureCutoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_seed_minute_keeps_the_same_trading_day_for_four_hours(): void
    {
        $cutoffFor = require base_path('scripts/lib/contact-fixture-cutoff.php');
        $midnight = Carbon::parse('2026-12-31 00:00:59', config('app.timezone'));
        $ids = [];
        try {
            for ($minute = 0; $minute < 1440; $minute++) {
                $seed = $midnight->copy()->addMinutes($minute);
                $cutoff = $cutoffFor($seed);
                if (!isset($ids[$cutoff])) {
                    $ids[$cutoff] = Company::create([
                        'name' => 'Synthetic cutoff '.$minute,
                        'ntn' => (string) (100000000 + $minute),
                        'email' => 'cutoff-'.$minute.'@test.invalid',
                        'product_type' => 'pos',
                        'status' => 'approved',
                        'company_status' => 'active',
                        'pos_business_day_cutoff' => $cutoff,
                    ])->id;
                    PosBusinessDay::forgetCutoff($ids[$cutoff]);
                }
                $id = $ids[$cutoff];
                $this->assertSame($cutoff, PosBusinessDay::cutoffFor($id), $seed->toIso8601String());
                $this->assertSame(
                    PosBusinessDay::forMoment($id, $seed),
                    PosBusinessDay::forMoment($id, $seed->copy()->addHours(4)),
                    $seed->toIso8601String()
                );
            }
        } finally {
            foreach ($ids as $id) {
                PosBusinessDay::forgetCutoff($id);
            }
        }
    }
}
