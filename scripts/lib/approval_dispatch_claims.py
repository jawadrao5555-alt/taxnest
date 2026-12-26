#!/usr/bin/env python3
"""Parse Approval Relay Dispatch JSON into TSV rows.

Empty body or {"claims":[]} means nothing to dispatch (poller success).
HTML / non-object payloads fail closed.
"""
from __future__ import annotations

import json
import re
import sys


def rows_from_body(raw: str) -> list[tuple[str, str, str, str]]:
    text = (raw or "").strip()
    if text == "":
        return []
    try:
        data = json.loads(text)
    except json.JSONDecodeError as exc:
        raise ValueError(f"relay body is not JSON: {exc}") from exc
    if isinstance(data, list):
        claims = data
    elif isinstance(data, dict):
        claims = data.get("claims")
        if claims is None:
            claims = []
        if not isinstance(claims, list):
            raise ValueError("relay claims must be a list")
    else:
        raise ValueError("relay body must be a JSON object or list")

    out: list[tuple[str, str, str, str]] = []
    for item in claims:
        if not isinstance(item, dict):
            raise ValueError("each claim must be an object")
        request = str(item.get("approval_request_id") or "").strip()
        pull = str(item.get("pull_number") or "").strip()
        sha = str(item.get("expected_head_sha") or "").strip()
        if not request:
            continue
        lease = item.get("dispatch_lease_id")
        if not (isinstance(lease, str) and re.fullmatch(r"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}", lease)
                and re.fullmatch(r"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}", request)
                and re.fullmatch(r"[1-9][0-9]*", pull) and re.fullmatch(r"[0-9a-f]{40}", sha)):
            raise ValueError("invalid dispatch binding")
        out.append((request, pull, sha, lease))
    return out


def main(argv: list[str]) -> int:
    path = argv[1] if len(argv) > 1 else "-"
    raw = sys.stdin.read() if path == "-" else open(path, encoding="utf-8").read()
    try:
        rows = rows_from_body(raw)
    except ValueError as exc:
        print(str(exc), file=sys.stderr)
        return 1
    for request, pull, sha, lease in rows:
        print(f"{request}\t{pull}\t{sha}\t{lease}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
