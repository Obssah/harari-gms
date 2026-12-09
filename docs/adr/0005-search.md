# ADR-0005: Search: PostgreSQL full-text + pgvector first

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0003, ADR-0012

## Context
Staff need two kinds of search:
- **Global search** — by receipt, case number, name (identified cases only, permission-filtered), office and free text in four languages, two of them in Ethiopic script.
- **AI duplicate detection** — needs vector similarity.

Every search result must respect the same authorisation rules as case reads. A separate search index is a classic leak path for "hidden" cases.

## Options considered
| Criterion (weight) | A. PostgreSQL FTS (`simple` config + trigram) + pgvector | B. OpenSearch 2.x | C. Meilisearch |
|---|---|---|---|
| C1 Fit (20) | 4 — enough for tens of thousands of cases; no stemming for Amharic/Oromo anyway | 5 — powerful, analyzers | 4 — great UX search |
| C2 Security (15) | 5 — same RLS/authz as cases, no second copy of sensitive text | 3 — second copy of sensitive data; document-level security must mirror authz | 3 — same issue, simpler ACL |
| C3 LTS (10) | 5 | 4 | 4 |
| C4 i18n (10) | 3 — no Ethiopic stemmer; `simple` + `pg_trgm` handles Ge'ez tokens | 3 — ICU tokenizer, no Amharic stemmer either | 4 — script-aware tokenizer (⚠ Ethiopic quality unverified) |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 3 | 3 |
| C8 Team strength (15) | 5 | 3 | 4 |
| **Score /100** | **88** | **76** | **77** |

## Decision
For MVP we will use **PostgreSQL full-text search** (`simple` dictionary, no stemming) **plus `pg_trgm`** for fuzzy and Ge'ez partial matches, and **pgvector** for semantic duplicate detection. Search queries run through the same authorisation scope as case lists.

We will revisit in v1.1 if p95 search latency exceeds 500 ms or volume exceeds about 200k cases (⚠ A17).

## Consequences
- Positive: no extra service, no second copy of sensitive text, and authz consistency comes for free.
- Negative: weaker relevance ranking than a search engine. Ethiopic morphology (prefixes/suffixes) is not normalised. Mitigation: add an Amharic normaliser (fidel variant folding, e.g. ሀ/ሐ/ኀ, ሰ/ሠ, አ/ዐ) as a generated column. The folding table must be validated by a linguist — it would be wrong for Harari if Harari distinguishes these letters (Q19).

## Sources
- PostgreSQL docs: [Full Text Search](https://www.postgresql.org/docs/current/textsearch.html), [pg_trgm](https://www.postgresql.org/docs/current/pgtrgm.html) — accessed 2026-12-09
- [pgvector](https://github.com/pgvector/pgvector) — accessed 2026-12-09
