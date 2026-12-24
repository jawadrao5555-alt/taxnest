<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('agent_core_scope_leases','cashier_client_uid')) return;
        Schema::table('agent_core_scope_leases', function (Blueprint $table) {
            $table->string('cashier_client_uid',64)->nullable();
            $table->char('cashier_ticket_hash',64)->nullable();
            $table->index(['company_id','cashier_client_uid','expires_at'],'cashier_client_expiry');
        });
    }

    public function down(): void
    {
        // Retain writer fences and audit bindings across an application rollback.
    }
};
