#!/bin/bash
# Elaan (What's New) insert helper — Task 999
# Creates a published AppUpdate row so POS/FBR users see the bell badge + popup
# after a deploy. Run this BEFORE (or after) each deploy.
#
# Usage (live — default):
#   bash scripts/elaan-insert.sh \
#     --title "Naya update — August 2026" \
#     --point "Pehla kaam theek hua" \
#     --point "Doosra feature add kiya" \
#     [--audience pos|fbr_pos|di|all]   (default: pos) \
#     [--category restaurant] [--category pharmacy] ...   (repeatable; none = all shops)
#
# Usage (dev local DB):
#   bash scripts/elaan-insert.sh --dev \
#     --title "Test elaan" \
#     --point "Test point 1"
#
# Usage (committed spec — GitHub Actions after Environment approval + SSH):
#   bash scripts/elaan-insert.sh --from-file deploy/elaan.yml --deploy-sha="$TARGET_SHA"
#
# --deploy-sha (required for CI) is stored only in the internal deployment_key
# column. It is never appended to customer-visible title or points.
#
# Idempotency: CI uses the internal deployment key; local/manual use the title.
# exists, treat that as a successful no-op (ELAAN_EXISTS, or the legacy
# "title already exists ... will not duplicate or re-date" message even when
# PHP exited 1). Do not insert a duplicate and do not re-date the existing
# row. The CI runner classifies
# ssh/php output via scripts/lib/elaan-insert-outcome.py so a non-zero remote
# status cannot mask that no-op as "PHP bootstrap failed on live".
# The reserved Daily L001 title is always rejected (never inserted/updated).
#
# Rules (from .agents/memory/pos-whats-new-updates.md):
#   - points MUST be a PHP array on the way in (never a pre-encoded JSON string).
#   - AppUpdate model's setPointsAttribute handles encoding — just pass the array.
#   - audience 'pos' = PRA POS, 'fbr_pos' = FBR POS, 'all' = both panels.
#   - --category narrows the elaan to shops on those business categories
#     (Task 1585). No --category = every shop of that audience. Unknown keys
#     are rejected by the model normalizer, so the row would silently widen —
#     the PHP side below fails loudly instead.
#   - Editing an existing row does NOT reset seen rows — always create a NEW row.
#
# After running, verify the row appeared: check /admin/app-updates on live.

set -uo pipefail
cd "$(dirname "$0")/.."

# shellcheck source=scripts/lib/live-host.sh
source "$(dirname "$0")/lib/live-host.sh"
live_host_assert_not_retired || exit 1
KEY="$LIVE_SSH_KEY"
HOST="$LIVE_SSH_HOST"
SSH_OPTS=("${LIVE_SSH_OPTS[@]}")

fail() { echo ""; echo "ELAAN INSERT FAILED: $*" >&2; exit 1; }

# Classify PHP/SSH output on this machine (CI or operator laptop). Never SSH.
classify_elaan_outcome() {
  printf '%s' "$2" | python3 "$(dirname "$0")/lib/elaan-insert-outcome.py" --rc "$1" --text-from-stdin
}

# ---------------------------------------------------------- Parse args
TITLE=""
AUDIENCE="pos"
ELAAN_TYPE="improvement"
DEV=0
DRY_RUN=0
FROM_FILE=""
DEPLOY_SHA=""
declare -a POINTS=()
declare -a CATEGORIES=()

while [ $# -gt 0 ]; do
  case "$1" in
    --title)      shift; TITLE="$1" ;;
    --point)      shift; POINTS+=("$1") ;;
    --audience)   shift; AUDIENCE="$1" ;;
    --category)   shift; CATEGORIES+=("$1") ;;
    --from-file)  shift; FROM_FILE="$1" ;;
    --deploy-sha) shift; DEPLOY_SHA="$1" ;;
    --deploy-sha=*) DEPLOY_SHA="${1#--deploy-sha=}" ;;
    --dev)        DEV=1 ;;
    --dry-run)    DRY_RUN=1 ;;
    *) echo "Unknown arg: $1" >&2; exit 1 ;;
  esac
  shift
done

if [ -n "$FROM_FILE" ]; then
  [ -f "$FROM_FILE" ] || fail "--from-file not found: $FROM_FILE"
  command -v python3 >/dev/null 2>&1 || fail "python3 is required to parse $FROM_FILE"
  SPEC_BASH=$(python3 "$(dirname "$0")/lib/elaan-spec-parse.py" --bash "$FROM_FILE") \
    || fail "could not parse Elaan spec $FROM_FILE"
  eval "$SPEC_BASH"
fi

