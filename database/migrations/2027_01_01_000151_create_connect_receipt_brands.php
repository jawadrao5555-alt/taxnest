<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('connect_receipt_brand_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('state', 12);
            $table->string('display_name', 80);
            $table->char('accent', 7);
            $table->text('logo_base64');
            $table->char('logo_sha256', 64);
            $table->unsignedBigInteger('staged_by');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'state'], 'connect_receipt_brand_scope');
        });
        Schema::table('connect_invoice_inbox', function (Blueprint $table) {
            $table->text('receipt_brand_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        // Test all retained history before either destructive step. Reprints must survive feature OFF.
        if ((Schema::hasTable('connect_receipt_brand_versions') && DB::table('connect_receipt_brand_versions')->exists())
            || (Schema::hasColumn('connect_invoice_inbox', 'receipt_brand_snapshot')
                && DB::table('connect_invoice_inbox')->whereNotNull('receipt_brand_snapshot')->exists())) {
            throw new RuntimeException('Connect receipt branding history exists. Disable new artwork and retain the approved original for reprints.');
        }
        Schema::table('connect_invoice_inbox', fn (Blueprint $table) => $table->dropColumn('receipt_brand_snapshot'));
        Schema::dropIfExists('connect_receipt_brand_versions');
    }
};
