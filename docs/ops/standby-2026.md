# Phase 3 — Verify encrypted restoration and prepare independent standby failover

Start with scripts/ops/production-backup-restore.sh in dry-run mode. No standby has been provisioned by this change.

Restore dry-run now requires the exact non-symlink `.sha256` companion created
with an archive. The companion must contain one lowercase SHA-256 bound to the
exact archive basename or, for older backups, the exact canonical path of the
selected archive. The restore command hashes the selected archive before
showing the dry-run plan or requesting a password for an executed restore. Run
`python3 scripts/ops/test-production-backup-restore.py` for the offline boundary
regressions. This proves only that the selected restore input matches its
recorded companion. It does not prove archive structure or password validity,
offsite retention, isolated restore success, current application compatibility,
tenant/ledger/outbox reconciliation, writer fencing, recovery time or data loss.

An executed scratch restore validates the checksum and complete, unique
table-count manifest before creating the scratch database. It reports success
only when the imported base table names and row counts all match the manifest.

Before treating any copied archive set as recovery coverage, prepare a
sanitized TSV inventory with one `source` and one `offsite` record for each of
`database`, `uploads`, `application_config`, `web_config`, `tls_config` and
`release`. Each line contains recovery-set identifier, common capture time in
canonical UTC, scope, location, byte count, lowercase SHA-256 and a safe
relative evidence name. Run the validator with the maximum age allowed by the
agreed recovery policy, for example
`python3 scripts/ops/verify-recovery-inventory.py --max-age-hours 24 inventory.tsv`.
The validator fails when components come from different recovery sets or
capture times, when the set is stale or future-dated beyond a five-minute
clock-skew allowance, when a scope or offsite copy is absent, when the recorded
source/offsite size or hash differs, or when metadata is ambiguous. It
therefore cannot silently combine a recent database
with older uploads or configuration. The inventory contains no secrets or
customer data. A passing inventory records coherent coverage, freshness and
transfer parity only. It does not replace archive integrity checks or an
isolated restore with outbound services disabled. The age limit must reflect
an explicitly agreed recovery objective; this draft does not choose one.

- [x] Repair the isolated backup rehearsal. Use independent random keys, printable OpenSSL password input and HMAC over actual ciphertext with key bytes read from disk. Run bash scripts/ops/local-encrypted-backup-rehearsal.sh --local-synthetic --execute. Verify tamper rejection and all three restored records. This does not verify a production backup.
- [ ] Compare a second Pakistan failure domain with AWS and GCP for MariaDB compatibility, data location, private networking, encryption, recovery access and monthly cost. Agree recovery time and maximum acceptable data loss before purchasing.
- [ ] Store encrypted offsite copies with independent key custody, retention and restore alerts. Restore DB, uploads, configuration and release into an isolated environment with outbound mail, printing and fiscal calls disabled.
- [ ] Verify per-tenant counts, ledger totals, attachments and outboxes. Measure replication lag. Keep standby read-only with schedulers and dispatch disabled.
- [ ] Rehearse fencing the original writer before promotion. If fencing or replication position is uncertain, pause writes and reconcile. Never run two fiscal dispatchers. Route traffic only after health and data checks.
- [ ] Measure recovery time and loss against agreed targets. Rebuild the former primary from the new writer, reconcile and rehearse failback before automatic promotion.

The local rehearsal now rejects altered ciphertext and malformed authentication
tags before decryption. It also compares restored IDs and integer amounts by
synthetic tenant. Both tenants total 303 minor units, so totals alone would miss
some mix-ups. This checks the fixed fixture only. Real restore isolation, database
constraints, attachments, outboxes, recovery time and data loss remain unverified.

Run `python3 scripts/ops/test-backup-rehearsal.py` offline to exercise a valid
round trip and malformed but authenticated fixtures. The rehearsal rejects
unexpected migration or environment markers, duplicate JSON keys, extra fields
and incorrect tenant assignments. It reports `synthetic_restore_ms` from final
archive authentication through extraction and reconciliation. This excludes
backup creation, transfer, negative tests and service startup. Measure real
recovery objectives separately in an authorized isolated restore.

The disposable archive includes two synthetic attachments and an inert outbox.
The restore checks exact attachment bytes and tenant/record links against known
fixtures. Both tenants reuse one event ID with different delivery states. The
check rejects missing, duplicated, reassigned or reset entries without replay.
These files exercise reconciliation only. They do not establish real database
or upload recovery, scheduler isolation, writer fencing or standby readiness.

The rehearsal also archives a closed synthetic SQLite database. After source
removal it checks database integrity, tenant-scoped foreign keys, ledger rows
and outbox states against the verified fixture inventory. A disposable schema
write must fail specifically because the restored connection is read-only.
This checks one SQLite connection. MariaDB grants, replication lag, fencing
and failback still need independent evidence.

The disposable archive now carries an exact recovery-isolation marker. Restore
success requires a read-only database mode with schedulers, queue workers,
outbound mail, printing, fiscal dispatch and network access all disabled. The
offline tests turn each setting on separately and require the rehearsal to
stop before reporting success. This verifies the synthetic configuration file
only. An authorized isolated environment must still prove the effective
service state and network policy before any restored data is exposed.

Before extraction, the rehearsal compares the authenticated archive against
the fixed member inventory and per-member size limits. It rejects duplicate,
special, sparse and oversized entries before creating restored payload files.
These limits cover only the disposable fixture. A real recovery plan still
needs capacity limits derived from independently recorded backup metadata.
