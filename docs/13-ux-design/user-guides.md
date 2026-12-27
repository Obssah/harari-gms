# User guides

- **Deliverable:** the guides that show staff and citizens, step by step and with pictures of the real screens, how the system works.
- **Status:** the staff guide is built (issue #1248). The citizen guide is issue #1249.

## 1. The staff user guide

- **Where:** **User guide** in the menu of both consoles (`App\Filament\Pages\UserGuidePage`, address `/guide` and `/admin/guide`). Open to every member of staff who has signed in, like the home page: it holds no case data.
- **Contents page:** "Getting started" first, then a chapter for each role the person holds ("Guides for your roles"), then every other chapter by group, so anyone can read how a colleague's part of the work goes.
- **A chapter** opens on its own page (`?chapter=…`): what the role is for, who it is for, the list of tasks, then each task as numbered steps. Button names are in bold, as they appear on the screen. "Good to know" notes give the rules that matter. The chapters before and after it are linked at the foot.
- **Chapters:** getting started; intake clerk; triage officer; case officer; supervisor; office head; independent queue handler; appellate officer; Grievance Office head; President's Office viewer; auditor; data protection officer; content owner; translator and language reviewer; shutdown deputy; administrator.
- **The text** is in `App\Support\Guide\StaffGuide`, in English like every console text. The steps follow the screens as built and the workflow checklist (`docs/02-design/workflow-checklist.md`). Every button name was checked against the live staging screens on 2026-12-27.
- **The pictures** are in `public/img/guide/staff`, WebP, taken from staging with the demo roles and the TEST cases (`scripts/guide/README.md`). Each picture has alt text, opens full size, and the thing to press is outlined. The administrator chapter has no pictures, because there is no demo administrator (ADR-0048).
- **Printing:** the browser's print prints a chapter without the menu and the links.
- **Tests:** `tests/Unit/GuideTextTest.php` (bold parts, all escaped), `tests/Feature/Guide/StaffGuideContentTest.php` (every role has a chapter, keys unique, every picture shipped with alt text and none extra), `tests/Staff/UserGuidePageTest.php` (both consoles, the order of the contents, a chapter, an unknown chapter), `tests/Staff/PageAccessRulesTest.php` (open to all staff).

## 2. Keeping the guides right

- A change to a screen that a guide shows changes the guide in the same pull request: the step's wording, and the picture if it no longer matches (`scripts/guide/README.md`).
- Pictures show synthetic data only, from staging. No real person's name, e-mail address or IP address may appear in one.

## 3. The citizen guide

- **Status:** built (issue #1249).
- **Where:** `/{language}/guide` on the citizen site ("How to use this site"). Linked from the footer of every page, from "How it works" on the home page, from the band of "Is this the right place?" (straight to the filing steps), and from "Need a hand?" on the rights page. The header bar keeps its three tasks (issue #1129), so the guide is not in it.
- **Contents:** ten parts, each a card with numbered steps: before you start; file a grievance (the five steps); keep the receipt code and PIN; follow the grievance; what each stage means; write to the office and answer its questions; the decision, the rating and an appeal; an account, if you want one; your safety and your data; other ways to file and to get help. "Good to know" notes give the rules that protect the citizen (the PIN, staying anonymous, the notice tag). Parts end with a button to start (file, track, create an account, sign in, walk-in desks, emergency numbers, where else to go).
- **The text** is in the language files under `guide.*` (`App\Support\Guide\CitizenGuide` lists the keys). English and Amharic are written; Afaan Oromoo and Harari are empty until a human translator gives them (i18n.md §2), and fall back as every other text does (Harari to Amharic, Afaan Oromoo to English). A step names a button by the button's own key, so the guide always quotes the words on the screen, in the reader's language, in bold. The rules were checked against the code: for example a rating of 1 or 2 opens the appeal and 3 to 5 closes the grievance (`citizen.case_choices`).
- **The pictures** are phone screens (390 by 844), in `public/img/guide/citizen/en`, `am` and `har`, taken from staging on 2026-12-27. A language without its own pictures shows those of the first language of its fallback chain that has them, so Afaan Oromoo shows the English ones. Receipt codes, notice tags, letter check codes and PINs are blanked before a picture is taken, and the test banner is hidden. Each picture has alt text in the page's language.
- **Staging data behind the pictures:** the filing pictures come from one TEST grievance sent anonymously for the receipt page (GMS-2019-000022, text starting "TEST:", its PIN not kept); the tracking pictures from TEST cases GMS-2019-000007 (being looked into) and GMS-2019-000002 (decided, not rated).
- **Strict policy:** the page has no script and no inline style; the pictures are the site's own files.
- **Tests:** `tests/Feature/Guide/CitizenGuideContentTest.php` (every key in all four files, English and Amharic written, each button named by a key the site shows, every placeholder used, every picture shipped in each picture language with alt text and none extra, the picture language of each language), `tests/Feature/Citizen/GuidePageTest.php` (the page in all four languages, button names in bold in that language, the pictures, the stages, the buttons, the policy, the links from the footer and the home page), `tests/Database/GuideLinksTest.php` (the links from the filing and rights pages), `tests/Unit/GuideTextTest.php` (a placeholder inside a bold run).
- **Re-taken, 2026-12-27 (issue #1254; ADR-0050):** the `account_create` and `sign_in` pictures in English, Amharic and Harari, after sign-in became mobile number only with "+251" fixed in front of the box. Step `guide.account.3` now says "type your mobile number and your password". Taken with `node scripts/guide/shots.cjs citizen <folder> account`, forms empty, nothing to blank.
