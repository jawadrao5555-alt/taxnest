import json
from pathlib import Path
import runpy
import sqlite3
import subprocess
import sys
import tempfile
import unittest


script = Path(__file__).with_name("record-public-coverage.py")
record_script = script.with_name("record-public-incidents.py")
outbox_script = script.with_name("public-alert-outbox.py")
observed = runpy.run_path(str(script.with_name("test-public-incidents.py")))["observed"]


class CoverageIncidentTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.journal = Path(tmp.name) / "journal.db"
        self.outbox = Path(tmp.name) / "outbox.db"

    def coverage(self, as_of, since=None, limit=60, code=0):
        command = [sys.executable, str(script), str(self.journal),
                   "--max-gap-seconds", str(limit), "--as-of", as_of]
        if since:
            command += ["--since", since]
        result = subprocess.run(command, text=True, capture_output=True)
        self.assertEqual(result.returncode, code, result.stderr)
        if code:
            self.assertFalse(result.stdout)
            return None
        return json.loads(result.stdout)

    def observe(self, row):
        result = subprocess.run([sys.executable, str(record_script), str(self.journal)], text=True,
                                input=json.dumps(row)+"\n", capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return json.loads(result.stdout)

    def test_missing_identity_cannot_reissue_an_outstanding_gap(self):
        end = "2026-12-05T00:03:00+00:00"
        self.observe(observed(1))
        original = self.coverage(end)
        self.assertEqual(len(original), 1)
        with sqlite3.connect(self.journal) as db:
            db.execute("DELETE FROM meta WHERE key='location_id'")
        self.coverage(end, code=2)
        with sqlite3.connect(self.journal) as db:
            self.assertEqual(db.execute("SELECT id FROM events").fetchall(), [(original[0]["id"],)])
            self.assertIsNone(db.execute("SELECT value FROM meta WHERE key='location_id'").fetchone())

    def test_empty_window_alerts_once_then_records_first_recovery(self):
        self.assertEqual(self.coverage("2026-12-05T00:01:00+00:00",
                                       since="2026-12-05T00:00:00+00:00"), [])
        missing = self.coverage("2026-12-05T00:02:00+00:00",
                                since="2026-12-05T00:00:00+00:00")
        self.assertEqual([(x["kind"], x["utc"]) for x in missing],
                         [("coverage_missing", "2026-12-05T00:01:00.000000+00:00")])
        self.assertEqual(self.coverage("2026-12-05T00:02:00+00:00"), [])
        self.assertEqual(self.observe(observed(3)), [])
        resumed = self.coverage("2026-12-05T00:03:30+00:00")
        self.assertEqual([(x["kind"], x["utc"]) for x in resumed],
                         [("coverage_resumed", "2026-12-05T00:03:00.000000+00:00")])
        self.assertEqual(self.journal.stat().st_mode & 0o077, 0)

    def test_delayed_on_time_sample_closes_an_already_reported_gap(self):
        self.observe(observed(1))
        missing = self.coverage("2026-12-05T00:02:10+00:00")
        self.assertEqual([event["kind"] for event in missing], ["coverage_missing"])
        self.observe(observed(2))

        resumed = self.coverage("2026-12-05T00:02:15+00:00")
        self.assertEqual([event["kind"] for event in resumed], ["coverage_resumed"])
        self.assertGreater(resumed[0]["utc"], missing[0]["utc"])
        self.assertEqual(self.coverage("2026-12-05T00:02:20+00:00"), [])

    def test_stale_late_sample_cannot_falsely_clear_or_duplicate_an_outage(self):
        self.observe(observed(1))
        missing = self.coverage("2026-12-05T00:02:10+00:00")
        self.assertEqual([event["kind"] for event in missing], ["coverage_missing"])

        stale = observed(2)
        stale["utc"] = "2026-12-05T00:01:01+00:00"
        self.observe(stale)
        self.assertEqual(self.coverage("2026-12-05T00:02:15+00:00"), [])
        self.assertEqual(self.coverage("2026-12-05T00:02:20+00:00"), [])

        self.observe(observed(3))
        resumed = self.coverage("2026-12-05T00:03:30+00:00")
        self.assertEqual([event["kind"] for event in resumed], ["coverage_resumed"])
        db = sqlite3.connect(self.journal)
        try:
            self.assertEqual(db.execute(
                "SELECT kind FROM events WHERE url='monitoring://public-access-evidence' "
                "ORDER BY stamp").fetchall(),
                [("coverage_missing",), ("coverage_resumed",)])
        finally:
            db.close()

    def test_internal_gap_and_current_silence_are_reconstructed_once(self):
        self.observe(observed(1))
        self.observe(observed(4))
        events = self.coverage("2026-12-05T00:06:00+00:00")
        self.assertEqual([(x["kind"], x["utc"]) for x in events], [
            ("coverage_missing", "2026-12-05T00:02:00.000000+00:00"),
            ("coverage_resumed", "2026-12-05T00:04:00.000000+00:00"),
            ("coverage_missing", "2026-12-05T00:05:00.000000+00:00"),
        ])
        self.assertEqual(self.coverage("2026-12-05T00:07:00+00:00"), [])

        pending = subprocess.run([sys.executable, str(outbox_script), "pending", str(self.journal),
                                  str(self.outbox), "owner-primary"], text=True,
                                 capture_output=True)
        self.assertEqual(pending.returncode, 0, pending.stderr)
        self.assertEqual([x["kind"] for x in json.loads(pending.stdout)],
                         ["coverage_missing", "coverage_resumed", "coverage_missing"])

        self.observe(observed(8))
        resumed = self.coverage("2026-12-05T00:08:30+00:00")
        self.assertEqual([(x["kind"], x["utc"]) for x in resumed],
                         [("coverage_resumed", "2026-12-05T00:08:00.000000+00:00")])
        db = sqlite3.connect(self.journal)
        try:
            self.assertEqual(db.execute(
                "SELECT value FROM meta WHERE key='coverage_last_sample_at'").fetchone(),
                ("2026-12-05T00:08:00.000000+00:00",))
        finally:
            db.close()

    def test_policy_changes_and_backwards_time_fail_closed(self):
        self.coverage("2026-12-05T00:01:00+00:00",
                      since="2026-12-05T00:00:00+00:00")
        self.coverage("2026-12-05T00:02:00+00:00", limit=90, code=2)
        self.coverage("2026-12-04T23:59:00+00:00", code=2)
        self.coverage("2026-12-05T00:02:00", code=2)
        db = sqlite3.connect(self.journal)
        try:
            self.assertEqual(db.execute("SELECT value FROM meta WHERE key='coverage_max_gap_seconds'").fetchone(),
                             ("60",))
        finally:
            db.close()

    def test_invalid_initial_window_does_not_create_or_mutate_state(self):
        self.coverage("2026-12-05T00:00:00+00:00",
                      since="2026-12-05T00:00:00+00:00", code=2)
        self.assertFalse(self.journal.exists())

        event = self.coverage("2026-12-05T00:02:00+00:00",
                              since="2026-12-05T00:00:00+00:00")[0]
        db = sqlite3.connect(self.journal)
        try:
            db.execute("UPDATE events SET kind='corrupt' WHERE id=?", (event["id"],))
            db.commit()
        finally:
            db.close()
        self.coverage("2026-12-05T00:02:00+00:00", code=2)

    def test_unrelated_and_shared_journals_are_untouched(self):
        db = sqlite3.connect(self.journal)
        try:
            db.execute("CREATE TABLE unrelated(value TEXT)")
            db.commit()
        finally:
            db.close()
        self.journal.chmod(0o600)
        self.coverage("2026-12-05T00:02:00+00:00",
                      since="2026-12-05T00:00:00+00:00", code=2)
        db = sqlite3.connect(self.journal)
        try:
            self.assertEqual(db.execute(
                "SELECT name FROM sqlite_master WHERE type='table'").fetchall(), [("unrelated",)])
        finally:
            db.close()
        self.journal.unlink()
        self.journal.touch(mode=0o644)
        self.coverage("2026-12-05T00:02:00+00:00",
                      since="2026-12-05T00:00:00+00:00", code=2)


if __name__ == "__main__":
    unittest.main()
