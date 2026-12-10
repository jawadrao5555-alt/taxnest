#!/usr/bin/env bash
# Exercise the real bootstrap with synthetic Ubuntu metadata and command stubs.
set -euo pipefail
script="$(dirname "$0")/../ci-php84-runtime.sh"
simulate() (
  export GITHUB_ACTIONS=true
  export installs=0 refreshed=0 mode
  sleep() { :; }
  sudo() {
    case " $* " in
      *" update "*)
        if (( installs > 0 )) && [[ "$*" == *No-Cache* && "$*" == *Error-Mode=any* ]]; then
          if [[ "$mode" == broken_index ]]; then return 100; fi
          refreshed=1
        fi ;;
      *" install "*)
        installs=$((installs+1))
        case "$mode" in
          stale) (( refreshed == 1 )) || return 100 ;;
          late) if (( installs == 2 )); then refreshed=0; return 100; fi
                (( installs == 1 || refreshed == 1 )) || return 100 ;;
          permanent|broken_index) return 100 ;;
        esac ;;
    esac
  }
  php() { echo "verified $installs"; }
  { declare -f sudo sleep php
    sed 's|^\. /etc/os-release$|ID=ubuntu VERSION_ID=22.04|' "$script"
  } | bash
)
mode=normal
[[ "$(simulate | tail -1)" == 'verified 2' ]]
mode=stale
[[ "$(simulate | tail -1)" == 'verified 3' ]]
mode=late
[[ "$(simulate | tail -1)" == 'verified 3' ]]
for mode in permanent broken_index; do
  if output=$(simulate); then exit 1; fi
  [[ "$output" != *verified* ]]
done
echo 'PASS normal, stale index recovery and persistent failure'
