# Phase 1 — Monitor public access and recover individual terminals

Start with #551 and #552. Keep each independently releasable through owner approval.

- [x] Add a read-only HTTPS probe with separate TLS, first-byte and total timings. Run python3 scripts/ops/check-public-access.py. Exit zero means the expected HTTP status and redirect were observed. It does not confirm billing. Test with python3 scripts/ops/test-public-access.py.
- [ ] Run probes from Pakistan and an independent network. Record timeouts, certificate expiry and latency percentiles. Compare with origin logs before attributing delays. Add deduplicated outage and recovery alerts with an owner-configured destination.
- [ ] Track heartbeat, installed version, update attempt and last successful sync per terminal. Show duplicate and retired devices separately. Never let the last heartbeat overwrite another terminal’s diagnosis.
- [ ] For stuck installs, preserve pairing and pending work. Drain printing, close one idle Agent, verify the signed installer, update in place, then verify version, test print and callback. Retain the last working installer for rollback.
- [ ] Match 409 counts to eligible device profiles without exposing credentials. Review historical ZIP failures separately. Never replay fiscal jobs or uncertain prints automatically.
- [ ] Pilot on one counter, verify the next genuine sale and reconcile receipts before expanding. Record the deployed SHA, checks and any rollback per release.

## Compare observations without contacting the site

Keep one private JSON-lines file per network and observation period. Append one
complete probe output per line, including failures. From the repository root run
`python3 scripts/ops/summarize-public-access.py < observations.jsonl`.
Test offline with `python3 scripts/ops/test-public-summary.py`.

For each target compare sample counts, failures, curl timeouts and nearest-rank
p50/p95 seconds for successful requests. TLS and first-byte times are elapsed
from request start. Null means no successful sample. Exit 0 means all recorded
checks passed, 1 indicates observed failures and 2 indicates invalid input.
Check the collection schedule for missing runs separately. These results cannot
establish certificate expiry, billing health or the cause of a slowdown.

## Separate ongoing failures from past incidents

Each target has a `latest_ok` flag and an ordered `incidents` list. Consecutive
failed observations share one entry. The first subsequent success sets
`first_recovered`. A null recovery means no later success was observed.
Times are UTC observations. Missing samples cannot establish continuous downtime.
A recovered target can still produce exit 1 because that covers the entire input.

For offline review, keep an append-only history per network. Identify an incident
by network, URL and first failed timestamp. Replaying the same samples in any
order produces the same intervals. Late historical samples or a truncated
history can change boundaries. Reconcile those before sending alerts.
This report sends nothing. Persistent delivery deduplication, destination setup
and independent network observations remain outstanding.
