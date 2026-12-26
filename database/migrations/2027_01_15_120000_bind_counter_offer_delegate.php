<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('pos_counter_offer_units', 'delegate_lease_id')) return;
        Schema::table('pos_counter_offer_units', function (Blueprint $table) {
            $table->unsignedBigInteger('delegate_lease_id')->nullable();
        });
    }

    public function down(): void
    {
        // A disconnected hold can exist before its first server receipt.
        if (DB::table('pos_counter_offer_units')->exists()) {
            throw new RuntimeException('Retain the original allocation bindings and reconcile the writer first.');
        }
        // Never turn a paired cashier's outstanding lot into a primary lot.
    }
};
