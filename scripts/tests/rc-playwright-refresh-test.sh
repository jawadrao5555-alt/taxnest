#!/usr/bin/env bash
# Run the real wrapper with synthetic installer, package manager and cache checks.
set -euo pipefail
script="$(cd "$(dirname "$0")/.." && pwd)/rc-playwright-install.sh"
exercise() (
    export GITHUB_ACTIONS="$1" mode="$2"
    export RC_BROWSER_STATE_ROOT
    RC_BROWSER_STATE_ROOT=$(mktemp -d /tmp/taxnest-rc-browser-123-test.XXXXXXXX)
    trap 'rmdir "$RC_BROWSER_STATE_ROOT/playwright-cache" "$RC_BROWSER_STATE_ROOT"' EXIT
    bash() {
        [[ "$*" == 'scripts/npm-bootstrap-pinned.sh exec -- playwright install --with-deps chromium' ]] || return 99
        [[ "$PLAYWRIGHT_BROWSERS_PATH" == "$RC_BROWSER_STATE_ROOT/playwright-cache" ]] || return 99
        echo INSTALL
        if [[ "$mode" == normal || ( "$mode" == stale && -f "$RC_BROWSER_STATE_ROOT/refreshed" ) ]]; then
            return 0
        fi
        if [[ "$mode" == other ]]; then echo 'browser archive 404 Not Found' >&2
        else echo 'E: Failed to fetch http://example.invalid/libcups2.deb  404  Not Found' >&2
        fi
        return 17
    }
    sudo() {
        [[ "$*" == apt-get* && "$*" == *No-Cache=true* && "$*" == *Error-Mode=any* && "$*" == *update ]] || return 98
        echo REFRESH
        [[ "$mode" != broken ]] || return 19
        touch "$RC_BROWSER_STATE_ROOT/refreshed"
    }
    node() { echo VERIFIED; }
    export -f bash sudo node
    rc=0
    /bin/bash "$script" || rc=$?
    if [[ -f "$RC_BROWSER_STATE_ROOT/refreshed" ]]; then unlink "$RC_BROWSER_STATE_ROOT/refreshed"; fi
    echo "RC=$rc"
)
check() {
    local output
    output=$(exercise "$1" "$2" 2>&1)
    [[ $(grep -c '^INSTALL$' <<<"$output") == "$3" &&
       $(grep -c '^REFRESH$' <<<"$output") == "$4" &&
       $(grep -c '^VERIFIED$' <<<"$output") == "$5" &&
       "$output" == *"RC=$6" ]] || { echo "FAIL $2 $output"; return 1; }
    echo "PASS $1 $2"
}
check true normal 1 0 1 0
check true stale 2 1 1 0
check true permanent 2 1 0 17
check true broken 1 1 0 19
check true other 1 0 0 17
check false local 1 0 0 17
