# Phase 1A: System design (Gate 1A)

**Status:** complete. **Gate 1A approved by `obssa` on 2026-12-10** (§4).

Phase 1A designed the system before any production code. It was done in two lanes ([`00-collaboration.md`](../00-collaboration.md)): Lane 1 (`obssa`, core and security) and Lane 2 (`Obssah`, experience and operations). Every deliverable was merged into `main` by pull request with CI green; the last merge was 2026-12-09 (`51a52a0`).

## 1. Deliverables

| # | Deliverable | File | Lane · issue |
|---|---|---|---|
| 1 | Architecture (C4 levels 1–3), network zones Z1–Z8, staff access, keys | [`architecture.md`](architecture.md) | 1 · #10 |
| 2 | Domain model and case state machine (states, public stages, transitions T1–T22) | [`domain-model.md`](domain-model.md) | 1 · #9, #11 |
| 3 | Data model: schemas, field-level encryption, the identity vault, database roles and RLS | [`data-model.md`](data-model.md) | 1 · #12 |
| 4 | Port list from the Harari ITA and President's Office portals | [`port-list.md`](port-list.md) | 2 · #15 |
| 5 | Staff console map: every staff and admin screen as Filament | [`staff-console-map.md`](staff-console-map.md) | 2 · #16 |
| 6 | Threat model (STRIDE) and the ASVS 5.0.0 mapping, with the ADR-0017 deviation | [`threat-model.md`](threat-model.md), [`asvs-mapping.md`](asvs-mapping.md) | 1 · #13 |
| 7 | DPIA draft under PDPP 1321/2024 | [`dpia.md`](dpia.md) | 1 · #14 |
| 8 | SLA and escalation design | [`sla-escalation.md`](sla-escalation.md) | 2 · #17 |
| 9 | Notification design | [`notifications.md`](notifications.md) | 2 · #18 |
| 10 | i18n design: `har`, `om`, `am`, `en`, two calendars, human translators | [`i18n.md`](i18n.md) | 2 · #19 |
| 11 | Hosting requirements annex and staging server | [`hosting-annex.md`](hosting-annex.md) | 2 · #20 |
| 12 | `hr` replaced with `har` in the UX docs | `docs/13-ux-design/` | 2 · #21 |

## 2. What the design fixes, in brief
- **One Laravel codebase, two sites** (ADR-0020), each with its own database role. Writes go only through actions; PostgreSQL RLS is the backstop for the conflict-of-interest exclusions, so **nobody is above the exclusion set**.
- **Citizens act only through `citizen.*` database functions** that need a short-lived `proof`; a compromised citizen site cannot read internal notes, the vault, staff data or the audit log.
- **Identity is sealed in a vault** under its own key; the only routine read is the notification contact, logged per read. Break-glass unseal needs two people (screen C12).
- **Evidence is crypto-shredded** at the end of retention; the audit log is hash-chained and anchored daily.
- **ASVS 5.0.0:** Level 2 for the whole system, Level 3 for identity, evidence, staff access, audit and keys. 345 requirements mapped: 253 designed, 7 partial, 3 deviation (DEV-1 receipt, DEV-2 staff second factor), 1 gap (V11.7.1), 48 not applicable, 33 above target (counts of 2026-12-25, after the citizen password account was mapped, issue #1147).

## 3. Decisions still needed from the client
Work does not wait for these; each has a logged working assumption in [`00-open-questions.md`](../00-open-questions.md).

| Question | Topic | Working assumption |
|---|---|---|
| Q36 | Case-handling periods | A28 |
| Q37 | Discreet sender name, quiet hours, posted letters | A29 |
| Q38 | FIDO2 hardware keys for the 10–20 most privileged staff | Yes for those roles, if a WebAuthn package passes review in Phase 1B; otherwise DEV-2 stays a recorded deviation |
| Q39 | Are office computers centrally managed? | No; VPN, MFA, short sessions and step-up instead |
| Q40 | The five key custodians and the two backup-key holders | The lead engineer, a second engineer, the DPO, the client's ICT head, and a sealed copy in the President's Office safe |
| DPIA §9 | Prior consultation with the regulator before launch | Recommended. ⚠ needs legal confirmation |

## 4. Decisions taken at Gate 1A (2026-12-10)
1. ✅ **Gate 1A approved.** On 2026-12-10 `obssa` told the Lane 1 session, after reading the gate summary: *"Okay you what make sure to work on everything thing yourself dont wait make sure to check the other work and continue but make sure to document"*. That is recorded here as the approval to close Phase 1A and start Phase 1B.
2. ✅ All Phase 1A design documents above are accepted as the basis for Phase 1B. Later changes go through pull requests; a changed decision gets a new ADR.
3. ✅ **Phase 1B lanes** are proposed in [`00-collaboration.md`](../00-collaboration.md) §2 and take effect when `Obssah` approves that pull request.
4. ⏳ **To do outside the repository:** push the `gate-1a` tag (and the missing `gate-0` tag) from a computer, because cloud sessions cannot push tags.
