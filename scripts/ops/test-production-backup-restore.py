#!/usr/bin/env python3
"""Offline restore-input boundary tests; no database or archive tool is used."""

import gzip
import hashlib
import os
from pathlib import Path
import pty
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).with_name("production-backup-restore.sh")


class RestoreArchiveBindingTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name).resolve()
        self.app = self.root / "app"
        (self.app / "bootstrap").mkdir(parents=True)
        (self.app / "storage" / "backups").mkdir(parents=True)
        (self.app / "artisan").write_text("synthetic\n", encoding="utf-8")
        (self.app / "bootstrap" / "app.php").write_text("<?php // synthetic\n", encoding="utf-8")
        self.defaults = self.root / "private.cnf"
        self.defaults.write_text("[client]\n", encoding="utf-8")
        self.defaults.chmod(0o600)
        self.archive = self.root / "taxnest-fixture-20261208T000000Z.7z"
        self.archive.write_bytes(b"synthetic encrypted archive bytes\n")
        self.companion = Path(str(self.archive) + ".sha256")
        self.write_companion()

    def write_companion(self, digest=None, name=None, extra=""):
        digest = digest or hashlib.sha256(self.archive.read_bytes()).hexdigest()
        name = name or self.archive.name
        self.companion.write_text(f"{digest}  {name}\n{extra}", encoding="utf-8")

    def run_restore(self, archive=None, companion=None, include_companion=True):
        archive = archive or self.archive
        companion = companion or self.companion
        args = [
            "bash", str(SCRIPT), "restore",
            "--app-root", str(self.app),
            "--db-defaults-file", str(self.defaults),
            "--archive", str(archive),
        ]
        if include_companion:
            args.extend(["--archive-sha256", str(companion)])
        args.extend([
            "--scratch-db", "taxnest_restore_rehearsal_fixture",
            "--dry-run",
        ])
        return subprocess.run(
            args,
            text=True, capture_output=True, check=False,
        )

    def assert_rejected(self, result, fragment):
        self.assertNotEqual(result.returncode, 0, result.stdout)
        self.assertIn(fragment, result.stderr)
        self.assertNotIn("PROPOSED", result.stdout)

    def test_existing_backup_dry_run_remains_compatible(self):
        result = subprocess.run(
            [
                "bash", str(SCRIPT), "backup",
                "--app-root", str(self.app),
                "--db-defaults-file", str(self.defaults),
                "--db-name", "taxnest",
                "--dry-run",
            ],
            text=True, capture_output=True, check=False,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("PROPOSED", result.stdout)

    def test_backup_stops_before_dump_if_table_inventory_fails_or_is_empty(self):
        mock_bin = self.root / "bin"
        mock_bin.mkdir()
        for name, body in {
            "7zz": 'echo 7zAES',
            "mysqldump": 'touch "$DUMP_CALLED"',
            "mysql": 'exit "$INVENTORY_EXIT"',
        }.items():
            tool = mock_bin / name
            tool.write_text(f"#!/bin/bash\n{body}\n", encoding="utf-8")
            tool.chmod(0o700)

        dump_called = self.root / "dump-called"
        for status, expected_error in (
            ("1", "could not list database tables for taxnest_fixture"),
            ("0", "database taxnest_fixture has no visible base tables"),
        ):
            with self.subTest(inventory_exit=status):
                result = subprocess.run(
                    [
                        "bash", str(SCRIPT), "backup",
                        "--app-root", str(self.app),
                        "--db-defaults-file", str(self.defaults),
                        "--db-name", "taxnest_fixture",
                        "--execute", "--owner-approved-production-execution",
                    ],
                    env={
                        **os.environ,
                        "PATH": f"{mock_bin}:{os.environ['PATH']}",
                        "INVENTORY_EXIT": status,
                        "DUMP_CALLED": str(dump_called),
                    },
                    stdin=subprocess.DEVNULL,
                    text=True, capture_output=True, check=False,
                )
                self.assert_rejected(result, expected_error)
                self.assertFalse(dump_called.exists())

    def test_valid_exact_companion_reaches_dry_run_only_after_digest_verification(self):
        result = self.run_restore()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("archive-sha256=verified", result.stdout)
        self.assertIn("PROPOSED", result.stdout)

    def test_legacy_absolute_companion_must_match_the_exact_selected_archive(self):
        self.write_companion(name=str(self.archive))
        original = self.companion.read_bytes()
        result = self.run_restore()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("archive-sha256=verified", result.stdout)
        self.assertEqual(self.companion.read_bytes(), original)
        self.assert_rejected(self.run_restore(include_companion=False), "exact regular non-symlink companion")
        self.archive.write_bytes(b"changed bytes")
        self.assert_rejected(self.run_restore(), "SHA-256 does not match")

    def test_legacy_paths_are_never_followed_or_matched_by_basename_alone(self):
        for name in (
            str(self.app / self.archive.name),
            str(self.root) + "/app/../" + self.archive.name,
            "./" + self.archive.name,
        ):
            with self.subTest(name=name):
                self.write_companion(name=name)
                self.assert_rejected(self.run_restore(), "exact archive basename")

    def test_missing_companion_is_rejected(self):
        self.assert_rejected(self.run_restore(include_companion=False), "exact regular non-symlink companion")

    def test_nonmatching_companion_path_is_rejected(self):
        alternate = self.root / "alternate.sha256"
        alternate.write_bytes(self.companion.read_bytes())
        self.assert_rejected(self.run_restore(companion=alternate), "exact regular non-symlink companion")

    def test_digest_mismatch_is_rejected(self):
        self.write_companion(digest="0" * 64)
        self.assert_rejected(self.run_restore(), "SHA-256 does not match")

    def test_wrong_archive_basename_is_rejected(self):
        self.write_companion(name="another.7z")
        self.assert_rejected(self.run_restore(), "exact archive basename")

    def test_extra_checksum_line_is_rejected(self):
        self.write_companion(extra="0" * 64 + "  extra.7z\n")
        self.assert_rejected(self.run_restore(), "exactly one line")

    def test_uppercase_digest_is_rejected(self):
        digest = hashlib.sha256(self.archive.read_bytes()).hexdigest().upper()
        self.write_companion(digest=digest)
        self.assert_rejected(self.run_restore(), "one lowercase SHA-256")

    def test_symlinked_companion_is_rejected(self):
        real = self.root / "real-checksum"
        real.write_bytes(self.companion.read_bytes())
        self.companion.unlink()
        self.companion.symlink_to(real)
        self.assert_rejected(self.run_restore(), "exact regular non-symlink companion")

    def test_symlinked_archive_is_rejected(self):
        link = self.root / "linked.7z"
        link.symlink_to(self.archive)
        link_companion = Path(str(link) + ".sha256")
        link_companion.write_text(
            f"{hashlib.sha256(self.archive.read_bytes()).hexdigest()}  {link.name}\n",
            encoding="utf-8",
        )
        self.assert_rejected(self.run_restore(archive=link, companion=link_companion), "absolute non-symlink file")

    def test_noncanonical_archive_path_is_rejected(self):
        unsafe = str(self.root / "child" / ".." / self.archive.name)
        (self.root / "child").mkdir()
        result = self.run_restore(archive=unsafe, companion=unsafe + ".sha256")
        self.assert_rejected(result, "canonical absolute path")

    def run_mock_restore(self, inventory, listing_exit=0, valid_dump=True, sql=None,
                         event_scheduler="OFF"):
        archive_dir = self.root / "archive-fixture"
        archive_dir.mkdir(exist_ok=True)
        dump = archive_dir / "database.sql.gz"
        valid_sql = (
            b"-- MariaDB dump 10.19  Distrib synthetic\n"
            b"CREATE TABLE `invoices` (`id` int);\n"
            b"CREATE TABLE `migrations` (`id` int);\n"
        )
        dump.write_bytes(gzip.compress(valid_sql if sql is None else sql, mtime=0) if valid_dump else b"truncated-gzip")
        digest = hashlib.sha256(dump.read_bytes()).hexdigest()
        (archive_dir / "backup-manifest.tsv").write_text(
            f"{inventory}{digest}  database.sql.gz\n", encoding="utf-8",
        )
        mock_bin = self.root / "bin"
        mock_bin.mkdir(exist_ok=True)
        for name, body in {
            "7zz": """
case "$1" in
    i) echo 7zAES ;;
    t) exit 0 ;;
    l) printf 'Path = synthetic.7z\nPath = backup-manifest.tsv\nPath = database.sql.gz\n'
       exit "$LISTING_EXIT" ;;
    x) cp -- "$ARCHIVE_FIXTURE/"* "${3#-o}/" ;;
    *) exit 20 ;;
esac
""",
            "mysql": """
case "${*: -1}" in
    "SELECT @@GLOBAL.event_scheduler")
        [[ "$EVENT_SCHEDULER" != "QUERY_ERROR" ]] || exit 22
        printf '%s\\n' "$EVENT_SCHEDULER"
        ;;
    "SELECT COUNT(*) FROM information_schema.schemata "*) echo 0 ;;
    "CREATE DATABASE "*) touch "$SCRATCH_CREATED" ;;
    taxnest_restore_rehearsal_fixture) cat >/dev/null ;;
    "SELECT table_name FROM information_schema.tables "*) printf 'invoices\nmigrations\n' ;;
    'SELECT COUNT(*) FROM `invoices`') echo 2 ;;
    'SELECT COUNT(*) FROM `migrations`') echo 1 ;;
    *) exit 21 ;;
esac
""",
        }.items():
            tool = mock_bin / name
            tool.write_text(f"#!/bin/bash\nset -euo pipefail\n{body}\n", encoding="utf-8")
            tool.chmod(0o700)
        marker = self.root / "scratch-created"
        marker.unlink(missing_ok=True)

        master, terminal = pty.openpty()
        try:
            result = subprocess.run(
                [
                    "bash", str(SCRIPT), "restore",
                    "--app-root", str(self.app),
                    "--db-defaults-file", str(self.defaults),
                    "--archive", str(self.archive),
                    "--archive-sha256", str(self.companion),
                    "--scratch-db", "taxnest_restore_rehearsal_fixture",
                    "--execute", "--owner-approved-production-execution",
                ],
                env={
                    **os.environ,
                    "PATH": f"{mock_bin}:{os.environ['PATH']}",
                    "ARCHIVE_FIXTURE": str(archive_dir),
                    "LISTING_EXIT": str(listing_exit),
                    "SCRATCH_CREATED": str(marker),
                    "EVENT_SCHEDULER": event_scheduler,
                },
                stdin=terminal,
                text=True, capture_output=True, check=False, timeout=10,
            )
        finally:
            os.close(terminal)
            os.close(master)
        return result, marker.exists()

    def test_failed_archive_listing_cannot_reach_scratch_creation(self):
        result, scratch_created = self.run_mock_restore("invoices\t2\nmigrations\t1\n", listing_exit=1)
        self.assert_rejected(result, "could not list archive members")
        self.assertFalse(scratch_created)
        self.assertNotIn("DONE", result.stdout)

    def test_corrupt_dump_cannot_reach_scratch_creation_even_with_matching_manifest_hash(self):
        result, scratch_created = self.run_mock_restore(
            "invoices\t2\nmigrations\t1\n", valid_dump=False,
        )
        self.assert_rejected(result, "database dump is not a complete gzip stream")
        self.assertFalse(scratch_created)
        self.assertNotIn("DONE", result.stdout)

    def test_empty_or_database_switching_dump_cannot_reach_scratch_creation(self):
        for sql in (b"", b"-- MariaDB dump 10.19\nUSE `taxnest`;\nCREATE TABLE `migrations` (`id` int);\n",
                    b"-- MariaDB dump 10.19\nCREATE DATABASE `taxnest`;\nCREATE TABLE `migrations` (`id` int);\n"):
            with self.subTest(sql=sql):
                result, scratch_created = self.run_mock_restore(
                    "invoices\t2\nmigrations\t1\n", sql=sql,
                )
                self.assert_rejected(result, "database dump structure is unsafe or incomplete")
                self.assertFalse(scratch_created)

    def test_executable_comment_database_switch_cannot_reach_scratch_creation(self):
        for switch in (
            b"/*!40100 CREATE DATABASE `taxnest` */;",
            b"/*!40100\n USE `taxnest` */;",
            b"/*M!100100 DROP DATABASE `taxnest` */;",
        ):
            with self.subTest(switch=switch):
                sql = (
                    b"-- MariaDB dump 10.19\n" + switch + b"\n"
                    b"CREATE TABLE `migrations` (`id` int);\n"
                )
                result, scratch_created = self.run_mock_restore(
                    "migrations\t1\ninvoices\t2\n", sql=sql,
                )
                self.assert_rejected(result, "database dump structure is unsafe or incomplete")
                self.assertFalse(scratch_created)

    def test_same_line_database_switch_cannot_reach_scratch_creation(self):
        for switch in (b"USE `taxnest`", b"CREATE DATABASE `taxnest`", b"DROP DATABASE `taxnest`"):
            with self.subTest(switch=switch):
                sql = (
                    b"-- MariaDB dump 10.19\n"
                    b"CREATE TABLE `migrations` (`id` int); " + switch + b";\n"
                )
                result, scratch_created = self.run_mock_restore("migrations\t1\ninvoices\t2\n", sql=sql)
                self.assert_rejected(result, "database dump structure is unsafe or incomplete")
                self.assertFalse(scratch_created)

        sql = b"-- MariaDB dump 10.19\nCREATE TABLE `migrations` (`id` int);\n  USE `taxnest`;\n"
        result, scratch_created = self.run_mock_restore("migrations\t1\n", sql=sql)
        self.assert_rejected(result, "database dump structure is unsafe or incomplete")
        self.assertFalse(scratch_created)

    def test_qualified_table_target_cannot_escape_scratch_database(self):
        for target in (b"`other_db`.`invoices`", b"`other_db`.invoices"):
            with self.subTest(target=target):
                sql = (
                    b"-- MariaDB dump 10.19\n"
                    b"CREATE TABLE " + target + b" (`id` int);\n"
                    b"CREATE TABLE `migrations` (`id` int);\n"
                )
                result, scratch_created = self.run_mock_restore(
                    "invoices\t2\nmigrations\t1\n", sql=sql,
                )
                self.assert_rejected(result, "database dump structure is unsafe or incomplete")
                self.assertFalse(scratch_created)

        for unsafe in (
            b"CREATE TABLE\n`other_db`.`invoices` (`id` int);",
            b"DROP TABLE IF EXISTS `other_db`.`invoices`;",
            b"ALTER TABLE `other_db`.`invoices` ADD COLUMN `x` int;",
            b"INSERT INTO `other_db`.`invoices` VALUES (1);",
            b"UPDATE `other_db`.`invoices` SET `id`=1;",
            b"DELETE FROM `other_db`.`invoices`;",
            b"DROP TABLE other_db.invoices;",
            b"INSERT INTO other_db.invoices VALUES (1);",
            b"UPDATE other_db.invoices SET `id`=1;",
            b"DELETE FROM other_db.invoices;",
        ):
            with self.subTest(sql=unsafe):
                sql = b"-- MariaDB dump 10.19\n" + unsafe + b"\nCREATE TABLE `migrations` (`id` int);\n"
                result, scratch_created = self.run_mock_restore(
                    "invoices\t2\nmigrations\t1\n", sql=sql,
                )
                self.assert_rejected(result, "database dump structure is unsafe or incomplete")
                self.assertFalse(scratch_created)

    def test_restore_rejects_incomplete_or_ambiguous_count_manifest_before_create(self):
        for inventory in (
            "",
            "invoices\t2\n",
            "migrations\t1\ninvoices\tbroken\n",
            "migrations\t1\ninvoices\t2\ninvoices\t2\n",
        ):
            with self.subTest(inventory=inventory):
                result, scratch_created = self.run_mock_restore(inventory)
                self.assert_rejected(result, "manifest must contain")
                self.assertFalse(scratch_created)
                self.assertNotIn("DONE", result.stdout)

    def test_restore_cannot_confirm_different_table_inventory_or_count(self):
        for inventory in (
            "migrations\t1\n",
            "migrations\t1\ninvoices\t2\nunrestored\t0\n",
            "migrations\t1\ninvoices\t3\n",
        ):
            with self.subTest(inventory=inventory):
                result, scratch_created = self.run_mock_restore(inventory)
                self.assertTrue(scratch_created)
                self.assert_rejected(result, "table inventory or row counts differ")
                self.assertNotIn("DONE", result.stdout)

    def test_restore_reports_success_when_full_inventory_matches(self):
        for state in ("OFF", "DISABLED"):
            with self.subTest(event_scheduler=state):
                result, scratch_created = self.run_mock_restore(
                    "migrations\t1\ninvoices\t2\n", event_scheduler=state,
                )
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertTrue(scratch_created)
                self.assertIn("DONE", result.stdout)

    def test_regular_mysqldump_versioned_session_directive_is_compatible(self):
        sql = (
            b"-- MariaDB dump 10.19\n"
            b"/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n"
            b"CREATE TABLE `invoices` (`id` int);\n"
            b"CREATE TABLE `migrations` (`id` int);\n"
        )
        result, scratch_created = self.run_mock_restore(
            "migrations\t1\ninvoices\t2\n", sql=sql,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(scratch_created)
        self.assertIn("DONE", result.stdout)

    def test_restore_requires_database_event_scheduler_to_be_inert_before_create(self):
        for state in ("ON", "QUERY_ERROR", "unexpected"):
            with self.subTest(event_scheduler=state):
                result, scratch_created = self.run_mock_restore(
                    "migrations\t1\ninvoices\t2\n", event_scheduler=state,
                )
                self.assert_rejected(result, "event scheduler must be OFF or DISABLED")
                self.assertFalse(scratch_created)
                self.assertNotIn("DONE", result.stdout)


if __name__ == "__main__":
    unittest.main()
