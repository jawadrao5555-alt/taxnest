<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_lab_report_preset_versions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedInteger('version');
            $table->string('layout', 12);
            $table->string('accent', 12);
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at');
            $table->unique(['company_id', 'branch_id', 'version'], 'lab_report_preset_version_scope');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('health_lab_report_preset_versions')
            && DB::table('health_lab_report_preset_versions')->exists()) {
            throw new RuntimeException('Retain saved laboratory report preset versions.');
        }

        Schema::dropIfExists('health_lab_report_preset_versions');
    }
};
