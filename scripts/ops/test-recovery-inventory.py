"""Offline tests for the sanitized recovery inventory validator."""

from pathlib import Path
import io
import runpy
from unittest.mock import patch
import hashlib
import os
import subprocess
import sys
import unittest
from datetime import datetime, timedelta, timezone


SCRIPT = Path(__file__).with_name("verify-recovery-inventory.py")
SCOPES = (
    "application_config",
    "database",
    "release",
    "tls_config",
    "uploads",
    "web_config",
)


def captured_at(hours_ago: int = 1) -> str:
    value = datetime.now(timezone.utc) - timedelta(hours=hours_ago)
    return value.strftime("%Y-%m-%dT%H:%M:%SZ")


def fixture(recovery_set: str = "daily-20261207", captured: str | None = None) -> list[str]:
    captured = captured or captured_at()
    rows = []
    for index, scope in enumerate(SCOPES, 1):
        digest = f"{index:064x}"
        for location in ("source", "offsite"):
            rows.append(
                f"{recovery_set}\t{captured}\t{scope}\t{location}\t{index}\t{digest}\t{scope}.archive"
            )
    return rows


class InventoryTest(unittest.TestCase):
    def run_inventory(
        self, rows: list[str], max_age_hours: int = 24
    ) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["python3", str(SCRIPT), "--max-age-hours", str(max_age_hours)],
            input="\n".join(rows) + "\n",
            text=True,
            capture_output=True,
            timeout=10,
        )

    def test_file_and_stdin_consume_inventory_incrementally(self):
        class Inventory(io.StringIO):
            def reconfigure(self, **kwargs):
                pass

            def readlines(self, *args, **kwargs):
                raise AssertionError("Do not buffer the complete inventory")

        main = runpy.run_path(str(SCRIPT))["main"]
        for path in ([], ["inventory.tsv"]):
            stream = Inventory("\n".join(fixture()))
            with self.subTest(path=path), patch.object(sys, "argv", ["verify", "--max-age-hours", "24", *path]), \
                    patch.object(sys, "stdin", stream), patch("builtins.open", return_value=stream), \
                    patch.object(sys, "stdout", new_callable=io.StringIO) as output:
                self.assertEqual(main(), 0)
                self.assertIn("covers 6 scopes", output.getvalue())

    def test_stdin_uses_strict_utf8_and_the_same_record_boundaries_as_files(self):
        valid = ("\r\n".join(fixture()) + "\r\n").encode()
        for prefix, error in (
            (b"# private-\xff\n", b"cannot read inventory as UTF-8"),
            (b"# comment\rprivate-invalid-record\r\n", b"expected seven"),
            ("# محفوظ\r\n".encode(), None),
        ):
            with self.subTest(error=error):
                result = subprocess.run(
                    ["python3", str(SCRIPT), "--max-age-hours", "24"],
                    input=prefix + valid,
                    env={**os.environ, "PYTHONIOENCODING": "latin-1"},
                    capture_output=True,
                    timeout=10,
                )
                self.assertEqual(result.returncode, 1 if error else 0, result.stderr)
                self.assertNotIn(b"private", result.stderr + result.stdout)
                if error:
                    self.assertIn(error, result.stderr)
                    self.assertNotIn(b"PASS", result.stdout)

    def test_empty_content_digest_cannot_certify_positive_sizes(self):
        for indexes in ((0,), (1,), (0, 1)):
            with self.subTest(indexes=indexes):
                rows = fixture()
                for index in indexes:
                    fields = rows[index].split("\t")
                    fields[5] = hashlib.sha256(b"").hexdigest()
                    fields[6] = "private-marker.archive"
                    rows[index] = "\t".join(fields)
                result = self.run_inventory(rows)
                self.assertEqual(result.returncode, 1)
                self.assertIn("empty content", result.stderr)
                self.assertNotIn("private-marker", result.stderr)
                self.assertEqual(result.stdout, "")

    def test_digest_has_one_size_even_across_different_names(self):
        rows = [row.split("\t") for row in fixture()]
        for row in rows[2:4]:
            row[5] = rows[0][5]
        for ordered in (rows, rows[::-1]):
            with self.subTest(first=ordered[0][2]):
                result = self.run_inventory(["\t".join(row) for row in ordered])
                self.assertEqual(result.returncode, 1)
                self.assertIn("conflicting sizes", result.stderr)
                self.assertNotIn(rows[0][5], result.stderr)
                self.assertNotIn(".archive", result.stderr)
        for row in rows[2:4]:
            row[4] = rows[0][4]
        result = self.run_inventory(["\t".join(row) for row in rows])
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_accepts_complete_matching_inventory(self):
        result = self.run_inventory(fixture())
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("coherent recovery set daily-20261207 covers 6 scopes", result.stdout)
        self.assertIn("age_minutes=", result.stdout)

    def test_one_member_cannot_have_conflicting_metadata_within_a_location(self):
        for location in ("source", "offsite"):
            for changed in (4, 5):
                with self.subTest(location=location, changed=changed):
                    rows = [row.split("\t") for row in fixture()]
                    for target, original in zip(rows[2:4], rows[:2]):
                        # Keep source/offsite parity within each scope.
                        other = 5 if changed == 4 else 4
                        target[other] = original[other]
                        if target[3] == location:
                            target[6] = original[6]
                    result = self.run_inventory(["\t".join(row) for row in rows])
                    self.assertNotEqual(result.returncode, 0)
                    self.assertIn("conflicting member metadata", result.stderr)
                    self.assertNotIn(".archive", result.stderr)

    def test_consistent_shared_archive_and_independent_location_names_are_valid(self):
        rows = [row.split("\t") for row in fixture()]
        for target, original in zip(rows[2:4], rows[:2]):
            target[4:] = original[4:]
        # The offsite store may use a name that denotes different bytes at source.
        rows[5][6] = rows[0][6]
        rows[1][6] = rows[3][6] = "shared-offsite.archive"
        result = self.run_inventory(["\t".join(row) for row in rows])
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_rejects_dot_aliases_before_member_comparison(self):
        for alias in ("./application_config.archive", "folder/./one", "folder/.", "."):
            with self.subTest(alias=alias):
                rows = fixture()
                rows[2] = rows[2].replace("database.archive", alias)
                result = self.run_inventory(rows)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("unsafe inventory name", result.stderr)

    def test_invalid_fields_do_not_echo_private_values(self):
        for index in (2, 3, 6):
            with self.subTest(index=index):
                rows = fixture()
                fields = rows[0].split("\t")
                fields[index] = "/private-example"
                rows[0] = "\t".join(fields)
                result = self.run_inventory(rows)
                self.assertNotEqual(result.returncode, 0)
                self.assertNotIn("private-example", result.stderr + result.stdout)

    def test_windows_line_endings_preserve_archive_identity(self):
        result = self.run_inventory([row + "\r" for row in fixture()])
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_member_cannot_be_both_file_and_directory_in_one_location(self):
        for reverse in (False, True):
            for location in ('source', 'offsite'):
                with self.subTest(reverse=reverse, location=location):
                    rows = [line.split('\t') for line in fixture()]
                    index = 0 if location == 'source' else 1
                    names = ['private-example', 'private-example/sub/file']
                    if reverse:
                        names.reverse()
                    rows[index][6], rows[index + 2][6] = names
                    result = self.run_inventory(['\t'.join(row) for row in rows])
                    self.assertNotEqual(result.returncode, 0)
                    self.assertIn('file and directory', result.stderr)
                    self.assertNotIn('private-example', result.stderr)

    def test_independent_locations_and_common_directories_are_valid(self):
        rows = [line.split('\t') for line in fixture()]
        rows[0][6], rows[2][6], rows[1][6] = 'same/a', 'same/b', 'same'
        result = self.run_inventory(['\t'.join(row) for row in rows])
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_unreadable_inventory_does_not_print_its_path(self):
        result = subprocess.run(
            ['python3', str(SCRIPT), '--max-age-hours', '24', str(SCRIPT / 'private-example')],
            text=True, capture_output=True, timeout=10,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('private-example', result.stderr)
        self.assertIn('cannot read inventory', result.stderr)

    def test_requires_both_copies_of_every_scope(self):
        for scope in SCOPES:
            with self.subTest(scope=scope):
                rows = [
                    row
                    for row in fixture()
                    if row.split("\t")[2:4] != [scope, "offsite"]
                ]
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
            (0, lambda row: "\t".join(row.split("\t")[:5] + ["A" * 64] + row.split("\t")[6:]), "invalid sha256"),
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
                self.assertIn("expected seven tab-separated fields", result.stderr)

    def test_rejects_mixed_recovery_sets_and_capture_times(self):
        rows = fixture()
        rows[4] = rows[4].replace("daily-20261207", "daily-20261205", 1)
        result = self.run_inventory(rows)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("mixed recovery set identifiers", result.stderr)

        rows = fixture()
        second_time = captured_at(2)
        fields = rows[4].split("\t")
        fields[1] = second_time
        rows[4] = "\t".join(fields)
        result = self.run_inventory(rows)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("mixed recovery capture times", result.stderr)

    def test_rejects_stale_future_or_unidentified_sets(self):
        result = self.run_inventory(fixture(captured=captured_at(48)), max_age_hours=24)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("older than the allowed 24 hours", result.stderr)

        future = (datetime.now(timezone.utc) + timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M:%SZ")
        result = self.run_inventory(fixture(captured=future))
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("capture time is in the future", result.stderr)

        result = self.run_inventory(fixture(recovery_set="../daily"))
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("invalid recovery set identifier", result.stderr)

        noncanonical = fixture()
        fields = noncanonical[0].split("\t")
        fields[1] = "2026-12-07T1:02:03Z"
        noncanonical[0] = "\t".join(fields)
        result = self.run_inventory(noncanonical)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("must be canonical UTC", result.stderr)

    def test_byte_count_is_bounded_and_leading_zeros_are_numeric(self):
        for size, expected in (
            ("18446744073709551615", None),
            ("00018446744073709551615", None),
            ("0" * 5000 + "1", None),
            ("18446744073709551616", "byte count exceeds the unsigned 64-bit range"),
            ("9" * 5000, "byte count exceeds the unsigned 64-bit range"),
            ("0" * 5000, "recovery member is empty"),
        ):
            with self.subTest(label=size[-24:], digits=len(size)):
                rows = fixture()
                rows[:2] = [row.replace("\t1\t", f"\t{size}\t", 1) for row in rows[:2]]
                result = self.run_inventory(rows)
                self.assertEqual(result.returncode, 1 if expected else 0, result.stderr)
                if expected:
                    self.assertIn(expected, result.stderr)
                    self.assertNotIn("PASS", result.stdout)
                    self.assertNotIn(size, result.stderr)

    def test_rejects_ambiguous_policy_and_bad_arguments_without_echo(self):
        data = "\n".join(fixture(captured=captured_at(48))) + "\n"
        for args in (
            ["--max-age-hours", "24", "--max-age-hours=72"],
            ["--max-age-hours=72", "--max-age-hours", "24"],
            ["--max-age-hours", "private-age"],
            ["--max-age-hours", "72", "file", "private-extra-path"],
        ):
            with self.subTest(args=args):
                result = subprocess.run(
                    [sys.executable, str(SCRIPT), *args], input=data, text=True,
                    capture_output=True, timeout=10,
                )
                self.assertEqual(result.returncode, 2)
                self.assertIn("--max-age-hours", result.stderr)
                self.assertNotIn("private", result.stderr + result.stdout)
                self.assertNotIn("PASS", result.stdout)

    def test_explicit_empty_path_never_falls_back_to_stdin(self):
        result = subprocess.run(
            [sys.executable, str(SCRIPT), "--max-age-hours=24", ""],
            input="\n".join(fixture()) + "\n", text=True, capture_output=True, timeout=10,
        )
        self.assertEqual(result.returncode, 1)
        self.assertNotIn("PASS", result.stdout)

    def test_requires_an_explicit_positive_age_policy(self):
        rows = fixture()
        result = subprocess.run(
            ["python3", str(SCRIPT)],
            input="\n".join(rows) + "\n",
            text=True,
            capture_output=True,
            timeout=10,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("--max-age-hours", result.stderr)

        result = self.run_inventory(rows, max_age_hours=0)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("max age hours must be between", result.stderr)


if __name__ == "__main__":
    unittest.main()
