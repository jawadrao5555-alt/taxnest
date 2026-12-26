#!/usr/bin/env bash
# Disposable-only RC migration and native database labs. It uses no application
# .env, external endpoint, shared database, or browser-fixture port.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MODE=all
KEEP=0
for arg in "$@"; do
    case "$arg" in
        --all) MODE=all ;;
        --full) MODE=full ;;
        --upgrade) MODE=upgrade ;;
        --concurrency) MODE=concurrency ;;
        --reviewed-callback) MODE=reviewed_callback ;;
        --di) MODE=di ;;
        --keep-running) KEEP=1 ;;
        *) printf 'rc-mariadb-migration-lab: unknown option %s\n' "$arg" >&2; exit 1 ;;
    esac
done

fail(){ printf 'rc-mariadb-migration-lab: %s\n' "$*" >&2; exit 1; }
RUN_ID="${RC_MARIADB_RUN_ID:-native_${UID}_$(date +%s)_$$_${RANDOM}}"
[[ "$RUN_ID" =~ ^[a-z0-9_]+$ ]] || fail 'RC_MARIADB_RUN_ID must contain only lowercase letters, digits, and underscores'
export RC_MARIADB_ROOT="$(realpath -m "${RC_MARIADB_ROOT:-/tmp/taxnest-rc-mariadb-${RUN_ID}}")"
export RC_MARIADB_PORT="${RC_MARIADB_PORT:-33116}"
LAB_ROOT="$RC_MARIADB_ROOT"
SOCKET="$LAB_ROOT/run/mariadb.sock"
EVIDENCE_DIR="${RC_RECERTIFICATION_DIR:-$ROOT/.local/recertification/$RUN_ID}"
FULL_DB="taxnest_rc_${RUN_ID}_full"
UPGRADE_DB="taxnest_rc_${RUN_ID}_upgrade"
DI_DB="taxnest_rc_${RUN_ID}_di"

[[ "$LAB_ROOT" == /tmp/taxnest-rc-mariadb-* ]] || fail 'unsafe MariaDB root'
[[ "$RC_MARIADB_PORT" =~ ^[0-9]+$ ]] && ((RC_MARIADB_PORT >= 1024 && RC_MARIADB_PORT != 9000 && RC_MARIADB_PORT != 33117)) || fail 'unsafe MariaDB port'
for database in "$FULL_DB" "$UPGRADE_DB" "$DI_DB"; do [[ "$database" =~ ^taxnest_rc_[a-z0-9_]+$ ]] || fail 'unsafe database name'; done
mkdir -p "$EVIDENCE_DIR"
LOG="$EVIDENCE_DIR/mariadb-${MODE}.log"
exec > >(tee "$LOG") 2>&1

CTL="$ROOT/scripts/rc-mariadb-lab.sh"
GUARD="$(RC_NETWORK_GUARD_BUILD_DIR="$EVIDENCE_DIR/guard" bash "$ROOT/scripts/rc-network-build.sh")"
[[ -r "$GUARD" ]] || fail 'loopback-only egress guard could not be built'
export RC_MARIADB_LD_PRELOAD="$GUARD" RC_MARIADB_REQUIRE_EGRESS_GUARD=1
cleanup(){ ((KEEP)) || bash "$CTL" stop || true; }
trap cleanup EXIT
bash "$CTL" start
CLIENT="$(bash "$CTL" env | awk -F= '$1=="RC_MARIADB_CLIENT"{print substr($0,index($0,"=")+1)}')"
[[ -x "$CLIENT" ]] || fail 'MariaDB client unavailable'

