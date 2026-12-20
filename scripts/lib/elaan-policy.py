"""Resolve the reviewed release decision. Only machine fields cross SSH."""
import argparse
import hashlib
import importlib
import json
import re
import subprocess
from pathlib import Path

POLICY = "deploy/elaan-policy.json"
SPECS = ("deploy/elaan.yml", "deploy/elaan.yaml")
DRAFT = b"# ADMIN DRAFT ONLY"
SHA = re.compile("[a-f0-9]{40}")


def distinct(pairs):
    if len(dict(pairs)) != len(pairs):
        raise ValueError("duplicate policy field")
    return dict(pairs)


def validated_policy(raw, reviewed_base):
    policy = json.loads(raw, object_pairs_hook=distinct)
    required = {"mode", "base", "reason"}
    if not isinstance(policy, dict) or set(policy) not in (required, required | {"live_base"}):
        raise ValueError("expected mode, base and reason, with optional live_base")
    if not isinstance(policy["reason"], str) or not policy["reason"].strip():
        raise ValueError("release rationale required")
    if policy["base"] != reviewed_base or not SHA.fullmatch(reviewed_base):
        raise ValueError("stale release policy, review it against the current main SHA")
    if policy["mode"] not in ("internal", "deferred"):
        raise ValueError("unknown release policy")
    live_base = policy.get("live_base", reviewed_base)
    if "live_base" in policy and (
        policy["mode"] != "deferred" or not isinstance(live_base, str)
        or not SHA.fullmatch(live_base) or live_base == reviewed_base
    ):
        raise ValueError("explicit live_base requires a distinct exact SHA and a deferred decision")
    return policy["mode"], live_base


def validated_mode(raw, reviewed_base):
    # Historical notice review consumes the mode only.
    return validated_policy(raw, reviewed_base)[0]


def decision(target, reviewed_base=None):
    if not SHA.fullmatch(target):
        raise ValueError("full release SHA required")

    def git(*args):
        return subprocess.check_output(["git", *args])

    tracked = git("ls-tree", "--name-only", target, "--", POLICY, *SPECS).decode().splitlines()
    contents = {}
    for name in (POLICY, *SPECS):
        path = Path(name)
        if path.is_symlink() or path.exists() != (name in tracked):
            raise ValueError("release files differ from the approved tree")
        if name in tracked:
            contents[name] = git("show", target + ":" + name)
            if contents[name] != path.read_bytes():
                raise ValueError("modified release file")

    drafts = [contents[name] for name in SPECS if name in contents]
    if len(drafts) > 1:
        raise ValueError("ambiguous release notices")
    if POLICY not in contents:
        if drafts and DRAFT in drafts[0]:
            raise ValueError("replace pending draft before automatic publication")
        return "publish"

    # PR checks review against the event base. Deployment always checks the
    # actual parent of the owner workflow's exact squash, including on retries.
    deploy_review = reviewed_base is None
    if deploy_review:
        reviewed_base = git("show", "-s", "--format=%P", target).decode().strip()
    mode, live_base = validated_policy(contents[POLICY], reviewed_base)
    # PR review validates the event base and policy shape in a shallow checkout.
    # Deployment additionally proves the pinned live base belongs to the reviewed
    # main history. The server separately checks both live HEAD and deploy marker.
    if deploy_review and live_base != reviewed_base:
        if subprocess.run(
            ["git", "merge-base", "--is-ancestor", live_base, reviewed_base],
            check=False,
        ).returncode:
            raise ValueError("explicit live_base is not an ancestor of the reviewed main parent")
    if mode == "internal":
        if drafts:
            raise ValueError("internal releases cannot include a customer notice")
    elif mode == "deferred":
        if not drafts or not drafts[0].startswith(DRAFT + b"\n"):
            raise ValueError("deferred release needs a marked Admin draft")
        parser = importlib.import_module("elaan-spec-parse")
        raw = drafts[0].decode()
        spec = parser.parse_restricted_yaml(raw)
        if not spec["categories"] and re.search(r"^(category|categories)\s*:", raw, re.M):
            raise ValueError("empty category filter could widen the audience")
    digest = hashlib.sha256(contents[POLICY] + b"\0" + b"".join(drafts)).hexdigest()
    return "|".join((mode, live_base, target, digest))


if __name__ == "__main__":
    cli = argparse.ArgumentParser()
    cli.add_argument("target")
    cli.add_argument("--review-base")
    args = cli.parse_args()
    print(decision(args.target, args.review_base))
