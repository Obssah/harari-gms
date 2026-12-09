# ADR-0003: Database: PostgreSQL 18

- **Status:** Proposed
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0002, ADR-0005, ADR-0006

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

## Consequences
- Positive: one data store covers relational, JSON, search (ADR-0005) and vectors at our scale (tens of thousands of cases/year — ⚠ volume assumption A17).
- Negative: RLS adds complexity to migrations and testing. Mitigation: RLS covers a few sensitive tables only (cases, case_parties, messages, evidence metadata).
- Follow-ups: field-level encryption scheme (envelope encryption with keys outside the DB) in Phase 1A security pack.

## Sources
- [PostgreSQL versioning policy](https://www.postgresql.org/support/versioning) — accessed 2026-12-09
- [endoflife.date — PostgreSQL](https://endoflife.date/postgresql) — accessed 2026-12-09
