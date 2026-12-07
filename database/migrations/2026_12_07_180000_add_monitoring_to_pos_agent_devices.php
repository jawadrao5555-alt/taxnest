<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-counter operational telemetry. Company-level heartbeat fields are kept
 * for legacy agents, but cannot identify which counter reported the value.
 * A bounded JSON object on the existing company/device unique row preserves
 * each terminal's own update attempt and last successful sync independently.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_agent_devices')
            && !Schema::hasColumn('pos_agent_devices', 'monitoring')) {
            Schema::table('pos_agent_devices', function (Blueprint $table): void {
                $table->json('monitoring')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_agent_devices')
            && Schema::hasColumn('pos_agent_devices', 'monitoring')) {
            Schema::table('pos_agent_devices', function (Blueprint $table): void {
                $table->dropColumn('monitoring');
            });
        }
    }
};
