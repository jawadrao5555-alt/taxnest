<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_reseller_profiles', function (Blueprint $table): void {
            $table->string('access_environment', 10)->default('sandbox');
        });
    }

    public function down(): void
    {
        if (DB::table('connect_reseller_profiles')->where('access_environment', 'production')->exists()) {
            throw new RuntimeException('Retain production reseller review history. Disable production reseller access instead.');
        }

        Schema::table('connect_reseller_profiles', fn (Blueprint $table) => $table->dropColumn('access_environment'));
    }
};
