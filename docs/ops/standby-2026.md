# Phase 3 — Verify encrypted restoration and prepare independent standby failover

Start with scripts/ops/production-backup-restore.sh in dry-run mode. No standby has been provisioned by this change.

- [x] Repair the isolated backup rehearsal. Use independent random keys, printable OpenSSL password input and HMAC over actual ciphertext with key bytes read from disk. Run bash scripts/ops/local-encrypted-backup-rehearsal.sh --local-synthetic --execute. Verify tamper rejection and all three restored records. This does not verify a production backup.
- [ ] Compare a second Pakistan failure domain with AWS and GCP for MariaDB compatibility, data location, private networking, encryption, recovery access and monthly cost. Agree recovery time and maximum acceptable data loss before purchasing.
- [ ] Store encrypted offsite copies with independent key custody, retention and restore alerts. Restore DB, uploads, configuration and release into an isolated environment with outbound mail, printing and fiscal calls disabled.
- [ ] Verify per-tenant counts, ledger totals, attachments and outboxes. Measure replication lag. Keep standby read-only with schedulers and dispatch disabled.
- [ ] Rehearse fencing the original writer before promotion. If fencing or replication position is uncertain, pause writes and reconcile. Never run two fiscal dispatchers. Route traffic only after health and data checks.
- [ ] Measure recovery time and loss against agreed targets. Rebuild the former primary from the new writer, reconcile and rehearse failback before automatic promotion.
