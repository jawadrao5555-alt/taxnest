<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_rider_settlements')
            || Schema::hasColumn('pos_rider_settlements', 'scope_snapshot')) {
            return;
        }

        Schema::table('pos_rider_settlements', function (Blueprint $table) {
            // Forward-only, bounded numeric evidence captured with the receipt.
            // Existing rows deliberately remain NULL: historical scope must not
            // be reconstructed from today's open-bill state.
            $table->text('scope_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        // Receipt evidence is immutable accounting history. Application rollback
        // must leave the additive column readable by a later compatible release.
    }
};
