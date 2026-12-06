"""Read one network's probe JSON lines on stdin. Exit 1 for outages, 2 for invalid input.

Keep networks and observation periods separate. Percentiles use nearest rank
over successful requests only. Counts cover observed samples, not missing runs.
"""
import json
import math
import runpy
import sys
from datetime import datetime, timezone
from pathlib import Path

TARGETS = runpy.run_path(str(Path(__file__).with_name("check-public-access.py")))["TARGETS"]
METRICS = ("tls_complete", "first_byte", "total")


def percentiles(values):
    if not values:
        return None
    values.sort()
    return {f"p{p}": values[(len(values) * p + 99) // 100 - 1] for p in (50, 95)}


def incidents(observations):
    periods = []
    for stamp, ok in sorted(observations):
        active = bool(periods and periods[-1]["first_recovered"] is None)
        if not ok and not active:
            periods.append(dict(first_failed=stamp.isoformat(), first_recovered=None))
        elif ok and active:
            periods[-1]["first_recovered"] = stamp.isoformat()
    return periods


def summarize(lines):
    samples = {url: {key: [] for key in METRICS} for url in TARGETS}
    failures = dict.fromkeys(TARGETS, 0)
    timeouts = failures.copy()
    observations = {url: [] for url in TARGETS}
    seen = set()
    for line in lines:
        batch = json.loads(line)
        stamp = datetime.fromisoformat(batch["utc"])
        if stamp.utcoffset() is None or stamp in seen:
            raise ValueError
        stamp = stamp.astimezone(timezone.utc)
        seen.add(stamp)
        pending = set(TARGETS)
        for row in batch["checks"]:
            url = row["url"]
            pending.remove(url)
            code = row["curl_exit"]
            if type(code) is not int or code < 0 or type(row["ok"]) is not bool:
                raise ValueError
            observations[url].append((stamp, row["ok"]))
            if not row["ok"]:
                failures[url] += 1
                timeouts[url] += int(code == 28)
                continue
            if code or row["http"] != str(TARGETS[url]):
                raise ValueError
            for key in METRICS:
                raw = row["seconds"][key]
                if not isinstance(raw, str):
                    raise ValueError
                value = float(raw)
                if not math.isfinite(value) or value < 0:
                    raise ValueError
                samples[url][key].append(value)
        if pending:
            raise ValueError
    if not seen:
        raise ValueError
    return dict(first=min(seen).isoformat(), last=max(seen).isoformat(), runs=len(seen),
                checks=[dict(url=url, successes=len(seen) - failures[url], failures=failures[url],
                             latest_ok=max(observations[url])[1], incidents=incidents(observations[url]),
                             timeouts=timeouts[url], seconds={k: percentiles(v) for k, v in data.items()})
                        for url, data in samples.items()])


if __name__ == "__main__":
    try:
        report = summarize(sys.stdin)
    except (ValueError, TypeError, KeyError, OverflowError, RecursionError):
        print("Invalid, incomplete, duplicate or empty probe input.", file=sys.stderr)
        sys.exit(2)
    print(json.dumps(report))
    sys.exit(int(any(row["failures"] for row in report["checks"])))
