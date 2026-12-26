<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No backfill. Old and automatic approvals cannot prove a human decision.
        if (!Schema::hasColumn('owner_deployment_approval_requests', 'owner_recovery_sha')) {
            Schema::table('owner_deployment_approval_requests', function (Blueprint $table) {
                $table->string('owner_recovery_sha', 40)->nullable();
            });
        }

        if (Schema::hasColumn('owner_deployment_approval_requests', 'dispatch_protocol')) {
            return;
        }

        Schema::table('owner_deployment_approval_requests', function (Blueprint $table) {
            $table->string('dispatch_protocol', 2)->nullable();
        });
    }

    public function down(): void
    {
        // Additive only. A rollback must never erase the protocol of an active approval.
    }
};
