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
