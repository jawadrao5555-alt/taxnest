"""Run this trusted standalone script BEFORE using a freshly extracted kit.

py -3 verify-unpacked.py field-kit.zip C:\\QA\\unpacked
py -3 verify-unpacked.py field-kit.zip --self-test

Keep the ZIP and verifier outside the extracted folder. This checks kit bytes
only. Source selection, installer approval and field evidence remain separate.
"""
import hashlib
import io
from pathlib import Path
import stat
import sys
import tempfile
import zipfile

PIN = "640c32c4c8b390266d800c2eae88b27ca0b164a8f66435d95c6871f02bbe58f2"


def trusted(raw):
    if hashlib.sha256(raw).hexdigest() != PIN:
        raise ValueError("Wrong archive for dc13b631")
    return zipfile.ZipFile(io.BytesIO(raw))


def check(archive, root):
    files = set(archive.namelist())
    dirs = {p.as_posix() for name in files for p in Path(name).parents}
    seen = set()

    def visit(path):
        info = path.lstat()
        if path.is_symlink() or getattr(info, "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT:
            raise ValueError("Linked entry")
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
        root = Path(temp)
        archive.extractall(root)
        check(archive, root)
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
                print("Extracted kit matches dc13b631 packet. Installer approval still required.")
    except (OSError, ValueError, zipfile.BadZipFile):
        sys.exit("STOP. Obtain a fresh trusted packet and clean extraction.")
