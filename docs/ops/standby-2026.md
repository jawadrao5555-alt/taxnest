# Phase 3 — Verify encrypted restoration and prepare independent standby failover

Start with scripts/ops/production-backup-restore.sh in dry-run mode. No standby has been provisioned by this change.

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
