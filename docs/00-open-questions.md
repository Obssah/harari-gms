# Open questions for the client

Running log. Each question has an owner, the assumption we use until it is answered (see `00-assumptions.md`), and what it blocks. **We never block on a question.**

| # | Question | Why it matters | Working assumption | Blocks | Status |
|---|---|---|---|---|---|
| Q01 | Please share the original PDF brief. It was not attached to this session. | Section 2 of the agent prompt is our only summary of it. | Section 2 is complete and accurate. | Cross-check of the baseline | Open |
| Q02 | **Emblem:** can the GMS use the regional emblem? Can you supply the official vector (SVG/AI/EPS) and any usage rules? | The emblem in the prototype is our modernised redraw of a reference image. It is a placeholder. | Redraw used for design review only. Not published. | Go-live branding | Open |
| Q03 | Who are the **Harari (ጌይ ሲናን) translators**, and what turnaround can they give? | Harari is an official language. All Harari UI text must come from native speakers. | The translator kit (`docs/13-ux-design/translations/`) goes to the client's translators. Until then the UI falls back to Amharic. | Harari launch quality | Open |
| Q04 | Who validates the **Afaan Oromoo and Amharic** text? | Our drafts need native review. | The client's communications office reviews them. | Language QA | Open |
| Q05 | What is the exact **mandate and name** of the office that will run the GMS? For example, the Public Grievance Hearing Office under the President. | Drives routing, letterhead and the appellate path. | A grievance office reporting to the President's Office. | Workflow, letters | Open |
| Q06 | What is the official list of **woredas and kebeles** (urban and rural), with names in all four languages? | Geography picker, heat-map, routing rules. | 9 woredas: 6 urban, 3 rural. Synthetic kebeles. | Seed data | Open |
| Q07 | What is the list of **regional bureaus/offices** and their units, plus which officials will be system users? | Org directory and conflict-of-interest auto-exclusion. | Synthetic directory. | Routing, COI | Open |
| Q08 | What are the **SLA targets** per category, for acknowledgement, first response and resolution? | Escalation ladder and dashboards. | 21 business days standard (CPGRAMS benchmark), 5 urgent, 15 appeal. | SLA engine config | Open |
| Q09 | What are the **hotline and emergency numbers** to display, including any regional numbers? | Shown on every citizen page. | Police 991, ambulance 907, fire 939, marked "to be confirmed". | Go-live | Open |
| Q10 | How long is the **appeal window**, and who is the **appellate officer**? | Appeal flow A22 / C10. | 30 days. A senior officer outside the original office. | Appeal workflow | Open |
| Q11 | What are the **retention periods** per case type, and the legal-hold rules? | DPIA and deletion jobs. | 5 years after closure (TBC). | Retention config | ⚠ needs legal confirmation |
| Q12 | **Telegram:** may we use it, given that its servers are outside Ethiopia? | Data-localisation under PDPP 1321/2024. | Feature-flagged. Needs an ADR and DPIA entry before enabling. | Telegram channel | Open |
| Q13 | Which **SMS aggregator and short code** should we use, covering both Ethio telecom and Safaricom? | SMS channel and OTP. | In-country aggregator, sandbox first. | SMS channel | Open |
| Q14 | **Fayda eSignet:** has relying-party onboarding started? Who is the contact? | Lead time for identity verification. | v1.1. Phone OTP covers the MVP. | Fayda login | Open |
| Q15 | Where will the system be **hosted in-country**, and which DDoS/WAF service will protect it? | Infrastructure ADRs. | Government data centre or local cloud (Phase 0 research). | Infra design | Open |
| Q16 | Should the **staff console** be fully translated into all four languages at launch, or Amharic + English first? | Translation volume. | Every console string is a translation key. Amharic + English first. | Staff console i18n | Open |
| Q17 | Is the **Somali** language needed at launch? | Feature flag. | Off (Later). | — | Open |
| Q18 | Should staff names be shown to citizens in messages, or only roles? | Staff safety vs transparency. | Role only ("Case officer"), configurable. | Messaging UI | Open |
