# Top 10 risks: Harari GMS (Phase 0)

- **Scales:** Likelihood (L) and Impact (I) are scored 1–5. **Score = L × I.**
- **Owner:** **R** = Ramin's team, **C** = client (President's Office), **C-L** = client's legal counsel, **C-IT** = client IT/procurement.
- **Review:** the register is reviewed at every gate.

| # | Risk | L | I | Score | Mitigation (design and process) | Early-warning trigger | Owner | Links |
|---|---|---|---|---|---|---|---|---|
| R1 | **Whistleblower de-anonymisation or retaliation.** Identity leaks through metadata, IP logs, writing style, small-community inference, or staff gossip. | 4 | 5 | **20** | No IP logging on anonymous paths. EXIF/GPS stripping. Receipt + PIN only. Break-glass unseal with dual approval and audit. Retaliation check-ins (30/90/180 days). Coarse public statistics (k-anonymity). Staff training. Honest wording about what the system can promise (LQ-13). | Unseal requests rise. A citizen reports retaliation. Audit shows bulk views. | R + C | ADR-0011, ADR-0015, ADR-0017; LQ-12, LQ-13 |
| R2 | **Conflict-of-interest leak.** A reported official, or a colleague in their unit, sees the case or learns about it. | 3 | 5 | **15** | Automatic exclusion on every read path (API policy + Postgres row-level security, ADR-0003). Senior-official independent queue. Search uses the same authorisation (ADR-0005). Leak tests in CI (Phase 1B). Audit alerts. | An exclusion-rule test fails. Access is denied on an excluded case. An org-chart change is not synced. | R | ADR-0001, ADR-0003, ADR-0005 |
| R3 | **Legal non-compliance or late clearance.** PDPP registration, DPO, DPIA, localisation scope and breach rules depend on secondary sources. The official texts were not reachable. | 4 | 4 | **16** | Strictest reading by default (A20). Legal question list LQ-01…LQ-21 to counsel at Gate 0. DPIA drafted in Phase 1A. ECA registration started early (Q24). | No counsel response 4 weeks after Gate 0. | C-L | `legal-and-standards.md`; Q24 |
| R4 | **Harari-language experience falls short.** No AI support. Few translators. Amharic fallback alienates Harari speakers. | 4 | 4 | **16** | Translator kit (Gate D). Human translator queue (A19, Q28). No machine output for Harari. Citizens choose their language; it is never auto-detected. Harari translations are a go-live criterion for the citizen UI. | Translation coverage < 95% four weeks before go-live. Translator backlog > 2 days. | C | ADR-0012; Q03, Q28 |
| R5 | **In-country hosting and DDoS gaps.** Procurement delay. No documented DDoS scrubbing. Both sites in Addis. | 3 | 4 | **12** | Two-supplier quotes (Wingu, Telecloud). DDoS clause in the contract. Own WAF and rate limits. Encrypted backups in Harar. Restore tests. | No hosting contract by the end of Phase 1B. | C-IT | ADR-0013; Q15a–c |
| R6 | **Internet or SMS shutdowns** stop citizens and staff. Harar was offline for about 4 days in 2018; Telegram was blocked for about 5 months in 2023. | 3 | 4 | **12** | Offline drafts and outbox. SMS filing. Voice hotline. Paper intake at kebele offices with later data entry. SLA pause toggle (Q25). WoredaNet for staff (Q26). | A national or regional connectivity alert. | R + C | ADR-0013, ADR-0016; Q25, Q26 |
| R7 | **Low adoption by offices.** Staff ignore queues, SLAs are unrealistic, and leaders do not use the dashboards. The system becomes a "black hole", the commonest failure mode in grievance mechanisms. | 3 | 5 | **15** | Realistic SLAs agreed per category (Q08). Auto-escalation to the President's Office. Office scorecards. Training and champions per bureau. Public "You said, we did" page. Executive dashboard in MVP. | Share of cases past first-response SLA > 20% in the pilot. | C | [Benchmark §3](benchmark-report.md) (Korea "ping-pong", Kenya/Ethiopia enforcement) |
| R8 | **Third-party dependencies with long lead times.** Fayda relying-party onboarding, SMS short code on both networks, ECA registration. | 4 | 3 | **12** | MVP needs none of them except outbound SMS: phone OTP through an aggregator, Fayda in v1.1, SMS filing in v1.1. Start all applications at Gate 0. | No sandbox or short code by mid-Phase 2. | C | Q13a, Q14a, Q14b, Q24 |
| R9 | **Over-trust in AI or biased AI.** Suggestions are weaker in Oromo than Amharic and absent for Harari. Staff rubber-stamp them. Licence breaches from CC-BY-NC models. | 3 | 3 | **9** | Suggest-only. Original text always shown. Per-language evaluation sets and bias report. Kill switch per capability. The system works with AI off. Only permissive licences until Q23 is answered. | Acceptance rate > 95% (rubber-stamping), or a quality gap > 15 points between languages. | R | ADR-0012; Q23 |
| R10 | **Abuse of the anonymous channel.** Spam floods, malicious false accusations against officials, malware in uploads, SMS-pumping fraud. | 4 | 3 | **12** | Rate limits, WAF and adaptive proof-of-work. Review queue, never auto-delete. File pipeline (AV + metadata strip + CDR). OTP budget and prefix rules. Fair-process rules: the accused is never named publicly, and a decision needs evidence. | Spam share > 10%. OTP spend spikes. | R | ADR-0011, ADR-0014 |

## Also tracked (below the top 10)
- **R11 Sustainability and skills:** the region cannot run SeaweedFS or Ceph, or the AI sidecar, after handover. (Keycloak was removed in ADR-0023, and one Laravel codebase serves both sites, ADR-0020, which lowers this risk.) Mitigation: runbooks, a training plan in Phase 2, a managed-service clause in the hosting contract.
- **R12 Framework end of support:** Laravel 13 security support ends in Q1 2028; ClamAV 1.4 patches end on 15 Aug 2027. Mitigation: budget a yearly upgrade.
- **R13 Emblem and brand rights:** the official vector is not yet supplied (Q02).
- **R14 Receipt usability vs the security standard:** see ADR-0017 and Q27.

## Heat map

```mermaid
quadrantChart
  title Top-10 risks (likelihood vs impact)
  x-axis Low likelihood --> High likelihood
  y-axis Low impact --> High impact
  quadrant-1 Act now
  quadrant-2 Plan and watch
  quadrant-3 Accept and monitor
  quadrant-4 Reduce likelihood
  R1 De-anonymisation: [0.78, 0.95]
  R2 COI leak: [0.55, 0.92]
  R3 Legal: [0.75, 0.75]
  R4 Harari UX: [0.8, 0.72]
  R5 Hosting/DDoS: [0.52, 0.7]
  R6 Shutdowns: [0.58, 0.78]
  R7 Adoption: [0.6, 0.88]
  R8 Lead times: [0.82, 0.55]
  R9 AI bias: [0.5, 0.5]
  R10 Abuse: [0.85, 0.6]
```
