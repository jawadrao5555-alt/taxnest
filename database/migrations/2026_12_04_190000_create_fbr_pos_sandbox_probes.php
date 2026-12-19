<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fbr_pos_sandbox_probes', function (Blueprint $table) {
            // The primary key is the cross-worker, single-use dispatch claim.
            $table->unsignedBigInteger('company_id')->primary();
            $table->unsignedBigInteger('admin_id');
            $table->string('pos_id', 20);
            $table->string('usin', 64);
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('fbr_code', 12)->nullable();
            $table->string('fiscal_number', 100)->nullable();
            $table->text('response_body')->nullable();
            $table->boolean('body_truncated')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('fbr_pos_sandbox_probes')->exists()) {
            throw new RuntimeException('Retain sandbox evidence and the single-use claim.');
        }
        Schema::dropIfExists('fbr_pos_sandbox_probes');
    }
};
