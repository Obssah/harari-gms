"""Cut and re-encode the photographs of Harar for the citizen site (issue #1131; ADR-0045).

Usage: python -P tools/photos/prepare.py <originals> public/img/harar

<originals> holds one file per photograph, named as in SOURCES below: the
picture as downloaded from Wikimedia Commons (the 1920 px rendition is
enough). The originals are not kept in the repository; where each comes
from, its author and its licence are in docs/13-ux-design/photo-credits.md.

Each picture is opened, cropped, resized and written again as WebP and as
JPEG, so nothing but pixels travels: no EXIF, no colour profile, no
embedded thumbnail (threat model TM-15.4). Run it again only when a crop
changes; the files it writes are committed.
"""
import os
import sys

from PIL import Image

# name on the site: (original file, crop box as fractions of width and height, widths in px, WebP quality, JPEG quality)
# The wall is the hero, shown under a dark gradient, so it takes a lower quality and stays under 150 KB.
SOURCES = {
    'wall': ('Harar, mura presso la porta di buda 06.jpg', (0.0, 0.0, 1.0, 0.86), (1440, 800), 42, 47),
    'gate': ('Harar, porta shoa, 01.jpg', (0.10, 0.06, 0.90, 0.585), (800,), 72, 74),
    'house': ('Harar, casa tradizionale (anisa) 02.jpg', (0.12, 0.0, 0.88, 0.80), (640,), 66, 70),
    'wall-road': ('Harar, mura presso la porta sugudaat 01.jpg', (0.0, 0.0, 0.58, 0.68), (640,), 72, 74),
    # The top of the gate, upright, beside the sign-in forms (issue #1137): cut above the street, so nobody is in it.
    'gate-tall': ('Harar, porta shoa, 01.jpg', (0.27, 0.02, 0.71, 0.62), (720,), 64, 66),
}


def main(originals: str, out: str) -> None:
    for name, (file, box, widths, webp, jpeg) in SOURCES.items():
        picture = Image.open(os.path.join(originals, file)).convert('RGB')
        w, h = picture.size
        cut = picture.crop((round(w * box[0]), round(h * box[1]), round(w * box[2]), round(h * box[3])))
        for width in widths:
            small = cut.resize((width, round(cut.size[1] * width / cut.size[0])), Image.LANCZOS)
            # Pixels only: a new image from the raw bytes carries no EXIF, profile or thumbnail.
            clean = Image.frombytes('RGB', small.size, small.tobytes())
            base = os.path.join(out, f'{name}-{width}')
            clean.save(base + '.webp', 'WEBP', quality=webp, method=6)
            clean.save(base + '.jpg', 'JPEG', quality=jpeg, optimize=True, progressive=True)
            print(name, width, clean.size, os.path.getsize(base + '.webp'), os.path.getsize(base + '.jpg'))


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
