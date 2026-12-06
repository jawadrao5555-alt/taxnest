#!/usr/bin/env bash
# Run the lock portability guard against an isolated copy and prove that it
# rejects a non-public resolved URL. No install, audit, registry override, or
# firewall bypass is performed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
NODE_BIN="${NODE_BIN:-node}"
GUARD="$ROOT/scripts/tests/npm-lock-portability.mjs"
tmp="$(mktemp -d "${TMPDIR:-/tmp}/taxnest-npm-lock-guard.XXXXXX")"
trap 'rm -rf "$tmp"' EXIT

locks=(
  package-lock.json
  agent-realtime-gateway/package-lock.json
  artifacts/mockup-sandbox/package-lock.json
  pra-agent/package-lock.json
  tools/video-pipeline/package-lock.json
)

for lock in "${locks[@]}"; do
  mkdir -p "$tmp/$(dirname "$lock")"
  cp "$ROOT/$lock" "$tmp/$lock"
  cp "$ROOT/${lock%package-lock.json}package.json" "$tmp/${lock%package-lock.json}package.json"
done

mkdir -p "$tmp/tools/npm-patches"
cp -R "$ROOT/tools/npm-patches/braces" "$tmp/tools/npm-patches/braces"

mkdir -p "$tmp/pra-agent/vendor"
cp -R "$ROOT/pra-agent/vendor/minimatch-compat" "$tmp/pra-agent/vendor/minimatch-compat"
cp -R "$ROOT/pra-agent/vendor/tar-compat" "$tmp/pra-agent/vendor/tar-compat"
cp -R "$ROOT/pra-agent/vendor/glob-compat" "$tmp/pra-agent/vendor/glob-compat"

"$NODE_BIN" "$GUARD" --root "$tmp"

"$NODE_BIN" - "$tmp/package-lock.json" <<'NODE'
const fs = require('node:fs');
const file = process.argv[2];
const lock = JSON.parse(fs.readFileSync(file, 'utf8'));
lock.packages['node_modules/__portability_probe__'] = {
  version: '0.0.0',
  resolved: 'https://package-firewall.replit.internal/npm/__portability_probe__/-/__portability_probe__-0.0.0.tgz',
  integrity: 'sha512-AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
};
fs.writeFileSync(file, JSON.stringify(lock));
NODE

if "$NODE_BIN" "$GUARD" --root "$tmp" >/dev/null 2>&1; then
  echo "NPM LOCK PORTABILITY GUARD FAILED to reject a private resolved URL" >&2
  exit 1
fi

echo "NPM LOCK PORTABILITY ISOLATED REGRESSION TEST PASSED"
# A reviewed local fork must fail closed when even one source byte changes.
cp "$ROOT/package-lock.json" "$tmp/package-lock.json"
printf "\\n// unauthorized change\\n" >> "$tmp/tools/npm-patches/braces/lib/parse.js"
if "$NODE_BIN" "$GUARD" --root "$tmp" >/dev/null 2>&1; then
  echo "NPM LOCK GUARD FAILED to reject modified local fork source" >&2
  exit 1
fi
echo "REVIEWED LOCAL FORK SOURCE-INTEGRITY REGRESSION PASSED"

cp "$ROOT/tools/npm-patches/braces/lib/parse.js" "$tmp/tools/npm-patches/braces/lib/parse.js"
printf '\n// unauthorized facade change\n' >> "$tmp/pra-agent/vendor/minimatch-compat/index.cjs"
if "$NODE_BIN" "$GUARD" --root "$tmp" >/dev/null 2>&1; then
  echo "NPM LOCK GUARD FAILED to reject modified minimatch facade" >&2
  exit 1
fi
echo "REVIEWED MINIMATCH FACADE SOURCE-INTEGRITY REGRESSION PASSED"

cp "$ROOT/pra-agent/vendor/minimatch-compat/index.cjs" "$tmp/pra-agent/vendor/minimatch-compat/index.cjs"
printf '\n// unauthorized facade change\n' >> "$tmp/pra-agent/vendor/tar-compat/index.cjs"
if "$NODE_BIN" "$GUARD" --root "$tmp" >/dev/null 2>&1; then
  echo "NPM LOCK GUARD FAILED to reject modified tar facade" >&2
  exit 1
fi
echo "REVIEWED TAR FACADE SOURCE-INTEGRITY REGRESSION PASSED"


cp "$ROOT/pra-agent/vendor/tar-compat/index.cjs" "$tmp/pra-agent/vendor/tar-compat/index.cjs"
printf '\n// unauthorized facade change\n' >> "$tmp/pra-agent/vendor/glob-compat/index.cjs"
if "$NODE_BIN" "$GUARD" --root "$tmp" >/dev/null 2>&1; then
  echo "NPM LOCK GUARD FAILED to reject modified glob facade" >&2
  exit 1
fi
echo "REVIEWED GLOB FACADE SOURCE-INTEGRITY REGRESSION PASSED"
