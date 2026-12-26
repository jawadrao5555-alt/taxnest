# Dastak Live 5.1 and TaxNest HR

Run one continuous worker on the machine holding the Dastak office ledger. No inbound connection to the office or NVR is needed. It runs alongside Dastak and requires Python 3.10+ with SQLite. The original standalone app and local ledger remain usable independently.

| Mode | Office service | HR settings |
| --- | --- | --- |
| Standalone | Run the existing Dastak Live 5.1 installation and its phone/admin site. No worker or TaxNest login required. | None |
| Compare | Run sync.py alongside Dastak. | Enrol the office with all advanced flags off. The dashboard compares records. |
| Advanced | Run sync.py and enable the chosen channels below. | Explicitly enable official attendance, trip decisions or signed salary drafts per workspace. |

Do not start a second copy of Dastak or keep two attendance databases. This directory contains the optional connector and requires the standalone Dastak Live 5.1 application for the advanced channels. No inbound office port, camera password or live company data is required for the tests.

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
    "until": "2027-01-31",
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

6. Confirm that the selected HR workspace shows the expected movements and final heartbeat. For automatic operation, supervise the same command **without** `--once`. A normal poll interval is 30 seconds. Choose 5–60 seconds with `--interval`. A separate unprivileged account should have read access to the office ledger and write access only to the private checkpoint directory. The movement channel always uses a read-only SQLite attachment. Only the optional approvals channel needs office write access. Only a disposable fixture may use `--allow-http-loopback` with a literal `http://127.0.0.1:PORT` origin.

## Enable advanced attendance

Use the reviewed test profile from step 4. Add these settings to the server profile only. They are independent switches. Keep the worker mapping limited to the fields shown above.

| Setting | Meaning |
| --- | --- |
| automation | Set true to post the first valid IN and final OUT at or after the assigned shift end. |
| actor_id | Numeric active user ID in this workspace. Attendance needs an owner or HR admin. Preparing pay needs an owner. HR rechecks permissions. |
| automation_from | Optional YYYY-MM-DD within the mapped window. Explicitly schedules previously synced comparison history from that date. Without it only newly received or changed days enter processing. |
| approvals | Set true to receive exit and extension requests from the staff app and send HR decisions back. |
| payroll | Set true to accept closed-month office sign-offs and withdrawals with a separate payroll credential. |
| salary_token_sha256 | Digest from repeating step 3 with a new salary.token file. Both files must be private and distinct. |

The HR test instance needs the Dastak migrations and refreshed configuration before enrolment. With a paid-access requirement, check the reviewed HR term. Use the existing signed-in employee identities and assigned shifts in HR. Clients may not select their HR actor or workspace by an employee name. Never enable automation on a demo ledger or an unverified camera feed.

Copy sync.py and advanced.py into a trusted, read-only service directory. Use the Python environment of the existing Dastak installation. Append the chosen switches to the command in step 5. For both channels use

```sh
--dastak-dir /opt/dastak --approvals --payroll --payroll-token-file /etc/dastak-sync/salary.token
```

Only --approvals needs a writable office ledger and SQLite journal directory. It imports the trusted local permissions module. For a movement or salary-only installation keep office access read-only. The example [systemd unit](dastak-sync.service.example) shows the optional full configuration. Replace its example origin, paths and source ID in the private test setup. Keep credentials and the ledger out of web-accessible directories. The same host may run Dastak and its worker. No continuously open phone screen is required for synchronization.

### What to verify

