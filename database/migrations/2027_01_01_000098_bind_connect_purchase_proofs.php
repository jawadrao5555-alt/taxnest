<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->unsignedBigInteger('connect_quote_id')->nullable();
            $table->unique('connect_quote_id', 'payment_proofs_connect_quote_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->dropUnique('payment_proofs_connect_quote_unique');
            $table->dropColumn('connect_quote_id');
        });
    }
};
