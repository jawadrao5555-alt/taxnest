<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_terminal_review_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('binding_id')->nullable();
            $table->unsignedBigInteger('evidence_id')->nullable();
            $table->string('action', 24);
            $table->dateTime('created_at');
            $table->unique('evidence_id', 'hr_terminal_import_audit_once');
            $table->index(['organization_id', 'terminal_id'], 'hr_terminal_review_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('hr_terminal_review_events')->exists()) {
            throw new RuntimeException('Retain HR terminal review audit history.');
        }

        Schema::dropIfExists('hr_terminal_review_events');
    }
};
