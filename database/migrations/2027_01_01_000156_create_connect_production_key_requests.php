<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_production_key_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('service', 16);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedInteger('generation');
            $table->string('action', 8);
            $table->string('status', 12);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'service', 'status'], 'connect_prod_key_scope_status');
            $table->index(['status', 'expires_at'], 'connect_prod_key_review_queue');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('connect_production_key_requests') && DB::table('connect_production_key_requests')->exists()) {
            throw new RuntimeException('Connect production key review history exists. Disable production management to roll back.');
        }

        Schema::dropIfExists('connect_production_key_requests');
    }
};
