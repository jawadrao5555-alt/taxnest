<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_receipt_brand_versions', function (Blueprint $table) {
            $table->string('environment', 10)->default('sandbox');
            $table->index(['company_id', 'branch_id', 'environment', 'state'], 'connect_receipt_brand_environment');
        });
    }

    public function down(): void
    {
        if (DB::table('connect_receipt_brand_versions')->where('environment', '!=', 'sandbox')->exists()) {
            throw new RuntimeException('Retain production receipt artwork and its review history when rolling back.');
        }

        Schema::table('connect_receipt_brand_versions', function (Blueprint $table) {
            $table->dropIndex('connect_receipt_brand_environment');
            $table->dropColumn('environment');
        });
    }
};
