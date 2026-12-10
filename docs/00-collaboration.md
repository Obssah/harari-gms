# Working together: two people, two Claude accounts, one source of truth

Two people work on the GMS at the same time, each with their own Claude account:

| Person | GitHub account | Git identity for commits | Role |
|---|---|---|---|
| Obssa (lead engineer) | [`obssa`](https://github.com/obssa) (id 28734207) | `obssa <28734207+obssa@users.noreply.github.com>` | Lane 1 owner; approves gates |
| Repository owner | [`Obssah`](https://github.com/Obssah) (id 214679865) | `Obssa <214679865+Obssah@users.noreply.github.com>` | Lane 2 owner; owns the repository settings |

The two names look alike, so **always identify people by GitHub account**, not by name. The first seven commits on `main` (up to `a0dccc2`) carry the `Obssah` identity but were made in `obssa`'s sessions; we leave that history as it is. Where older documents say "Obssa approved", they mean `obssa`.

This page is how we avoid:
- overwriting each other's work
- doing the same thing twice
- disagreeing about what is true

Every Claude session follows it, because [`CLAUDE.md`](../CLAUDE.md) points here.

## 1. One source of truth
- **`main` on GitHub (`Obssah/harari-gms`) is the only truth.** Work that is not merged into `main` does not exist yet for the other person. That includes local files, a Claude session's memory, chat messages and unmerged branches.
- **Claude memory is per account and is not shared.** Each person's Claude remembers different things. So every rule, decision or fact that both people need goes **into the repository**:
  - this page and `CLAUDE.md` for how we work
  - an ADR for decisions
  - `00-open-questions.md` and `00-assumptions.md` for questions and assumptions
- **Status lives on GitHub,** never in a shared status file that both people edit:
  - **Issues** show who is doing what.
  - **Pull requests** show the work in progress.

## 2. Divide and conquer: lanes
Work is split into **lanes**. A lane is a set of deliverables and the files that belong to them. Each person owns one lane at a time, and nobody edits a file in the other person's lane without asking in its issue first.

### Phase 1A lanes (all files under `docs/02-design/`)

| Lane | Owner | Deliverables (work-plan numbers) | Files |
|---|---|---|---|
| **Lane 1: Core and security** | `obssa` | 1 Architecture (C4) · 2 Domain model + case state machine · 3 Data model, DB roles, RLS · 6 Threat model + ASVS mapping (incl. the ADR-0017 deviation) · 7 DPIA draft | `architecture.md`, `domain-model.md`, `data-model.md`, `threat-model.md`, `dpia.md` |
| **Lane 2: Experience and operations** | `Obssah` | 4 Port list · 5 Staff console map · 8 SLA and escalation · 9 Notifications · 10 i18n · 11 Hosting annex · 12 Replace `hr` with `har` in the UX docs | `port-list.md`, `staff-console-map.md`, `sla-escalation.md`, `notifications.md`, `i18n.md`, `hosting-annex.md`, `docs/13-ux-design/*` |

Owners can be swapped by editing this table in a pull request.

### Where the lanes meet (interfaces first)

| Interface | Producer | Consumer | Rule |
|---|---|---|---|
| Case states and public stages (part of deliverable 2) | Lane 1 | Lane 2 (SLA, notifications, staff console map) | Lane 1 merges the **state list first**, as its own small PR, before the rest of the domain model. Lane 2 starts with the port list and i18n until then. |
| Roles and permissions list | Lane 1 (data model) | Lane 2 (staff console map) | Draft in the Lane 1 issue; the merged `data-model.md` is final |
| Translation tables and locale codes | Lane 2 (i18n) | Lane 1 (data model) | Lane 2 posts the locale list and message-storage needs in its issue in week 1 |
| Ported files touching security (headers, MFA, Fayda) | Lane 2 (port list) | Lane 1 (threat model) | Lane 1 reviews those rows of the port list |

If one lane needs a change in the other lane's file, it asks in that file's issue. The owner makes the change; the asker does not.

### Phase 1B and later
New lanes are agreed at each gate and written into this table: for example "Citizen site + API" vs "Staff site + database", one ported part per pull request. The rule stays the same: one owner per file set, and interfaces merged first.

### Phase 1B lanes (proposed at Gate 1A, 2026-12-10)
Step numbers are those of "Phase 1B order of work" in the [work plan](00-work-plan.md).

| Lane | Owner | Steps | Files |
|---|---|---|---|
| **Lane 1: Core, data and security** | `obssa` | 1 Clean skeleton and backend CI · 2 Database roles and RLS · ports 3.1 security headers, 3.6 Filament panels with required MFA, 3.7 Fayda client · features (step 6): intake, receipt and PIN; cases and workflow; evidence; audit | `database/` (roles, RLS, `citizen.*` functions and the migrations of Lane 1 modules), `app/Http/Middleware/` (security), `app/Filament/` panel providers and staff auth, `app/Domain/{Intake,Cases,Evidence,Audit}`, `tests/Architecture/` |
| **Lane 2: Experience and operations** | `Obssah` | ports 3.2 locale handling, 3.3 Ethiopian calendar, 3.4 translation tooling, 3.5 health and backups, 3.8 deploy scripts · 4 Staging live · 5 API contract · features (step 6): SLA, messaging and notifications, directory | `lang/`, `app/Support/Calendar/`, translation tooling, `deploy/`, `docs/api/` (OpenAPI and AsyncAPI), `app/Domain/{Sla,Messaging,Directory}` and their migrations |

- **Interface first:** step 1 (the skeleton) merges before any other code. Until then Lane 2 works on the API contract (step 5) and the deploy scripts' design, which need no code base.
- **Shared code files**, handled like the shared files in §5: `composer.json`, `composer.lock`, `config/`, `routes/`, `bootstrap/`, `phpunit.xml`, `.env.example`. On a `composer.lock` conflict, take `main`'s side and re-run `composer update <your packages>`.
- **Migrations:** each lane writes only its own modules' migrations; names keep Laravel's timestamp prefix, so both lanes can add files without conflict.

### Lane 2 taken over by `obssa` (2026-12-10)
`Obssah` has been inactive since 2026-12-09. On 2026-12-10 `obssa` decided to:
- take over **Lane 2** as well
- give the approvals that need the other person: shared files, cross-lane changes, ADRs
- merge finished pull requests once CI is green

Each Lane 2 item still gets its own issue, assigned to `obssa`, and a pull request. The lane table above is unchanged, so `Obssah` can take Lane 2 back. Gates stay `obssa`'s decision, recorded with the gate's checklist.

## 3. Claiming work (so we never do the same thing twice)
1. Every piece of work has a **GitHub issue**. Phase 1A has one issue per deliverable, labelled `lane-1` or `lane-2`.
2. **Assign the issue to yourself before you start.** An assigned issue is taken. Do not start work on an issue assigned to the other person.
3. Open a **draft pull request** as soon as the first commit is pushed. Put `Closes #<issue>` in the PR description, so the other person can see the work in progress.
4. Work that has no issue yet: open the issue first. Big or cross-lane work: say so in the issue and wait for the other person's reply, or for one working day.

## 4. Branches and merging
- **Branch from a fresh `main`.** Name the branch `<phase>/<lane>-<topic>`, for example `phase-1a/l1-state-machine` or `phase-1a/l2-port-list`.
- **One branch, one person.** Never push to, rebase or delete the other person's branch.
- **Small pull requests,** ideally under a day's work, so the other person is never far behind.
- **Before merging:**
  1. Rebase onto the latest `origin/main`.
  2. Re-run the generators if their sources changed.
  3. CI must be green on the rebased commit.
- **Reviews:**
  - **ADRs, shared files (§5), CI and anything cross-lane** need the other person's approval.
  - Lane-only documents may be merged by their owner once CI is green; the other person reviews afterwards.
- **Merge method:** fast-forward or "Rebase and merge", so each commit keeps its author. No merge commits; no squash of other people's commits.
- **Never:**
  - force-push `main`
  - rewrite history that is already on `main`
  - resolve a conflict by deleting the other person's text

## 5. Shared files (handle with care)
These files are edited by both lanes, so they are where conflicts happen:
- `docs/00-open-questions.md`, `docs/00-assumptions.md`, `docs/01-research/risks.md`
- `docs/adr/README.md` (the index) and new ADRs
- `docs/00-work-plan.md`, `README.md`, this page, `CLAUDE.md`
- `.github/`, `tools/`, `tests/`

Rules:
- **Append, don't reorder.** Add new rows at the end of a table, and change only the rows you need.
- **Keep shared-file changes in small, separate pull requests**, or in the same PR as the work that needs them, but never mixed with a large reformat.
- **Generated files** (`feature-matrix.*`, `design/harari-gms-prototype.html`) are never edited or merged by hand. On a conflict, take either side, re-run the generator and commit the result.

## 6. Numbers and IDs (ADRs, questions, assumptions, risks)
Both people may need "the next number" at the same time.
1. Before taking a number, fetch `main` and look at the open pull requests.
2. Put the number in your PR title, e.g. `ADR-0025: …` or `Q32: …`, so the other person sees it is taken.
3. If two PRs still collide, **the one merged second renumbers**.
4. CI runs `tools/check_ids.py`, which fails on duplicate ADR numbers, a missing ADR index row, or duplicate Q, LQ, A or R IDs.

## 7. Authorship
- **Each commit is authored by the person whose session made it,** with that person's own git identity from the table at the top of this page.
- **No AI attribution** in any commit or pull request: no `Co-Authored-By`, no session links, no "generated with" lines.
- Check before every push: `git log origin/main..HEAD --format='%an <%ae>'` shows only your own name.

## 8. Gates
- Only **`obssa`** approves a gate; `Obssah` sees the gate summary before the tag is pushed. Before a gate, both lanes must be merged and CI green on `main`.
- The gate summary lists each lane's deliverables. After approval, the `gate-*` tag is pushed from `main`.

## 9. One-time set-up (repository owner)
These need admin rights, so `Obssah` does them; a Claude session cannot:
1. **Collaborators:** `obssa` already has write access. Add the repository to `Obssah`'s own Claude Code environment, so their sessions can clone it.
2. **Protect `main`** (Settings → Branches):
   - require a pull request with 1 approval
   - require the status checks *Docs, ADRs and policy*, *Prototype…* and *Secret scan*
   - **require branches to be up to date before merging**
   - require linear history
   - block force pushes
3. **Merge buttons:** allow "Rebase and merge" only.
4. **Labels:** `lane-1`, `lane-2` and `shared` (already created).
5. **Tags:** push `gate-*` tags from a computer; cloud Claude sessions cannot push tags.
6. **Visibility:** make the repository private until Q02 and Q29 are answered.
