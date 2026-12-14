<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->char('connect_evidence_hash', 64)->nullable();
            $table->unsignedBigInteger('connect_renews_term_id')->nullable()->unique();
        });
        Schema::create('connect_bank_claims', function (Blueprint $table): void {
            $table->char('transfer_hash', 64)->primary();
            // NULL reserves a pre-existing or concurrent non-Connect allocation.
            $table->unsignedBigInteger('connect_proof_id')->nullable()->unique();
        });
        Schema::create('connect_invoice_admissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('inbox_id')->primary();
            $table->unsignedBigInteger('entitlement_id');
            $table->unsignedBigInteger('purchase_document_id');
            $table->uuid('quote_reference');
            $table->char('quote_hash', 64);
            $table->char('identity_hash', 64)->unique();
            $table->unsignedBigInteger('admitted_epoch');
        });
        Schema::create('connect_accepted_usage', function (Blueprint $table): void {
            $table->unsignedBigInteger('inbox_id')->primary();
            $table->unsignedBigInteger('native_invoice_id')->unique();
            $table->char('fiscal_hash', 64)->unique();
            $table->unsignedBigInteger('entitlement_id');
            $table->unsignedInteger('ordinal');
            $table->unsignedInteger('charge_minor');
            $table->unsignedBigInteger('accepted_epoch');
            $table->unique(['entitlement_id', 'ordinal']);
        });
    }

    public function down(): void
    {
        foreach (['connect_accepted_usage', 'connect_invoice_admissions', 'connect_bank_claims'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Disable new Connect purchases and retain the original bank, admission and usage records.');
            }
        }
        if (Schema::hasColumn('payment_proofs', 'connect_evidence_hash')
            && DB::table('payment_proofs')->whereNotNull('connect_evidence_hash')->exists()
            || Schema::hasColumn('payment_proofs', 'connect_renews_term_id')
            && DB::table('payment_proofs')->whereNotNull('connect_renews_term_id')->exists()) {
            throw new RuntimeException('Disable new Connect purchases and retain evidence and renewal references.');
        }
        Schema::dropIfExists('connect_accepted_usage');
        Schema::dropIfExists('connect_invoice_admissions');
        Schema::dropIfExists('connect_bank_claims');
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->dropUnique(['connect_renews_term_id']);
            $table->dropColumn(['connect_evidence_hash', 'connect_renews_term_id']);
        });
    }
};
