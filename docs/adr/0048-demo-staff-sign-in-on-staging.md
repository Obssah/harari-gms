# ADR-0048: Demo staff and one-click demo sign-in on a staging installation

- **Status:** Proposed (for obssa's approval)
- **Date:** 2026-12-26
- **Deciders:** Obssa
- **Related:** ADR-0023, ADR-0032, ADR-0033, ADR-0040, ADR-0041, ADR-0047; data-model.md §3.7, §8, §10; staff-console-map.md; Q92, Q223, Q229, Q301
- **Supersedes in part:** Q301's working rule "nothing writes roles straight into the database, on staging or anywhere else", and ADR-0023's "every staff member signs in with a password and an authenticator code", **for demo accounts on a staging installation only**. Both stay as they are for every real account and for production.

## Context
- **Staging had no staff with a case role** on 2026-12-26: two administrators only. An administrator is kept out of case data on purpose (domain-model.md §7), so obssa could not see the staff console's pages as the Gate D prototype shows them.
- **The normal path works but is slow for a demo.** Each test person needs a work mailbox, an account request decided by a second administrator, a role request decided by a second administrator, an invitation, a password and an authenticator app. Sixteen roles mean sixteen people or sixteen mailboxes.
- **obssa decided on 2026-12-26:**
  - test staff on staging come from a staging-only demo command;
  - the staff sign-in page shows a "Demo sign-in" button per staff role, which signs in without a password or a code;
  - the buttons are shown to anyone who opens the page;
  - staff roles only: no administrator button.
- **What must not get weaker:**
  - production never has demo accounts or a password-free sign-in;
  - no real account can be entered through the demo path;
  - no runtime role can make a demo account or give one the role administrator;
  - every demo sign-in and every action of a demo account is on the audit chain;
  - the addresses of strangers who use the demo are not kept.

## Options considered
| Criterion (weight) | A. A command, run with the migrator's settings, makes one marked demo account per staff role; on staging, a button per account signs in without a password or a code | B. The same accounts, but each gets the usual invitation to a "+demo" variant of an administrator's mailbox, and each tester sets a password and an authenticator | C. Real accounts for each tester through the two-person path (D12, D11) | D. Demo accounts with one shared password printed on the sign-in page |
|---|---|---|---|---|
| C1 Fit (20) | 5 — one click per role, which is what obssa asked for | 3 — works, but sixteen invitations, passwords and authenticators before anyone can look | 2 — sixteen requests, each decided by a second administrator | 4 — quick, but a password that everyone knows is still typed |
| C2 Security (15) | 3 — the button is open to anyone on staging; three locks keep it off production; the accounts can never be administrators, never change their credentials and never keep an address | 4 — the accounts are as strong as real ones; the mailbox exception widens | 5 — no exception at all | 1 — a known password is a default credential (ASVS V6.3.2) and works wherever the account exists |
| C3 LTS (10) | 4 — one command, one sign-in action, one database function | 4 | 5 | 3 |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 4 | 3 | 4 |
| C8 Team strength (15) | 5 | 4 | 3 | 3 |
| **Score /100** | **90** | **80** | **76** | **70** |

## Decision
We will make **demo staff with `php artisan gms:demo-staff`, run with the migrator's settings, and offer a "Demo sign-in" button per demo account on the staging staff sign-in page.**

- **The accounts.**
  - One per staff role of the domain model, never an administrator (DemoMode::roster): intake clerk, triage officer, case officer (Water), case officer (Land), supervisor (Water), office head (Water), independent queue handler, appellate officer, grievance office head, President's Office viewer, shutdown deputy, auditor, data protection officer, content owner, translator (Amharic) and language reviewer (Amharic).
  - Scopes use the synthetic offices of the directory seeder.
  - Each is marked in `access.staff_users.demo_key`, named "Demo …", and has the address `<key>@demo.gms.invalid`, which no mail server delivers (RFC 2606).
  - No password. Each has its own authenticator secret, kept P2-encrypted like anyone's, so the "two-factor required" rule and the step-up check run unchanged.
- **The database (`access.create_demo_staff`, `access.remove_demo_staff`):**
  - owner-only, granted to nobody, like `access.approve_second_admin`;
  - roles are granted by a disabled "GMS demo set-up" account and approved by the disabled installation account, so no real person is named and the two-person check of the table still holds;
  - audited as `access.demo_staff_created` and `access.demo_staff_removed`, with no address;
  - safe to run again: existing accounts are left alone; removed ones come back with the roster's roles; `--remove` disables every demo account and ends its roles.
- **Three locks keep it off the real system:**
  1. the installation is staging, local or testing, never production (`DemoMode::allowedHere`); the command refuses on production;
  2. the staff site's settings switch the buttons on: `GMS_DEMO_SIGN_IN=true` (off by default);
  3. a button signs in only an active account the database marks as demo; a real account cannot be marked by any runtime role.
  - A health check, `demo_staff`, fails if a production installation holds an active demo account (for instance, a copy of a staging database).
- **The database also refuses, for demo accounts:**
  - the role administrator, however it is asked for (`access.no_demo_administrator`);
  - any change of the password, the authenticator or the demo mark, except by the owner (`access.guard_demo_staff`);
  - a lock: wrong codes are still counted and audited, but a stranger cannot shut the demo by locking an account.
- **A demo session:**
  - signs in with the factor "demo" on the audit chain, and keeps no address: `StaffAddress::current()` gives none, so no event of the session holds one;
  - shows a banner on every page: "Demo sign-in as …. Test data only";
  - cannot open the profile (password, authenticator), cannot end the account's other sessions (another visitor's), and gets no alerts by SMS or email;
  - in the audit log, sees no address column, no export, no search by email, and the names of demo accounts only (real staff show as "A staff account");
  - sees, in each step-up dialog, the account's current authenticator code; the check itself is the usual one;
  - ends at its next request once the switch is turned off.
