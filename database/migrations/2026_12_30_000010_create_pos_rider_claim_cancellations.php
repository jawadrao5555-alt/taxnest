<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_rider_claim_cancellations')) {
            return;
        }
        Schema::create('pos_rider_claim_cancellations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('transaction_id')->index();
            $table->unsignedBigInteger('rider_id');
            $table->string('claim_digest', 64)->unique();
            $table->text('original_claim');
            $table->uuid('replacement_revision');
            $table->unsignedBigInteger('cancelled_by');
            $table->string('authority', 32);
            $table->string('evidence_source', 48);
            $table->string('evidence_reference', 64);
            $table->unique(['company_id', 'evidence_reference'], 'rider_no_cash_evidence_once');
            $table->string('cash_finding', 32);
            $table->text('reason');
            $table->timestamp('created_at');
        });
    }

    // A code rollback must retain the original claim and decision evidence.
    public function down(): void {}
};
