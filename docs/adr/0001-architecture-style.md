# ADR-0001: Architecture style: API-first modular monolith

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin; client IT (hosting)
- **Related:** ADR-0002, ADR-0013; brief §6 ("API-first modular monolith")

## Context
- The system has five front doors: the citizen PWA, the mobile app, the staff console, the admin console, and the SMS and Telegram channels. All of them work on one case model with one audit trail.
- The team is small. The hosting is a regional or Ethiopian data centre, probably on VMs rather than a managed Kubernetes platform (Q15).
- The hard requirements are cross-cutting:
  - the conflict-of-interest exclusion must hold on every read path
  - field-level encryption
  - hash-chained audit
  - SLA clocks
- These are far easier to get right, and to test, inside one transactional boundary.

## Options considered
| Criterion (weight) | A. Modular monolith, API-first | B. Microservices | C. Classic server-rendered monolith (no public API) |
|---|---|---|---|
| C1 Fit (20) | 5 — one DB transaction for case + audit + SLA | 3 — distributed transactions/sagas for every case action | 4 |
| C2 Security (15) | 5 — one authz layer, one place to test "official never sees own case" | 3 — authz duplicated per service, larger attack surface | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 — JSON API + SSR web | 4 | 4 — but mobile/SMS need an API anyway |
| C6 In-country (10) | 5 — runs on 2–4 VMs | 3 — needs orchestration, service mesh | 5 |
| C7 Local devs (10) | 4 | 2 | 4 |
| C8 Team strength (15) | 5 | 3 | 4 |
| **Score /100** | **94** | **64** | **82** |

## Decision
We will build one deployable backend (ADR-0002), split internally into modules with enforced boundaries:
- Intake
- Identity & Anonymity
- Cases & Workflow
- SLA & Escalation
- Messaging & Notifications
- Evidence
- Directory & Geography
- Analytics & Transparency
- AI Assist
- Admin & Config
- Audit

**Amended 2026-12-09 (ADR-0020 … ADR-0022):** every entry point calls the same **application layer** — actions, policies and the audit writer:
- the citizen Blade pages (ADR-0021)
- the Filament staff and admin panels (ADR-0022)
- the versioned REST API (OpenAPI 3.1, written in Phase 1B), used by the mobile app, the SMS channel and any partner

No entry point writes to the database on its own; architecture tests enforce this. The one codebase runs as two sites, citizen and staff (ADR-0020). Asynchronous work (notifications, scanning, AI, SLA timers) runs in queue workers from the same codebase. Two components run as separate processes:
- the **AI sidecar** (ADR-0012), because it is Python/GPU-bound
- **ClamAV** (ADR-0011)

Keycloak (ADR-0010) was dropped: staff identity is built in (ADR-0023).

## Consequences
- Positive: simple deployment and backups; one security model; cheap to run; clean module seams allow later extraction if load demands it.
- Negative: module discipline has to be enforced in code review. Mitigation: architecture tests (Pest arch tests / deptrac) in CI from Phase 1B, including "no direct model writes outside actions" and "a policy for every Filament resource" (ADR-0022).
- Follow-ups: the module map and domain model in Phase 1A; the OpenAPI spec in Phase 1B; the AsyncAPI spec for domain events (case.filed, sla.breached …).

## Sources
- Brief §6 (architecture direction "API-first modular monolith"), provided by Ramin, 27 Nov 2026.
