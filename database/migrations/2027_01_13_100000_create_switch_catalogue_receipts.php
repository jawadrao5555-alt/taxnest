<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('switch_catalogue_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('batch_id')->unique();
            $table->unsignedBigInteger('record_id')->unique();
            $table->unsignedBigInteger('test_id')->unique();
            $table->char('approval_digest', 64);
            $table->char('catalogue_digest', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('switch_catalogue_receipts')->exists()) {
            throw new RuntimeException('Keep original catalogue evidence on rollback.');
        }
        Schema::drop('switch_catalogue_receipts');
    }
};
