"""Offline, read-only review of one release notice. Never publishes or grants release.

Example from repo root (use independently reviewed scope, not values copied
from the notice):
  python3 scripts/ops/check-release-audience.py BASE_SHA HEAD_SHA pos --category hotel

Use --whole-product only for benefits available to every company on that product.
If eligibility depends on a module, plan or individual company, this format
cannot express it. Hold that copy for separate targeted review. A match still
requires checking actual feature availability, recipient preview, earlier
notices, read state and the normal protected deployment checks.
"""
import argparse
import importlib
from pathlib import Path
import re
import subprocess
import sys
import unicodedata

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts/lib"))
parser = importlib.import_module("elaan-spec-parse")


def committed_notice(sha):
    if not re.fullmatch("[0-9a-f]{40}", sha):
        raise ValueError("use full base and candidate commit IDs")
    def git(*args):
        return subprocess.check_output(["git", *args], cwd=ROOT, encoding="utf-8")

    paths = git("ls-tree", "--name-only", sha, "--", "deploy/elaan.yml",
                "deploy/elaan.yaml").splitlines()
    if not paths:
        policy = importlib.import_module("elaan-policy")
        if git("ls-tree", "--name-only", sha, "--", policy.POLICY).strip() == policy.POLICY:
            parent = git("show", "-s", "--format=%P", sha).strip()
            if policy.validated_mode(git("show", sha + ":" + policy.POLICY), parent) == "internal":
                return {"internal": True, "points": []}
    if len(paths) != 1:
        raise ValueError("expected exactly one committed notice")
    raw = git("show", sha + ":" + paths[0])
    notice = parser.parse_restricted_yaml(raw)
    # The deployment parser drops empty filters. Preserve the author's explicit
    # targeting intent for candidate review without rejecting historical copy.
    notice["declared_categories"] = any(
        match and match.group(1) in ("category", "categories")
        for match in map(parser.KEY_RE.match, raw.splitlines())
    )
    return notice


def normalized(points):
    # Compare only. Keep original display text, Urdu joining controls, numbers
    # and internal punctuation intact. Ignore display direction and sentence ends.
    ignored = dict.fromkeys(map(ord, "\u061c\u200b\u200e\u200f\ufeff"
                                "\u202a\u202b\u202c\u202d\u202e\u2066\u2067\u2068\u2069"))
    keys = set()
    for point in points:
        text = unicodedata.normalize("NFC", point.translate(ignored).casefold())
        keys.add(" ".join(text.split()).rstrip(" .!?…۔؟"))
    return keys


def preview(candidate):
    """Synthetic product/category examples for new notices with category storage.
    Mirrors AppUpdate::recipientCategories. No tenant lookup or delivery proof.
    """
    targets = set(candidate["categories"])
    result = {}
    for product, audiences in (("pos", ("pos", "all")), ("fbrpos", ("fbr_pos", "all")), ("di", ("di",))):
        eligible = candidate["audience"] in audiences
        keys = parser.DI_CATEGORIES if product == "di" else parser.POS_CATEGORIES
        profiles = {key: {key} for key in sorted(keys)}
        if product != "di":
            profiles["hotel+food"] = {"hotel", "restaurant"}
        result[product] = {
            label: eligible and (not targets or bool(keys & targets))
            for label, keys in profiles.items()
        }
    return result


def review(previous, candidate, product, categories, *, include_hotel_outlets=False):
    problems = []
    targets = set(candidate["categories"])
    extra_hotels = "restaurant" in targets and "hotel" not in targets
    if extra_hotels and not include_hotel_outlets:
        problems.append("restaurant also reaches hotels with food outlets. Hold unless the benefit "
                        "applies there too and --include-hotel-outlets confirms that scope")
    if include_hotel_outlets and not extra_hotels:
        problems.append("--include-hotel-outlets only applies to restaurant targeting without hotel")
    # The legacy wire value "all" means exactly both POS panels. Require
    # reviewers to name that pair explicitly rather than supply a wildcard.
    audiences = {"pos": "pos", "fbr_pos": "fbr_pos", "di": "di", "pos+fbr_pos": "all"}
    if product not in audiences:
        problems.append("reviewed scope is not representable by the deployment format")
    if candidate["audience"] != audiences.get(product):
        problems.append("committed audience differs from reviewed product")
    if candidate.get("declared_categories") and not candidate["categories"]:
        problems.append("empty category filter would reach the whole product; specify targets or omit the filter")
    if set(candidate["categories"]) != set(categories):
        problems.append("committed categories differ from reviewed scope")
    if any(not category.strip() for category in categories):
        problems.append("blank category")
    # Retitling or changing the audience must not replay the previous release.
    current = normalized(candidate["points"])
    if "" in current:
        problems.append("customer copy contains an empty notice point")
    if len(current) != len(candidate["points"]):
        problems.append("customer copy repeats a point within this notice")
    if normalized(previous["points"]) & current:
        problems.append("customer copy repeats a point from the base release")
    return problems


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("base")
    cli.add_argument("candidate")
    cli.add_argument("product", help="pos (PRA), fbr_pos, di or explicitly pos+fbr_pos")
    cli.add_argument("--prior-release", action="append", default=[], metavar="SHA",
                     help="Also compare this pinned earlier release. Repeat for each reviewed release.")
    scope = cli.add_mutually_exclusive_group(required=True)
    scope.add_argument("--category", action="append", help="repeat for each reviewed category")
    scope.add_argument("--whole-product", action="store_true")
    cli.add_argument("--include-hotel-outlets", action="store_true",
                     help="Confirm the reviewed restaurant benefit also applies to hotel food outlets. "
                          "Review only, does not change recipients.")
    args = cli.parse_args()
    try:
        previous = committed_notice(args.base)
        candidate = committed_notice(args.candidate)
        if candidate.get("internal"):
            raise ValueError("internal release has no customer audience to preview")
        problems = review(previous, candidate, args.product, args.category or [],
                          include_hotel_outlets=args.include_hotel_outlets)
        current = normalized(candidate["points"])
        history = list(dict.fromkeys(sha for sha in args.prior_release if sha != args.base))
        has_copy = bool(previous["points"])
        for sha in history:
            earlier = committed_notice(sha)
            has_copy = has_copy or bool(earlier["points"])
            if normalized(earlier["points"]) & current:
                problems.append(f"customer copy repeats a point from prior release {sha}")
        if not has_copy:
            problems.append("internal base has no copy. Include the previous customer release with --prior-release")
    except (OSError, ValueError, subprocess.CalledProcessError) as exc:
        cli.error(str(exc))
    print("Candidate", args.candidate, "audience", candidate["audience"],
          "categories", ",".join(candidate["categories"]) or "(unrestricted)")
    print("Compared base", args.base, "and additional releases:", ", ".join(history) or "none")
    print("Synthetic profiles only. Verify category storage, plan, module and language separately.")
    for product, profiles in preview(candidate).items():
        for allowed in (True, False):
            names = [name for name, match in profiles.items() if match == allowed]
            print(product, "included" if allowed else "excluded", ", ".join(names) or "(none)")
    if problems:
        for problem in problems:
            print("HOLD:", problem)
        return 1
    print("Scope matches. Check other history, Admin batches, recipient eligibility and release gates.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
