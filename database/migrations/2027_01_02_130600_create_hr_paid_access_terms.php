<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_organizations', function (Blueprint $table): void {
            $table->boolean('paid_access_required')->default(false);
        });

        Schema::create('hr_paid_access_terms', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('product', 12);
            $table->dateTime('starts_at_utc');
            $table->dateTime('ends_at_utc');
            $table->boolean('enabled')->default(false);
            $table->char('review_reference_hash', 64)->unique();
            $table->unsignedBigInteger('reviewed_by');
            $table->dateTime('reviewed_at_utc');
            $table->index(['organization_id', 'product', 'enabled'], 'hr_paid_term_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('hr_paid_access_terms')->exists()
            || DB::table('hr_organizations')->where('paid_access_required', true)->exists()) {
            throw new RuntimeException('Retain HR paid access evidence and opt-in settings.');
        }

        Schema::dropIfExists('hr_paid_access_terms');
        Schema::table('hr_organizations', fn (Blueprint $table) => $table->dropColumn('paid_access_required'));
    }
};
