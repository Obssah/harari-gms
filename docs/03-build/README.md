# Phase 1B: Backend, API and both sites' foundations (Gate 1B)

**Status:** in progress, **not ready for Gate 1B**. Steps 1–3, 5 and 6 of the [work plan](../00-work-plan.md) ("Phase 1B order of work") are done. Step 4, staging live, waits for a server (Q30). This page is the gate summary as it stands on 2026-12-13. It is updated by appending, and it becomes the summary `obssa` reads to approve the gate.

Phase 1B was planned in two lanes ([`00-collaboration.md`](../00-collaboration.md)). `Obssah` has been away since 2026-12-09, so `obssa` holds both lanes and the approvals.

## 1. The work plan's steps

| Step | What | State | Where it is |
|---|---|---|---|
| 1 | Clean Laravel 13 skeleton, the `GMS_SITE` switch, backend CI | ✅ Done | #44; ADR-0020; `.github/workflows/ci.yml` (Pint, Larastan level 8, Pest, `composer audit`, architecture tests) |
| 2 | Database roles and RLS, with the "cannot" tests | ✅ Done | #45; ADR-0003; [`data-model.md`](../02-design/data-model.md) §5 |
| 3.1 | Port: security headers | ✅ Done | #46 |
| 3.2 | Port: locale handling and the fallback translator | ✅ Done | #88 |
| 3.3 | Port: Ethiopian calendar | ✅ Done | #90 |
| 3.4 | Port: translation tooling, human translators only | ✅ Done | #92, #94, #96, #98, #100 |
| 3.5 | Port: health checks and backups | ✅ Done; backups are ADR-0025, still Proposed | #102, #104 |
| 3.6 | Port: Filament panels with required MFA | ⏳ Open in #47: TOTP, step-up, lockout and session limits are done. Hardware keys for the most privileged staff wait for Q38 and ADR-0029 (Proposed). | #47; ADR-0023; ADR-0029 |
| 3.7 | Port: Fayda eSignet client | ✅ Done | #48, #386, #388 |
| 3.8 | Port: deploy scripts | ✅ Done: smoke test, release, pre-release and rollback, and the staging workflow, which waits for the server. The server's own files (PHP-FPM, nginx, systemd) are in `scripts/deploy/server/` | #114, #607, #609, #615; [`scripts/deploy/README.md`](../../scripts/deploy/README.md) |
| 4 | **Staging live** (ADR-0024) | ⛔ **Blocked:** no server yet. Location and who pays are Q30. | [`hosting-annex.md`](../02-design/hosting-annex.md) §11 |
| 5 | API contracts: OpenAPI 3.1 and AsyncAPI | ✅ Done | #106, #404; [`api/`](../02-design/api/README.md) |
| 6 | GMS features, module by module, each with its leak tests | ✅ Done for the MVP modules: intake and receipt, cases and workflow, SLA, messaging, evidence, directory, audit, identity, analytics, letters, data protection, configuration. The staff and admin panels cover every screen of the staff console map. | [`staff-console-map.md`](../02-design/staff-console-map.md) §8 |

## 2. What Phase 1B built, in brief
Figures from `main` at `584ccfe` (CI run 49091466725):
- **Tests:** 3,668 tests with 41,048 assertions, on PostgreSQL in CI. Line coverage: `app/Actions` 99.0%, `app/Domain` 98.7%, `app/Audit` 95.3% (the gate is 90%).
- **Database:** 151 migrations. Every sensitive table has row-level security, forced. Each site and process connects with its own role, and only `gms_migrator` changes the schema, during a release.
- **Code:** 223 action classes, 28 console commands for timed work, and 44 Filament pages across the `staff` and `admin` panels.
- **Staff console rules (§8 of the staff console map):** all eleven rules are tests. Among them: every page has an access rule, a person excluded from a case sees nothing of it on any screen, every step-up is spent by the database, transitions run only from their allowed states, and the staff site changes nothing except through actions.
- **Mutation checks:** the tests for these rules, and for the deploy scripts, were checked by putting small faults into the code on purpose and seeing the tests fail. Each pull request records how many were caught.

