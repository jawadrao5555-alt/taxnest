"""Offline incident journal. One private SQLite file per probe location. Never sends."""
from datetime import datetime
import hashlib
import json
import os
from pathlib import Path
import runpy
import secrets
import sqlite3
import sys

summarize = runpy.run_path(str(Path(__file__).with_name("summarize-public-access.py")))["summarize"]


def record(db, lines):
    created = []
    with db:
        db.execute("BEGIN IMMEDIATE")
        tables = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        if tables not in (set(), {"samples", "events"}, {"samples", "events", "meta"}):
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
        last = db.execute("SELECT stamp, states FROM samples ORDER BY stamp DESC LIMIT 1").fetchone()
        previous = json.loads(last[1]) if last else {}
        count = 0
        for line in lines:
            report = summarize([line])
            # Fixed microsecond precision keeps SQLite lexical ordering chronological.
            stamp = datetime.fromisoformat(report["last"]).isoformat(timespec="microseconds")
            states = {row["url"]: row["latest_ok"] for row in report["checks"]}
            encoded = json.dumps(states, sort_keys=True)
            count += 1
            if last and stamp <= last[0]:
                if db.execute("SELECT states FROM samples WHERE stamp=?", (stamp,)).fetchone() != (encoded,):
                    raise ValueError
                continue
            db.execute("INSERT INTO samples VALUES (?,?)", (stamp, encoded))
            for url, ok in states.items():
                if previous.get(url, True) == ok:
                    continue
                kind = "recovered" if ok else "failed"
                key = hashlib.sha256(json.dumps([location_id, url, kind, stamp]).encode()).hexdigest()
                db.execute("INSERT INTO events VALUES (?,?,?,?)", (key, url, kind, stamp))
                created.append(dict(id=key, url=url, kind=kind, utc=stamp))
            previous, last = states, (stamp, encoded)
        if not count:
            raise ValueError
    return created


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("Supply one private journal path and chronological JSON lines on stdin.")
    os.umask(0o077)
    path = Path(sys.argv[1])
    try:
        if path.is_symlink() or (path.exists() and (not path.is_file() or path.stat().st_mode & 0o077)):
            raise ValueError
        db = sqlite3.connect(path.resolve().as_uri() + "?mode=rwc", uri=True)
        try:
            print(json.dumps(record(db, sys.stdin)))
        finally:
            db.close()
    except (ValueError, KeyError, TypeError, OSError, OverflowError, RecursionError, sqlite3.Error):
        print("Invalid observations or unavailable private journal. Check order and permissions.", file=sys.stderr)
        sys.exit(2)
