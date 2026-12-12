<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_lab_pairings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('owner_id');
            $table->uuid('device_uid');
            $table->char('session_hash', 64)->nullable();
            $table->char('challenge_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('challenge_expires_at')->nullable();
            $table->char('credential_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('credential_expires_at')->nullable();
            $table->unsignedBigInteger('first_seen_at')->nullable();
            $table->unsignedBigInteger('last_seen_at')->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'device_uid'], 'connect_lab_pairing_scope_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_lab_pairings');
    }
};
