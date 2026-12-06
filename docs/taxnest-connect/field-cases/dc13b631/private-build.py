"""Run outside a fresh, private Windows checkout. Never install or publish."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys

SHA = "dc13b6317a2f95fbf86b2676ce918eb034f87937"


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def build(root, dest):
    require(sys.platform == "win32", "Use a private Windows x64 builder.")
    root, dest = root.resolve(strict=True), dest.resolve()
    require(root != dest and root not in dest.parents and not dest.exists(),
            "Choose a new manifest file outside the checkout.")
    agent = root / "pra-agent"
    env = dict(os.environ, CSC_IDENTITY_AUTO_DISCOVERY="false")
    require(not any(env.get(k) for k in ("CSC_LINK", "WIN_CSC_LINK", "GH_TOKEN", "GITHUB_TOKEN")),
            "Use an isolated unsigned QA builder without release credentials.")
    def read(*args):
        return subprocess.check_output(args, cwd=root, env=env, text=True).strip()
    require(Path(read("git", "rev-parse", "--show-toplevel")).resolve() == root and
            read("git", "rev-parse", "HEAD") == SHA, "Wrong source checkout.")
    require(not read("git", "status", "--porcelain", "--ignored", "--untracked-files=all"),
            "Use a fresh checkout including no ignored build outputs.")
    require(read("node", "-p", "process.version + '/' + process.arch") == "v22.23.2/x64",
            "Use Node 22.23.2 x64.")
    package = json.loads((agent / "package.json").read_text(encoding="utf8"))
    require(package["version"] == "1.13.54" and "--publish never" in package["scripts"]["build:win"],
            "Unexpected packaging configuration.")
    npm = shutil.which("npm.cmd")
    require(npm, "Install the matching Node distribution with npm.")
    for args in (["ci", "--ignore-scripts", "--no-audit", "--no-fund"], ["run", "build:win"]):
        subprocess.run([npm, *args], cwd=agent, env=env, check=True)
    require(not read("git", "status", "--porcelain", "--untracked-files=no"),
            "Tracked input changed during the build.")
    env["EXPECTED_PR_HEAD"] = SHA
    env.pop("GITHUB_STEP_SUMMARY", None)
    manifest = json.loads(read("node", "pra-agent/scripts/pr-package-evidence.js"))
    require(manifest["source_sha"] == SHA and manifest["version"] == "1.13.54",
            "Output identity mismatch.")
    with dest.open("x", encoding="utf8") as fp:
        json.dump(manifest, fp, indent=2)
    print("Private outputs are in pra-agent/dist. Independent manifest review is required.")


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit("Usage: py -3 private-build.py CLEAN_CHECKOUT NEW_PRIVATE_MANIFEST")
    try:
        build(Path(sys.argv[1]), Path(sys.argv[2]))
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        sys.exit("Build stopped. " + str(exc))