## 3. What stands between here and Gate 1B
1. **A staging server** (Q30): with it, work plan step 4 is a set-up and a first deploy. The scripts, the workflow and the smoke test are ready.
2. **The client's walk-through on staging**, with synthetic data only (ADR-0024).
3. **#47:** Q38 answered, and ADR-0029 accepted or rejected. If rejected, DEV-2 stays a recorded deviation (threat-model.md §6.2) and #47 closes without hardware keys.
4. **The tags** `gate-0`, `gate-1a` and later `gate-1b`, pushed from a computer: cloud sessions cannot push tags.

## 4. Decisions waiting for `obssa`
Work does not wait for these. Each runs on its working assumption.

| Decision | Topic | State |
|---|---|---|
| [ADR-0025](../adr/0025-database-backups.md) | Database backups: pgBackRest for recovery, age-encrypted dumps offline | Proposed |
| [ADR-0026](../adr/0026-letter-pdf.md) | Letter PDFs: dompdf with embedded Noto fonts; QR codes | Proposed |
| [ADR-0027](../adr/0027-desk-receipt-sms.md) | A desk filing's receipt reaches the citizen by SMS only | Proposed |
| [ADR-0028](../adr/0028-staff-upload-temporary-files.md) | Files staff upload wait briefly in a Livewire temporary file | Proposed |
| [ADR-0029](../adr/0029-staff-security-keys.md) | Hardware security keys for the privileged staff roles | Proposed |

## 5. Decisions waiting for the client
Each has a working assumption in [`00-open-questions.md`](../00-open-questions.md); 129 questions are open on `main`. Those that most affect go-live:

| Question | Topic |
|---|---|
| Q30 | Where staging runs, and who pays |
| Q38, Q182 | Hardware keys: whether to buy them, for which roles, which model |
| Q40 | The key custodians and the backup-key holders |
| Q174 | How a desk filing's receipt reaches the citizen, and what a citizen without a phone gets |
| Q181 | Whether an office head may see a dashboard count above k that includes a case they are excluded from |
| DPIA §9 | Prior consultation with the regulator before launch. ⚠ needs legal confirmation |