[ -n "$TITLE" ] || fail "--title is required"
if [ -n "$DEPLOY_SHA" ] && ! printf '%s' "$DEPLOY_SHA" | grep -qE '^[0-9a-fA-F]{40}$'; then
  fail "--deploy-sha must be exactly 40 hexadecimal characters"
fi
[ ${#POINTS[@]} -gt 0 ] || fail "at least one --point is required"
case "$AUDIENCE" in pos|fbr_pos|di|all) ;; *) fail "--audience must be pos, fbr_pos, di, or all" ;; esac
case "$ELAAN_TYPE" in feature|improvement|"") ;; *) fail "type must be feature or improvement" ;; esac
[ -n "$ELAAN_TYPE" ] || ELAAN_TYPE="improvement"

# Validate command-line scope too, before dry-run/transport. No application or DB boot.
python3 - "$AUDIENCE" "${CATEGORIES[@]}" <<'PY_SCOPE' || fail "invalid announcement scope"
import sys
sys.path.insert(0, 'scripts/lib')
from importlib import import_module
import_module('elaan-spec-parse').validate_scope(sys.argv[1], sys.argv[2:])
PY_SCOPE

if [ "$DRY_RUN" = "1" ]; then
  echo "ELAAN_DRY_RUN title=$TITLE"
  echo "ELAAN_DRY_RUN audience=$AUDIENCE type=$ELAAN_TYPE points=${#POINTS[@]} categories=${#CATEGORIES[@]}"
  exit 0
fi

if [ "$DEV" != 1 ]; then
  [ ! -e deploy/elaan-policy.json ] || fail "recorded release decisions do not publish through the insert helper"
  if [ -n "$FROM_FILE" ] && grep -Fq '# ADMIN DRAFT ONLY' "$FROM_FILE"; then
    fail "Admin draft cannot be published by this helper"
  fi
fi

