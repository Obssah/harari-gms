# ADR-0003: Database: PostgreSQL 18

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0002, ADR-0005, ADR-0006, ADR-0020, ADR-0022
- **Amended:** 2026-12-09 — database roles and the RLS role of Filament (see "Amendment" below)

## Context
Needs:
- transactional case data
- an append-only, hash-chained audit log
- per-tenant-unit access rules (defence in depth for the conflict-of-interest exclusion)
- JSON for versioned questionnaire answers
- full-text search and vector similarity (duplicates, routing suggestions)
- point-in-time recovery to a second Ethiopian site

## Options considered
| Criterion (weight) | A. PostgreSQL 18 | B. MySQL 8.4 LTS | C. MariaDB 11.4 LTS |
|---|---|---|---|
| C1 Fit (20) | 5 — Row-Level Security, JSONB, `pgvector`, FTS, partial indexes, `pgcrypto` | 4 — JSON, FTS; no RLS; vectors only in recent HeatWave/9.x | 4 |
| C2 Security (15) | 5 — RLS as a second guard behind app authz | 4 | 4 |
| C3 LTS (10) | 5 — 5-year support policy; v18 supported to Nov 2030 ([PostgreSQL versioning](https://www.postgresql.org/support/versioning)) | 5 | 5 |
| C4 i18n (10) | 5 — ICU collations | 4 | 4 |
| C5 Low bandwidth (10) | n/a (server-side) → 4 | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 5 | 4 |
| C8 Team strength (15) | 5 | 5 | 4 |
| **Score /100** | **96** | **89** | **84** |

## Decision
We will use **PostgreSQL 18**, with:
- `pgvector` for embeddings
- **Row-Level Security** policies as a second line of defence for the "reported official never sees the case" rule; the primary enforcement stays in application policies
- WAL archiving + streaming replica to the DR site; point-in-time recovery (PITR) tested quarterly

## Amendment, 2026-12-09: database roles and row-level security
Filament reads models directly (ADR-0022), so RLS is no longer only a "second line": it is the backstop if a query scope or policy is missed. The application connects with a **different role per site and process** (ADR-0020):

| Role | Used by | Can | Cannot |
|---|---|---|---|
| `gms_owner` | Nobody at runtime | Owns the schema | Log in from the app servers |
| `gms_migrator` | The deploy step only | Run migrations (DDL) | Be used by web or worker processes |
| `gms_citizen` | Citizen site and API | Insert cases, messages and evidence metadata; read a case only through a function that checks the receipt hash or the signed-in citizen | Read staff tables, notes, audit log or other citizens' cases |
| `gms_staff` | Staff site (Filament) | Read and write case data **under RLS** | Bypass RLS; update or delete audit rows |
| `gms_worker` | Queue workers | What jobs need: SLA timers, notifications, scanning results | Read identity fields unless the job needs them |
| `gms_audit` | The audit writer | `INSERT` into the audit log | `UPDATE` or `DELETE` it |
| `gms_report` | Dashboards, open data | Read aggregated, de-identified views | Read raw case tables |

**How RLS knows the user:** at the start of each request or job, inside a transaction, the app runs `SET LOCAL app.staff_id = …`. Policies check this against the assignment and conflict-of-interest tables. With no `app.staff_id`, `gms_staff` sees no case rows. If a connection pooler is added, it runs in transaction mode, so `SET LOCAL` cannot leak between requests.

**Tests (Phase 1B):** each role's "cannot" column becomes a test that must fail with a permission error. The "official never sees own case" leak tests run through the app **and** directly as `gms_staff` in SQL.

## Consequences
- Positive: one data store covers relational, JSON, search (ADR-0005) and vectors at our scale (tens of thousands of cases/year — ⚠ volume assumption A17).
- Negative: RLS adds complexity to migrations and testing. Mitigation: RLS covers the sensitive tables only (cases, case_parties, messages, internal notes, evidence metadata, identity vault).
- Follow-ups: field-level encryption scheme (envelope encryption with keys outside the DB) in Phase 1A security pack.

## Sources
- [PostgreSQL versioning policy](https://www.postgresql.org/support/versioning) — accessed 2026-12-09
- [endoflife.date — PostgreSQL](https://endoflife.date/postgresql) — accessed 2026-12-09
