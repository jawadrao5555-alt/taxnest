#!/usr/bin/env bash
# Isolated synthetic browser fixture. State is always beneath /tmp.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LAB_CTL="$ROOT/scripts/rc-mariadb-lab.sh"
STATE_INPUT="${RC_BROWSER_STATE_ROOT:-/tmp/taxnest-rc-browser-${UID}}"
LAB_INPUT="${RC_MARIADB_ROOT:-/tmp/taxnest-rc-mariadb-browser-${UID}}"
STATE_BASE="$(realpath -m -- "$STATE_INPUT")"
SAFE_RUNTIME="$STATE_BASE/safe-runtime"
LAB_ROOT="$(realpath -m -- "$LAB_INPUT")"
DB_PORT="${RC_MARIADB_PORT:-33117}"
DATABASE="${RC_BROWSER_DB:-taxnest_rc_browser}"
STATE_ROOT="$SAFE_RUNTIME/browser-state"
PLAYWRIGHT_BROWSERS_PATH="$STATE_BASE/playwright-cache"
FIXTURE="$STATE_ROOT/fixture.json"; SERVER_PID="$STATE_ROOT/php-server.pid"; SERVER_LOG="$STATE_ROOT/php-server.log"
BROWSER_PORT="${RC_BROWSER_PORT:-5911}"
STATE_RECORD="$STATE_BASE/browser-fixture.state"
BROWSER_TMPDIR=""
BROWSER_TMPDIR_INODE=""
BROWSER_TMPDIR_MARKER_INODE=""
BROWSER_TMPDIR_MARKER_NAME=".taxnest-rc-browser-tmpdir"
BROWSER_TMPDIR_PERSIST=0
BROWSER_TMPDIR_CREATED=0
STATE_BASE_RE='^/tmp/taxnest-rc-browser-[0-9]+(-[A-Za-z0-9_.-]+)?$'
LAB_ROOT_RE='^/tmp/taxnest-rc-mariadb-browser-[0-9]+$'
ACTION="${1:-}"
fail(){ printf 'rc-browser-fixture: %s\n' "$*" >&2; exit 2; }
if [[ "$ACTION" == run || "$ACTION" == resume || "$ACTION" == serve || "$ACTION" == stop ]]; then
  if [[ -e "$STATE_RECORD" || -L "$STATE_RECORD" ]]; then
    [[ -f "$STATE_RECORD" && ! -L "$STATE_RECORD" ]] || fail 'browser fixture state record is unsafe'
    persisted_lab_root="$(awk -F= '
      $1 == "mariadb_root" { count++; value=substr($0, index($0, "=") + 1) }
      END { if (count != 1) exit 1; print value }
    ' "$STATE_RECORD")" || fail 'browser fixture state record has no unique MariaDB root'
    [[ "$persisted_lab_root" == /* && "$persisted_lab_root" =~ $LAB_ROOT_RE && ! -L "$persisted_lab_root" ]] ||
      fail 'persisted MariaDB root is outside the exact isolated allowlist'
    LAB_ROOT="$(realpath -m -- "$persisted_lab_root")"
  fi
fi
[[ "$STATE_INPUT" == /* && "$LAB_INPUT" == /* && ! -L "$STATE_INPUT" && ! -L "$LAB_INPUT" ]] || fail 'isolated paths required'
[[ "$STATE_BASE" =~ $STATE_BASE_RE && "$LAB_ROOT" =~ $LAB_ROOT_RE && "$STATE_ROOT" == "$STATE_BASE/safe-runtime/browser-state" ]] || fail 'isolated paths required'
[[ "$DATABASE" == taxnest_rc_browser && "$BROWSER_PORT" == 5911 ]] || fail 'exact browser database and port required'
assert_no_symlink() {
  local path="$1" label="$2"
  [[ ! -L "$path" ]] || fail "$label must not be a symlink"
}
assert_state_tree() {
  assert_no_symlink "$STATE_BASE" 'browser state root'
  assert_no_symlink "$SAFE_RUNTIME" 'browser safe runtime'
  assert_no_symlink "$STATE_ROOT" 'browser fixture state'
  if [[ -d "$STATE_BASE" ]]; then
    local link
    # The dedicated Playwright cache is the sole permitted symlink-bearing
    # subtree; validate its exact revision/targets separately below.
    link="$(find -P "$STATE_BASE" -path "$PLAYWRIGHT_BROWSERS_PATH" -prune -o -type l -print -quit)" ||
      fail 'cannot inspect browser state symlinks'
    [[ -z "$link" ]] || fail "browser state contains symlink: $link"
  fi
}
assert_playwright_cache() {
  [[ "$PLAYWRIGHT_BROWSERS_PATH" == "$STATE_BASE/playwright-cache" && ! -L "$PLAYWRIGHT_BROWSERS_PATH" ]] ||
    fail 'Playwright cache is outside the exact disposable state root'
  [[ -d "$PLAYWRIGHT_BROWSERS_PATH" ]] || fail 'dedicated Playwright cache is absent'
  node "$ROOT/scripts/lib/playwright-cache.mjs" "$PLAYWRIGHT_BROWSERS_PATH" >/dev/null ||
    fail 'dedicated Playwright cache failed exact revision/executable validation'
}
assert_lab_tree() {
  assert_no_symlink "$LAB_ROOT" 'MariaDB root'
  if [[ -d "$LAB_ROOT" ]]; then
    local link
    link="$(find -P "$LAB_ROOT" -type l -print -quit)" || fail 'cannot inspect MariaDB root symlinks'
    [[ -z "$link" ]] || fail "MariaDB root contains symlink: $link"
  fi
}
assert_socket() {
  assert_lab_tree
  [[ "$SOCKET" == "$LAB_ROOT/run/mariadb.sock" && -S "$SOCKET" && ! -L "$SOCKET" ]] ||
    fail 'exact isolated MariaDB socket is required'
}
assert_fixture() {
  [[ "$FIXTURE" == "$STATE_ROOT/fixture.json" && -f "$FIXTURE" && ! -L "$FIXTURE" ]] ||
    fail 'exact isolated fixture target is required'
}
browser_tmpdir_is_valid() {
  local marker="$1" expected actual dir_stat marker_stat
  [[ "$BROWSER_TMPDIR" =~ ^/tmp/rcpw\.[A-Za-z0-9]+$ && -d "$BROWSER_TMPDIR" && ! -L "$BROWSER_TMPDIR" ]] || return 1
  [[ "$(realpath -- "$BROWSER_TMPDIR")" == "$BROWSER_TMPDIR" ]] || return 1
  dir_stat="$(stat -c '%u %a %F' -- "$BROWSER_TMPDIR" 2>/dev/null || true)"
  [[ "$dir_stat" == "$(id -u) 700 directory" ]] || return 1
  [[ -f "$marker" && ! -L "$marker" ]] || return 1
  [[ "$(realpath -- "$marker")" == "$marker" ]] || return 1
  marker_stat="$(stat -c '%u %a %F' -- "$marker" 2>/dev/null || true)"
  [[ "$marker_stat" == "$(id -u) 600 regular file" ]] || return 1
  expected=$'version=1\nstate_base='"$STATE_BASE"$'\nbrowser_tmpdir='"$BROWSER_TMPDIR"
  actual="$(cat -- "$marker")"
  [[ "$actual" == "$expected" ]] || return 1
  [[ -n "$BROWSER_TMPDIR_INODE" && "$(stat -c '%i' -- "$BROWSER_TMPDIR")" == "$BROWSER_TMPDIR_INODE" ]] || return 1
  [[ -n "$BROWSER_TMPDIR_MARKER_INODE" && "$(stat -c '%i' -- "$marker")" == "$BROWSER_TMPDIR_MARKER_INODE" ]] || return 1
}
assert_browser_tmpdir() {
  browser_tmpdir_is_valid "$BROWSER_TMPDIR/$BROWSER_TMPDIR_MARKER_NAME" ||
    fail 'exact current-owner Chromium TMPDIR marker/inode contract is required'
}
create_browser_tmpdir() {
  [[ -z "$BROWSER_TMPDIR" ]] || fail 'Chromium TMPDIR was already assigned'
  BROWSER_TMPDIR="$(mktemp -d /tmp/rcpw.XXXXXX)"
  BROWSER_TMPDIR_CREATED=1
  chmod 700 "$BROWSER_TMPDIR"
  local marker="$BROWSER_TMPDIR/$BROWSER_TMPDIR_MARKER_NAME"
  umask 077
  printf 'version=1\nstate_base=%s\nbrowser_tmpdir=%s' "$STATE_BASE" "$BROWSER_TMPDIR" >"$marker"
  chmod 600 "$marker"
  BROWSER_TMPDIR_INODE="$(stat -c '%i' -- "$BROWSER_TMPDIR")"
  BROWSER_TMPDIR_MARKER_INODE="$(stat -c '%i' -- "$marker")"
  assert_browser_tmpdir
}
cleanup_browser_tmpdir() {
  [[ -n "$BROWSER_TMPDIR" ]] || return 0
  browser_tmpdir_is_valid "$BROWSER_TMPDIR/$BROWSER_TMPDIR_MARKER_NAME" || return 0
  rm -rf -- "$BROWSER_TMPDIR"
}
trap 'if ((BROWSER_TMPDIR_CREATED == 1 && BROWSER_TMPDIR_PERSIST == 0)); then cleanup_browser_tmpdir; fi' EXIT
write_state() {
  local temporary="$STATE_RECORD.tmp.$$"
  assert_state_tree
  assert_no_symlink "$STATE_RECORD" 'browser fixture state record'
  assert_no_symlink "$temporary" 'temporary browser fixture state record'
  [[ ! -e "$temporary" ]] || fail 'temporary browser fixture state record already exists'
  umask 077
  {
    printf 'version=1\n'
    printf 'state_base=%s\n' "$STATE_BASE"
    printf 'safe_runtime=%s\n' "$SAFE_RUNTIME"
    printf 'state_root=%s\n' "$STATE_ROOT"
    printf 'mariadb_root=%s\n' "$LAB_ROOT"
    printf 'mariadb_port=%s\n' "$DB_PORT"
    printf 'socket=%s\n' "$SOCKET"
    printf 'fixture=%s\n' "$FIXTURE"
    printf 'server_pid=%s\n' "$SERVER_PID"
    printf 'database=%s\n' "$DATABASE"
    printf 'browser_port=%s\n' "$BROWSER_PORT"
    printf 'playwright_browsers_path=%s\n' "$PLAYWRIGHT_BROWSERS_PATH"
    printf 'browser_tmpdir=%s\n' "$BROWSER_TMPDIR"
    printf 'browser_tmpdir_inode=%s\n' "$BROWSER_TMPDIR_INODE"
    printf 'browser_tmpdir_marker_inode=%s\n' "$BROWSER_TMPDIR_MARKER_INODE"
  } >"$temporary"
  chmod 600 "$temporary"
  mv -f -- "$temporary" "$STATE_RECORD"
}
load_state() {
  local key value
  local state_version='' state_base='' safe_runtime='' state_root='' mariadb_root=''
  local mariadb_port='' socket='' fixture='' server_pid='' database='' browser_port='' playwright_browsers_path=''
  local browser_tmpdir='' browser_tmpdir_inode='' browser_tmpdir_marker_inode=''
  declare -A seen=()
  assert_state_tree
  [[ -f "$STATE_RECORD" && ! -L "$STATE_RECORD" ]] || fail 'setup state record is absent or unsafe'
  while IFS='=' read -r key value || [[ -n "$key$value" ]]; do
    [[ -n "$key" && -n "$value" && "$key" =~ ^[a-z_]+$ ]] || fail 'malformed browser fixture state record'
    [[ -z "${seen[$key]+present}" ]] || fail 'duplicate browser fixture state record key'
    seen["$key"]=1
    case "$key" in
      version) state_version="$value" ;;
      state_base) state_base="$value" ;;
      safe_runtime) safe_runtime="$value" ;;
      state_root) state_root="$value" ;;
      mariadb_root) mariadb_root="$value" ;;
      mariadb_port) mariadb_port="$value" ;;
      socket) socket="$value" ;;
      fixture) fixture="$value" ;;
      server_pid) server_pid="$value" ;;
      database) database="$value" ;;
      browser_port) browser_port="$value" ;;
      playwright_browsers_path) playwright_browsers_path="$value" ;;
      browser_tmpdir) browser_tmpdir="$value" ;;
      browser_tmpdir_inode) browser_tmpdir_inode="$value" ;;
      browser_tmpdir_marker_inode) browser_tmpdir_marker_inode="$value" ;;
      *) fail "unknown browser fixture state record key: $key" ;;
    esac
  done <"$STATE_RECORD"
  [[ "$state_version" == 1 && "$state_base" == "$STATE_BASE" && "$safe_runtime" == "$SAFE_RUNTIME" &&
    "$state_root" == "$STATE_ROOT" && "$mariadb_root" == "$LAB_ROOT" &&
    "$mariadb_port" =~ ^[0-9]+$ && "$mariadb_port" == "$DB_PORT" &&
    "$socket" == "$LAB_ROOT/run/mariadb.sock" && "$fixture" == "$STATE_ROOT/fixture.json" &&
    "$server_pid" == "$STATE_ROOT/php-server.pid" && "$database" == "$DATABASE" &&
    "$browser_port" == "$BROWSER_PORT" && "$playwright_browsers_path" == "$PLAYWRIGHT_BROWSERS_PATH" &&
    "$browser_tmpdir" =~ ^/tmp/rcpw\.[A-Za-z0-9]+$ && "$browser_tmpdir_inode" =~ ^[0-9]+$ &&
    "$browser_tmpdir_marker_inode" =~ ^[0-9]+$ ]] ||
    fail 'browser fixture state does not match this isolated contract'
  BROWSER_TMPDIR="$browser_tmpdir"; BROWSER_TMPDIR_INODE="$browser_tmpdir_inode"
  BROWSER_TMPDIR_MARKER_INODE="$browser_tmpdir_marker_inode"
  SOCKET="$socket"; FIXTURE="$fixture"; SERVER_PID="$server_pid"
  assert_browser_tmpdir
  assert_socket
  assert_fixture
}
resolve_mariadbd() {
  [[ -n "${RC_MARIADBD:-}" && -x "$RC_MARIADBD" ]] && return
  local p
  for p in "$(command -v mariadbd 2>/dev/null || true)" "$(command -v mysqld 2>/dev/null || true)" /nix/store/*mariadb-server-*/bin/mariadbd; do
    [[ -x "$p" ]] && "$p" --version 2>&1 | grep -q MariaDB && { export RC_MARIADBD="$p"; return; }
  done
  fail 'no local MariaDB server found'
}
safe_browser() { "$ROOT/scripts/rc-safe-run" --browser --runtime "$SAFE_RUNTIME" --mariadb-root "$LAB_ROOT" --playwright-browsers-path "$PLAYWRIGHT_BROWSERS_PATH" --browser-tmpdir "$BROWSER_TMPDIR" -- "$@"; }
lab() { RC_MARIADB_ROOT="$LAB_ROOT" RC_MARIADB_PORT="$DB_PORT" bash "$LAB_CTL" "$@"; }
ensure_fixture_storage_link() {
  local public_storage="$ROOT/public/storage" fixture_storage="$ROOT/storage/app/public"
  [[ -r "$fixture_storage/app-updates/return-elaan-fbr.png" ]] || fail 'fresh fixture announcement image is absent'
  if [[ -e "$public_storage" || -L "$public_storage" ]]; then
    [[ -L "$public_storage" && "$(realpath -m "$public_storage")" == "$fixture_storage" ]] || fail 'public storage target is not this isolated worktree'
  else
    ln -s ../storage/app/public "$public_storage"
  fi
  [[ -r "$public_storage/app-updates/return-elaan-fbr.png" ]] || fail 'fixture announcement image is not browser-readable'
}
browser_port_is_free() {
  python3 - "$BROWSER_PORT" <<'PYPORT'
import socket, sys
with socket.socket() as probe:
    probe.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    try:
        probe.bind(('127.0.0.1', int(sys.argv[1])))
    except OSError:
        sys.exit(1)
PYPORT
}
start_server() {
  assert_state_tree
  assert_no_symlink "$SERVER_PID" 'PHP server PID target'
  rm -f "$SERVER_PID"
  browser_port_is_free || fail 'exact loopback browser port is already occupied'
  # Healthcare registration is enabled only in this guarded disposable loopback server.
  # Production remains closed by default; public signup tests must exercise its open pilot configuration.
  # Explicit exec makes the recorded PID the guarded Artisan process, not a
  # background shell-function wrapper. Its TERM handler stops the PHP child.
  (
    exec "$ROOT/scripts/rc-safe-run" --browser --runtime "$SAFE_RUNTIME" --mariadb-root "$LAB_ROOT" \
      --playwright-browsers-path "$PLAYWRIGHT_BROWSERS_PATH" --browser-tmpdir "$BROWSER_TMPDIR" -- \
      env HEALTH_REGISTRATION_OPEN=1 FEATURE_SMART_DI_IMPORT_SAFEGUARDS=1 FEATURE_SMART_DI_IMPORT_MAPPING=1 APP_URL="http://127.0.0.1:$BROWSER_PORT" \
      REPORTING_OAUTH_REDIRECT_URIS="http://127.0.0.1:$BROWSER_PORT/admin/reporting/connections" \
      php artisan serve --host=127.0.0.1 --port="$BROWSER_PORT" --tries=1 --no-reload
  ) </dev/null >"$SERVER_LOG" 2>&1 & echo "$!" >"$SERVER_PID"
  for _ in $(seq 1 30); do
    kill -0 "$(cat "$SERVER_PID")" 2>/dev/null || fail 'guarded PHP server exited before readiness'
    curl --fail --silent --max-time 1 "http://127.0.0.1:$BROWSER_PORT/" >/dev/null && return
    sleep 1
  done
  fail 'loopback PHP server did not become ready'
}
setup() {
  mkdir -p "$STATE_ROOT"; chmod 700 "$STATE_BASE" "$SAFE_RUNTIME" "$STATE_ROOT"; assert_state_tree
  assert_no_symlink "$STATE_RECORD" 'browser fixture state record'
  create_browser_tmpdir
  resolve_mariadbd; lab start
  assert_playwright_cache
  SOCKET="$LAB_ROOT/run/mariadb.sock"; assert_socket; cd "$ROOT"
  CLIENT="$(lab env | awk -F= '$1=="RC_MARIADB_CLIENT"{print substr($0,index($0,"=")+1)}')"
  "$CLIENT" --protocol=socket --socket="$SOCKET" -uroot -e "DROP DATABASE IF EXISTS \`$DATABASE\`; CREATE DATABASE \`$DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  safe_browser env RC_BROWSER_FIXTURE_FRESH=1 php artisan migrate --force --no-interaction
  source "$ROOT/scripts/lib/browser-seed-window.sh"
  wait_for_browser_seed_window || fail "could not establish a fresh browser fixture date window"
  safe_browser env RC_BROWSER_FIXTURE_FRESH=1 php scripts/rc-browser-fixture-seed.php
  safe_browser php tests/native/rc_reporting_read_probe.php
  safe_browser php scripts/rc-di-browser-fixture.php
  ensure_fixture_storage_link
  safe_browser php tests/native/rc_admin_invoice_render.php
  safe_browser php scripts/rc-synthetic-pixel-marker.php
  start_server
  assert_fixture
  write_state
  BROWSER_TMPDIR_PERSIST=1
  printf 'RC_BROWSER_FIXTURE=%s\n' "$FIXTURE"
}
resume() {
  mkdir -p "$STATE_ROOT"; chmod 700 "$STATE_BASE" "$SAFE_RUNTIME" "$STATE_ROOT"; assert_state_tree
  if [[ -e "$STATE_RECORD" || -L "$STATE_RECORD" ]]; then load_state; else create_browser_tmpdir; fi
  resolve_mariadbd; lab start
  assert_playwright_cache
  SOCKET="$LAB_ROOT/run/mariadb.sock"; assert_socket
  [[ -d "$LAB_ROOT/data/$DATABASE" ]] || fail 'resume requires existing isolated database data'
  cd "$ROOT"; safe_browser php scripts/rc-browser-fixture-resume.php; safe_browser php scripts/rc-di-browser-fixture.php; ensure_fixture_storage_link; safe_browser php scripts/rc-synthetic-pixel-marker.php; start_server
  assert_fixture
  write_state
  BROWSER_TMPDIR_PERSIST=1
  printf 'RC_BROWSER_FIXTURE=%s\n' "$FIXTURE"
}
run() {
  load_state
  BROWSER_TMPDIR_PERSIST=1
  assert_playwright_cache
  [[ -s "$SERVER_PID" && ! -L "$SERVER_PID" ]] || fail 'run requires setup or resume'
  local server_pid
  server_pid="$(cat "$SERVER_PID")"
  [[ "$server_pid" =~ ^[0-9]+$ ]] || fail 'browser PHP server PID record is malformed'
  resolve_mariadbd; lab start; assert_socket
  kill -0 "$server_pid" 2>/dev/null || fail 'loopback PHP server is not running'
  cd "$ROOT"
  safe_browser node scripts/tests/rc-browser-chromium-socket-check.mjs
  safe_browser node --test scripts/tests/capture-post.test.mjs
  if [[ "${RC_BROWSER_ONLY:-}" == fbr-di-bulk ]]; then
    safe_browser node scripts/tests/di-bulk-start-response.cjs
    safe_browser node scripts/tests/di-summary-dismiss.cjs
    safe_browser node tests/js/di-source-resume.cjs
  fi
  if [[ "${RC_BROWSER_ONLY:-}" == agent-build-identity ]]; then
    safe_browser node scripts/agent-build-display-smoke.mjs
  else
  safe_browser node --test scripts/tests/live-ops-history-browser.test.mjs scripts/tests/live-ops-summary-browser.test.mjs scripts/tests/live-ops-index-coverage.test.mjs scripts/tests/live-ops-status-board-browser.test.mjs
  if [[ -f "$ROOT/scripts/public-website-checks.mjs" ]]; then
    safe_browser env BASE_URL="http://127.0.0.1:$BROWSER_PORT" node scripts/public-website-checks.mjs
  fi
  safe_browser env BASE_URL="http://127.0.0.1:$BROWSER_PORT" RC_BROWSER_FIXTURE="$FIXTURE" RC_TUTORIAL_RECORDING="${RC_TUTORIAL_RECORDING:-0}" RC_SYNTHETIC_PIXEL_EVIDENCE="${RC_SYNTHETIC_PIXEL_EVIDENCE:-0}" node scripts/rc-browser-acceptance.mjs
  fi
}
serve() { resume; wait "$(cat "$SERVER_PID")"; }
stop() {
  if [[ -f "$STATE_RECORD" && ! -L "$STATE_RECORD" ]]; then load_state; fi
  if [[ -s "$SERVER_PID" && ! -L "$SERVER_PID" ]]; then
    local server_pid
    server_pid="$(cat "$SERVER_PID")"
    [[ "$server_pid" =~ ^[0-9]+$ ]] && kill "$server_pid" 2>/dev/null || true
  fi
  # Never remove the runtime/TMPDIR while its PHP listener can still use it.
  for _ in $(seq 1 100); do browser_port_is_free && break; sleep 0.1; done
  browser_port_is_free || fail 'PHP listener did not stop; disposable state preserved'
  assert_no_symlink "$ROOT/public/.rc-synthetic-proof.json" 'synthetic pixel marker'
  rm -f "$ROOT/public/.rc-synthetic-proof.json"
  cleanup_browser_tmpdir
  rm -rf "$STATE_BASE"
  resolve_mariadbd
  lab stop || true
}
case "${1:-}" in setup)setup;; resume)resume;; run)run;; serve)serve;; stop)stop;; *) fail 'usage: setup|resume|serve|run|stop';; esac
