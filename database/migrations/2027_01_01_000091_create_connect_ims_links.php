<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_ims_links', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('environment', 10);
            $table->unsignedBigInteger('dispatch_link_id')->unique();
            $table->unsignedBigInteger('transaction_id')->unique();
            $table->string('mirror_invoice_number', 64);
            $table->char('frozen_digest', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_ims_links');
    }
};
