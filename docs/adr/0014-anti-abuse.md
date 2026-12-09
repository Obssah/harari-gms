# ADR-0014: Anti-abuse without reCAPTCHA: rate limits + WAF always, adaptive self-hosted proof-of-work

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0013; screens A14 (submitting), A05 (OTP); [`../01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §8.3

## Context
The anonymous filing form, the OTP request and receipt + PIN login are the attack surfaces. The threats are:
- spam floods
- SMS-pumping fraud on the OTP endpoint
- brute-forcing of receipts

The brief bans Google reCAPTCHA and any foreign SaaS that receives citizen data. Image CAPTCHAs are poor for accessibility and for low-literacy users, and impossible in Ge'ez-only contexts. Proof-of-work raises costs for bots but does not stop a determined botnet, and it costs time on low-end phones ([research §8.3](../01-research/integrations-and-hosting.md)).

## Options considered
| Criterion (weight) | A. Rate limits + WAF always; **adaptive** ALTCHA proof-of-work (only under load or suspicion) | B. Same, with mCaptcha | C. Self-hosted image/text CAPTCHA | D. Rate limits + WAF only |
|---|---|---|---|---|
| C1 Fit (20) | 5 — handles bursts and OTP pumping | 4 | 3 | 3 — no friction step when limits are not enough |
| C2 Security (15) | 4 | 4 | 3 | 3 |
| C3 LTS (10) | 4 — MIT core, active ([ALTCHA README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md)) | 2 — activity mixed | 4 | 5 |
| C4 i18n (10) | 4 — mostly invisible; labels translatable | 4 | 1 — Latin glyph puzzles | 5 |
| C5 Low bandwidth (10) | 4 — small widget; difficulty tuned for low-end phones | 3 | 4 | 5 |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 3 | 4 | 5 |
| C8 Team strength (15) | 5 | 3 | 4 | 5 |
| **Score /100** | **89** | **71** | **69** | **86** |

## Decision
1. **Always on:**
   - Coraza WAF (ADR-0013).
   - Per-route token-bucket rate limits keyed on network signals at the edge. These are never stored with anonymous cases.
   - **OTP endpoint:** per-phone and per-prefix limits, a daily SMS budget with an alert, and only Ethiopian `+2519/+2517` numbers accepted.
   - **Receipt + PIN:** lockout, see ADR-0017.
2. **Adaptive:** a **self-hosted ALTCHA** proof-of-work challenge switches on per route only when request rates exceed thresholds or the WAF flags the client.
   - Difficulty is tuned so a low-end Android phone solves it in under 2 s.
   - No cookies and no third-party calls.
3. **Never:** reCAPTCHA, hCaptcha, Turnstile or image CAPTCHAs.
4. **Spam that gets through** goes to a reviewable spam queue (screen C03). Nothing is auto-deleted.

## Consequences
- **Positive:** accessible by default, and private.
- **Negative:** a botnet can still file junk. Mitigation: the review queue and the AI spam hint (ADR-0012).
- **Follow-up:** test the solve time on a reference low-end device in Phase 1B, and run an accessibility check of the widget in all four languages.

## Sources
- [ALTCHA README](https://raw.githubusercontent.com/altcha-org/altcha/main/README.md) — accessed 2026-12-09
- [`docs/01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §8.3 — compiled 2026-12-09
