"""Private offline QA. Run with Python 3.10+ and a verified extracted kit.

python review-lanes.py KIT_DIRECTORY PRIVATE_WORKSHEETS_DIRECTORY
python review-lanes.py KIT_DIRECTORY --self-test

Keep completed redacted lane JSON files outside Git and outside the kit.
Exit 0 means all worksheets can go to independent review. Exit 3 means
at least one lane needs work. Neither result authorizes a transaction.
"""
import hashlib
import json
from pathlib import Path
import stat
import subprocess
import sys
import tempfile

SHA = "f5b6abb8035a1abfb8a5edfdf451eddc84271698"
DIGEST = "6bc56ffa5823ff311fa25b0cef4d79a39ee9e3db1e99403095551c2d5ac6c1ad"
LANES = ("lab_ims", "fbr_di", "pra_eims")
READY = "packet_ready_for_independent_review"


def pinned_source(path):
    with path.open("rb") as stream:
        raw = stream.read(65537)
    if len(raw) > 65536 or hashlib.sha256(raw).hexdigest() != DIGEST:
        raise ValueError()
    return raw.decode("utf-8")


def review(source, folder):
    results = {}
    for lane in LANES:
        sheet = folder / (lane + ".json")
        try:
            info = sheet.lstat()
            if not stat.S_ISREG(info.st_mode) or info.st_size > 2048:
                raise ValueError()
            with sheet.open("rb") as stream:
                raw = stream.read(2049)
            # Execute the verified snapshot for every lane. Reopening the path
            # after hashing could run a replacement with access to private input.
            # Only pinned public-to-the-kit code goes in argv, never worksheets.
            proc = subprocess.run(
                [sys.executable, "-I", "-B", "-c", source, "check",
                 "--expected-sha", SHA, "--lane", lane],
                input=raw, capture_output=True, timeout=10)
            if proc.returncode not in (0, 3):
                raise ValueError()
            result = json.loads(proc.stdout)
            if (result["release_authorized"] is not False or result["candidate"] != SHA
                    or result["lane"] != lane or (proc.returncode == 0) != (result["conclusion"] == READY)):
                raise ValueError()
            results[lane] = result
        except FileNotFoundError:
            results[lane] = {"conclusion": "missing"}
        except (OSError, ValueError, KeyError, TypeError, subprocess.TimeoutExpired):
            results[lane] = {"conclusion": "invalid_or_unreadable"}
    return results


def exercise(kit, source):
    with tempfile.TemporaryDirectory() as temp:
        folder = Path(temp)
        ims = (kit / "lab_ims.json").read_bytes()
        (folder / "lab_ims.json").write_bytes(ims)
        (folder / "fbr_di.json").write_bytes(ims)
        copy = folder / "validator.py"
        copy.write_bytes(source.encode("utf-8"))
        snapshot = pinned_source(copy)
        copy.write_text("raise SystemExit(2)", encoding="utf-8")
        try:
            pinned_source(copy)
        except ValueError:
            pass
        else:
            raise ValueError("Replaced validator passed digest verification")
        first = review(snapshot, folder)
        if [first[k]["conclusion"] for k in LANES] != [
                "no_field_evidence", "invalid_or_unreadable", "missing"]:
            raise ValueError()
        (folder / "lab_ims.json").write_bytes(ims.replace(SHA.encode(), b"0" * 40))
        (folder / "fbr_di.json").write_bytes(b"PRIVATE_TEST_MARKER" * 200)
        (folder / "pra_eims.json").write_bytes((kit / "pra_eims.json").read_bytes())
        second = review(snapshot, folder)
        if ([second[k]["conclusion"] for k in LANES] != [
                "invalid_or_unreadable", "invalid_or_unreadable", "no_field_evidence"]
                or "PRIVATE_TEST_MARKER" in json.dumps(second)):
            raise ValueError()


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    try:
        kit = Path(sys.argv[1])
        source = pinned_source(kit / "scripts" / "connect-field-evidence.py")
        if sys.argv[2] == "--self-test":
            exercise(kit, source)
            print("Synthetic checks passed. No field acceptance.")
        else:
            lanes = review(source, Path(sys.argv[2]))
            print(json.dumps({"lanes": lanes, "release_authorized": False}, indent=2))
            sys.exit(0 if all(r["conclusion"] == READY for r in lanes.values()) else 3)
    except (OSError, ValueError):
        sys.exit("STOP. Verify the pinned kit and validator.")
