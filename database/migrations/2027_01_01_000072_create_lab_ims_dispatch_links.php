<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_ims_onboarding_requests', function (Blueprint $table): void {
            $table->string('authorized_environment', 12)->nullable();
        });
        Schema::create('lab_ims_dispatch_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('source', 12);
            $table->char('source_hash', 64);
            $table->char('payload_hash', 64);
            $table->string('environment', 12);
            $table->string('pos_id', 20);
            $table->string('device_uid', 64);
            $table->foreignId('transaction_id')->unique()->constrained('fbr_pos_transactions')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'source', 'source_hash'], 'lab_ims_dispatch_source_unique');
        });
    }

    public function down(): void
    {
        // Dropping the retry identity after a real fiscal receipt is never a safe rollback.
        if (\Illuminate\Support\Facades\DB::table('lab_ims_dispatch_links')->exists()) {
            throw new RuntimeException('Lab IMS dispatch links must be preserved.');
        }
        Schema::dropIfExists('lab_ims_dispatch_links');
        Schema::table('lab_ims_onboarding_requests', function (Blueprint $table): void {
            $table->dropColumn('authorized_environment');
        });
    }
};
