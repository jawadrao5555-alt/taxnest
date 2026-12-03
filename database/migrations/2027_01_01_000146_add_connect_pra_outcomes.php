<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_pra_attempts', function (Blueprint $table): void {
            // Old reservations have no request or receipt. They remain held forever.
            $table->longText('request_encrypted')->nullable();
            $table->text('outcome_encrypted')->nullable();
            $table->char('fiscal_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('connect_pra_attempts', function (Blueprint $table): void {
            $table->dropUnique(['fiscal_key']);
            $table->dropColumn(['request_encrypted', 'outcome_encrypted', 'fiscal_key']);
        });
    }
};
