#!/usr/bin/env python3
"""Offline reviewer worksheet for one Connect sandbox original. Accept only redacted fields."""
import argparse
import json
import re
import sys


LANES = {
    "lab_ims": "ims_local_accepted",
    "fbr_di": "accepted",
    "pra_eims": "pra_accepted",
}
OBS = {
    "origin": ("not_run", "simulation", "enrolled_sandbox"),
    "owner_scope": ("unconfirmed", "confirmed"),
    "approved_mapping": ("unconfirmed", "confirmed"),
    "target_isolation": ("unconfirmed", "confirmed"),
    "outbound_attempts": ("unobserved", "zero", "one", "multiple"),
    "original_recovery": ("unobserved", "matched", "different"),
    "qr_comparison": ("unobserved", "matched", "different"),
    "physical_receipt": ("unobserved", "first_print_only", "reprinted_same_original", "failed"),
    "restricted_evidence_review": ("unreviewed", "reviewed"),
}
MAX_BYTES = 2048


def require(value):
    if not value:
        # Neither input field names/values nor parse exceptions belong in the output.
        raise ValueError("Invalid redacted field record.")


def distinct(pairs):
    values = dict(pairs)
    require(len(values) == len(pairs))
    return values


def template(sha, lane):
    require(type(sha) is str and re.fullmatch("[0-9a-f]{40}", sha))
    require(lane in LANES)
    return {
        "schema": 1, "candidate": sha, "lane": lane,
        **{key: values[0] for key, values in OBS.items()},
        "response": "unobserved",
        "ims_central": "unknown" if lane == "lab_ims" else "not_applicable",
    }


def assess(raw, sha, lane):
    expected = template(sha, lane)
    require(len(raw) <= MAX_BYTES)
    data = json.loads(raw.decode("ascii"), object_pairs_hook=distinct)
    require(type(data) is dict and data.keys() == expected.keys())
    require(type(data["schema"]) is int and data["schema"] == 1)
    require(data["candidate"] == sha and data["lane"] == lane)
    for key, permitted in OBS.items():
        require(type(data[key]) is str and data[key] in permitted)
    require(data["response"] in ("unobserved", "uncertain", "rejected", LANES[lane]))
    require(data["ims_central"] in (("unknown", "verified_original") if lane == "lab_ims" else ("not_applicable",)))
    require(data["origin"] != "not_run" or data == expected)
    if data["origin"] == "enrolled_sandbox":
        require(all(data[key] == "confirmed" for key in ("owner_scope", "approved_mapping", "target_isolation")))
    final = data["response"] == LANES[lane]
    require(data["ims_central"] != "verified_original" or (final and data["original_recovery"] == "matched"
            and data["restricted_evidence_review"] == "reviewed"))
    require(data["physical_receipt"] not in ("first_print_only", "reprinted_same_original") or final)
    require(data["qr_comparison"] != "matched" or final)

    # No unsigned self-report, including a complete one, attests the provider or grants release.
    if data["origin"] != "enrolled_sandbox":
        conclusion = "no_field_evidence"
    elif not final or data["outbound_attempts"] != "one" or data["original_recovery"] != "matched":
        conclusion = "hold_for_original_reconciliation"
    elif data["qr_comparison"] != "matched" or data["restricted_evidence_review"] != "reviewed":
        conclusion = "evidence_incomplete"
    elif data["physical_receipt"] == "failed" or (data["physical_receipt"] != "reprinted_same_original"
            and lane in ("lab_ims", "pra_eims")):
        conclusion = "physical_print_unverified"
    else:
        conclusion = "packet_ready_for_independent_review"
    return {
        "lane": lane, "candidate": sha, "conclusion": conclusion,
        "physical_receipt": data["physical_receipt"] if data["origin"] == "enrolled_sandbox" else "unobserved",
        "ims_central": data["ims_central"] if data["origin"] == "enrolled_sandbox" else expected["ims_central"],
        "release_authorized": False,
    }


class SafeParser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, "Invalid command, lane, or option. Use --help.\n")


def main():
    parser = SafeParser(description=__doc__)
    parser.add_argument("command", choices=("template", "check"))
    parser.add_argument("--expected-sha", required=True, help="Exact source SHA independently verified by the reviewer")
    parser.add_argument("--lane", required=True, choices=LANES)
    args = parser.parse_args()
    try:
        if args.command == "template":
            result = template(args.expected_sha, args.lane)
            rc = 0
        else:
            result = assess(sys.stdin.buffer.read(MAX_BYTES + 1), args.expected_sha, args.lane)
            rc = 0 if result["conclusion"] == "packet_ready_for_independent_review" else 3
    except (ValueError, TypeError, RecursionError, UnicodeError):
        print("Invalid field worksheet. Supply only the template's redacted values.", file=sys.stderr)
        return 2
    print(json.dumps(result, indent=2))
    return rc


if __name__ == "__main__":
    sys.exit(main())
