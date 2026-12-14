# ADR-0030: A desk filing's receipt can be shown on a citizen display paired with the desk, sealed to a key only that display holds

- **Status:** Accepted (obssa, 2026-12-14). Displays are installed where the client answers Q184 (the displays) yes. It adds to ADR-0027 and supersedes nothing: SMS stays the first way.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0011, ADR-0022, ADR-0027; staff-console-map.md C14 and §10 item 10; screen-index.md C14; threat-model.md TM-5.7; Q83, Q135, Q174, Q184; issues #230, #566, #623

## Context
ADR-0027 sends a desk filing's receipt only by SMS, to the phone the citizen gives at the desk. Two groups get nothing at the desk (Q174):
- citizens with no phone of their own;
- citizens whose case is in discreet mode (notifications.md §5.3), for whom no text is ever sent.

ADR-0027 names option C, "a citizen-facing display paired with the desk, which alone receives the receipt", as the follow-up. C14's rules still hold:
- the clerk never sees or keeps the receipt;
- it is never on the clerk's screen, in the page payload or in a log;
- there is no reprint.

The receipt is made by the staff site's action at the moment of filing (`RegisterAssistedCase`). It exists in that PHP process only. The question is how it gets from there to a screen the citizen alone looks at, without passing anything a clerk, an administrator or a later reader of the database could open.

What already exists:
- **Walk-in points** (`directory.walk_in_points`, Q135): the places where a citizen can file in person.
- **The citizen site** (Z3) already serves pages with a small amount of JavaScript (the ALTCHA proof-of-work, the service worker). A browser's WebCrypto can make an ECDH P-256 key pair whose private half cannot be exported, and keep it in IndexedDB.
- **PHP's OpenSSL extension** can do ECDH on P-256 (`openssl_pkey_derive`), HKDF (`hash_hkdf`) and AES-256-GCM. No new package is needed on either side.

## Options considered
| Criterion (weight) | A. A display enrolled once per desk keeps its own key pair; the staff site seals each receipt to that display's public key; the display fetches it once from the citizen site and opens it itself | B. No enrolment: the display shows a short code the clerk types; the server keeps the receipt sealed with its own key and releases it to the display that shows the code | C. A thermal printer on the citizen's side of the desk, driven by a small print service that receives the receipt | D. Keep ADR-0027 alone: SMS, or nothing |
|---|---|---|---|---|
| C1 Fit (20) | 5 — serves a citizen with no phone and a discreet case; the receipt reaches only the screen the citizen looks at | 4 — serves both groups; the code step slows every filing | 4 — paper, as C14 first sketched it; the slip can be lost or seen | 1 — leaves both groups without a receipt |
| C2 Security (15) | 5 — the server stores only ciphertext it cannot open; a stolen database or a curious administrator learns nothing; the clerk's page never holds the receipt | 3 — the server can open what it keeps until the display takes it; a code read over the clerk's shoulder can be typed on another display | 3 — the print service and the printer's memory hold the text | 5 — nothing new is exposed |
| C3 LTS (10) | 4 — WebCrypto and OpenSSL, both standard; a display is an ordinary browser | 4 | 2 — a print service, printer drivers and paper supply to maintain | 5 |
| C4 i18n (10) | 4 — the display's words come from `lang/*.json`, Harari from human translators | 4 | 4 — the printer must print Ge'ez; many thermal printers cannot | 4 |
| C5 Low bandwidth (10) | 4 — one small request every few seconds while a receipt waits | 4 | 4 | 5 |
| C6 In-country (10) | 5 — nothing leaves the data centre | 5 | 4 | 5 |
| C7 Local devs (10) | 3 — a pairing step and a small piece of browser cryptography to build and test | 4 | 2 | 5 |
| C8 Team strength (15) | 3 | 4 | 2 | 5 |
| **Score /100** | **84** | **79** | **63** | **82** |

D scores close to A only because it costs nothing. It fails the one thing Q174 asks for: a receipt for the two groups that have none.

## Decision
We will let a desk filing's receipt be shown on **a citizen display enrolled to the desk, which alone holds the key that opens it**. SMS (ADR-0027) stays the first way when the citizen has a phone and the case is not discreet.

