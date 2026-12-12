<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_di_sandbox_drafts', function (Blueprint $table): void {
            // A separate rehearsal record never enters native invoice queues,
            // numbering, stock, searches or ordinary plan quota.
            $table->unsignedBigInteger('inbox_id')->primary();
            $table->char('original_digest', 64);
            $table->char('plan_digest', 64);
            $table->longText('plan_encrypted');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_di_sandbox_drafts');
    }
};
