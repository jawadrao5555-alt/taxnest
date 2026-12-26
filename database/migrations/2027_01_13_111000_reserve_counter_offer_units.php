<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pos_counter_offer_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('writer_id');
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('stock_id');
            $table->unsignedInteger('units');
            $table->string('offer_version');
            $table->decimal('price', 16, 2);
            $table->decimal('percent', 7, 2);
            $table->string('sale_uuid')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['lease_id','product_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('pos_counter_offer_units')->exists()) {
            throw new RuntimeException('Retain counter reservation history and reconcile original stock before rollback.');
        }
        Schema::dropIfExists('pos_counter_offer_units');
    }
};
