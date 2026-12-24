<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('enterprise_monitor_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('source_company');
            $table->unsignedBigInteger('source_owner');
            $table->unsignedBigInteger('viewer_company');
            $table->unsignedBigInteger('viewer_owner');
            $table->date('business_date');
            $table->dateTime('invited_at');
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->index(['source_company', 'viewer_company', 'business_date'], 'monitor_scope');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('enterprise_monitor_links')->exists()) {
            throw new RuntimeException('Retain owner consent and revocation records on rollback.');
        }
        Schema::drop('enterprise_monitor_links');
    }
};
