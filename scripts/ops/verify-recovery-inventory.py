#!/usr/bin/env python3
"""Validate a sanitized source/offsite recovery inventory.

The inventory contains metadata only. It deliberately never opens a backup,
connects to a database, reads application secrets, or contacts storage.
"""

from __future__ import annotations

import argparse
from pathlib import PurePosixPath
import re
import sys


REQUIRED_SCOPES = {
    "application_config",
    "database",
    "release",
    "tls_config",
    "uploads",
    "web_config",
}
LOCATIONS = {"source", "offsite"}
SHA256 = re.compile(r"^[0-9a-f]{64}$")
TOKEN = re.compile(r"^[a-z0-9][a-z0-9._-]*$")


def fail(message: str) -> None:
    raise ValueError(message)


def validate_name(value: str) -> None:
    path = PurePosixPath(value)
    if (
        not value
        or value.startswith("/")
        or value.endswith("/")
        or "//" in value
        or "\\" in value
        or path.is_absolute()
        or any(part in {"", ".", ".."} for part in path.parts)
        or any(not TOKEN.fullmatch(part) for part in path.parts)
    ):
        fail(f"unsafe inventory name: {value!r}")


def parse(lines: list[str]) -> dict[tuple[str, str], tuple[int, str, str]]:
    records: dict[tuple[str, str], tuple[int, str, str]] = {}
    for line_number, raw in enumerate(lines, 1):
        line = raw.rstrip("\n")
        if not line or line.startswith("#"):
            continue
        fields = line.split("\t")
        if len(fields) != 5:
            fail(f"line {line_number}: expected five tab-separated fields")
        scope, location, size_text, digest, name = fields
        if scope not in REQUIRED_SCOPES:
            fail(f"line {line_number}: unknown recovery scope: {scope!r}")
        if location not in LOCATIONS:
            fail(f"line {line_number}: invalid recovery location: {location!r}")
        if not size_text.isascii() or not size_text.isdecimal():
            fail(f"line {line_number}: invalid byte count")
        size = int(size_text)
        if size <= 0:
            fail(f"line {line_number}: recovery member is empty")
        if not SHA256.fullmatch(digest):
            fail(f"line {line_number}: invalid sha256")
        validate_name(name)
        key = (scope, location)
        if key in records:
            fail(f"line {line_number}: duplicate {scope}/{location} record")
        records[key] = (size, digest, name)
    return records


def validate(records: dict[tuple[str, str], tuple[int, str, str]]) -> None:
    for scope in sorted(REQUIRED_SCOPES):
        missing = [location for location in sorted(LOCATIONS) if (scope, location) not in records]
        if missing:
            fail(f"missing {scope} evidence for: {', '.join(missing)}")
        source = records[(scope, "source")]
        offsite = records[(scope, "offsite")]
        if source[:2] != offsite[:2]:
            fail(f"{scope} source/offsite size or sha256 mismatch")


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Validate sanitized recovery coverage and source/offsite parity."
    )
    parser.add_argument(
        "inventory",
        nargs="?",
        help="TSV inventory path. Reads standard input when omitted.",
    )
    args = parser.parse_args()
    try:
        if args.inventory:
            with open(args.inventory, encoding="utf-8", newline="") as handle:
                lines = handle.readlines()
        else:
            lines = sys.stdin.readlines()
        records = parse(lines)
        validate(records)
    except (OSError, ValueError) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1
    print(
        "PASS: recovery inventory covers "
        f"{len(REQUIRED_SCOPES)} scopes with matching source/offsite size and sha256"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
