#!/bin/bash
# Prove Approval Relay Dispatch treats empty {"claims":[]} as success
# and rejects HTML. Does NOT call GitHub or production.
set -uo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
FAILS=0
ok()  { echo "PASS: $*"; }
bad() { echo "FAIL: $*" >&2; FAILS=$((FAILS+1)); }

PY="$ROOT/scripts/lib/approval_dispatch_claims.py"
WF="$ROOT/.github/workflows/approval-dispatch.yml"
[ -f "$PY" ] || bad "missing approval_dispatch_claims.py"
[ -f "$WF" ] || bad "missing approval-dispatch.yml"
python3 -m py_compile "$PY" && ok "parser compiles" || bad "parser syntax"

python3 - "$PY" <<'PY' && ok "empty body and empty claims are zero rows" || bad "empty-claims vectors"
import subprocess, sys
py = sys.argv[1]

def run(body: str):
    p = subprocess.run(["python3", py, "-"], input=body, capture_output=True, text=True)
    return p.returncode, p.stdout, p.stderr

rc, out, err = run("")
assert rc == 0 and out == "", (rc, out, err)
rc, out, err = run('{"claims":[]}')
assert rc == 0 and out == ""
rc, out, err = run('{"claims":[{"approval_request_id":"a","pull_number":1,"expected_head_sha":"' + "b"*40 + '"}]}')
assert rc != 0 and out == ""
import json
binding = dict(approval_request_id="11111111-1111-4111-a111-111111111111", pull_number=1, expected_head_sha="b"*40,
               dispatch_lease_id="22222222-2222-4222-b222-222222222222")
rc, out, err = run(json.dumps(dict(claims=[binding])))
assert rc == 0 and out == binding["approval_request_id"]+"\t1\t"+"b"*40+"\t"+binding["dispatch_lease_id"]+"\n"
old = binding.copy()
del old["dispatch_lease_id"]
rc, out, err = run(json.dumps(dict(claims=[old])))
assert rc != 0 and out == ""
for bad in (None, "", "x\ty", "x\nz"):
    rc, out, err = run(json.dumps(dict(claims=[dict(binding, dispatch_lease_id=bad)])))
    assert rc != 0 and out == ""
rc, out, err = run("<html>nope</html>")
assert rc != 0
print("vectors ok")
PY

# Replay the checked-in dispatch shell with a closed PATH and synthetic
# responses. No network clients, credentials, owner jobs or shared tmp files.
(
  set -eu
  cd "$ROOT"
  dir=$(mktemp -d)
  trap 'rm -rf "$dir"' EXIT
  for bin in python3 jq wc; do ln -s "$(command -v "$bin")" "$dir/$bin"; done
  sed -n '/^          set -euo pipefail/,$p' "$WF" | sed "s|/tmp/|$dir/|g" > "$dir/step"
  cat > "$dir/stubs" <<'STUB'
lease=22222222-2222-4222-b222-222222222222
request_id=11111111-1111-4111-a111-111111111111
sha_fixture=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
sleep() { :; }
gh() {
  echo dispatch >> "$D/events"
  [[ "$*" == *"dispatch_lease_id=$lease"* && "$*" == *"approval_request_id=$request_id"* &&
    "$*" == *"expected_head_sha=$sha_fixture"* && "$*" == *"pull_number=17"* && "$CASE" != fail ]]
}
curl() {
  case "$*" in
    *audience=owner-approval-relay*) echo '{"value":"fixture"}' ;;
    */api/deployment-approval/v2/dispatch-claims)
      jq -n --arg id "$request_id" --arg lease "$lease" --arg head "$sha_fixture" \
        '{claims:[{approval_request_id:$id,dispatch_lease_id:$lease,pull_number:17,expected_head_sha:$head}]}' > "$D/claims.json"
      echo 200 ;;
    */api/deployment-approval/v2/dispatch-queued)
      jq -e --arg id "$request_id" --arg lease "$lease" --arg head "$sha_fixture" \
        '.approval_request_id==$id and .dispatch_lease_id==$lease and .expected_head_sha==$head and .pull_number==17 and .repository=="fixture/fixture"' "$D/queued.json" >/dev/null || exit 1
      echo ack >> "$D/events"
      [[ "$CASE" != lost ]] ;;
    *) exit 2 ;;
  esac
}
source "$D/step"
STUB
  for scenario in success fail lost; do
    : > "$dir/events"
    result=0
    env -i PATH="$dir" CASE="$scenario" D="$dir" GITHUB_REPOSITORY=fixture/fixture \
      ACTIONS_ID_TOKEN_REQUEST_TOKEN=fake ACTIONS_ID_TOKEN_REQUEST_URL=https://oidc.invalid \
      OWNER_APPROVAL_RELAY_URL=https://relay.invalid /bin/bash "$dir/stubs" || result=$?
    case "$scenario" in
      fail) [[ $result != 0 && $(cat "$dir/events") == $'dispatch\ndispatch\ndispatch' ]] ;;
      success) [[ $result == 0 && $(cat "$dir/events") == $'dispatch\nack' ]] ;;
      lost) [[ $result != 0 && $(cat "$dir/events") == $'dispatch\nack' ]] ;;
    esac
  done
)
if [ "$?" = 0 ]; then ok "dispatch ACK ordering and lost reply"; else bad "dispatch ACK contract"; fi
python3 -B "$ROOT/scripts/tests/test_approval_claim_error.py" || bad "claim diagnostics"

grep -q 'approval_dispatch_claims.py' "$WF" && ok "workflow uses tested parser" || bad "workflow must call approval_dispatch_claims.py"
grep -q 'actions/checkout@v7' "$WF" && ok "workflow uses the supported checkout action" || bad "workflow must use actions/checkout@v7 before the python helper"
grep -q -- '--retry-all-errors' "$WF" && grep -q 'for attempt in 1 2 3' "$WF" \
  && ok "relay and GitHub dispatch retry transient failures" \
  || bad "single approval flow must retry relay and dispatch failures"
grep -q 'cancel-in-progress: true' "$WF" \
  && ok "stale poller cannot block a fresh automatic pickup" \
  || bad "relay concurrency must favor the newest poll"
grep -q '1-59/5 \* \* \* \*' "$WF" \
  && grep -q '2-59/5 \* \* \* \*' "$WF" \
  && grep -q '3-59/5 \* \* \* \*' "$WF" \
  && grep -q '4-59/5 \* \* \* \*' "$WF" \
  && ok "relay has staggered minute pickup schedules" \
  || bad "relay must retain all staggered pickup schedules"
if grep -q 'json.load(open(sys.argv' "$WF"; then
  bad "workflow must not inline json.load on the relay body"
else
  ok "workflow no longer inlines json.load on the relay body"
fi
if grep -q 'secrets\.' "$WF"; then
  bad "approval relay must stay PAT-free and OIDC-only"
else
  ok "approval relay remains PAT-free"
fi
grep -q 'GitHub cron is NOT a guaranteed timer' "$WF" \
  && ok "workflow documents GitHub scheduler delay" \
  || bad "workflow must document that GitHub cron is not a guaranteed timer"

echo ""
if [ "$FAILS" -eq 0 ]; then
  echo "approval-dispatch-check: ALL PASS"
  exit 0
fi
echo "approval-dispatch-check: $FAILS FAIL(S)" >&2
exit 1
