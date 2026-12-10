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
Both the summary and the incident journal reject repeated JSON field names,
including nested status and timing fields. Re-export ambiguous observations
from the original source before counting a success or recovery.
Use the optional coverage check below to detect long gaps. These results cannot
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

## Detect silent monitoring gaps offline

For a one-minute schedule with 30 seconds of allowed delay, run

    python3 scripts/ops/summarize-public-access.py --max-gap-seconds 90 --since 2026-12-06T00:00:00+05:00 --as-of 2026-12-06T12:00:00+05:00 < observations.jsonl

Choose the cutoff for the period under review, at or after the last sample.
Supply the gap limit and cutoff together. Without them the existing output is unchanged.
The coverage section lists intervals longer than the limit between batches.
It separately flags the last sample as stale when its age exceeds the limit.
A successful last sample can be stale. A gap means evidence is missing.
It cannot establish downtime or recovery. For a full reporting window include `--since` as shown.
Use an offset and supply only samples inside the window. Earlier samples are
rejected. A late first sample beyond the same limit counts as a coverage gap.
Without `--since`, coverage begins at the first observation.

If the entire input is empty, provide both bounds of a positive reporting
window and the gap limit. The report sets `coverage.no_samples` to true and
returns exit 3 even for short windows. Endpoint status, sample times and
freshness are unknown (null). The whole interval appears in `gaps` only if
it exceeds the limit. Check the collector and input file before drawing
conclusions. Empty input without a complete window and malformed records
still return exit 2.

Exit 3 indicates missing or stale evidence with no observed failures. Recorded
failures still return 1 even with gaps, so always inspect coverage. Invalid
input returns 2. No notification is sent and no network request is made.

## Certificate expiry

An authorized external monitor can run `python3 scripts/ops/check-public-certificates.py`
separately from the HTTP checks. Keep its JSON outside the HTTP history stream.
It checks one verified TLS connection per configured hostname with system trust
and hostname validation. It reports the leaf expiry in UTC and whole days left.
Exit 1 means at least one host needs attention, including expiry within 14 days,
verification failure or an unavailable reading. A certificate that expired anywhere
in the chain is reported as `certificate_expired` with no trusted leaf expiry
value. Never disable verification to populate that field. One network cannot establish every edge
certificate. No alerts are sent. Run `python3 scripts/ops/test-public-certificates.py`
for offline tests with simulated connections.

## Record failures and recoveries locally

Use a separate new SQLite journal in a private directory for each monitoring
location. Feed complete batches in time order. Run on an authorized monitor.

    python3 scripts/ops/record-public-incidents.py /private/location-a.sqlite < observations.jsonl

The command prints newly recorded transitions after commit. It sends nothing.
An initial failure opens an incident. Repeated failures stay silent until an
observed success. Missing samples never imply recovery. Check gaps separately
with the summary tool. Recovery time means first observed success.

The journal creates a private random location identity on first use and includes
it in every event ID. Separate monitor databases therefore cannot produce the
same deduplication ID for an otherwise identical transition. Moving or restoring
the same complete database preserves its identity. Do not copy one initialized
journal to start a second monitoring location; create a new empty file there.

Replaying the same timestamp and endpoint states is safe. Conflicting states,
late unseen batches and invalid inputs reject the transaction with exit 2.
For corrected history rebuild a separate journal and reconcile before delivery.
If stdout is lost, read the events table in stamp order. A future sender must
retain delivery receipts and use an owner-approved destination. No delivery or
off-host retention is established by this command.

## Prepare alerts without sending them

Keep a separate private delivery ledger for each approved destination. Use an
opaque sender label such as `owner-primary`, not an email address, phone number
or credential. Review pending transitions with:

    python3 scripts/ops/public-alert-outbox.py pending /private/location-a.sqlite /private/owner-primary.sqlite owner-primary

This command sends nothing. After a separate approved sender confirms delivery,
record the provider receipt locally:

    python3 scripts/ops/public-alert-outbox.py ack /private/location-a.sqlite /private/owner-primary.sqlite owner-primary EVENT_ID < /private/provider-receipt.txt

Pass one provider receipt on standard input so it is not exposed in the process
list. Only its SHA-256 is retained. Repeating the same acknowledgement is
safe; changing a receipt, destination or unknown event fails closed. Pending
events survive restarts until acknowledged. Never acknowledge before confirmed
delivery. This does not configure a destination, contact any provider or prove
that an alert was received. Test locally with
`python3 scripts/ops/test-public-alert-outbox.py`.
Before listing or acknowledging, the outbox checks every event against the
fixed public targets, allowed transition types, UTC timestamp and its journal
identity. A corrupt event stops the whole request without printing its content
or creating a delivery ledger; restore or rebuild the private journal first.

## Turn silent collection into explicit missing evidence

Run a bounded coverage tick even when the probe produced no JSON line:

    python3 scripts/ops/record-public-coverage.py /private/location-a.sqlite --max-gap-seconds 90 --since 2026-12-07T00:00:00+05:00 --as-of 2026-12-07T00:05:00+05:00

The first call pins the gap limit and monitoring start in that journal. Later
calls may omit `--since`, but `--as-of` must move forward. A silence longer than
the limit creates one `coverage_missing` event at the threshold. The first later
sample creates one `coverage_resumed` event. Historical gaps between retained
samples are reconstructed the same way. An on-time sample imported after a gap
alert also closes that alert. Its recovery event sorts immediately after the
missing event so sending or replaying both preserves their order. Replays are idempotent, and changing the
gap policy or moving the cutoff backwards fails closed.

This command can initialize a new private journal before the first probe. It
does not make an HTTP request, diagnose an outage or send an alert. The outbox
above treats coverage events like other pending transitions. Schedule the probe,
incident recorder and coverage tick on an authorized independent monitor; local
tests are in `python3 scripts/ops/test-public-coverage-incidents.py`.
