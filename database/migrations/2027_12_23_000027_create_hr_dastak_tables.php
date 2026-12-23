<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_dastak_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->unsignedBigInteger('linked_company_id')->nullable();
            $table->string('site', 50);
            $table->string('source_id', 50);
            $table->char('mapping_hash', 64);
            $table->dateTime('last_seen_utc');
            $table->dateTime('last_complete_utc')->nullable();
            $table->unique(['organization_id', 'source_id'], 'hr_dastak_enrollment');
        });

        Schema::create('hr_dastak_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->unsignedBigInteger('linked_company_id')->nullable();
            $table->string('site', 50);
            $table->string('source_id', 50);
            $table->unsignedBigInteger('action_id');
            $table->unsignedBigInteger('person');
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->char('clock', 8);
            $table->string('direction', 3);
            $table->char('content_hash', 64);
            $table->dateTime('received_at_utc');
            $table->dateTime('voided_at_utc')->nullable();
            $table->unique(['organization_id', 'source_id', 'action_id'], 'hr_dastak_event_identity');
            $table->index(['organization_id', 'source_id', 'work_date', 'employee_id'], 'hr_dastak_daily');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_dastak_events');
        Schema::dropIfExists('hr_dastak_sources');
    }
};