## 6. Since the first version of this page (2026-12-13, later)
- **Tests from the design's own lists, now merged:**
  - architecture.md §11 test 7, the application's part: no client address or user agent is left in any table, log or cache after a citizen's visit (#617).
  - architecture.md §11 test 8: with every AI switch off, the full path from filing to closure passes, with no outgoing request (#619).
- **Data-model §11 test 11 (retention) found a gap,** fixed in #622, open: nine staff-written texts survived the deletion job (link, party, conflict and duplicate reasons, a letter's reissue reason, an AI suggestion's output). They are now cleared at the tombstone, and a catalog-driven test keeps any new free-text column from being missed.
- **Q174's follow-up:** ADR-0030 (Proposed, in PR #624, not yet on `main`) shows a desk filing's receipt on a citizen display paired with the desk, sealed to a key only that display holds. It is for citizens with no phone and for discreet cases. Part a, the database and the seal, is #625. Q184 asks the client about the devices.
- **Decisions waiting for `obssa`:** add ADR-0030 to the table in §4.
- **Questions open on `main`:** 130, with Q184.

## 7. Since §6 (2026-12-13, evening)
Figures from `main` at `db63013` (CI run 49115665973):

| Measure | Figure |
|---|---|
| Tests | 3,812, with 50,476 assertions |
| Line coverage | `app/Actions` 98.7%, `app/Domain` 98.7%, `app/Audit` 95.3% (the gate is 90%) |
| Migrations | 158 |
| Action classes | 228 |
| Console commands | 30 |
| Filament pages | 49 |

- **ADR-0030 and the paired desk display** are on `main`: the ADR (#624) and parts a–d (#625–#628). The decision stays Proposed.
- **The retention gap** found by data model §11 test 11 is fixed on `main` (#622).
- **Tests from the design documents' own lists, now on `main`:**
  - architecture.md §11 tests 1, 2 and 6: entry points write nothing themselves, each site refuses the other's routes, and the staff network guard holds with a valid session (#636, #630, #634).
  - data model §11 test 1: every runtime role is refused every table right it is not given (#644).
  - notifications.md rules 3, 4 and 7, and a notice never gets another case's contact (#642, #650).
  - domain model rules 2, 5 and 6, and data rule 3: the public stage is a pure function of state and closure reason (#646, #658; Q185, Q186).
  - the receipt and PIN after a real T19 and T21, and the discreet switch through the citizen function (#652, #648).
  - the exclusion in every state and on every staff transition, and a raw-SQL leak test for the four excluded personas (#656, #654).
  - threat model §6.1 test 3b: a wrong PIN takes the time of a right one (#640).
  - the tests behind data model §11 rules 5–10 and 12, and behind i18n.md §8, recorded (#660, #664).
- **Two flaws were found by these tests and fixed:**
  - **A conflict-of-interest transfer was counted against the transfer cap,** so a case with a real conflict could be stuck in a conflicted office. It now passes the cap, uncounted (#662). Q187 asks whether it should need a recorded conflict.
  - **A split part, or a retaliation follow-up, kept a frozen copy of its original's exclusions.** A later change to the original never reached it. Exclusions now follow the original live, and a nightly check repairs and records any drift (#666; Q188). The DPO sees each repair as a system alert (#668).
- **Flaky tests fixed:** the breach register (#632) and receipt character frequencies (#638). One more, in `SubjectRequestsPageTest`, is fixed in #676, open.
- **Open pull requests:**

  | PR | What it does |
  |---|---|
  | #670 | The crypto discovery rule (threat model §7.2): every crypto call stays in 28 reviewed files |
  | #672 | An alert to administrators and the DPO when the contact-read cap is reached (threat model §6.7; Q189) |
  | #674 | Results for threat model §11 items 1–4, 8 and 9, and a leak test on the Livewire state each page sends |
  | #676 | The `SubjectRequestsPageTest` flake |

- **Threat model coverage:** a pass over every TM row found five controls not built yet:
  - TM-1.4, the signed SMS webhook
  - TM-7.1, the AI sidecar
  - TM-8.4, push metadata
  - TM-9.1 and TM-9.2, the mobile app and PWA drafts

  Several more wait for OpenBao, Alertmanager or staging. The ones a test can cover now are the next slices.
- **Decisions waiting for `obssa`:** ADR-0025 to ADR-0030, all Proposed.
- **Questions:** 133 rows are marked Open on `main`, including Q185 to Q188. Q189 is in #672.

## 8. Since §7 (2026-12-13, night)
- **Merged (#678 to #726):** each closes a threat-model row or a gap that row's test found.
  - *Identity:* the `acr` check on Fayda tokens (#680, TM-3.4); OTP budgets per block of numbers (#692, TM-3.5); wrong PINs since the last opening, told to the citizen (#700, TM-3.3).
  - *Receipt:* guesses counted with an alert to administrators (#718, §6.1 control 5); the saved receipt sheet as an A5 PDF (#724, control 6a).
  - *Staff site:* the `__Host-` session cookie (#686, TM-4.4); global search, database notifications and broadcasts off by name (#684); mass assignment pinned (#688); each Filament upgrade stopped for a leak review (#716).
  - *Evidence:* a per-day file cap and an early alert (#696, #702); safe copies of DOCX, XLSX and PDF without their properties, through qpdf, with a health check (#698, #706, #710).
  - *Exclusions and leaks:* the unsealed identity kept nowhere (#682); the application log scrubbed (#694); the DPO alerted to unusual case openings (#712, TM-5.4); duplicate hints that name no case (#722, TM-7.3); a merged case and its primary share exclusions, and the merge link shows only to those who may open the primary (#726, TM-5.3).
  - *Results recorded* for rows whose tests already existed (#704, #714, #720).
- **Open pull requests,** a chain on #726:

  | PR | What it does |
  |---|---|
  | #728 | A locked unknown receipt answers exactly as a locked known one (TM-3.1, TM-3.2) |
  | #730 | Livewire state on staff pages holds scalars only (§6.3, TM-5.2) |
  | #732 | A reviewed list of every SQL text built from a variable, and no unescaped Blade output (TM-1.3) |
  | #734 | Results for TM-4.1 and TM-8.3 |
  | #736 | The worker that parses uploads can no longer read interim replies (TM-6.1, Q203) |

- **Threat model coverage:** once #736 is merged, every row has a Result except these, each waiting for something outside this repository:
  - TM-1.2, load test: staging (Q30)
  - TM-1.4, signed SMS webhook: the aggregator choice (Q13a)
  - TM-1.6, the `.gov.et` domain and the official stores: hosting
  - TM-7.1, the AI sidecar: ADR-0012
  - TM-9.1 and TM-9.2, the app lock and PWA drafts: Lane 2's mobile and PWA builds
  - TM-10.1 and TM-10.2, OpenBao policies and signed images: the OpenBao adapter and the in-country runner
- **Decisions waiting for `obssa`:** ADR-0025 to ADR-0030, all Proposed. Q189 to Q203 were added in this stretch, each with a working assumption.

## 9. Since §8 (2026-12-13, late night)
Figures from `main` at `2e1c788` (CI run 49168617989):

| Measure | Figure |
|---|---|
| Tests | 4,278, with 53,495 assertions |
| Line coverage | `app/Actions` 98.7%, `app/Domain` 98.7%, `app/Audit` 95.3% (the gate is 90%) |
| Migrations | 179 |

- **The ASVS verification ledger** ([`asvs-verification.md`](asvs-verification.md), #744; Q206, Q207) lists every chapter at its target level with the tests behind it. Each gap a test could close was closed by its own pull request and recorded as a Result:
  - *Input and output:* formula cells escaped in the audit-log CSV (#746); every citizen API answer checked against its OpenAPI schema (#788); an invalid-input test for every citizen API write (#829); a length limit on every staff form field (#835).
  - *HTTP:* the site's own host only, and redirects that stay on the site (#758); no GET changes stored state (#764); the Content-Type of every answer and the HTTPS redirect (#770); no CORS headers for any other origin (#785); a cookie-size test (#810, Q230); `no-store` on the citizen API's errors (#831); CSP violation reports to each site's own endpoint (#839, Q235).
  - *Staff sign-in and sessions:* the per-address sign-in limit (#748); Clear-Site-Data at sign-out (#750); session IDs and Argon2id hashes (#752); ending other sessions, and all of them on a password change (#754); a password and a code before any second-factor change, which is audited (#760, #762); a TOTP code refused once used (#766); pasting allowed and no expiry (#768); a new session ID at each step-up (#822); a notice to staff about failed sign-ins to their account (#818, Q232); an administrator signs another person out everywhere (#837, Q234).
  - *Staff accounts:* the first administrator by a console command (#792, ADR-0032); new accounts by request, second approval and a one-use invitation, with its e-mail, its page, its state and resend, and an alert when it is not delivered (#794–#802, ADR-0033); the reset of a lost authenticator (#804–#808, ADR-0034).
  - *Fayda:* forged and wrong-algorithm id_tokens refused (#784); `max_age` and `auth_time` (#812, Q231); eSignet's issuer metadata pinned (#814); a circuit breaker, so sign-in answers 503 at once when eSignet is down (#841, Q236).
  - *Errors, logs and code:* a generic answer that fails closed on an unexpected error (#783, Q218); staff pages refused with 403 or 404 are audited (#756), and so are rate-limit refusals (#825, Q233); no secret compared with `==` (#786); no redirect followed on outbound calls (#787); upload fixtures with polyglots, symbolic links and unsafe names (#820); concurrency tests for the step-up, the lockout, the audit chain and two transitions of one case (#827, #833); Dependabot for the Composer packages (#816).
- **Also merged:** statement timeouts and a per-person limit on staff search (#740, Q204); notices held during a declared shutdown, then sent one per case (#742, Q205).
- **What the ledger still waits for,** each outside this repository: staging (Q30) for load tests, TLS between services, Valkey ACLs and the egress proxy; OpenBao; Loki and GlitchTip; Semgrep and the ZAP baseline on staging. The citizen sessions' lengths stay the recorded deviation of Q147.
- **Decisions waiting for `obssa`:** ADR-0025 to ADR-0030 and ADR-0032 to ADR-0034, all Proposed. ADR-0031 (the mobile app after the first release, Q222) is `Obssah`'s draft #790, waiting for `obssa`'s decision.
- **Questions:** 148 rows are marked Open on `main`; Q204 to Q236 were added in this stretch, each with a working assumption.
- **Next, after Gate 1B:** the citizen site's screens A01–A30 are Phase 2 in the work plan. Beyond the home page, the letter check and the desk display, they are not built; the API they call is.

## 10. Since §9 (2026-12-14)
Figures from `main` at `5fc6e96` (CI run 49245013739):

| Measure | Figure |
|---|---|
| Tests | 4,731, with 58,073 assertions |
| Line coverage | `app/Actions` 98.4%, `app/Domain` 98.8%, `app/Audit` 95.3% (the gate is 90%) |
| Migrations | 189 |

- **The citizen website is built** (#844–#938, then A09 below). Every MVP screen, A01 to A31, is in Blade with no client framework (ADR-0021). Each screen's state and pull requests are in [`citizen-site-status.md`](../13-ux-design/citizen-site-status.md); only the voice note (A11) is left, for v1.1. Among them:
  - filing online, with its category questions, place and date, files and receipt (A04–A15);
  - tracking by receipt and PIN, with messages, withdrawal, rating, appeal, letters, hearings and shutdown pauses (A16–A22);
  - sign-in by phone code or Fayda, My grievances, and adding one's name to an anonymous grievance (A05, A23, A25);
  - rights, help, statistics, stories and open data (A27–A29);
  - an offline page and an outbox. A form or a filing sent twice takes effect once, on the website and on `/api/v1` with an Idempotency-Key (Q270–Q274).
  - Two axe sweeps found 0 violations in en and am, light and dark, at 360 px.
- **Decisions by `obssa` (#945):** ADR-0031 accepted: the mobile app ships after the first release. ADR-0035 accepted: the filer may name the official at filing. The working assumptions of 233 open questions became decisions ([`00-open-questions.md`](../00-open-questions.md), "Decisions of 2026-12-14"). 48 stay open, each needing something from outside the project.
- **A09, the official named at filing (ADR-0035):**
  - an administrator lists officials for filers one by one, with a step-up (#947);
  - `/api/v1` gives the officials and takes the choice (#949);
  - the website asks for it in the wizard (#951), the desk page takes it for the citizen (#953), and the tracked case shows the office named, never the official (#955).
  - The official named and their line manager are kept out of the case from the moment it is filed. Q264, whether officials' names may be public at all, stays open: staging lists synthetic officials only.
- **Questions:** Q276 to Q279 were added in this stretch, each with a working assumption.
- **Still waiting,** as in §3: a staging server (Q30), the client's walk-through on it, #47, and the tags. ADR-0025 to ADR-0030 and ADR-0032 to ADR-0034 are still Proposed.
- **Next:** the first release now waits on staging (Q30), the client's walk-through, and the Harari and Afaan Oromoo texts from human translators. The mobile app follows the first release (ADR-0031).

## 11. Since §10 (2026-12-14, later)
Figures from `main` at `51b248c` (CI run 49296484983):

| Measure | Figure |
|---|---|
| Tests (local run) | 4,769: Database 3,263, Staff 746, Feature 301, Unit and Architecture 459 |
| Migrations | 191 |

- **Decisions by `obssa`:** ADR-0036 (text messages: filing and status by short code), ADR-0037 (no Telegram bot in v1.1) and ADR-0038 (voice notes) were accepted.
- **Voice notes (ADR-0038) are built**, behind the D13 flag `intake.voice_notes`, which is off:
  - part a (#968, #970): WebM/Opus is accepted, and the worker makes a cleaned Ogg/Opus copy of every sound with FFmpeg, with no tags; a voice note longer than 300 seconds is quarantined;
  - part b (#971, #974): the citizen records on the tracked case page, with the warning that a voice can identify them and a required tick; without a recorder, the same form takes a sound file (Q286);
  - part c1 (#972, #975): staff play a sound's cleaned copy on the case page, recorded as a view; the original still downloads with a code;
  - part c2 (#973, #977): the officer asks for a voice note's translation and names the language spoken; a translator of that language listens to the cleaned copy on the translation requests page, each listen in custody and the audit log, and writes the translation (Q287).
- **ADR-0036 waits on the short code** (Q13, Q13a) and the aggregator's agreement (Q281): its parts a to c are built only once those exist. ADR-0037 needs no code; its document changes are made.
- **Before voice notes are turned on:** the worker needs FFmpeg with libopus (`GMS_FFMPEG`), and the om and har texts of the recorder need the human translators.
- **Still waiting,** as in §10: staging (Q30), the client's walk-through, the Harari and Afaan Oromoo texts, #47 and the tags.

## 12. Since §11 (2026-12-15)
Figures from `main` at `319bbfa` (CI run 49662302111):

| Measure | Figure |
|---|---|
| Tests (local run) | 4,843: Database 3,314, Staff 768, Feature 301, Unit and Architecture 460 |
| Migrations | 198 |

- **Text messages on the short code (ADR-0036) are built**, behind the D13 flag `channel.sms_inbound`, which is off:
  - part a (#1011): the aggregator's webhook, a gateway port, and the flag;
  - part b1 (#1013): HELP, and unknown keywords, answer by a sealed reply (Q288, Q289);
  - part b2 (#1015): STATUS with the receipt and PIN, under the same lockout as the citizen site (Q290);
  - part b3 (#1017): STOP ends text notices to the number (Q291);
  - part c1 (#1019): file a grievance by text; the reply carries the receipt and PIN (Q292);
  - part c2 (#1021): CALL asks for a call-back, which the desk sees on a page of its own (Q293);
  - part d1 (#1023): the replies are D08 message templates, checked against the 67-character Ethiopic part (Q294);
  - part d2 (#1025): each language can have its own words for the keywords, approved in D08; a word in one language answers in that language (Q295);
  - part d3 (#1027): the DPIA rows for filing by text, and the OpenAPI note.
- **Before ADR-0036 is turned on:** the short code (Q13, Q13a), the aggregator's agreement and the legal check (Q281), and the om and har texts of the replies and the keyword words from the human translators.
- **Still waiting,** as in §11: staging (Q30), the client's walk-through, the Harari and Afaan Oromoo texts, #47 and the tags.

## 13. Since §12 (2026-12-15)
Figures from `main` at `9d1e005` (CI run 49668844235):

| Measure | Figure |
|---|---|
| Tests (local count) | 4,870: Database 3,339, Staff 768, Feature 303, Unit and Architecture 460 |
| Migrations | 198 |

- **Merged (#1029 to #1041),** each closing a row of the threat model, the domain model, i18n or ASVS that a test can cover today:
  - §12 itself (#1029), and the TM-1.4 result for the signed SMS webhook (#1031).
  - *Case page (A17):* the stage's sub-note (information needed, paused) and the closure reason, in four languages, with a snapshot (#1033; domain model §1.5 rule 6; Q296).
  - *Receipt and track form:* "we never ask for your PIN" on both, tied to the receipt sheet's text (#1035; TM-1.6).
  - *Four languages:* every citizen screen, filing step and the case page answers in `en`, `am`, `om` and `har` with `<html lang>` of the language and no raw key (#1037; i18n §8, which said the check was to follow the Laravel site).
  - *Browser storage:* a Chromium check in the `prototype` job runs the real `citizen.js` and `sw.js` and finds no receipt, PIN or words in web storage, IndexedDB, cookies, the Cache Storage or the profile on disk; three planted leaks were each caught (#1039; TM-9.2).
  - *Leaving:* citizen sign-out and "Leave now" send `Clear-Site-Data: "cache"` (#1041; ASVS V14.3, citizen part; Q297).
- **Corrected:** asvs-verification.md said resumable uploads (tus) were not built; they were, in #926 (#1042).
- **Not buildable here yet:** TM-7.1 (the AI sidecar), TM-8.4's push payload (no push channel until the app, ADR-0031) and TM-9.1 (the app itself) wait for what they protect.
- **Still waiting,** as in §12: staging (Q30), the short code and aggregator (Q13, Q13a, Q281), the client's walk-through, the Harari and Afaan Oromoo texts, #47 and the tags. New questions: Q296 (a hold's reason on the case page) and Q297 (what `Clear-Site-Data` clears on the citizen site).

## 14. Since §13 (2026-12-16)
Figures from the local full run on Filament 5.12.6 (#1065):

| Measure | Figure |
|---|---|
| Tests (local count) | 4,908 |
| Migrations | 198 |

- **Merged (#1043 to #1063): an input and supply-chain security pass.**
  - *Pipeline (TM-10.2):* staging deploys only `main` of this repository, checked by a CI supply-chain test (#1045). Every outside action is pinned to a full commit with its version in a comment (#1047).
  - *Text at the door (Q298):* every text input is put into one form before the app reads it: invalid UTF-8 refused, control, invisible and bidi characters taken out, NFC. Secret fields and the Livewire snapshot are left alone (#1049).
  - *Livewire state:* the properties a page sets itself are locked, so the browser cannot change them, and every text field of both panels has a length bound (#1051).
  - *Links and stored payloads (Q299):* an outside notice's text may carry no web address or e-mail of its own (rule 5 of the template linter). A sweep stores script, handler and `javascript:` payloads in every free-text field and checks that the citizen pages and the staff case page show them as text (#1054).
  - *Cookies:* the citizen session, language and XSRF cookies are Secure everywhere but `local` and `testing`, and the deploy smoke test fails a cookie without Secure (#1055).
  - *Dependencies:* the Symfony and `nette/php-generator` advisories published on 16 December made `composer audit` fail on every branch; patched to Symfony 8.2.2 and nette 4.2.5 (#1063).
- **Then merged (#1065, #1067): the dependency updates Dependabot opened on 16 December.**
  - Filament 5.12.6 and Livewire 4.4.13, after the §6.3 review (#1065).
  - The pinned actions moved to their current majors (#1067).
  - These replace Dependabot's #1056 to #1061, which are closed. #1060's lock also moved unrelated packages, which are left to their own updates. The action pins were checked against their tags with `git ls-remote` and taken in one change authored here.
- **Still waiting,** as in §13: staging (Q30), the short code and aggregator (Q13, Q13a, Q281), the client's walk-through, the Harari and Afaan Oromoo texts, #47 and the tags. New questions: Q298 and Q299, each with a working assumption.

## 15. Since §14 (2026-12-23 and 24)
Figures from CI on `main` at 104fdaa (#1086):

| Measure | Figure |
|---|---|
| Tests (CI count) | 4,928 |
| Migrations | 199 |

- **Merged (#1078): staging on the shared cPanel account, for now (ADR-0039, which supersedes ADR-0024 in part; Q30 stays open).**
  - The host's PostgreSQL 13 cannot hold the schema, so the account runs its own PostgreSQL 18 and Valkey on Unix sockets only, from `scripts/deploy/cpanel/stack.sh`. Cron stands in for the systemd units, through `run.sh` and `gms.cron`.
  - After each switch, `after-switch.sh` writes the two docroots. They get basic auth, HTTPS only, PHP only through `index.php`, and no dotfiles. The citizen site has no client address or user agent before Laravel starts (`server-vars.php`).
  - The host has no `/dev/fd`, so `release.sh` no longer uses process substitution. A test keeps it out of the deploy scripts.
  - Deployed by hand with the same steps as the workflow until the `staging` environment exists. The smoke test passes all 14 checks.
- **Then merged (#1080 to #1086):**
  - `league/commonmark` 2.11.1 for the advisory of 23 December. The `openspout` advisory has no fix that Filament allows yet. It is ignored in `composer audit`, with the reason recorded, until #1079 closes (#1080).
  - The `failed_jobs` table the queue writes to, open only to the worker. Failed jobs are pruned after 7 days (Q300) (#1082).
  - Laravel 13.49, laravel-health 1.43, php-jwt 7.3.1, Pint 1.33 and Collision 8.10. `setup-php` is pinned to a commit. These replace Dependabot's #1071 to #1076 (#1084).
  - The health check for an optimized app now looks at the config cache only. The worker has no route cache by design (#1086).
- **Staging, 24 December:** the database was rebuilt empty, with a dump kept, so the first administrator could be made with real details. Synthetic data only, as before.
  - The host stops Valkey after about 2 h 40 min of running, every time; PostgreSQL is not touched. The watchdog starts Valkey again within a minute and its append-only file keeps the data. Each stop shows as a few errors on the health page and may sign out a staff session.
- **Still waiting,** as in §14, plus two staging steps:
  - DNS records for `gms` and `gms-staff`, not proxied;
  - the GitHub `staging` environment, which needs the repository owner.
  - New question: Q300, with a working assumption.
