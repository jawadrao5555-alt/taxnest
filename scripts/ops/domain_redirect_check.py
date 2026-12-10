"""Anonymous GET checks for explicitly public mappings. Requires curl >=7.83 with HTTP/2."""
import argparse
import json
import subprocess

PRIMARY = "https://taxnest.pk"
ALIASES = ("taxnest.com.pk", "www.taxnest.com.pk", "www.taxnest.pk")
PUBLIC_APKS = tuple(
    "/downloads/taxnest-" + app + ".apk"
    for app in ("pos", "fbr-pos", "waiter", "rider", "di", "caller", "caller-plus")
)


def probe(url, protocol, expected, target=None):
    # Ignore user curlrc, never follow an arbitrary Location, never print headers.
    command = ["curl", "-q", "--silent", "--max-time", "20", "--path-as-is",
               "--http" + protocol, "--output", "/dev/null", "--write-out",
               "%{http_code} %{http_version} %{ssl_verify_result} %{header_json}", url]
    result = subprocess.run(command, capture_output=True)
    if result.returncode:
        return "curl-error-" + str(result.returncode)
    try:
        status, negotiated, tls, headers = result.stdout.decode().split(" ", 3)
        locations = json.loads(headers).get("location", [])
    except (ValueError, AttributeError):
        return "unreadable-response"
    if tls != "0" or negotiated != protocol:
        return "tls-or-protocol-failed"
    if status not in expected:
        return "unexpected-status-" + status
    if locations != ([target] if target else []):
        return "unexpected-location"
    return "pass"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("phase", choices=["trial", "permanent"])
    parser.add_argument("paths", nargs="+", choices=["/", "/compare", "/product-guide", "/our-clients", "/download", *PUBLIC_APKS])
    args = parser.parse_args()
    expected = {"302"} if args.phase == "trial" else {"301", "308"}
    failed = False
    for path in args.paths:
        suffix = path + "?migration_probe=a%2Fb&tag=one&tag=two"
        target = PRIMARY + suffix
        for protocol in ("1.1", "2"):
            checks = [(PRIMARY, {"200"}, None)]
            for host in ALIASES:
                # Both old homepages already use permanent redirects.
                legacy_home = path == "/" and host in ("taxnest.com.pk", "www.taxnest.com.pk")
                checks.append(("https://" + host, {"301", "308"} if legacy_home else expected, target))
            for origin, statuses, destination in checks:
                outcome = probe(origin + suffix, protocol, statuses, destination)
                print(origin, path, protocol, outcome)
                failed |= outcome != "pass"
    return int(failed)


if __name__ == "__main__":
    raise SystemExit(main())