- **Enrolment, once per display:**
  - An administrator registers a display for a walk-in point on the admin panel. Registering needs step-up and makes a one-time enrolment code, valid 10 minutes, which the administrator types on the display.
  - The display opens the citizen site's display page (`/desk-display`). In its browser it makes an ECDH P-256 key pair whose private half cannot be exported, and keeps it in IndexedDB. It sends the public half, with the enrolment code, once.
  - The database keeps the display's public key, its walk-in point and the SHA-256 of a long random display token, set as an HttpOnly cookie on the display. The code is spent.
  - A display is never deleted. It can be retired, and a display not seen for 30 days is retired by the daily job. A lost or replaced display is retired and a new one enrolled.
- **At the desk:**
  - The clerk chooses, before filing, "show the receipt on the citizen display", and picks one of the active displays of their walk-in point. The page shows only the display's name.
  - `RegisterAssistedCase` seals the receipt to that display's public key, in the same transaction as the filing:
    - a fresh ECDH P-256 key pair for this receipt only;
    - HKDF-SHA256 over the shared secret, salted with the one-time public key, with the display's id and the receipt's own id as context;
    - AES-256-GCM, with the receipt's id as associated data, so the display never learns which case it is.
  - It stores only the ciphertext, the one-time public key and the nonce, for that display. If it cannot be stored, nothing is filed.
  - The PHP process forgets the receipt when the action returns. The clerk's page holds only the case's reference.
- **On the display:**
  - The display asks the citizen site every few seconds whether a receipt waits for it, sending its token. The answer is the sealed receipt or nothing.
  - The receipt is handed out once. The row is wiped when it is fetched, and in any case 10 minutes after filing.
  - The display opens it with its own private key, shows it in large type in the case's language, and clears it when the citizen taps "I have it" or after 3 minutes. It keeps nothing.
- **What the clerk may know:** for a day, whether the receipt is `waiting`, `shown` or `expired`, as `intake.desk_receipt_state` already tells for the SMS. They never learn the receipt.
- **Audit:** the enrolment, the retirement and each sealed receipt are audited. The display and the case are named; the receipt, the ciphertext and the token never are.
- **Discreet mode:** a displayed receipt is allowed for a case in discreet mode. Nothing leaves the desk.

## Consequences
- **Positive:**
  - A citizen with no phone, or whose case is discreet, leaves the desk with the receipt, as C14 intends.
  - C14's rules hold. The staff site's pages, payloads and logs never hold the receipt, and the database holds only ciphertext that the server cannot open.
  - No new service, package or key in the key manager.
- **Negative / risks (and mitigation):**
  - **Someone at the desk can read the display.** Mitigations:
    - It faces the citizen, away from the queue (Q184).
    - It clears after 3 minutes.
    - The receipt alone does not open the case without the PIN the citizen typed.
  - **A clerk could pick a display that is not the citizen's.** Mitigations:
    - Only displays of the clerk's own walk-in point are offered.
    - The clerk's page shows whether the receipt was `shown`. The citizen is told to say if nothing appeared, and may file again; triage merges the duplicate.
  - **A display's browser storage can be cleared.** The key is then lost. The display shows "not enrolled" and is enrolled again.
  - **A display that is taken could fetch a waiting receipt.** Mitigations:
    - A receipt waits at most 10 minutes.
    - The display is retired on the admin panel at once.
  - **Hand-written browser cryptography.** Mitigation: only WebCrypto's own ECDH, HKDF and AES-GCM. The scheme is tested end to end in CI by sealing in PHP and opening in a real Chromium.
- **Follow-ups:**
  - Part a: the database (displays, enrolment codes, sealed receipts, state).
  - Part b: the admin page to enrol and retire displays.
  - Part c: the citizen site's display page.
  - Part d: the choice on the C14 page.

## Sources
- ADR-0027 and its option C; staff-console-map.md C14 and §10 item 10; screen-index.md C14; threat-model.md TM-5.7; notifications.md §5.3.
- W3C, *Web Cryptography API*, ECDH, HKDF and AES-GCM (https://www.w3.org/TR/WebCryptoAPI/); `extractable: false` keeps a private key from being exported.
- PHP manual, `openssl_pkey_derive`, `hash_hkdf` and `openssl_encrypt` with `aes-256-gcm` (https://www.php.net/manual/en/function.openssl-pkey-derive.php).
- RFC 5869 (HKDF).
- ⚠ Whether the regional proclamation or the Ethiopian data protection proclamation (No. 1321/2024) asks more of a receipt shown on a shared device needs confirmation by the client's legal adviser.
