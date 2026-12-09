# ADR-0020: One codebase, two sites: citizen and staff on separate hosts, sessions and database roles

- **Status:** Proposed (direction approved by Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Obssa
- **Related:** ADR-0001, ADR-0003, ADR-0013, ADR-0021, ADR-0022, ADR-0023

## Context
Citizens, some of them anonymous whistleblowers, and staff with break-glass powers would otherwise share one Laravel application. If both used one host:
- a bug in the citizen pages could reach staff sessions, and the reverse
- the staff login and the admin panel would be visible to the whole internet

The hosting ADR (0013) already puts a WAF in front of everything. We want a second, structural boundary.

## Options considered
| Criterion (weight) | A. One codebase, two deployments (citizen host, staff host) | B. One site, staff under `/admin` | C. Two separate codebases |
|---|---|---|---|
| C1 Fit (20) | 5 — one domain model; each host loads only its own routes and panels | 4 | 3 — the domain model is duplicated or shared as a package |
| C2 Security (15) | 5 — separate cookies, CSP, DB roles; the staff host can be IP-restricted | 2 — one cookie domain, one attack surface | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 | 3 |
| C5 Low bandwidth (10) | 5 — the citizen host ships no admin assets | 4 | 5 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 5 | 4 |
| C8 Team strength (15) | 5 | 5 | 3 |
| **Score /100** | **94** | **81** | **75** |

## Decision
We will run **one Laravel codebase as two sites**, chosen per server by an environment variable (`GMS_SITE=citizen|staff`):

| | Citizen site | Staff site |
|---|---|---|
| Host (placeholder) | `gms.<region-domain>` (Q22) | `staff.gms.<region-domain>`, reachable from office networks or VPN only (Q26) |
| Loads | Public Blade pages (ADR-0021), the `/api/v1` JSON API for the mobile app and SMS | Filament staff and admin panels (ADR-0022) |
| Session | Separate cookie name, `Secure`, `HttpOnly`, `SameSite=Strict`; anonymous filers get **no** server session until they need one; no IP or user agent stored (ADR-0019) | Separate cookie name and key; short idle timeout; MFA required (ADR-0023) |
| Database role | `gms_citizen` (ADR-0003) | `gms_staff` (ADR-0003) |
| CSP | Self only, nonces | Self only, nonces, Filament's needs |

Both sites call the **same application layer**: actions, policies and the audit writer. No screen writes to a table on its own. Architecture tests in CI enforce this (ADR-0001).

A request for a staff route on the citizen host returns 404, and the reverse. CI has a test for this.

## Consequences
- **Positive:**
  - A compromise of the citizen site does not give staff sessions or staff-level database access.
  - The staff panel is not exposed to the internet.
- **Negative:**
  - Two deployments and two sets of configuration. Mitigation: one build artefact, one deploy script, and a site variable.
- **Follow-ups:**
  - Phase 1A: the network diagram, host names and the VPN or IP allow-list for staff (Q26).
  - Phase 1B: the route-isolation test and the DB-role tests.

## Sources
- OWASP ASVS 5.0.0, chapters V7 (session management) and V8 (authorisation) — see `docs/01-research/legal-and-standards.md`.