1. In HR → Workspace → Dastak attendance confirm the source and date. Test a first arrival, a temporary OUT and return, and a final OUT. An empty heartbeat follows a complete movement read. Up to 100 queued employee-days are reconciled per heartbeat. Ambiguous movement order, mismatched manual punches, overnight shifts, corrections, field duty and leave are sent for review. Use HR corrections for discrepancies. Voids never erase official punches. Approved pay periods stay locked.
2. Submit an exit request from the Dastak phone site for any supported whole-minute duration from 1 to 1,439. An extension must keep the total within that limit. A different authorized HR user can approve or reject on the dashboard. Rejection requires a note. Wait for the actual office confirmation. A local decision, a return, an expiry or a concurrent departure may invalidate the queued instruction. The phone shows the saved decision on refresh. The worker does not issue a separate mobile push. Outing approvals authorize time away. They never create a deduction.
3. In Dastak review the complete closed month, attendance corrections, unpaid minutes, leave and adjustments. Resolve open reviews and sign off each salary. Only mapped, fully covered months are sent. The connector checks the latest sign-off against the current local calculation. Basic pay, allowance, overtime, bonus and approved deductions are whole PKR. Deductions combine attendance reduction, advance and other deductions. A changed or reopened sign-off sends a withdrawal.
4. In HR → Payroll select that month. New signed records populate draft lines. A conflicting manual line, changed roster or attendance and unresolved office decisions require review. The owner can choose office or HR amounts with a reason. A withdrawal requires a fresh sign-off or removal of the stale draft line. The normal HR approver confirms the latest figures and locks the period. Both movement and salary checks must be less than three minutes old. Approved pay is never rewritten or paid out by the connector. Issue one payslip in HR. Avoid disbursing the standalone estimate again.
5. Test reconnect and repeat delivery. Decisions, salary changes and cancellations are linked to the source and employee. Advanced channel outages retry separately from the movement loop. The exchange omits biometric data and coordinates. It does send request reasons, decisions and, when enabled, salary amounts to the enrolled HR workspace. Restrict access accordingly. Retain the checkpoint with the original office database. Stop the worker before changing source identity. Reconcile outstanding requests and drafts before disabling a channel.

## December to January payroll check

The example assumes approval through 31 January 2027. The closing date is inclusive in Pakistan time. December salary can first be signed and sent on 1 January, after the full month closes. A mapping ending on 31 December stops the worker at midnight, even if all December movements were acknowledged.

1. Before expiry, confirm the approved window covers the January sign-off, retries and HR review. Without an approved extension, leave the worker stopped at expiry and keep the draft on hold.
2. For an existing fictional window ending on 31 December, pause the worker and change only `until` to `2027-01-31` in both the worker's `hr_check` and the matching HR profile. Refresh the server configuration. Retain `from`, site, workspace, source ID, employee bindings, credentials, ledger and checkpoint. A one-sided change causes a mapping mismatch. Correct the dates and retry with the same checkpoint.
3. After month-end, resolve any attendance reviews and sign December in Dastak. Run a full cycle. Confirm January movements and a fresh final empty movement batch, followed by December's signed draft and a completed salary sweep. Both sweeps must be under three minutes old at approval.
4. Repeat the cycle and check that the same December draft line remains. The HR approver reviews and locks it once. Open the one HR payslip for that line. The connector never authorizes a second payment.

## Delivery and recovery

- The worker treats the append-only Dastak 5.1 actions table as its durable queue. It sends up to 100 mapped changes at a time, including irreversible voids of older actions. Movement batches omit notes, names, photos, GPS, pay and raw device data. Keep the ledger and private checkpoint backed up together. A full cycle scans prior IDs to detect cancellations and ledger rollback. Monitor duration on large offices.
- Every batch and heartbeat includes a `mapping_hash` computed from the effective dates and all approved staff links in numeric person-ID order. The server and worker must agree on this value. Apply roster additions and closing-date extensions on both ends. Changing the opening date, removing a previously enrolled staff link or reassigning a person stops sync for review. Retain prior links for cancellation history.
- The response must explicitly acknowledge the exact batch IDs, enrolled source, linked company (or explicit null) and mapping digest. Only then does the worker advance local checkpoints. A missed response triggers safe replay. The last empty batch is the heartbeat and follows a complete read. If an action arrives during the final request, it is picked up by the next poll.
- A failed call stops the cycle. Continuous mode retries with backoff up to 300 seconds. One-shot mode exits with status 1. Check the HTTPS origin, network, data, expiry, current HR membership mapping and server configuration. Investigate a changed ledger or identity before restarting. Never edit the checkpoint to skip a failed batch. The worker rereads configuration and the private credential on each cycle.
- To recover after server data loss, first stop the worker, restore and reconcile the appropriate backups and confirm the original source identity and date range. A fresh checkpoint on a verified unchanged ledger replays the entire authorized period using the same source ID. Repeated deliveries are de-duplicated by HR. Keep the old checkpoint for investigation. No operation here authorizes a production migration.

## Tests

Run `python3 -B -m unittest test_sync test_advanced -v` in this directory for synthetic SQLite and loopback HTTP tests. To include the original Dastak 5.1 schema and its own movement and void operations, run `DASTAK_LEDGER_PY=/path/to/Dastak-Live/ledger.py python3 -B -m unittest test_sync test_advanced -v` with the trusted pilot source. The tests create temporary databases and local tokens. They never contact an external service. The HTTP fixture tests the wire contract. Laravel feature tests exercise the real server separately.
