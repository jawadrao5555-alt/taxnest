<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only DI rows reference invoices.id. POS uses the unique inbox and fiscal hashes.
        Schema::table('connect_accepted_usage', function (Blueprint $table): void {
            $table->unsignedBigInteger('native_invoice_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('connect_accepted_usage')->whereNull('native_invoice_id')->exists()) {
            throw new RuntimeException('Disable new Connect POS submissions and preserve the original usage records.');
        }
        Schema::table('connect_accepted_usage', function (Blueprint $table): void {
            $table->unsignedBigInteger('native_invoice_id')->nullable(false)->change();
        });
    }
};
