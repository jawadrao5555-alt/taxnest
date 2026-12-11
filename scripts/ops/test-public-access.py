import runpy
import unittest
from pathlib import Path
from subprocess import CompletedProcess
from unittest.mock import patch

check = runpy.run_path(str(Path(__file__).with_name("check-public-access.py")))["check"]


class ProbeTest(unittest.TestCase):
    @patch("subprocess.run")
    def test_status_timeout_and_redirect(self, run):
        for code, status, target, expected, ok in [
            (0, 200, "", 200, True), (28, 200, "", 200, False),
            (0, 503, "", 200, False), (60, 0, "", 200, False),
            (0, 308, "https://taxnest.pk/", 308, True),
            (0, 308, "https://other.invalid/?secret", 308, False),
        ]:
            run.return_value = CompletedProcess([], code, f"{status} 1 2 3 {target}")
            row = check(("https://example.invalid/", expected))
            self.assertEqual(row["ok"], ok)
            self.assertNotIn("secret", str(row))


if __name__ == "__main__":
    unittest.main()
