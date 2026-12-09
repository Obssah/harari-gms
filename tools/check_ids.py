#!/usr/bin/env python3
"""Catch numbering collisions when two people work in parallel.

Checks:
- every ADR number is used by exactly one file, and the ADR index lists every ADR (and only existing files)
- question IDs (Qnn, Qnna, LQ-nn) are unique in docs/00-open-questions.md
- assumption IDs (Ann) are unique in docs/00-assumptions.md
- risk IDs (Rnn) are defined once in docs/01-research/risks.md

Exit code 1 on any problem. See docs/00-collaboration.md ("Numbers and IDs").
"""
import re
import sys
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
problems = []


def dupes(ids, where):
    for i, n in Counter(ids).items():
        if n > 1:
            problems.append(f"{where}: {i} is defined {n} times")


# ADRs
adr_dir = ROOT / "docs" / "adr"
files = sorted(p.name for p in adr_dir.glob("[0-9][0-9][0-9][0-9]-*.md") if not p.name.startswith("0000"))
dupes([f[:4] for f in files], "docs/adr")
index = (adr_dir / "README.md").read_text(encoding="utf-8")
linked = re.findall(r"^\| \[(\d{4})\]\(([^)]+)\)", index, flags=re.M)
dupes([n for n, _ in linked], "docs/adr/README.md index")
linked_files = {f for _, f in linked}
for f in files:
    if f not in linked_files:
        problems.append(f"docs/adr/README.md: {f} is missing from the index")
for n, f in linked:
    if not (adr_dir / f).exists():
        problems.append(f"docs/adr/README.md: index row {n} points to missing file {f}")
    elif f[:4] != n:
        problems.append(f"docs/adr/README.md: index row {n} points to {f}")

# Questions and assumptions: first column of table rows
def first_col_ids(path, pattern):
    text = (ROOT / path).read_text(encoding="utf-8")
    return re.findall(rf"^\| ({pattern}) \|", text, flags=re.M)

dupes(first_col_ids("docs/00-open-questions.md", r"Q\d+[a-z]?|LQ-\d+"), "docs/00-open-questions.md")
dupes(first_col_ids("docs/00-assumptions.md", r"A\d+"), "docs/00-assumptions.md")

# Risks: table rows "| Rn |" and list items "- **Rn "
risks = (ROOT / "docs/01-research/risks.md").read_text(encoding="utf-8")
rids = re.findall(r"^\| (R\d+) \|", risks, flags=re.M) + re.findall(r"^- \*\*(R\d+) ", risks, flags=re.M)
dupes(rids, "docs/01-research/risks.md")

for p in problems:
    print(f"::error::{p}")
print(f"check_ids: {len(files)} ADRs, {len(problems)} problem(s)")
sys.exit(1 if problems else 0)
