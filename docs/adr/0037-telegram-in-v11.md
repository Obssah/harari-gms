# ADR-0037: No Telegram bot in v1.1; ADR-0016's limited mode waits for counsel and the client's written approval, and starts as an information-only bot

- **Status:** Proposed (2026-12-14). Needs obssa's acceptance. It adds to ADR-0016 and supersedes nothing.
- **Date:** 2026-12-14
- **Deciders:** Obssa
- **Related:** screen-index.md E02, D13, D16; feature-matrix.md FM-007; integrations-and-hosting.md §3; legal-and-standards.md LQ-03; dpia.md (Telegram row, R11, R14); notifications.md; ADR-0016, ADR-0036; Q12, Q282

## Context
- **ADR-0016 (accepted) already decides the rules for Telegram:**
  - it is off at launch;
  - limited mode is allowed in v1.1 only if counsel clears it (LQ-03) and the President's Office approves in writing. Limited mode means a chat linked from the portal by a one-time deep link, content-free notices, a coarse public stage, never anonymous or confidential cases, and long polling from an in-country worker;
  - filing in chat is rejected.
- **Two documents disagree with ADR-0016:**
  - screen-index.md E02 still draws filing in chat ("receipt delivered once; bot deletes complaint text from chat after submit");
  - feature-matrix.md FM-007 lists the bot as v1.1 work.

  This ADR settles what v1.1 actually builds.
- **What stands against building it:**
  - Telegram's servers are outside Ethiopia, and chats with a bot are not end-to-end encrypted. Even a content-free notice tells Telegram that a chat belongs to someone with a case at the grievance office ([integrations §3.1–§3.2](../01-research/integrations-and-hosting.md)).
  - Whether that is a cross-border transfer, and what consent it needs, is LQ-03: ⚠ needs legal confirmation. Counsel has not answered.
  - Telegram has been blocked in Ethiopia several times, once for about five months, from February to July 2023 ([integrations §3.4](../01-research/integrations-and-hosting.md)). A channel that disappears during unrest is weakest exactly when grievances rise (dpia.md R14).
- **What stands for it:** Telegram is widely used in Ethiopia. The National ID Program itself runs a Telegram channel (integrations §3.4).
- **What v1.1 already gives instead:**
  - the website and the app reach smartphone users;
  - text messages (ADR-0036) reach every phone, in-country;
  - notices already go by text and email, without content.

## Options considered
| Criterion (weight) | A. ADR-0016's limited mode in v1.1: the citizen links a chat from the website by a one-time deep link; content-free notices and the coarse stage, identified cases only; long polling from an in-country worker | B. An information-only bot: hotline numbers, office hours, how to file, links to the website, in four languages; no linking, nothing stored but the chat for the length of a reply | C. Filing in chat, as E02 is drawn | D. No bot in v1.1. The office may run an ordinary Telegram channel for announcements, outside the GMS; the bot is weighed again when LQ-03 is answered and the client asks in writing |
|---|---|---|---|---|
| C1 Fit (20) | 4 — E02's notices, without filing | 3 — E02's language choice and menu, nothing about a case | 5 — E02 as drawn | 1 — E02 not built |
| C2 Security (15) | 3 — a link between a chat and a case is held, and every notice tells Telegram that a case moved | 4 — Telegram learns only that a chat asked the bot something | 1 — complaints on foreign servers | 5 |
| C3 LTS (10) | 3 — a Bot API client, a linking flow and a worker to keep running | 4 — the Bot API, with no state | 3 | 5 |
| C4 i18n (10) | 4 — the notice templates already exist in four languages | 4 | 3 — the whole filing in four languages, in chat | 5 |
| C5 Low bandwidth (10) | 5 | 5 | 4 | 5 |
| C6 In-country (10) | 2 — data about who has a case goes abroad | 3 — that a chat used the bot goes abroad | 1 | 5 |
| C7 Local devs (10) | 4 | 5 | 3 | 5 |
| C8 Team strength (15) | 4 | 4 — a new channel to watch for blocking | 3 | 5 |
| **Score /100** | **73** | **78** | **60** | **84** |

## Decision
We will build **no Telegram bot in v1.1** (option D).

1. **Nothing changes in code.** `channel.telegram` stays locked off. E02 and FM-007 move from v1.1 to "Later".
2. **The office may announce on Telegram without the GMS.**
   - The President's Office may run an ordinary Telegram channel for public announcements, run by its communications staff. It may say how to file, give the hotline and link to the website.
   - Such a channel touches no citizen data in the GMS. Whether to run one is the client's call (Q282).
3. **When it is weighed again.** The bot is considered again only when both:
   - counsel has answered LQ-03;
   - the President's Office asks for it in writing (ADR-0016).
4. **If it is built later, it is built in two steps,** each within ADR-0016's limits and each with its own DPIA entry first:
   1. the information-only bot (B);
   2. only if that is wanted and cleared, linked notices (A).

   Filing in chat (C) stays rejected, as ADR-0016 says.

## Consequences
- **Positive:**
  - No citizen data, and no trace that someone has a case, leaves Ethiopia through Telegram.
  - The v1.1 effort goes to text messages (ADR-0036), which reach every phone, from both networks, during internet shutdowns too.
  - The disagreement between ADR-0016 and screen-index.md E02 is settled: E02 as drawn is not built.
- **Negative / risks (and mitigation):**
  - **Citizens who live on Telegram do not get notices there.**
    - They get them by text or email.
    - An announcements channel run by the office can still point them to the website.
  - **The client may want a bot anyway.** Point 3 gives the way in: counsel's answer, then a written request, then B before A, each with its DPIA entry.
- **Follow-ups (after acceptance):**
  - Update screen-index.md E02 and feature-matrix.md FM-007 to "Later (ADR-0037)".
  - Add a line under the DPIA's Telegram row pointing to this ADR.
  - Ask the client Q282 at the walk-through.

## Sources
- [Integrations research §3](../01-research/integrations-and-hosting.md): what Telegram can see, what may safely be sent, webhook or long polling, popularity and blocking history (OONI, NetBlocks, Amnesty and JURIST, as cited there), and the recommendation of limited mode.
- [Telegram Bot API](https://core.telegram.org/bots/api) (update modes).
- legal-and-standards.md LQ-03 (⚠ needs legal confirmation); dpia.md; ADR-0016.
