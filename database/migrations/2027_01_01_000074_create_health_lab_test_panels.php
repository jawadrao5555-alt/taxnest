<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_lab_test_panels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code'], 'health_lab_panel_company_code');
        });

        Schema::create('health_lab_test_panel_members', function (Blueprint $table): void {
            $table->foreignId('health_lab_test_panel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('health_lab_test_id')->constrained()->cascadeOnDelete();
            $table->primary(['health_lab_test_panel_id', 'health_lab_test_id'], 'health_lab_panel_members_pk');
        });

        Schema::table('health_lab_orders', function (Blueprint $table): void {
            $table->string('panel_code', 32)->nullable();
            $table->string('panel_name', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('health_lab_orders', function (Blueprint $table): void {
            $table->dropColumn(['panel_code', 'panel_name']);
        });
        Schema::dropIfExists('health_lab_test_panel_members');
        Schema::dropIfExists('health_lab_test_panels');
    }
};
