# Work plan

How the Harari GMS is delivered. The plan follows the gated process in the agent prompt. **Work stops at every gate until `obssa` approves it explicitly.** Two people work on it in parallel: `obssa` and the repository owner `Obssah` (see [`00-collaboration.md`](00-collaboration.md)).

## Phases and gates

| Step | What | Output | Status |
|---|---|---|---|
| Gate D | UI/UX design first: all 97 screens, brand, 4 languages | `design/prototype/`, `docs/13-ux-design/` | ✅ Approved |
| Phase 0 → **Gate 0** | Research: benchmarks, feature matrix, legal and standards, integrations and hosting, language AI, risks, stack ADRs | `docs/01-research/`, `docs/adr/` | ✅ Approved 2026-12-09 (tag `gate-0`) |
| Phase 1A → **Gate 1A** | System design. **No production code.** | See "Phase 1A deliverables" | ✅ Approved 2026-12-10 ([`02-design/README.md`](02-design/README.md)) |
| Phase 1B → Gate 1B | Backend, API and both sites' foundations | See "Phase 1B order of work" | ⏳ **In progress**, in two lanes ([`00-collaboration.md`](00-collaboration.md)) |
| Phase 2 | Applications and pilot | Citizen site screens A01–A30 (Blade), staff and admin panels C01–C21, D01–D18 (Filament), mobile app (React Native), SMS channel, pilot deployment in Ethiopia | Not started |

