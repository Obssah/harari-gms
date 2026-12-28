# ADR-0050: A citizen signs in with the mobile number only

- **Status:** Accepted (obssa, 2026-12-27, in chat: the plan approved, with the answers "Reset only" and "+251 fixed in front")
- **Date:** 2026-12-27
- **Deciders:** Obssa
- **Related:** issue #1254; ADR-0046; threat model §14, §16, §23; Q302
- **Supersedes in part:** ADR-0046's rule "sign-in is by the phone number, or by a confirmed email address, with the password", and the same for the first step of a forgotten password. The rest of ADR-0046 stands.

## Context
- **ADR-0046 let a citizen sign in with either name.** On 2026-12-24 obssa asked for sign-in by the phone number and password, or the email address and password. The citizen site, the forgotten-password form and `/api/v1` took both, in one box: "Phone number or email".
- **obssa changed this on 2026-12-27:** citizens sign in with their phone number, and the number stays in Ethiopian format. Asked how far that goes, obssa chose:
  - the email address stays, optional, **for a forgotten password only**: "Forgot password" asks for the mobile number, and the code still goes to the address confirmed on the account;
  - the phone box shows **"+251" fixed in front**, and the citizen types the rest.
- **The number was already Ethiopian on the server.** `App\Domain\Intake\ContactAddress` takes 09…, 07…, 9…, 7…, 2519… and +2519…, with spaces, dashes or brackets, and keeps +2519… or +2517…. The boxes were plain text, though, and nothing told the citizen the format before the form was sent.
- **Every account already has a number.** A number is required at sign-up, a code by SMS proves it, and Fayda is off. So no citizen is shut out by losing the email way in.

## Options considered
| Criterion (weight) | A. The mobile number is the only sign-in name; email stays, optional, for a forgotten password only | B. Keep ADR-0046: the number or a confirmed address | C. The mobile number only, and no email on accounts at all |
|---|---|---|---|
| C1 Fit (20) | 5 — what obssa asked for, with the answers given | 1 — the opposite of the request | 3 — phone only, but obssa chose to keep the address for resets |
| C2 Security (15) | 4 — one name to guess; nobody can pause an account by typing wrong passwords against its address | 3 — two names to guess, and two ways to pause an account | 4 — as A, but nothing to reset a forgotten password with until SMS exists |
| C3 LTS (10) | 4 — less code: one lookup instead of two | 4 | 4 |
| C4 i18n (10) | 4 — the box and its hint are translated as the other texts; "+251" and the digits are the same in every language | 4 | 4 |
| C5 Low bandwidth (10) | 5 — the browser checks the number before sending, with no script | 5 | 5 |
| C6 In-country (10) | 5 — nothing new leaves the server | 5 | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 — the phone lookup is the one already used for codes | 4 | 4 |
| **Score /100** | **91** | **69** | **80** |

## Decision
- **The only name a citizen signs in with is the account's Ethiopian mobile number.** It is used with the password, or with a code by SMS while SMS is open on Admin → Channels.
- **An email address signs in nobody,** confirmed or not, on the web and on `/api/v1`.
  - On the web, text that is not a mobile number gets "Enter an Ethiopian mobile number…". This is checked before anything is looked up, so the answer says nothing about accounts.
  - On the API, the field keeps its name `login`, so the contract does not break, but takes a mobile number only. Any other text is a 422 with the existing `api.sign_in.phone` message.
  - `PasswordSignIn` itself also treats an address as "no account", with the same work as for an unknown number.
- **A forgotten password starts from the mobile number too.** The code goes to the address confirmed on the account, as before. An account without a confirmed address still cannot be reset until SMS is connected (ADR-0046).
- **The email address stays optional,** for a forgotten password and for the notices about it. One confirmed address still belongs to one account.
- **The number box is the same on every form:** sign-in, the code by SMS, a new account and a forgotten password.
  - "+251" is fixed at the start of the box, and the citizen types the rest (9XX XXX XXX). 0911…, 911… and +251911… all work.
  - The browser checks the format with a `pattern` attribute before the form is sent, with no script. It is `ContactAddress::MOBILE_PATTERN`, held to the server's rule by a test.
  - The box reads left to right on every page. The number is never put back into it.
- **Unchanged from ADR-0046:**
  - the password rules;
  - one answer for an unknown account, a wrong password and a paused one;
  - the 5-try pause;
  - "not proved" until a code proves the number, and the take-back by that code;
  - how the address is kept.

## Consequences
- **Positive:**
  - One name to remember, and the one every account has.
  - Typing wrong passwords against someone's email address can no longer pause their account.
  - A wrong number is caught in the browser, with the format shown in the box itself.
- **Negative:**
  - A citizen who remembered only their address must now type their number.
  - The database functions `citizen.password_salt`, `citizen.sign_in_password` and `citizen.start_password_reset` still accept the kind `email`. The site never sends it. A later migration can narrow them; this adds no way in, because the password or the mailbox is still needed.
  - The Afaan Oromoo and Harari texts of the new box are empty until a human translates them (Harari falls back to Amharic).
- **Follow-ups:**
  - narrowing the database functions to `phone`;
  - the citizen guide's sign-in and new-account pictures re-taken with the new box.

## Sources
- `App\Domain\Intake\ContactAddress` (issue #74): the Ethiopian mobile ranges 9 and 7 that the site already took. ⚠ The national numbering plan was not re-read for this decision.
- [HTML Living Standard, the `pattern` attribute](https://html.spec.whatwg.org/multipage/input.html#the-pattern-attribute): matched against the whole value and compiled with the `v` flag. ⚠ not re-read on 2026-12-27.
- [ITU-T E.164](https://www.itu.int/rec/T-REC-E.164): the +251 country code form the site stores. ⚠ not re-read on 2026-12-27.

## Follow-up done (2026-12-28)
- The database follow-up under "Consequences" is done (issue #1257): `2026_12_10_021300_sign_in_by_phone_only.php` makes `citizen.password_salt` answer for kind `phone` only, and `citizen.sign_in_password` and `citizen.start_password_reset` refuse any other kind. Nothing else in this decision changes.
