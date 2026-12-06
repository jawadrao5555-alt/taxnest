"""Exercise the disposable rehearsal only. Mutations precede checksums and encryption."""
from pathlib import Path
import subprocess
import unittest

SCRIPT = Path(__file__).with_name("local-encrypted-backup-rehearsal.sh")


class RestoreTest(unittest.TestCase):
    def run_fixture(self, old=None, new=None):
        script = SCRIPT.read_text()
        if old:
            self.assertIn(old, script)
            script = script.replace(old, new, 1)
        return subprocess.run(["bash", "-s", "--", "--local-synthetic", "--execute"],
                              input=script, text=True, capture_output=True, timeout=60)

    def test_valid(self):
        result = self.run_fixture()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("tamper=detected", result.stdout)
        self.assertRegex(result.stdout, r"synthetic_restore_ms=[0-9]+")

    def test_rejects_inconsistent_authenticated_payloads(self):
        for old, new, reason in [
            ("environment=local-synthetic-only", "environment=other", "unexpected synthetic migration"),
            ('"amount_minor":101', '"amount_minor":999,"amount_minor":101', "Unexpected synthetic record fields"),
            ('"tenant":"green"', '"tenant":"blue"', "Synthetic tenant reconciliation failed"),
            ('"tenant":"green"', '"tenant":"green","extra":true', "Unexpected synthetic record fields"),
        ]:
            with self.subTest(change=new):
                result = self.run_fixture(old, new)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(reason, result.stderr)
                self.assertNotIn("PASS:", result.stdout)


if __name__ == "__main__":
    unittest.main()
