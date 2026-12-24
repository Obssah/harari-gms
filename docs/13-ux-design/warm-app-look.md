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

## The home page after #1131 (2026-12-25)

obssa asked for a home page that moves the visitor and shows what makes Harar its own, and on 2026-12-25 said to build it without waiting for a pick between the two mockups. Mockup A (the photograph hero) was built, because the answer on pictures was "real photos plus drawings". Mockup B (the drawn gate in front of a soft photograph) stays on the design canvas; the drawn scene's component (`components/citizen/scene.blade.php`) stays in the repository, unused, in case it is chosen later.

- **Hero.** The wall of Harar Jugol lies behind the hero under the site's teal. On a wide screen it fills the hero and the words stand on its darker side; on a phone it is a band under the words. The headline is "Justice begins when you are heard." with the last word in gold; the line above it names the President's Office. Under the two actions is a way in for someone with an account. The phone picture and the receipt code stay beside the words from 56rem; the drawn gate scene is no longer shown.
- **The plain statement of what the site is for** ("Report a problem with a public office, safely.") is now the page's title, and the lead under the headline still says it in full.
- **Harar band.** A dark band across the page between "How it works" and the promises: three photographs (a gate, a traditional house, the wall), the heading "A walled city with open gates", four figures from UNESCO's World Heritage List (5 historic gates, 82 mosques, 102 shrines, 2006), and "What this portal stands for": peace, fairness, an open gate, after the dove, the scales and the gate the emblem shows.
- **Credits.** The author and licence stand beside the pictures, and every page footer links a "Photo credits" page. `photo-credits.md` has the list and the rules.
- **Without the picture.** With no connection, on paper, with forced colours or when more contrast is asked for, the hero shows the teal alone. The slow settling of the picture runs only where motion is not reduced.
- **Two new icons**, a dove and a gate, drawn in the same line style as the others.
- No script was added; the script budget of ADR-0021 is untouched.

## Form controls after #1133 (2026-12-25)

obssa asked for better selection buttons, radio buttons, the file picker and buttons. The "Form controls" sheet of the mockups is now the stylesheet's rule for every form on the citizen site. No page's markup or order changed, and no script was added.

- **The marks.** The radio button and the checkbox are drawn by the stylesheet at 24 px: a grey ring or box at rest, teal with a white dot or tick when chosen.
- **Short answers** (yes or no, the language, a channel) are pills. The chosen one fills with teal and shows a tick.
- **Longer choices** (the kind of grievance, a question's options, a consent sentence) are cards. The chosen one takes a teal edge and a tint, and its mark fills.
- **The ways to be known** (A04) keep their icon tile; the mark moved to the card's far corner, and the chosen card has a teal edge and a soft ring.
- **Fields and lists** are 52 px tall with a 1.5 px edge and rounder corners. A list has the site's own chevron in a teal disc. A wrong field has a red edge and a red tint, and its message starts with a warning sign.
- **The file field** is a drop zone: a dashed teal frame on a tint, with the browser's own button drawn as an outline button. A file can be dropped on it; that is the browser's own behaviour and needs no script.
- **Buttons.** The page's action is teal with a soft shadow (gold on the filing steps, as before); a quiet action is a tinted pill; a removal is a red outline that fills on hover.
- **Kept working:** keyboard focus is one ring around the whole pill or card; with forced colours the browser's own radio buttons, checkboxes and lists come back; more contrast darkens the edges; paper prints a chosen mark in black.


## Account pages and the staff sign-in after #1137 (2026-12-25)

obssa asked on 2026-12-24 that the sign-in page be its own and show Harar, and on 2026-12-25 said to build without waiting.

- **Citizen account pages** (sign in, create account, forgotten password, new password, email confirmation, the way to Fayda): the card carries a panel with the top of a gate of Harar Jugol under the site's teal, the regional emblem, "Harari People's Regional State, President's Office", the home page's headline and three of its promises. From 60rem the panel stands at the card's side (25rem wide) and the card widens to 66rem; below that it is a banner along the card's top with the emblem and the office's name only.
- **The drawing at the top of these cards is gone** from these pages: the photograph takes its place. The drawings stay on the track, receipt and letter cards (ADR-0044 holds there).
- **Nothing in a form changed:** no field, text, order or button.
- **Staff and admin sign-in:** from 64rem the page is split. The left side is the same photograph under teal with the emblem, the office's name, the portal's name and the three words the citizen site stands for (peace, fairness, an open gate); the right side keeps the teal with the arches and the card. Below 64rem the page is as before.
- **Words reused, none new** but the picture's description (`photo.gate_tall`).
- **Checked in a browser** from the saved live pages with the new stylesheet: citizen sign-in and create account at 360, 390, 768, 1100, 1280 and 1440 px in English and Amharic; staff sign-in at 800, 1024 and 1440 px.
