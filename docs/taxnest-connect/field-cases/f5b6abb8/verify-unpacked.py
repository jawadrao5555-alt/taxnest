"""Run this trusted standalone script BEFORE using a freshly extracted kit.

py -3 verify-unpacked.py field-kit.zip C:\\QA\\unpacked
py -3 verify-unpacked.py field-kit.zip --self-test

Keep the ZIP and verifier outside the extracted folder. This checks kit bytes
only. Source selection, installer approval and field evidence remain separate.
"""
import hashlib
import io
import os
from pathlib import Path
import stat
import sys
import tempfile
import zipfile

PIN = "bc1ef1e02cea6d378b8e0aace508221d976d115e693dd17b9f56de52fea2abd5"


def trusted(raw):
    if hashlib.sha256(raw).hexdigest() != PIN:
        raise ValueError("Wrong archive for f5b6abb8")
    return zipfile.ZipFile(io.BytesIO(raw))


def plain_entry(path):
    info = path.lstat()
    if stat.S_ISLNK(info.st_mode) or getattr(info, "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT:
        raise ValueError("Linked entry")
    return info


def check(archive, root):
    # Inspect each component before traversing it. Resolving first hides junctions.
    if ".." in root.parts:
        raise ValueError("Use a direct extraction path")
    root = root.absolute()
    for parent in reversed(root.parents):
        plain_entry(parent)
    files = set(archive.namelist())
    dirs = {p.as_posix() for name in files for p in Path(name).parents}
    seen = set()

    def visit(path):
        info = plain_entry(path)
        name = path.relative_to(root).as_posix()
        if stat.S_ISDIR(info.st_mode) and name in dirs:
            for entry in path.iterdir():
                visit(entry)
        elif (name in files and stat.S_ISREG(info.st_mode) and info.st_nlink == 1
              and info.st_size == archive.getinfo(name).file_size
              and path.read_bytes() == archive.read(name)):
            seen.add(name)
        else:
            raise ValueError("Unexpected or changed entry")

    visit(root)
    if seen != files:
        raise ValueError("Incomplete extraction")


def rejected(fn):
    try:
        fn()
    except ValueError:
        return
    raise RuntimeError("Negative control passed unexpectedly")


def exercise(raw, archive):
    rejected(lambda: trusted(raw + b"x"))
    with tempfile.TemporaryDirectory() as temp:
        base = Path(temp).resolve()
        root = base / "real" / "kit"
        archive.extractall(root)
        check(archive, root)
        rejected(lambda: check(archive, root / ".." / "kit"))
        if os.name == "posix":
            alias = base / "alias"
            alias.symlink_to(root.parent, target_is_directory=True)
            rejected(lambda: check(archive, alias / "kit"))
        script = root / "private-build.py"
        script.write_bytes(b"x" * script.stat().st_size)
        rejected(lambda: check(archive, root))
        script.write_bytes(archive.read(script.name))
        (root / "extra").touch()
        rejected(lambda: check(archive, root))
        (root / "extra").unlink()
        script.unlink()
        rejected(lambda: check(archive, root))


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    try:
        data = Path(sys.argv[1]).read_bytes()
        with trusted(data) as kit:
            if sys.argv[2] == "--self-test":
                exercise(data, kit)
                print("Self-test passed. No operator folder checked.")
            else:
                check(kit, Path(sys.argv[2]))
                print("Extracted kit matches f5b6abb8 packet. Installer approval still required.")
    except (OSError, ValueError, zipfile.BadZipFile):
        sys.exit("STOP. Obtain a fresh trusted packet and clean extraction.")
