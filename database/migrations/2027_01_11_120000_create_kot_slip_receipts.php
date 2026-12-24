<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kot_slip_receipts')) {
            return;
        }
        Schema::create('kot_slip_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('job_id');
            $table->char('fingerprint', 64);
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('restaurant_order_id')->nullable();
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->string('device_uid')->nullable();
            $table->string('printer');
            $table->unsignedInteger('attempts');
            $table->dateTime('job_updated_at')->nullable();
            $table->text('job_error')->nullable();
            $table->string('machine_result');
            $table->timestamp('received_at');
            $table->unique(['company_id', 'job_id', 'fingerprint'], 'kot_slip_attempt');
        });
    }

    public function down(): void
    {
        // Keep physical receipt attestations across application rollback.
    }
};
