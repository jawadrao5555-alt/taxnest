<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_ims_central_reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('inbox_id')->primary();
            $table->char('evidence_hash', 64)->unique();
            $table->char('fiscal_hash', 64)->unique();
            $table->text('signature');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('connect_ims_central_reviews') && DB::table('connect_ims_central_reviews')->exists()) {
            throw new RuntimeException('Disable new reviews and preserve original IMS verification evidence before rollback.');
        }
        Schema::dropIfExists('connect_ims_central_reviews');
    }
};
