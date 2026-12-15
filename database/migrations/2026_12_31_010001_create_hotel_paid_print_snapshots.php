<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('hotel_paid_print_snapshots')) return;
        Schema::create('hotel_paid_print_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('scope_key', 64);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->text('filters');
            $table->uuid('lease_id')->nullable();
            $table->timestamp('leased_at')->nullable();
            $table->string('status', 16);
            $table->unsignedInteger('parts')->default(0);
            $table->unsignedBigInteger('rows')->default(0);
            $table->longText('manifest')->nullable();
            // The writer sets expiry explicitly; avoid implicit TIMESTAMP defaults on MariaDB.
            $table->dateTime('expires_at')->index();
            $table->index(['company_id', 'actor_id', 'status'], 'hotel_paid_print_actor');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Do not remove the metadata needed to expire private derived print files.
    }
};
