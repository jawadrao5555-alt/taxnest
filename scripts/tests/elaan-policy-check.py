"""Exercise the actual announcement preflight with disposable Git and local transport."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
CI = (ROOT / "scripts/ci-deploy-production.sh").read_text()
GATE = CI[CI.index("ELAAN_POLICY=$("):CI.index('\nif [ "$LIVE_HEAD_BEFORE" = "$TARGET_SHA" ]')]
COPY = "title: Bell\naudience: pos\npoints:\n  - Check the bell\n"


class ReleasePolicy(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.cwd = Path(temp.name)
        (self.cwd / "deploy").mkdir()
        self.policy = self.cwd / "deploy/elaan-policy.json"
        self.spec = self.cwd / "deploy/elaan.yml"
        self.marker = self.cwd / "marker"
        self.calls = self.cwd / "calls"
        lib = self.cwd / "scripts/lib"
        lib.mkdir(parents=True)
        for name in ("elaan-policy.py", "elaan-record.sh", "elaan-spec-parse.py"):
            shutil.copy(ROOT / "scripts/lib" / name, lib)
        (lib.parent / "elaan-insert.sh").write_text("echo insert >> calls\n")
        self.git("init", "-q")
        self.base = self.commit()
        self.marker.write_text("12|" + self.base + "\n")

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.cwd, text=True).strip()

    def commit(self):
        self.git("add", ".")
        self.git("-c", "user.name=Fixture", "-c", "user.email=test@example.invalid",
                 "commit", "-qm", "fixture", "--allow-empty")
        return self.git("rev-parse", "HEAD")

    def prepare(self, mode, **policy_fields):
        self.policy.write_text(json.dumps(dict(mode=mode, base=self.base, reason="reviewed",
                                               **policy_fields)))
        if mode == "deferred":
            self.spec.write_text("# ADMIN DRAFT ONLY\n" + COPY)
        return self.commit()

    def gate(self, target, live=None, *, ok=True, skip=0, transport='bash -c "$1"'):
        script = f"""
