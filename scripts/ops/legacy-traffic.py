"""Count Apache combined-log requests from stdin without retaining identifiers."""
import argparse
import collections
from datetime import date, datetime, timedelta, timezone
import json
import re
import sys
from urllib.parse import unquote, urlsplit


def classify(line):
    # Only the first quoted field can be the request. Never recover a
    # malformed request by matching an attacker-controlled user agent.
    match = re.match(r'^[^"]*"([A-Z]+) ([^ "]+) HTTP/[0-9]+(?:\.[0-9]+)?" ([1-5][0-9]{2}) (?:[0-9]+|-)(?:\s|$)', line)
    if not match:
        return "unparsed"
    method, target, status = match.groups()
    try:
        # A leading // is a request path, not a URL authority. Ambiguous
        # routing must invalidate migration evidence rather than hide traffic.
        if target.startswith("//") or "#" in target:
            return "unparsed"
        parsed = urlsplit(target)
        if not target.startswith("/") and not (
                parsed.scheme in ("http", "https") and parsed.hostname):
            return "unparsed"
        if re.search(r"%(?![0-9a-fA-F]{2})|%2f", parsed.path, re.I):
            return "unparsed"
        path = unquote(parsed.path, errors="strict").lower()
        if ("//" in path or "\\" in path or "%" in path
                or any(part in (".", "..") for part in path.split("/"))
                or any(ord(ch) < 32 or ord(ch) == 127 for ch in path)):
            return "unparsed"
    except ValueError:
        return "unparsed"
    category = "other"
    # Keep client families ahead of the generic API bucket. Never emit
    # arbitrary path segments, device identifiers or query parameters.
    for prefix in ("api/agent", "api/app-version", "api/caller-app",
                   "api/rider-app", "api/di", "api/lab-ims", "api/live-ops",
                   "api/deployment-approval", "api", "pos", "fbr-pos", "waiter",
                   "login", "download", "downloads", "up", ".well-known/acme-challenge"):
        if path == "/" + prefix or path.startswith("/" + prefix + "/"):
            category = prefix
            break
    return " ".join((category, "read" if method in ("GET", "HEAD") else "write-or-other", status))


PKT = timezone(timedelta(hours=5))


def summarize(lines, start=None, end=None):
    counts = collections.Counter()
    days = {}
    if start is not None:
        if end is None or not 0 <= (end - start).days < 366:
            raise ValueError("Choose an inclusive window of 1 to 366 days")
        days = {(start + timedelta(days=i)).isoformat(): collections.Counter()
                for i in range((end - start).days + 1)}
    for line in lines:
        group = classify(line)
        if start is not None:
            stamp = re.match(r'^[^"]*?\[([^\]"]+)\]\s+"', line)
            try:
                if not stamp:
                    raise ValueError
                day = datetime.strptime(stamp[1], "%d/%b/%Y:%H:%M:%S %z").astimezone(PKT).date().isoformat()
            except (ValueError, OverflowError):
                counts["unparsed"] += 1
                continue
            if day not in days:
                continue
            days[day][group] += 1
        counts[group] += 1
    result = dict(total=sum(counts.values()), groups=counts)
    if start is not None:
        result.update(days_pkt=days, missing_days=[d for d, groups in days.items() if not groups])
    return result, bool(counts and "unparsed" not in counts and all(days.values()))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--window", nargs=2, type=date.fromisoformat, metavar=("START", "END"),
                        help="inclusive Pakistan dates YYYY-MM-DD, up to 366 days")
    args = parser.parse_args()
    try:
        report, valid = summarize(sys.stdin, *(args.window or ()))
    except ValueError as error:
        parser.error(str(error))
    print(json.dumps(report, sort_keys=True))
    sys.exit(int(not valid))
