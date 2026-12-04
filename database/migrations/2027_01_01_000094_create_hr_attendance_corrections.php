<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('hr_shift_assignments')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_key');
            $table->string('action', 12);
            $table->dateTime('corrected_at_utc');
            $table->string('reason', 500);
            $table->string('status', 12)->default('requested');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at_utc')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'request_key'], 'hr_correction_request');
            $table->index(['organization_id', 'shift_id', 'status', 'action'], 'hr_correction_shift_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_attendance_corrections');
    }
};
