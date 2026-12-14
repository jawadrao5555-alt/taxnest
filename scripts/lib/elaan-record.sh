#!/bin/bash
# Streamed by protected deployment over pinned SSH. This is evidence of a
# publication decision only. The deployment marker and live checks stay separate.
set -euo pipefail
umask 077
marker=$1
live=$2
record=$3
[[ $record =~ ^(deferred|internal)\|([0-9a-f]{40})\|([0-9a-f]{40})\|[0-9a-f]{64}$ ]]
base=${BASH_REMATCH[2]}
target=${BASH_REMATCH[3]}
previous=$(cat "$marker")
[[ $previous =~ ^[0-9]+\|([0-9a-f]{40})$ ]]
last=${BASH_REMATCH[1]}
dir="${marker}.decisions"
file="$dir/$target"
[[ ! -L $dir && ! -L $file ]]
if [[ $live == "$base" && $last == "$base" ]]; then
  mkdir -p "$dir"
  tmp=$(mktemp "$dir/.pending.XXXXXXXX")
  trap 'rm -f "$tmp"' EXIT
  printf '%s\n' "$record" > "$tmp"
  # Atomic create only. A concurrent retry must prove identical bytes below.
  ln "$tmp" "$file" 2>/dev/null || [[ -f $file ]]
else
  # A partial apply can leave the old marker. Never manufacture missing
  # evidence after checkout, or accept evidence for another live release.
  [[ $live == "$target" && ( $last == "$base" || $last == "$target" ) ]]
fi
[[ -f $file && ! -L $file ]]
printf '%s\n' "$record" | cmp -s - "$file"
printf 'DECISION_VERIFIED %s\n' "$record"