clean_php() {
    env -i \
        PATH="$PATH" HOME="$(mktemp -d)" \
        APP_ENV=rc-mariadb APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' APP_DEBUG=false \
        DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$RC_MARIADB_PORT" DB_SOCKET="$SOCKET" DB_DATABASE="$DB_DATABASE" DB_USERNAME=root DB_PASSWORD='' DB_CONNECT_TIMEOUT=3 \
        HONOR_DATABASE_URL=0 CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=null \
        TAXNEST_RC_NO_EXTERNAL_FISCAL=1 FBR_API_URL='' FBR_SANDBOX_URL='' FBR_PRODUCTION_URL='' FBR_TOKEN='' PRA_API_URL='' PRA_SANDBOX_URL='' PRA_PRODUCTION_URL='' PRA_TOKEN='' \
        LD_PRELOAD="$GUARD" NO_PROXY='*' no_proxy='*' \
        RC_MARIADB_EVIDENCE_DIR="$EVIDENCE_DIR" \
        "$@"
}
mysql(){ env -i PATH="$PATH" HOME="$LAB_ROOT/home" TMPDIR="$LAB_ROOT/run" LANG=C LC_ALL=C TZ=UTC NO_PROXY='*' no_proxy='*' LD_PRELOAD="$GUARD" "$CLIENT" --protocol=socket --socket="$SOCKET" -uroot "$@"; }
reset(){
    [[ "$1" =~ ^taxnest_rc_[a-z0-9_]+$ ]] || fail unsafe-db
    mysql -e "DROP DATABASE IF EXISTS \`$1\`; CREATE DATABASE \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    export DB_DATABASE="$1"
}
checks(){
    find "$ROOT/database/migrations" -maxdepth 1 -name '*.php' -printf '%f\n' | LC_ALL=C sort >"$EVIDENCE_DIR/migration-files.txt"
    [[ "$(sort "$EVIDENCE_DIR/migration-files.txt" | uniq -d | wc -l)" == 0 ]] || fail duplicate-migrations
    awk '!/^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_.+\.php$/{bad=1}END{exit bad}' "$EVIDENCE_DIR/migration-files.txt" || fail invalid-migration-name
    awk -F_ '{print $1"_"$2"_"$3"_"$4,$0}' "$EVIDENCE_DIR/migration-files.txt" | sort | awk '$1==p{print p" => "n" | "$2}{p=$1;n=$2}' >"$EVIDENCE_DIR/migration-timestamp-ties.txt"
    printf 'RUN_ID=%s\nPORT=%s\nROOT=%s\n' "$RUN_ID" "$RC_MARIADB_PORT" "$LAB_ROOT"
    printf 'MIGRATION_FILES=%s\nTIMESTAMP_TIES=%s\n' "$(wc -l <"$EVIDENCE_DIR/migration-files.txt")" "$(wc -l <"$EVIDENCE_DIR/migration-timestamp-ties.txt")"
}
full(){
    reset "$FULL_DB"
    clean_php php artisan migrate --force --no-interaction
    clean_php php "$ROOT/tests/native/rc_mariadb_schema.php"
    clean_php php artisan migrate --force --no-interaction | grep -q 'Nothing to migrate' || fail non-idempotent-full-migration
}
upgrade(){
    local stage="$LAB_ROOT/upgrade-prefix"
    reset "$UPGRADE_DB"
    rm -rf "$stage"; mkdir -p "$stage"
    while read -r f; do
        [[ "$f" < 2026_09_15_100000 ]] && ln -s "$ROOT/database/migrations/$f" "$stage/$f"
    done <"$EVIDENCE_DIR/migration-files.txt"
    clean_php php artisan migrate --force --no-interaction --path="$stage" --realpath
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" seed
    clean_php php artisan migrate --force --no-interaction
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" verify
    clean_php php "$ROOT/tests/native/rc_mariadb_schema.php"
    # Rehearse rollback and reapplication of only this release's additive migrations.
    # The upgrade fixture is fictional and must match before and after each DDL phase.
    local entitlement=database/migrations/2027_01_01_000047_create_scoped_product_entitlements.php
    local distribution=database/migrations/2027_01_01_000051_create_distribution_stock_ledger.php
    local purchases=database/migrations/2027_01_13_090000_create_distribution_purchase_documents.php
    local sale_replay=database/migrations/2027_01_01_000052_create_pos_sale_replays.php
    clean_php php artisan migrate:rollback --force --no-interaction --path="$entitlement" --path="$distribution" --path="$sale_replay" --path="$purchases"
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME IN ('scoped_product_entitlements','pos_sale_replays') OR TABLE_NAME LIKE 'distribution\_%')")" == 0 ]] || fail bulk-additive-rollback-did-not-remove-tables
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" verify
    clean_php php artisan migrate --force --no-interaction --path="$entitlement" --path="$distribution" --path="$sale_replay" --path="$purchases"
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME IN ('scoped_product_entitlements','pos_sale_replays') OR TABLE_NAME LIKE 'distribution\_%')")" == 9 ]] || fail bulk-additive-reapplication-missing-tables
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" verify
    printf '%s\n' "PASS: native additive entitlement and Distribution rollback and reapply preserve legacy data"
    # The commercial and portal migrations have no real records on this disposable
    # upgrade. Use their actual batch because the legacy rollback rehearsal just ran.
    local connect_files=(
        database/migrations/2027_01_01_000{148,149,150,151,152}_*.php
    )
    local connect_paths=() path initial_batch tables columns trigger partner_table partner_columns artwork_owner
    local partner_path=database/migrations/2027_01_01_000153_create_connect_partner_art_delegations.php
    local completion_path=database/migrations/2027_01_01_000154_add_connect_di_usage_completions.php
    local completion_id=73422312 completion_columns proof_column
    [[ -f "$completion_path" ]] || fail missing-connect-di-completion-migration
    [[ -f "$partner_path" ]] || fail missing-connect-partner-art-migration
    [[ ${#connect_files[@]} == 5 ]] || fail connect-migration-file-count
    for path in "${connect_files[@]}"; do [[ -f "$path" ]] || fail missing-connect-migration; connect_paths+=(--path="$path"); done
    initial_batch="$(mysql -N "$UPGRADE_DB" -e "SELECT batch FROM migrations WHERE migration='2027_01_01_000148_create_connect_developer_access'")"
    [[ "$initial_batch" =~ ^[1-9][0-9]*$ ]] || fail connect-upgrade-batch
    tables="SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('connect_developer_access','connect_developer_vendors','connect_developer_requests','connect_reseller_profiles','connect_reseller_assignments','connect_reseller_events','connect_usage_statements','connect_usage_settlements','connect_receipt_brand_versions','connect_custom_domains')"
    columns="SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME,COLUMN_NAME) IN (('connect_invoice_inbox','receipt_brand_snapshot'),('connect_bank_claims','usage_invoice_id'),('connect_partner_branch_grants','reseller_assignment_key'),('connect_reseller_profiles','access_environment'))"
    trigger="SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='connect_reseller_reassign'"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$tables")" == 10 && "$(mysql -N "$UPGRADE_DB" -e "$columns")" == 4 && "$(mysql -N "$UPGRADE_DB" -e "$trigger")" == 1 ]] || fail connect-upgrade-incomplete
    local key_path=database/migrations/2027_01_01_000156_create_connect_production_key_requests.php
    local reseller_environment_path=database/migrations/2027_01_01_000156_scope_connect_reseller_profiles_by_environment.php
    local brand_environment_path=database/migrations/2027_01_01_000158_scope_connect_receipt_artwork_by_environment.php
    local key_table brand_environment_column brand_environment_index environment_paths path_stage refusal
    environment_paths=(--path="$key_path" --path="$reseller_environment_path" --path="$brand_environment_path")
    key_table="SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_production_key_requests'"
    brand_environment_column="SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_receipt_brand_versions' AND COLUMN_NAME='environment' AND REPLACE(COLUMN_DEFAULT, CHAR(39), '')='sandbox'"
    brand_environment_index="SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_receipt_brand_versions' AND INDEX_NAME='connect_receipt_brand_environment'"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$key_table")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_column")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_index")" == 4 ]] || fail connect-production-environment-upgrade-incomplete
    # These fictional rows live only in the disposable upgrade database. Verify
    # that rollback fails before any DDL while their review evidence is retained.
    local test_reseller_id=73422314 test_key_id=5a4a5ce5-701f-4921-8919-0e101561fff5 test_brand_id=5a4a5ce5-701f-4921-8919-0e101561fff6
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_reseller_profiles (franchise_id,state,generation,access_environment) VALUES ($test_reseller_id,'approved',7,'production')"
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_production_key_requests (id,company_id,branch_id,service,owner_id,reviewed_by,generation,action,status,expires_at) VALUES ('$test_key_id',1,1,'fbr_di',2,3,7,'issue','approved',NOW())"
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_receipt_brand_versions (id,company_id,branch_id,state,display_name,accent,logo_base64,logo_sha256,staged_by,reviewed_by,environment) VALUES ('$test_brand_id',1,1,'approved','Native regression fixture','#123456','AA==',REPEAT('c',64),2,3,'production')"
    for path_stage in "$key_path" "$reseller_environment_path" "$brand_environment_path"; do
        case "$path_stage" in
            "$key_path") refusal='Connect production key review history exists' ;;
            "$reseller_environment_path") refusal='Retain production reseller review history' ;;
            "$brand_environment_path") refusal='Retain production receipt artwork' ;;
        esac
        if clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" --path="$path_stage" >"$EVIDENCE_DIR/$(basename "$path_stage" .php)-refusal.log" 2>&1; then
            fail connect-production-retained-history-unexpected-rollback
        fi
        grep -Fq "$refusal" "$EVIDENCE_DIR/$(basename "$path_stage" .php)-refusal.log" || fail connect-production-retained-history-wrong-refusal
    done
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM connect_reseller_profiles WHERE franchise_id=$test_reseller_id AND generation=7 AND access_environment='production'")" == 1 ]] || fail connect-reseller-review-history-loss
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM connect_production_key_requests WHERE id='$test_key_id' AND generation=7 AND status='approved' AND reviewed_by=3")" == 1 ]] || fail connect-key-review-history-loss
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM connect_receipt_brand_versions WHERE id='$test_brand_id' AND logo_sha256=REPEAT('c',64) AND reviewed_by=3 AND environment='production'")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_index")" == 4 ]] || fail connect-artwork-review-history-loss
    mysql "$UPGRADE_DB" -e "DELETE FROM connect_receipt_brand_versions WHERE id='$test_brand_id'; DELETE FROM connect_production_key_requests WHERE id='$test_key_id'; DELETE FROM connect_reseller_profiles WHERE franchise_id=$test_reseller_id"
    # Unapply higher migrations before rolling back their underlying tables;
    # otherwise 000151 would drop the artwork environment column while 000158
    # remained recorded as applied.
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" "${environment_paths[@]}"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$columns")" == 3 && "$(mysql -N "$UPGRADE_DB" -e "$key_table")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_column")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_index")" == 0 ]] || fail connect-production-environment-rollback-incomplete
    completion_columns="SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_invoice_admissions' AND COLUMN_NAME IN ('di_usage_completion_state','di_usage_completion_hash') AND IS_NULLABLE='YES'"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$completion_columns")" == 2 ]] || fail incomplete-connect-di-completion-upgrade
    # Preserve an admission that predates completion metering. Either piece of
    # completion evidence alone must prevent a destructive rollback.
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_invoice_admissions (inbox_id,entitlement_id,purchase_document_id,quote_reference,quote_hash,identity_hash,admitted_epoch) VALUES ($completion_id,1,1,UUID(),REPEAT('a',64),REPEAT('b',64),1700000000)"
    for proof_column in di_usage_completion_state di_usage_completion_hash; do
        local proof_value=held
        [[ "$proof_column" != di_usage_completion_hash ]] || proof_value="$(printf '%064d' 1)"
        mysql "$UPGRADE_DB" -e "UPDATE connect_invoice_admissions SET $proof_column='$proof_value' WHERE inbox_id=$completion_id"
        if clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" --path="$completion_path" >"$EVIDENCE_DIR/connect-di-completion-$proof_column-refusal.log" 2>&1; then
            fail connect-di-retained-completion-unexpected-rollback
        fi
        grep -Fq 'Retain original Connect DI completion evidence' "$EVIDENCE_DIR/connect-di-completion-$proof_column-refusal.log" || fail connect-di-retained-completion-wrong-refusal
        [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT $proof_column FROM connect_invoice_admissions WHERE inbox_id=$completion_id")" == "$proof_value" ]] || fail connect-di-partial-completion-loss
        mysql "$UPGRADE_DB" -e "UPDATE connect_invoice_admissions SET $proof_column=NULL WHERE inbox_id=$completion_id AND $proof_column='$proof_value'"
    done
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" --path="$completion_path"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$completion_columns")" == 0 ]] || fail connect-di-completion-rollback-incomplete
    # First roll back delegated artwork alone while its underlying version table
    # still exists, and verify that the required original owner is restored.
    partner_table="SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_partner_art_delegations'"
    partner_columns="SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME,COLUMN_NAME) IN (('connect_partner_branch_grants','art_consent_nonce'),('connect_receipt_brand_versions','staged_by_franchise'),('connect_receipt_brand_versions','partner_delegation_id'))"
    artwork_owner="SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_receipt_brand_versions' AND COLUMN_NAME='staged_by'"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$partner_table")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$partner_columns")" == 3 && "$(mysql -N "$UPGRADE_DB" -e "$artwork_owner")" == YES ]] || fail connect-partner-art-upgrade-incomplete
    # This revoked delegation is a disposable structural fixture. No production
    # records are seeded, and the fixture is removed only after the evidence check.
    local fixture_id='5a4a5ce5-701f-4921-8919-0e101561fff4'
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_partner_art_delegations (id,company_id,branch_id,franchise_id,owner_id,assignment_key,consent_nonce,consent_id,granted_at,revoked_at) VALUES ('$fixture_id',1,1,1,1,UUID(),UUID(),1,NOW(),NOW())"
    if clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" --path="$partner_path" >"$EVIDENCE_DIR/connect-partner-art-rollback-refusal.log" 2>&1; then
        fail connect-retained-partner-art-unexpected-rollback
    fi
    grep -Fq 'Partner artwork history exists' "$EVIDENCE_DIR/connect-partner-art-rollback-refusal.log" || fail connect-retained-partner-art-wrong-refusal
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM connect_partner_art_delegations WHERE id='$fixture_id' AND revoked_at IS NOT NULL")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$partner_columns")" == 3 && "$(mysql -N "$UPGRADE_DB" -e "$artwork_owner")" == YES ]] || fail connect-retained-partner-art-partial-rollback
    mysql "$UPGRADE_DB" -e "DELETE FROM connect_partner_art_delegations WHERE id='$fixture_id' AND revoked_at IS NOT NULL"
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" --path="$partner_path"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$partner_table")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$partner_columns")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$artwork_owner")" == NO ]] || fail connect-partner-art-rollback-incomplete
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$initial_batch" "${connect_paths[@]}"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$tables")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$columns")" == 0 && "$(mysql -N "$UPGRADE_DB" -e "$trigger")" == 0 ]] || fail connect-additive-rollback-incomplete
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" verify
    clean_php php artisan migrate --force --no-interaction "${connect_paths[@]}" --path="$partner_path" --path="$completion_path" "${environment_paths[@]}"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$key_table")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_column")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$brand_environment_index")" == 4 ]] || fail connect-production-environment-reapplication-incomplete
    printf '%s\n' 'PASS: native Connect production environment migrations coexist, retain review evidence on rollback refusal, and reapply cleanly'
    [[ "$(mysql -N "$UPGRADE_DB" -e "$completion_columns")" == 2 && "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM connect_invoice_admissions WHERE inbox_id=$completion_id AND admitted_epoch=1700000000 AND identity_hash=REPEAT('b',64) AND di_usage_completion_state IS NULL AND di_usage_completion_hash IS NULL")" == 1 ]] || fail connect-di-completion-backfilled-or-lost-original
    [[ "$(mysql -N "$UPGRADE_DB" -e "$partner_table")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$partner_columns")" == 3 && "$(mysql -N "$UPGRADE_DB" -e "$artwork_owner")" == YES ]] || fail connect-partner-art-reapplication-incomplete
    [[ "$(mysql -N "$UPGRADE_DB" -e "$tables")" == 10 && "$(mysql -N "$UPGRADE_DB" -e "$columns")" == 4 && "$(mysql -N "$UPGRADE_DB" -e "$trigger")" == 1 ]] || fail connect-additive-reapplication-incomplete
    clean_php php "$ROOT/tests/native/rc_mariadb_upgrade_fixture.php" verify
    printf '%s\n' 'PASS: empty Connect portal, finance and white-label tables roll back and reapply with their columns and trigger while preserving legacy fixtures'
    # Synthetic accepted usage and central evidence must survive refused native rollbacks.
    # These IDs exist only in the isolated upgrade database.
    local usage_name=2027_01_01_000162_allow_connect_pos_usage_without_di_invoice
    local review_name=2027_01_01_000163_create_connect_ims_central_reviews
    local usage_path="database/migrations/$usage_name.php" review_path="database/migrations/$review_name.php"
    local usage_batch review_batch usage_nullable review_fixture di_fixture pos_fixtures
    usage_batch="$(mysql -N "$UPGRADE_DB" -e "SELECT batch FROM migrations WHERE migration='$usage_name'")"
    review_batch="$(mysql -N "$UPGRADE_DB" -e "SELECT batch FROM migrations WHERE migration='$review_name'")"
    [[ "$usage_batch" =~ ^[1-9][0-9]*$ && "$review_batch" =~ ^[1-9][0-9]*$ ]] || fail connect-pos-review-migration-batches
    usage_nullable="SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_accepted_usage' AND COLUMN_NAME='native_invoice_id'"
    di_fixture="SELECT COUNT(*) FROM connect_accepted_usage WHERE inbox_id=73422321 AND native_invoice_id=73422311 AND fiscal_hash=REPEAT('a',64) AND entitlement_id=73422320 AND ordinal=1 AND charge_minor=0 AND accepted_epoch=1700000000"
    pos_fixtures="SELECT COUNT(*) FROM connect_accepted_usage WHERE native_invoice_id IS NULL AND entitlement_id=73422320 AND accepted_epoch=1700000001 AND ((inbox_id=73422322 AND fiscal_hash=REPEAT('b',64) AND ordinal=2 AND charge_minor=250) OR (inbox_id=73422323 AND fiscal_hash=REPEAT('c',64) AND ordinal=3 AND charge_minor=250))"
    review_fixture="SELECT COUNT(*) FROM connect_ims_central_reviews WHERE inbox_id=73422322 AND fiscal_hash=REPEAT('b',64) AND evidence_hash=REPEAT('d',64) AND signature='fictional-upgrade-review' AND created_at='2026-01-01 00:00:00'"
    mysql "$UPGRADE_DB" -e "INSERT INTO connect_accepted_usage (inbox_id,native_invoice_id,fiscal_hash,entitlement_id,ordinal,charge_minor,accepted_epoch) VALUES (73422321,73422311,REPEAT('a',64),73422320,1,0,1700000000),(73422322,NULL,REPEAT('b',64),73422320,2,250,1700000001),(73422323,NULL,REPEAT('c',64),73422320,3,250,1700000001); INSERT INTO connect_ims_central_reviews (inbox_id,evidence_hash,fiscal_hash,signature,created_at) VALUES (73422322,REPEAT('d',64),REPEAT('b',64),'fictional-upgrade-review','2026-01-01 00:00:00')"
    if clean_php php artisan migrate:rollback --force --no-interaction --batch="$review_batch" --path="$review_path" >"$EVIDENCE_DIR/connect-ims-central-review-refusal.log" 2>&1; then
        fail connect-ims-central-review-unexpected-rollback
    fi
    grep -Fq 'preserve original IMS verification evidence' "$EVIDENCE_DIR/connect-ims-central-review-refusal.log" || fail connect-ims-central-review-wrong-refusal
    if clean_php php artisan migrate:rollback --force --no-interaction --batch="$usage_batch" --path="$usage_path" >"$EVIDENCE_DIR/connect-pos-usage-refusal.log" 2>&1; then
        fail connect-pos-usage-unexpected-rollback
    fi
    grep -Fq 'preserve the original usage records' "$EVIDENCE_DIR/connect-pos-usage-refusal.log" || fail connect-pos-usage-wrong-refusal
    [[ "$(mysql -N "$UPGRADE_DB" -e "$usage_nullable")" == YES && "$(mysql -N "$UPGRADE_DB" -e "$di_fixture")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$pos_fixtures")" == 2 && "$(mysql -N "$UPGRADE_DB" -e "$review_fixture")" == 1 ]] || fail connect-pos-review-history-loss
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM migrations WHERE migration IN ('$usage_name','$review_name')")" == 2 ]] || fail connect-pos-review-migration-history-loss
    # Remove only disposable test evidence. The compatible DI original remains populated.
    mysql "$UPGRADE_DB" -e "DELETE FROM connect_ims_central_reviews WHERE inbox_id=73422322 AND evidence_hash=REPEAT('d',64); DELETE FROM connect_accepted_usage WHERE inbox_id IN (73422322,73422323) AND entitlement_id=73422320 AND native_invoice_id IS NULL"
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$review_batch" --path="$review_path"
    clean_php php artisan migrate:rollback --force --no-interaction --batch="$usage_batch" --path="$usage_path"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$usage_nullable")" == NO && "$(mysql -N "$UPGRADE_DB" -e "$di_fixture")" == 1 ]] || fail connect-pos-usage-clean-rollback-data-loss
    [[ "$(mysql -N "$UPGRADE_DB" -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='connect_ims_central_reviews'")" == 0 ]] || fail connect-ims-central-review-clean-rollback-incomplete
    clean_php php artisan migrate --force --no-interaction --path="$usage_path" --path="$review_path"
    [[ "$(mysql -N "$UPGRADE_DB" -e "$usage_nullable")" == YES && "$(mysql -N "$UPGRADE_DB" -e "$di_fixture")" == 1 && "$(mysql -N "$UPGRADE_DB" -e "$review_fixture")" == 0 ]] || fail connect-pos-review-reapplication-data-loss
    printf '%s\n' 'PASS: native Connect POS usage and IMS review reject destructive rollback and safely reapply with DI history'
    clean_php php artisan migrate --force --no-interaction | grep -q 'Nothing to migrate' || fail non-idempotent-upgrade-migration
}
reviewed_callback(){
    export DB_DATABASE="$FULL_DB"
    clean_php php "$ROOT/tests/native/rc_reviewed_device_proof.php" | tee "$EVIDENCE_DIR/reviewed-device-proof.log"
    grep -Fqx "PASS: native reviewed proof exact collation scope default HOLD stale authority and concurrent append-only revocation" "$EVIDENCE_DIR/reviewed-device-proof.log" || fail reviewed-device-proof-missing-success-proof
    grep -Fqx "PASS: native standalone duplicate reviewed callbacks preserve one fiscal identity and frozen environment refuses dispatch" "$EVIDENCE_DIR/reviewed-device-proof.log" || fail reviewed-device-proof-callback-missing-success-proof
}
concurrency(){
    export DB_DATABASE="$FULL_DB"
    clean_php php "$ROOT/tests/native/rc_pos_offline_day_close_replay.php" | tee "$EVIDENCE_DIR/pos-offline-day-close-replay.log"
    grep -Fqx "PASS: native POS simultaneous retries acknowledge the original deleted Local cash bill without sale payment close history inventory fiscal or print mutations" "$EVIDENCE_DIR/pos-offline-day-close-replay.log" || fail pos-offline-day-close-replay-missing-proof
    clean_php php "$ROOT/tests/native/rc_mariadb_concurrency.php"
    clean_php php "$ROOT/tests/native/rc_connect_ims_dispatch.php" | tee "$EVIDENCE_DIR/connect-ims-concurrency.log"
    grep -Fqx 'PASS CONNECT-IMS two workers, one original and one Agent queue entry.' "$EVIDENCE_DIR/connect-ims-concurrency.log" || fail connect-ims-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_connect_pra_dispatch.php" | tee "$EVIDENCE_DIR/connect-pra-concurrency.log"
    grep -Fqx 'PASS: two concurrent MariaDB/PRA workers, one committed reservation and sandbox HTTP fake, one pending read, one saved original receipt.' "$EVIDENCE_DIR/connect-pra-concurrency.log" || fail connect-pra-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_connect_di_dispatch.php" | tee "$EVIDENCE_DIR/connect-di-concurrency.log"
    grep -Fq 'PASS CONNECT-DI-SANDBOX-CONCURRENCY' "$EVIDENCE_DIR/connect-di-concurrency.log" || fail connect-di-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_connect_commercial_contention.php" | tee "$EVIDENCE_DIR/connect-commercial-concurrency.log"
    grep -Fqx 'PASS: concurrent cross-product bank allocation, two original DI acceptance accruals, two replays, one included and one overage, no provider contact.' "$EVIDENCE_DIR/connect-commercial-concurrency.log" || fail connect-commercial-missing-concurrency-proof
    grep -Fqx 'PASS: single reviewed overage invoice and single settlement under concurrent Connect billing workers.' "$EVIDENCE_DIR/connect-commercial-concurrency.log" || fail connect-commercial-overage-settlement-missing-proof
    clean_php php "$ROOT/tests/native/rc_connect_reseller_transfer.php" | tee "$EVIDENCE_DIR/connect-reseller-transfer.log"
    grep -Fqx 'PASS CONNECT-RESELLER-TRANSFER MariaDB trigger invalidated assignment and fresh consent on A-to-B-to-A, preserved legacy consent, and rolled back atomically.' "$EVIDENCE_DIR/connect-reseller-transfer.log" || fail connect-reseller-transfer-missing-proof
    grep -Fqx 'PASS CONNECT-PARTNER-ART-TRANSFER MariaDB second reviewers could not approve stale artwork after paid term revocation or A-to-B-to-A.' "$EVIDENCE_DIR/connect-reseller-transfer.log" || fail connect-partner-art-stale-review-missing-proof
    clean_php php "$ROOT/tests/native/rc_connect_custom_domain_race.php" | tee "$EVIDENCE_DIR/connect-domain-race.log"
    grep -Fqx 'PASS: two competing tenant DNS proof snapshots in MariaDB yielded exactly one verified hostname. No external DNS.' "$EVIDENCE_DIR/connect-domain-race.log" || fail connect-domain-ownership-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_connect_native_collection.php" | tee "$EVIDENCE_DIR/connect-native-collection.log"
    grep -Fqx 'PASS CONNECT-NATIVE-COLLECTION two School and Hospital worker pairs each retained one bound native payment, one mirror and original, safe schema rollback and ordinary native receipts.' "$EVIDENCE_DIR/connect-native-collection.log" || fail connect-native-collection-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_mariadb_hr_leave_quota.php"
    clean_php php "$ROOT/tests/native/rc_notification_concurrency.php"
    clean_php php "$ROOT/tests/native/rc_staff_discount_concurrency.php"
    clean_php php "$ROOT/tests/native/rc_school_fee_concurrency.php" | tee "$EVIDENCE_DIR/school-fee-concurrency.log"
    clean_php php "$ROOT/tests/native/rc_greetings_concurrency.php" | tee "$EVIDENCE_DIR/greetings-concurrency.log"
    clean_php php "$ROOT/tests/native/rc_madadgar_budget.php" | tee "$EVIDENCE_DIR/madadgar-budget.log"
    clean_php php "$ROOT/tests/native/rc_pilot_fiscal_control.php" | tee "$EVIDENCE_DIR/pilot-fiscal-control.log"
    grep -Fqx "PASS: native School Hospital concurrent OFF and rejected ON remain disabled with exact audit current actor denial atomic rollback and unchanged acknowledgements foreign tenant no provider calls" "$EVIDENCE_DIR/pilot-fiscal-control.log" || fail pilot-fiscal-control-missing-proof
    grep -Fqx "PASS: native School Hospital OFF IMS DI snapshots survive concurrent control and same-route unknown recovery without mutation backfill or provider calls" "$EVIDENCE_DIR/pilot-fiscal-control.log" || fail pilot-fiscal-route-snapshot-missing-proof
    grep -Fqx "PASS: native Hospital per-payment route version2 independent of null bill route immutable same-route HOLD no backfill no provider calls" "$EVIDENCE_DIR/pilot-fiscal-control.log" || fail hospital-payment-route-missing-proof
    clean_php php "$ROOT/tests/native/rc_platform_expense_concurrency.php" | tee "$EVIDENCE_DIR/platform-expense-concurrency.log"
    grep -Fqx "PASS: native platform expense duplicate request and reversal preserve one immutable original and offset with audit; changed data, current demotion and tenant guards denied; competing admin reversal bounded; no payment executed" "$EVIDENCE_DIR/platform-expense-concurrency.log" || fail platform-expense-missing-concurrency-proof
    clean_php php "$ROOT/tests/native/rc_madadgar_escalation.php" | tee "$EVIDENCE_DIR/madadgar-escalation.log"
    grep -Fqx "PASS: native escalation same-ID atomic retry, one confirmation, daily cap race, original reference recovered, no external sends" "$EVIDENCE_DIR/madadgar-escalation.log" || fail madadgar-escalation-missing-proof
    grep -Fqx "PASS: native AI budget current-read concurrent cap unknown-cost retention and no provider calls" "$EVIDENCE_DIR/madadgar-budget.log" || fail madadgar-budget-missing-proof
    clean_php php "$ROOT/tests/native/rc_delivery_credit_concurrency.php" | tee "$EVIDENCE_DIR/delivery-credit-concurrency.log"
    clean_php php "$ROOT/tests/native/rc_hospital_collection_concurrency.php" | tee "$EVIDENCE_DIR/hospital-collection-concurrency.log"
    grep -Fqx "PASS synthetic greeting concurrent claim exactly one delivery" "$EVIDENCE_DIR/greetings-concurrency.log" || fail greeting-single-delivery-missing-proof
    grep -Fqx "PASS synthetic greeting ambiguous HOLD no resend" "$EVIDENCE_DIR/greetings-concurrency.log" || fail greeting-unknown-hold-missing-proof
    grep -Fqx "PASS: native retained delivery credit duplicate recovery is single and concurrent overcollection rejected" "$EVIDENCE_DIR/delivery-credit-concurrency.log" || fail delivery-credit-missing-proof
    grep -Fqx "PASS: native hospital duplicate recovery, concurrent overpayment exclusion, immutable close and payment-close race" "$EVIDENCE_DIR/hospital-collection-concurrency.log" || fail hospital-core-missing-proof
    grep -Fqx "PASS: native multi-service bank/card duplicate recovery, reference tamper rejection and immutable noncash closing" "$EVIDENCE_DIR/hospital-collection-concurrency.log" || fail hospital-multi-service-missing-proof
    grep -Fqx "PASS: native School multi-head card duplicate recovery, concurrent bank overpayment exclusion, cash-only close and immutable partial-payment replay" "$EVIDENCE_DIR/school-fee-concurrency.log" || fail school-multi-head-missing-proof
    reviewed_callback
    clean_php php "$ROOT/tests/native/rc_cashier_online_policy.php" | tee "$EVIDENCE_DIR/cashier-online-policy.log"
    grep -Fqx "PASS: native cashier policy schema default OFF owner-only settings current-session enforcement and tenant isolation" "$EVIDENCE_DIR/cashier-online-policy.log" || fail cashier-policy-missing-proof
    clean_php php "$ROOT/tests/native/rc_local_collection_lifecycle.php" | tee "$EVIDENCE_DIR/local-collection-lifecycle.log"
    grep -Fqx "PASS: native local School/Hospital bin and restore preserve exact snapshots; purge rollback restores all rows and audited purge removes target only" "$EVIDENCE_DIR/local-collection-lifecycle.log" || fail local-collection-lifecycle-missing-proof
    grep -Fqx "PASS: native school duplicate collection and close remain single; collect-close race serializes cash; post-close replay preserved and fresh payment rejected" "$EVIDENCE_DIR/school-fee-concurrency.log" || fail school-fee-concurrency-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_di_invoice_inventory.php" | tee "$EVIDENCE_DIR/di-invoice-inventory.log"
    grep -Fqx "PASS: native DI retained stock diagnostic links exact scoped pagination forged tenant and branch rejected rollback preserved" "$EVIDENCE_DIR/di-invoice-inventory.log" || fail di-stock-diagnostics-missing-proof
    grep -Fqx "PASS: native DI frozen inventory duplicate acceptance posts once concurrent overreturn refused exact four decimals and rollback preserved" "$EVIDENCE_DIR/di-invoice-inventory.log" || fail di-invoice-inventory-missing-proof
    clean_php php "$ROOT/tests/native/rc_di_billing_packing.php" | tee "$EVIDENCE_DIR/di-billing-packing.log"
    clean_php php "$ROOT/tests/native/rc_prospective_policy_concurrency.php" | tee "$EVIDENCE_DIR/prospective-policy-concurrency.log"
    grep -Fqx "PASS: native selected trial concurrent reviewed proof preserves exact72h and one paid term invoice receipt audit; partial rollback, retry, paid grace renewal, expired history reprint, current role and legacy retained; no payment executed" "$EVIDENCE_DIR/prospective-policy-concurrency.log" || fail prospective-policy-missing-native-proof
    clean_php php "$ROOT/tests/native/rc_prospective_quota_retention.php" | tee "$EVIDENCE_DIR/prospective-quota-retention.log"
    grep -Fqx "PASS: native prospective quota concurrent capture delete retry retains one paid slot; trial excluded renewal no reset changed source refused atomic rollback unknown aggregate hold legacy preserved" "$EVIDENCE_DIR/prospective-quota-retention.log" || fail prospective-quota-missing-native-proof
    clean_php php "$ROOT/tests/native/rc_fbr_quota_retention.php" | tee "$EVIDENCE_DIR/fbr-quota-retention.log"
    grep -Fqx "PASS: native FBR prospective concurrent capture delete retry retains paid quota; mixed day-close excludes trial renewal no reset changed source denied rollback and legacy preserved no fiscal calls" "$EVIDENCE_DIR/fbr-quota-retention.log" || fail fbr-quota-missing-native-proof
    clean_php php "$ROOT/tests/native/rc_fbr_quota_admission.php" | tee "$EVIDENCE_DIR/fbr-quota-admission.log"
    grep -Fqx "PASS: native Connect stale-snapshot replay returns original and rejects changed payload without dispatch" "$EVIDENCE_DIR/fbr-quota-admission.log" || fail connect-inbox-missing-replay-proof
    grep -Fqx "PASS: native FBR actual store old-snapshot distinct UUID last-slot race admits one; identical UUID race and full-quota replay return same bill without fiscal calls" "$EVIDENCE_DIR/fbr-quota-admission.log" || fail fbr-quota-missing-admission-proof
    grep -Fqx "PASS: native FBR stale-snapshot counter race preserves one ordinary slot with a Connect sandbox mirror and no fiscal calls" "$EVIDENCE_DIR/fbr-quota-admission.log" || fail fbr-quota-missing-connect-sandbox-proof
    clean_php php "$ROOT/tests/native/rc_di_pra_quota_admission.php" | tee "$EVIDENCE_DIR/di-pra-quota-admission.log"
    grep -Fqx "PASS: native DI PRA old-snapshot distinct bill last-slot admission permits one; DI same-claim retry unknown hold definite rejection and frozen production expiry preserved without provider calls" "$EVIDENCE_DIR/di-pra-quota-admission.log" || fail di-pra-quota-missing-admission-proof
    clean_php php "$ROOT/tests/native/rc_local_pilot_quota_concurrency.php" | tee "$EVIDENCE_DIR/local-pilot-quota-concurrency.log"
    grep -Fqx "PASS: native School Hospital paid last-slot serialized under old RR snapshot; same payment recovers same receipt changed data rejected cash unchanged no fiscal calls" "$EVIDENCE_DIR/local-pilot-quota-concurrency.log" || fail local-pilot-quota-missing-native-proof
    grep -Fqx "PASS: native School Hospital old RR partial balance excludes overpayment; payment-close race and saved closing cash immutable on same-receipt retry and changed-data rejection" "$EVIDENCE_DIR/local-pilot-quota-concurrency.log" || fail local-pilot-quota-missing-close-proof
    clean_php php "$ROOT/tests/native/rc_di_quota_stock_lock_order.php" | tee "$EVIDENCE_DIR/di-quota-stock-lock-order.log"
    grep -Fqx "PASS: native DI quota reservation callback and receiving serialize company before invoice product; exact stock and duplicate ACK preserved including expired subscription without provider calls" "$EVIDENCE_DIR/di-quota-stock-lock-order.log" || fail di-quota-stock-lock-order-missing-proof
    clean_php php "$ROOT/tests/native/rc_fbr_quota_stock_lock_order.php" | tee "$EVIDENCE_DIR/fbr-quota-stock-lock-order.log"
    grep -Fqx "PASS: native FBR receiving overlaps actual last-slot sale with company-first locks exact stock movements and same UUID replay without fiscal calls" "$EVIDENCE_DIR/fbr-quota-stock-lock-order.log" || fail fbr-quota-stock-lock-order-missing-proof
    clean_php php "$ROOT/tests/native/rc_paid_renewal.php" | tee "$EVIDENCE_DIR/paid-renewal.log"
    clean_php php "$ROOT/tests/native/rc_trial_signup.php" | tee "$EVIDENCE_DIR/trial-signup.log"
    clean_php php "$ROOT/tests/native/rc_subscription_financial_adjustments.php" | tee "$EVIDENCE_DIR/subscription-financial-adjustments.log"
    grep -Fqx "PASS: native concurrent trial creation returns one frozen zero-price term; paid company and documents unchanged" "$EVIDENCE_DIR/trial-signup.log" || fail trial-signup-missing-success-proof
    grep -Fqx "PASS: native concurrent paid renewal preserves remaining term once; retry and other company preserved" "$EVIDENCE_DIR/paid-renewal.log" || fail paid-renewal-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_password_reset_grant.php" | tee "$EVIDENCE_DIR/password-reset-grant.log"
    clean_php php "$ROOT/tests/native/rc_two_step_login.php" | tee "$EVIDENCE_DIR/two-step-login.log"
    clean_php php "$ROOT/tests/native/rc_audit_export_retention.php" | tee "$EVIDENCE_DIR/audit-export-retention.log"
    grep -Fqx "PASS: native concurrent audit export expiry retains history and invoices; foreign paths and current exports preserved" "$EVIDENCE_DIR/audit-export-retention.log" || fail audit-export-retention-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_company_deletion_lifecycle.php" | tee "$EVIDENCE_DIR/company-deletion-lifecycle.log"
    grep -Fqx "PASS: native concurrent verified company deletion request creates one exact hold; restore revokes only browser sessions and preserves foreign tenant and Agent pairing" "$EVIDENCE_DIR/company-deletion-lifecycle.log" || fail company-deletion-lifecycle-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_restore_security_quarantine.php" | tee "$EVIDENCE_DIR/restore-security-quarantine.log"
    grep -Fqx "PASS: native post-restore quarantine revokes browser, reset, reporting and consultant access; company rows and Agent pairing remain exact" "$EVIDENCE_DIR/restore-security-quarantine.log" || fail restore-security-quarantine-missing-success-proof
    grep -Fqx "PASS: native restore epoch refuses stale administrator sessions and remember cookies; fresh login succeeds" "$EVIDENCE_DIR/restore-security-quarantine.log" || fail restore-session-epoch-missing-proof
    clean_php php "$ROOT/tests/native/rc_support_case_lifecycle.php" | tee "$EVIDENCE_DIR/support-case-lifecycle.log"
    grep -Fqx "PASS: native reviewed company purge retains support identity and immutable history without cross-tenant loss" "$EVIDENCE_DIR/support-case-lifecycle.log" || fail support-purge-retention-missing-proof
    grep -Fqx "PASS: native support duplicate links remain idempotent and preserve both case states and other tenant" "$EVIDENCE_DIR/support-case-lifecycle.log" || fail support-links-missing-proof
    grep -Fqx "PASS: native support SLA and concurrent resolution retain one exact build; reopen keeps history and other company unchanged" "$EVIDENCE_DIR/support-case-lifecycle.log" || fail support-case-lifecycle-missing-success-proof
    grep -Fqx "PASS: native concurrent two-step controller permits one TOTP and one recovery use; other account unchanged" "$EVIDENCE_DIR/two-step-login.log" || fail two-step-single-use-missing-success-proof
    grep -Fqx "PASS: native password reset grant permits one concurrent completion and preserves other account" "$EVIDENCE_DIR/password-reset-grant.log" || fail password-reset-grant-missing-success-proof
    grep -Fqx "PASS: native reset rotates the company browser session generation atomically" "$EVIDENCE_DIR/password-reset-grant.log" || fail password-reset-session-generation-missing-success-proof
    grep -Fqx "PASS: native reset link claim preserves its original TIMESTAMP deadline" "$EVIDENCE_DIR/password-reset-grant.log" || fail password-reset-link-deadline-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_fbr_refund_diagnostic_evidence.php" | tee "$EVIDENCE_DIR/fbr-refund-diagnostic-evidence.log"
    grep -Fqx "PASS: native FBR registered projected refund JSON integer binary identity exact tenant branch return-parent chain rejects forged aliases and missing links; IDs-only cursor includes late arrivals without provider calls" "$EVIDENCE_DIR/fbr-refund-diagnostic-evidence.log" || fail fbr-refund-diagnostic-missing-native-proof
    clean_php php "$ROOT/tests/native/rc_diagnostic_source_collection.php" | tee "$EVIDENCE_DIR/diagnostic-source-observations.log"
    grep -Fqx "PASS: native IMS links and print source read/collection retain exact tenant/product attribution and unchanged bill" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-ims-print-attribution-missing-success-proof
    grep -Fqx "PASS: native shared source excludes global and foreign rows; exhausted cursor retains window evidence and original rows" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-shared-source-attribution-missing-success-proof
    grep -Fqx "PASS: native company-linked Live Ops source retains safe job/release identifiers without exposing payloads or claiming deployment" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-live-ops-source-attribution-missing-success-proof
    grep -Fqx "PASS: native exact branch source scope excludes sibling and foreign rows; company-wide collection is not branch proof" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-branch-source-attribution-missing-success-proof
    grep -Fqx "PASS: native bounded source export reuses exact branch scope, redaction and unchanged retained rows" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-bounded-source-export-missing-success-proof
    grep -Fqx "PASS: native healthcare bill follows exact tenant-scoped clinical, pharmacy and stock source IDs without changing rows" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-health-source-attribution-missing-success-proof
    grep -Fqx "PASS: native concurrent source observation is idempotent, scoped and preserves source rows" "$EVIDENCE_DIR/diagnostic-source-observations.log" || fail diagnostic-source-observations-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_live_ops_daily_evidence_load.php" | tee "$EVIDENCE_DIR/live-ops-daily-evidence-load.log"
    grep -q '^PASS: native Daily Ops 7-day multi-product concurrent reads use an indexed bounded plan;' "$EVIDENCE_DIR/live-ops-daily-evidence-load.log" || fail live-ops-daily-evidence-load-missing-native-proof
    grep -Fqx "PASS: native concurrent reviewed payment retains one immutable invoice and receipt" "$EVIDENCE_DIR/paid-renewal.log" || fail paid-renewal-documents-missing-success-proof
    grep -Fqx "PASS: native concurrent refund evidence stays bounded, idempotent and append-only; reversal, billing records and second tenant preserved" "$EVIDENCE_DIR/subscription-financial-adjustments.log" || fail subscription-financial-adjustments-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_elaan_scope.php"
    clean_php php "$ROOT/tests/native/rc_pra_incident_timeline.php"
    clean_php php "$ROOT/tests/native/rc_survey_company_response.php"
    clean_php php "$ROOT/tests/native/rc_distribution_stock_concurrency.php" | tee "$EVIDENCE_DIR/distribution-stock-concurrency.log"
    grep -Fqx "PASS: native Distribution competing transfers preserve exact stock and replay the original movement pair" "$EVIDENCE_DIR/distribution-stock-concurrency.log" || fail distribution-stock-missing-native-proof
    grep -Fqx "PASS: native Distribution interrupted receipt and credit reconcile after retry" "$EVIDENCE_DIR/distribution-stock-concurrency.log" || fail distribution-purchase-missing-native-proof
    clean_php php "$ROOT/tests/native/rc_b03_customer_identity.php" | tee "$EVIDENCE_DIR/b03-customer-identity.log"
    grep -Fqx "PASS: six simultaneous actual customer-store controller workers share one canonical identity; native SQL phone variants, foreign country and second tenant preserved" "$EVIDENCE_DIR/b03-customer-identity.log" || fail b03-customer-identity-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_b01_company_state.php" | tee "$EVIDENCE_DIR/b01-company-state.log"
    grep -Fqx "PASS: six concurrent B01 status requests create one transition and audit; stale activation refused; subscription and second company unchanged" "$EVIDENCE_DIR/b01-company-state.log" || fail b01-company-state-missing-success-proof
    clean_php php "$ROOT/tests/native/rc_admin_bill_disposition.php"
    clean_php php "$ROOT/tests/native/rc_optional_local_bill_archive.php"
}
di(){
    reset "$DI_DB"
    clean_php php artisan migrate --force --no-interaction
    clean_php php "$ROOT/scripts/tests/di-fiscal-mariadb-check.php"
}
fbrpos_numbering(){
    reset "taxnest_rc_${RUN_ID}_numbering"
    clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-numbering-native-worker.php" seed
    local pids=()
    for i in {1..12}; do
        clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-numbering-native-worker.php" issue >"$EVIDENCE_DIR/fbrpos-number-$i.log" 2>&1 &
        pids+=("$!")
    done
    local failed=0
    for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
    (( failed == 0 )) || fail 'FBR POS concurrent allocator failed; inspect worker logs'
    clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-numbering-native-worker.php" verify
}
checks
fbrpos_claims(){
    reset "taxnest_rc_${RUN_ID}_claims"
    clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-agent-claim-native-worker.php" seed
    local pids=() failed=0
    for i in {1..12}; do
        clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-agent-claim-native-worker.php" claim >"$EVIDENCE_DIR/fbrpos-claim-$i.log" 2>&1 &
        pids+=("$!")
    done
    for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
    (( failed == 0 )) || fail 'FBR POS claim worker failed'
    [[ "$(grep -h '^won$' "$EVIDENCE_DIR"/fbrpos-claim-*.log | wc -l)" == 1 ]] || fail 'Multiple workers dispatched one FBR POS invoice'
    clean_php env RC_SAFE_RUN=1 php "$ROOT/scripts/tests/fbrpos-agent-claim-native-worker.php" verify
}
case "$MODE" in
    all) full; upgrade; concurrency; di; fbrpos_numbering; fbrpos_claims ;;
    full) full ;;
    upgrade) upgrade ;;
    concurrency) full; concurrency ;;
    reviewed_callback) full; reviewed_callback ;;
    di) di ;;
esac
printf 'PASS: MariaDB RC lab mode=%s completed; raw evidence=%s\n' "$MODE" "$EVIDENCE_DIR"
