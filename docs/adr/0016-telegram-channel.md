# ADR-0016: Telegram channel: off at launch; "limited mode" only after legal clearance and client approval

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09): Telegram stays **off** at launch. Turning on the limited mode later still needs legal clearance and written client approval (brief rule 5; LQ-03, Q12).
- **Date:** 2026-12-09
- **Deciders:** Ramin; client (President's Office) and its legal counsel
- **Related:** screens E02, D13, D16; [`../01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §3

## Context
Telegram is unusually popular in Ethiopia. A 2023 survey found it was one of only two African countries out of 27 where WhatsApp was not the preferred app. That makes it attractive as a channel. However:
- **Bot traffic is readable by Telegram.** It is not end-to-end encrypted: the Bot API server "handles all encryption" ([Telegram Bots](https://core.telegram.org/bots)).
- **A self-hosted Bot API server does not keep data in Ethiopia.**
- **Telegram's servers are outside Ethiopia.** This is very likely a cross-border transfer under PDPP 1321/2024 (⚠ LQ-03).
- **Telegram has been blocked nationwide several times**, including for about five months in 2023 ([research §3.4](../01-research/integrations-and-hosting.md)).

## Options considered
| Criterion (weight) | A. Off | B. Limited mode: opt-in, content-free notifications + coarse status, no filing, no receipt/PIN in Telegram | C. Full filing and messaging via bot |
|---|---|---|---|
| C1 Fit (20) | 2 | 4 | 5 |
| C2 Security (15) | 5 | 4 | 1 — whistleblower text and evidence on foreign servers |
| C3 LTS (10) | 5 | 3 — repeated national blocking | 2 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 5 | 5 |
| C6 In-country (10) | 5 | 2 | 1 |
| C7 Local devs (10) | 5 | 4 | 4 |
| C8 Team strength (15) | 5 | 4 | 4 |
| **Score /100** | **84** | **76** | **67** |

## Decision
1. **Launch (MVP):** Telegram is **off**. The feature flag exists, but it is disabled.
2. **v1.1, only if** counsel clears it (LQ-03) **and** the President's Office approves in writing, enable **limited mode**:
   - **Linking:** the citizen links their chat from the portal by tapping a one-time deep link. They never type a receipt or PIN into Telegram.
   - **Messages:** the bot sends only content-free notices ("Your case has an update — open the portal") and a coarse public stage.
   - **Case types:** never used for anonymous or confidential cases.
   - **Connection:** long polling from an in-country worker; no inbound webhook.
   - **Unlinking:** one tap.
3. **Full filing via Telegram (option C) is rejected.**

## Consequences
- **Positive:**
  - Keeps the channel's reach for notifications without exporting complaint content.
  - Easy to switch off when Telegram is blocked.
- **Negative:** less convenient than full chat filing. SMS (in-country) remains the low-tech two-way channel.
- **Follow-up:** add a DPIA entry before any activation.

## Sources
- [Telegram Bots](https://core.telegram.org/bots), [Bot API](https://core.telegram.org/bots/api) — accessed 2026-12-09
- [`docs/01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §3 (blocking history with OONI/Amnesty/JURIST links, survey link) — compiled 2026-12-09
