#!/usr/bin/env python3
"""Recompute weighted scores in ADR option tables and report mismatches.

Rows 'C1'..'C8' carry '(weight)'; each option cell starts with a 1-5 score
(a leading 'n/a → 4' counts as 4). The '**Score /100**' row is compared to
sum(weight*score)/5.
"""
import re, sys, pathlib

bad = 0
for f in sorted(pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else "docs/adr").glob("[0-9][0-9][0-9][0-9]-*.md")):
    rows, claimed = [], None
    for line in f.read_text().splitlines():
        cells = [c.strip() for c in line.strip().strip("|").split("|")]
        if not cells or not line.startswith("|"):
            continue
        m = re.match(r"C\d .*\((\d+)\)", cells[0])
        if m:
            w = int(m.group(1))
            scores = []
            for c in cells[1:]:
                s = re.search(r"(?:→\s*)?([1-5])\b", c.replace("n/a", ""))
                scores.append(int(s.group(1)) if s else None)
            rows.append((w, scores))
        elif "Score /100" in cells[0]:
            claimed = [int(re.sub(r"\D", "", c)) for c in cells[1:] if re.search(r"\d", c)]
    if f.name.startswith("0000") or not rows:
        continue
    weights = sum(w for w, _ in rows)
    calc = [round(sum(w * s[i] for w, s in rows) / 5) for i in range(len(rows[0][1]))]
    status = "OK" if calc == claimed and weights == 100 else "MISMATCH"
    if status != "OK":
        bad += 1
    print(f"{f.name}: weights={weights} calc={calc} claimed={claimed} {status}")
sys.exit(1 if bad else 0)
