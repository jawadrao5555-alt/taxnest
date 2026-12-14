<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_partner_art_delegations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('franchise_id');
            $t->unsignedBigInteger('owner_id');
            $t->uuid('assignment_key');
            $t->uuid('consent_nonce');
            $t->unsignedBigInteger('consent_id');
            $t->timestamp('granted_at');
            $t->timestamp('revoked_at')->nullable();
            $t->index(['company_id', 'branch_id', 'franchise_id'], 'connect_partner_art_scope');
        });
        Schema::table('connect_partner_branch_grants', fn (Blueprint $t) => $t->uuid('art_consent_nonce')->nullable());
        Schema::table('connect_receipt_brand_versions', function (Blueprint $t) {
            $t->unsignedBigInteger('staged_by')->nullable()->change();
            $t->unsignedBigInteger('staged_by_franchise')->nullable();
            $t->uuid('partner_delegation_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('connect_partner_art_delegations')->exists() || DB::table('connect_receipt_brand_versions')->where(function ($q) {
            $q->whereNotNull('partner_delegation_id')->orWhereNotNull('staged_by_franchise')->orWhereNull('staged_by');
        })->exists()) {
            throw new RuntimeException('Partner artwork history exists. Disable new proposals and retain reviewed receipt history.');
        }
        Schema::table('connect_receipt_brand_versions', function (Blueprint $t) {
            $t->unsignedBigInteger('staged_by')->nullable(false)->change();
            $t->dropColumn(['staged_by_franchise', 'partner_delegation_id']);
        });
        Schema::table('connect_partner_branch_grants', fn (Blueprint $t) => $t->dropColumn('art_consent_nonce'));
        Schema::drop('connect_partner_art_delegations');
    }
};
