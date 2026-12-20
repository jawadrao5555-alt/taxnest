<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_ims_fee_activations', function (Blueprint $table) {
            $table->unsignedBigInteger('fact_id')->primary();
            $table->unsignedBigInteger('company_id')->unique();
            $table->unsignedBigInteger('branch_id');
            $table->string('production_pos_id', 64);
            $table->char('scope_hash', 64);
            $table->unsignedBigInteger('binding_id');
            $table->string('actor_type', 12);
            $table->unsignedBigInteger('activated_by');
            $table->dateTime('activated_at_utc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_ims_fee_activations');
    }
};
