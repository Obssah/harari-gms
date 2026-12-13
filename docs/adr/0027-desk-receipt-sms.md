# ADR-0027: A desk filing's receipt reaches the citizen by SMS only, to their own phone

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0011, ADR-0017, ADR-0022; staff-console-map.md C14; screen-index.md A15, C14; notifications.md §5.3, §5.4; threat-model.md TM-5.7, TM-9.3; Q83, Q141, Q174; issues #230, #362, #566

## Context
At a desk (C14), an intake clerk files the citizen's grievance (`RegisterAssistedCase`, #230). The citizen types the PIN, and the action makes the receipt, the only key to the case besides the PIN. C14 and Q83 set hard rules for the receipt:
- the clerk never sees or keeps it
- it is never on the clerk's screen, in the page payload or in a log
- there is no reprint

The design says it appears "only on the citizen's handset, or on a slip printed face-down or folded". Nothing yet gets it there; today the action returns it, and nothing may show it.

Three things shape the choice:
- **The pieces that already exist.** A15's opt-in receipt copy (#362; Q141) does this job for the citizen site:
  - The site seals the address and the receipt with contact-kek. The site can wrap with that key but not unwrap.
  - Only the sender (gms_worker) opens them. It sends one SMS or email, retries for an hour, then wipes the sealed fields.
  - Only the fact of sending is kept.
- **The people at the desk.** Most adults in the region carry a mobile phone. Some do not. Some share one. Some file about something that would put them at risk if a text was seen (discreet mode: notifications.md §5.3).
- **A browser cannot print without holding the text.** Any slip printed from the clerk's browser puts the receipt in the page the clerk's browser holds, and the clerk can read it there.

## Options considered
| Criterion (weight) | A. SMS to the phone the citizen gives at the desk, through the sealed receipt copy of A15, queued in the filing's own transaction | B. A slip printed from the clerk's browser, face down | C. A citizen-facing display (a tablet or keypad) paired with the desk, which alone receives the receipt | D. The clerk's screen turned to the citizen |
|---|---|---|---|---|
| C1 Fit (20) | 4 — meets every rule of C14; does not serve a citizen with no phone, or a case in discreet mode | 3 — a paper receipt, as C14 sketches it, but the rule "never in the page payload" cannot hold | 4 — serves every citizen, with or without a phone | 2 — breaks C14's rule that the receipt is never on the clerk's screen |
| C2 Security (15) | 5 — sealed with a key the staff site cannot open; the clerk sees only whether it went | 2 — the receipt is in the clerk's browser, its print queue and the printer's memory | 4 — the receipt goes to a device the clerk does not hold; pairing must be strong, or another device can take it | 1 — the clerk, and anyone behind them, can read it |
| C3 LTS (10) | 4 — reuses the sender, its retries and its wiping | 4 | 3 — a new device type, with its own pairing and updates | 5 |
| C4 i18n (10) | 4 — the text is the receipt-copy template, in the case's language; Harari from human translators | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 — any phone, any signal that carries SMS | 4 | 3 — the display needs a working connection at the desk | 5 |
| C6 In-country (10) | 4 — a local SMS aggregator (notifications.md; Q13) | 5 | 5 | 5 |
| C7 Local devs (10) | 5 — one database function and a few lines in the action | 4 | 3 — a second client and a pairing protocol to build and test | 5 |
| C8 Team strength (15) | 4 | 4 | 3 | 5 |
| **Score /100** | **87** | **72** | **73** | **74** |

## Decision
We will give a desk filing's receipt to the citizen **only by SMS, to the phone they give at the desk**, through the receipt copy of A15.
- **How it is sent:**
  - The citizen gives their phone (an Ethiopian mobile number). The clerk may type it; the page asks for it twice.
  - `RegisterAssistedCase` seals the phone and the receipt with contact-kek and calls `intake.send_desk_receipt` **in the same transaction as the filing**. A case filed with a phone therefore never exists without its receipt on the way. If the text cannot be queued, nothing is filed.
  - The receipt sender sends it as for A15: one try now, retries for an hour, then the sealed fields are wiped.
- **Who may queue it:** `intake.send_desk_receipt` serves only the clerk who filed the case, within 10 minutes, once per case. It is audited as `receipt_copy.requested`, naming the clerk, the role and the desk's address, with `{"channel": "sms", "at": "desk"}`.
- **Discreet mode:**
  - A text is never sent for a case in discreet mode, as for A15.
  - If the case would be in discreet mode, a filing with a phone is refused whole, and the clerk is told why.
- **What the clerk may know:** `intake.desk_receipt_state` tells the filing clerk, for a day:
  - `sending`, `sent` or `not_sent` (given up)
  - never the text, the receipt or the phone

  The C14 page shows that state, so the clerk can tell the citizen whether the text arrived.
- **Without a phone:**
  - The case may still be filed, and nothing carries the receipt.
  - The page says so before filing. The citizen may then:
    - file identified or confidential, so the office can reach them
    - file on the citizen site or app themselves
    - wait for option C
- **Option C,** a paired citizen-facing display, is the follow-up for citizens without a phone and for cases in discreet mode (Q174).

## Consequences
- **Positive:**
  - C14's rules hold. The receipt is never in the staff site's pages, payloads or logs. The staff site cannot even open the sealed copy.
  - No new sender, key or service. The receipt copy's retries, wiping and audit apply as they are.
  - The citizen keeps the receipt on their own phone, where they will look for it later.
- **Negative / risks (and mitigation):**
  - **A text that fails loses the receipt for good** (never resent, by design: notifications.md §5.4).
    - Mitigation: the clerk sees `not_sent` while the citizen is still at the desk.
    - The citizen may file again. Triage merges the duplicate (C08), and the first case is linked, not lost.
  - **A citizen with no phone, or whose case is in discreet mode, gets no receipt at the desk** until option C exists. Mitigation: the page says so before filing and offers the other ways above.
  - **A shared phone may show the text to someone else.**
    - Mitigation: the template says "Keep it secret", and the receipt alone does not open the case without the PIN.
    - A citizen who fears this can choose discreet mode or file identified.
  - **The phone passes through the clerk's page once**, as the citizen's own contact. Mitigation:
    - It is sealed at once.
    - It is never kept in clear.
    - It is never in a Livewire property after filing.
    - It is never in a log.
- **Follow-ups:**
  - C14 part b: the page.
  - Option C, the paired citizen display (Q174).
  - A second aggregator as fallback (notifications.md; Q13).

## Sources
- staff-console-map.md C14 and §10 item 10 ("Anonymous receipt (C14)"); screen-index.md C14; threat-model.md TM-5.7.
- notifications.md §5.3 (discreet mode), §5.4 (the opt-in receipt copy) and the `citizen.receipt_copy` template.
- The receipt copy as built: `database/migrations/2026_12_10_012200_create_receipt_copies.php`, `App\Actions\Citizen\ReceiptCopies`, `App\Actions\Messaging\SendReceiptCopies` (#362; Q141).
- The desk filing as built: `App\Actions\Intake\RegisterAssistedCase` and `intake.register_assisted_case` (#230; Q83).
- No outside source is relied on. ⚠ Whether the regional proclamation or the Ethiopian data protection proclamation (No. 1321/2024) asks more of a receipt sent by SMS needs confirmation by the client's legal adviser.
