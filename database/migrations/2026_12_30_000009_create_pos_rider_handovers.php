<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_rider_handovers')) {
            return;
        }
        Schema::create('pos_rider_handovers', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('settlement_id')->unique();
            $table->unsignedBigInteger('counted_by');
            $table->unsignedBigInteger('amount_cents');
            $table->string('reference', 64);
            $table->unique(['company_id', 'reference']);
            $table->text('original_claim');
            $table->timestamp('created_at');
        });
    }

    // Retain the original authority and handover evidence across code rollback.
    public function down(): void {}
};
