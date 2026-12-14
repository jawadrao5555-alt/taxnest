#!/usr/bin/env bash
# Local-only encrypted backup rehearsal. It deliberately has no inputs for an
# application, database, network destination, or credentials.
set -euo pipefail
set +x
umask 077

DRY_RUN=1
LOCAL_SYNTHETIC=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --execute) DRY_RUN=0 ;;
        --local-synthetic) LOCAL_SYNTHETIC=1 ;;
        -h|--help)
            cat <<'USAGE'
Usage: bash scripts/ops/local-encrypted-backup-rehearsal.sh [--dry-run]
       bash scripts/ops/local-encrypted-backup-rehearsal.sh --local-synthetic --execute

The default is a no-write dry run. --execute is accepted only with
--local-synthetic and creates fixed synthetic records under a new temporary
directory. It never reads this repository's .env, storage, database, or network.
USAGE
            exit 0 ;;
        *) echo "ERROR: unsupported argument: $arg" >&2; exit 2 ;;
    esac
done

if [[ "$DRY_RUN" -eq 0 && "$LOCAL_SYNTHETIC" -ne 1 ]]; then
    echo "ERROR: --execute requires --local-synthetic; production data is never accepted here." >&2
    exit 2
fi

if [[ "$DRY_RUN" -eq 1 ]]; then
    cat <<'PLAN'
DRY RUN — no files, database connections, credentials, or network calls.
Would create a new private temporary directory containing only three fixed
synthetic records, a SQLite snapshot, two attachments, an inert outbox and a
migration marker. Archive with OpenSSL AES-256-CBC,
PBKDF2 and a random ephemeral key; decrypt into another temporary directory;
compare checksums, migration marker, tenant assignments, amounts, attachment
bytes, outbox states and the inert recovery-service configuration. Verify the
restored SQLite connection rejects writes.
Run with: bash scripts/ops/local-encrypted-backup-rehearsal.sh --local-synthetic --execute
PLAN
    exit 0
fi

command -v openssl >/dev/null 2>&1 || { echo "ERROR: OpenSSL is required; no rehearsal ran." >&2; exit 2; }
command -v tar >/dev/null 2>&1 || { echo "ERROR: tar is required; no rehearsal ran." >&2; exit 2; }
WORK="$(mktemp -d "${TMPDIR:-/tmp}/taxnest-backup-rehearsal.XXXXXX")"
trap 'rm -rf -- "$WORK"' EXIT HUP INT TERM
SOURCE="$WORK/source"
RESTORE="$WORK/restore"
TRANSFER="$WORK/transfer"
mkdir -p "$SOURCE" "$RESTORE" "$TRANSFER"

# These are intentionally not TaxNest-shaped customer records. Their sole
# purpose is to prove archive encryption and round-trip integrity.
cat >"$SOURCE/migration-state.txt" <<'EOF'
schema_version=synthetic-2026-09-16
environment=local-synthetic-only
EOF
cat >"$SOURCE/isolation-state.txt" <<'EOF'
environment=local-synthetic-only
database_mode=read-only
schedulers=disabled
queue_workers=disabled
outbound_mail=disabled
printing=disabled
fiscal_dispatch=disabled
network=disabled
EOF
cat >"$SOURCE/records.ndjson" <<'EOF'
{"fixture_id":"alpha","amount_minor":101,"tenant":"green"}
{"fixture_id":"bravo","amount_minor":202,"tenant":"green"}
{"fixture_id":"charlie","amount_minor":303,"tenant":"blue"}
EOF
# Fixed names only. The inventory is data, never a list of paths to open.
printf '%s\n' 'Synthetic green attachment' >"$SOURCE/green.txt"
printf '%s\n' 'Synthetic blue attachment' >"$SOURCE/blue.txt"
cat >"$SOURCE/attachments.txt" <<'EOF'
green alpha green.txt
blue charlie blue.txt
EOF
# Deliberately reuse the event ID across tenants. Never replay either event.
cat >"$SOURCE/outbox.txt" <<'EOF'
green event-1 alpha pending
blue event-1 charlie acknowledged
EOF
# Close the only writer before archiving. No application or worker is started.
python3 - "$SOURCE/snapshot.sqlite" <<'PYDB'
from contextlib import closing
import sqlite3, sys

