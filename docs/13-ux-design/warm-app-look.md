# The warm app look

The look of the citizen site from 24 December 2026 (ADR-0044; issue #1100). Obssa chose it from three mockups: option A (warm and illustrated) mixed with option C (modern app look). It replaces the flat design that ADR-0043 withdrew and builds on the December refresh (`citizen-design-refresh.md`).

## What it is made of

| Part | From | Where |
|---|---|---|
| Deep teal hero with a gold glow | A | home page; the header band of other pages |
| Drawn scene: a city gate, a wall, painted houses, a person writing on a phone | A | home page hero (`x-citizen.scene`) |
| Gold main button | A | every page |
| A card for each step, with its picture | A | home page, "How it works" (`x-citizen.spot`) |
| Gold rights banner | A | home page |
| A picture in the header band, on a cream disc | A | rights, emergency, where else, walk-in, statistics, stories, open data, account (`x-citizen.spot`) |
| Header as one raised bar, with a language menu | C | every page |
| Phone showing a grievance being followed | C | home page hero, wide screens |
| Floating cards: receipt code, "anonymous if you wish", stage | C | home page hero |
| Promises as a grid of rounded cards, two in colour | C | home page |
| Larger radii (26 px cards), softer and deeper shadows | C | every page |

## Rules

- **Pictures are drawn for this site** and sit in the page as SVG. No stock photographs. Nothing is fetched from another origin.
- **No regional emblem** until Q02 is answered. The scene shows no real building. The site's own gate mark stays.
- **A picture is decorative:** `aria-hidden`, never the only carrier of meaning. Codes and references shown in a picture are samples.
- **No inline style or script.** Colours inside a drawing are SVG attributes; everything else is in `public/css/citizen.css`.
- **The language menu needs no script:** a `details` element that opens on the current language's name. Each language is named in its own script, never by a flag. With script, Escape or a press outside closes it.
- **Text contrast is WCAG 2.2 AA.** Dark mode, more-contrast, forced colours and print each have their rules in the stylesheet.
- **The filing steps keep their order** (ADR-0043).

## Colours added

| Token | Light | Dark | Use |
|---|---|---|---|
| `--coral-100` | `#FBE3D9` | `#3A1F16` | a warm tint for a tile or a picture's background |
| `--coral-700` | `#8F3413` | `#F0A58A` | the icon on that tint |

The other colours are the Gate D tokens, unchanged.

## Pages

| Page | State |
|---|---|
| Header and footer | done (#1100) |
| Home (A01) | done (#1100) |
| "Is this the right place?" (A02) | done (#1100): the public-office choice is the featured card with a button straight to filing; the other six choices and the ways to file are unchanged |
| Filing steps, track, receipt, sign in | done (#1102): the page's one main action in gold; a picture at the top of the track and receipt cards; the ways to be known as cards with an icon tile. No step is moved |
| Rights, emergency, where else, walk-in, statistics, stories, open data, account | done (#1104): a picture in the header band on a cream disc, from 48rem up; icon tiles in teal, gold, coral and green; rounder cards (20 px); the search, the statistics' month and the account's name in gold |
| Sign in, Fayda sign-in, letter check, tracked case | done (#1106): a picture at the top of the sign-in and Fayda cards (an ID card) and of a genuine letter's check (a receipt); the follow-it picture on the case's header card from 40rem up. The error, busy and offline pages and a replaced or unknown letter keep their warning icon |

## What changed for the visitor

- **The home page offers each task once:** file and track in the hero, the rights pages in the gold banner and the header. The three task cards are gone.
- **Track and the rights pages are in the header** of every page on a wide screen.
- **The language list opens from a button.** On a narrow phone the button shows the globe only.
- **"Is this the right place?"** has a gold *File on this site* button on the public-office card. The card's title still leads to "How to file now", as before.

The mockups are on the design canvas (page "Chosen: A + C"); the generator that drew them is not part of the repository.

## Change on 2026-12-24: the regional emblem (ADR-0045)

- The rule above, "no regional emblem until Q02 is answered", is superseded by ADR-0045. The header, the footer and both consoles show the emblem (`public/img/emblem.svg`) where the gate mark stood; on the teal bar it sits on a white disc.
- "No stock photographs" is superseded too: free-licence photographs of Harar, credited, may be used. None is on the site yet.
- Everything else on this page stands.

## The header after #1129 (2026-12-25)

- **Wider.** The bar spans the screen up to 96rem; the page text keeps its own width.
- **One line.** No link in the bar wraps. From 76rem the bar holds the three tasks (File a grievance, Track my grievance, Your rights), the account links and the language menu. The task the visitor is on is marked (`aria-current="page"`).
- **A menu below 76rem.** One teal button, "Menu" with three lines that turn into a cross. It opens a white panel under the bar: the three tasks as rows with an icon tile (teal, gold, coral), then Sign in and Create account side by side. It is a `<details>` element and works with no script; a tap outside lands on the button's backdrop and closes it; with the script, Escape closes it too.
- **On a phone** the language button shows only the globe, the menu button only its icon, and under 24rem the region line of the wordmark is hidden from view (it stays for screen readers).
- The strip with "Sign in" and "Create account" under the bar is gone: both are in the menu.
