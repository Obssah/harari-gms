# ADR-0045: The sites carry the regional emblem, redrawn from the picture supplied; photographs of Harar are allowed

- **Status:** Accepted (obssa, 2026-12-24)
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0021, ADR-0044 (superseded in two rules); issue #1122; threat model §15; Q02, Q04

## Context
- **ADR-0044 ruled two things out:** no regional emblem until Q02 is answered, and no photographs (pictures drawn for the site only). The sites carried their own mark, a gold tile with a gate arch.
- **obssa supplied the emblem on 2026-12-24** as a picture (640 by 640) and asked that the sites carry it, changed as little as possible and drawn professionally. Asked how, obssa chose "a clean redraw, the same design". Asked about pictures, obssa chose "real photographs plus drawings".
- **The redraw already in the repository** (`docs/13-ux-design/brand/emblem-full.svg`, made by `tools/build_emblem.py`) is a modernised drawing in the site's colours. Side by side with the supplied picture it is visibly a different emblem, so it does not meet "the same design".
- **What must not get weaker:** nothing is loaded from another origin; the strict content security policy stays; the pages stay small on a slow line (ADR-0021); no picture carries a person who can be recognised.
- **Q02 stays open:** the client has not yet supplied the official vector or the rules for using the emblem. ⚠ needs the client's confirmation before go-live.

## Options considered
| Criterion (weight) | A. Keep the site's own mark until Q02 is answered | B. A vector traced from the supplied picture; free-licence photographs, credited | C. Use the supplied picture as it is, as a raster file |
|---|---|---|---|
| C1 Fit (20) | 2 — the owner asked for the emblem now | 5 — the emblem, unchanged in design, sharp at every size | 3 — the emblem, but soft when enlarged and on a white square |
| C2 Security (15) | 4 | 4 — a file of paths only, served from this site as an image | 4 |
| C3 LTS (10) | 4 | 4 — replaced by one file when the official vector comes | 2 — a new raster for every size and background |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 — a few hundred bytes | 3 — about 12 KB compressed, once, then kept; photographs cost more | 3 — larger than the vector at every size that looks sharp |
| C6 In-country (10) | 4 | 4 | 4 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 4 | 4 — two small scripts, kept in the repository | 3 — hand work at each size |
| **Score /100** | **74** | **82** | **67** |

## Decision
- **The sites carry the regional emblem.** It stands where the site's own mark stood: in the header and footer of the citizen site and beside the name on both consoles. The app icons and the favicon are made from it. This supersedes ADR-0044's rule "no regional emblem until Q02 is answered". The rest of ADR-0044 stands.
- **It is a vector traced from the supplied picture,** not drawn anew: the same shapes, in the picture's own six colours (sky, green, yellow, red, white, black). Nothing is added, removed, recoloured or rearranged.
  - `public/img/emblem.svg`: paths only, about 30 KB, about 12 KB compressed.
  - The supplied picture and the redraw at 1024 pixels are kept in `docs/13-ux-design/brand/`, and the scripts in `tools/emblem/`, so the redraw can be made again and compared (`docs/13-ux-design/brand/emblem-redraw.md`).
- **It is shown as an image from this site** (`<img src="/img/emblem.svg">`, with a content address in the link), with an empty `alt`: the name beside it says what it is. On a dark bar it sits on a white disc, as the picture has a white ground.
- **Photographs are allowed** on the citizen site and the staff sign-in page. This supersedes ADR-0044's rule "no stock photographs". The conditions:
  - only files under CC0, CC BY or CC BY-SA, or the client's own; the licence is read on the file's own page, not taken from a search result;
  - no person who can be recognised;
  - stored and served from this site, in a modern format with a fallback, within the budgets of ADR-0021;
  - author, licence and source listed in `docs/13-ux-design/photo-credits.md` and on a public "Photo credits" page.
  - No photograph is added by this decision's first change; they come with the home page obssa picks from the mockups.
- **The printed letter's letterhead keeps the site's own mark for now.** The PDF renderer has not been checked with the emblem's paths; a wrong emblem on a letter is worse than none.
- **Q02 is not closed.** When the client supplies the official vector, it replaces `public/img/emblem.svg`; the usage rules it comes with are then followed. The older modernised redraw is not used on the sites.

## Consequences
- **Positive:**
  - A visitor sees at once whose service this is.
  - One file serves every size, from the 16-pixel favicon to a splash screen.
  - The redraw can be repeated from the supplied picture with two commands.
- **Negative:**
  - A traced line is not the artist's line: at large sizes the small letters and the beads are slightly soft. The official vector (Q02) is the cure.
  - The emblem is used before the client has stated its usage rules. obssa decided this; Q02 stays on the list for go-live. ⚠
  - The header loads one more file (about 12 KB compressed, kept by the browser and by the offline worker).
  - Photographs add weight and a duty to keep credits right.
- **Follow-ups:** the names on the sites (their own change); the letterhead after a check of the PDF renderer; photographs and the credits page with the chosen home page; Q02.