set -uo pipefail
ROOT=$PWD
LIVE_DEPLOY_MARKER=$ROOT/marker
TARGET_SHA={target}
LIVE_HEAD_BEFORE={live or self.base}
NO_ELAAN={skip}
fail() {{ echo "$*" >&2; exit 1; }}
step() {{ :; }}
run_ssh() {{ {transport}; }}
elaan_freshness_check() {{ echo freshness >> calls; }}
""" + GATE
        run = subprocess.run(["bash", "-c", script], cwd=self.cwd, text=True, capture_output=True)
        self.assertEqual(run.returncode == 0, ok, run.stdout + run.stderr)
        return run.stdout

    def test_deferred_retry_requires_identical_preexisting_proof(self):
        target = self.prepare("deferred")
        self.assertIn("DECISION_VERIFIED deferred|", self.gate(target))
        record = self.cwd / "marker.decisions" / target
        stamp = record.stat().st_mtime_ns
        self.gate(target)
        self.gate(target, target)  # checkout finished but marker not yet advanced
        self.marker.write_text("13|" + target + "\n")
        self.gate(target, target)
        self.assertEqual(stamp, record.stat().st_mtime_ns)
        record.write_text("wrong")
        self.gate(target, target, ok=False)
        record.unlink()
        self.gate(target, target, ok=False)
        self.assertFalse(self.calls.exists())

    def test_recovery_requires_exact_live_head_and_marker(self):
        old_live = self.base
        self.base = self.commit()  # merged but never deployed
        target = self.prepare("deferred", live_base=old_live)
        self.gate(target, target, ok=False)  # cannot mint a receipt after checkout
        self.gate(target, self.base, ok=False)  # reviewed parent is not live
        self.marker.write_text("13|" + self.base + "\n")
        self.gate(target, old_live, ok=False)  # stale marker even when live HEAD matches
        self.marker.write_text("12|" + old_live + "\n")
        self.assertIn(f"DECISION_VERIFIED deferred|{old_live}|{target}|",
                      self.gate(target, old_live))
        self.gate(target, target)  # only the identical recorded decision may retry
        self.assertFalse(self.calls.exists())

    def test_recovery_rejects_nonancestor_and_nondeferred_policy(self):
        tree = self.git("rev-parse", "HEAD^{tree}")
        unrelated = self.git("-c", "user.name=Fixture", "-c", "user.email=test@example.invalid",
                             "commit-tree", tree, "-m", "unrelated root")
        self.base = self.commit()
        self.marker.write_text("12|" + unrelated + "\n")
        self.gate(self.prepare("deferred", live_base=unrelated), unrelated, ok=False)
        self.spec.unlink()
        self.gate(self.prepare("internal", live_base=unrelated), unrelated, ok=False)
        self.assertFalse(self.calls.exists())

    def test_internal_and_marker_failures(self):
        target = self.prepare("internal")
        self.gate(target, ok=False, skip=1)
        self.gate(target, ok=False, transport="echo ELAAN_EXISTS")
        self.gate(target, ok=False, transport="exit 1")
        self.assertIn("DECISION_VERIFIED internal|", self.gate(target))
        self.marker.write_text("13|" + "0"*40)
        self.gate(target, ok=False)
        self.marker.unlink()
        self.gate(target, ok=False)
        self.assertFalse(self.calls.exists())

    def test_normal_insert_then_freshness(self):
        self.spec.write_text(COPY)
        self.gate(self.commit())
        self.assertEqual(self.calls.read_text().splitlines(), ["insert", "freshness"])

    def test_no_implicit_or_stale_decision(self):
        target = self.prepare("deferred")
        self.policy.unlink()
        self.gate(target, ok=False)  # local drift
        self.gate(self.commit(), ok=False)  # orphan draft
        self.gate(self.prepare("deferred"), ok=False)  # stale parent
        self.assertFalse(self.calls.exists())

    def test_retry_reconciles_changed_locked_dependencies_after_partial_checkout(self):
        start = CI.index('if [ "$LIVE_HEAD_BEFORE" = "$TARGET_SHA" ]')
        retry = CI[start:CI.index('\nelse\n  if ! git cat-file', start)] + '\nfi'
        for changed in (False, True, "skipped-parent"):
            if changed:
                (self.cwd / 'composer.lock').write_text(str(changed))
            old_live = self.base
            if changed == "skipped-parent":
                self.base = self.commit()  # Composer changed in the skipped commit
            recovery = {"live_base": old_live} if changed == "skipped-parent" else {}
            target = self.prepare("deferred", **recovery)
            decision = self.gate(target, old_live).split("DECISION_VERIFIED ")[1].split()[0]
            self.gate(target, target)
            script = f"""
set -uo pipefail
TARGET_SHA={target}
LIVE_HEAD_BEFORE={target}
ELAAN_POLICY='{decision}'
step() {{ :; }}
fail() {{ exit 1; }}
remote_apply() {{ echo "OPCACHE_RESET_OK $*"; }}
""" + retry
            output = subprocess.check_output(["bash", "-c", script], cwd=self.cwd, text=True)
            self.assertIn(f"OPCACHE_RESET_OK 0 {int(bool(changed))} 1", output)
            self.assertFalse(self.calls.exists())
            # Give the next fixture a new dependency delta and marker.
            self.base = target
            self.marker.write_text("14|" + target)

    def test_invalid_mode(self):
        self.gate(self.prepare("skip"), ok=False)
        self.assertFalse(self.calls.exists())

    def test_internal_cannot_carry_copy(self):
        self.spec.write_text(COPY)
        self.gate(self.prepare("internal"), ok=False)
        self.assertFalse(self.calls.exists())


if __name__ == "__main__":
    # PR checkout is shallow. Check its pinned base here and verify the actual
    # squash parent independently during deployment.
    if os.environ.get("GITHUB_EVENT_NAME") == "pull_request":
        pr = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())["pull_request"]
        subprocess.run(["python3", "scripts/lib/elaan-policy.py", pr["head"]["sha"],
                        "--review-base", pr["base"]["sha"]], cwd=ROOT, check=True)
    unittest.main()
