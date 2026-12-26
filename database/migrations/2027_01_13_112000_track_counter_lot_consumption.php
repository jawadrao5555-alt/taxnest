<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pos_counter_offer_units', function (Blueprint $table) {
            $table->unsignedBigInteger('stock_id')->nullable()->change();
            $table->boolean('partial_allowed')->default(false);
            $table->json('recipe_parts')->nullable();
        });
        Schema::create('pos_counter_offer_debits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lot_id');
            $table->string('sale_uuid');
            $table->unsignedInteger('units');
            $table->timestamp('created_at');
            $table->unique(['lot_id','sale_uuid']);
        });
    }

    public function down(): void
    {
        if (DB::table('pos_counter_offer_debits')->exists() ||
            DB::table('pos_counter_offer_units')->exists()) {
            throw new RuntimeException('Retain the original stock allocations and sale history.');
        }
        Schema::drop('pos_counter_offer_debits');
        Schema::table('pos_counter_offer_units', function (Blueprint $table) {
            $table->dropColumn(['recipe_parts','partial_allowed']);
            $table->unsignedBigInteger('stock_id')->nullable(false)->change();
        });
    }
};
