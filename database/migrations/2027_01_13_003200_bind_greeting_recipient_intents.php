<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('greeting_recipients', function (Blueprint $table) {
            $table->uuid('create_key')->nullable();
            $table->char('create_hash', 64)->nullable();
            $table->unique(['company_id', 'create_key'], 'greeting_create_once');
        });
    }

    public function down(): void
    {
        Schema::table('greeting_recipients', function (Blueprint $table) {
            $table->dropUnique('greeting_create_once');
            $table->dropColumn(['create_key', 'create_hash']);
        });
    }
};
