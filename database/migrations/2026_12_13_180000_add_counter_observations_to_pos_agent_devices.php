<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = ['counter_observations', 'pra_ack_at', 'ims_local_ack_at', 'ims_central_ack_at'];

    public function up(): void
    {
        if (! Schema::hasTable('pos_agent_devices')) {
            return;
        }
        $missing = array_diff(self::FIELDS, Schema::getColumnListing('pos_agent_devices'));
        if ($missing) {
            Schema::table('pos_agent_devices', function (Blueprint $table) use ($missing) {
                foreach ($missing as $name) {
                    if ($name === 'counter_observations') {
                        $table->json($name)->nullable();
                    } else {
                        $table->dateTime($name)->nullable();
                    }
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_agent_devices')) {
            $present = array_intersect(self::FIELDS, Schema::getColumnListing('pos_agent_devices'));
            if ($present) {
                Schema::table('pos_agent_devices', fn (Blueprint $table) => $table->dropColumn(array_values($present)));
            }
        }
    }
};
