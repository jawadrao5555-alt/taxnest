<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_api_grants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->string('service', 16);
            $table->char('token_hash', 64)->nullable()->unique();
            $table->unsignedInteger('generation')->default(1);
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'environment', 'service'], 'connect_grant_scope');
        });
        Schema::create('connect_invoice_inbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->char('identity_hash', 64)->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->string('service', 16);
            $table->char('payload_hash', 64);
            $table->mediumText('payload_encrypted');
            $table->string('status', 24)->default('received');
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'environment', 'service', 'status'], 'connect_inbox_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_invoice_inbox');
        Schema::dropIfExists('connect_api_grants');
    }
};
