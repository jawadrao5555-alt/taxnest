<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_pra_attempts', function (Blueprint $table): void {
            $table->id();
            // Sandbox-only. No deletion cascades: this is a permanent hold.
            $table->unsignedBigInteger('inbox_id')->unique();
            $table->unsignedBigInteger('pra_pos_id');
            $table->string('merchant_reference', 64);
            // Consistent case-insensitive collision check on SQLite and MariaDB.
            $table->char('merchant_reference_key', 64);
            $table->timestamp('created_at');
            $table->unique(['pra_pos_id', 'merchant_reference_key'], 'connect_pra_attempt_provider_pair');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_pra_attempts');
    }
};
