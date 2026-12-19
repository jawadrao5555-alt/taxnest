<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('pos_reconciliation_archives') || Schema::hasColumn('pos_reconciliation_archives', 'package_request_id')) return;
        Schema::table('pos_reconciliation_archives', function (Blueprint $table) {
            $table->uuid('package_request_id')->nullable();
            $table->unsignedSmallInteger('package_attempt')->default(0);
        });
    }

    public function down(): void
    {
        // Preserve private sealed evidence and queued request identity.
    }
};
