<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sale_replays', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id');
            $table->string('stream', 8);
            $table->char('retry_hash', 64);
            $table->char('agent_sale_hash', 64)->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            // No foreign key to the working bill or branch. Cleanup must not
            // remove this key, and it must not keep a bill or branch alive.
            $table->unsignedBigInteger('transaction_id');
            $table->string('invoice_number', 191);
            $table->decimal('total_amount', 18, 2);
            $table->string('payment_method', 32)->nullable();
            $table->string('invoice_mode', 32)->nullable();
            $table->string('fiscal_status', 48)->nullable();
            $table->timestamp('created_at');
            $table->primary(['company_id', 'stream', 'retry_hash'], 'pos_sale_replays_key');
            $table->foreign('company_id', 'pos_sale_replays_company_fk')->references('id')->on('companies')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sale_replays');
    }
};
