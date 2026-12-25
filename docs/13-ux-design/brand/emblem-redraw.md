# The emblem on the sites: how the redraw is made

ADR-0045; issue #1122. The emblem on the sites is a vector traced from the picture obssa supplied on 2026-12-24. It is not the older modernised drawing (`emblem-full.svg`), which is kept for the record and is not used on the sites.

## Files

| File | What it is |
|---|---|
| `docs/13-ux-design/brand/emblem-supplied.png` | The picture as supplied, 640 by 640 |
| `public/img/emblem.svg` | The redraw: six filled paths, one per colour, on a 1280 grid |
| `docs/13-ux-design/brand/emblem-1024.png` | The redraw at 1024 pixels on white; the app icons and the favicon are made from it |
| `tools/emblem/layers.py` | Splits the picture into one black-and-white mask per colour |
| `tools/emblem/trace.js` | Traces each mask and writes the SVG |
| `tools/make_app_icons.py` | Makes `public/icons/*.png` and `public/favicon.ico` |

## Colours

| Name | Value |
|---|---|
| Sky | `#6CCEF5` |
| Green | `#4DB950` |
| Yellow | `#EFE622` |
| Red | `#EA212B` |
| White | `#FFFFFF` |
| Black | `#151515` |

These are read from the supplied picture. They are the emblem's colours, not the site's palette, and are used nowhere else.

## Making it again

1. **Masks.** `python -P tools/emblem/layers.py docs/13-ux-design/brand/emblem-supplied.png <masks dir>`. Needs Pillow. The picture is enlarged four times, each pixel is given the nearest of the six colours, speckles are smoothed, and the white outside the emblem is cleared.
2. **Trace.** In an empty directory, `npm install potrace@2.1.8`. Then `node tools/emblem/trace.js <masks dir> public/img/emblem.svg <that directory> 1 1280`. The paths are written as relative whole numbers, which keeps the file near 30 KB.
3. **Render.** Open the SVG in a browser at 1024 by 1024 on white and save it as `emblem-1024.png`.
4. **Icons.** `python -P tools/make_app_icons.py docs/13-ux-design/brand/emblem-1024.png`.
5. **Compare.** Put the supplied picture and the redraw side by side at the same size. Every element must be there, in place and in its colour: the bead arc, the dove whose wings carry the scales, the two pans, the globe, the rising sun, the wall and gate, the gear, the coffee branch and the lettering.

## Rules of use

- Never recolour, crop, stretch or add to it.
- On a dark ground it sits on a white disc.
- It is always beside the name of the service; its `alt` is empty for that reason.
- When the client supplies the official vector (Q02), that file replaces `public/img/emblem.svg` and this page is brought up to date.

## In printed documents (issue #1148, 2026-12-25)

- The letterhead of every PDF sets `public/img/emblem.svg` inline (`resources/views/pdf/letterhead.blade.php`), so a new emblem file changes the sites and the printed documents together.
- **Check the PDF renderer whenever the file, dompdf or php-svg-lib changes:** `php tools/emblem/check_pdf.php <out.pdf>`. It writes one page with the letterhead's emblem at 14 mm and the emblem at 80 mm twice, from the SVG and from `emblem-1024.png`. The two must look the same: every element there, in place and in its colour.
- Checked on 2026-12-25 with dompdf 3.1.6 and php-svg-lib 1.0.2: the same to the eye; the emblem is drawn in under a tenth of a second on a laptop and adds about 24 KB to a PDF.
- The file must stay paths only (`<svg>` and `<path>`): `tests/Database/PrintLetterheadTest.php` refuses anything else, because the PDF renderer reads it.
