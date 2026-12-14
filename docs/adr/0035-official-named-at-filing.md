# ADR-0035: The citizen may name the official at filing, from the officials an administrator lists for their office, and the case is about them from its first moment

- **Status:** Proposed (2026-12-14). Needs obssa's acceptance. It adds to ADR-0003 and ADR-0022 and supersedes nothing.
- **Date:** 2026-12-14
- **Deciders:** Obssa
- **Related:** screen-index.md A09; domain-model.md §5 (exclusion set) and §4; data-model.md §3.1 `cases.case_parties`; staff-console-map.md D01, C05 (reported parties); ADR-0003, ADR-0022; Q35, Q81, Q248; Q264; issue #898

## Context
Screen A09 is an MVP filing step: "Directory-driven office picker; Official selector + 'I don't know the name' free text; Named official, if a system user, is auto-excluded from the case (COI rule)". The brief's hardest rule is that **the official a grievance is about must never see it** (domain-model.md §5).

What is built:
- The citizen names an office only where the category's questionnaire has an "office" question (Q97, Q248). That is an answer, not the case's office, and there is no office step of its own.
- Staff add a reported party (an office and a named official, or "unknown official") with `cases.add_party`. In the same transaction the database excludes the named official's staff account and their direct supervisor's (Q35, Q81).
- `cases.case_parties.added_by` must be a staff account, so only staff can add a party.

So today a citizen can name the official only in the description. The case reaches triage, and a party is added only when a triage officer reads the description and acts. Until then, the named official can see the case if they hold a triage or officer role in that office, or if they supervise someone who does. That gap is the one the brief forbids.

Citizens do not know staff account ids, and many do not know the official's name. Listing every official in the directory to the public would also publish the organisation chart, including people with no public role.

## Options considered
| Criterion (weight) | A. The citizen picks the official from the officials an administrator marked as listed for that office, or "I don't know the name" with a short optional hint. The database records the party as the citizen's, at filing, and works out the exclusions in the same transaction | B. A free-text name only; triage turns it into a party later | C. Nothing at filing (as now): the name, if any, is in the description | D. As A, but every active official of the office is listed, with no opt-in |
|---|---|---|---|---|
| C1 Fit (20) | 5 — A09 as designed: a selector, "I don't know the name" and automatic exclusion | 3 — the name is asked, but nothing excludes anyone until triage acts | 1 — A09 not met | 5 |
| C2 Security (15) | 5 — no moment when the named official can see the case; only listed officials are shown; a citizen names at most one official a case | 2 — the named official can see the case until triage reads it | 2 — as B | 3 — as A for the case, but the whole organisation chart becomes public, and so does who holds a staff account |
| C3 LTS (10) | 4 — one new filing path into the existing `case_parties` and exclusions | 4 | 5 | 4 |
| C4 i18n (10) | 4 — names as the administrator writes them; position titles come from the translated directory | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 — one short list per office, no script | 5 | 5 | 4 — long lists for large offices |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 5 | 5 | 4 |
| C8 Team strength (15) | 4 | 5 | 5 | 4 |
| **Score /100** | **91** | **79** | **73** | **83** |

## Decision
We will **let the citizen name the official at filing, choosing only from the officials an administrator has listed for the chosen office, or say "I don't know the name"; the database records that as the case's first reported party, added by the citizen, and works out the exclusions in the same transaction as the case itself**.

- **Who is listed:**
  - A new flag on `directory.officials`, "shown to citizens", is off by default.
  - An administrator turns it on per official in D01, with a step-up, and the change is audited.
  - Only active, listed officials of the chosen office are offered, as the display name and the position's translated title. Nothing else about them is shown: no staff account, rank or line manager.
  - Whether officials' names may be published at all, and which, is for the President's Office to confirm (Q264). Until it does, staging lists only synthetic officials.
- **At filing (T1), on the web wizard, on `/api/v1` and at the desk (C14):**
  - A step of its own, after "where": the citizen may choose the office the grievance is about (the same list, grouped by woreda, as an "office" question), then one listed official of that office, or "I don't know the name / not listed". The whole step may be skipped.
  - The office chosen here is recorded as the party's office. Routing still follows the category, and triage may route elsewhere.
  - "I don't know the name" may carry a short hint, up to 300 characters (for example "the cashier on the morning shift"). It is a case text like the description: the case's staff read it, and it is cleared at tombstone with the case's other texts.
  - At most one party a filing. More can be added by triage, as now.
- **In the database:**
  - `cases.case_parties` gains `added_by_citizen`: a party is added either by a staff account (as now) or by the filer at T1, never both. `added_role` is `citizen` for the latter.
  - `cases.register` (and the desk's and the identified filing path) takes the optional office, official and hint. It checks that the official is active, listed and in that office. In the same transaction it inserts the party and calls `cases.refresh_exclusions`, before the case can be read by anyone.
  - An official who is not listed, inactive, or in another office is refused with the same answer as an unknown one, so the API cannot be used to find unlisted officials.
  - Audited as `case.party_added` with the actor "citizen", no names, as for staff.
- **What does not change:**
  - Staff still add and remove parties on the case page (C05). Removing a party the citizen named needs a supervisor, a reason and a step-up, as now.
  - "Unknown official" excludes nobody (domain-model.md §5 rule 1).
  - The senior-official rule (Q35) applies to a citizen-named official exactly as to a staff-named one: the case goes to the independent queue.
- **What the citizen sees:** the review step and the receipt say which office and, if chosen, which official the grievance is about. The tracked case shows the office only. The name is not repeated back, in case someone else holds the receipt.

## Consequences
- **Positive:**
  - The named official never has a moment to see the case: the exclusion is in place before the first read (brief, domain-model.md §5).
  - A09 is met on every channel with one database path.
  - Administrators decide which names are public; the default publishes none.
- **Negative / risks (and mitigation):**
  - **A citizen can blind an official to a case by naming them**, even falsely.
    - That is the rule's intent: a case about someone is not theirs to handle.
    - One official a filing, a supervisor can remove a wrong party with a reason and step-up, and the audit log shows that the citizen added it.
    - Repeated abuse would show in the office's spam tab (Q140).
  - **Publishing names of officials** is a privacy choice for the region, not the system (Q264). The flag is off by default, and only names and position titles are shown.
  - **A wanted official may not be listed.** "I don't know the name" with a hint keeps the grievance moving, and triage can add the party.
  - **Schema change on `case_parties`**: a new migration, never an edit to the merged one, with cannot-tests for each refusal.
- **Follow-ups:**
  - Part a: the flag and its D01 action; the citizen path in `cases.register`; the column on `case_parties`; tests (database and cannot-tests).
  - Part b: `/api/v1` filing fields and the officials list per office (`openapi.yaml`, insert-only).
  - Part c: the web wizard step and the review and receipt lines; the desk filing page (C14); D01 page toggle.

## Sources
- screen-index.md A09; domain-model.md §5; data-model.md §3.1.
- ADR-0003 (row-level security for the exclusion rule), ADR-0022 (staff console).
- `database/migrations/2026_12_10_006800_create_case_parties.php` (reported parties and the exclusions they drive).
