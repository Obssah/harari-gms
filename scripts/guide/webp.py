"""Turns the guide's screenshots into the WebP files the guides serve (issues #1248, #1249).

Usage: python scripts/guide/webp.py <png-dir> <out-dir> [max-width]

Each <png-dir>/<name>.png becomes <out-dir>/<name>.webp, at most max-width
pixels wide (default 1440), at quality 82. Needs Pillow built with WebP.
"""

import sys
from pathlib import Path

from PIL import Image


def main() -> int:
    if len(sys.argv) not in (3, 4):
        print(__doc__)
        return 2
    source, target = Path(sys.argv[1]), Path(sys.argv[2])
    max_width = int(sys.argv[3]) if len(sys.argv) == 4 else 1440
    target.mkdir(parents=True, exist_ok=True)
    for png in sorted(source.glob("*.png")):
        with Image.open(png) as image:
            picture = image.convert("RGB")
            if picture.width > max_width:
                height = round(picture.height * max_width / picture.width)
                picture = picture.resize((max_width, height), Image.Resampling.LANCZOS)
            out = target / (png.stem + ".webp")
            picture.save(out, "WEBP", quality=82, method=6)
            print(f"{out}  {picture.width}x{picture.height}  {out.stat().st_size // 1024} KB")
    return 0


if __name__ == "__main__":
    sys.exit(main())
