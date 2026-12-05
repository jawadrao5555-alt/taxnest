# Phase 1 — Monitor public access and recover individual terminals

Start with #551 and #552. Keep each independently releasable through owner approval.

- [x] Add a read-only HTTPS probe with separate TLS, first-byte and total timings. Run python3 scripts/ops/check-public-access.py. Exit zero means the expected HTTP status and redirect were observed. It does not confirm billing. Test with python3 scripts/ops/test-public-access.py.
- [ ] Run probes from Pakistan and an independent network. Record timeouts, certificate expiry and latency percentiles. Compare with origin logs before attributing delays. Add deduplicated outage and recovery alerts with an owner-configured destination.
- [ ] Track heartbeat, installed version, update attempt and last successful sync per terminal. Show duplicate and retired devices separately. Never let the last heartbeat overwrite another terminal’s diagnosis.
- [ ] For stuck installs, preserve pairing and pending work. Drain printing, close one idle Agent, verify the signed installer, update in place, then verify version, test print and callback. Retain the last working installer for rollback.
- [ ] Match 409 counts to eligible device profiles without exposing credentials. Review historical ZIP failures separately. Never replay fiscal jobs or uncertain prints automatically.
- [ ] Pilot on one counter, verify the next genuine sale and reconcile receipts before expanding. Record the deployed SHA, checks and any rollback per release.
