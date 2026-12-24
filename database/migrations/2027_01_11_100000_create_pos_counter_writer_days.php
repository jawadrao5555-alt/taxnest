<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_counter_writer_days')) return;
        Schema::create('pos_counter_writer_days', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id'); // Local Core wire scope, 0 = proven head office
            $t->date('business_date');
            $t->string('device_uid', 64);
            $t->uuid('journal_id');
            $t->uuid('challenge')->nullable();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('sealed_lease_id')->nullable();
            $t->unsignedBigInteger('sealed_sequence')->nullable();
            $t->string('sealed_hash', 64)->nullable();
            $t->json('history');
            $t->timestamps();
            $t->unique(['company_id', 'branch_id', 'business_date', 'device_uid', 'journal_id'], 'counter_journal_day');
        });
    }

    public function down(): void
    {
        // A rollback must not erase outstanding counter evidence.
    }
};
