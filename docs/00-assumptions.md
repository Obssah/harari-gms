# Assumptions

Safest reasonable assumptions, made so work never blocks. Each one links to an open question where the client can confirm or correct it.

| # | Assumption | Basis | Linked question |
|---|---|---|---|
| A01 | Section 2 of the agent prompt fully represents the PDF brief. | The PDF was not supplied in this session. | Q01 |
| A02 | **UI/UX design comes first (new Gate D)**, before Phase 0 research. Ramin requested this on 26 Nov 2026. | Lead engineer's instruction. | — |
| A03 | The prototype is a **design artefact**, not production code. It is plain HTML/CSS/JS with no build step, so reviewers can open it from a folder. | Prompt rule: no production code before Gate 1B. | — |
| A04 | The emblem is a **modernised redraw** of the official emblem image supplied by Ramin (~90% faithful), with styling cues from the "Harar – The Living Museum" mark. It stays a placeholder until the client supplies the official vector. | Ramin's instruction. Network access to online sources was blocked in this session. | Q02 |
| A05 | **Harari text is never machine-invented.** Untranslated Harari keys fall back to Amharic (same Ge'ez script, widely read in Harar), then to English. | Avoids publishing incorrect official-language text. | Q03 |
| A06 | Afaan Oromoo and Amharic strings in the prototype are drafts awaiting native review. | — | Q04 |
| A07 | Staff and admin console screens are shown in English for review. In the build, every console label is a translation key. | Review speed. | Q16 |
| A08 | Woreda names are synthetic but plausible (Amir-Nur, Abadir, Shenkor, Jin'Eala, Aboker, Hakim, Sofi, Erer, Dire-Teyara). | To be replaced by the official list. | Q06 |
| A09 | SLA defaults: resolution in **21 calendar days** (the CPGRAMS maximum), 5 calendar days if urgent, appeal decided in 30 days (CPGRAMS), acknowledgement within 3 working days (PHSO). Holidays count only for working-day clocks. An interim reply with reason and new date is mandatory before any extension. *Changed at Phase 0: Gate D used 21 **business** days, which is longer than the benchmark.* | `docs/01-research/benchmark-report.md` §2.1, §2.8; pending local targets. | Q08 |
| A10 | Receipt code: 16 characters of Crockford base32 (~80 bits), shown as 4 × 4 groups. The citizen chooses a PIN or passphrase. **Confirmed at Gate 0 (2026-12-09):** OWASP ASVS 5.0 §11.5.1 asks for 128 bits, so ADR-0017 records a documented deviation with six compensating controls. | Fixes the guessable `#GRV-2026-8941` format in the brief. | Q27 |
| A11 | **USSD is out of scope.** No USSD screen, flow or setting is designed. | Prompt §4.1 and Ramin's reminder. | — |
| A12 | All data in the prototype is synthetic. No real names, phone numbers or cases are used. | Prompt rule 7. | — |
| A13 | The Ethiopian calendar is the default display; storage is UTC ISO-8601. Times are shown in East Africa Time (UTC+3). | Prompt §3.2. | — |
| A14 | Fonts are self-hosted (Noto Sans Ethiopic, Noto Sans) with no Google Fonts calls. | Privacy by default, low bandwidth. | — |
| A15 | ~~Work is saved in a local git repository until a GitHub remote is named.~~ **Closed 2026-12-09:** the repository is `github.com/Obssah/harari-gms`. | Obssa created it. | Q29 |
| A16 | PHP/Laravel, JavaScript/TypeScript and PostgreSQL developers are easier to hire and hand over to in Ethiopia than Dart/Flutter, Java or Ceph specialists. | Judgement. No reliable Ethiopian labour-market data was found. Used for criterion C7 in the ADRs. | — |
| A17 | Volume: up to about 30,000 grievances a year at launch, with peaks 5× the daily average. Fewer than 200k cases in the first five years. | Order-of-magnitude estimate for a region of a few hundred thousand people (exact population not verified). Sizes the database, search and AI capacity. | Q08 |
| A18 | DR targets: RPO ≤ 15 minutes, RTO ≤ 4 hours. | Usual for a citizen-facing government service. | Q15a |
| A19 | **Harari text is never machine-translated or machine-transcribed** in the MVP or v1.1. It goes to a human translator queue. Language is taken from the citizen's choice, never auto-detected. | No ASR, MT or language-ID model supports Harari (`docs/01-research/language-ai.md`). | Q28 |
| A20 | The **strictest reading of data localisation** applies: all personal data, backups, logs and DR copies stay in Ethiopia, and keys are held locally. | PDPP scope is unclear (⚠ LQ-02). | LQ-02 |
| A21 | The whole system is built to **OWASP ASVS 5.0 Level 2**. Level 3 applies to: identity protection, evidence, staff access, audit logs, and retention and keys. | `docs/01-research/legal-and-standards.md` §C3. | — |
| A22 | Proclamation 1183/2020 (Federal Administrative Procedure) applies by analogy: written, reasoned decisions; an internal remedy before judicial review. | Confirmed as the Administrative Procedure Proclamation. Its application to a regional body is ⚠ LQ-10. | LQ-10 |
| A23 | Staging (ADR-0024) may run outside Ethiopia **only** while it holds synthetic data. Real data never reaches staging, wherever it runs. | Rule 5 of the brief concerns citizen data; synthetic data is not personal data. | Q30 |
| A24 | Code from the two Harari portals may be reused in the GMS, with each ported file listed with its source (ADR-0019). | The same lead engineer built both portals. ⚠ needs legal confirmation | Q31 |
| A25 | Staff reach the staff site (ADR-0020) over office networks or a VPN, not the open internet. | Reduces exposure of break-glass powers. | Q26 |
| A26 | Harari plurals follow the Amharic rule (one: 0 or 1; other); Harari uses the Amharic Ethiopian month names. | Harari shares the Ge'ez script with Amharic; no published plural data for Harari (`docs/02-design/i18n.md`). | Q33 |
| A27 | Times are shown as 24-hour East Africa Time (UTC+3), labelled "EAT", never in Ethiopian local hours. | Deadlines must not be misread (`docs/02-design/i18n.md` §6.2). | Q34 |
| A28 | Case-handling defaults: at most 2 transfers, then the Grievance Office supervisor fixes the lead office; information requests close after 14 days with reminders (28 days with no contact channel); rating window 14 days; reopen within 90 days; first response within 3 working days (1 if urgent); at most 2 extensions of up to 21 days (supervisor, then office head); working days are Monday to Friday minus the federal holidays. | Benchmarks (CPGRAMS, PHSO) and the domain model's transfer and no-reply rules (`docs/02-design/sla-escalation.md`). | Q36 |
| A29 | Discreet-mode notices come from "Harari Service"; no SMS is sent between 21:00 and 07:00 local time except OTP codes; letters for paper filers are printed for collection at the office where they filed, not posted. | Filer safety and the content-free rule (`docs/02-design/notifications.md`). | Q37 |
