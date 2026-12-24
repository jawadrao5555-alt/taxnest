<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