echo ""
echo "==> Elaan insert: \"$TITLE\" (audience=$AUDIENCE, ${#POINTS[@]} point(s))"
if [ ${#CATEGORIES[@]} -gt 0 ]; then echo "    categories: ${CATEGORIES[*]}"; else echo "    categories: (all shops)"; fi
for P in "${POINTS[@]}"; do echo "    • $P"; done
echo ""

# ---------------------------------------------------------- Build PHP points array literal
# Each point is single-quoted for PHP. Single quotes inside the text are escaped.
PHP_POINTS_ARRAY="array("
FIRST=1
for P in "${POINTS[@]}"; do
  ESCAPED=$(printf '%s' "$P" | sed "s/'/\\\\'/g")
  if [ $FIRST -eq 1 ]; then
    PHP_POINTS_ARRAY="${PHP_POINTS_ARRAY}'${ESCAPED}'"
    FIRST=0
  else
    PHP_POINTS_ARRAY="${PHP_POINTS_ARRAY},'${ESCAPED}'"
  fi
done
PHP_POINTS_ARRAY="${PHP_POINTS_ARRAY})"

PHP_CATS_ARRAY="array("
FIRST=1
for C in ${CATEGORIES[@]+"${CATEGORIES[@]}"}; do
  ESCAPED=$(printf '%s' "$C" | sed "s/'/\\\\'/g")
  if [ $FIRST -eq 1 ]; then PHP_CATS_ARRAY="${PHP_CATS_ARRAY}'${ESCAPED}'"; FIRST=0
  else PHP_CATS_ARRAY="${PHP_CATS_ARRAY},'${ESCAPED}'"; fi
done
PHP_CATS_ARRAY="${PHP_CATS_ARRAY})"

TITLE_ESCAPED=$(printf '%s' "$TITLE" | sed "s/'/\\\\'/g")
AUDIENCE_ESCAPED=$(printf '%s' "$AUDIENCE" | sed "s/'/\\\\'/g")
TYPE_ESCAPED=$(printf '%s' "$ELAAN_TYPE" | sed "s/'/\\\\'/g")
DEPLOY_SHA_ESCAPED=$(printf '%s' "$DEPLOY_SHA" | tr 'A-F' 'a-f')

# ---------------------------------------------------------- PHP bootstrap script
# Runs identically on live (hardcoded LIVE_DIR paths) or dev (relative paths from CWD).
# GOTCHA: on live the script runs from /tmp so __DIR__ is wrong — we hardcode the path.
# In dev mode the workspace root is passed as $argv[1] so the script finds vendor/.
RECEIPT_HELPER=$(python3 -c 'import pathlib; print(pathlib.Path("scripts/lib/elaan-receipt.php").read_text().split("// Include functions")[0].removeprefix("<?php\n"))')
read -r -d '' PHP_SCRIPT <<PHPEOF || true
<?php
// Elaan insert helper — Task 999
// Base path: argv[1] (dev, passed by shell) > hardcoded live path > __DIR__ fallback.
\$base = (!empty(\$argv[1]) && is_dir(\$argv[1].'/vendor'))
    ? \$argv[1]
    : (is_dir('$LIVE_DIR/vendor')
        ? '$LIVE_DIR'
        : realpath(__DIR__));

require \$base . '/vendor/autoload.php';
\$app = require \$base . '/bootstrap/app.php';
// Use the console kernel for CLI bootstrapping — the HTTP kernel calls
// URL::forceScheme() in AppServiceProvider which requires a bound HTTP
// request and throws a TypeError in CLI context.
\$kernel = \$app->make(Illuminate\Contracts\Console\Kernel::class);
\$kernel->bootstrap();

// Prepare only additive announcement receipt columns before publication. The
// normal migrations remain pending and idempotently observe these columns later.
if ('$DEPLOY_SHA_ESCAPED' !== '') {
$RECEIPT_HELPER
    try { elaanReceiptPrepare(); }
    catch (Throwable \$error) { fwrite(STDERR, "ELAAN_SCHEMA_PREPARE_ERROR\\n"); exit(1); }
}

\$points = $PHP_POINTS_ARRAY;
// Validate: must be a non-empty array of non-blank strings (model rule).
\$points = array_values(array_filter(array_map('trim', \$points), fn(\$p) => \$p !== ''));
if (empty(\$points)) {
    fwrite(STDERR, "ERROR: all points are blank after trim.\n");
    exit(1);
}

// Task 1585: category targeting. Every key must resolve to a real preset —
// a typo would otherwise be dropped and the elaan would go to EVERY shop.
\$cats = $PHP_CATS_ARRAY;
\$cats = array_values(array_filter(array_map('trim', \$cats), fn(\$c) => \$c !== ''));
foreach (\$cats as \$c) {
    if (!(('$AUDIENCE_ESCAPED' === 'di' && array_key_exists(\$c, App\Models\AppUpdate::DI_SECTORS))
        || ('$AUDIENCE_ESCAPED' !== 'di' && App\Services\PosFeatureService::isKnownCategory(\$c)))) {
        fwrite(STDERR, "ERROR: unknown business category '" . \$c . "' — elaan NOT created.\n");
        exit(1);
    }
}
// A requested category list must never degrade into a broadcast: if the
// target_categories column is not on this DB yet (deploy carrying the
// migration not run), refuse — create the elaan AFTER the deploy instead.
if (\$cats && ! Illuminate\Support\Facades\Schema::hasColumn('app_updates', 'target_categories')) {
    fwrite(STDERR, "ERROR: app_updates.target_categories column missing on this DB — a --category elaan would silently reach EVERY shop. Deploy first (migration adds the column), then create the elaan.\n");
    exit(1);
}
\$extra = \$cats ? ['target_categories' => \$cats] : [];
if (Illuminate\Support\Facades\Schema::hasColumn('app_updates', 'type')) {
    \$extra['type'] = '$TYPE_ESCAPED';
}

\$reserved = 'Daily L001 ke liye roz Reset dabana zaroori nahi';
if ('$TITLE_ESCAPED' === \$reserved) {
    fwrite(STDERR, "ERROR: reserved Daily L001 title — will not re-create or re-date that announcement.\\n");
    exit(1);
}

\$hasDeploymentKey = Illuminate\Support\Facades\Schema::hasColumn('app_updates', 'deployment_key');
\$existing = (\$hasDeploymentKey && '$DEPLOY_SHA_ESCAPED' !== '')
    ? App\Models\AppUpdate::where('deployment_key', '$DEPLOY_SHA_ESCAPED')->get()
    : App\Models\AppUpdate::where('title', '$TITLE_ESCAPED')->orderByDesc('id')->get();
if (\$existing->isNotEmpty()) {
    \$old = \$existing->first();
    echo "ELAAN_EXISTS id=" . \$old->id
        . " title=" . json_encode(\$old->title)
        . " created_at=" . (\$old->created_at ? \$old->created_at->toDateTimeString() : 'unknown')
        . "\\n";
    exit(0);
}

\$row = App\Models\AppUpdate::unguarded(fn() => App\Models\AppUpdate::create([
    'title'        => '$TITLE_ESCAPED',
    'points'       => \$points,   // PHP array — model setter handles JSON encode
    'audience'     => '$AUDIENCE_ESCAPED',
    'is_published' => true,
    'created_by'   => null,
] + \$extra + ((\$hasDeploymentKey && '$DEPLOY_SHA_ESCAPED' !== '')
    ? ['deployment_key' => '$DEPLOY_SHA_ESCAPED'] : [])));

echo "ELAAN_INSERTED id=" . \$row->id . " title=" . json_encode(\$row->title) . "\n";
exit(0);
PHPEOF

# ---------------------------------------------------------- Run
if [ "$DEV" = "1" ]; then
  # Dev: run directly with the dev PHP (strips PG env vars to hit MySQL Staging).
  # Pass the workspace root as argv[1] so the PHP script finds vendor/autoload.php
  # even though the temp file lives in /tmp (where __DIR__ would resolve to /tmp).
  echo "Running on dev DB (local artisan bootstrap)..."
  TMP_SCRIPT=$(mktemp /tmp/elaan_insert_XXXXXX.php)
  printf '%s' "$PHP_SCRIPT" > "$TMP_SCRIPT"
  WORKSPACE_ROOT=$(pwd)
  DEV_RC=0
  DEV_OUT=$(env -u DATABASE_URL -u DB_CONNECTION -u PGHOST -u PGPORT -u PGUSER -u PGPASSWORD -u PGDATABASE \
    php "$TMP_SCRIPT" "$WORKSPACE_ROOT" 2>&1) || DEV_RC=$?
  rm -f "$TMP_SCRIPT"
  echo "$DEV_OUT"
  DEV_OUTCOME=$(classify_elaan_outcome "$DEV_RC" "$DEV_OUT") \
    || fail "could not classify Elaan insert outcome"
  case "$DEV_OUTCOME" in
    exists)
      CREATED_ID=$(echo "$DEV_OUT" | grep -oE 'id=[0-9]+' | head -1 | cut -d= -f2)
      echo ""
      echo "---------------------------------------------------------------"
      echo "ELAAN OK (dev, idempotent): AppUpdate row #${CREATED_ID:-?} already present."
      echo "                Audience: $AUDIENCE  |  Points: ${#POINTS[@]}"
      echo "                Verify: /admin/app-updates on the dev server."
      echo "---------------------------------------------------------------"
      ;;
    inserted)
      CREATED_ID=$(echo "$DEV_OUT" | grep -oE 'id=[0-9]+' | head -1 | cut -d= -f2)
      echo ""
      echo "---------------------------------------------------------------"
      echo "ELAAN OK (dev): AppUpdate row #${CREATED_ID} created in dev DB."
      echo "                Audience: $AUDIENCE  |  Points: ${#POINTS[@]}"
      echo "                Verify: /admin/app-updates on the dev server."
      echo "---------------------------------------------------------------"
      ;;
    *)
      fail "PHP bootstrap failed on dev (exit $DEV_RC)"
      ;;
  esac
