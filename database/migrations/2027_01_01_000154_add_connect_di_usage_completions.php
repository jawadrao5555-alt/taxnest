<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_invoice_admissions', function (Blueprint $table): void {
            $table->char('di_usage_completion_hash', 64)->nullable();
            $table->string('di_usage_completion_state', 12)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('connect_invoice_admissions')->whereNotNull('di_usage_completion_hash')
            ->orWhereNotNull('di_usage_completion_state')->exists()) {
            throw new RuntimeException('Retain original Connect DI completion evidence.');
        }
        Schema::table('connect_invoice_admissions', fn (Blueprint $table) =>
            $table->dropColumn(['di_usage_completion_hash', 'di_usage_completion_state']));
    }
};
