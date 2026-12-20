<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_ims_checkout_decisions', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->primary();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('outlet_kind', 24);
            $table->string('production_pos_id', 20);
            $table->char('connection_hash', 64);
            $table->char('scope_hash', 64);
            $table->char('sale_hash', 64);
            $table->string('policy_revision', 48);
            $table->unsignedBigInteger('binding_id')->nullable();
            $table->unsignedBigInteger('fact_id')->nullable();
            $table->string('finding', 20);
            $table->unsignedTinyInteger('fee_rupees');
            $table->decimal('original_total', 18, 2);
            $table->dateTime('decided_at_utc');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_ims_checkout_decisions') && DB::table('pos_ims_checkout_decisions')->exists()) {
            throw new RuntimeException('Preserve original checkout decisions. Disable the feature instead.');
        }
        Schema::dropIfExists('pos_ims_checkout_decisions');
    }
};
