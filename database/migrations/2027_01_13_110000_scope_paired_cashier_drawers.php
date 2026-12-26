<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('agent_core_scope_leases', 'cashier_drawer')) return;
        Schema::table('agent_core_scope_leases', function (Blueprint $table) {
            // Legacy single-client grants retain NULL. Drawer 0 means the shop drawer.
            $table->unsignedBigInteger('cashier_drawer')->nullable();
            $table->uuid('cashier_journal')->nullable();
        });
    }

    public function down(): void
    {
        // Retain the original grant bindings for late replay and reconciliation.
    }
};
