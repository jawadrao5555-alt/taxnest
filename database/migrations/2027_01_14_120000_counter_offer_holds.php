<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pos_counter_offer_holds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lot_id');
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedInteger('units');
            $table->timestamp('created_at');
            $table->timestamp('settled_at')->nullable();
            $table->index(['lot_id','order_id']);
        });
    }

    public function down(): void
    {
        // A disconnected hold can exist before its first server receipt.
        if (DB::table('pos_counter_offer_units')->exists()) {
            throw new RuntimeException('Retain the original allocation bindings and reconcile the writer first.');
        }
        if (DB::table('pos_counter_offer_holds')->exists()) {
            throw new RuntimeException('Retain the counter allocation and reconciliation history.');
        }
        Schema::dropIfExists('pos_counter_offer_holds');
    }
};
