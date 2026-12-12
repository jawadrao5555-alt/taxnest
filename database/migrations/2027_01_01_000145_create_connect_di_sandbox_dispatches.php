<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_di_sandbox_dispatches', function (Blueprint $table): void {
            $table->unsignedBigInteger('inbox_id')->primary();
            $table->unsignedBigInteger('native_invoice_id')->unique();
            $table->unsignedBigInteger('grant_id');
            $table->unsignedBigInteger('grant_generation');
            $table->char('original_digest', 64);
            $table->char('wire_digest', 64);
            $table->longText('wire_encrypted');
            $table->string('state', 24)->index();
            $table->string('fiscal_reference', 100)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
        });
        Schema::create('connect_di_sandbox_acknowledgements', function (Blueprint $table): void {
            $table->char('reference_hash', 64)->primary();
            $table->unsignedBigInteger('inbox_id');
            $table->boolean('conflicted')->default(false);
        });
    }

    public function down(): void
    {
        foreach (['connect_di_sandbox_acknowledgements', 'connect_di_sandbox_dispatches'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Disable new DI sandbox submissions and retain the original dispatch and acknowledgement records.');
            }
        }
        Schema::dropIfExists('connect_di_sandbox_acknowledgements');
        Schema::dropIfExists('connect_di_sandbox_dispatches');
    }
};
