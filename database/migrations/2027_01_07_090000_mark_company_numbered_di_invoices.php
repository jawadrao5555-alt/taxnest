<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoices', 'uses_company_invoice_number')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->boolean('uses_company_invoice_number')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Keep the marker on rollback. Removing it would rename existing
        // company-numbered documents when the application is upgraded again.
    }
};