else
  # Live: stream the PHP script to live via SSH and run it there.
  [ -f "$KEY" ] || fail "SSH key not found at $KEY — can only run on live from the workspace"
  echo "Streaming bootstrap script to live server..."
  LIVE_RC=0
  LIVE_OUT=$(printf '%s' "$PHP_SCRIPT" \
    | timeout 60 ssh "${SSH_OPTS[@]}" "$HOST" \
        "cat > /tmp/elaan_insert_$$.php && $LIVE_PHP /tmp/elaan_insert_$$.php; RC=\$?; rm -f /tmp/elaan_insert_$$.php; exit \$RC" \
    2>&1) || LIVE_RC=$?
  echo "$LIVE_OUT"
  LIVE_OUTCOME=$(classify_elaan_outcome "$LIVE_RC" "$LIVE_OUT") \
    || fail "could not classify Elaan insert outcome"
  case "$LIVE_OUTCOME" in
    exists)
      CREATED_ID=$(echo "$LIVE_OUT" | grep -oE 'id=[0-9]+' | head -1 | cut -d= -f2)
      echo ""
      echo "---------------------------------------------------------------"
      echo "ELAAN OK (idempotent): AppUpdate row #${CREATED_ID:-?} already present (no duplicate, not re-dated)."
      echo "          Audience: $AUDIENCE  |  Points: ${#POINTS[@]}"
      echo "          POS bell badge + popup will appear on next page load."
      echo "          Verify: https://taxnest.pk/admin/app-updates"
      echo "---------------------------------------------------------------"
      ;;
    inserted)
      CREATED_ID=$(echo "$LIVE_OUT" | grep -oE 'id=[0-9]+' | head -1 | cut -d= -f2)
      echo ""
      echo "---------------------------------------------------------------"
      echo "ELAAN OK: AppUpdate row #${CREATED_ID} created on live."
      echo "          Audience: $AUDIENCE  |  Points: ${#POINTS[@]}"
      echo "          POS bell badge + popup will appear on next page load."
      echo "          Verify: https://taxnest.pk/admin/app-updates"
      echo "---------------------------------------------------------------"
      ;;
    *)
      echo "$LIVE_OUT" >&2
      fail "PHP bootstrap failed on live"
      ;;
  esac
fi
