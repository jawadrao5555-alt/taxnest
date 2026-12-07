# The full CI journey reuses calendar-day reports across both viewports.
# Start fresh fixtures outside the final half hour of the Karachi day.
# This does not change application time, business cutoffs or assertions.
browser_seed_delay() {
  local stamp="$1" seconds
  [[ "$stamp" =~ ^([01][0-9]|2[0-3])[0-5][0-9][0-5][0-9]$ ]] || return 1
  seconds=$((10#${stamp:0:2} * 3600 + 10#${stamp:2:2} * 60 + 10#${stamp:4:2}))
  if ((seconds >= 84600)); then
    echo $((86400 - seconds))
  else
    echo 0
  fi
}

wait_for_browser_seed_window() {
  local stamp delay
  [[ "${GITHUB_ACTIONS:-}" == true ]] || return 0
  [[ -r /usr/share/zoneinfo/Asia/Karachi ]] || return 1
  stamp=$(TZ=Asia/Karachi date +%H%M%S) || return 1
  delay=$(browser_seed_delay "$stamp") || return 1
  if ((delay > 0)); then
    printf 'Karachi midnight is near. Waiting %s seconds before fresh fixture seeding.\n' "$delay"
    sleep "$delay" || return 1
    stamp=$(TZ=Asia/Karachi date +%H%M%S) || return 1
    delay=$(browser_seed_delay "$stamp") || return 1
    ((delay == 0)) || return 1
  fi
  return 0
}
