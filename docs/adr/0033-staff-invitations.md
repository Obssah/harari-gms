# ADR-0033: A new staff account is asked for by one administrator, approved by another, and opened by a one-use invitation link sent to the joiner

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance. It adds to ADR-0023 and ADR-0032 and supersedes nothing.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0023, ADR-0032; asvs-mapping.md V6.4; `asvs/sections.csv` V6.4; data-model.md §3.7; staff-console-map.md D11, D12; notifications §5.4 and Q141 (receipt copies); Q92, Q223, Q224; issue #793

## Context
The design says "no initial passwords: invitation links valid 24 h … admins cannot set a user's password" (`asvs/sections.csv` V6.4). ADR-0023 says "account creation needs an approver" (D12). Nothing made a staff account:
- the first administrator is made once by a console command (ADR-0032), and that command refuses once any account exists;
- after that, there was no way to make a second account, so D11's "a second administrator decides" could never happen.

ASVS 5.0 asks:
- V6.4.1: system-made initial passwords or activation codes are securely random, follow the password policy, and expire after a short period;
- V6.4.6: an administrator can start a password process for a user but cannot change or choose the user's password.

The staff panel has no e-mail password reset (`StaffPanelProvider`). The notice sender already delivers a citizen's opt-in receipt copy: the copy is sealed with the contact key for the sender alone, and wiped once sent (Q141).

## Options considered
| Criterion (weight) | A. One administrator asks, a second approves; the database makes the account with no password and a one-use link valid 24 hours, sealed for the notice sender, which e-mails it to the joiner; administrators never see it | B. As A, but the link is shown once to the approving administrator, who passes it on | C. As A, but the link is printed and handed to the joiner in person | D. The approving administrator sets a temporary password, changed at first sign-in |
|---|---|---|---|---|
| C1 Fit (20) | 5 — what the design asks for: invitation links valid 24 hours, an approver, no password set by an administrator | 2 — the administrator holds the link and could use it to set the password, which the design forbids | 3 — the link is not in an administrator's hands for long, but it is printed and must be kept | 1 — an initial password chosen by an administrator, which the design rules out |
| C2 Security (15) | 4 — 256-bit random token; only its SHA-256 is kept in clear; one use, 24 hours; sealed for the sender and wiped once used; two administrators, each with a step-up; audited. The joiner's mailbox must be theirs | 2 — one administrator can open the account as the joiner | 3 — paper can be lost or copied | 1 — the administrator knows the password (ASVS V6.4.6) |
| C3 LTS (10) | 4 — the sender gains one more kind of message | 5 | 4 | 5 |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 — the regional mail server the sender already uses | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 5 | 3 | 5 |
| C8 Team strength (15) | 4 | 5 | 4 | 5 |
| **Score /100** | **90** | **77** | **75** | **70** |

## Decision
We will make **each new staff account from a request by one administrator and an approval by a second, opened by a one-use invitation link valid 24 hours that only the joiner receives**.

- **The request (`access.request_account`):**
  - An administrator gives the joiner's name, work e-mail address and a reason, after a fresh step-up (`access.account_request`).
  - It is refused if the address already has an account or a pending request.
  - It is audited (`access.account_requested`).
- **The decision (`access.decide_account_request`):**
  - A second administrator, never the one who asked, approves or rejects, after a fresh step-up (`access.account_approve`). A rejection needs a reason.
  - On approval the database makes the account active, **with no password and no role**. Roles are asked for and decided separately (D11).
  - It also makes the invitation:
    - the application draws a 256-bit token from `random_bytes` and sends the database only its SHA-256;
    - the database keeps the hash, with `expires_at = created_at + 24 hours` checked by the table;
    - the e-mail address and the token itself are sealed together with the contact key, for the sender only (as the receipt copies, Q141).
  - Both decisions are audited (`access.account_created`, `access.account_request_rejected`). No event holds the e-mail address or the token.
- **Who can see the link:** no runtime role can read `access.staff_invitations`. Administrators see the request and the account, never the link.
- **Delivery (part b, not yet built):** the notice sender opens the sealed copy, e-mails the link to the joiner's address, and wipes the token once sent.
- **Using the link (`access.redeem_invitation`):**
  - The joiner opens the link on the staff site and chooses their own password twice. It must meet the staff password rule (ADR-0023: 8 to 128 characters, not on the breached-password list). The site hashes it with Argon2id.
  - The database accepts it only for an unused, unexpired invitation of an active account that has no password. An expired, used or unknown link, or a disabled account, all get the same refusal.
  - It stores the hash, marks the invitation used and wipes the sealed fields. It is audited (`auth.invitation_used`) as the joiner.
  - At first sign-in the joiner must set up an authenticator app before anything else (ADR-0023).
- **A link that expires unused:** a new request is needed until a resend is built (part c, Q224).

## Consequences
- **Positive:**
  - No account starts with a password anyone else knows (ASVS V6.4.1, V6.4.6).
  - Every account has two administrators behind it, as every role does (D11).
  - The link is useless once used or after 24 hours, and a stolen database copy holds only its hash.
- **Negative / risks (and mitigation):**
  - **Whoever reads the joiner's mailbox in the first 24 hours can open the account.**
    - The address is a work address, given by the requester and checked by a second administrator.
    - The account has no role until D11 grants one.
    - A sign-in also needs the authenticator app the first sign-in sets up.
  - **Until part b, an approved account cannot be opened:** the link is made but not yet sent.
  - **The invitation e-mail holds a link,** unlike the content-free staff alerts. It names no case and no citizen.
- **Follow-ups:**
  - Part b: the sender delivers and wipes the link; the e-mail text; the staff-site page `/invitation/{token}`.
  - Part c: the admin pages to ask, decide and resend.
  - A lost authenticator app (D12, ASVS V6.4.4) is still not built.

## Sources
- OWASP ASVS 5.0, V6.4.1 and V6.4.6 (https://github.com/OWASP/ASVS/tree/master/5.0).
- asvs-mapping.md V6.4 and `asvs/sections.csv` V6.4: "No initial passwords: invitation links valid 24 h … admins cannot set a user's password".
- ADR-0023 (staff identity, joiner/mover/leaver: "account creation needs an approver"); ADR-0032 (the first administrator).
- PHP manual, `random_bytes` (https://www.php.net/manual/en/function.random-bytes.php).
