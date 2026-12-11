#!/usr/bin/env bash
# Install Chromium into the explicit disposable cache used by the isolated
# browser fixture. This must not depend on the install process's HOME.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE_INPUT="${RC_BROWSER_STATE_ROOT:-}"
STATE_BASE="$(realpath -m -- "$STATE_INPUT")"
STATE_BASE_RE='^/tmp/taxnest-rc-browser-[0-9]+(-[A-Za-z0-9_.-]+)?$'
CACHE_ROOT="$STATE_BASE/playwright-cache"

[[ -n "$STATE_INPUT" && "$STATE_INPUT" == /* && "$STATE_BASE" =~ $STATE_BASE_RE ]] ||
    { echo 'rc-playwright-install: RC_BROWSER_STATE_ROOT must be the exact disposable /tmp browser state root' >&2; exit 2; }
[[ ! -L "$STATE_INPUT" && ! -L "$CACHE_ROOT" ]] ||
    { echo 'rc-playwright-install: browser state/cache symlinks are not allowed' >&2; exit 2; }

mkdir -p "$CACHE_ROOT"
chmod 700 "$STATE_BASE" "$CACHE_ROOT"
cd "$ROOT"
install_browser() {
    PLAYWRIGHT_BROWSERS_PATH="$CACHE_ROOT" \
        bash scripts/npm-bootstrap-pinned.sh exec -- playwright install --with-deps chromium
}

# A mirror can retire a signed package after the runner fetched its index.
# Retry only this apt failure, once, without changing the pinned installer.
if [[ "${GITHUB_ACTIONS:-}" == true ]]; then
    log=$(mktemp "$STATE_BASE/browser-install.XXXXXXXX")
    trap 'unlink "$log"' EXIT
    if ! install_browser 2>&1 | tee "$log"; then
        status=("${PIPESTATUS[@]}")
        (( status[1] == 0 )) || exit "${status[1]}"
        rc=${status[0]}
        grep -Eq '^E: Failed to fetch .* 404[[:space:]]+Not Found' "$log" || exit "$rc"
        echo 'Ubuntu package URL expired. Refreshing signed indexes before one browser retry.' >&2
        sudo apt-get -o Acquire::Retries=2 -o APT::Update::Error-Mode=any \
            -o Acquire::http::No-Cache=true -o Acquire::https::No-Cache=true update
        install_browser
    fi
else
    install_browser
fi
PLAYWRIGHT_BROWSERS_PATH="$CACHE_ROOT" node scripts/lib/playwright-cache.mjs "$CACHE_ROOT"
printf 'PLAYWRIGHT_BROWSERS_PATH=%s\n' "$CACHE_ROOT"
