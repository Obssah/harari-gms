# -*- coding: utf-8 -*-
"""Makes the installed app's icons and the favicon from the regional emblem (ADR-0045).

The emblem is public/img/emblem.svg, a vector redraw of the picture the
client supplied (docs/13-ux-design/brand/emblem-redraw.md). Pillow cannot
draw an SVG, so this takes a 1024-pixel picture of it on white, made by
opening the SVG in a browser at that size:

    python tools/make_app_icons.py docs/13-ux-design/brand/emblem-1024.png

writes public/icons/:
- icon-192.png, icon-512.png: the emblem on a white tile with rounded
  corners, clear around it ("any" in the manifest);
- icon-maskable-512.png: white to the edges, the emblem inside the middle
  80 % circle that Android may cut to any shape ("maskable");
- apple-touch-icon.png (180 px): white to the edges; iOS rounds the corners;
and public/favicon.ico (16, 32 and 48 px).

Needs Pillow.
"""
import sys
from pathlib import Path

from PIL import Image, ImageDraw

WHITE = (255, 255, 255, 255)
SUPER = 4
ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / 'public' / 'icons'


def emblem(path: Path, side: int) -> Image.Image:
    """The emblem picture, reduced to side pixels."""
    return Image.open(path).convert('RGBA').resize((side, side), Image.LANCZOS)


def tile_icon(source: Path, size: int) -> Image.Image:
    """A white tile with rounded corners, clear around it, the emblem at 88 % of its side."""
    big = size * SUPER
    tile = Image.new('RGBA', (big, big), (0, 0, 0, 0))
    ImageDraw.Draw(tile).rounded_rectangle([0, 0, big - 1, big - 1], radius=round(big * 0.22), fill=WHITE)
    tile = tile.resize((size, size), Image.LANCZOS)
    inner = round(size * 0.88)
    picture = Image.new('RGBA', (size, size), (0, 0, 0, 0))
    picture.paste(emblem(source, inner), ((size - inner) // 2, (size - inner) // 2))
    # Only where the tile is: the corners stay clear.
    return Image.composite(Image.alpha_composite(tile, picture), tile, tile.getchannel('A'))


def full_icon(source: Path, size: int, share: float) -> Image.Image:
    """White to the edges, the emblem centred at share of the side."""
    image = Image.new('RGBA', (size, size), WHITE)
    inner = round(size * share)
    image.alpha_composite(emblem(source, inner), ((size - inner) // 2, (size - inner) // 2))
    return image


def small(image: Image.Image) -> Image.Image:
    """The emblem has six colours and soft edges: 128 shades keep it and make the file a quarter of the size."""
    return image.quantize(colors=128, method=Image.Quantize.FASTOCTREE, dither=Image.Dither.NONE)


def main() -> None:
    source = Path(sys.argv[1])
    OUT.mkdir(parents=True, exist_ok=True)
    small(tile_icon(source, 192)).save(OUT / 'icon-192.png', optimize=True)
    small(tile_icon(source, 512)).save(OUT / 'icon-512.png', optimize=True)
    # The emblem's farthest point is 0.96 of its half side from its centre;
    # at 80 % of the icon it stays inside the middle 80 % circle.
    small(full_icon(source, 512, 0.80)).save(OUT / 'icon-maskable-512.png', optimize=True)
    small(full_icon(source, 180, 0.86)).save(OUT / 'apple-touch-icon.png', optimize=True)
    full_icon(source, 256, 0.96).save(ROOT / 'public' / 'favicon.ico', sizes=[(16, 16), (32, 32), (48, 48)])
    for path in sorted(OUT.iterdir()) + [ROOT / 'public' / 'favicon.ico']:
        print(path.name, path.stat().st_size)


if __name__ == '__main__':
    main()
