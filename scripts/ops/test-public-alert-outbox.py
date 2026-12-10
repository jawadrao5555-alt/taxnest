import json
from pathlib import Path
import runpy
import sqlite3
import subprocess
import sys
import tempfile
import unittest


script = Path(__file__).with_name("public-alert-outbox.py")
record_script = script.with_name("record-public-incidents.py")
fixtures = runpy.run_path(str(script.with_name("test-public-incidents.py")))
observed = fixtures["observed"]


class OutboxTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.journal = Path(tmp.name) / "journal.db"
        self.outbox = Path(tmp.name) / "outbox.db"

    def record(self, *rows):
        result = subprocess.run([sys.executable, str(record_script), str(self.journal)], text=True,
                                input="".join(json.dumps(row)+"\n" for row in rows),
                                capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return json.loads(result.stdout)

    def invoke(self, command, *extra, destination="owner-primary", receipt=None, code=0):
        result = subprocess.run([sys.executable, str(script), command, str(self.journal),
                                 str(self.outbox), destination, *extra], text=True,
                                input=receipt, capture_output=True)
        self.assertEqual(result.returncode, code, result.stderr)
        if code:
            self.assertFalse(result.stdout)
            return None, result
        return json.loads(result.stdout), result

    def test_summary_is_private_read_only_and_tracks_remaining_delivery_backlog(self):
        first = self.record(observed(1, 0))[0]
        second = self.record(observed(2))[0]
        self.invoke("summary", code=2)
        self.assertFalse(self.outbox.exists())
        self.invoke("pending")
        before = self.outbox.read_bytes()
        self.assertEqual(self.invoke("summary")[0], {
            "pending": 2, "oldest_pending_utc": first["utc"],
            "by_kind": {"failed": 1, "recovered": 1},
        })
        self.invoke("summary", destination="another-destination", code=2)
        self.assertEqual(before, self.outbox.read_bytes())
        self.invoke("ack", first["id"], receipt="private-a")
        self.assertEqual(self.invoke("summary")[0], {
            "pending": 1, "oldest_pending_utc": second["utc"], "by_kind": {"recovered": 1},
        })
        self.invoke("ack", second["id"], receipt="private-b")
        self.assertEqual(self.invoke("summary")[0], {
            "pending": 0, "oldest_pending_utc": None, "by_kind": {},
        })

    def test_summary_rejects_damaged_receipts(self):
        event = self.record(observed(1, 0))[0]
        self.invoke("ack", event["id"], receipt="private-a")
        db = sqlite3.connect(self.outbox)
        try:
            with db:
                db.execute("UPDATE receipts SET receipt_sha256='bad'")
        finally:
            db.close()
        self.invoke("summary", code=2)

    def test_pending_survives_restart_and_ack_is_idempotent(self):
        event = self.record(observed(1, 0))[0]
        rows, _ = self.invoke("pending")
        self.assertEqual(rows, [event])
        saved, result = self.invoke("ack", event["id"], receipt="PRIVATE_PROVIDER_RECEIPT")
        self.assertEqual(saved, {"event_id": event["id"], "recorded": True})
        self.assertNotIn("PRIVATE_PROVIDER_RECEIPT", result.stdout + result.stderr)
        saved, _ = self.invoke("ack", event["id"], receipt="PRIVATE_PROVIDER_RECEIPT")
        self.assertFalse(saved["recorded"])
        self.assertEqual(self.invoke("pending")[0], [])
        self.assertEqual(self.outbox.stat().st_mode & 0o077, 0)
        self.assertNotIn(b"PRIVATE_PROVIDER_RECEIPT", self.outbox.read_bytes())

    def test_destination_and_receipt_conflicts_fail_closed(self):
        event = self.record(observed(1, 0))[0]
        self.invoke("ack", event["id"], receipt="receipt-a")
        self.invoke("ack", event["id"], receipt="receipt-b", code=2)
        self.invoke("pending", destination="another-destination", code=2)
        self.invoke("ack", "0" * 64, receipt="receipt-a", code=2)

    def test_missing_destination_cannot_reassign_existing_receipts(self):
        event = self.record(observed(1, 0))[0]
        self.invoke("ack", event["id"], receipt="receipt-a")
        db = sqlite3.connect(self.outbox)
        try:
            original = db.execute("SELECT * FROM receipts").fetchall()
            db.execute("DELETE FROM meta WHERE key='destination_sha256'")
            db.commit()
            for destination in ("another-destination", "owner-primary"):
                self.invoke("pending", destination=destination, code=2)
                self.invoke("ack", event["id"], receipt="receipt-a", destination=destination, code=2)
            self.assertEqual(db.execute("SELECT * FROM receipts").fetchall(), original)
            self.assertEqual(db.execute("SELECT * FROM meta").fetchall(), [])
        finally:
            db.close()

    def test_blank_receipts_cannot_suppress_pending_alert(self):
        event = self.record(observed(1, 0))[0]
        for blank in ("   ", "\t\r\n", "\u2003"):
            with self.subTest(blank=repr(blank)):
                self.invoke("ack", event["id"], receipt=blank, code=2)
        self.assertEqual(self.invoke("pending")[0], [event])
        # A nonblank opaque receipt must retain its original identity.
        self.invoke("ack", event["id"], receipt=" receipt-a ")
        self.invoke("ack", event["id"], receipt="receipt-a", code=2)

    def test_invalid_ack_does_not_initialize_delivery_state(self):
        self.record(observed(1, 0))
        self.invoke("ack", "0" * 64, receipt="receipt-a", code=2)
        self.assertFalse(self.outbox.exists())
        self.invoke("ack", "0" * 64, receipt="", code=2)
        self.assertFalse(self.outbox.exists())

    def test_receipt_accepts_exactly_one_line_up_to_the_length_limit(self):
        event = self.record(observed(1, 0))[0]
        receipt = "r" * 512
        for malformed in (receipt + "r", receipt + "\nextra", receipt + "\r\nextra", "receipt\n\n"):
            with self.subTest(length=len(malformed)):
                self.invoke("ack", event["id"], receipt=malformed, code=2)
                self.assertFalse(self.outbox.exists())

        saved, _ = self.invoke("ack", event["id"], receipt=receipt + "\r\n")
        self.assertTrue(saved["recorded"])
        replay, _ = self.invoke("ack", event["id"], receipt=receipt)
        self.assertFalse(replay["recorded"])

    def test_unrelated_or_shared_databases_are_rejected(self):
        self.record(observed(1, 0))
        db = sqlite3.connect(self.outbox)
        try:
            db.execute("CREATE TABLE unrelated(value TEXT)")
            db.commit()
        finally:
            db.close()
        self.outbox.chmod(0o600)
        self.invoke("pending", code=2)
        self.outbox.unlink()
        self.outbox.touch(mode=0o644)
        self.invoke("pending", code=2)

    def test_corrupt_journal_event_cannot_escape_into_alerts_or_receipts(self):
        event = self.record(observed(1, 0))[0]
        db = sqlite3.connect(self.journal)
        try:
            db.execute("UPDATE events SET url=? WHERE id=?", ("private-marker", event["id"]))
            db.commit()
        finally:
            db.close()

        _, pending = self.invoke("pending", code=2)
        _, ack = self.invoke("ack", event["id"], receipt="receipt-a", code=2)
        self.assertNotIn("private-marker", pending.stderr + ack.stderr)
        self.assertFalse(self.outbox.exists())

    def test_corrupt_receipt_cannot_hide_a_pending_alert(self):
        event = self.record(observed(1, 0))[0]
        self.assertEqual(self.invoke("pending")[0], [event])
        db = sqlite3.connect(self.outbox)
        try:
            db.execute("INSERT INTO receipts VALUES (?,?,?)", (
                event["id"], "not-a-sha", "bad-time"))
            db.commit()
        finally:
            db.close()
        self.invoke("pending", code=2)
        self.invoke("ack", event["id"], receipt="receipt-a", code=2)

    def test_forged_event_identity_kind_or_time_is_rejected(self):
        event = self.record(observed(1, 0))[0]
        for field, value in (("id", "0" * 64), ("kind", "recovered"),
                             ("stamp", "2026-12-05T00:01:00+05:00")):
            with self.subTest(field=field):
                db = sqlite3.connect(self.journal)
                try:
                    db.execute(f"UPDATE events SET {field}=? WHERE id=?", (value, event["id"]))
                    db.commit()
                finally:
                    db.close()
                self.invoke("pending", code=2)
                self.assertFalse(self.outbox.exists())
                db = sqlite3.connect(self.journal)
                try:
                    db.execute(f"UPDATE events SET id=?, url=?, kind=?, stamp=?", (
                        event["id"], event["url"], event["kind"], event["utc"]))
                    db.commit()
                finally:
                    db.close()


if __name__ == "__main__":
    unittest.main()
