"""Count Apache combined-log requests from stdin without retaining identifiers."""
import collections
import json
import re
import sys
from urllib.parse import urlsplit


def classify(line):
    match = re.search(r'"([A-Z]+) ([^ "]+) HTTP/[0-9.]+" ([0-9]{3}) ', line)
    if not match:
        return "unparsed"
    method, target, status = match.groups()
    try:
        path = urlsplit(target).path.lower()
    except ValueError:
        return "unparsed"
    category = "other"
    for prefix in ("api/agent", "api/app-version", "api", "pos", "fbr-pos", "login",
                   "download", "up", ".well-known/acme-challenge"):
        if path == "/" + prefix or path.startswith("/" + prefix + "/"):
            category = prefix
            break
    return " ".join((category, "read" if method in ("GET", "HEAD") else "write-or-other", status))


if __name__ == "__main__":
    counts = collections.Counter(classify(line) for line in sys.stdin)
    print(json.dumps(dict(total=sum(counts.values()), groups=counts), sort_keys=True))
    sys.exit(int(not counts or "unparsed" in counts))
