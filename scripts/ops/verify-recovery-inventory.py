#!/usr/bin/env python3
"""Validate a sanitized source/offsite recovery inventory.

The inventory contains metadata only. It deliberately never opens a backup,
connects to a database, reads application secrets, or contacts storage.

Supply a sanitized UTF-8 TSV on stdin or by path, without a header. Each row
contains a set ID, UTC capture time (YYYY-MM-DDTHH:MM:SSZ), scope, location,
unsigned 64-bit byte count, lowercase SHA-256 and relative member name.
Provide one source and one offsite row per required scope. Use --max-age-hours
for the approved age limit. A pass verifies metadata consistency only.
Verify the actual copies and rehearse restoration independently before
treating them as recoverable.
"""

from __future__ import annotations

import argparse
from collections.abc import Iterable
import hashlib
from datetime import datetime, timedelta, timezone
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
EMPTY_SHA256 = hashlib.sha256(b"").hexdigest()
SHA256 = re.compile(r"^[0-9a-f]{64}$")
TOKEN = re.compile(r"^[a-z0-9][a-z0-9._-]*$")
CAPTURED_AT_FORMAT = "%Y-%m-%dT%H:%M:%SZ"
FUTURE_SKEW = timedelta(minutes=5)
MAX_BYTE_COUNT = str((1 << 64) - 1)


def fail(message: str) -> None:
    raise ValueError(message)


def validate_name(value: str) -> None:
    path = PurePosixPath(value)
    if (
        not path.parts
        or value.startswith("/")
        or value.endswith("/")
        or path.as_posix() != value
        or "\\" in value
        or path.is_absolute()
        or any(part in {"", ".", ".."} for part in path.parts)
        or any(not TOKEN.fullmatch(part) for part in path.parts)
    ):
        fail("unsafe inventory name")


def parse_captured_at(value: str, line_number: int) -> datetime:
    try:
        captured_at = datetime.strptime(value, CAPTURED_AT_FORMAT).replace(tzinfo=timezone.utc)
    except ValueError:
        fail(f"line {line_number}: captured_at_utc must be canonical UTC YYYY-MM-DDTHH:MM:SSZ")
    if captured_at.strftime(CAPTURED_AT_FORMAT) != value:
        fail(f"line {line_number}: captured_at_utc must be canonical UTC YYYY-MM-DDTHH:MM:SSZ")
    return captured_at


def parse(
    lines: Iterable[str],
) -> tuple[dict[tuple[str, str], tuple[int, str, str]], str, datetime]:
    records: dict[tuple[str, str], tuple[int, str, str]] = {}
    members: dict[tuple[str, str], tuple[int, str]] = {}
    recovery_set: str | None = None
    captured_at: datetime | None = None
    for line_number, raw in enumerate(lines, 1):
        line = raw.removesuffix("\n").removesuffix("\r")
        if not line or line.startswith("#"):
            continue
        fields = line.split("\t")
        if len(fields) != 7:
            fail(f"line {line_number}: expected seven tab-separated fields")
        row_set, captured_at_text, scope, location, size_text, digest, name = fields
        if not TOKEN.fullmatch(row_set) or len(row_set) > 96:
            fail(f"line {line_number}: invalid recovery set identifier")
        row_captured_at = parse_captured_at(captured_at_text, line_number)
        if recovery_set is None:
            recovery_set = row_set
            captured_at = row_captured_at
        elif row_set != recovery_set:
            fail(f"line {line_number}: mixed recovery set identifiers")
        elif row_captured_at != captured_at:
            fail(f"line {line_number}: mixed recovery capture times")
        if scope not in REQUIRED_SCOPES:
            fail(f"line {line_number}: unknown recovery scope")
        if location not in LOCATIONS:
            fail(f"line {line_number}: invalid recovery location")
        if not size_text.isascii() or not size_text.isdecimal():
            fail(f"line {line_number}: invalid byte count")
        # Strip leading zeros and bound the value before integer conversion.
        decimal_size = size_text.lstrip("0")
        if not decimal_size:
            fail(f"line {line_number}: recovery member is empty")
        if len(decimal_size) > len(MAX_BYTE_COUNT) or (
            len(decimal_size) == len(MAX_BYTE_COUNT) and decimal_size > MAX_BYTE_COUNT
        ):
            fail(f"line {line_number}: byte count exceeds the unsigned 64-bit range")
        size = int(decimal_size)
        if not SHA256.fullmatch(digest):
            fail(f"line {line_number}: invalid sha256")
        if digest == EMPTY_SHA256:
            fail(f"line {line_number}: sha256 identifies empty content despite positive byte count")
        validate_name(name)
        key = (scope, location)
        if key in records:
            fail(f"line {line_number}: duplicate {scope}/{location} record")
        # A single archive can cover several scopes, but within one store
        # its relative name must identify the same bytes throughout the set.
        identity = (size, digest)
        if members.setdefault((location, name), identity) != identity:
            fail(f"line {line_number}: conflicting member metadata at {location}")
        records[key] = (size, digest, name)
    if recovery_set is None or captured_at is None:
        fail("recovery inventory is empty")
    # Check both row orders without treating independent stores as one tree.
    for location, name in members:
        if any((location, str(parent)) in members for parent in PurePosixPath(name).parents):
            fail(f"inventory member is both file and directory at {location}")
    return records, recovery_set, captured_at


