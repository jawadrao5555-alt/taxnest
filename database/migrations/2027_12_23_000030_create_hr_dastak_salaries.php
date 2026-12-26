<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_dastak_salaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('hr_organizations')->cascadeOnDelete();
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('person');
            $table->string('source_id', 50);
            $table->string('site', 50);
            $table->unsignedBigInteger('linked_company_id')->nullable();
            $table->string('employee_number', 64);
            $table->unsignedBigInteger('revision');
            $table->char('fingerprint', 64);
            $table->string('state', 16);
            $table->text('amounts');
            $table->unsignedBigInteger('received_by');
            $table->dateTime('received_at_utc');
            $table->string('outcome', 16);
            $table->char('snapshot', 64)->nullable();
            $table->unique(['organization_id', 'period_id', 'employee_id', 'revision'], 'hr_dastak_salary_revision');
        });

        Schema::create('hr_dastak_pay_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_id')->constrained('hr_dastak_salaries')->cascadeOnDelete();
            $table->unsignedBigInteger('reviewed_by');
            $table->dateTime('reviewed_at_utc');
            $table->string('decision', 16);
            $table->string('reason', 500);
            $table->char('snapshot', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_dastak_pay_reviews');
        Schema::dropIfExists('hr_dastak_salaries');
    }
};
