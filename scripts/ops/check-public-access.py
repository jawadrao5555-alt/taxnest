"""Read-only external checks. No cookies, redirects, credentials or response bodies logged."""
import concurrent.futures
import datetime
import json
import subprocess
import sys

TARGETS = {
    "https://taxnest.pk/up": 200,
    "https://taxnest.pk/pos/login": 200,
    "https://taxnest.pk/login": 200,
    "https://taxnest.com.pk/": 308,
    "https://taxnest.com.pk/pos/login": 200,
    "https://www.taxnest.com.pk/pos/login": 200,
}


def check(item):
    url, expected = item
    fmt = "%{http_code} %{time_appconnect} %{time_starttransfer} %{time_total} %{redirect_url}"
    result = subprocess.run(["curl", "-q", "-s", "--proto", "=https", "--max-time", "25",
                             "-o", "/dev/null", "-w", fmt, url], capture_output=True, text=True)
    fields = result.stdout.split()
    ok = result.returncode == 0 and len(fields) >= 4 and fields[0] == str(expected)
    if expected == 308:
        ok = ok and fields[4:] == ["https://taxnest.pk/"]
    return dict(url=url, ok=ok, curl_exit=result.returncode, http=fields[0] if fields else None,
                seconds=dict(zip(["tls_complete", "first_byte", "total"], fields[1:4])))


def main():
    with concurrent.futures.ThreadPoolExecutor(max_workers=3) as pool:
        results = list(pool.map(check, TARGETS.items()))
    print(json.dumps(dict(utc=datetime.datetime.now(datetime.timezone.utc).isoformat(), checks=results)))
    return int(not all(row["ok"] for row in results))


if __name__ == "__main__":
    sys.exit(main())
