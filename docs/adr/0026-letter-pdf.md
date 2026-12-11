# ADR-0026: Letter PDFs with dompdf and embedded Noto fonts, QR codes with chillerlan/php-qrcode

- **Status:** Proposed (2026-12-11). Needs obssa's acceptance.
- **Date:** 2026-12-11
- **Deciders:** Obssa
- **Related:** ADR-0002, ADR-0013, ADR-0020, ADR-0021, ADR-0022; notifications.md §8; screen-index.md C15, E04, A21; feature-matrix.md FM-059; i18n.md §6.1; Q02, Q102, Q103, Q104; issues #272, #274, #276, #278

## Context
Letters, part a to c (#272, #274, #276), freeze each letter's content as JSON, with its SHA-256 and a verification code, and serve it on `/api/v1`. E04 and FM-059 ask for the letter as a **PDF**:
- on the letterhead
- with the Ethiopian date and the Gregorian date beside it
- with **Ge'ez text rendered correctly and the fonts embedded** (C15: "Ge'ez fonts embedded in PDF")
- with a **QR code** that opens a public page confirming the letter's hash and date (notifications.md §8)

Two things shape the choice:
- **The script.** Ge'ez (Ethiopic) is a syllabary: each syllable is its own Unicode code point (U+1200–U+137F and the supplements), drawn without the contextual shaping or reordering that Arabic or the Indic scripts need. A renderer therefore needs a font with the glyphs and correct embedding, not an OpenType shaping engine. This was checked in this session: dompdf 3.1.6 rendered an Amharic paragraph with Noto Sans Ethiopic; the text extracted from the PDF matched the input; and a picture of the page showed the right syllables.
- **The servers.** The application servers run PHP only, with no Node.js or browser, and CI's PHP has no GD extension (ci.yml installs pgsql, pdo_pgsql, redis, sodium, intl and mbstring). Nothing may call a service outside Ethiopia (CLAUDE.md).

The repository already depends on `chillerlan/php-qrcode` 5.0.5 (MIT or Apache-2.0) through `filament/filament`. Its SVG output needs no GD.

## Options considered
| Criterion (weight) | A. dompdf (LGPL-2.1, pure PHP) drawing a Blade view, with Noto Sans and Noto Sans Ethiopic TTFs embedded; the QR code as an SVG from chillerlan/php-qrcode | B. mPDF (GPL-2.0-only; requires ext-gd) with its own HTML dialect | C. Headless Chromium through spatie/browsershot (needs Node.js, Puppeteer and a browser on each server) | D. TCPDF 7 (LGPL-3.0-or-later; now a wrapper over tc-lib-pdf, requires ext-curl) |
|---|---|---|---|---|
| C1 Fit (20) | 4 — renders Ge'ez and Latin from one Blade view, with fonts embedded and subset; CSS support is partial, but enough for a one-page letter | 4 — the same, with its own HTML/CSS subset | 5 — full CSS, exactly as a browser draws it | 3 — a drawing API; HTML support is thin |
| C2 Security (15) | 4 — remote files, PHP and JavaScript turned off; fonts read only from resources/fonts | 4 — similar switches | 2 — a full browser on the application server, with its own patch cycle | 3 — an older code base; curl for remote images |
| C3 LTS (10) | 4 | 4 | 4 | 2 — in transition to tc-lib-pdf |
| C4 i18n (10) | 4 — Ethiopic needs no shaping; checked in this session | 5 — also shapes complex scripts | 5 | 4 |
| C5 Low bandwidth (10) | 4 — subset fonts keep a letter to a few tens of KB | 4 | 4 | 4 |
| C6 In-country (10) | 5 — runs on the application server; no outside call | 5 | 5 | 5 |
| C7 Local devs (10) | 5 — Composer only; no GD, Node.js or browser | 4 — needs GD | 2 — Node.js, Puppeteer and a browser on every machine and in CI | 4 |
| C8 Team strength (15) | 4 — Blade and CSS, as in the rest of the application | 3 | 3 | 3 |
| **Score /100** | **84** | **81** | **75** | **68** |

## Decision
We will draw letter PDFs with **dompdf** (`dompdf/dompdf` ^3.1) from a Blade view, and the QR code with **chillerlan/php-qrcode** as an SVG data URI.
- **Fonts:**
  - Noto Sans (Latin) and Noto Sans Ethiopic, Regular and Bold, as TTF files in `resources/fonts`, with their SIL Open Font License texts.
  - They are embedded and subset in every PDF; no system font is used.
  - The fonts come from the Noto project's published hinted TTFs.
- **dompdf settings:**
  - remote files off; PHP and JavaScript off
  - chroot limited to `resources/fonts`
  - the font metric cache in `storage/framework/cache/dompdf`
- **What is drawn (Q104):**
  - The PDF is drawn **on request from the issued content**. No PDF is stored, so the hash stays the hash of the content, and the verification is the same whichever copy of the PDF is shown.
  - The letter carries:
    - a text letterhead: the region's name and the system's name. There is no emblem until Q02 answers whether the emblem may be used.
    - the reference and the date
    - the paragraphs as issued, each in its own language, with a note in the letter's language naming any paragraph's language that differs (Q103)
    - the QR code, the check address, the verification code, and the content's SHA-256
- **The QR code** encodes `https://{GMS_CITIZEN_HOST}/letters/{code}`. That address sends the reader to `/{locale}/letters/{code}` in their language, a page that says:
  - whether a letter has this code
  - the day it was issued, in the Ethiopian calendar with the Gregorian beside it
  - its hash
  - whether it is the newest copy

  It never shows the content, the case or the person (citizen.verify_letter, Q102). The page is plain now and is styled with the citizen pages in Phase 2.
- **Where:**
  - The filer downloads the PDF on `/api/v1` with the case proof (`downloadLetter`).
  - Printing for collection at an office (notifications.md §8, paper filers) uses the same renderer from the staff console when C15's screen is built.

## Consequences
- **Positive:**
  - Ge'ez renders correctly with the fonts embedded, and nothing outside the application server is called.
  - No new PHP extension, runtime or service.
  - Changing the look of the letter changes no hash and needs no letter issued again.
- **Negative / risks (and mitigation):**
  - **dompdf's CSS is partial** (no flexbox or grid). Mitigation: the layout is a simple one-column page with one table; tests check what is printed, and a picture of a sample letter is reviewed by eye.
  - **The PDF of an old letter changes if the template changes.** Mitigation: the content, its hash and its code do not change, and the check page confirms those. A changed letterhead (for example, the emblem once Q02 allows it) applies to every letter drawn after.
  - **Drawing on request costs CPU** (about a second for the first letter in a process, as measured in the tests). Mitigation: the download shares the case rate limit (`citizen-case`), and the font metrics are cached.
  - **LGPL-2.1.** We use dompdf unmodified through Composer, which the LGPL allows. ⚠ The licence obligations for a government system that is not distributed to others need confirmation by the client's legal adviser.
- **Follow-ups:**
  - the emblem on the letterhead once Q02 is answered
  - English on request (notifications.md §8; Q103)
  - the staff console's print button (C15)
  - styling the check page with the citizen pages (Phase 2)

## Sources
- dompdf/dompdf v3.1.6 package metadata: licence LGPL-2.1, requires ext-dom and ext-mbstring. https://repo.packagist.org/p2/dompdf/dompdf.json (read 2026-12-11).
- mpdf/mpdf v8.3.2 package metadata: licence GPL-2.0-only, requires ext-gd and ext-mbstring. https://repo.packagist.org/p2/mpdf/mpdf.json (read 2026-12-11).
- tecnickcom/tcpdf 7.0.29 package metadata: licence LGPL-3.0-or-later, requires ext-curl and tecnickcom/tc-lib-pdf. https://repo.packagist.org/p2/tecnickcom/tcpdf.json (read 2026-12-11).
- spatie/browsershot 5.5.4 package metadata. https://repo.packagist.org/p2/spatie/browsershot.json (read 2026-12-11). It drives Chromium through Puppeteer (Node.js).
- chillerlan/php-qrcode 5.0.5 in `composer.lock` (required by filament/filament): licence MIT or Apache-2.0.
- Noto Sans and Noto Sans Ethiopic hinted TTFs and the OFL texts: https://github.com/notofonts/notofonts.github.io (fonts/NotoSans, fonts/NotoSansEthiopic), https://github.com/notofonts/ethiopic and https://github.com/notofonts/latin-greek-cyrillic (OFL.txt), read 2026-12-11.
- The Unicode Standard, Ethiopic block (U+1200–U+137F). The statement that Ethiopic needs no contextual shaping was checked here by rendering, as described in the Context.
