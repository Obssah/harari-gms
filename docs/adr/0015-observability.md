# ADR-0015: Observability: self-hosted, no third-party SDKs

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** brief "privacy by default", ADR-0013

## Context
We need the following:
- **Monitoring:** metrics, logs, traces and alerting
- **Error tracking:** server and front-end
- **Audit:** an audit-chain integrity monitor

The brief forbids third-party trackers, analytics SDKs, and SaaS that sends citizen data outside Ethiopia. Logs must never contain receipt codes, PINs, OTPs, message bodies or the IP addresses of anonymous filers.

## Options considered
| Criterion (weight) | A. Prometheus + Grafana + Loki + Tempo, GlitchTip (self-hosted, Sentry-SDK-compatible) | B. Sentry SaaS / Datadog | C. ELK/OpenSearch stack |
|---|---|---|---|
| C1 Fit (20) | 4 | 5 | 4 |
| C2 Security (15) | 5 — data stays in-country | 1 — data leaves Ethiopia (not allowed) | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 | 2 | 4 |
| C6 In-country (10) | 5 | 1 | 5 |
| C7 Local devs (10) | 4 | 4 | 3 |
| C8 Team strength (15) | 4 | 5 | 3 |
| **Score /100** | **87** | **68** | **77** |

## Decision
Use a **self-hosted Grafana stack**:
- **Prometheus:** metrics
- **Loki:** logs
- **Tempo:** traces, if needed
- **Alertmanager:** alerts by email and SMS to the on-call officer
- **GlitchTip:** error tracking, compatible with the Sentry SDK

A **log-scrubbing middleware** removes or replaces sensitive fields before logs are written, with an allow-list of loggable fields. The **anonymous intake path does not log IP addresses** at any layer: nginx, WAF, app and error tracker. A CI test asserts this.

There is no product analytics. Aggregate usage counts come from our own database.

## Consequences
- Positive: compliant with the privacy rule; no data export.
- Negative: we operate the stack ourselves. It is sized small: one VM.

## Sources
- Brief §1 rule 5 (privacy by default).
