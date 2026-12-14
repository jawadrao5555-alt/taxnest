<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            throw new RuntimeException('Unsupported Connect reseller assignment database.');
        }
        Schema::create('connect_reseller_profiles', function (Blueprint $t) {
            $t->unsignedBigInteger('franchise_id')->primary();
            $t->string('state', 16);
            $t->unsignedInteger('generation');
            $t->timestamps();
        });
        Schema::create('connect_reseller_assignments', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id')->primary();
            $t->unsignedBigInteger('franchise_id')->index();
            $t->unsignedInteger('profile_generation');
            $t->uuid('assignment_key')->unique();
            $t->string('capability', 30);
            $t->timestamp('granted_at');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('connect_reseller_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('franchise_id')->index();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedInteger('profile_generation');
            $t->string('event', 32);
            $t->string('actor_type', 12);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamp('created_at');
        });
        Schema::table('connect_partner_branch_grants', function (Blueprint $t) {
            // Historical preview consents were recorded before names could be disclosed.
            $t->uuid('reseller_assignment_key')->nullable();
        });

        // Company referral updates also occur through bulk SQL. Revoke only this module's
        // assignments and stamped consents in the same transaction as the actual transfer.
        $body = "INSERT INTO connect_reseller_events
            (franchise_id, company_id, profile_generation, event, actor_type, actor_id, created_at)
            SELECT franchise_id, company_id, profile_generation, 'company_reassigned','system',NULL,CURRENT_TIMESTAMP
            FROM connect_reseller_assignments WHERE company_id=NEW.id AND revoked_at IS NULL;
            UPDATE connect_reseller_assignments SET revoked_at=CURRENT_TIMESTAMP WHERE company_id=NEW.id AND revoked_at IS NULL;
            UPDATE connect_partner_branch_grants SET revoked_at=CURRENT_TIMESTAMP
            WHERE company_id=NEW.id AND reseller_assignment_key IS NOT NULL AND revoked_at IS NULL;";
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER connect_reseller_reassign AFTER UPDATE OF franchise_id ON companies
                WHEN OLD.franchise_id IS NOT NEW.franchise_id BEGIN $body END");
        } elseif ($driver === 'pgsql') {
            DB::unprepared("CREATE FUNCTION connect_reseller_on_reassign() RETURNS trigger AS $$ BEGIN $body RETURN NEW; END; $$ LANGUAGE plpgsql");
            DB::unprepared('CREATE TRIGGER connect_reseller_reassign AFTER UPDATE OF franchise_id ON companies FOR EACH ROW
                WHEN (OLD.franchise_id IS DISTINCT FROM NEW.franchise_id) EXECUTE FUNCTION connect_reseller_on_reassign()');
        } else {
            DB::unprepared("CREATE TRIGGER connect_reseller_reassign AFTER UPDATE ON companies FOR EACH ROW
                BEGIN IF NOT (OLD.franchise_id <=> NEW.franchise_id) THEN $body END IF; END");
        }
    }

    public function down(): void
    {
        foreach (['connect_reseller_events', 'connect_reseller_assignments', 'connect_reseller_profiles'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Retain reseller consent history. Disable the feature instead of rolling back populated tables.');
            }
        }
        if (Schema::hasColumn('connect_partner_branch_grants', 'reseller_assignment_key')
            && DB::table('connect_partner_branch_grants')->whereNotNull('reseller_assignment_key')->exists()) {
            throw new RuntimeException('Retain recorded reseller authorizations.');
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS connect_reseller_reassign ON companies');
            DB::unprepared('DROP FUNCTION IF EXISTS connect_reseller_on_reassign()');
        } else {
            DB::unprepared('DROP TRIGGER IF EXISTS connect_reseller_reassign');
        }
        Schema::table('connect_partner_branch_grants', fn (Blueprint $t) => $t->dropColumn('reseller_assignment_key'));
        Schema::dropIfExists('connect_reseller_events');
        Schema::dropIfExists('connect_reseller_assignments');
        Schema::dropIfExists('connect_reseller_profiles');
    }
};
