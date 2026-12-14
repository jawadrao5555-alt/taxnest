<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_bank_claims', function (Blueprint $table): void {
            $table->unsignedBigInteger('usage_invoice_id')->nullable()->unique();
        });
        Schema::create('connect_usage_statements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('entitlement_id');
            $table->foreignId('subscription_invoice_id')->unique()->constrained('subscription_invoices')->restrictOnDelete();
            $table->unsignedInteger('first_ordinal');
            $table->unsignedInteger('last_ordinal');
            $table->unique(['entitlement_id', 'first_ordinal']);
            $table->unique(['entitlement_id', 'last_ordinal']);
        });
        Schema::create('connect_usage_settlements', function (Blueprint $table): void {
            $table->foreignId('subscription_invoice_id')->primary()->constrained('subscription_invoices')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('reviewer_id');
            $table->char('transfer_hash', 64)->unique();
            $table->char('evidence_hash', 64);
            $table->mediumText('evidence_encrypted');
            $table->date('transfer_on');
            $table->unsignedBigInteger('amount_minor');
        });
    }

    public function down(): void
    {
        if ((Schema::hasTable('connect_usage_statements') && DB::table('connect_usage_statements')->exists())
            || (Schema::hasTable('connect_usage_settlements') && DB::table('connect_usage_settlements')->exists())
            || (Schema::hasColumn('connect_bank_claims', 'usage_invoice_id') && DB::table('connect_bank_claims')->whereNotNull('usage_invoice_id')->exists())) {
            throw new RuntimeException('Retain issued Connect usage invoices and their accrual references.');
        }
        Schema::dropIfExists('connect_usage_settlements');
        Schema::dropIfExists('connect_usage_statements');
        Schema::table('connect_bank_claims', function (Blueprint $table): void {
            $table->dropUnique(['usage_invoice_id']);
            $table->dropColumn('usage_invoice_id');
        });
    }
};
