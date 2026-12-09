# ADR-0004: Cache, sessions, queues: Valkey 8

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0002

## Context
The system needs:
- queue workers: notifications, scanning, AI, SLA timers
- rate-limit counters: OTP, receipt+PIN lockout
- cache and short-lived sessions

It must be self-hosted, with a licence that is not a trap for a government deployment.

## Options considered
| Criterion (weight) | A. Valkey 8 | B. Redis 8 | C. PostgreSQL only (database queue driver) |
|---|---|---|---|
| C1 Fit (20) | 5 — Redis-protocol compatible; works with Laravel Horizon | 5 | 3 — fine at low volume; no Horizon; rate limiting heavier on DB |
| C2 Security (15) | 4 — ACLs, TLS | 4 | 5 — one fewer component |
| C3 LTS (10) | 4 — Linux Foundation governance, BSD-3 licence ([The Register](https://www.theregister.com/2025/05/15/a_year_of_valkey)) | 4 — Redis 8 now AGPLv3 option ([InfoQ](https://www.infoq.com/news/2025/05/redis-agpl-license)) | 5 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 5 | 4 |
| C8 Team strength (15) | 5 | 5 | 5 |
| **Score /100** | **89** | **91** | **86** |

Redis scores 2 points higher, and only because more local developers have heard of it (C7). Operationally they are the same protocol and driver. What the criteria do not capture is the licence: BSD-3 under a neutral foundation (Valkey) versus AGPLv3/source-available (Redis). We have no plan to modify either, so AGPL would be acceptable, but a permissive licence removes a legal question for the client. We treat this as a near-tie decided by licence, and it is cheap to reverse.

## Decision
We will use **Valkey 8** with TLS and ACLs on a private network. Laravel's Redis driver and Horizon work unchanged. If Valkey ever diverges from Laravel's driver, switching to Redis 8 is a configuration change.

## Consequences
- Positive: Horizon dashboard for queue health; fast rate limiting.
- Negative: one more stateful service. Mitigation: persistence (AOF) only for queues; the cache is disposable.

## Sources
- [The Register — A year of Valkey](https://www.theregister.com/2025/05/15/a_year_of_valkey) — accessed 2026-12-09
- [InfoQ — Redis adds AGPL licence (Redis 8)](https://www.infoq.com/news/2025/05/redis-agpl-license) — accessed 2026-12-09
