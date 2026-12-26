<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An application rollback keeps both fields. Resume even if only
        // the first ALTER completed before interruption.
        $claim = Schema::hasColumn('pos_transactions', 'offline_rider_claim');
        $departure = Schema::hasColumn('pos_transactions', 'offline_rider_departed_ms');
        if ($claim && $departure) return;
        Schema::table('pos_transactions', function (Blueprint $table) use ($claim, $departure) {
            if (!$claim) $table->text('offline_rider_claim')->nullable();
            if (!$departure) $table->unsignedBigInteger('offline_rider_departed_ms')->nullable();
        });
    }

    // Never discard outstanding collections or the departure audit on rollback.
    public function down(): void {}
};
