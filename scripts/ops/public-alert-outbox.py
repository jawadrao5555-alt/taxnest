"""Prepare and acknowledge private monitor alerts locally. Never sends messages."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import sqlite3
import sys


DESTINATION = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,63}\Z")
EVENT_ID = re.compile(r"[0-9a-f]{64}\Z")
MAX_RECEIPT_LENGTH = 512
JOURNAL_TABLES = {"samples", "events", "meta"}
OUTBOX_TABLES = {"meta", "receipts"}
TARGETS = runpy.run_path(str(Path(__file__).with_name("check-public-access.py")))["TARGETS"]
COVERAGE_SCOPE = "monitoring://public-access-evidence"


def private_file(path, must_exist=False):
    if path.is_symlink() or (must_exist and not path.is_file()):
        raise ValueError
    if path.exists() and (not path.is_file() or path.stat().st_mode & 0o077):
        raise ValueError


def table_names(db):
    return {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}


def open_journal(path, snapshot=False):
    private_file(path, must_exist=True)
    db = sqlite3.connect(path.resolve().as_uri() + "?mode=ro", uri=True)
    if table_names(db) != JOURNAL_TABLES:
        db.close()
        raise ValueError
    if snapshot:
        db.execute("BEGIN")  # Keep the summary consistent without locking during receipt input.
    location = db.execute("SELECT value FROM meta WHERE key='location_id'").fetchone()
    if location is None or len(location[0]) != 32:
        db.close()
        raise ValueError
    int(location[0], 16)
    try:
        validate_events(db, location[0])
    except Exception:
        db.close()
        raise
    return db


def validate_events(db, location_id):
    """A corrupt private journal must never become an alert payload or receipt."""
    for event_id, url, kind, stamp in db.execute("SELECT id, url, kind, stamp FROM events"):
        allowed_kinds = ("coverage_missing", "coverage_resumed") if url == COVERAGE_SCOPE else (
            ("failed", "recovered") if url in TARGETS else ())
        if not allowed_kinds or kind not in allowed_kinds or not EVENT_ID.fullmatch(event_id):
            raise ValueError
        at = datetime.fromisoformat(stamp)
        if at.utcoffset() is None or at.astimezone(timezone.utc).isoformat(timespec="microseconds") != stamp:
            raise ValueError
        expected = hashlib.sha256(json.dumps([location_id, url, kind, stamp]).encode()).hexdigest()
        if event_id != expected:
            raise ValueError


def validate_receipts(db):
    """Do not let a damaged private acknowledgement suppress an alert."""
    for event_id, receipt_hash, stamp in db.execute(
            "SELECT event_id, receipt_sha256, acknowledged_utc FROM receipts"):
        if not EVENT_ID.fullmatch(event_id) or not EVENT_ID.fullmatch(receipt_hash):
            raise ValueError
        at = datetime.fromisoformat(stamp)
        if at.utcoffset() is None or at.astimezone(timezone.utc).isoformat(timespec="microseconds") != stamp:
            raise ValueError


def delivery_summary(journal, path, destination):
    """Counts outstanding acknowledgements, never host health or confirmed delivery."""
    if not DESTINATION.fullmatch(destination):
        raise ValueError
    private_file(path, must_exist=True)
    db = sqlite3.connect(path.resolve().as_uri() + "?mode=ro", uri=True)
    try:
        db.execute("BEGIN")
        if table_names(db) != OUTBOX_TABLES:
            raise ValueError
        validate_outbox(db, destination)
        counts = {}
        oldest = None
        for event in pending_events(journal, db):
            oldest = oldest or event["utc"]
            kind = event["kind"]
            counts[kind] = counts.get(kind, 0) + 1
        return dict(pending=sum(counts.values()), oldest_pending_utc=oldest, by_kind=counts)
    finally:
        db.close()


def validate_outbox(db, destination):
    expected = hashlib.sha256(destination.encode()).hexdigest()
    saved = db.execute("SELECT value FROM meta WHERE key='destination_sha256'").fetchone()
    if saved != (expected,):
        raise ValueError
    validate_receipts(db)


def open_outbox(path, destination):
    if not DESTINATION.fullmatch(destination):
        raise ValueError
    private_file(path)
    db = sqlite3.connect(path.resolve().as_uri() + "?mode=rwc", uri=True)
    try:
        with db:
            db.execute("BEGIN IMMEDIATE")
            tables = table_names(db)
            if tables not in (set(), OUTBOX_TABLES):
                raise ValueError
            db.execute("CREATE TABLE IF NOT EXISTS meta(key TEXT PRIMARY KEY, value TEXT NOT NULL)")
            db.execute("CREATE TABLE IF NOT EXISTS receipts("
                       "event_id TEXT PRIMARY KEY, receipt_sha256 TEXT NOT NULL, "
                       "acknowledged_utc TEXT NOT NULL)")
            # Only a new outbox may acquire a destination. Rebinding a damaged
            # one would count previous deliveries against an unverified sender.
            if not tables:
                expected = hashlib.sha256(destination.encode()).hexdigest()
                db.execute("INSERT INTO meta VALUES ('destination_sha256', ?)", (expected,))
            validate_outbox(db, destination)
    except Exception:
        db.close()
        raise
    return db


def pending_events(journal, outbox):
    delivered = {row[0] for row in outbox.execute("SELECT event_id FROM receipts")}
    return (dict(id=row[0], url=row[1], kind=row[2], utc=row[3])
            for row in journal.execute("SELECT id, url, kind, stamp FROM events ORDER BY stamp, id")
            if row[0] not in delivered)


def pending(journal, outbox):
    return list(pending_events(journal, outbox))


def verify_receipt(journal, event_id, receipt):
    if not EVENT_ID.fullmatch(event_id) or not receipt.strip() or len(receipt) > MAX_RECEIPT_LENGTH:
        raise ValueError
    if journal.execute("SELECT 1 FROM events WHERE id=?", (event_id,)).fetchone() is None:
        raise ValueError
    return hashlib.sha256(receipt.encode()).hexdigest()


def acknowledge(outbox, event_id, receipt_hash):
    with outbox:
        outbox.execute("BEGIN IMMEDIATE")
        saved = outbox.execute("SELECT receipt_sha256 FROM receipts WHERE event_id=?", (event_id,)).fetchone()
        if saved is not None:
            if saved != (receipt_hash,):
                raise ValueError
            return False
        stamp = datetime.now(timezone.utc).isoformat(timespec="microseconds")
        outbox.execute("INSERT INTO receipts VALUES (?,?,?)", (event_id, receipt_hash, stamp))
    return True


class PrivateParser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, "Invalid alert outbox request. See --help.\n")


def main(argv=None):
    parser = PrivateParser(description=__doc__, allow_abbrev=False)
    sub = parser.add_subparsers(dest="command", required=True)
    for name in ("pending", "ack", "summary"):
        help_text = "Read existing backlog counts and oldest time only. An empty backlog does not prove uptime or delivery." if name == "summary" else None
        command = sub.add_parser(name, allow_abbrev=False, help=help_text)
        command.add_argument("journal")
        command.add_argument("outbox")
        command.add_argument("destination", help="Opaque private sender label, never an address")
        if name == "ack":
            command.add_argument("event_id")
    args = parser.parse_args(argv)
    journal_path, outbox_path = Path(args.journal), Path(args.outbox)
    if journal_path.resolve() == outbox_path.resolve():
        raise ValueError
    journal = open_journal(journal_path, snapshot=args.command == "summary")
    try:
        if args.command == "summary":
            print(json.dumps(delivery_summary(journal, outbox_path, args.destination)))
            return 0
        receipt_hash = None
        if args.command == "ack":
            # Read past the maximum receipt and its optional CRLF so extra
            # input cannot disappear when the terminal line ending is removed.
            receipt = sys.stdin.read(MAX_RECEIPT_LENGTH + 3)
            if receipt.endswith("\r\n"):
                receipt = receipt[:-2]
            elif receipt.endswith("\n"):
                receipt = receipt[:-1]
            if "\r" in receipt or "\n" in receipt:
                raise ValueError
            receipt_hash = verify_receipt(journal, args.event_id, receipt)
        outbox = open_outbox(outbox_path, args.destination)
        try:
            if args.command == "pending":
                print(json.dumps(pending(journal, outbox)))
            else:
                print(json.dumps(dict(event_id=args.event_id,
                                      recorded=acknowledge(outbox, args.event_id,
                                                           receipt_hash))))
        finally:
            outbox.close()
    finally:
        journal.close()
    return 0


if __name__ == "__main__":
    os.umask(0o077)
    try:
        sys.exit(main())
    except (ValueError, KeyError, TypeError, OSError, OverflowError, RecursionError, sqlite3.Error):
        print("Invalid journal, destination or delivery receipt.", file=sys.stderr)
        sys.exit(2)