with closing(sqlite3.connect(sys.argv[1])) as db:
    db.executescript("""
        PRAGMA foreign_keys = ON;
        CREATE TABLE ledger (tenant TEXT, id TEXT, amount INTEGER NOT NULL, PRIMARY KEY (tenant, id));
        CREATE TABLE outbox (tenant TEXT, event TEXT, id TEXT, state TEXT NOT NULL,
            PRIMARY KEY (tenant, event), FOREIGN KEY (tenant, id) REFERENCES ledger (tenant, id));
        INSERT INTO ledger VALUES ('green','alpha',101), ('green','bravo',202), ('blue','charlie',303);
        INSERT INTO outbox VALUES ('green','event-1','alpha','pending'), ('blue','event-1','charlie','acknowledged');
    """)
PYDB
payload=(attachments.txt blue.txt green.txt isolation-state.txt migration-state.txt outbox.txt records.ndjson snapshot.sqlite)
(cd "$SOURCE" && sha256sum "${payload[@]}" | LC_ALL=C sort > checksums.sha256)
TAR="$WORK/synthetic-backup.tar"
ARCHIVE="$WORK/synthetic-backup.tar.enc"
ENC_KEY="$WORK/encryption-key"
MAC_KEY="$WORK/authentication-key"
# OpenSSL file passwords are line-oriented. Use printable random bytes.
# The two independent keys never appear in process arguments.
command -v python3 >/dev/null
openssl rand -hex 32 >"$ENC_KEY"
openssl rand -out "$MAC_KEY" 32
chmod 0600 "$ENC_KEY" "$MAC_KEY"
archive_mac() {
    python3 - "$MAC_KEY" "$@" <<'PY'
import hmac, pathlib, sys
key = pathlib.Path(sys.argv[1]).read_bytes()
if len(key) != 32:
    raise ValueError("Invalid rehearsal key")
tag = hmac.digest(key, pathlib.Path(sys.argv[2]).read_bytes(), "sha256").hex()
if len(sys.argv) == 4:
    supplied = pathlib.Path(sys.argv[3]).read_bytes()
    sys.exit(0 if hmac.compare_digest(supplied, (tag + "\n").encode("ascii")) else 1)
print(tag)
PY
}
tar -C "$SOURCE" -cf "$TAR" "${payload[@]}" checksums.sha256
openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -in "$TAR" -out "$ARCHIVE" -pass "file:$ENC_KEY"
archive_mac "$ARCHIVE" >"$ARCHIVE.hmac"
verify_hmac() {
    archive_mac "$1" "$1.hmac"
}
# Simulate an independent recovery site: move only the encrypted archive, then
# remove every original synthetic record and plaintext tar before restoration.
TRANSFERRED_ARCHIVE="$TRANSFER/synthetic-backup.tar.enc"
mv -- "$ARCHIVE" "$TRANSFERRED_ARCHIVE"
mv -- "$ARCHIVE.hmac" "$TRANSFERRED_ARCHIVE.hmac"
rm -rf -- "$SOURCE" "$TAR"
[[ ! -e "$SOURCE" && ! -e "$TAR" ]] || {
    echo "ERROR: original synthetic backup material was not removed before restore." >&2
    exit 1
}
cp -- "$TRANSFERRED_ARCHIVE" "$WORK/tampered.tar.enc"
cp -- "$TRANSFERRED_ARCHIVE.hmac" "$WORK/tampered.tar.enc.hmac"
printf '\0' >>"$WORK/tampered.tar.enc"
if verify_hmac "$WORK/tampered.tar.enc"; then
    echo "ERROR: tampered ciphertext passed authentication." >&2
    exit 1
fi
cp -- "$TRANSFERRED_ARCHIVE" "$WORK/tampered.tar.enc"
printf '\0' >>"$WORK/tampered.tar.enc.hmac"
if verify_hmac "$WORK/tampered.tar.enc"; then
    echo "ERROR: malformed authentication tag was accepted." >&2
    exit 1