- **The buttons** are rate-limited (10 a minute per browser) and grouped as Case work, Oversight, Assurance, Content and languages.
- **Real staff** sign in as before, with a password and an authenticator code, and every real role still needs two administrators.

## Consequences
- **Positive:**
  - obssa, the client and testers can see every staff page as its role sees it, in one click, with no mailbox.
  - The case workflow can be walked end to end with different people's roles: an officer proposes, a supervisor approves, an appellate officer outside the office decides an appeal.
- **Negative / risks (and mitigation):**
  - **Anyone who finds the staging address can sign in as demo staff** and read and change the test cases, write to test citizens, and change citizen-site content as the content owner or a translator.
    - Mitigations: staging holds synthetic data only; the robots block and the "Test site" banner stay; every action is audited under a demo account; the switch and `--remove` end it in one step.
    - **Staging must hold no real person's details while the buttons are on.** Before the switch is turned on, the citizen accounts on staging are checked for real addresses, and obssa decides what to do with any found.
  - **The audit log on staging holds the names of the real administrators.** A demo auditor sees them only as "A staff account", and never an address.
  - **One sign-in is shared by many strangers.** They can see each other's work in that role. Nothing personal is in a demo account to share.
  - **The demo command changes no real account.** It cannot make an administrator, and it refuses on production.
- **Follow-ups:**
  - `gms:demo-data`, staging only: categories and case work by the demo accounts, through the same actions the pages use (plan Package 2).
  - Turn the switch off, and run `--remove`, before staging is used for anything with real people.

## Sources
- OWASP ASVS 5.0, V6.3.2 (no default accounts) and V7.2 (session management) (https://github.com/OWASP/ASVS/tree/master/5.0).
- RFC 2606, "Reserved Top Level DNS Names" (`.invalid`) (https://www.rfc-editor.org/rfc/rfc2606).
- PostgreSQL 18 documentation, `CREATE TRIGGER` (order of triggers of the same kind: by name) and `SECURITY DEFINER` functions (https://www.postgresql.org/docs/18/sql-createtrigger.html, https://www.postgresql.org/docs/18/sql-createfunction.html).
- ADR-0047 (the owner-only command pattern); ADR-0040 and ADR-0041 (staging is open to anyone with the address).
