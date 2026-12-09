# ADR-0010: Staff identity, MFA, passkeys: Keycloak

> **Superseded by ADR-0023.** Staff sign in with Laravel + Filament built-in MFA (required), with step-up; Keycloak stays the fallback if directory sign-in is needed (Q21). This record is kept unchanged below for history.

- **Status:** Superseded by [ADR-0023](0023-staff-identity.md) (2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin; client IT
- **Related:** ADR-0008; screens C01, C01b, D11, D12

## Context
Staff accounts need:
- **mandatory MFA** (TOTP or passkey) and step-up authentication for sensitive actions (break-glass unseal, evidence download, export)
- session limits, brute-force protection and an audit trail of logins
- a joiner/mover/leaver process
- possibly federation with a regional directory later (Q21: does the region run Active Directory/LDAP?)

Citizen identity is separate: phone OTP, Fayda eSignet, or anonymous receipt + PIN, handled by the API itself. Citizen data never goes into Keycloak.

## Options considered
| Criterion (weight) | A. Keycloak 26.x (self-hosted) | B. Built into Laravel (Fortify + WebAuthn package) | C. Authentik |
|---|---|---|---|
| C1 Fit (20) | 5 — MFA, passkeys, step-up (ACR levels), brute-force detection, LDAP/AD federation, admin events | 3 — each feature hand-assembled | 4 |
| C2 Security (15) | 5 — mature, CNCF project, OpenID-certified | 3 — more custom security code to get wrong | 4 |
| C3 LTS (10) | 4 — frequent releases; Red Hat build has longer support | 4 | 3 |
| C4 i18n (10) | 3 — login themes translatable; Ge'ez needs a custom theme + our fonts | 5 | 3 |
| C5 Low bandwidth (10) | 4 | 5 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 3 | 4 | 2 |
| C8 Team strength (15) | 3 — configuration, not Java coding | 5 | 3 |
| **Score /100** | **82** | **82** | **71** |

Keycloak and the Laravel-built-in option **tie at 82**. The built-in option wins on team familiarity and Ge'ez theming. Keycloak wins on fit and security: MFA, passkeys, step-up, brute-force detection and federation come ready-made instead of being hand-built. Staff accounts hold break-glass and unseal powers, so a mistake in this code exposes whistleblowers. We break the tie on **C1 + C2** and choose Keycloak. If Ramin prefers fewer moving parts, the built-in option is acceptable only with an external security review of the auth code.

Passkeys are officially supported from Keycloak 26.4 and are opt-in ([Keycloak blog](https://www.keycloak.org/2025/09/passkeys-support-26-4)).

## Decision
We will use **Keycloak 26.x** for **staff and admin identity only**. It will run on our own servers with a custom login theme (Jugol tokens, Noto Sans Ethiopic, four languages):
- **MFA required:** TOTP or passkey; no SMS OTP for staff
- **step-up:** sensitive actions use an `acr` step-up re-authentication
- **API tokens:** the API validates Keycloak-issued tokens; roles/ABAC attributes are mapped from Keycloak groups, while authorisation decisions stay in the API

## Consequences
- Positive: proven IAM features without writing security-critical code ourselves.
- Negative: another JVM service to patch. Mitigation: Keycloak upgrades follow its release cadence and are covered by a runbook.
- Follow-ups: realm design and role model in Phase 1A; decide whether the citizen OTP service should be custom code or a separate Keycloak realm (leaning custom, to keep anonymity guarantees simple).

## Sources
- [Keycloak — Passkeys support in 26.4](https://www.keycloak.org/2025/09/passkeys-support-26-4) — accessed 2026-12-09
- [Keycloak 26.4.0 released](https://www.keycloak.org/2025/09/keycloak-2640-released) — accessed 2026-12-09
- [CNCF — Self-hosted human and machine identities in Keycloak 26.4](https://www.cncf.io/blog/2025/11/07/self-hosted-human-and-machine-identities-in-keycloak-26-4/) — accessed 2026-12-09
