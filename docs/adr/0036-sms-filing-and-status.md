# ADR-0036: A citizen can file a short complaint and check a case's stage by text message, on a short code reached from both networks; every reply carries no case content

- **Status:** Proposed (2026-12-14). Needs obssa's acceptance before any code. It adds to ADR-0017, ADR-0027 and ADR-0031 and supersedes nothing.
- **Date:** 2026-12-14
- **Deciders:** Obssa
- **Related:** screen-index.md E01, D16; feature-matrix.md FM-006, FM-012; integrations-and-hosting.md §2.4–§2.8; architecture.md (inbound SMS); notifications.md §1 and "Unsubscribing"; dpia.md (processors, R14); ADR-0014, ADR-0017, ADR-0027, ADR-0031; Q13, Q13a, Q280, Q281

## Context
- **E01 is v1.1.** At launch, text messages only go out: one-time codes, content-free notices and the receipt copy (ADR-0027, ADR-0031). E01 adds messages coming in, so that someone with any phone and no data plan can:
  - file a grievance;
  - check a case's stage.
- **USSD is out of scope** for the whole project (FM-012), so this ADR does not consider it.
- **Two-way SMS in Ethiopia needs a short code issued in Ethiopia**, by Ethio telecom and/or Safaricom Ethiopia, directly or through a local aggregator. International routes cannot receive messages. Ethiopia has two networks, and whether one short code is reachable from both is not publicly documented ([integrations §2.4](../01-research/integrations-and-hosting.md)). The client has not yet said who owns the short code (Q13a) or which aggregator to use (Q13).
- **Message length:**
  - Ge'ez script does not fit the GSM-7 alphabet, so an Amharic or Harari message is sent as UCS-2: 70 characters for one message, 67 a segment once joined ([integrations §2.6](../01-research/integrations-and-hosting.md)).
  - A conversation of many menus therefore costs many segments, and is hard to follow on a basic phone.
- **architecture.md already places the door:**
  - inbound messages arrive as an HTTPS webhook from the aggregator at `/api/v1/sms/inbound`;
  - the edge allows that path only from the aggregators' published addresses;
  - the app checks the aggregator's signature.
- **A text message can never be anonymous to the network.** The operator and the aggregator see the sender's number, and, for an inbound complaint, its words. So far the DPIA lists the aggregators as processors that see "phone number + content-free template or OTP", with no case content (dpia.md).
- **Some things are already built and are reused here:**
  - the citizen's proof is the receipt and PIN, with a lockout (ADR-0017);
  - the receipt copy by text (A15) and the desk receipt (ADR-0027) send a receipt through sealed fields that are wiped after an hour;
  - notices stop when the citizen replies `STOP` (notifications.md).

## Options considered
| Criterion (weight) | A. Keywords on one short code: `GMS` starts a filing (language, then the complaint in one message, or `CALL` for a call-back), `STATUS <receipt> <PIN>` gives the public stage, plus `HELP` and `STOP`. A case filed by text is confidential, with the number sealed. Every reply carries no case content | B. A full questionnaire over text: category, woreda, the questionnaire's questions and the complaint, one menu at a time | C. No complaint by text: `CALL` asks for a call-back from a desk, and `STATUS` gives the stage | D. No messages coming in (as at launch) |
|---|---|---|---|---|
| C1 Fit (20) | 5 — E01 as drawn: file, check, long complaints go to a call-back or the website | 4 — files more of a case, but menus of many segments break on basic phones | 2 — nobody can file by text; a call-back needs staff time | 1 — E01 not met |
| C2 Security (15) | 4 — the number is sealed as for a confidential case, and replies say nothing about the case. The aggregator sees the complaint (Q281); status checks share the receipt's lockout | 3 — as A, but more answers pass the aggregator and a half-done conversation is held per number | 5 — only numbers pass the aggregator | 5 |
| C3 LTS (10) | 4 — one webhook, one small keyword parser and a gateway interface in front of the aggregator | 3 — a state machine per number, kept in step with the questionnaires (D04) | 5 | 5 |
| C4 i18n (10) | 4 — two short replies per language; keywords work in Latin letters and the translators' aliases (Q280) | 2 — every menu in four languages, mostly over 67 characters in Ge'ez | 4 | 5 |
| C5 Low bandwidth (10) | 5 — any phone, no data | 4 — any phone, but many segments each way | 5 | 5 |
| C6 In-country (10) | 5 — an in-country aggregator, and the data stays in Ethiopia | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 3 | 5 | 5 |
| C8 Team strength (15) | 4 — reuses filing, the receipt copy and the citizen proof | 3 | 5 | 5 |
| **Score /100** | **88** | **68** | **86** | **84** |

C and D score high because they do little. A is chosen because E01 asks for filing by text, and A does it with the fewest messages. C stays the fallback if the aggregator's agreement cannot cover the words of a complaint (Q281).

## Decision
We will build option A once a short code exists (Q13, Q13a), behind a new feature flag `channel.sms_inbound` that is off until then.

1. **One short code, reached from both networks.**
   - It is held by the President's Office and run by one in-country aggregator, as Q13a assumes.
   - An internal `SmsGateway` interface sits in front of the aggregator, so it can be changed without code changes ([integrations §2.8](../01-research/integrations-and-hosting.md)).
   - **No USSD.**
2. **The door.**
   - Inbound messages arrive as an HTTPS webhook at `/api/v1/sms/inbound`.
   - The edge allows that path only from the aggregators' published addresses.
   - The app checks the aggregator's signature and refuses a replay: each message's id is kept for 24 hours.
   - The raw body of the webhook is never written to a log or kept.
