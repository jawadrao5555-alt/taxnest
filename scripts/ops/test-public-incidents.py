import concurrent.futures
from datetime import datetime
import json
from pathlib import Path
import runpy
import sqlite3
import subprocess
import sys
import tempfile
import unittest

script = Path(__file__).with_name("record-public-incidents.py")
batch = runpy.run_path(str(script.with_name("test-public-summary.py")))["batch"]


def observed(i, *failed):
    row = batch(i)
    for index in failed:
        row["checks"][index].update(ok=False, curl_exit=28)
    row["ignored"] = "PRIVATE_SENTINEL"
    return row


class JournalTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.path = Path(tmp.name) / "journal.db"

    def invoke(self, *rows, code=0):
        result = subprocess.run([sys.executable, str(script), str(self.path)], text=True,
                                input="".join(json.dumps(x)+"\n" for x in rows), capture_output=True)
        self.assertEqual(result.returncode, code, result.stderr)
        self.assertNotIn("PRIVATE_SENTINEL", result.stdout + result.stderr)
        if code:
            self.assertFalse(result.stdout)
            return
        return json.loads(result.stdout)

    def test_existing_journal_cannot_silently_replace_its_identity(self):
        self.invoke(observed(1, 0))
        with sqlite3.connect(self.path) as db:
            db.execute("DELETE FROM meta WHERE key='location_id'")
        self.invoke(observed(2), code=2)
        with sqlite3.connect(self.path) as db:
            self.assertEqual(db.execute("SELECT kind FROM events").fetchall(), [("failed",)])
            self.assertIsNone(db.execute("SELECT value FROM meta WHERE key='location_id'").fetchone())

    def test_restart_replay_and_independent_recovery(self):
        rows = [observed(1, 0), observed(2, 0, 1), observed(9, 1)]
        events = self.invoke(*rows)
        self.assertEqual([x["kind"] for x in events], ["failed", "failed", "recovered"])
        self.assertEqual(events[0]["url"], events[2]["url"])
        self.assertEqual(self.invoke(*rows), [])
        self.assertEqual(self.invoke(observed(10))[0]["kind"], "recovered")
        self.assertNotIn(b"PRIVATE_SENTINEL", self.path.read_bytes())
        self.assertEqual(self.path.stat().st_mode & 0o077, 0)

    def test_invalid_history_rolls_back_whole_batch(self):
        self.invoke(observed(2))
        self.invoke(observed(3, 0), observed(2, 0), code=2)
        self.invoke(observed(1), code=2)
        self.invoke({}, code=2)
        self.assertEqual(len(self.invoke(observed(3, 0))), 1)

    def test_concurrent_replay_is_durable(self):
        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            results = list(pool.map(self.invoke, [observed(1, 0)]*2))
        self.assertEqual(sum(map(len, results)), 1)
        db = sqlite3.connect(self.path)
        try:
            self.assertEqual(db.execute("SELECT count(*) FROM events").fetchone(), (1,))
        finally:
            db.close()

    def test_event_ids_are_scoped_to_private_journal(self):
        first = self.invoke(observed(1, 0))[0]
        second_path = self.path.with_name("location-b.db")
        first_path = self.path
        self.path = second_path
        try:
            second = self.invoke(observed(1, 0))[0]
        finally:
            self.path = first_path
        self.assertNotEqual(first["id"], second["id"])

    def test_existing_two_table_journal_gains_identity_without_losing_history(self):
        row = observed(1, 0)
        stamp = datetime.fromisoformat(row["utc"]).isoformat(timespec="microseconds")
        states = {item["url"]: item["ok"] for item in row["checks"]}
        db = sqlite3.connect(self.path)
        try:
            db.execute("CREATE TABLE samples(stamp TEXT PRIMARY KEY, states TEXT NOT NULL)")
            db.execute("CREATE TABLE events(id TEXT PRIMARY KEY, url TEXT NOT NULL, "
                       "kind TEXT NOT NULL, stamp TEXT NOT NULL)")
            db.execute("INSERT INTO samples VALUES (?,?)", (stamp, json.dumps(states, sort_keys=True)))
            db.execute("INSERT INTO events VALUES ('legacy', ?, 'failed', ?)",
                       (row["checks"][0]["url"], stamp))
            db.commit()
        finally:
            db.close()
        self.path.chmod(0o600)

        self.assertEqual(self.invoke(observed(2))[0]["kind"], "recovered")
        db = sqlite3.connect(self.path)
        try:
            self.assertEqual(db.execute("SELECT count(*) FROM events").fetchone(), (2,))
            location = db.execute("SELECT value FROM meta WHERE key='location_id'").fetchone()[0]
            self.assertEqual(len(location), 32)
        finally:
            db.close()

    def test_duplicate_status_cannot_create_a_false_recovery(self):
        self.invoke(observed(1, 0))
        line = json.dumps(observed(2)).replace('"ok": true', '"ok": false, "ok": true', 1)
        result = subprocess.run([sys.executable, str(script), str(self.path)], text=True,
                                input=line, capture_output=True)
        self.assertEqual(result.returncode, 2)
        self.assertEqual(self.invoke(observed(2))[0]["kind"], "recovered")

    def test_unrelated_database_is_untouched(self):
        db = sqlite3.connect(self.path)
        try:
            db.execute("CREATE TABLE unrelated(value TEXT)")
            self.path.chmod(0o600)
            self.invoke(observed(1), code=2)
            self.assertEqual(db.execute("SELECT name FROM sqlite_master").fetchall(), [("unrelated",)])
        finally:
            db.close()

    def test_reject_shared_file(self):
        self.path.touch()
        self.path.chmod(0o644)
        self.invoke(observed(1), code=2)


if __name__ == "__main__":
    unittest.main()
