"""Report verified leaf expiry for the fixed public probe hosts. No HTTP or alerts."""
import json
import runpy
import socket
import ssl
import sys
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlsplit

TARGETS = runpy.run_path(str(Path(__file__).with_name("check-public-access.py")))["TARGETS"]
# The canonical www alias needs a valid certificate even before any redirect.
# Add it to TLS coverage without making it an HTTP probe/alert target.
HOSTS = sorted({urlsplit(url).hostname for url in TARGETS} | {"www.taxnest.pk"})
WARNING_DAYS = 14
# OpenSSL's X509_V_ERR_CERT_HAS_EXPIRED can refer to any certificate in the chain.
CERT_HAS_EXPIRED = 10


def inspect(host, now):
    row = dict(host=host, expires_utc=None, days_left=None, state="unavailable")
    try:
        context = ssl.create_default_context()
        with socket.create_connection((host, 443), timeout=10) as raw:
            with context.wrap_socket(raw, server_hostname=host) as channel:
                expiry = ssl.cert_time_to_seconds(channel.getpeercert()["notAfter"])
        remaining = expiry - now.timestamp()
        row.update(expires_utc=datetime.fromtimestamp(expiry, timezone.utc).isoformat(),
                   days_left=int(remaining // 86400),
                   state="expired" if remaining <= 0 else
                   "renew_soon" if remaining <= WARNING_DAYS * 86400 else "valid")
    except ssl.SSLCertVerificationError as error:
        row["state"] = ("certificate_expired" if getattr(error, "verify_code", None) == CERT_HAS_EXPIRED
                        else "verification_failed")
    except (OSError, KeyError, TypeError, ValueError, OverflowError):
        pass
    return row


def main():
    now = datetime.now(timezone.utc)
    checks = [inspect(host, now) for host in HOSTS]
    print(json.dumps(dict(utc=now.isoformat(), warning_days=WARNING_DAYS, certificates=checks)))
    return int(any(row["state"] != "valid" for row in checks))


if __name__ == "__main__":
    sys.exit(main())
