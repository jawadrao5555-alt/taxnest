<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_reviewed_terminals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('terminal_reference', 100);
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('reviewed_by');
            $table->dateTime('reviewed_at_utc');
            $table->unique(['organization_id', 'terminal_reference'], 'hr_reviewed_terminal_scope');
        });

        Schema::create('hr_terminal_employee_bindings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('employee_id');
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('reviewed_by');
            $table->dateTime('reviewed_at_utc');
            $table->index(['organization_id', 'terminal_id'], 'hr_terminal_binding_scope');
        });

        Schema::create('hr_terminal_attendance_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('binding_id');
            $table->unsignedBigInteger('employee_id');
            $table->char('event_key', 64)->unique();
            $table->char('content_hash', 64);
            $table->string('action', 10);
            $table->dateTime('occurred_at_utc');
            $table->unsignedBigInteger('recorded_by');
            $table->dateTime('recorded_at_utc');
            $table->index(['organization_id', 'terminal_id'], 'hr_terminal_evidence_scope');
        });
    }

    public function down(): void
    {
        foreach (['hr_terminal_attendance_evidence', 'hr_terminal_employee_bindings', 'hr_reviewed_terminals'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Retain reviewed HR terminal and attendance evidence.');
            }
        }

        Schema::dropIfExists('hr_terminal_attendance_evidence');
        Schema::dropIfExists('hr_terminal_employee_bindings');
        Schema::dropIfExists('hr_reviewed_terminals');
    }
};
