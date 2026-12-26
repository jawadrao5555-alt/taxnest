<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class CounterAllocationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retained_rider_claim_columns_can_be_applied_again(): void
    {
        $migration = require database_path('migrations/2026_12_30_000004_reserve_offline_rider_collection.php');
        $migration->down();
        $migration->up();
        self::assertTrue(Schema::hasColumns('pos_transactions', ['offline_rider_claim', 'offline_rider_departed_ms']));
    }

    public function test_rollback_stops_before_stripping_a_paired_reservation_with_no_receipts_yet(): void
    {
        $lot = DB::table('pos_counter_offer_units')->insertGetId([
            'writer_id'=>1, 'lease_id'=>2, 'product_id'=>3, 'stock_id'=>4, 'units'=>5,
            'price'=>50, 'percent'=>10, 'offer_version'=>'v1', 'partial_allowed'=>true, 'delegate_lease_id'=>6,
        ]);
        foreach (['2027_01_15_120000_bind_counter_offer_delegate', '2027_01_14_120000_counter_offer_holds',
            '2027_01_13_112000_track_counter_lot_consumption', '2027_01_13_111000_reserve_counter_offer_units'] as $name) {
            $migration = require database_path("migrations/$name.php");
            $blocked = false;
            try {
                $migration->down();
            } catch (\RuntimeException $error) {
                $blocked = str_contains($error->getMessage(), 'Retain');
            }
            self::assertTrue($blocked, "Rollback crossed the reservation fence at $name");
            self::assertTrue(Schema::hasTable('pos_counter_offer_holds'));
            self::assertTrue(Schema::hasTable('pos_counter_offer_debits'));
            $this->assertDatabaseHas('pos_counter_offer_units', [
                'id'=>$lot, 'units'=>5, 'delegate_lease_id'=>6, 'partial_allowed'=>true, 'released_at'=>null,
            ]);
        }
    }
}
