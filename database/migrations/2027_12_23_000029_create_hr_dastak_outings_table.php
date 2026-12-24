<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_dastak_sources', function (Blueprint $table) {
            $table->dateTime('salary_complete_utc')->nullable();
        });

        Schema::create('hr_dastak_outings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->string('source_id', 50);
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('person');
            $table->string('employee_number', 64);
            $table->string('staff_code', 22);
            $table->date('work_date');
            $table->string('kind', 12);
            $table->unsignedBigInteger('external_id');
            $table->unsignedBigInteger('parent_external_id');
            $table->char('requested', 8);
            $table->unsignedInteger('expires');
            $table->unsignedSmallInteger('minutes');
            $table->string('purpose', 16);
            $table->string('reason', 180);
            $table->char('request_hash', 64);
            $table->string('state', 12);
            $table->char('decided_clock', 8)->nullable();
            $table->string('local_note', 180)->nullable();
            $table->string('decision', 12)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decision_utc')->nullable();
            $table->string('decision_note', 180)->nullable();
            $table->dateTime('received_at_utc');
            $table->dateTime('confirmed_at_utc')->nullable();
            $table->unique(['organization_id', 'source_id', 'kind', 'external_id'], 'hr_dk_request_id');
            $table->index(['organization_id', 'source_id', 'work_date', 'employee_id'], 'hr_dk_outing_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_dastak_outings');
        Schema::table('hr_dastak_sources', fn (Blueprint $table) => $table->dropColumn('salary_complete_utc'));
    }
};
