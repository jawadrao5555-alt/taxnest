"""Offline tests for the sanitized recovery inventory validator."""

from pathlib import Path
import subprocess
import unittest


SCRIPT = Path(__file__).with_name("verify-recovery-inventory.py")
SCOPES = (
    "application_config",
    "database",
    "release",
    "tls_config",
    "uploads",
    "web_config",
)


def fixture() -> list[str]:
    rows = []
    for index, scope in enumerate(SCOPES, 1):
        digest = f"{index:064x}"
        for location in ("source", "offsite"):
            rows.append(f"{scope}\t{location}\t{index}\t{digest}\t{scope}.archive")
    return rows


class InventoryTest(unittest.TestCase):
    def run_inventory(self, rows: list[str]) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["python3", str(SCRIPT)],
            input="\n".join(rows) + "\n",
            text=True,
            capture_output=True,
            timeout=10,
        )

    def test_accepts_complete_matching_inventory(self):
        result = self.run_inventory(fixture())
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("covers 6 scopes", result.stdout)

    def test_requires_both_copies_of_every_scope(self):
        for scope in SCOPES:
            with self.subTest(scope=scope):
                rows = [row for row in fixture() if not row.startswith(f"{scope}\toffsite\t")]
                result = self.run_inventory(rows)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(f"missing {scope} evidence for: offsite", result.stderr)

    def test_rejects_source_offsite_drift(self):
        rows = fixture()
        rows[1] = rows[1].replace("\t1\t", "\t2\t", 1)
        result = self.run_inventory(rows)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("source/offsite size or sha256 mismatch", result.stderr)

    def test_rejects_unsafe_or_ambiguous_records(self):
        mutations = (
            (0, lambda row: row.replace("application_config.archive", "../secret"), "unsafe inventory name"),
            (0, lambda row: row.replace("application_config.archive", "config//app"), "unsafe inventory name"),
            (0, lambda row: row.replace("\t1\t", "\t0\t", 1), "recovery member is empty"),
            (0, lambda row: "\t".join(row.split("\t")[:3] + ["A" * 64] + row.split("\t")[4:]), "invalid sha256"),
            (0, lambda row: row.replace("application_config", "mail", 1), "unknown recovery scope"),
            (1, lambda row: row.replace("\toffsite\t", "\tsource\t", 1), "duplicate application_config/source"),
        )
        for index, mutate, expected in mutations:
            with self.subTest(expected=expected):
                rows = fixture()
                rows[index] = mutate(rows[index])
                result = self.run_inventory(rows)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(expected, result.stderr)

    def test_rejects_extra_or_missing_fields(self):
        for row in (fixture()[0] + "\textra", "\t".join(fixture()[0].split("\t")[:-1])):
            with self.subTest(row=row):
                rows = fixture()
                rows[0] = row
                result = self.run_inventory(rows)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("expected five tab-separated fields", result.stderr)


if __name__ == "__main__":
    unittest.main()
