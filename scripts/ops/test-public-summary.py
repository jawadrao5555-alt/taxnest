import json
import runpy
import signal
import subprocess
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

SCRIPT = Path(__file__).with_name("summarize-public-access.py")
TARGETS = runpy.run_path(str(SCRIPT))["TARGETS"]


def batch(i):
    return dict(utc=f"2026-12-05T00:{i:02d}:00+00:00",
                checks=[dict(url=url, ok=True, curl_exit=0, http=str(status),
                             seconds=dict(tls_complete="0.1", first_byte="0.2", total=str(i)))
                        for url, status in TARGETS.items()])


def run(*rows, args=()):
    return subprocess.run([sys.executable, str(SCRIPT), *args], text=True, capture_output=True,
                          input="".join(json.dumps(row) + "\n" for row in rows))


class SummaryTest(unittest.TestCase):
    def test_interrupted_probe_preserves_other_results_and_recovery(self):
        check = runpy.run_path(str(SCRIPT.with_name("check-public-access.py")))["check"]
        row = batch(1)
        with patch("subprocess.run", return_value=subprocess.CompletedProcess(
                [], -signal.SIGTERM, "", "private diagnostic")):
            row["checks"][0] = check(next(iter(TARGETS.items())))
        result = run(row, batch(2))
        self.assertEqual(result.returncode, 1)
        first, second = json.loads(result.stdout)["checks"][:2]
        self.assertEqual((first["failures"], first["timeouts"], second["successes"]), (1, 0, 2))
        self.assertEqual(first["incidents"][0]["first_recovered"], batch(2)["utc"])
        self.assertNotIn("private diagnostic", result.stdout + result.stderr)

    def test_invalid_signal_or_success_with_signal_is_rejected(self):
        for code, ok in ((-99999, False), (-signal.SIGTERM, True), (False, False)):
            row = batch(1)
            row["checks"][0].update(curl_exit=code, ok=ok)
            self.assertEqual(run(row).returncode, 2)

    def test_rank_and_timeout(self):
        rows = [batch(i) for i in range(1, 22)]
        rows[-1]["checks"][0].update(ok=False, curl_exit=28, seconds={})
        result = run(*reversed(rows))
        self.assertEqual(result.returncode, 1)
        first, second = json.loads(result.stdout)["checks"][:2]
        self.assertEqual(first["seconds"]["total"], {"p50": 10, "p95": 19})
        self.assertEqual((first["timeouts"], first["failures"], second["successes"]), (1, 1, 21))
        self.assertIsNone(json.loads(run(rows[-1]).stdout)["checks"][0]["seconds"]["total"])
        self.assertEqual(run(rows[0]).returncode, 0)

    def test_incidents_survive_replay_and_recovery_without_duplicate_alerts(self):
        rows = [batch(i) for i in range(1, 7)]
        for i in (0, 1, 4, 5):
            rows[i]["checks"][0].update(ok=False, curl_exit=28)
        rows[1]["checks"][1].update(ok=False, curl_exit=7)
        rows[2]["utc"] = "2026-12-05T05:03:00+05:00"
        result = run(*reversed(rows))
        self.assertEqual(result.returncode, 1)
        report = json.loads(result.stdout)
        self.assertEqual(report, json.loads(run(*rows).stdout))
        first, second, healthy = report["checks"][:3]
        self.assertFalse(first["latest_ok"])
        self.assertTrue(second["latest_ok"])
        self.assertEqual(healthy["incidents"], [])
        self.assertEqual(first["incidents"], [
            dict(first_failed=rows[0]["utc"], first_recovered="2026-12-05T00:03:00+00:00"),
            dict(first_failed=rows[4]["utc"], first_recovered=None),
        ])
        self.assertEqual(second["incidents"], [
            dict(first_failed=rows[1]["utc"], first_recovered="2026-12-05T00:03:00+00:00"),
        ])

    def test_coverage_distinguishes_silence_from_failure_and_recovery(self):
        args = ["--max-gap-seconds", "90", "--as-of", "2026-12-05T05:06:00+05:00"]
        early, late = batch(1), batch(4)
        result = run(late, early, args=args)
        self.assertEqual(result.returncode, 3)
        report = json.loads(result.stdout)
        self.assertEqual(report["coverage"]["gaps"], [
            dict(after=early["utc"], until=late["utc"], seconds=180),
        ])
        self.assertEqual(report["coverage"]["last_age_seconds"], 120)
        self.assertTrue(report["coverage"]["stale"])
        self.assertEqual(report["checks"][0]["incidents"], [])
        self.assertTrue(report["checks"][0]["latest_ok"])
        early["checks"][0].update(ok=False, curl_exit=28)
        failed = run(early, late, args=args)
        self.assertEqual(failed.returncode, 1)
        self.assertEqual(json.loads(failed.stdout)["coverage"], report["coverage"])

    def test_coverage_boundary_history_only_and_stale_only(self):
        args = ["--max-gap-seconds", "60", "--as-of", batch(5)["utc"]]
        self.assertEqual(run(batch(3), batch(4), args=args).returncode, 0)
        gap = run(batch(1), batch(4), args=args)
        self.assertEqual(gap.returncode, 3)
        self.assertFalse(json.loads(gap.stdout)["coverage"]["stale"])
        self.assertEqual(run(batch(1), args=args).returncode, 3)
        self.assertNotIn("coverage", json.loads(run(batch(1)).stdout))

    def test_late_start_is_missing_evidence_even_with_fresh_success(self):
        args = ["--max-gap-seconds", "60", "--as-of", batch(5)["utc"],
                "--since", "2026-12-05T05:00:00+05:00"]
        result = run(batch(5), args=args)
        self.assertEqual(result.returncode, 3)
        report = json.loads(result.stdout)
        self.assertEqual(report["coverage"]["first_delay_seconds"], 300)
        self.assertEqual(report["coverage"]["gaps"], [
            dict(after=batch(0)["utc"], until=batch(5)["utc"], seconds=300)])
        self.assertFalse(report["coverage"]["stale"])
        self.assertEqual(report["checks"][0]["incidents"], [])
        self.assertEqual(run(*(batch(i) for i in range(1, 6)), args=args).returncode, 0)
        bad = batch(5)
        bad["checks"][0].update(ok=False, curl_exit=28)
        self.assertEqual(run(bad, args=args).returncode, 1)

    def test_fully_silent_window_is_unknown_even_before_the_gap_limit(self):
        for minutes in (1, 5):
            args = ["--max-gap-seconds", "60", "--as-of", batch(minutes)["utc"],
                    "--since", "2026-12-05T05:00:00+05:00"]
            # Empty stdin, with no blank or malformed JSON record.
            result = subprocess.run([sys.executable, str(SCRIPT), *args], text=True,
                                    input="", capture_output=True)
            self.assertEqual(result.returncode, 3)
            report = json.loads(result.stdout)
            self.assertEqual(report["runs"], 0)
            self.assertIsNone(report["first"])
            self.assertIsNone(report["last"])
            self.assertEqual([r["url"] for r in report["checks"]], list(TARGETS))
            for row in report["checks"]:
                self.assertIsNone(row["latest_ok"])
                self.assertEqual(row["incidents"], [])
                self.assertEqual((row["successes"], row["failures"], row["timeouts"]), (0, 0, 0))
                self.assertTrue(all(v is None for v in row["seconds"].values()))
            coverage = report["coverage"]
            self.assertTrue(coverage["no_samples"])
            self.assertIsNone(coverage["last_age_seconds"])
            self.assertIsNone(coverage["first_delay_seconds"])
            self.assertIsNone(coverage["stale"])
            self.assertEqual(coverage["gaps"], [] if minutes == 1 else [
                dict(after=batch(0)["utc"], until=batch(5)["utc"], seconds=300)])

    def test_silence_requires_valid_explicit_bounds_and_never_masks_bad_data(self):
        opts = ["--max-gap-seconds", "60", "--as-of", batch(5)["utc"]]
        for args, data in [([], ""), (opts, ""), (opts + ["--since", batch(6)["utc"]], ""),
                           (opts + ["--since", batch(5)["utc"]], ""),
                           (opts + ["--since", "2026-12-05T00:00:00"], ""),
                           (opts + ["--since", batch(0)["utc"]], "private-marker")]:
            result = subprocess.run([sys.executable, str(SCRIPT), *args], text=True,
                                    input=data, capture_output=True)
            self.assertEqual(result.returncode, 2)
            self.assertEqual(result.stdout, "")
            self.assertNotIn("private-marker", result.stderr)

    def test_invalid_start_rejects_out_of_window_data_without_echo(self):
        opts = ["--max-gap-seconds", "60", "--as-of", batch(5)["utc"]]
        for args in [["--since", batch(0)["utc"]], *[
                opts + ["--since", value] for value in
                ("private-marker", "2026-12-05T00:00:00", batch(4)["utc"])]]:
            result = run(batch(3), args=args)
            self.assertEqual(result.returncode, 2)
            self.assertEqual(result.stdout, "")
            self.assertNotIn("private-marker", result.stderr)

    def test_explicit_window_must_span_time_even_with_a_sample(self):
        sample = batch(5)
        opts = ["--max-gap-seconds", "60", "--as-of", sample["utc"], "--since"]
        for start in (sample["utc"], "2026-12-05T05:05:00+05:00"):
            with self.subTest(start=start):
                result = run(sample, args=opts + [start])
                self.assertEqual(result.returncode, 2)
                self.assertEqual(result.stdout, "")
        valid = run(sample, args=opts + [batch(4)["utc"]])
        self.assertEqual(valid.returncode, 0, valid.stderr)
        self.assertEqual(json.loads(valid.stdout)["coverage"]["first_delay_seconds"], 60)

    def test_repeated_bounds_cannot_hide_missing_coverage(self):
        opts = ["--since", batch(1)["utc"], "--as-of", batch(3)["utc"], "--max-gap-seconds", "60"]
        self.assertEqual(run(batch(2), args=opts).returncode, 0)
        for flag, value in [("--since", batch(0)["utc"]), ("--as-of", batch(5)["utc"]),
                            ("--max-gap-seconds", "30"), ("--since", "private-marker"),
                            ("--max-gap-seconds", "60")]:
            with self.subTest(flag=flag, value=value):
                result = run(batch(2), args=[f"{flag}={value}", *opts])
                self.assertEqual(result.returncode, 2)
                self.assertEqual(result.stdout, "")
                self.assertNotIn("private-marker", result.stderr)

    def test_invalid_coverage_inputs_fail_without_echo(self):
        for args in [["--as-of", batch(5)["utc"]], ["--max-gap-seconds", "60"],
                     *[["--max-gap-seconds", limit, "--as-of", stamp] for limit, stamp in [
                         ("0", batch(5)["utc"]), ("-1", batch(5)["utc"]),
                         ("private-marker", batch(5)["utc"]), ("60", "private-marker"),
                         ("60", "2026-12-05T00:05:00"), ("60", batch(1)["utc"])]]]:
            result = run(batch(2), args=args)
            self.assertEqual(result.returncode, 2)
            self.assertEqual(result.stdout, "")
            self.assertNotIn("private-marker", result.stderr)

    def test_ambiguous_fields_cannot_report_success_or_recovery(self):
        failed = batch(1)
        failed["checks"][0].update(ok=False, curl_exit=28)
        good = json.dumps(batch(2))
        for key, extra in [('utc', '"private-marker"'), ('ok', 'false'),
                           ('total', '"private-marker"'), ('checks', '[]')]:
            ambiguous = good.replace(f'"{key}":', f'"{key}": {extra}, "{key}":', 1)
            for prefix in ['', json.dumps(failed) + '\n']:
                with self.subTest(key=key, after_failure=bool(prefix)):
                    result = subprocess.run([sys.executable, str(SCRIPT)], text=True,
                                            capture_output=True, input=prefix + ambiguous)
                    self.assertEqual(result.returncode, 2)
                    self.assertEqual(result.stdout, "")
                    self.assertNotIn("private-marker", result.stderr)

    def test_reject_bad_evidence_without_echo(self):
        missing, invalid, unknown = batch(1), batch(2), batch(3)
        missing["checks"].pop()
        invalid["checks"][0]["seconds"]["total"] = "NaN"
        unknown["checks"][0]["url"] = "private-marker"
        for rows in [[], [batch(1), batch(1)], [missing], [invalid], [unknown]]:
            result = run(*rows)
            self.assertEqual(result.returncode, 2)
            self.assertEqual(result.stdout, "")
            self.assertNotIn("private-marker", result.stderr)


if __name__ == "__main__":
    unittest.main()
