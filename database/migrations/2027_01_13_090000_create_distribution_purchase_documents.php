<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('distribution_purchase_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('unit_id');
            $table->unsignedInteger('factor');
            $table->unsignedBigInteger('recorded_by');
            $table->string('kind', 12);
            $table->string('reference', 64);
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('movement_id')->nullable();
            $table->unsignedBigInteger('base_units');
            $table->unsignedBigInteger('damaged_units')->default(0);
            $table->date('expiry')->nullable();
            $table->char('currency',3);
            $table->unsignedBigInteger('unit_minor');
            $table->bigInteger('payable_minor');
            $table->timestamp('created_at');
            $table->unique(['company_id','id'],'dist_doc_identity');
            $table->unique(['company_id','request_key'],'dist_doc_retry');
            $table->unique(['company_id','supplier_id','kind','reference'],'dist_doc_number');
            $table->unique(['company_id','movement_id'],'dist_doc_movement');
            $table->index(['company_id','parent_id','kind'],'dist_doc_history');
            $table->foreign(['company_id','parent_id'],'dist_doc_original')
                ->references(['company_id','id'])->on('distribution_purchase_documents')->restrictOnDelete();
            $table->foreign(['company_id','movement_id'],'dist_doc_stock')
                ->references(['company_id','id'])->on('distribution_stock_movements')->restrictOnDelete();
            $table->foreign(['company_id','warehouse_id'],'dist_doc_warehouse')
                ->references(['company_id','id'])->on('distribution_warehouses')->restrictOnDelete();
            $table->foreign(['company_id','item_id','unit_id'],'dist_doc_unit')
                ->references(['company_id','item_id','id'])->on('distribution_item_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('distribution_purchase_documents') && DB::table('distribution_purchase_documents')->exists()) {
            throw new LogicException('Retain posted distribution documents and their stock movement links.');
        }
        Schema::dropIfExists('distribution_purchase_documents');
    }
};
