<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_ims_fiscal_vendor_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->char('token_hash', 64)->nullable()->unique();
            $table->unsignedInteger('generation');
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'environment'], 'lab_ims_fiscal_grant_scope');
        });

        Schema::create('lab_ims_fiscal_vendor_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->uuid('reference')->unique();
            $table->char('external_id_hash', 64);
            $table->char('payload_hash', 64);
            $table->char('frozen_digest', 64);
            $table->mediumText('payload_encrypted');
            $table->mediumText('mapping_encrypted');
            $table->unsignedBigInteger('dispatch_link_id')->unique();
            $table->unsignedBigInteger('mirror_transaction_id')->unique();
            $table->string('mirror_invoice_number', 64);
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'environment', 'external_id_hash'], 'lab_ims_fiscal_vendor_identity');
        });

        Schema::create('lab_ims_fiscal_vendor_audit', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->unsignedBigInteger('grant_id');
            $table->unsignedInteger('grant_generation');
            $table->unsignedBigInteger('admin_actor_id')->nullable();
            $table->uuid('invoice_reference')->nullable();
            $table->string('event', 24);
            $table->timestamp('created_at');
            $table->index(['company_id', 'branch_id', 'environment', 'created_at'], 'lab_ims_fiscal_vendor_audit_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_ims_fiscal_vendor_audit');
        Schema::dropIfExists('lab_ims_fiscal_vendor_invoices');
        Schema::dropIfExists('lab_ims_fiscal_vendor_grants');
    }
};
