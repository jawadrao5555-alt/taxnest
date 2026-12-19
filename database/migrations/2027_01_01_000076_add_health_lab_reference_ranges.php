<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['health_lab_tests', 'health_lab_order_items'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'reference_range')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->json('reference_range')->nullable();
                });
            }
            if (!Schema::hasColumn($tableName, 'formula_definition')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->json('formula_definition')->nullable();
                });
            }
        }

        if (!Schema::hasColumn('health_lab_results', 'interpretation')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->string('interpretation', 20)->nullable();
            });
        }
        if (!Schema::hasColumn('health_lab_results', 'critical_acknowledged_at')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->timestamp('critical_acknowledged_at')->nullable();
                $table->foreignId('critical_acknowledged_by')->nullable()
                    ->constrained('users')->nullOnDelete();
                $table->string('critical_acknowledger_name', 150)->nullable();
            });
        }
        if (!Schema::hasColumn('health_lab_results', 'formula_snapshot')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->json('formula_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('health_lab_results', 'formula_snapshot')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->dropColumn('formula_snapshot');
            });
        }
        if (Schema::hasColumn('health_lab_results', 'critical_acknowledged_at')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->dropForeign(['critical_acknowledged_by']);
                $table->dropColumn([
                    'critical_acknowledged_at', 'critical_acknowledged_by', 'critical_acknowledger_name',
                ]);
            });
        }
        if (Schema::hasColumn('health_lab_results', 'interpretation')) {
            Schema::table('health_lab_results', function (Blueprint $table): void {
                $table->dropColumn('interpretation');
            });
        }

        foreach (['health_lab_order_items', 'health_lab_tests'] as $tableName) {
            if (Schema::hasColumn($tableName, 'formula_definition')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('formula_definition');
                });
            }
            if (Schema::hasColumn($tableName, 'reference_range')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('reference_range');
                });
            }
        }
    }
};
