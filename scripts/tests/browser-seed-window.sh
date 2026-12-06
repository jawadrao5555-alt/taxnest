#!/usr/bin/env bash
set -euo pipefail
source "$(dirname "$0")/../lib/browser-seed-window.sh"
for ((minute=0; minute<1440; minute++)); do
  printf -v stamp '%02d%02d00' "$((minute / 60))" "$((minute % 60))"
  delay=$(browser_seed_delay "$stamp")
  expected=$((minute < 1410 ? 0 : (1440-minute)*60))
  [[ "$delay" == "$expected" ]]
done
[[ "$(browser_seed_delay 232959)" == 0 ]]
[[ "$(browser_seed_delay 235959)" == 1 ]]
if browser_seed_delay 240000; then exit 1; fi
clock=235942
slept=0
date() { [[ "$TZ" == Asia/Karachi ]] || return 1; echo "$clock"; }
sleep() { slept=$1; clock=000000; }
GITHUB_ACTIONS=false wait_for_browser_seed_window
[[ "$slept" == 0 ]]
GITHUB_ACTIONS=true wait_for_browser_seed_window
[[ "$slept" == 18 ]]
clock=235959
sleep() { return 0; }
if GITHUB_ACTIONS=true wait_for_browser_seed_window; then exit 1; fi
echo 'All seed minutes, midnight, local bypass and interrupted clock checks passed.'