fi
started_ns="$(python3 -c 'import time; print(time.monotonic_ns())')"
verify_hmac "$TRANSFERRED_ARCHIVE" || { echo "ERROR: transferred ciphertext failed authentication." >&2; exit 1; }
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -salt -in "$TRANSFERRED_ARCHIVE" -out "$RESTORE/restored.tar" -pass "file:$ENC_KEY"
mapfile -t expected_members < <(printf '%s\n' "${payload[@]}" checksums.sha256 | LC_ALL=C sort)
mapfile -t members < <(tar -tf "$RESTORE/restored.tar" | LC_ALL=C sort)
[[ "$(printf '%s\n' "${members[@]}")" == "$(printf '%s\n' "${expected_members[@]}")" ]] || {
    echo "ERROR: decrypted archive has an unexpected, nested, or traversal member." >&2
    exit 1
}
tar -tvf "$RESTORE/restored.tar" | awk 'substr($1, 1, 1) != "-" { exit 1 }'
# Authentication proves possession of the rehearsal key, not that the operator
# selected the intended snapshot. Bound every fixed fixture member before tar
# can allocate restored files. This also rejects sparse expansion and special
# entries even when a listing happens to look like an ordinary file.
python3 - "$RESTORE/restored.tar" <<'PYTAR'
import pathlib
import sys
import tarfile

limits = {
    "attachments.txt": 512,
    "blue.txt": 512,
    "checksums.sha256": 2048,
    "green.txt": 512,
    "isolation-state.txt": 1024,
    "migration-state.txt": 512,
    "outbox.txt": 512,
    "records.ndjson": 4096,
    "snapshot.sqlite": 1024 * 1024,
}
with tarfile.open(sys.argv[1], mode="r:") as archive:
    members = archive.getmembers()
    actual = {member.name: member for member in members}
    if len(actual) != len(members) or set(actual) != set(limits):
        sys.exit("Unsafe synthetic archive inventory")
    for name, member in actual.items():
        if (not member.isreg() or member.size < 0 or member.size > limits[name]
                or getattr(member, "sparse", None)):
            sys.exit("Unsafe synthetic archive member: " + name)
PYTAR
RESTORED="$RESTORE/payload"
mkdir -p "$RESTORED"
tar -C "$RESTORED" -xf "$RESTORE/restored.tar"
if find -P "$RESTORED" -xdev -type l -print -quit | grep -q .; then
    echo "ERROR: restored synthetic payload contains a symlink." >&2
    exit 1
