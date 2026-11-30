"""Build the claude.ai artifact copy of the app from index.html.

The artifact host wraps the page in its own <html>/<head>/<body>, so this
strips those wrapper tags and writes dist/tdd-payments.html.

Usage:  python scripts/build_artifact.py
"""
from pathlib import Path

root = Path(__file__).resolve().parent.parent
src = (root / "index.html").read_text(encoding="utf-8")

wrappers = [
    '<!DOCTYPE html>\n<html lang="en">\n<head>\n<meta charset="utf-8">\n'
    '<meta name="viewport" content="width=device-width,initial-scale=1">\n',
    "</head>\n<body>\n",
    "</body>\n</html>\n",
]
out = src
for w in wrappers:
    if out.count(w) != 1:
        raise SystemExit(f"Expected wrapper not found exactly once: {w[:40]!r}")
    out = out.replace(w, "" if w.startswith(("<!DOCTYPE", "</body")) else "\n")

dest = root / "dist" / "tdd-payments.html"
dest.parent.mkdir(exist_ok=True)
dest.write_text(out, encoding="utf-8")
print(f"Wrote {dest.relative_to(root)}")
