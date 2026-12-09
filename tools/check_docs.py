#!/usr/bin/env python3
"""Repository policy checks run in CI (and locally: `python3 tools/check_docs.py`).

1. Every relative Markdown link in README.md and docs/ resolves to a file.
2. The prototype loads nothing from the network: no http(s) URLs in
   src=, href= on <link>/<script>, CSS url(), or @import. (Privacy by default,
   brief rule 5; low bandwidth.)
3. No banned third-party code anywhere outside docs/: trackers, analytics SDKs,
   reCAPTCHA/hCaptcha/Turnstile, Cloudflare scripts (brief rules 5 and 6).
Exit code 1 on any finding.
"""
import pathlib, re, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
SKIP_DIRS = {".git", "node_modules"}
problems = []

def files(base, exts):
    for p in base.rglob("*"):
        if p.is_file() and p.suffix in exts and not (SKIP_DIRS & set(p.parts)):
            yield p

# 1. Relative links
for md in [ROOT / "README.md", *files(ROOT / "docs", {".md"})]:
    if md.name == "0000-template.md":
        continue
    for m in re.finditer(r"\]\(([^)#\s]+)(#[^)]*)?\)", md.read_text(encoding="utf-8")):
        target = m.group(1)
        if re.match(r"^[a-z]+:", target):
            continue
        if not (md.parent / target).resolve().exists():
            problems.append(f"broken link: {md.relative_to(ROOT)} -> {target}")

# 2. Prototype must not fetch anything external
EXTERNAL = re.compile(
    r"""(?:src\s*=\s*["']https?://|<link[^>]+href\s*=\s*["']https?://|url\(\s*["']?https?://|@import\s+(?:url\()?["']?https?://|fetch\(\s*["']https?://)""",
    re.I)
for f in files(ROOT / "design", {".html", ".css", ".js"}):
    if f.name == "harari-gms-prototype.html":
        continue  # generated bundle; checked through its sources
    for n, line in enumerate(f.read_text(encoding="utf-8").splitlines(), 1):
        if EXTERNAL.search(line):
            problems.append(f"external resource: {f.relative_to(ROOT)}:{n}")

# 3. Banned third-party code (docs may discuss these, code may not use them)
BANNED = re.compile(
    r"google-analytics\.com|googletagmanager\.com|gtag\(|google\.com/recaptcha|grecaptcha|recaptcha/api|hcaptcha\.com|challenges\.cloudflare\.com|"
    r"cdnjs\.cloudflare\.com|fonts\.googleapis\.com|fonts\.gstatic\.com|connect\.facebook\.net|"
    r"sentry\.io|segment\.(?:io|com)|mixpanel\.com|hotjar\.com|amplitude\.com",
    re.I)
for base in [ROOT / "design", ROOT / "tests", ROOT / "tools", ROOT / ".github"]:
    if not base.exists():
        continue
    for f in files(base, {".html", ".css", ".js", ".ts", ".tsx", ".json", ".py", ".php", ".yml", ".yaml"}):
        if f == pathlib.Path(__file__).resolve():
            continue
        if f.name in {"package-lock.json", "harari-gms-prototype.html"}:
            continue
        for n, line in enumerate(f.read_text(encoding="utf-8", errors="ignore").splitlines(), 1):
            if BANNED.search(line):
                problems.append(f"banned third-party reference: {f.relative_to(ROOT)}:{n}")

for p in problems:
    print(p)
print(f"check_docs: {len(problems)} problem(s)")
sys.exit(1 if problems else 0)
