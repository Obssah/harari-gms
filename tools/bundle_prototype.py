#!/usr/bin/env python3
"""Bundle design/prototype into one self-contained HTML file (fonts, SVGs, CSS, JS inlined)."""
import base64, pathlib, re
P = pathlib.Path(__file__).resolve().parent.parent / "design/prototype"
OUT = P.parent / "harari-gms-prototype.html"
def data_uri(path, mime):
    return f"data:{mime};base64," + base64.b64encode(path.read_bytes()).decode()
html = (P / "index.html").read_text(encoding="utf-8")
svgs = {f"assets/brand/{p.name}": data_uri(p, "image/svg+xml") for p in (P / "assets/brand").glob("*.svg")}
def inline_css(m):
    css = (P / m.group(1)).read_text(encoding="utf-8")
    css = re.sub(r"url\(\.\./(assets/fonts/[^)]+)\)", lambda f: f"url({data_uri(P / f.group(1), 'font/woff2')})", css)
    return f"<style>\n{css}\n</style>"
html = re.sub(r'<link rel="stylesheet" href="([^"]+)">', inline_css, html)
html = re.sub(r'<script src="([^"]+)"></script>', lambda m: "<script>\n" + (P / m.group(1)).read_text(encoding="utf-8").replace("</script", "<\\/script") + "\n</script>", html)
for k, v in svgs.items():
    html = html.replace(k, v)
OUT.write_text(html, encoding="utf-8")
print(OUT, round(OUT.stat().st_size / 1024), "KB")
