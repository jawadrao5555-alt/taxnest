# Dastak Live 5.1 movement worker

Run one continuous worker on the machine holding the Dastak office ledger. No inbound connection to the office or NVR is needed. It runs alongside Dastak and requires Python 3.10+ with SQLite. The pilot sends movements to the HR dashboard. Official HR punches, leave, approvals and pay are unchanged.

## Enrol a private test office

1. Prepare an isolated HR test workspace with a verified employee mapping. Use only fictional records until the operator has approved enrolment. Confirm the selected Dastak ledger and test database correspond to this office. Assign a unique source ID such as `gate-01` to this ledger and keep it stable across restarts. Replacing the ledger requires a new source ID and a fresh review of historical overlap.
2. In a private directory, use a separate read-only copy of the Dastak `hr_check` mapping. Set the date range to the approved pilot window including the current Pakistan date. Only linked staff are selected. Keep the opening date fixed for the entire backfill and extend the closing date as needed on both ends. One fictional `mapping.json` example follows.

```json
{
  "hr_check": {
    "organization_id": 101,
    "linked_company_id": 38,
    "site": "TEST-01",
    "from": "2026-11-01",
    "until": "2026-12-31",
    "bindings": [
      {"person": 1, "code": "RS-101", "employee_id": 801, "number": "HR-0049"}
    ]
  }
}
```

3. From the dedicated service account in a private directory outside source control, create a 0600 token file. This prints only the digest for the administrator. Keep the bearer credential on the worker and exclude both credentials and headers from logs.

```sh
umask 077
python3 - <<'PY'
import hashlib, secrets
token = secrets.token_hex(32)
with open('source.token', 'x', encoding='ascii') as dest:
    dest.write(token)
print(hashlib.sha256(token.encode('ascii')).hexdigest())
PY
```

4. In the test server's `HR_DASTAK_PROFILES_JSON`, key the profile by the HR organization ID. Its value is the inner `hr_check` object plus `source_id` and `token_sha256` from step 3. For standalone HR set `linked_company_id` to JSON null. Do not reuse a token on another workspace. Apply the Laravel test configuration. To revoke, disable the profile and refresh cached configuration. Rotate credentials by changing both the digest and the private token file.
5. Set up a dedicated 0700 checkpoint directory. Run one test cycle with the correct paths and trusted HTTPS origin. Do not include the API path or any credential in the origin.

```sh
python3 -B sync.py --once \
  --origin https://hr.example.org --source-id gate-01 \
  --config /etc/dastak-sync/mapping.json --token-file /etc/dastak-sync/source.token \
  --ledger /var/lib/dastak/attendance.sqlite3 --state /var/lib/dastak-sync/ack.sqlite
```

6. Confirm that the selected HR workspace shows the expected movements and final heartbeat. For automatic operation, supervise the same command **without** `--once`. A normal poll interval is 30 seconds. Choose 5–60 seconds with `--interval`. A separate unprivileged account should have read access to the office ledger and write access only to the private checkpoint directory. The worker uses a read-only SQLite attachment and never opens the backup as an alternative source. Only a disposable fixture may use `--allow-http-loopback` with a literal `http://127.0.0.1:PORT` origin.

## Delivery and recovery

- The worker treats the append-only Dastak 5.1 actions table as its durable queue. It sends up to 100 mapped changes at a time, including irreversible voids of older actions. It omits notes, names, photos, GPS, pay and raw device data. Keep the ledger and private checkpoint backed up together. A full cycle scans prior IDs to detect cancellations and ledger rollback. Monitor duration on large offices.
- Every batch and heartbeat includes a `mapping_hash` computed from the effective dates and all approved staff links in numeric person-ID order. The server and worker must agree on this value. Apply roster additions and closing-date extensions on both ends. Changing the opening date, removing a previously enrolled staff link or reassigning a person stops sync for review. Retain prior links for cancellation history.
- The response must explicitly acknowledge the exact batch IDs, enrolled source, linked company (or explicit null) and mapping digest. Only then does the worker advance local checkpoints. A missed response triggers safe replay. The last empty batch is the heartbeat and follows a complete read. If an action arrives during the final request, it is picked up by the next poll.
- A failed call stops the cycle. Continuous mode retries with backoff up to 300 seconds. One-shot mode exits with status 1. Check the HTTPS origin, network, data, expiry, current HR membership mapping and server configuration. Investigate a changed ledger or identity before restarting. Never edit the checkpoint to skip a failed batch. The worker rereads configuration and the private credential on each cycle.
- To recover after server data loss, first stop the worker, restore and reconcile the appropriate backups and confirm the original source identity and date range. A fresh checkpoint on a verified unchanged ledger replays the entire authorized period using the same source ID. Repeated deliveries are de-duplicated by HR. Keep the old checkpoint for investigation. No operation here authorizes a production migration.

## Tests

Run `python3 -B test_sync.py -v` in this directory for synthetic SQLite and loopback HTTP tests. To include the original Dastak 5.1 schema and its own movement and void operations, run `DASTAK_LEDGER_PY=/path/to/Dastak-Live/ledger.py python3 -B test_sync.py -v` with the trusted pilot source. The tests create temporary databases and local tokens. They never contact an external service. The HTTP fixture tests the wire contract. Laravel feature tests exercise the real server separately.
