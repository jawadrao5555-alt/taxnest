<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('companies', 'pos_inactive_regulars_hidden')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('pos_inactive_regulars_hidden')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'pos_inactive_regulars_hidden')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('pos_inactive_regulars_hidden');
            });
        }
    }
};