fi
[[ "$(find -P "$RESTORED" -xdev -mindepth 1 -maxdepth 1 -type f -printf '%f\n' | LC_ALL=C sort)" == "$(printf '%s\n' "${expected_members[@]}")" ]] || {
    echo "ERROR: restored synthetic archive has files outside its exact expected locations." >&2
    exit 1
}
[[ -f "$RESTORED/checksums.sha256" ]] || {
    echo "ERROR: restored synthetic payload is incomplete." >&2
    exit 1
}
# Recompute only the fixed payload names. Never follow paths supplied
# by a restored checksum list or accept incomplete or duplicated entries.
(cd "$RESTORED" && sha256sum "${payload[@]}" | LC_ALL=C sort | cmp -s - checksums.sha256) || {
    echo "ERROR: synthetic checksum inventory mismatch." >&2
    exit 1
}
printf '%s\n' 'schema_version=synthetic-2026-09-16' 'environment=local-synthetic-only' | cmp -s - "$RESTORED/migration-state.txt" || {
    echo "ERROR: unexpected synthetic migration or environment marker." >&2
    exit 1
}
printf '%s\n' \
    'environment=local-synthetic-only' \
    'database_mode=read-only' \
    'schedulers=disabled' \
    'queue_workers=disabled' \
    'outbound_mail=disabled' \
    'printing=disabled' \
    'fiscal_dispatch=disabled' \
    'network=disabled' | cmp -s - "$RESTORED/isolation-state.txt" || {
    echo "ERROR: restored synthetic recovery services are not inert." >&2
    exit 1
}
[[ "$(wc -l <"$RESTORED/records.ndjson")" -eq 3 ]]
[[ "$(cut -d'"' -f4 "$RESTORED/records.ndjson" | LC_ALL=C sort | tr '\n' ' ')" == "alpha bravo charlie " ]]

# Both tenants total 303. Even unchanged counts and totals must not hide a
# swapped record, so compare each tenant's exact record identities and amounts.
python3 - "$RESTORED/records.ndjson" <<'PY'
from contextlib import closing
import json, pathlib, sqlite3, sys

expected = {"green": {"alpha": 101, "bravo": 202}, "blue": {"charlie": 303}}
def unique_fields(pairs):
    fields = dict(pairs)
    if len(fields) != len(pairs) or set(fields) != {"tenant", "fixture_id", "amount_minor"}:
        sys.exit("Unexpected synthetic record fields")
    return fields


actual = {}
for line in pathlib.Path(sys.argv[1]).read_text(encoding="utf-8").splitlines():
    row = json.loads(line, object_pairs_hook=unique_fields)
    records = actual.setdefault(row["tenant"], {})
    if row["fixture_id"] in records or type(row["amount_minor"]) is not int:
        sys.exit("Invalid synthetic record")
    records[row["fixture_id"]] = row["amount_minor"]
if actual != expected:
    sys.exit("Synthetic tenant reconciliation failed")

# Compare to an independent fixture contract even when the source was already
# inconsistent before encryption. Sorting retains duplicates and ignores order.
root = pathlib.Path(sys.argv[1]).parent
def verify_inventory(name, expected_rows):
    rows = (root / name).read_bytes().splitlines()
    if sorted(rows) != sorted(expected_rows):
        sys.exit("Synthetic inventory mismatch: " + name)


verify_inventory("attachments.txt", [b"green alpha green.txt", b"blue charlie blue.txt"])
for tenant in ("green", "blue"):
    if (root / (tenant + ".txt")).read_bytes() != f"Synthetic {tenant} attachment\n".encode():
        sys.exit("Synthetic attachment content mismatch")
events = [b"green event-1 alpha pending", b"blue event-1 charlie acknowledged"]
verify_inventory("outbox.txt", events)

uri = (root / "snapshot.sqlite").resolve().as_uri() + "?mode=ro"
with closing(sqlite3.connect(uri, uri=True)) as db:
    db.execute("PRAGMA trusted_schema = OFF")
    if db.execute("PRAGMA integrity_check").fetchall() != [("ok",)] or db.execute("PRAGMA foreign_key_check").fetchone():
        sys.exit("Synthetic snapshot integrity failure")
    ledger = [(tenant, key, amount) for tenant, rows in actual.items() for key, amount in rows.items()]
    if db.execute("SELECT tenant,id,amount FROM ledger ORDER BY tenant,id").fetchall() != sorted(ledger):
        sys.exit("Synthetic snapshot ledger mismatch")
    if db.execute("SELECT tenant,event,id,state FROM outbox ORDER BY tenant,event").fetchall() != sorted(
        tuple(line.decode().split()) for line in events
    ):
        sys.exit("Synthetic snapshot outbox mismatch")
    try:
        db.execute("CREATE TABLE restore_write_probe (id INTEGER)")
    except sqlite3.OperationalError as error:
        if getattr(error, "sqlite_errorname", None) != "SQLITE_READONLY" and str(error) != "attempt to write a readonly database":
            raise
    else:
        sys.exit("Synthetic restore unexpectedly allowed writes")
PY

python3 - "$started_ns" <<'PYTIME'
import sys, time
print("synthetic_restore_ms=%d" % ((time.monotonic_ns() - int(sys.argv[1])) // 1_000_000))
PYTIME

printf 'PASS: authenticated local synthetic AES-256-CBC/PBKDF2 backup/restore completed after transfer and source removal; archive_sha256=%s records=3 attachments=2 outbox=2 replay=disabled services=inert sqlite=verified write_probe=denied migration=synthetic-2026-09-16 tamper=detected\n' \
    "$(sha256sum "$TRANSFERRED_ARCHIVE" | awk '{print $1}')"
