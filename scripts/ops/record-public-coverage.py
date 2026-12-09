"""Persist missing and resumed public-probe evidence locally. Never probes or sends."""
import argparse
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
import secrets
import sqlite3
import sys


TABLES = {"samples", "events", "meta"}
SCOPE = "monitoring://public-access-evidence"


def parse_stamp(value):
    stamp = datetime.fromisoformat(value)
    if stamp.utcoffset() is None:
        raise ValueError
    return stamp.astimezone(timezone.utc)


def fixed(stamp):
    return stamp.isoformat(timespec="microseconds")


def private_path(path):
    if path.is_symlink() or (path.exists() and (not path.is_file() or path.stat().st_mode & 0o077)):
        raise ValueError


def initialize(db):
    tables = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
    if tables not in (set(), TABLES):
        raise ValueError
    db.execute("CREATE TABLE IF NOT EXISTS samples(stamp TEXT PRIMARY KEY, states TEXT NOT NULL)")
    db.execute("CREATE TABLE IF NOT EXISTS events(id TEXT PRIMARY KEY, url TEXT NOT NULL, "
               "kind TEXT NOT NULL, stamp TEXT NOT NULL)")
    db.execute("CREATE TABLE IF NOT EXISTS meta(key TEXT PRIMARY KEY, value TEXT NOT NULL)")
    location = db.execute("SELECT value FROM meta WHERE key='location_id'").fetchone()
    if location is None:
        # Only new or pre-metadata journals may acquire an event identity.
        if "meta" in tables:
            raise ValueError
        location_id = secrets.token_hex(16)
        db.execute("INSERT INTO meta VALUES ('location_id', ?)", (location_id,))
    else:
        location_id = location[0]
        if len(location_id) != 32:
            raise ValueError
        int(location_id, 16)
    return location_id


def pin(db, key, value):
    saved = db.execute("SELECT value FROM meta WHERE key=?", (key,)).fetchone()
    if saved is None:
        db.execute("INSERT INTO meta VALUES (?,?)", (key, value))
    elif saved != (value,):
        raise ValueError


def event_id(location_id, kind, value):
    return hashlib.sha256(json.dumps([location_id, SCOPE, kind, value]).encode()).hexdigest()


def add_event(db, location_id, kind, stamp, created):
    value = fixed(stamp)
    key = event_id(location_id, kind, value)
    expected = (SCOPE, kind, value)
    saved = db.execute("SELECT url, kind, stamp FROM events WHERE id=?", (key,)).fetchone()
    if saved is not None:
        if saved != expected:
            raise ValueError
        return
    db.execute("INSERT INTO events VALUES (?,?,?,?)", (key, *expected))
    created.append(dict(id=key, url=SCOPE, kind=kind, utc=value))


