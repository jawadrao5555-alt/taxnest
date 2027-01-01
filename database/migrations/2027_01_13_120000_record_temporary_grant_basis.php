<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NULL means no trustworthy date provenance. Do not infer from old timestamps.
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('temporary_grant_basis', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('temporary_grant_basis');
        });
    }
};
