<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_billing_quotes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('created_by_admin_id');
            $table->uuid('reference')->unique();
            $table->uuid('request_id');
            $table->json('snapshot');
            $table->char('snapshot_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['company_id', 'request_id'], 'connect_billing_quotes_scope_request_unique');
            $table->index(['company_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_billing_quotes');
    }
};
