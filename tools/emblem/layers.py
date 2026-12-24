"""Split the supplied emblem picture into one black-and-white mask per colour, for tracing.
usage: python -P layers.py <picture> <out dir>"""
import sys
from PIL import Image, ImageDraw, ImageFilter

SCALE = 4
PALETTE = {"white": (255, 255, 255), "sky": (108, 206, 245), "black": (21, 21, 21),
           "green": (77, 185, 80), "yellow": (239, 230, 34), "red": (234, 33, 43)}
src, out = sys.argv[1], sys.argv[2]
im = Image.open(src).convert("RGBA")
bg = Image.new("RGBA", im.size, (255, 255, 255, 255)); bg.alpha_composite(im)
im = bg.convert("RGB").resize((im.width * SCALE, im.height * SCALE), Image.Resampling.LANCZOS)
im = im.filter(ImageFilter.GaussianBlur(1.2))

pal = Image.new("P", (1, 1))
flat = [c for rgb in PALETTE.values() for c in rgb]
pal.putpalette(flat + flat[:3] * (256 - len(PALETTE)))
q = im.quantize(palette=pal, dither=Image.Dither.NONE)
# Speckles and the mixed pixels along edges go to the colour most common around them.
q = q.filter(ImageFilter.ModeFilter(13))

names = list(PALETTE)
idx = Image.frombytes("L", q.size, q.tobytes())
for i, name in enumerate(names):
    mask = idx.point(lambda v, i=i: 255 if v == i else 0)
    if name == "white":
        # The paper outside the emblem is not part of it: everything white that the corners reach.
        for corner in [(0, 0), (mask.width - 1, 0), (0, mask.height - 1), (mask.width - 1, mask.height - 1)]:
            if mask.getpixel(corner) == 255:
                ImageDraw.floodfill(mask, corner, 0)
    if name != "black":
        # Colours reach a little under the outlines, so no hairline shows between them.
        mask = mask.filter(ImageFilter.MaxFilter(7))
    # potrace traces the dark part.
    Image.eval(mask, lambda v: 255 - v).convert("1").save(f"{out}/{name}.png")
    print(name, mask.histogram()[255])
q.convert("RGB").save(f"{out}/quantised.png")
