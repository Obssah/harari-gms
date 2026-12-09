# ADR-0013: Hosting, WAF and DDoS protection: in-country Tier III primary, second Addis operator for DR, no Cloudflare

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09). The provider choice still needs client procurement (Q15a–Q15c).
- **Date:** 2026-12-09
- **Deciders:** Ramin; client IT and procurement; INSA, if a review is required (LQ-18)
- **Related:** ADR-0006, ADR-0014, ADR-0015; [`../01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §7–§9; [`../01-research/legal-and-standards.md`](../01-research/legal-and-standards.md) (localisation, LEG-11)

## Context
- **Data residency.** Secondary sources on PDPP 1321/2024 say personal data collected in Ethiopia must be stored in Ethiopia. The exact scope still needs legal confirmation (LQ-02). We take the strictest reading: everything, including backups and DR copies, stays in-country. The brief also bans Cloudflare, Amazon S3 and Azure Blob.
- **Providers.** Research found three in-country options:
  - Ethio telecom **Telecloud**: state-owned, with CSA STAR certification.
  - **Wingu Africa**: the only Uptime Tier III *facility*-certified site reported in Ethiopia, offering Kubernetes and birr billing.
  - **Raxio**: colocation only.

  Nothing public was found on a Harari regional data centre, and no certified data centre outside Addis was confirmed.
- **Shutdowns.** Harar was offline for about four days in August 2018, and Telegram and social media were blocked nationwide for about five months in 2023.
- **DDoS protection.** No public anti-DDoS product from Ethio telecom or INSA was found. Volumetric protection must therefore be written into the hosting contract.

(All facts and links are in [integrations-and-hosting.md §7–§9](../01-research/integrations-and-hosting.md). Items marked † there come from search snippets and must be re-checked in the procurement quotes.)

## Options considered
| Criterion (weight) | A. Commercial Tier III in Addis (Wingu WCX or Telecloud) + different Addis operator for DR + encrypted backups in Harar | B. Harari regional server room as primary | C. Federal/MInT national data centre |
|---|---|---|---|
| C1 Fit (20) | 5 — certified facility, VMs/Kubernetes, contracts with SLA | 2 — no evidence of power, cooling or certification | 3 — status unclear publicly |
| C2 Security (15) | 4 | 2 | 4 |
| C3 LTS (10) | 4 | 3 | 3 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 — Addis to Harar over the national backbone | 5 — closest to citizens and staff | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 3 | 3 |
| C8 Team strength (15) | 4 | 3 | 3 |
| **Score /100** | **86** | **63** | **71** |

A foreign cloud is not scored: it is ruled out by the localisation rule and the brief.

## Decision
1. **Hosting**
   - **Primary:** a Tier III facility in Addis Ababa, either **Wingu Africa WCX** or **Ethio telecom Telecloud**. We will get written quotes from both, covering price, SLA, DDoS scrubbing and DR. If the client mandates the MInT national data centre (Q15a), we follow that mandate under the same requirements.
   - **DR:** a *different operator* in Addis (warm standby). PostgreSQL is streamed; object storage is replicated asynchronously.
   - **Tertiary:** encrypted offline backups in Harar.
   - **Targets:** RPO ≤ 15 min, RTO ≤ 4 h (⚠ A18, to be confirmed with the client).
2. **DDoS.** Volumetric DDoS scrubbing must be a **contractual requirement** of the host or upstream ISP. The bid will ask whether INSA's **Gasha WAF** or an INSA assessment is available (Q15c, LQ-18).
3. **Edge.** We run our own edge:
   - nginx or HAProxy with **OWASP Coraza + Core Rule Set v4** at paranoia level 1–2
   - per-route rate limits
   - TLS 1.3 only, with HSTS
   - no IP logging on the anonymous paths (ADR-0015)
4. **Bot friction.** Proof-of-work and rate limits only (ADR-0014). No reCAPTCHA, hCaptcha or other foreign service.
5. **Shutdown resilience.** The design must hold up when the internet is cut:
   - **Citizen side:** offline drafts and outbox (PWA and app).
   - **Other channels:** SMS filing (independent of mobile data), a voice hotline, and in-person filing at kebele offices.
   - **SLA:** clocks pause automatically during a declared outage (admin toggle, audited).
6. **Domain.** A `.gov.et` domain with DNSSEC, with DNS operated in-country (Q22).

## Consequences
- **Positive:** lawful data residency, certified facilities, and no dependence on banned providers.
- **Negative:**
  - Both sites are in Addis, so a regional disaster or a national shutdown is not covered.
  - Harar users reach the system over the national backbone.
  - Procurement lead time sits on the critical path for Phase 2.
- **Follow-ups:**
  - Write a hosting requirements annex (SLA, DDoS, DR, audit rights, data-return clause) in Phase 1A.
  - Prepare an INSA audit pack.
  - Set a capacity estimate once volumes are known (⚠ A17).

## Sources
- [`docs/01-research/integrations-and-hosting.md`](../01-research/integrations-and-hosting.md) §7.1 (providers, with links to DCD, Shega, ENA), §8 (Coraza README, INSA security systems), §9 (shutdown history) — compiled 2026-12-09
- [OWASP Coraza README](https://raw.githubusercontent.com/corazawaf/coraza/main/README.md) — accessed 2026-12-09
