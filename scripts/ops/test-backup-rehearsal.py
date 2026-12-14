"""Exercise the disposable rehearsal only. Mutations precede checksums and encryption."""
from pathlib import Path
import hmac
import os
import re
import tempfile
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

    def test_requires_exact_checksum_inventory_before_following_any_paths(self):
        marker = 'TAR="$WORK/synthetic-backup.tar"'
        for change in [
            'head -n1 checksums.sha256 > partial && mv partial checksums.sha256',
            'head -n1 checksums.sha256 > duplicate && cat duplicate >> checksums.sha256',
            'sha256sum ../source/records.ndjson >> checksums.sha256',
            'printf "invalid line\\n" >> checksums.sha256',
        ]:
            with self.subTest(change=change):
                result = self.run_fixture(marker, '(cd "$SOURCE" && ' + change + ')\n' + marker)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("checksum inventory mismatch", result.stderr)
                self.assertNotIn("PASS:", result.stdout)

    def test_valid(self):
        result = self.run_fixture()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("tamper=detected", result.stdout)
        self.assertIn("sqlite=verified write_probe=denied", result.stdout)
        self.assertIn("attachments=2 outbox=2 replay=disabled", result.stdout)
        self.assertIn("services=inert", result.stdout)
        self.assertRegex(result.stdout, r"synthetic_restore_ms=[0-9]+")

    def test_rejects_active_recovery_services_before_success(self):
        for old, new in [
            ("schedulers=disabled", "schedulers=enabled"),
            ("queue_workers=disabled", "queue_workers=enabled"),
            ("outbound_mail=disabled", "outbound_mail=enabled"),
            ("printing=disabled", "printing=enabled"),
            ("fiscal_dispatch=disabled", "fiscal_dispatch=enabled"),
            ("network=disabled", "network=enabled"),
            ("database_mode=read-only", "database_mode=read-write"),
        ]:
            with self.subTest(setting=old):
                result = self.run_fixture(old, new)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("recovery services are not inert", result.stderr)
                self.assertNotIn("PASS:", result.stdout)

    def test_reconciles_tenant_attachments_and_inert_outbox_before_success(self):
        marker = 'payload=(attachments.txt'
        for mutation, reason in [
            ('cp blue.txt green.txt', 'attachment content mismatch'),
            ("sed -i 's/alpha green.txt/alpha blue.txt/' attachments.txt", 'inventory mismatch: attachments.txt'),
            ("sed -i 's/acknowledged/pending/' outbox.txt", 'inventory mismatch: outbox.txt'),
            ("sed -i 's/blue event/green event/' outbox.txt", 'inventory mismatch: outbox.txt'),
            ('head -n1 outbox.txt > first && cat first first > outbox.txt', 'inventory mismatch: outbox.txt'),
        ]:
            with self.subTest(mutation=mutation):
                result = self.run_fixture(marker, '(cd "$SOURCE" && ' + mutation + ')\n' + marker)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(reason, result.stderr)
                self.assertNotIn("PASS:", result.stdout)

        reordered = self.run_fixture(marker, '(cd "$SOURCE" && sort outbox.txt -o outbox.txt)\n' + marker)
        self.assertEqual(reordered.returncode, 0, reordered.stderr)

    def test_rejects_snapshot_drift_and_writable_restore(self):
        marker = 'payload=(attachments.txt'
        for sql, reason in [
            ("UPDATE ledger SET amount=amount+1", "snapshot ledger mismatch"),
            ("UPDATE outbox SET state='pending'", "snapshot outbox mismatch"),
            ("DELETE FROM ledger", "snapshot integrity failure"),
        ]:
            with self.subTest(sql=sql):
                mutation = f"""python3 - "$SOURCE/snapshot.sqlite" <<'MUTATE'
import sqlite3, sys
with sqlite3.connect(sys.argv[1]) as db:
    db.execute("PRAGMA foreign_keys = OFF")
    db.execute({sql!r})
MUTATE
"""
                result = self.run_fixture(marker, mutation + marker)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(reason, result.stderr)
                self.assertNotIn("PASS:", result.stdout)
        result = self.run_fixture("?mode=ro", "?mode=rw")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("unexpectedly allowed writes", result.stderr)
        self.assertNotIn("PASS:", result.stdout)

    def test_rejects_oversized_member_before_extraction(self):
        marker = 'payload=(attachments.txt'
        mutation = 'dd if=/dev/zero bs=8192 count=1 status=none >> records.ndjson'
        result = self.run_fixture(
            marker,
            '(cd "$SOURCE" && ' + mutation + ')\n' + marker,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Unsafe synthetic archive member: records.ndjson", result.stderr)
        self.assertNotIn("PASS:", result.stdout)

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


class MariaDbArchiveAuthenticationTest(unittest.TestCase):
    def test_ciphertext_tag_depends_on_key_bytes_and_password_is_printable(self):
        # Execute the actual encryption/authentication stage on a disposable dump.
        # The SQL setup, socket and database cleanup are intentionally outside this test.
        script = Path(__file__).with_name("local-mariadb-recovery-rehearsal.sh").read_text()
        begin = script.index('>"$WORK/synthetic.sql.gz.sha256"\n') + len('>"$WORK/synthetic.sql.gz.sha256"\n')
        end = script.index('TRANSFER="$WORK/transfer"', begin)
        checks = r'''
ciphertext="$WORK/synthetic.sql.gz.enc"
verify_hmac "$ciphertext"
mv "$MAC_KEY" "$WORK/original-key"
openssl rand -out "$MAC_KEY" 32
if verify_hmac "$ciphertext"; then
    echo "old tag passed after key rotation" >&2
    exit 1
fi
'''
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "synthetic.sql.gz").write_bytes(b"synthetic MariaDB dump fixture")
            result = subprocess.run(
                ["bash", "-euo", "pipefail", "-s"],
                input=script[begin:end] + checks,
                env={"PATH": os.environ["PATH"], "WORK": directory},
                text=True, capture_output=True, timeout=30,
            )
            self.assertEqual(result.returncode, 0, result.stderr)
            key = (root / "original-key").read_bytes()
            self.assertEqual(len(key), 32)
            digest = hmac.digest(key, (root / "synthetic.sql.gz.enc").read_bytes(), "sha256")
            self.assertEqual((root / "synthetic.sql.gz.enc.hmac").read_text(), digest.hex() + "\n")
            password = (root / "encryption-key").read_bytes()
            self.assertTrue(re.fullmatch(rb"[0-9a-f]{64}\n", password), "expected a printable OpenSSL password")


if __name__ == "__main__":
    unittest.main()
