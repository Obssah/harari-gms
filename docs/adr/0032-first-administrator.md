# ADR-0032: The first administrator is made once by a console command, granted by a disabled installation account

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance. It adds to ADR-0023 and supersedes nothing.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0022, ADR-0023; asvs-mapping.md V6.3; `asvs/sections.csv` V6.3; data-model.md §3.7; staff-console-map.md D11, D12; Q92, Q223; issue #791

## Context
The design says "no default accounts (first admin created by a one-time console command)" (asvs-mapping.md V6.3). No such command existed:
- no seeder, migration or command makes a staff account;
- a new installation has no staff account and no role, so nobody can sign in to either panel;
- the only way in would be hand-written SQL by whoever holds the database.

Every role assignment needs two people. `access.role_assignments` has `CHECK (approved_by <> granted_by)`, and D11 makes a second administrator decide each role request (Q92). The first administrator cannot have two administrators: none exists yet.

The migrator's sessions may take the owner role (`database/sql/roles.sql`). No runtime role can. A release already uses the migrator's settings (`migrator.env`) for its migrations and nothing else.

## Options considered
| Criterion (weight) | A. A console command, run once with the migrator's settings; a disabled "GMS installation" account grants, the new administrator approves; the database refuses once any staff account exists | B. A seeded administrator with a known password, changed at first sign-in | C. A console command that makes two administrators at once, each approving the other's role | D. No command: the database administrator writes the rows by hand at installation |
|---|---|---|---|---|
| C1 Fit (20) | 5 — what the design asks for: no default account, one command, once | 2 — a default account and password, which the design rules out | 4 — two people present at installation; often only one is | 2 — no tested path; easy to get the role, scope or audit wrong |
| C2 Security (15) | 4 — no password ever ships; the password is typed, never an argument; the function is the owner's alone; refused for good once any account exists; audited. The first role has one person, recorded as such | 1 — a known password on a fresh server is the classic default-account hole (ASVS V6.3.2) | 5 — two people from the first role on | 2 — unaudited, unchecked rows |
| C3 LTS (10) | 5 — one function and one command | 5 | 4 | 3 |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 5 | 4 | 2 |
| C8 Team strength (15) | 5 | 5 | 4 | 3 |
| **Score /100** | **95** | **74** | **87** | **61** |

C keeps two people from the start, but it needs two people at the server on installation day. A gets the second person at once afterwards: every later role goes through D11.

## Decision
We will make the first administrator with **`php artisan gms:first-admin {email} --name=…`, run once with the migrator's settings**.

- **The command:**
  - It asks for the password twice, hidden. The password is never an argument, so it stays out of the shell history and the process list.
  - It checks the staff password rule (ADR-0023: 8 to 128 characters, not on the local breached-password list) and the email address.
  - It hashes the password with Argon2id and calls the database.
- **The database (`access.create_first_admin`):**
  - It is a `SECURITY DEFINER` function owned by `gms_owner`. It is revoked from `PUBLIC` and granted to nobody, so only a session that may take the owner role (the migrator's) can call it.
  - It locks `access.staff_users` and refuses (`55000`) if any staff account exists, even a disabled one. It is therefore usable once.
  - It makes a **disabled "GMS installation" account** (`installation@gms.invalid`, no password, `disabled_at` set). It can never sign in.
  - It makes the administrator, active, with the given name, email and hash, and the role `administrator` for the region.
  - The installation account is `granted_by`; the new administrator is `approved_by`. The check `approved_by <> granted_by` holds, and the record says plainly that one person was present.
  - It audits `access.first_admin_created` as a system event, naming the new account, the role assignment and the installation account. The email address and the hash are not in the event.
- **After the command:** the administrator signs in on the staff site, which makes them set up an authenticator app before anything else (ADR-0023). Every later role needs a request and a second administrator's decision (D11).

## Consequences
- **Positive:**
  - A new installation can be opened with no default account and no default password (ASVS V6.3.2).
  - The runtime roles cannot call the function. The staff and citizen sites cannot make an administrator.
  - The first role is audited, and its row in `access.role_assignments` names the installation account as the granter, so the one-person grant is plain to an auditor.
- **Negative / risks (and mitigation):**
  - **The first role has one person, not two.** Mitigations:
    - The function works only on an empty `access.staff_users`, once.
    - The installation account is disabled and has no password.
    - It is audited.
    - The administrator is told at once that every later role needs a second administrator.
  - **Whoever holds the migrator's settings could run it on an empty database.** They can already change the schema, so the command gives them nothing new.
  - **The disabled installation account is listed among the staff accounts.** It is named "GMS installation" and is disabled.
- **Follow-ups:**
  - Making a new staff account for a joiner (D12) is not built. ADR-0023 asks for an approver, as for roles. Until it is built, only the first administrator exists (Q223).
  - The deploy README says when to run the command.

## Sources
- OWASP ASVS 5.0, V6.3.2: "default user accounts … are not present in the application or are disabled" (https://github.com/OWASP/ASVS/tree/master/5.0).
- asvs-mapping.md V6.3 and `asvs/sections.csv` V6.3: "no default accounts (first admin created by a one-time console command)".
- PostgreSQL 18 documentation, `SET ROLE` and `SECURITY DEFINER` functions (https://www.postgresql.org/docs/18/sql-set-role.html, https://www.postgresql.org/docs/18/sql-createfunction.html).
- ADR-0023 (staff identity, joiner/mover/leaver); data-model.md §3.7 (a joiner needs an approver ≠ granter).
