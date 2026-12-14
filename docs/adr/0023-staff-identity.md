# ADR-0023: Staff identity: Laravel + Filament built-in MFA (required), step-up, passkeys later

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09). **Supersedes ADR-0010.** For the second factor of the privileged roles only, superseded by [ADR-0029](0029-staff-security-keys.md) (2026-12-14); it stays in force for every other member of staff.
- **Date:** 2026-12-09
- **Deciders:** Obssa; client IT
- **Related:** ADR-0020, ADR-0022; screens C01, C01b, D11, D12; Q21

## Context
Staff accounts need:
- **mandatory MFA**
- step-up authentication for sensitive actions: break-glass unseal, evidence download, export
- session limits, brute-force protection and a login audit trail
- a joiner/mover/leaver process
- perhaps directory federation later (Q21)

ADR-0010 found Keycloak and the Laravel-built-in option **tied at 82**, and chose Keycloak on fit and security. It said the built-in option was acceptable "only with an external security review of the auth code". **What has changed:**
1. **Filament 5 has built-in MFA.** App authentication (TOTP) with recovery codes can be made required for every user. The two portals already run it in production (ADR-0019). So the built-in option no longer means hand-assembling MFA; its C1 and C2 scores rise.
2. **Staff work in Filament (ADR-0022).** Keycloak would need an OIDC bridge into Filament's login, plus a custom theme for Ge'ez. That is more glue code and another JVM service to run and patch.
3. **Handover (risk R11).** The region must run whatever we build; one fewer service helps.

## Options considered
| Criterion (weight) | A. Laravel + Filament built-in MFA, custom step-up | B. Keycloak 26.x (ADR-0010) | C. Authentik |
|---|---|---|---|
| C1 Fit (20) | 4 — required TOTP MFA and recovery codes built in; step-up and lockout are small, tested additions | 4 — every feature ready, but needs an OIDC bridge into Filament | 3 — same bridge; fewer features |
| C2 Security (15) | 4 — mature components; custom step-up code gets an external review | 5 | 4 |
| C3 LTS (10) | 4 | 4 | 3 |
| C4 i18n (10) | 5 — same translations and fonts as the console | 3 — custom login theme for Ge'ez | 3 |
| C5 Low bandwidth (10) | 5 | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 3 | 2 |
| C8 Team strength (15) | 5 — in production use by the team | 3 | 3 |
| **Score /100** | **89** | **78** | **67** |

## Decision
Staff and admin sign in to the staff site (ADR-0020) with **Laravel authentication and Filament's built-in MFA**:
- **MFA required for every staff account:** TOTP authenticator app with recovery codes. No SMS codes for staff; no email codes.
- **Step-up:** break-glass unseal, evidence download, bulk export, role changes and four-eyes approvals need a **fresh TOTP code**, valid for 5 minutes for that one action. One middleware and action helper; covered by tests.
- **Brute force:** per-account and per-IP rate limits on login and MFA. Staff IP addresses *are* logged; staff are not anonymous. After repeated failures the account locks and an admin must unlock it.
- **Sessions:** a 15-minute idle timeout and a 10-hour absolute limit. Sessions are revoked when a role changes or the account is disabled. Each user can see and end their active sessions.
- **Passwords:** checked against a local list of breached passwords (no calls to online services).
- **Login audit:** sign-ins, failures, MFA changes and step-ups go to the hash-chained audit log.
- **Joiner/mover/leaver (D12):** account creation needs an approver; moves re-check roles; leavers are disabled the same day.
- **Passkeys:** v1.1, once a maintained WebAuthn package for Laravel/Filament is chosen in Phase 1A. TOTP stays as the fallback.
- **External security review** of the authentication and step-up code before go-live. This was ADR-0010's condition for the built-in option.

**When to revisit:** if the region requires directory sign-in (Q21 = yes), we choose then between an LDAP connection (e.g. LdapRecord) and Keycloak, with a new ADR. Keycloak stays the documented fallback.

## Consequences
- **Positive:**
  - No extra identity service to run.
  - Ge'ez and four languages on the login screens for free.
  - The team's existing MFA set-up is reused.
- **Negative:**
  - We own the step-up, lockout and session-revocation code. Mitigation: small surface, tests, and the external review.
  - Federation is harder later than with Keycloak. Mitigation: the revisit trigger above.
- **Follow-ups:**
  - Phase 1A: the role and ABAC model; the step-up action list.
  - Phase 1B: authentication tests mapped to ASVS 5.0 V6 and V7.

## Sources
- ADR-0010 (superseded) and its sources.
- Filament 5 MFA set-up in the two Harari portals (ADR-0019).
