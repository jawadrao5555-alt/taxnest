<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_ims_registration_fact_revocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('fact_id')->unique();
            $table->unsignedBigInteger('reviewed_by');
            $table->string('evidence_reference', 191);
            $table->dateTime('reviewed_at_utc');
            $table->dateTime('effective_at_utc');
        });
    }

    public function down(): void
    {
        $table = 'pos_ims_registration_fact_revocations';
        if (Schema::hasTable($table) && DB::table($table)->exists()) {
            throw new RuntimeException('Retain IMS registration review withdrawals; rollback must not reinstate withdrawn evidence.');
        }

        Schema::dropIfExists($table);
    }
};