def record(db, max_gap_seconds, as_of, since=None):
    if type(max_gap_seconds) is not int or max_gap_seconds <= 0:
        raise ValueError
    end = parse_stamp(as_of)
    start_arg = parse_stamp(since) if since else None
    if start_arg is not None and start_arg >= end:
        raise ValueError

    created = []
    with db:
        db.execute("BEGIN IMMEDIATE")
        location_id = initialize(db)
        pin(db, "coverage_max_gap_seconds", str(max_gap_seconds))

        saved_start = db.execute("SELECT value FROM meta WHERE key='coverage_since'").fetchone()
        if saved_start is not None:
            start = parse_stamp(saved_start[0])
            if start_arg is not None and start_arg != start:
                raise ValueError
        else:
            start = start_arg

        saved_check = db.execute("SELECT value FROM meta WHERE key='coverage_last_checked_at'").fetchone()
        if saved_check is not None and end < parse_stamp(saved_check[0]):
            raise ValueError

        latest = db.execute("SELECT stamp FROM samples ORDER BY stamp DESC LIMIT 1").fetchone()
        if latest is not None and parse_stamp(latest[0]) > end:
            raise ValueError
        saved_sample = db.execute("SELECT value FROM meta WHERE key='coverage_last_sample_at'").fetchone()
        previous_sample = parse_stamp(saved_sample[0]) if saved_sample is not None else None
        if previous_sample is not None:
            if db.execute("SELECT 1 FROM samples WHERE stamp=?", (fixed(previous_sample),)).fetchone() is None:
                raise ValueError
            stamps = [parse_stamp(row[0]) for row in db.execute(
                "SELECT stamp FROM samples WHERE stamp>? ORDER BY stamp", (fixed(previous_sample),))]
        else:
            stamps = [parse_stamp(row[0])
                      for row in db.execute("SELECT stamp FROM samples ORDER BY stamp")]
        if start is None:
            first = db.execute("SELECT stamp FROM samples ORDER BY stamp LIMIT 1").fetchone()
            if first is None:
                raise ValueError
            start = parse_stamp(first[0])
            db.execute("INSERT INTO meta VALUES ('coverage_since', ?)", (fixed(start),))
        elif saved_start is None:
            db.execute("INSERT INTO meta VALUES ('coverage_since', ?)", (fixed(start),))
        if start >= end or (previous_sample is None and stamps and start > stamps[0]):
            raise ValueError

        gap = timedelta(seconds=max_gap_seconds)
        previous = previous_sample or start
        latest_gap_event = db.execute(
            "SELECT kind FROM events WHERE url=? AND kind IN ('coverage_missing', 'coverage_resumed') "
            "ORDER BY stamp DESC, id DESC LIMIT 1", (SCOPE,)).fetchone()
        gap_open = latest_gap_event == ("coverage_missing",)
        for index, current in enumerate(stamps):
            threshold = previous + gap
            if current > threshold:
                if not gap_open:
                    add_event(db, location_id, "coverage_missing", threshold, created)
                add_event(db, location_id, "coverage_resumed", current, created)
                gap_open = False
            elif (index == 0 and saved_check is not None
                  and parse_stamp(saved_check[0]) > threshold
                  and current + gap >= parse_stamp(saved_check[0])
                  and gap_open):
                # A sample collected on time can be ingested after a gap alert.
                # Close that alert only when the late sample would have covered
                # the previously checked instant. An older sample cannot prove
                # that the monitor had recovered then.
                key = event_id(location_id, "coverage_missing", fixed(threshold))
                saved = db.execute("SELECT url, kind, stamp FROM events WHERE id=?", (key,)).fetchone()
                if saved != (SCOPE, "coverage_missing", fixed(threshold)):
                    raise ValueError
                resumed_at = threshold + timedelta(microseconds=1)
                add_event(db, location_id, "coverage_resumed", resumed_at, created)
                gap_open = False
            previous = current
        if end - previous > gap and not gap_open:
            add_event(db, location_id, "coverage_missing", previous + gap, created)
            gap_open = True

        if stamps:
            sample_value = fixed(stamps[-1])
            if saved_sample is None:
                db.execute("INSERT INTO meta VALUES ('coverage_last_sample_at', ?)", (sample_value,))
            else:
                db.execute("UPDATE meta SET value=? WHERE key='coverage_last_sample_at'", (sample_value,))

        value = fixed(end)
        if saved_check is None:
            db.execute("INSERT INTO meta VALUES ('coverage_last_checked_at', ?)", (value,))
        else:
            db.execute("UPDATE meta SET value=? WHERE key='coverage_last_checked_at'", (value,))
    return created


class PrivateParser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, "Invalid coverage request. See --help.\n")


def main(argv=None):
    parser = PrivateParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("journal")
    parser.add_argument("--max-gap-seconds", required=True, type=int)
    parser.add_argument("--as-of", required=True)
    parser.add_argument("--since")
    args = parser.parse_args(argv)
    # Validate public arguments before SQLite can create a new private file.
    if args.max_gap_seconds <= 0:
        raise ValueError
    end = parse_stamp(args.as_of)
    if args.since:
        if parse_stamp(args.since) >= end:
            raise ValueError

    path = Path(args.journal)
    private_path(path)
    db = sqlite3.connect(path.resolve().as_uri() + "?mode=rwc", uri=True)
    try:
        print(json.dumps(record(db, args.max_gap_seconds, args.as_of, args.since)))
    finally:
        db.close()
    return 0


if __name__ == "__main__":
    os.umask(0o077)
    try:
        sys.exit(main())
    except (ValueError, KeyError, TypeError, OSError, OverflowError, RecursionError, sqlite3.Error):
        print("Invalid coverage window or unavailable private journal.", file=sys.stderr)
        sys.exit(2)
