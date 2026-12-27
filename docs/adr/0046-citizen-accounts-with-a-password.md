# ADR-0046: A citizen account has a password until SMS is connected, and after

> **Superseded in part by ADR-0050.** A citizen signs in with the mobile number only; an email address signs in nobody and is kept, optional, for a forgotten password, which also starts from the number. The rest of this decision stands. This record is kept unchanged below for history.

- **Status:** Accepted (obssa, 2026-12-24). Sign-in by an email address superseded by [ADR-0050](0050-citizen-sign-in-by-mobile-number-only.md) (2026-12-27).
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0014, ADR-0017, ADR-0023; issue #1118; threat model §5.3, §14; DPIA §4.2; Q13, Q145, Q147, Q151, Q302

## Context
- **A citizen account could only be opened by a code sent by SMS** (Q145), or by Fayda, which is switched off. There is no SMS aggregator yet (Q13), so on staging nobody could make an account or sign in, and the header offered neither.
- **obssa asked on 2026-12-24** for: an account made with a name and a phone number, an email address as an option, and a password; sign-in with the phone number and password, or the email address and password; a forgotten password reset by email, not by SMS; phone verification kept in the product behind a switch; "Create account" and "Sign in" in the menu.
- **obssa approved the plan for it the same day,** with these answers: the email address stays optional, and the form warns that without one a forgotten password cannot be reset yet.
- **What must not get weaker:** the citizen site's database role reads no account and starts no session by itself; codes are compared and counted in the database; nothing identifies a visitor's device or network; anonymous and confidential filing need no account at all.

## Options considered
| Criterion (weight) | A. Keep the code by SMS only, and wait for an aggregator | B. A password per account, the number unproved until SMS, email optional | C. No password: a code by email, so every account needs an email address |
|---|---|---|---|
| C1 Fit (20) | 1 — nobody can sign in until a contract is signed | 5 — what the owner asked for | 2 — the owner asked that email stays optional; many citizens have none |
| C2 Security (15) | 5 — the number is always proved | 3 — a number is typed, not proved; passwords can be guessed or reused | 4 — the address is proved; the mailbox becomes the key |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 — plain forms, no SMS to wait for | 3 — a mail client and a second round trip on every sign-in |
| C6 In-country (10) | 4 | 5 — nothing leaves the server | 4 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 4 | 4 | 4 |
| **Score /100** | **71** | **83** | **70** |

## Decision
- **A citizen makes an account with a full name, an Ethiopian mobile number and a password.** An email address is optional. The account is signed in at once. No SMS code is asked.
- **Sign-in is by the phone number, or by a confirmed email address, with the password.** The code by SMS stays as a second way in while SMS is open on Admin → Channels; while it is paused the page says nothing of SMS.
- **Password rules** (ASVS V6.2.1 to V6.2.12): 8 to 128 characters, any characters, used exactly as typed, no composition rules, no forced change, refused if in the local list of breached passwords. Paste and password managers work; a "Show" button reveals what is typed. ASVS strongly recommends 15 characters where a password is the only factor; 8 is kept for people typing on small phones, and Q302 asks the owner.
- **The database decides, as it does for codes.**
  - The citizen site stretches the password with Argon2id (libsodium; 64 MiB, 3 passes) under the account's own 16-byte random salt, then keys the result with `blind-index` under its own prefix. That verifier is what it sends.
  - The database keeps only the SHA-256 of the verifier. `citizen.sign_in_password` compares, counts wrong tries and starts the sign-in. The site's role can read no verifier and start no sign-in without one.
  - A copy of the database therefore holds nothing that signs anyone in, and guessing passwords from it also needs the key, which is not in the database.
- **One answer for every failure.** An unknown number or address, a wrong password and a paused account all give the same message and take the same work: for an unknown one the password is still stretched, with a stand-in salt derived from the key.
- **Five wrong passwords in a row pause the account for 15 minutes,** and every fifth after that. The next right sign-in is told how many wrong tries there were (TM-3.3). The forms count towards the sign-in limit and its adaptive proof-of-work check (ADR-0014).
- **A number typed at sign-up is "not proved".** `phone_verified_at` stays empty until an SMS code proves it.
  - Whoever first proves the number with a code **takes the account back**: its password, name and email address are removed and its sign-ins end. The cases filed under the account stay with it.
  - Accounts made by a code before this decision count as proved.
  - Officers will see "number not proved" beside such a filer (the next part of #1118).
- **Sign-up says when a number already has an account.** Without a channel to the number, it cannot hide that and still be usable. The leak is one bit per try, limited by the sign-in limit, the proof-of-work check and a budget of 500 unproved new accounts a day. It closes when sign-up asks for an SMS code (Q302).
- **The email address is kept three ways:** a blind index to find the account, a P2 copy for the account page, and a copy sealed with `contact-kek` for the sender. An address nobody confirmed reserves nothing and opens nothing; one confirmed address belongs to one account.
- **Built in parts.** This part: the account, sign-in, and the two links in the header. Next: confirming the address by a code sent to it, "forgot password" by email, changing the password and address on the account page, the same on the API, and the officers' "not proved" mark. Until the second part, the form tells a citizen with no email address that a forgotten password cannot be reset.
- **Where this departs from the approved plan,** recorded so the owner can overrule it (Q302):
  - Sign-up asks for no SMS code even while SMS is open, because "open" on staging does not mean a gateway exists; a citizen would wait for a text that never comes.
  - Email codes will get a table of their own, not `identity.otp_challenges`, whose guards and limits are written for phone numbers.

## Consequences
- **Positive:**
  - A visitor can make an account and sign in today, on a phone with no SMS and no email.
  - Nothing about SMS has to change when an aggregator is connected: the switch on the Channels page already governs it.
  - Anonymous and confidential filing are untouched: the receipt code and PIN need no account.
- **Negative:**
  - A password can be guessed, reused from another site or forgotten. Without an email address there is no reset until SMS exists.
  - A person can make an account with a number that is not theirs. They gain nothing of the holder's, but an officer may ring the wrong person; hence the "not proved" mark and the take-back.
  - Anyone can pause an account for 15 minutes by typing wrong passwords for its number. The proof-of-work check and the limits make that costly, not impossible; the receipt code and PIN still open each case.
  - The `blind-index` key is replaced only on suspected compromise (threat model §7). A verifier, like a lookup, can only be made again from the plain value, at the citizen's next right sign-in; keeping both versions until then is not built yet, so today a replaced key would mean every password is set again.
  - A page kept for offline use must not say who is signed in, so the header always shows "Sign in" and "Create account"; "Sign in" leads on to My grievances for someone who already is.
- **Follow-ups:** part 2 as above; the ASVS mapping rows for V6.1.3, V6.2 and V6.3.8; a human translation of the new texts for Afaan Oromoo and Harari; Q302 for the owner.

## Sources
- [OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0), V6.1.3, V6.2.1 to V6.2.12, V6.3.1, V6.3.8, V11.4.2 — read in `docs/02-design/asvs/asvs-5.0.0-en.csv`, 2026-12-24
- [libsodium: the pwhash API](https://doc.libsodium.org/password_hashing/default_phf) — ⚠ not re-read on 2026-12-24; the parameter values are set in `App\Support\Auth\PasswordVerifier`
