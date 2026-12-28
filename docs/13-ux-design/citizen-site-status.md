# Citizen site: what is built (screens A01–A31)

Status of the citizen web screens on 14 December 2026, built in Blade on the Phase 1B foundations (ADR-0021; work plan, "Phase 2 started early"). Each row gives the issues that built the screen and what is still open. The design of each screen is in [`screen-index.md`](screen-index.md); the checks behind each slice are the "Result" lines in [`accessibility-notes.md`](accessibility-notes.md).

Status words: **Built** (the screen works end to end on the web), **Part** (built, with a named part still open), **Waiting** (held on a decision), **Later** (v1.1 or later by the screen index).

| Screen | What | Status | Issues | Open or decided |
|---|---|---|---|---|
| A01 | Home: File · Track · Rights, hotline strip | Built | #844 | — |
| A02 | Is this the right place? | Built | #852 | — |
| A02b | Emergency and hotline numbers | Built | #844 | Numbers ⚠ to be confirmed by the region (Q160) |
| A03 | Where else to go (referral directory) | Built | #852 | — |
| A04 | Anonymous, confidential or identified | Built | #862 | — |
| A05 | Sign in with a phone code or Fayda | Built | #884, #888, #890 | Fayda needs the region's onboarding (Q152) |
| A06 | Filing for someone else | Built | #862 | Group filing is v1.1 |
| A07 | Kind of grievance | Built | #866 | — |
| A08 | The kind's questions | Built | #866 | — |
| A09 | Office and official | Built | #946, #948, #950, #952, #954 | Built on the web, the API and the desk page (C14, Q278), and shown on the tracked case without the official's name (Q279). Officials' names public only once listed (Q264) |
| A10 | Where and when | Built | #864 | Ethiopian calendar only, no map pin (Q247) |
| A11 | What happened | Built | #862, #914, #916, #963, #968, #971 | Voice notes (ADR-0038) are recorded on the tracked case (A16) once the receipt is in hand, behind `intake.voice_notes`, off until an administrator turns it on (Q284, Q286) |
| A12 | Files | Built | #868, #912, #926 | Sent in parts (tus) with a progress bar, so a dropped connection loses one part (Q269); the whole form without the script |
| A13 | Check and agree | Built | #862 | Privacy notice ⚠ needs legal confirmation |
| A14 | Sending (proof-of-work) | Built | #862, #908, #930, #932, #936, #938 | Sent twice, filed once on the web (Q270) and on the API with `Idempotency-Key` (#932; Q271); the API's case writes too (#936; Q273), and adding the account's identity (#938; Q274) |
| A15 | Receipt and PIN, copy by SMS or email | Built | #862, #882 | — |
| A16 | Track with receipt and PIN | Built | #846 | — |
| A16b | Too many tries | Built | #846, #922 | — |
| A17 | The case: stage, dates, hearings, letters | Built | #846, #878, #880 | — |
| A18 | Messages with the office | Built | #848 | Attachments go through "Add a file" (Q45) |
| A19 | Answer the office's question | Built | #848 | — |
| A20 | Withdraw | Built | #850 | — |
| A21 | Resolution and rating | Built | #850, #880 | — |
| A22 | Appeal | Built | #850 | — |
| A23 | Add your name to an anonymous grievance | Built | #876 | — |
| A24 | Retaliation check-ins | Built | #870 | — |
| A25 | My grievances | Built | #884, #886, #892 | — |
| A26 | How you are told | Built | #872 | — |
| A27 | Rights and policies | Built | #854 | Page texts come from the admin panel; ⚠ legal review |
| A27b | Data-rights request | Built | #874 | — |
| A28 | Statistics, stories, open data | Built | #858, #860 | — |
| A29 | Help, walk-in places, accessibility | Built | #854, #856, #900, #902, #918, #920 | Text size and contrast follow the device (Q265) |
| A30 | Offline page and outbox | Built | #904, #906, #934 | Drafts on the device only if the region asks (Q267); a form sent again takes effect once (Q272) |
| A31 | Errors, empty and sending states | Built | #894, #896, #908 | — |

Across all screens: the speed budget of ADR-0021 is checked by a test (#910); every page passes axe in en and am, light and dark, at 360 px (sweep of 14 December 2026); a line break counts as one character, as in the browser (#916).

## Still to do

- **Harari and Afaan Oromoo texts** from human translators: new keys are added with empty `har` and `om` values and fall back until then.
- **Screen-reader and usability sessions** with native speakers and at kebele offices (accessibility notes, "Still to do").
- **Lighthouse in CI**, once staging exists (Q30).

## Since 15 December 2026
Changes to screens already marked Built above; the rows stand as written.

- **A17:** under the stage, the sub-note while the office waits for the citizen or the case is paused, and the reason a closed case was closed (#1032; Q296).
- **A15, A16:** "we never ask for your PIN" on the receipt screen and under the PIN on the track form (#1034; TM-1.6).
- **All screens:** a test opens every public screen, the filing steps and the case page in the four languages and finds no raw translation key (#1036).
- **A30:** a browser test finds no receipt, PIN or held form in any of the browser's storage, its cache or its profile on disk (#1038; TM-9.2).
- **A17, A25:** "Leave now" and signing out tell the browser to drop its cache, so the back button shows no case page (#1040; Q297).
- **A04, A15, A23:** while an administrator has paused SMS (Admin console → Channels), the receipt-copy and contact boxes ask for an email address only: no SMS choice, a box labelled "Email address", and hints that name email only. The A15 receipt screen ends, for a filer who asked for no copy, with a notice to copy the receipt code or take a screenshot before leaving; one tap selects the whole code (#1260).
