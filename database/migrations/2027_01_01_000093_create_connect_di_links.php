<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_di_links', function (Blueprint $table): void {
            $table->id();
            // Both IDs are permanent claims. Never cascade or rebind a claim.
            $table->unsignedBigInteger('inbox_id')->unique();
            $table->unsignedBigInteger('native_invoice_id')->unique();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_di_links');
    }
};
