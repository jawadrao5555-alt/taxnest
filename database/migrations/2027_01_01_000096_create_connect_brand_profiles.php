<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_brand_profiles', function (Blueprint $table): void {
            $table->foreignId('company_id')->primary()->constrained('companies')->cascadeOnDelete();
            $table->string('display_name', 80);
            $table->string('accent', 7);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_brand_profiles');
    }
};