def validate(
    records: dict[tuple[str, str], tuple[int, str, str]],
    captured_at: datetime,
    max_age_hours: int,
) -> timedelta:
    for scope in sorted(REQUIRED_SCOPES):
        missing = [location for location in sorted(LOCATIONS) if (scope, location) not in records]
        if missing:
            fail(f"missing {scope} evidence for: {', '.join(missing)}")
        source = records[(scope, "source")]
        offsite = records[(scope, "offsite")]
        if source[:2] != offsite[:2]:
            fail(f"{scope} source/offsite size or sha256 mismatch")
    # Scope parity above means each source also represents its offsite copy.
    sizes: dict[str, int] = {}
    for scope in REQUIRED_SCOPES:
        size, digest, _ = records[(scope, "source")]
        if sizes.setdefault(digest, size) != size:
            fail("conflicting sizes for the same sha256")
    now = datetime.now(timezone.utc)
    if captured_at > now + FUTURE_SKEW:
        fail("recovery capture time is in the future")
    age = max(now - captured_at, timedelta())
    if age > timedelta(hours=max_age_hours):
        fail(f"recovery set is older than the allowed {max_age_hours} hours")
    return age


class InventoryParser(argparse.ArgumentParser):
    def error(self, message: str) -> None:
        # Default argparse errors can echo private inventory paths or values.
        super().error("supply --max-age-hours once as an integer and at most one inventory path")


def main() -> int:
    parser = InventoryParser(
        description="Validate sanitized recovery coverage and source/offsite parity."
    )
    parser.add_argument(
        "inventory",
        nargs="?",
        help="TSV inventory path. Reads standard input when omitted.",
    )
    parser.add_argument(
        "--max-age-hours",
        required=True,
        action="append",
        type=int,
        help="Fail when the coherent recovery set is older than this explicit recovery policy.",
    )
    args = parser.parse_args()
    if len(args.max_age_hours) != 1:
        parser.error("ambiguous recovery age policy")
    max_age_hours = args.max_age_hours[0]
    try:
        if max_age_hours <= 0 or max_age_hours > 87600:
            fail("max age hours must be between 1 and 87600")
        if args.inventory is not None:
            with open(args.inventory, encoding="utf-8", newline="") as handle:
                records, recovery_set, captured_at = parse(handle)
        else:
            # Match file input even when the shell uses a permissive encoding.
            sys.stdin.reconfigure(encoding="utf-8", errors="strict", newline="")
            records, recovery_set, captured_at = parse(sys.stdin)
        age = validate(records, captured_at, max_age_hours)
    except (OSError, UnicodeError):
        print("ERROR: cannot read inventory as UTF-8", file=sys.stderr)
        return 1
    except ValueError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1
    print(
        "PASS: coherent recovery set "
        f"{recovery_set} covers {len(REQUIRED_SCOPES)} scopes with matching "
        f"source/offsite size and sha256; age_minutes={int(age.total_seconds() // 60)}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
