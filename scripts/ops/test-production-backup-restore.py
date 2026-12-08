#!/usr/bin/env python3
"""Offline restore-input boundary tests; no database or archive tool is used."""

import hashlib
import os
from pathlib import Path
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

    def test_valid_exact_companion_reaches_dry_run_only_after_digest_verification(self):
        result = self.run_restore()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("archive-sha256=verified", result.stdout)
        self.assertIn("PROPOSED", result.stdout)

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


if __name__ == "__main__":
    unittest.main()
