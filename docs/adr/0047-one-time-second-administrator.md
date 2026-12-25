# ADR-0047: A one-time second administrator, decided by the installation account

- **Status:** Accepted (obssa, 2026-12-25)
- **Date:** 2026-12-25
- **Deciders:** Obssa
- **Related:** ADR-0023, ADR-0032, ADR-0033; issue #1157; data-model.md §3.7; staff-console-map.md D11, D12; Q92, Q223, Q224, Q301

## Context
- **Every role, staff account and sign-in reset needs two administrators** (Q92; ADR-0033): one asks, a different one decides, never the person it is about.
- **`gms:first-admin` makes one administrator** (ADR-0032). Its follow-up said every later role goes through D11. With one administrator, nothing in D11 or D12 can ever be decided: the installation is stuck. Staging reached that state on 2026-12-24 (Q301): obssa could sign in and configure, but could give nobody a role, himself included.
- **obssa decided on 2026-12-25** to build a one-time way out, with Obssah as the second administrator.
- **What must not get weaker:** no runtime role can make an administrator; no administrator sets another person's password; every step is audited; after the way out, the two-person rule holds for everything.

## Options considered
| Criterion (weight) | A. The one administrator asks for the account in D12; a console command, run once with the migrator's settings, decides that request with the disabled installation account and makes the account an administrator with the usual invitation | B. Run `gms:first-admin` again for a second person, with a typed password | C. Write the account and the role into the database by hand | D. Rebuild the staging database and make both administrators at installation |
|---|---|---|---|---|
| C1 Fit (20) | 5 — one command, once, and the new administrator sets their own password | 3 — works, but the operator types the other person's password | 2 — no tested path | 2 — loses everything on staging; production would face the same problem later |
| C2 Security (15) | 4 — owner-only; the request carries the real administrator's step-up; once ever, by a unique index; only while one administrator is active; audited | 2 — a password known to two people; the "once" rule of ADR-0032 is broken | 1 — unaudited rows; Q301 forbids it | 3 |
| C3 LTS (10) | 5 — one function and one command | 4 | 2 | 3 |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 4 | 2 | 3 |
| C8 Team strength (15) | 5 | 4 | 2 | 3 |
| **Score /100** | **95** | **74** | **53** | **66** |

## Decision
We will make the second administrator with **`php artisan gms:second-admin`, run once with the migrator's settings, for the one administrator's own pending account request**.

- **First, on the staff site:** the one administrator asks for the account in Admin → Account requests (D12): name, work email address, reason, after their own step-up. Nothing new here.
- **The command:**
  - It lists that administrator's pending requests, showing each address only in part, and asks for a yes (`--yes` for a non-interactive run). With several requests it asks for `--request=<id>`.
  - It seals a new invitation token with the address for the sender, as an approval in D12 does, and calls the database.
  - Nobody types a password.
- **The database (`access.approve_second_admin`):**
  - A `SECURITY DEFINER` function owned by `gms_owner`, revoked from `PUBLIC` and granted to nobody, like `access.create_first_admin`.
  - It refuses unless exactly one administrator is active (`access.sole_administrator()`), the request is pending and that administrator's own, the address has no account, and the disabled installation account exists.
  - It refuses for good once it has run: `account_requests.decided_by_installation` may be true for one row only (a unique index).
  - It makes the account (active, no password), its 24-hour invitation, and the request's decision: approved by the installation account, with no step-up, flagged `decided_by_installation`.
  - It gives the account the role `administrator` for the region: granted by the administrator who asked, approved by the installation account.
  - It audits `access.second_admin_created` as a system event, naming the request, the requester, the role assignment, the invitation and the installation account. Never the address.
- **After the command:** the sender e-mails the link; the new administrator sets their own password, then an authenticator app (ADR-0023). From then on every decision needs two administrators.

## Consequences
- **Positive:**
  - An installation with one administrator can get its second without a default password, a typed password or hand-written rows.
  - The request still carries a real administrator's step-up, so two parts are on record: the administrator who asked, and the operator who ran the command with the owner's settings.
- **Negative / risks (and mitigation):**
  - **The second administrator is approved by no person.** Mitigations: once ever, only with one administrator active, owner-only, audited, and the installation account is named as the approver in the role and the request, so an auditor sees it plainly.
  - **The operator and the one administrator may be the same person** (as on staging). The new account is still a different person's, with its own password and authenticator, and the address must be new.
  - **The decision check of `access.account_requests` gains one exception** (no step-up for the installation's decision). Every other decision still needs a step-up; a test says so.
  - **In production the migrator's settings must be able to seal for the sender** (contact-kek). On staging the local key manager serves every process. With OpenBao, the migrator's policy needs the right to wrap with contact-kek, or the command cannot run.
- **Follow-ups:** none planned; the command has no use after its one run.

## Sources
- OWASP ASVS 5.0, V6.3.2 (no default accounts) and V6.4.1 (no initial passwords; invitation links) (https://github.com/OWASP/ASVS/tree/master/5.0).
- ADR-0032 (first administrator), ADR-0033 (staff invitations); data-model.md §3.7 (a joiner needs an approver other than the granter).
- PostgreSQL 18 documentation, `CREATE INDEX` (partial unique indexes) and `SECURITY DEFINER` functions (https://www.postgresql.org/docs/18/sql-createindex.html, https://www.postgresql.org/docs/18/sql-createfunction.html).
