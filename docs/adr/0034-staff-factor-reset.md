# ADR-0034: A staff member who lost their authenticator app is reset by two administrators and starts again from a one-use link sent to their work address

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance. It adds to ADR-0023 and ADR-0033 and supersedes nothing.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0023, ADR-0029, ADR-0033; asvs-mapping.md V6.4; `asvs/sections.csv` V6.4; asvs-verification.md V6.4 ("lost-TOTP (D12) recovery not tested"); staff-console-map.md D11, D12; Q41, Q212, Q213, Q224 to Q228; issue #803

## Context
Every staff account must use an authenticator app (TOTP), with recovery codes, from its first sign-in (ADR-0023). A staff member can turn the app off or change it only while signed in, with their password and a current code (Q212). Someone who has lost their phone and their recovery codes cannot sign in, and nothing lets anyone else help them: ADR-0033 lists "a lost authenticator app (D12, ASVS V6.4.4)" as not built.

ASVS 5.0 asks:
- V6.4.4: if a user loses an authentication factor, recovery must be as strong as the first enrolment;
- V6.4.6: an administrator can start a password process for a user but cannot change or choose the user's password.

New accounts already enrol safely (ADR-0033): one administrator asks, a second approves, each with a step-up, and a one-use link valid 24 hours, sealed for the notice sender, reaches the joiner's work address. The joiner chooses a password and must then set up an authenticator before anything else.

ADR-0029 (proposed) gives the privileged roles hardware keys, with "in-person re-registration, with a second administrator approving" when both keys are lost. Until it is accepted and built, those roles use TOTP like everyone else.

## Options considered
| Criterion (weight) | A. One administrator asks, a second approves; the reset wipes the password, the authenticator and the recovery codes, ends the person's sessions, and sends a one-use link valid 24 hours to the account's work address, as for a new account | B. As A, but only the authenticator and recovery codes are wiped: the person signs in with their old password and sets up a new app | C. An administrator, with the person in front of them, wipes the authenticator; the person sets up a new app there and then | D. Nothing new: a person without their app or codes is disabled and asked for again as a new account |
|---|---|---|---|---|
| C1 Fit (20) | 5 — the same path as the first enrolment, which V6.4.4 asks for; no administrator sets or sees a password or link (V6.4.6) | 3 — recovery rests on the password alone until the new app is set up | 3 — strong, but needs both people in one office; many offices are far from the region's administrators | 1 — the person loses their account, its history and their roles |
| C2 Security (15) | 4 — two administrators, each with a step-up, never the person reset; 256-bit one-use link, only its hash kept; old password, app and codes all gone; sessions ended; audited. The work mailbox must be the person's | 2 — whoever took the phone and knows the password can set up their own app first | 4 — identity checked face to face, but an administrator alone decides | 3 — safe, but the new account loses the audit link to the old one |
| C3 LTS (10) | 4 — reuses the invitation table, the sender and the invitation page | 5 | 5 | 5 |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 — the regional mail server the sender already uses | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 5 | 3 | 5 |
| C8 Team strength (15) | 4 | 5 | 4 | 5 |
| **Score /100** | **90** | **81** | **80** | **76** |

## Decision
We will **reset a staff member who lost their authenticator by a request from one administrator and an approval by a second, which wipes all their credentials and sends them a new one-use link valid 24 hours, as for a new account**.

- **The request (`access.request_factor_reset`):**
  - An administrator names an active staff account and gives a reason, after a fresh step-up (`access.factor_reset_request`).
  - Never for their own account. Refused while another reset of that account is pending.
  - Audited (`access.factor_reset_requested`).
- **The decision (`access.decide_factor_reset`):**
  - A second administrator, never the one who asked and never the person reset, approves or rejects after a fresh step-up (`access.factor_reset_approve`). A rejection needs a reason.
  - On approval, in one transaction:
    - the account's password hash and authenticator secret are cleared, its recovery codes deleted and its authenticator confirmation cleared;
    - its lock and failed sign-ins are cleared, and its sessions end;
    - a new invitation is made exactly as in ADR-0033: the application draws a 256-bit token and sends only its SHA-256; the account's own work address and the token are sealed with the contact key for the sender alone; it is valid 24 hours and works once.
  - The roles stay as they are. The account cannot be used until the person chooses a new password and sets up a new authenticator.
  - Both decisions are audited (`access.factor_reset`, `access.factor_reset_rejected`). No event holds the address or the token.
- **The address:** the one already on the account. A reset cannot change it; a wrong address needs the account disabled and a new one asked for (ADR-0033).
- **Delivery and the link:** as ADR-0033 and Q225 to Q228: the sender e-mails it, with a text that says the sign-in was reset; the same page `/invitation/{token}` takes the new password; the person then sets up a new authenticator at sign-in. A link that expires or is not delivered can be resent (Q227), and administrators are told (Q228).
- **The person is told** by that e-mail alone. A reset they did not expect is a sign to call an administrator; the e-mail says so.
- **Recovery codes are still the first answer.** A person with their codes signs in and sets up a new app themselves (ADR-0023); this reset is for when both are gone.

## Consequences
- **Positive:**
  - Losing a phone no longer means losing the account (ASVS V6.4.4).
  - Recovery is the enrolment path again, so it is no weaker than enrolment.
  - No administrator sets, sees or can use a password, code or link (V6.4.6).
- **Negative / risks (and mitigation):**
  - **Whoever reads the person's mailbox in the next 24 hours can take the account.**
    - Two administrators must agree, each with a step-up, and the reason is in the audit log.
    - They are expected to have checked with the person by telephone or in person; the page says so.
    - The person's roles stay, so a stolen reset is worth more than a stolen invitation. The audit log shows the new password and the new authenticator, and the person's own sign-in fails, which makes them call.
  - **Two administrators are needed.** With a single administrator, nobody can be reset; the first administrator's own loss needs the console command of ADR-0032 to be extended. That is left open (Q229).
  - **The privileged roles of ADR-0029** will need in-person key registration instead, once that ADR is accepted and built.
- **Follow-ups:**
  - Part a: the request, the decision and the invitation in the database, with tests (issue #803).
  - Part b: the sender's text for a reset, and the reset shown on the invitation page.
  - Part c: the admin page to ask, decide and resend.

## Sources
- OWASP ASVS 5.0, V6.4.4 and V6.4.6 (https://github.com/OWASP/ASVS/tree/master/5.0).
- asvs-mapping.md V6.4 and `asvs/sections.csv` V6.4.
- ADR-0023 (staff identity: required TOTP and recovery codes; joiner, mover, leaver), ADR-0029 (hardware keys for the privileged roles), ADR-0032 (the first administrator), ADR-0033 (invitations).
