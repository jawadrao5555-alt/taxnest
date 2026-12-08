import io
import json
import runpy
import ssl
import unittest
from datetime import datetime, timezone
from pathlib import Path
from unittest.mock import patch

probe = runpy.run_path(str(Path(__file__).with_name("check-public-certificates.py")))
now = datetime(2026, 12, 1, tzinfo=timezone.utc)


class CertificateTest(unittest.TestCase):
    @patch("socket.create_connection")
    def test_distinguishes_expired_chain_from_other_verification_errors(self, connect):
        expired = ssl.SSLCertVerificationError("private-expiry-detail")
        expired.verify_code = 10
        connect.side_effect = expired
        self.assertEqual(probe["inspect"]("example.invalid", now), {
            "host": "example.invalid", "expires_utc": None, "days_left": None,
            "state": "certificate_expired",
        })

        mismatch = ssl.SSLCertVerificationError("private-hostname-detail")
        mismatch.verify_code = 62
        connect.side_effect = mismatch
        self.assertEqual(probe["inspect"]("example.invalid", now)["state"], "verification_failed")

    @patch("socket.create_connection")
    @patch("ssl.create_default_context")
    def test_verified_expiry_threshold_and_hostname(self, context, connect):
        wrap = context.return_value.wrap_socket
        peer = wrap.return_value.__enter__.return_value.getpeercert
        for date, expected in [("Dec 15 00:00:01", "valid"), ("Dec 15 00:00:00", "renew_soon"),
                               ("Dec  1 00:00:00", "expired")]:
            peer.return_value = {"notAfter": date + " 2026 GMT"}
            row = probe["inspect"]("example.invalid", now)
            self.assertEqual(row["state"], expected)
            self.assertTrue(row["expires_utc"].endswith("+00:00"))
            connect.assert_called_with(("example.invalid", 443), timeout=10)
            wrap.assert_called_with(connect.return_value.__enter__.return_value,
                                    server_hostname="example.invalid")
        peer.return_value = {}
        self.assertEqual(probe["inspect"]("example.invalid", now)["state"], "unavailable")

    @patch("socket.create_connection")
    def test_failure_is_private_and_all_hosts_reported_once(self, connect):
        for error, state in [(TimeoutError("private-marker"), "unavailable"),
                             (ssl.SSLCertVerificationError("private-marker"), "verification_failed")]:
            connect.side_effect = error
            with patch("sys.stdout", new_callable=io.StringIO) as out:
                self.assertEqual(probe["main"](), 1)
                self.assertNotIn("private-marker", out.getvalue())
                rows = json.loads(out.getvalue())["certificates"]
                self.assertEqual([x["host"] for x in rows], sorted(set(probe["HOSTS"])))
                self.assertTrue(all(x["state"] == state and x["expires_utc"] is None for x in rows))


if __name__ == "__main__":
    unittest.main()
