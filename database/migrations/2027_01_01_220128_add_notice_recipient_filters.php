<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pos_agent_devices') && !Schema::hasColumn('pos_agent_devices', 'notice_version_at')) {
            Schema::table('pos_agent_devices', fn (Blueprint $table) => $table->timestamp('notice_version_at')->nullable());
        }
        foreach (['recipient_role' => 'eligible', 'windows_channel' => 'any'] as $field => $default) {
            if (!Schema::hasColumn('app_updates', $field)) {
                Schema::table('app_updates', fn (Blueprint $table) => $table->string($field, 20)->default($default));
            }
        }
    }

    public function down(): void
    {
        foreach (['recipient_role' => 'eligible', 'windows_channel' => 'any'] as $field => $default) {
            if (Schema::hasColumn('app_updates', $field) && DB::table('app_updates')->where($field, '!=', $default)->exists()) {
                throw new RuntimeException('Retain recipient filters while targeted notices exist, including history.');
            }
        }
        foreach (['recipient_role', 'windows_channel'] as $field) {
            Schema::table('app_updates', fn (Blueprint $table) => $table->dropColumn($field));
        }
        if (Schema::hasColumn('pos_agent_devices', 'notice_version_at')) {
            Schema::table('pos_agent_devices', fn (Blueprint $table) => $table->dropColumn('notice_version_at'));
        }
    }
};
