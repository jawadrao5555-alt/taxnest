"""Read one network's probe JSON lines on stdin. Exit 1 for outages, 2 for invalid input.
With coverage checking, exit 3 for incomplete coverage without observed failures.

Keep networks and observation periods separate. Percentiles use nearest rank
over successful requests only. Counts cover observed samples, not missing runs.
"""
import argparse
import json
import math
import runpy
import signal
import sys
from datetime import datetime, timezone
from pathlib import Path

TARGETS = runpy.run_path(str(Path(__file__).with_name("check-public-access.py")))["TARGETS"]
METRICS = ("tls_complete", "first_byte", "total")


def unique_fields(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise ValueError
    return result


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


def summarize(lines, max_gap_seconds=None, as_of=None, since=None):
    samples = {url: {key: [] for key in METRICS} for url in TARGETS}
    failures = dict.fromkeys(TARGETS, 0)
    timeouts = failures.copy()
    observations = {url: [] for url in TARGETS}
    seen = set()
    for line in lines:
        batch = json.loads(line, object_pairs_hook=unique_fields)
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
            if type(code) is not int or type(row["ok"]) is not bool:
                raise ValueError
            # The probe records subprocess.returncode, including negative POSIX signals.
            # A nonzero result can only describe a failed check.
            if code < 0 and -code not in signal.valid_signals():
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
    if not seen and since is None:
        raise ValueError
    stamps = sorted(seen)
    report = dict(first=stamps[0].isoformat() if stamps else None,
                last=stamps[-1].isoformat() if stamps else None, runs=len(seen),
                checks=[dict(url=url, successes=len(seen) - failures[url], failures=failures[url],
                             latest_ok=max(observations[url])[1] if stamps else None,
                             incidents=incidents(observations[url]),
                             timeouts=timeouts[url], seconds={k: percentiles(v) for k, v in data.items()})
                        for url, data in samples.items()])

    if max_gap_seconds is None and as_of is None and since is None:
        return report
    if type(max_gap_seconds) is not int or max_gap_seconds <= 0 or not as_of:
        raise ValueError
    end = datetime.fromisoformat(as_of)
    if end.utcoffset() is None:
        raise ValueError
    end = end.astimezone(timezone.utc)
    start = None
    if since is not None:
        start = datetime.fromisoformat(since)
        if start.utcoffset() is None:
            raise ValueError
        start = start.astimezone(timezone.utc)
        if start >= end or (stamps and start > stamps[0]):
            raise ValueError
    if not stamps:
        if start is None:
            raise ValueError
        duration = (end - start).total_seconds()
        gaps = [dict(after=start.isoformat(), until=end.isoformat(), seconds=duration)] if duration > max_gap_seconds else []
        report["coverage"] = dict(since=start.isoformat(), as_of=end.isoformat(),
                                  max_gap_seconds=max_gap_seconds, no_samples=True, gaps=gaps,
                                  first_delay_seconds=None, last_age_seconds=None, stale=None)
        return report
    age = (end - stamps[-1]).total_seconds()
    if age < 0:
        raise ValueError
    gaps = []
    for previous, current in zip(stamps, stamps[1:]):
        elapsed = (current - previous).total_seconds()
        if elapsed > max_gap_seconds:
            gaps.append(dict(after=previous.isoformat(), until=current.isoformat(), seconds=elapsed))
    report["coverage"] = dict(as_of=end.isoformat(), max_gap_seconds=max_gap_seconds,
                              gaps=gaps, last_age_seconds=age, stale=age > max_gap_seconds)
    if start is not None:
        delay = (stamps[0] - start).total_seconds()
        report["coverage"].update(since=start.isoformat(), first_delay_seconds=delay)
        if delay > max_gap_seconds:
            gaps.insert(0, dict(after=start.isoformat(), until=stamps[0].isoformat(), seconds=delay))
    return report


class SingleBound(argparse.Action):
    def __call__(self, parser, namespace, values, option_string=None):
        # A later bound must never silently shorten the required observation window.
        if getattr(namespace, self.dest) is not None:
            parser.error("Repeated coverage option")
        setattr(namespace, self.dest, values)


class PrivateParser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, "Invalid options. See --help.\n")


if __name__ == "__main__":
    parser = PrivateParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("--max-gap-seconds", action=SingleBound, type=int, help="Largest allowed interval including jitter")
    parser.add_argument("--as-of", action=SingleBound, help="Review cutoff with UTC offset, required with --max-gap-seconds")
    parser.add_argument("--since", action=SingleBound, help="Expected start with UTC offset, strictly before --as-of, requires both coverage options")
    args = parser.parse_args()
    try:
        report = summarize(sys.stdin, args.max_gap_seconds, args.as_of, args.since)
    except (ValueError, TypeError, KeyError, OverflowError, RecursionError):
        print("Invalid probe data or coverage settings.", file=sys.stderr)
        sys.exit(2)
    print(json.dumps(report))
    if any(row["failures"] for row in report["checks"]):
        sys.exit(1)
    coverage = report.get("coverage", {})
    sys.exit(3 if coverage.get("no_samples") or coverage.get("stale") or coverage.get("gaps") else 0)
