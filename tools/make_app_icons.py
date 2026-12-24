# -*- coding: utf-8 -*-
"""Draws the installed app's icons from the site's own mark (issue #1110).

The mark is resources/views/components/citizen/mark.blade.php: a gold tile,
an arch, a door and a star on a 40-unit grid. It is drawn here with the same
geometry, four times larger and then reduced, so the edges are smooth.

    python tools/make_app_icons.py

writes public/icons/:
- icon-192.png, icon-512.png: the rounded gold tile on a clear background
  ("any" in the manifest);
- icon-maskable-512.png: gold to the edges, the drawing inside the middle
  80 % circle that Android may cut to any shape ("maskable");
- apple-touch-icon.png (180 px): gold to the edges; iOS rounds the corners.

Needs Pillow. The regional emblem is not used (Q02).
"""
from pathlib import Path

from PIL import Image, ImageDraw

GOLD = (0xF2, 0xB9, 0x3B, 255)
TEAL = (0x07, 0x3F, 0x43, 255)
SUPER = 4
OUT = Path(__file__).resolve().parent.parent / 'public' / 'icons'


def draw_mark(draw: ImageDraw.ImageDraw, scale: float, dx: float, dy: float) -> None:
    """The arch, door and star of the 40-unit mark, at scale, moved by dx, dy."""

    def p(x: float, y: float) -> tuple[float, float]:
        return (dx + x * scale, dy + y * scale)

    width = 3.2 * scale
    half = width / 2
    # The arch: two posts and the half circle over them (centre 20,19; radius 9).
    for x in (11, 29):
        draw.line([p(x, 19), p(x, 31)], fill=TEAL, width=round(width))
        for y in (19, 31):  # round ends, and a smooth join with the arch
            cx, cy = p(x, y)
            draw.ellipse([cx - half, cy - half, cx + half, cy + half], fill=TEAL)
    (ax, ay), r = p(20, 19), 9 * scale
    draw.arc([ax - r - half, ay - r - half, ax + r + half, ay + r + half], 180, 360, fill=TEAL, width=round(width))
    # The door: a block with a half circle on top (centre 20,22.5; radius 3.5).
    (lx, ty), (rx, by) = p(16.5, 22.5), p(23.5, 31)
    draw.rectangle([lx, ty, rx, by], fill=TEAL)
    (ex, ey), er = p(20, 22.5), 3.5 * scale
    draw.pieslice([ex - er, ey - er, ex + er, ey + er], 180, 360, fill=TEAL)
    # The star (centre 20,9.5; radius 1.6).
    (sx, sy), sr = p(20, 9.5), 1.6 * scale
    draw.ellipse([sx - sr, sy - sr, sx + sr, sy + sr], fill=TEAL)


def tile_icon(size: int) -> Image.Image:
    """The mark as it is: a gold tile with rounded corners, clear around it."""
    big = size * SUPER
    image = Image.new('RGBA', (big, big), (0, 0, 0, 0))
    draw = ImageDraw.Draw(image)
    scale = big / 40
    draw.rounded_rectangle([0, 0, big - 1, big - 1], radius=11 * scale, fill=GOLD)
    draw_mark(draw, scale, 0, 0)
    return image.resize((size, size), Image.LANCZOS)


def full_icon(size: int) -> Image.Image:
    """Gold to the edges, the drawing smaller and centred, for a mask or iOS's own corners."""
    big = size * SUPER
    image = Image.new('RGBA', (big, big), GOLD)
    draw = ImageDraw.Draw(image)
    # 10.5/512 of the side per unit keeps the farthest point of the drawing
    # (16.5 units from its centre) inside the middle 80 % circle.
    scale = big * 10.5 / 512
    draw_mark(draw, scale, big / 2 - 20 * scale, big / 2 - 20.25 * scale)
    return image.resize((size, size), Image.LANCZOS)


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    tile_icon(192).save(OUT / 'icon-192.png', optimize=True)
    tile_icon(512).save(OUT / 'icon-512.png', optimize=True)
    full_icon(512).save(OUT / 'icon-maskable-512.png', optimize=True)
    full_icon(180).convert('RGB').save(OUT / 'apple-touch-icon.png', optimize=True)
    for path in sorted(OUT.iterdir()):
        print(path.name, path.stat().st_size)


if __name__ == '__main__':
    main()