3. **Keywords.**
   - Keywords are matched without regard to case or spaces, in Latin letters in every language, plus aliases in each language that the translators choose (Q280).
   - Anything that is not a keyword, and not the next step of a filing, gets the `HELP` reply, at most once a day per number.

   | Keyword | What happens |
   |---|---|
   | `GMS` | Starts a filing (point 4). |
   | `STATUS <receipt> <PIN>` | Replies with the case's public stage only, e.g. "Received" or "In review" (point 5). |
   | `CALL` | Asks for a call-back (point 4). |
   | `HELP` | Replies with the hotline numbers and the website's address. |
   | `STOP` | Ends text notices to this number, as notifications.md says. The case goes on. |
4. **Filing by text.**
   - **The steps:**
     - `GMS` gets one reply, with the four languages numbered.
     - The number chosen gets a second reply, which asks for the complaint in one message, or `CALL` to be called back instead.
     - That reply also says, in one line, that the number is kept sealed, and that someone who wants to stay anonymous should use the website.
   - **The complaint:**
     - The complaint is one message. The aggregator joins up to 1,000 characters of parts into it; anything longer is cut there, and the reply says so and gives the website.
     - A filing is only held open for 30 minutes between steps.
   - **How the case is filed:**
     - The case is filed through the same path as the website's, as **confidential**, on channel `sms`, with no category or woreda, for triage to set.
     - The sender's number is sealed as the confidential contact, as for a confidential filing on the website.
     - It is never shown to staff without the break-glass unseal (C12).
   - **The receipt:**
     - The receipt and a PIN the system makes go back to the same number through the sealed receipt copy, as ADR-0027 does: one try now, retries for an hour, then the sealed fields are wiped.
     - The reply tells the citizen to keep both, because staff cannot read them back.
   - **`CALL`:**
     - `CALL` puts a call-back request, with the sealed number and the language, in a queue for the President's Office desk (C14), since a text names no office.
     - A clerk calls, and files on the citizen's behalf at C14.
     - The request is wiped once it is filed, or after 14 days.
5. **Checking a case.**
   - `STATUS <receipt> <PIN>` uses the same proof and the same lockout as the website (ADR-0017), and each try counts against the receipt.
   - The reply gives only the public stage, the expected decision date when there is one, and the website's address. It never gives the category, the office, any message or any name.
   - A case in discreet mode gets the same reply as a wrong PIN.
6. **Cost and abuse.**
   - Each number gets at most 10 replies a day and 3 filings a day.
   - The number is kept only as a keyed hash in the counters, which are wiped after 24 hours.
   - The global limits of ADR-0014 also apply.
   - A filing over the limit is not filed, and gets no reply beyond the first refusal of the day.
   - The spam tab (Q140) takes filings by text like any other.
7. **What the aggregator may see.**
   - Inbound complaints pass through the aggregator.
   - Before the flag is turned on:
     - the processing agreement covers that content;
     - the aggregator keeps the content in Ethiopia;
     - the aggregator deletes the content within 24 hours of delivery;
     - the DPIA row for the aggregators is updated.
   - ⚠ needs legal confirmation (Q281). If it cannot be agreed, we build option C instead, and this ADR is superseded.

## Consequences
- **Positive:**
  - Anyone with any phone and no data can file a grievance and follow it, in their language.
  - One message in and two out per filing keeps the cost low.
  - Filing by text reuses the website's path, the citizen proof and the receipt copy, so the rules (exclusions, SLA clocks, audit) are the same.
- **Negative / risks (and mitigation):**
  - **A complaint by text is not anonymous to the network.**
    - The filing is confidential, never anonymous.
    - The second reply says so, and points to the website for anonymity.
  - **The aggregator sees the words of a complaint**, which today's DPIA rules out. Point 7 must be agreed first, or we fall back to C.
  - **The receipt and PIN stay in the phone's inbox.**
    - This is the same trade as A15's receipt copy, which the citizen asked for by choosing text.
    - The reply asks them to delete the message once the receipt and PIN are written down.
  - **One short code for both networks may not exist** (integrations §2.4).
    - If only one network can reach it, the flag is turned on for that network's numbers only.
    - The other network's users are told by `HELP` on the outbound sender ID, and by the website.
  - **No category or woreda at filing** makes triage do more. These cases go to the President's Office triage queue, which routes them, as it routes a filing on the website that names no office.
  - **Unknown keyword prices** (integrations §2.7). The limits in point 6 cap what one number can cost.
- **Follow-ups (after acceptance and once the short code exists):**
  - Part a: the `SmsGateway` interface and the inbound webhook, with signature and replay checks, and its tests. The flag `channel.sms_inbound` and its D13 switch.
  - Part b: the keyword parser and replies (`HELP`, `STOP`, `STATUS`), with the receipt lockout and the limits.
  - Part c: filing by text (`GMS`), which seals the number and sends the receipt, and the `CALL` queue on the desk page (C14).
  - D08 templates for each reply in four languages, each within one segment (67 UCS-2 characters for Ge'ez). The CI check counts them.
  - Update the DPIA's processor row and R11 once Q281 is answered; update screen-index.md E01 and FM-006 to say what is built.

## Sources
- Integrations research: [§2.4 two-way SMS and short codes, §2.6 segment lengths, §2.7 costs, §2.8 recommendation](../01-research/integrations-and-hosting.md), with Ethio telecom's VAS criteria and Safaricom Ethiopia's bulk SMS terms cited there.
- screen-index.md E01; feature-matrix.md FM-006 and FM-012; architecture.md (inbound SMS); notifications.md; dpia.md.
- ADR-0014 (limits), ADR-0017 (receipt and PIN, lockout), ADR-0027 (receipt by text through sealed fields), ADR-0031 (what carries the launch).
