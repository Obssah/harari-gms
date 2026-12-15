# Citizen site: design refresh (December 2026)

What changed in the look of the citizen site, and why (issue #986). The screens, their order, their texts' meaning and what they do are unchanged; only the presentation moved on. The prototype in `design/prototype/` stays as the Gate D record and was not changed.

## Aims
- A first page that tells a citizen at once what the service is, that it is free and safe, and what to do next.
- One visual language across every citizen page: rounded cards, soft shadows, clear focus rings, a footer that always sits at the bottom.
- Nothing that costs privacy, speed or accessibility: no new colours, no web fonts beyond the local Noto Sans 400 and 700, no images from other sites, no new script.

## What is new
| Part | Change |
|---|---|
| Header | The site's own mark (a gold tile with a Jugol gate arch, `components/citizen/mark.blade.php`) beside the text wordmark. It is **not** the regional emblem, which waits for permission (Q02). Languages as a pill group. |
| Home hero (A01) | A deep teal band with a faint diamond lattice drawn in CSS, a "free public service" label, a larger heading, a gold *File a grievance* button and an outlined *Track my grievance* button, and three promises as small icon lines (no trackers, data stays in Ethiopia, anonymous if you wish). On wide screens a sample receipt card shows what the citizen keeps; it is decoration and hidden from screen readers. |
| Home tasks | The three task cards lift over the hero, each with an icon tile and an arrow. On phones they become compact rows (icon, text, arrow). |
| How it works | New three-step band: tell us what happened, keep your receipt, follow it to the end. |
| Promises | One white card, two columns on wide screens, a green tick per promise. |
| Every page | Larger corner radius and soft shadows on cards, choices, summaries and messages; a 4 px focus ring on fields beside the existing outline; chosen options tinted teal. |
| Emergency (A02b) | Each number card shows a phone icon. |
| Footer | A teal band with the mark, the privacy line and the links; it sits at the bottom on short pages. |

Icons are inline SVG from `components/citizen/icon.blade.php` (stroke, `currentColor`, `aria-hidden`), so they follow the text colour in dark mode, high contrast and forced colours.

## Kept as before
- The structure the tests rely on (task list, links, headings, landmarks), the skip link, the hotline strip and the language switcher's markup.
- Dark mode, `prefers-contrast: more`, forced colours and print: the new layer sits before those blocks, adds its own dark and reduced-motion rules, and the final print block still restores every token.
- Content Security Policy: no inline styles; the lattice and phone icon are `data:` SVGs, which `img-src 'self' data:` already allows.

## Contrast of the new text colours
Checked by the WCAG formula against the darkest and lightest backgrounds each text can sit on.

| Text | On | Ratio |
|---|---|---|
| White at 90 % (hero lead) | `#0B5E63` | 6.43:1 |
| White at 88 % (promise lines) | `#0B5E63` | 6.22:1 |
| White at 75 % (footer region name) | `#073F43` | 7.28:1 |
| `#7A4E00` (receipt card label) | `#FFFDF6` | 7.07:1 |
| `#F2B93B` (hero label, on its own solid pill) | `#073F43` | 6.54:1 |

## New texts
`home.eyebrow`, `home.trust.*`, `home.how*` and `home.sample_code` were added in English and Amharic; Afaan Oromoo and Harari are empty and fall back until the translators fill them.

## Part 2: file and track pages (issue #988)
The same look carried to the pages a citizen spends most time on. What each page asks and does is unchanged.

| Page | Change |
|---|---|
| Is this the right place? (A02) | A teal header band with a "before you start" label. The choices are cards with an icon tile, two columns on wide screens; the two that can be filed here carry a green "You can file here" badge and a gold tile, and "Someone is in danger now" is a red card. The ways to file are four tiles, filing online first and in gold. |
| Filing steps (A04–A13) | The page is a raised white card over the teal band. The steps are a progress line: numbered dots, ticks on the steps done, the current step in gold. On phones only the current step's name shows; screen readers still hear every step as "Step n: name". |
| Receipt (A15) | A green tick above the heading; the receipt code, notice tag and grievance number on a sand "ticket" with the code large and in one line on phones; the PDF download as the gold main button. |
| Track (A16) | The form in the raised card with a lock tile; "Lost your receipt or PIN?" as a soft panel with a key tile. |
| The case (A17–A26) | A teal header card with the grievance number, the current stage and a path of the public stages (received, initial review, being looked into, decision made, appeal when there is one, closed). The expected decision date is a gold strip; files, adding your name, notices, data rights, messages and the other parts are each a white card. "Leave now" sits in its own bar at the top. |

The stage path is a list with `aria-label` "Where your grievance is" and `aria-current="step"` on the current stage.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| White at 85 % (stage path, stage date) | `#0B5E63` | 5.93:1 |
| `#246B30` (file-here badge) | `#E3F3E5` | 5.66:1 |
| `#A61B28` (danger card title) | `#FBE6E7` | 6.26:1 |
| `#7A4E00` (receipt labels) | `#FBF4D8` | 6.52:1 |
| `#073F43` (receipt values) | `#FBF4D8` | 10.57:1 |
| Dark mode, `#F5CE6E` (receipt labels) | `#172A2D` | 9.92:1 |

### New texts
`file.eyebrow`, `file.here`, `track.eyebrow` and `track.path` in English and Amharic; Afaan Oromoo and Harari empty for the translators.

## Part 3: rights and help pages (issue #990)
The same look carried to "Your rights and policies" (A27) and the site's own pages (rights, what counts, whistleblower protection, privacy, help, accessibility; A27/A29). The page texts are still the ones approved in the admin console; only their setting changed.

| Page | Change |
|---|---|
| Your rights and policies (A27) | A teal header band with a "Know your rights" label. Each approved page is a card with its own icon and a one-line summary of what it covers, two columns on wide screens. "Need a hand?" offers three tiles: a walk-in desk, the hotline numbers (new) and "Is this the right place?" in gold. |
| Each page (A27/A29) | The page is a reading card over the teal band, with a back link to all pages above it. The text is larger with more line spacing, and the first paragraph is set as a lead. The approval date is a green pill with a tick. The other pages sit in a side card with their icons, beside the text on wide screens and below it on phones. On the accessibility page, "Larger text and stronger contrast" is a sand callout with a gold edge. |

The page icons come from one component, `x-citizen.page-icon`, so the list and the side card always match. Print hides the back link, the side card and the icons.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#1B2629` (accessibility callout) | `#FBF4D8` | 14.04:1 |
| White (back link on the band) | `#073F43` | 11.66:1 |
| `#4D5E63` ("Other pages" heading) | `#FFFFFF` | 6.78:1 |
| `#246B30` (approval pill) | `#E3F3E5` | 5.66:1 |

### New texts
`rights.eyebrow`, `rights.hand`, `rights.call` and `rights.blurb.<page>` for the six pages, in English and Amharic; Afaan Oromoo and Harari empty for the translators.

## Part 4: emergency, where else and walk-in pages (issue #992)
The pages a citizen reaches when this site is not the place, or when they would rather call or go in person. What each page lists is unchanged.

| Page | Change |
|---|---|
| Emergency and hotline numbers (A02b) | A teal header band with a "Help now" label and a red dot. The numbers stay as the large red one-tap cards, now over the edge of the band. "Not an emergency?" offers three tiles: "Is this the right place?" in gold, "Where else can I go?" and "File in person". |
| Where else can I go? (A03) | A header band with an "Other bodies that can help" label. The search and the kind chips sit in a raised white card. Each kind has a heading with its icon and one line on what it handles, and its places are cards, two columns on wide screens. "File it with us" is a gold tile at the end. |
| File in person (A29) | A header band with a "Talk to someone" label. "Filing is free of charge" is a green strip with a tick at the top. Each woreda has a heading with a pin, and its desks are cards, two columns on wide screens. The paper form and "Is this the right place?" are two tiles at the end. |

The tested markup (the number cards, the search, the kind chips, the place cards and their facts) is unchanged. Print hides the icons and flattens the strip, the tiles and the search card.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#246B30` (free-of-charge strip) | `#E3F3E5` | 5.66:1 |
| `#1B2629` ("File it with us" tile) | `#FDF1D2` | 13.78:1 |

### New texts
`emergency.eyebrow`, `emergency.other`, `referrals.eyebrow` and `walk_in.eyebrow` in English and Amharic; Afaan Oromoo and Harari empty for the translators.

## Part 5: statistics, stories and open-data pages (issue #994)
The three pages that show how the region handles grievances. What each page counts, hides below k and links to is unchanged.

| Page | Change |
|---|---|
| Public statistics (A28) | A teal header band with an "Open about our work" label, as wide as the table. The "show by" chips and the month picker sit in a raised white card. On the whole-region view, "Last month at a glance" shows four tiles: filed, closed, typical days to close and average rating. A hidden number is a dash there too. The table sits in a raised card with banded rows. On a phone, the month column stays in place while the table scrolls sideways, and column headings no longer break in the middle of a word. |
| You said, we did (A28b) | A header band with the same label. Each story is a card with the office and a building icon at the top. "You said" (gold) and "We did" (green) sit side by side on wide screens and one above the other on a phone, with when the change finished and how many grievances were behind it underneath. |
| Open data (A28c) | A header band with the same label. Each released month is a card with its CSV button and JSON link, two columns on wide screens. "What each column holds" is a card, and the column names are teal chips. |

On all three pages, "See also" is two tiles with an icon and one line on what each page holds. The tested markup (the chips, the month form, the table, its cells and dashes, the story facts, the release links and the column list) is unchanged. Print removes the shadows and the tiles and flattens the story panels.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#1B2629` ("You said" panel) | `#FDF1D2` | 13.78:1 |
| `#1B2629` ("We did" panel) | `#E3F3E5` | 13.44:1 |
| `#0B5E63` (column-name chip) | `#DCF1EF` | 6.39:1 |

### New texts
`stats.eyebrow`, `stats.glance`, `stats.blurb.statistics`, `stats.blurb.stories` and `stats.blurb.open_data` in English and Amharic; Afaan Oromoo and Harari empty for the translators. A new `chart` icon marks the statistics page.

## Part 6: account pages (issue #996)
The pages for a citizen who filed under their name and phone number. What each page does, and what it never shows (no phone number, no token), is unchanged.

| Page | Change |
|---|---|
| Sign in (A05) | A raised white card on the teal band, with a phone icon for the number step and a key icon for the code step. "Filed without your name?" is a strip with a mask icon and the link to open a grievance with its receipt. The code is typed in a large, spaced field. "Sign in with Fayda", when offered, is its own panel with a key icon. |
| On the way to Fayda (A05) | The same card with a key icon; the 10-minute warning is a strip with a lock icon. |
| My grievances (A25) | A header band with a "Your account" label. Each grievance is a card with its reference in a fixed-width font, its stage as a pill (green once a decision is made or it is closed) and an "Open" button. "File a new grievance under your name" is a gold tile and "Your name and where you are signed in" a white one. Sign out sits in its own dashed row with its reminder. |
| Your name and sign-ins (A25, A26) | A header band with the same label and one line on what the page holds. The name and the sign-ins are each a card with an icon. Each sign-in is a row with a device icon, and this browser's row is tinted. The save and remove buttons sit side by side. |

The tested markup (the forms and their fields, the data attributes, the sign-in rows and their links) is unchanged. Print hides the icons, the tiles and the sign-out row.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#0B5E63` (stage pill) | `#DCF1EF` | 6.39:1 |
| `#246B30` (decision made or closed pill) | `#E3F3E5` | 5.66:1 |
| `#1B2629` (this browser's row) | `#DCF1EF` | 13.18:1 |
| `#4D5E63` (hint in this browser's row) | `#DCF1EF` | 5.77:1 |

### New texts
`account.eyebrow` and `account.details.lead` in English and Amharic; Afaan Oromoo and Harari empty for the translators.

## Part 7: letter check, error, busy and offline pages (issue #998)
The last of the citizen pages. What each page says, and what it never shows, is unchanged. The letter check still says nothing about the letter's content, the case or the person. The error pages still give no detail of the error.

| Page | Change |
|---|---|
| Letter check (E04, the page a letter's QR code opens) | A raised white card on the teal band. A green tick tile shows when the letter is genuine and the newest copy; a gold warning tile shows when no letter has the code or a newer copy exists. The code sits in a chip labelled "Code on the letter". "This is the newest copy" is a green line with a tick, and the fingerprint (SHA-256) is in a dashed box. |
| Error pages (A31: 403, 404, 413, 419, 500, 503 and others) | A raised card on the band with a gold warning tile (a clock for "too many requests"). The error code is a pill. "What you can do now" heads the next steps as tiles: the home page in gold, and opening a grievance with its receipt where that helps. The hotline advice is a strip with a phone icon. The words a timed-out form held (Q266) still come first, above the code. |
| Too many requests | The same card with a clock tile and a "Back to the home page" button. |
| No connection (A30) | A header band with a "no signal" tile, the title, the text and a gold "Try again" button. "A phone call needs no internet" is a white bar with a phone icon, above the lines as the same one-tap cards as the emergency page. |

The tested markup is unchanged: the `data-error`, `data-site`, `data-check` and `data-offline` attributes, the home and track links, the "Try again" link and the phone lines. The error and offline pages still hold no form and load no script.

The service worker's cache name moves from `gms-offline-1` to `gms-offline-2`. A returning visitor's browser then fetches the new offline page and the new stylesheet together, instead of keeping the copies it saved at the first visit.

Print hides the icons and the "Try again" button.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#7A4E00` (warning tile icon) | `#FDF1D2` | 6.41:1 |
| `#2B1D00` ("Try again" on gold) | `#F2B93B` | 9.21:1 |
| `#246B30` ("This is the newest copy") | `#FFFFFF` | 6.52:1 |
| `#4D5E63` (fingerprint, code label) | `#FFFDF6` | 6.66:1 |
| `#1B2629` (the code in its chip) | `#FFFDF6` | 15.22:1 |

### New texts
`letters.check.code` and `site.error.next` in English and Amharic; Afaan Oromoo and Harari empty for the translators.

## Part 8: desk display (issue #1000)
This is the screen a walk-in desk turns toward the citizen (C14; ADR-0030; issue #623). Until now it had its own inline style and waited to be "styled with the citizen pages in Phase 2". It now uses the citizen stylesheet and has no inline style. What it does is unchanged: the script, the data attributes, the texts, the key it keeps and the three minutes before the receipt clears.

| State | Change |
|---|---|
| Header | A slim teal bar with the site's mark and name, and this screen's name as a pill on the right. The bar holds no links and no language choice, so the screen cannot be led away from the page. The page title is kept for screen readers. |
| Set up | A raised card on the band with a key tile. The set-up code is typed in a large field; the "no longer set up" and "that code did not work" lines are a gold and a red notice. |
| Ready | A centred card with a large desk icon in a ring and "Ready. Your receipt will show here." |
| Receipt | A green tick above "Your receipt". The code is a ticket in large monospaced letters (the same sand ticket as the online receipt), sized so a 19-character receipt fits on one line on a tablet. "I have it" is a large button. |
| Failed, unsupported | The card with a gold warning tile. |

The body text is 1.25 rem and the card text 1.375 rem, read from a step away.

### Contrast of the new text colours
| Text | On | Ratio |
|---|---|---|
| `#073F43` (receipt code) | `#FBF4D8` (darkest point of the ticket) | 10.57:1 |
| `#FFFFFF` (screen name pill) | `#205256` (pill on the header) | 8.74:1 |

### New texts
None.
