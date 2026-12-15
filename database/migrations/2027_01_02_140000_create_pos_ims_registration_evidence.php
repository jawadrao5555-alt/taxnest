<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No live customer inference or historical backfill.
        Schema::create('pos_ims_registration_bindings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->char('scope_hash', 64)->unique();
            $table->unsignedBigInteger('reviewed_by');
            $table->string('evidence_reference', 191);
            $table->dateTime('reviewed_at_utc');
        });

        Schema::create('pos_ims_registration_facts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('binding_id');
            $table->string('invoice_scope', 40);
            $table->string('fact', 32);
            $table->boolean('applicable');
            $table->unsignedBigInteger('reviewed_by');
            $table->string('authority_reference', 191);
            $table->string('evidence_reference', 191);
            $table->dateTime('reviewed_at_utc');
            $table->dateTime('effective_from_utc');
            $table->dateTime('effective_until_utc')->nullable();
            $table->index(['binding_id', 'invoice_scope', 'fact', 'effective_from_utc'], 'pos_ims_fact_scope');
        });
    }

    public function down(): void
    {
        foreach (['pos_ims_registration_facts', 'pos_ims_registration_bindings'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Retain reviewed IMS registration evidence; application rollback must not delete it.');
            }
        }

        Schema::dropIfExists('pos_ims_registration_facts');
        Schema::dropIfExists('pos_ims_registration_bindings');
    }
};
