<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_lab_collection_centres', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code'], 'health_lab_centre_company_code');
        });

        Schema::table('health_lab_orders', function (Blueprint $table): void {
            $table->foreignId('health_lab_collection_centre_id')->nullable()
                ->constrained('health_lab_collection_centres')->nullOnDelete();
            $table->string('collection_centre_code', 32)->nullable();
            $table->string('collection_centre_name', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('health_lab_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('health_lab_collection_centre_id');
            $table->dropColumn(['collection_centre_code', 'collection_centre_name']);
        });
        Schema::dropIfExists('health_lab_collection_centres');
    }
};
