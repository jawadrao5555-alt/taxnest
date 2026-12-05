import json
import runpy
import subprocess
import sys
import unittest
from pathlib import Path

SCRIPT = Path(__file__).with_name("summarize-public-access.py")
TARGETS = runpy.run_path(str(SCRIPT))["TARGETS"]


def batch(i):
    return dict(utc=f"2026-12-05T00:{i:02d}:00+00:00",
                checks=[dict(url=url, ok=True, curl_exit=0, http=str(status),
                             seconds=dict(tls_complete="0.1", first_byte="0.2", total=str(i)))
                        for url, status in TARGETS.items()])


def run(*rows):
    return subprocess.run([sys.executable, str(SCRIPT)], text=True, capture_output=True,
                          input="".join(json.dumps(row) + "\n" for row in rows))


class SummaryTest(unittest.TestCase):
    def test_rank_and_timeout(self):
        rows = [batch(i) for i in range(1, 22)]
        rows[-1]["checks"][0].update(ok=False, curl_exit=28, seconds={})
        result = run(*reversed(rows))
        self.assertEqual(result.returncode, 1)
        first, second = json.loads(result.stdout)["checks"][:2]
        self.assertEqual(first["seconds"]["total"], {"p50": 10, "p95": 19})
        self.assertEqual((first["timeouts"], first["failures"], second["successes"]), (1, 1, 21))
        self.assertIsNone(json.loads(run(rows[-1]).stdout)["checks"][0]["seconds"]["total"])
        self.assertEqual(run(rows[0]).returncode, 0)

    def test_reject_bad_evidence_without_echo(self):
        missing, invalid, unknown = batch(1), batch(2), batch(3)
        missing["checks"].pop()
        invalid["checks"][0]["seconds"]["total"] = "NaN"
        unknown["checks"][0]["url"] = "private-marker"
        for rows in [[], [batch(1), batch(1)], [missing], [invalid], [unknown]]:
            result = run(*rows)
            self.assertEqual(result.returncode, 2)
            self.assertEqual(result.stdout, "")
            self.assertNotIn("private-marker", result.stderr)


if __name__ == "__main__":
    unittest.main()
