# ADR-0019: Reuse strategy: a clean Laravel 13 app with named parts ported from the Harari portals

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09). ⚠ Client contract to confirm code reuse (Q31).
- **Date:** 2026-12-09
- **Deciders:** Obssa (lead engineer)
- **Related:** ADR-0001, ADR-0002, ADR-0020 … ADR-0024; risks R11; rule "Harari text from human translators only"

## Context
The team already runs two Laravel 13 + Filament 5 sites for the Harari region:
- the ITA portal, `obssa/harari-ita-portal` at commit `9b1af65`
- the President's Office portal, `obssa/harari-pp-portal` at commit `6af9413`

Both contain work the GMS needs again:
- Ethiopian calendar
- four-language set-up with Harari
- translation tooling
- security headers
- health checks and backups
- Filament MFA
- the Fayda eSignet client
- an SSH deploy with rollback

A review of both repositories (2026-12-09) also found things the GMS must **not** inherit:
- **Size and coupling.** About 73k lines of code, with content modules (news, events, projects, documents) tied into shared models.
- **IP capture.** The `sessions` table stores `ip_address` and `user_agent`, and some code calls `request()->ip()`. Anonymous filers must leave no IP trail (see the privacy rules in the brief).
- **Foreign services.**
  - Cloudflare Turnstile: Cloudflare is banned, and ADR-0014 rules out CAPTCHA SaaS.
  - The Sentry SDK pointed at a hosted service (ADR-0015).
  - Google and LLM machine-translation providers: Harari text comes from human translators only, and no citizen text may go to foreign SaaS.
- **Hosting.** Shared cPanel hosting, which cannot run the GMS's PostgreSQL, Valkey, workers or ClamAV.

## Options considered
| Criterion (weight) | A. Clean Laravel 13 app + named ports with provenance | B. Fork the ITA portal and cut it down | C. Greenfield, no reuse |
|---|---|---|---|
| C1 Fit (20) | 5 — only GMS code; proven parts brought in deliberately | 3 — 73k LOC of content-domain coupling to untangle | 4 — clean, but slower |
| C2 Security (15) | 5 — every ported file is reviewed on the way in | 3 — IP capture, Turnstile, Sentry and MT providers must all be found and removed; leftovers are likely | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 5 — keeps the working Harari/Ge'ez set-up and Ethiopian calendar | 5 | 3 — calendar and translation tooling redone |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 5 — nothing foreign comes across | 3 — foreign services wired in | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 — the team wrote these parts | 5 | 4 |
| **Score /100** | **94** | **76** | **80** |

## Decision
We will start a **clean Laravel 13 application** and **port named parts** from the two portals. Copying a whole module is not allowed.

**Candidate port list** (confirmed file by file in Phase 1A, `docs/02-design/port-list.md`):

| Part | Source (PP@6af9413 unless noted) | GMS change on the way in |
|---|---|---|
| Ethiopian calendar | `app/Services/Calendar/EthiopianCalendar.php`, `EthiopianDate.php`, `app/Filament/Support/CalendarDate.php` | Add tests against known EC/GC pairs; check the holiday calendar (screen D07) |
| Locale handling | `app/Http/Middleware/SetLocale.php`, `SetAdminLocale.php`, `app/View/Components/LocaleMeta.php` (ITA@9b1af65); `app/Domain/Translation/Support/Locales.php` | Locale codes `har`, `om`, `am`, `en` (BCP 47); `/{lang}/` URLs |
| Translation tooling | `app/Domain/Translation/*` (UI strings, revisions, glossary, import/export), `ManageTranslations` page, coverage widgets | **Remove** `GoogleTranslationProvider`, `LlmTranslationProvider`, `MachineTranslator` and the `TranslateMissingStrings` job. Harari stays draft until a human translator approves it |
| Security headers | `app/Http/Middleware/SecurityHeaders.php` (ITA) | Strict CSP with nonces; no third-party origins; separate policies for citizen and staff hosts (ADR-0020) |
| Health and backups | `app/Domain/Health/*`, `config/health.php`, `config/backup.php`, `BackupBeforeMigrateCommand` (ITA) | Backups encrypted and kept in Ethiopia (ADR-0013); no mail or Slack notifiers to foreign services |
| Staff MFA | Filament `AppAuthentication` set-up with required MFA | See ADR-0023 |
| Fayda eSignet client | `app/Services/Fayda/FaydaClient.php`, `FaydaException.php` (PKCE S256, `private_key_jwt`, nonce and JWKS checks) | Citizen site only; keep only the claims we need (data minimisation, Phase 1A DPIA) |
| Deploy scripts | `scripts/deploy/{release,pre-release,rollback,smoke}.sh` (ITA) | Adapt for staging (ADR-0024); production deploys use the in-country runner (ADR-0018) |
| CI building blocks | `.github/workflows/ci.yml`, `security-audit.yml`, `scripts/check-hardcoded-strings.py`, `scripts/coverage-gate.py` (ITA) | Merge into this repo's `ci.yml` in Phase 1B |
| Brand and fonts | `scripts/brand`, `scripts/fonts` (ITA) | Use the Gate D "Jugol" tokens and the GMS emblem; fonts stay self-hosted |

**Never ported:**
- content modules (news, events, projects, documents, statistics)
- `sentry/sentry-laravel` and any hosted error-tracking set-up
- Cloudflare Turnstile
- machine-translation providers
- cPanel and `.htaccess` hosting files
- any code that stores or logs IP addresses or user agents for citizens
- the portals' database schema, migrations and data

**Provenance rule.** Every ported file:
- arrives in its own commit, titled `port: <part> from <repo>@<sha>`
- carries a header comment naming its source path and commit
- is listed in `docs/02-design/port-list.md` with the changes made

A reviewer checks each port against the "never ported" list before merge.

## Consequences
- **Positive:**
  - GMS-only code, while proven, already-reviewed parts are reused.
  - Ported code is checked against the GMS rules at the point of entry, not hunted for later.
- **Negative / risks:**
  - Ported code may carry assumptions from a content site, for example MySQL-only queries or the session driver. Mitigation: every port lands with tests and runs on PostgreSQL in CI.
  - The portals may diverge from the GMS later. Accepted: the GMS does not track upstream; fixes found in either direction are copied by hand and noted.
- **Follow-ups:**
  - Phase 1A: confirm the file-by-file port list and licence or ownership of the portal code (both repos belong to the same owner; ⚠ confirm that the client contract allows reuse, Q31).
  - Phase 1B: port in the order given in the work plan.

## Sources
- Review of `obssa/harari-ita-portal` @ `9b1af65` and `obssa/harari-pp-portal` @ `6af9413` (read-only copies, 2026-12-09).
