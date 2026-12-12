<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connect_custom_domains', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('hostname', 237);
            $table->unsignedInteger('generation');
            $table->string('state', 16);
            $table->char('challenge_hash', 64)->nullable();
            $table->unsignedBigInteger('expires_epoch')->nullable();
            // Pending challenges never reserve someone else's hostname.
            $table->string('verified_host', 237)->nullable()->unique();
            $table->unsignedBigInteger('verified_until_epoch')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'hostname'], 'connect_domain_scope_host');
        });
    }

    public function down(): void
    {
        if (DB::table('connect_custom_domains')->exists()) {
            throw new RuntimeException('Retain existing domain ownership records and disable the sandbox feature.');
        }
        Schema::drop('connect_custom_domains');
    }
};
