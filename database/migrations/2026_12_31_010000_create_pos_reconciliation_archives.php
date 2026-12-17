<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pos_reconciliation_archives')) {
            return;
        }
        Schema::create('pos_reconciliation_archives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('scope_key', 64);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('cashier_scope', 32);
            $table->date('date_from');
            $table->date('date_to');
            $table->string('tab', 16);
            $table->string('source', 16)->default('reconciliation');
            $table->json('filters')->nullable();
            $table->string('status', 16);
            $table->boolean('source_complete');
            $table->unsignedInteger('gap_count')->default(0);
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('offset')->default(0);
            $table->unsignedBigInteger('expected_rows')->default(0);
            $table->unsignedBigInteger('completed_rows')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->json('parts')->nullable();
            $table->string('typed_sha256', 64)->nullable();
            $table->string('package_status', 16)->default('waiting');
            $table->uuid('package_request_id')->nullable();
            $table->unsignedSmallInteger('package_attempt')->default(0);
            $table->uuid('package_lease')->nullable();
            $table->timestamp('package_leased_at')->nullable();
            $table->json('package_files')->nullable();
            // The writer sets expiry explicitly; avoid implicit TIMESTAMP defaults on MariaDB.
            $table->dateTime('expires_at')->index();
            $table->index(['company_id', 'actor_id', 'status'], 'pos_recon_actor_status');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Keep the expiry index/worker available to remove private artifacts.
        // Rollback does not remove reconciliation evidence or retained bills.
    }
};