**Phase 2 started early (2026-12-13).** `obssa`, who approves the gates, asked to start the citizen web screens (A01–A30) before Gate 1B: "continue with the citizen web screens, don't wait". Gate 1B still waits on staging (Q30), and only its sign-off closes Phase 1B. The citizen screens are built in small slices on the Phase 1B foundations, first the layout, A01 and A02b (issue #844, Q237).

## The stack in one paragraph

One **Laravel 13** codebase (PHP 8.4) runs as **two sites** (ADR-0020):
- a **citizen site**: server-rendered Blade pages with a service worker, plus `/api/v1` for the mobile app and SMS (ADR-0021)
- a **staff site**: **Filament 5** staff and admin panels (ADR-0022) with built-in, required MFA and step-up (ADR-0023)

Both call one application layer of actions, policies and the audit writer (ADR-0001). The rest of the stack:
- **Data:** PostgreSQL 18 with per-site roles and row-level security (ADR-0003), Valkey (ADR-0004), and a self-hosted S3 API store (ADR-0006).
- **Uploads:** ClamAV + CDR (ADR-0011).
- **AI:** an optional AI sidecar (ADR-0012).
- **Mobile:** a React Native app (ADR-0009).

We start clean and **port named parts** from the Harari ITA and President's Office portals (ADR-0019).

## Decisions taken

| Date | Decision | Record |
|---|---|---|
| 2026-12-09 | Gate D design approved | `docs/13-ux-design/` |
| 2026-12-09 | GitHub repository `Obssah/harari-gms` with CI; each person authors their own commits, with no AI attribution | ADR-0018, README |
| 2026-12-09 | Start a clean Laravel app and port named parts from the portals (not fork-and-cut) | ADR-0019 |
| 2026-12-09 | One codebase, two sites | ADR-0020 |
| 2026-12-09 | Citizen web in Blade (supersedes Next.js, ADR-0007) | ADR-0021 |
| 2026-12-09 | Staff screens follow Filament's layout, branded with the Jugol tokens; Gate D mock-ups are the reference for content and flows, not pixels (supersedes React SPA, ADR-0008) | ADR-0022 |
| 2026-12-09 | Built-in staff MFA and step-up (supersedes Keycloak, ADR-0010) | ADR-0023 |
| 2026-12-09 | PostgreSQL with per-site roles and RLS | ADR-0003 (amended) |
| 2026-12-09 | A small staging server with synthetic data only | ADR-0024 |
| 2026-12-09 | Receipt: 16 characters + PIN, with a documented ASVS 11.5.1 deviation | ADR-0017 |
| 2026-12-09 | The 11 challenged feature priorities accepted | `01-research/feature-matrix.md` |
| 2026-12-09 | **Gate 0 approved**; all Phase 0 ADRs accepted | `docs/adr/README.md` |
| 2026-12-09 | Two people, two lanes: Lane 1 `obssa`, Lane 2 `Obssah` | `00-collaboration.md` |
| 2026-12-10 | **Gate 1A approved**; all Phase 1A design documents accepted | `02-design/README.md` |
| 2026-12-10 | `obssa` takes over Lane 2 and the approvals while `Obssah` is inactive; Phase 1B Lane 1 work (#49 to #85) merged | `00-collaboration.md` |
| 2026-12-14 | The mobile app ships after the first release (v1.1); the web site, SMS and desk filing carry the launch | ADR-0031 |
| 2026-12-14 | The citizen may name the official at filing (A09), from officials an administrator lists | ADR-0035 |
| 2026-12-14 | The working assumptions of 233 open questions become decisions; 48 stay open for the client, the law or NIDP | `00-open-questions.md`, "Decisions of 2026-12-14" |
| 2026-12-14 | Backups on the database host; letter PDFs; the desk receipt by SMS and on a paired display; staff uploads; hardware keys for the privileged roles (built once Q38 is yes); the first administrator, staff invitations and authenticator resets | ADR-0025 to ADR-0030, ADR-0032 to ADR-0034 |
| 2026-12-14 | v1.1 channels: SMS filing and status check on a short code (E01); no Telegram bot in v1.1 (E02); voice notes kept as evidence and transcribed by people (A11) | ADR-0036, ADR-0037, ADR-0038 |
| 2026-12-14 | Officials' names may be shown to citizens (Q264); Fayda sign-in waits for a later release, its flag stays off; staff security keys (ADR-0029, #47) are for the far future | `00-open-questions.md`, "Decisions of 2026-12-14, later" |

## Actions after Gate 0 (`obssa`, with the client)
1. **Send to the client:**
   - LQ-01 … LQ-21 to the client's counsel
   - Q29 (GitHub hosting), Q30 (staging location), Q31 (code reuse)
2. **Long-lead items to start:** ECA registration, Fayda partner portal, SMS short code, hosting quotes.
3. **Repository visibility:** the repository is public. We recommend making it private until Q02 (emblem and name) and Q29 are answered.

## Phase 1A deliverables (design only, in `docs/02-design/`)

| # | Deliverable | Notes |
|---|---|---|
| 1 | Architecture (C4 levels 1–3) | Two sites, one application layer, workers, sidecars; network zones; the staff VPN (Q26) |
| 2 | Domain model and case state machine | Internal states vs public stages; transfers, appeals, withdrawals |
| 3 | Data model | Tables, field-level encryption, the identity vault, **database roles and RLS policies** (ADR-0003 amendment) |
| 4 | **Port list** (`port-list.md`) | File by file from ITA@9b1af65 and PP@6af9413: what is ported, what changes, what is never ported (ADR-0019) |
| 5 | **Staff console map** (`staff-console-map.md`) | Each screen C01–C21, D01–D18 → a Filament resource or custom page (ADR-0022) |
| 6 | Threat model + ASVS 5.0 mapping | STRIDE per trust boundary; special focus on Filament's direct model access, break-glass and the receipt; the ADR-0017 deviation entry with its test cases |
| 7 | DPIA draft | Uses the LQ answers as they arrive |
| 8 | SLA and escalation design | 21 calendar days, interim reply, transfer cap, shutdown pauses (Q25) |
| 9 | Notification design | Content-free SMS and push; templates per language |
| 10 | i18n design | Locale tags `har`, `om`, `am`, `en`; message format and plurals; export to the mobile app; translator workflow without machine translation |
| 11 | Hosting requirements annex | For the quotes (ADR-0013), plus the staging server (ADR-0024) |
| 12 | Fix the prototype docs | Replace `hr` with `har` in `docs/13-ux-design/` |

## Phase 1B order of work

Each step is one or more pull requests. Each must have CI green before the next starts.
1. **Clean skeleton:** `laravel new` with Laravel 13 and PHP 8.4 on PostgreSQL 18, then:
   - the `GMS_SITE` switch (ADR-0020)
   - **backend CI jobs:** Pint, Larastan, Pest, `composer audit`, architecture tests
2. **Database roles and RLS:** migrations for the roles, plus the "cannot" tests (ADR-0003).
3. **Ports, one part per PR** (ADR-0019), in this order:
   1. security headers
   2. locale handling
   3. Ethiopian calendar
   4. translation tooling without machine translation
   5. health and backups
   6. Filament panels with required MFA
   7. Fayda client
   8. deploy scripts
4. **Staging live** (ADR-0024): the server set-up, the deploy workflow, smoke tests and rollback.
5. **The API contract:** OpenAPI 3.1 and AsyncAPI specs.
6. **GMS features**, module by module (ADR-0001): intake and receipt + PIN, cases and workflow, SLA, messaging, evidence, directory, audit. Each lands with its leak tests.

## How we work

Two people work in parallel, in lanes. The full rules for claiming work, branches, shared files, IDs and merging are in [`00-collaboration.md`](00-collaboration.md); every Claude session reads them through [`CLAUDE.md`](../CLAUDE.md). In short:


**Repository and authorship**
- The repository is `github.com/Obssah/harari-gms`.
- Each commit is authored by the person whose session made it, with their own identity (table in [`00-collaboration.md`](00-collaboration.md)).
- No co-author or tool trailers in commits; no "generated with" lines in pull requests.

**Branches and pull requests**
- One issue and one branch per piece of work, named `<phase>/<lane>-<topic>`, e.g. `phase-1a/l1-threat-model`. Assign the issue to yourself before you start.
- Changes merge into `main` by pull request, only when CI is green. The PR template's checklist covers the rules below.

**CI and gates**
- CI must always pass, including:
  - ADR scores
  - links and policy checks
  - contrast
  - prototype screens and axe
  - gitleaks
  - from Phase 1B, the backend jobs

  A failing check is fixed, never skipped.
- Each gate ends with a summary, the decisions needed and a `gate-*` tag. The tag publishes a release snapshot.

**Decisions**
- Every significant decision gets an ADR, scored on the shared criteria and checked by `tools/check_adr_scores.py`.
- **A changed decision gets a new ADR**; the old one is marked "Superseded by" and kept (see `docs/adr/README.md`).

**Ported code**
- Every ported file arrives in its own `port:` commit, carries a source header (repo, path, commit), and is listed in `docs/02-design/port-list.md`.
- The reviewer checks it against the "never ported" list in ADR-0019.

**Questions**
- Open questions and assumptions are logged in `docs/00-open-questions.md` and `docs/00-assumptions.md`.
- Work never waits on an answer; we use the logged assumption until the client replies.

**Rules that never change**
- synthetic data only, including on staging
- no trackers, analytics SDKs, reCAPTCHA or foreign SaaS for citizen data
- no IP addresses or user agents stored for citizens
- citizen data stays in Ethiopia
- no Drupal, CiviCRM, S3, Azure Blob or Cloudflare
- no USSD
- Harari text comes from human translators only, never machine translation
