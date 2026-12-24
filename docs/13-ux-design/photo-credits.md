# Photographs on the citizen site: credits and rules

ADR-0045 allows free-licence photographs of Harar on the citizen site. This page is the record of each one: what it shows, who took it, its licence, where it came from and what was changed. The same list is in `app/Support/Photos.php`, which serves the pictures and feeds the public "Photo credits" page (`/{locale}/photo-credits`, linked in every page footer); a test (`tests/Feature/Citizen/HomeHararTest.php`) fails when the two lists differ.

## The photographs

| Name | Shown on | What it shows | Author | Licence | Original (Wikimedia Commons) |
|---|---|---|---|---|---|
| `wall` | Home, behind the hero | The stone wall of Harar Jugol along a cobbled road | Sailko | CC BY 3.0 | https://commons.wikimedia.org/wiki/File:Harar,_mura_presso_la_porta_di_buda_06.jpg |
| `gate` | Home, Harar band | A gate of Harar Jugol, white with pointed battlements | Sailko | CC BY 3.0 | https://commons.wikimedia.org/wiki/File:Harar,_porta_shoa,_01.jpg |
| `house` | Home, Harar band | The inside of a traditional Harari house | Sailko | CC BY 3.0 | https://commons.wikimedia.org/wiki/File:Harar,_casa_tradizionale_(anisa)_02.jpg |
| `wall-road` | Home, Harar band | The stone wall of Harar Jugol in evening light | Sailko | CC BY 3.0 | https://commons.wikimedia.org/wiki/File:Harar,_mura_presso_la_porta_sugudaat_01.jpg |

Licence text: https://creativecommons.org/licenses/by/3.0/. The licence asks for the author, the licence and the changes to be named; the credits page names all three for each picture, and the home page names author and licence beside the pictures.

**Changes made to each:** cropped, made smaller and saved again as WebP and JPEG, with no metadata. Nothing was retouched.

| Name | Crop (left, top, right, bottom, as shares of the original) | Files in `public/img/harar/` |
|---|---|---|
| `wall` | 0, 0, 1, 0.86 | `wall-1440.webp` (134 KB), `wall-1440.jpg`, `wall-800.webp`, `wall-800.jpg` |
| `gate` | 0.10, 0.06, 0.90, 0.585 | `gate-800.webp`, `gate-800.jpg` |
| `house` | 0.12, 0, 0.88, 0.80 | `house-640.webp`, `house-640.jpg` |
| `wall-road` | 0, 0, 0.58, 0.68 | `wall-road-640.webp`, `wall-road-640.jpg` |

## Rules for a photograph

1. **Licence:** CC0, CC BY or CC BY-SA only, from Wikimedia Commons, with a named author. The file's own page on Commons is opened and its licence read; a search result is not enough.
2. **People:** no recognisable face. All four pictures show buildings; where a person is in the far distance, they cannot be told apart.
3. **Served from this site.** The original is downloaded once and never linked as an image; the citizen site loads nothing from another origin (threat model §17).
4. **No metadata.** `tools/photos/prepare.py` copies the pixels into a new image before saving, so no camera data, place or colour profile comes along. A test looks for the marks of such data in every file.
5. **Light.** Every file is under 150 KB; the hero is asked for at 800 px on a phone. WebP first, JPEG for a browser without it.
6. **Described.** A picture that tells the visitor something has a description in the page's language (`photo.*` in the language files). The hero's picture is behind the words and is described by its credit line, so its `alt` is empty.
7. **Credited** in three places: this page, `app/Support/Photos.php`, and so the public credits page.
8. **Captions say only what is certain.** The gate's file is named "porta shoa" by its author, and Commons files it under "Asmaddin Gate in Harar"; the site calls it "a gate of Harar Jugol" and names neither.

## Making the files again

The originals are not in the repository (they are 4 to 9 MB each). Download each from its Commons page into one folder, under the file name in `SOURCES` of the tool, then:

```bash
python tools/photos/prepare.py <folder with the originals> public/img/harar
```

The tool needs Pillow. It prints each file's size; the test suite checks sizes, formats and the list.

## What the home page says about Harar, and where it comes from

| Statement | Source | Status |
|---|---|---|
| Harar Jugol is on UNESCO's World Heritage List, added in 2006 | UNESCO World Heritage List, "Harar Jugol, the Fortified Historic Town" (entry 1189), as quoted by Wikipedia's article "Harar" | ⚠ confirm against UNESCO's own page: it refused automated reading on 2026-12-25 |
| 82 mosques, three of them from the 10th century, and 102 shrines | The same entry's description, as quoted by Wikipedia | ⚠ as above |
| Five historic gates | The same entry, as summarised by Wikipedia | ⚠ as above |

Nothing is said about when the wall was built, because the sources read did not agree and UNESCO's page could not be opened. The emblem's dove, scales and gate are named as what the emblem shows; the page gives them no official meaning (Q02 asks the client for the emblem's usage rules and meanings).

The Amharic wording of the home page's new texts and of the picture descriptions is the builders'; the client confirms it with the official names (Q04). Afaan Oromoo and Harari are left for the translators and fall back to English until then.

## Added on 2026-12-25: the gate beside the sign-in forms (issue #1137)

| Name | Shown on | What it shows | Author | Licence | Original (Wikimedia Commons) |
|---|---|---|---|---|---|
| `gate-tall` | Beside the citizen account forms (sign in, create account, forgotten password, email confirmation) and beside the staff and admin sign-in | The top of a gate of Harar Jugol: white battlements and an arch against a blue sky | Sailko | CC BY 3.0 | https://commons.wikimedia.org/wiki/File:Harar,_porta_shoa,_01.jpg |

It is a second, upright crop of the file `gate` already comes from: 0.27, 0.02, 0.71, 0.62 (left, top, right, bottom, as shares of the original), 720 px wide, saved as `gate-tall-720.webp` (46 KB) and `gate-tall-720.jpg` (58 KB). The crop ends above the street, so nobody is in it (rule 2). The citizen pages name the author and the licence on the panel and link the credits page; the staff sign-in names the author, the licence and the licence's address as text, because the staff site has no credits page and no link that leaves it.
