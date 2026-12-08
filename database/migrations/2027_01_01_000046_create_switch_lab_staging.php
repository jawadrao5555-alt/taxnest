<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('switch_lab_scopes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->char('source_key', 64);
            $table->unique(['company_id', 'branch_id', 'source_key'], 'switch_lab_scope_key');
        });
        Schema::create('switch_lab_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scope_id')->constrained('switch_lab_scopes');
            $table->char('approval_digest', 64);
            $table->string('authorization_reference', 96);
            $table->string('dataset', 16);
            $table->json('summary');
            $table->timestamp('created_at');
            $table->unique(['scope_id', 'approval_digest'], 'switch_lab_batch_key');
        });
        Schema::create('switch_lab_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scope_id')->constrained('switch_lab_scopes');
            $table->foreignId('batch_id')->constrained('switch_lab_batches');
            $table->string('dataset', 16);
            $table->char('source_key', 64);
            $table->char('business_key', 64)->nullable();
            $table->longText('payload');
            $table->unique(['scope_id', 'dataset', 'source_key'], 'switch_lab_record_key');
            $table->unique(['scope_id', 'dataset', 'business_key'], 'switch_lab_business_key');
        });
        Schema::create('switch_lab_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('switch_lab_records');
            $table->foreignId('batch_id')->constrained('switch_lab_batches');
            $table->longText('previous_payload');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('switch_lab_revisions');
        Schema::dropIfExists('switch_lab_records');
        Schema::dropIfExists('switch_lab_batches');
        Schema::dropIfExists('switch_lab_scopes');
    }
};
