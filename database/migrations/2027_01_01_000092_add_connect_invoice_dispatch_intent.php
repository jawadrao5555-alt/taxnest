<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connect_invoice_inbox', function (Blueprint $table): void {
            // Existing rows are deliberately not upgraded to dispatch-capable.
            $table->boolean('dispatch_intended')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('connect_invoice_inbox', function (Blueprint $table): void {
            $table->dropColumn('dispatch_intended');
        });
    }
};
