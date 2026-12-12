<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MARKED = ['school_fee_receipts', 'hospital_payments', 'fbr_pos_transactions'];

    public function up(): void
    {
        Schema::create('connect_native_collection_bindings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('grant_id');
            $t->unsignedInteger('generation');
            $t->string('purpose', 32);
            $t->char('identity_hash', 64)->unique();
            $t->char('request_hash', 64);
            $t->text('external_encrypted');
            $t->char('profile_hash', 64);
            $t->string('pos_id', 20);
            $t->string('device_uid', 100);
            $t->unsignedBigInteger('proof_id');
            $t->string('state', 12);
            $t->unsignedBigInteger('expires_epoch');
            $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedBigInteger('inbox_id')->nullable()->unique();
            $t->unsignedBigInteger('mirror_id')->nullable()->unique();
            $t->char('native_digest', 64)->nullable();
            $t->char('fiscal_identity_hash', 64)->nullable()->unique();
            $t->unique(['company_id', 'purpose', 'request_hash'], 'connect_native_request_identity');
            $t->unique(['company_id', 'purpose', 'source_id'], 'connect_native_payment_identity');
            $t->timestamps();
        });
        foreach (self::MARKED as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->uuid('connect_collection_intent_id')->nullable()->unique());
        }
    }

    public function down(): void
    {
        if (DB::table('connect_native_collection_bindings')->exists()) {
            throw new RuntimeException('Retain native Connect payment evidence and disable new bindings instead.');
        }
        foreach (self::MARKED as $table) {
            if (DB::table($table)->whereNotNull('connect_collection_intent_id')->exists()) {
                throw new RuntimeException('Retain the native Connect source and mirror marks.');
            }
        }
        foreach (self::MARKED as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropUnique(['connect_collection_intent_id']);
                $t->dropColumn('connect_collection_intent_id');
            });
        }
        Schema::drop('connect_native_collection_bindings');
    }
};
