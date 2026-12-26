<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_dastak_sources', function (Blueprint $table) {
            $table->date('backfill_from')->nullable();
            $table->unsignedBigInteger('backfill_event_id')->default(0);
        });
        Schema::table('hr_dastak_events', function (Blueprint $table) {
            $table->index(['organization_id', 'source_id', 'id'], 'hr_dastak_cursor');
        });

        Schema::create('hr_dastak_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->string('source_id', 50);
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('state', 16);
            $table->string('reason')->nullable();
            $table->dateTime('checked_at_utc')->nullable();
            // An append-only punch retains its original movement even after a void.
            foreach (['check_in', 'check_out'] as $action) {
                $table->unsignedBigInteger($action.'_event_id')->nullable();
                $table->unsignedBigInteger($action.'_punch_id')->nullable();
            }
            $table->unique(['organization_id', 'source_id', 'employee_id', 'work_date'], 'hr_dastak_day_key');
            $table->index(['organization_id', 'source_id', 'state', 'id'], 'hr_dastak_pending_days');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_dastak_days');
        Schema::table('hr_dastak_events', fn (Blueprint $table) => $table->dropIndex('hr_dastak_cursor'));
        Schema::table('hr_dastak_sources', fn (Blueprint $table) => $table->dropColumn(['backfill_from', 'backfill_event_id']));
    }
};
