<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No inferred preferences or fabricated review/fact identifiers.
        Schema::create('pos_ims_fee_preferences', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->primary();
            $table->unsignedBigInteger('branch_id');
            $table->string('production_pos_id', 20);
            $table->char('scope_hash', 64);
            $table->boolean('fee_on');
            $table->unsignedBigInteger('revision');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_ims_fee_preferences') && DB::table('pos_ims_fee_preferences')->exists()) {
            throw new RuntimeException('Keep saved IMS preferences during application rollback.');
        }
        Schema::dropIfExists('pos_ims_fee_preferences');
    }
};
