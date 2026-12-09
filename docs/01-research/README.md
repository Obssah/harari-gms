# Phase 0: Research (Gate 0)

**Status:** complete, **awaiting Gate 0 approval** (2026-12-09).

## Deliverables

| Deliverable | File | What it gives you |
|---|---|---|
| Benchmark report | [`benchmark-report.md`](benchmark-report.md) | 11 systems: CPGRAMS, Korea e-People, GlobaLeaks, EFPApp, Open311, World Bank GRM, Salesforce/ServiceNow, UK PHSO, Singapore OneService, Kenya/Rwanda, Ethiopian precedents. Each gets an Adopt/Adapt/Skip verdict. The report also has 15 lessons and 57 features with their source system. |
| Feature matrix | [`feature-matrix.md`](feature-matrix.md) · [`.csv`](feature-matrix.csv) | 100 features with MVP / v1.1 / Later priorities: 62 confirmed, 27 extended and 11 challenged against Gate D. USSD is excluded. |
| Legal and standards | [`legal-and-standards.md`](legal-and-standards.md) | Covers PDPP 1321/2024, Proc. 1183/2020 (Administrative Procedure) and other Ethiopian laws, plus ISO 37002, ISO 10002, OWASP ASVS 5.0, WCAG 2.2 and ISO 27001. Gives 45 derived requirements (LEG-01…45) and 21 questions for counsel. |
| Integrations and hosting | [`integrations-and-hosting.md`](integrations-and-hosting.md) | Covers SMS aggregators and short codes, Telegram privacy, Fayda eSignet onboarding, push and email, in-country hosting, WAF/DDoS without Cloudflare, proof-of-work, and shutdown resilience. |
| Language AI | [`language-ai.md`](language-ai.md) | Covers ASR, MT, classification, small LLMs and PII redaction for Amharic, Oromo and Harari, with hardware sizing, licences and governance. |
| Top 10 risks | [`risks.md`](risks.md) | Scored register with mitigations, triggers and owners. |
| Stack ADRs | [`../adr/`](../adr/README.md) | 24 ADRs (three superseded on 2026-12-09 by the reuse decision: 0007 → 0021, 0008 → 0022, 0010 → 0023). Each compares at least two options on the same weighted criteria, and every score is recomputed by `tools/check_adr_scores.py`. |
| Open questions / assumptions | [`../00-open-questions.md`](../00-open-questions.md) · [`../00-assumptions.md`](../00-assumptions.md) | Q01–Q31, Q12a–Q15c, LQ-01–LQ-21 · A01–A25 |

## How the research was done (and its limits)

- Four research tracks ran in parallel. Each claim carries an inline link and an access date.
- The **reports mark how each source was read**:
  - [fetched] or "fetched": the page was read in full.
  - [snippet] or †: the page was seen only as a search-result snippet, because this session's network proxy blocked the host.
  - "unverified" / "⚠ needs legal confirmation": not confirmed from any reliable source.
- **The official Negarit Gazeta texts could not be reached.** Every Ethiopian legal point rests on secondary sources and needs confirmation by the client's counsel (LQ-01).
- **ASVS was verified at source.** We checked the OWASP ASVS 5.0.0 requirements that change our design (11.5.1, 6.5.2) against the published standard files ourselves.
- **ISO standards are paywalled**, so only public summaries were used.

## Headline findings

1. **Harari has no machine-language support.**
   - No speech-recognition, translation or language-ID model supports Harari.
   - Harari text and voice therefore go to a human translator queue, and Harari is never auto-detected (A19, Q28).
   - Amharic is medium quality and Oromo low to medium. The Oromo spoken around Harar is Eastern Oromo, but the models cover West Central Oromo.
2. **Data localisation, DPO, 72-hour breach notice and a DPIA are all expected under PDPP 1321/2024.**
   - Their exact scope is unverified at source (LQ-01…08).
   - We design to the strictest reading (A20).
3. **Proclamation 1183/2020 is the Federal Administrative Procedure Proclamation.** It requires a complaint-handling body, written and reasoned decisions, and an internal remedy before judicial review (A22).
4. **The receipt-code length conflicts with OWASP ASVS 5.0 §11.5.1** (128 bits). See ADR-0017. **Obssa decides (Q27).**
5. **SLA defaults are realigned to CPGRAMS:**
   - resolution within 21 *calendar* days
   - a mandatory interim reply before any extension
   - appeals decided within 30 days

   Two further changes come from the benchmarks: a transfer cap with a lead-office rule (to avoid Korea's "ping-pong" problem), and SLA pauses during declared shutdowns.
6. **MinIO is no longer a safe default.** It has been in maintenance mode since December 2025. Evidence storage uses a self-hosted S3 API instead: Ceph RGW if the host runs it, otherwise SeaweedFS.
7. **Telegram stays off at launch.** Its "limited mode" needs legal clearance and written client approval (ADR-0016).
8. **Hosting:** a Tier III facility in Addis, either Wingu WCX or Ethio telecom Telecloud (get quotes from both). DR goes to a second operator, with encrypted backups in Harar. DDoS scrubbing must be written into the contract, and we run our own Coraza WAF.
9. **AI is optional and must be easy to switch off.** On the ADR criteria, "no AI" scores highest. The brief requires AI assistance, so the MVP AI runs on CPU only and the system works fully with it switched off (ADR-0012).
10. **Reuse the team's Harari portals, carefully (added 2026-12-09).** Two working Laravel 13 + Filament 5 sites exist. We start a clean app and port named parts (ADR-0019). The portals also hold things the GMS must not inherit: IP capture in sessions, Cloudflare Turnstile, a hosted Sentry SDK, and machine translation. This decision moves the stack to one Laravel codebase serving two sites (ADR-0020): Blade for citizens (ADR-0021), Filament for staff (ADR-0022), built-in MFA instead of Keycloak (ADR-0023), plus a staging server (ADR-0024).
11. **Language tag bug found.** The Gate D prototype tags Harari as `hr`, which is Croatian. The real system uses `har` (ISO 639-3), as the portals already do (ADR-0021).

## Decisions needed at Gate 0

1. Approve the stack (ADR-0001…0024, without the superseded 0007, 0008 and 0010) or change any layer. Obssa approved the direction of ADR-0019…0024 on 2026-12-09.
2. **ADR-0017:** keep a 16-character receipt + PIN with a documented ASVS deviation, or move to 20 or 26 characters.
3. Accept the 11 **challenged priorities** in the feature matrix.
4. Send the LQ-01…LQ-21 list to the client's legal counsel, and start the long-lead applications: ECA registration, Fayda partner portal, SMS short code, and hosting quotes.
