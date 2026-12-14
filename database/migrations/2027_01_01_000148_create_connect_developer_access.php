<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_developer_access', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('service', 16);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('developer_id')->nullable();
            $table->unsignedInteger('version');
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'service'], 'connect_dev_scope_unique');
        });
        Schema::create('connect_developer_vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('access_id');
            $table->unsignedInteger('access_version');
            $table->text('email_cipher')->nullable();
            $table->char('email_key', 64)->nullable();
            $table->string('status', 16);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('review_by');
            $table->timestamp('accept_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->char('code_hash', 64)->nullable();
            $table->unsignedTinyInteger('code_failures')->default(0);
            $table->timestamp('code_sent_at')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->char('session_hash', 64)->nullable()->unique();
            $table->timestamp('session_expires_at')->nullable();
            $table->timestamps();
            $table->unique(['access_id', 'access_version']);
            $table->index(['status', 'review_by']);
        });
        Schema::create('connect_developer_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('service', 16);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->uuid('vendor_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedInteger('access_version')->nullable();
            $table->unsignedInteger('grant_generation');
            $table->string('action', 8);
            $table->string('status', 16);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'service', 'status'], 'connect_dev_scope_status');
            $table->index(['status', 'expires_at'], 'connect_dev_review_queue');
        });
    }

    public function down(): void
    {
        foreach (['connect_developer_access', 'connect_developer_vendors', 'connect_developer_requests'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Developer consent or credential history exists. Disable sandbox management to roll back.');
            }
        }
        Schema::dropIfExists('connect_developer_requests');
        Schema::dropIfExists('connect_developer_vendors');
        Schema::dropIfExists('connect_developer_access');
    }
};
