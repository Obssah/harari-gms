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
| Q12a | Will the client accept **Telegram in limited mode only** (no filing, content-free notices, never for anonymous/confidential cases)? Will it ask the ECA (Ethiopian Communications Authority) for a view? | Cross-border transfer under PDPP. ADR-0016. | Telegram stays off until counsel clears it (LQ-03) and the President's Office approves in writing. | Telegram v1.1 | Open |
| Q13a | Who will **own the SMS short code and sender ID**? Can the same short code work on **both Ethio telecom and Safaricom Ethiopia**? | Owning the code decides who can change provider later. Two-way SMS needs a code issued in Ethiopia. | The President's Office owns it; the aggregator only runs it. | SMS filing (v1.1) | Open |
| Q13b | Is there a regional or federal **framework contract** for bulk SMS? Please share written prices per UCS-2 segment and per inbound (MO) message. | Budget. Ge'ez SMS bills at 67 characters per segment. | An in-country aggregator, procured through the normal tender. | SMS budget | Open |
| Q14a | Has the President's Office **registered on partner.fayda.et**? Who signs the relying-party agreement? Which claims and authentication methods will NIDP release? | Fayda lead time and data minimisation. We store only the pairwise `sub`, never the FIN. | v1.1; phone OTP covers the MVP. | Fayda login | Open |
| Q14b | Can we get **Fayda sandbox credentials** now, for testing with synthetic data only? | Unblocks the v1.1 integration spike. | Sandbox requested in Phase 1B. | Fayda spike | Open |
| Q14c | **Fayda number format:** is it 12 digits only, or is there also a 16-digit alias and a check digit? | Rules for redacting personal data. | 12 digits; the redaction regex also flags 16-digit runs near ID keywords. | PII redaction | Open |
| Q15a | Which **hosting provider** is preferred or mandated: Ethio telecom Telecloud, Wingu Africa, the MInT national data centre, or a Harari facility? Which procurement rules and INSA review apply? | ADR-0013. | Quotes from Wingu WCX and Telecloud. | Infrastructure, Phase 2 timeline | Open |
| Q15b | Does a **Harari regional server room** exist (power, cooling, connectivity) to hold an encrypted tertiary backup? | Disaster recovery outside Addis. | Yes, for offline encrypted backups only. | DR plan | Open |
| Q15c | Who provides **DDoS scrubbing**: Ethio telecom, INSA, or the host? Can we get INSA's **Gasha WAF** or an INSA assessment? | Cloudflare is banned, so large attacks must be absorbed upstream. | Required by the hosting contract. | Go-live | Open |
| Q19 | Does **Harari spelling distinguish** the Ge'ez letters that Amharic often treats as variants (ሀ/ሐ/ኀ, ሰ/ሠ, አ/ዐ, ጸ/ፀ)? | Search normalisation (ADR-0005) must not merge letters Harari keeps distinct. | No folding is applied to Harari text until a linguist confirms. | Search tuning | Open |
| Q20 | Besides Google Play, should the app be offered as a **direct APK download** from the official site for phones without Play Services? | ADR-0009; push notifications and updates for those users. | Google Play plus a signed APK on the official site; in-app polling instead of push. | Mobile release | Open |
| Q21 | Does the region run a **staff directory** (Active Directory/LDAP), and should staff sign in with it? | ADR-0023 (built-in staff sign-in; directory sign-in would trigger a new ADR: LDAP connection or Keycloak). | No; the GMS holds staff accounts itself, with required MFA. | Staff onboarding | Open |
| Q22 | Which **domain** will the GMS use (e.g. a `.gov.et` subdomain), and who controls DNS? | TLS, email SPF/DKIM/DMARC, eSignet redirect URIs. | A `.gov.et` subdomain with DNSSEC. | Go-live | Open |
| Q23 | Do **non-commercial (CC-BY-NC) AI model licences** (NLLB-200, SeamlessM4T, MMS, Tiny Aya, MasakhaNER) permit use by a regional government service? What licence covers the **Ethio-ASR weights**? | ADR-0012: picks the translation and speech-recognition models. | Only permissive licences (MADLAD-400, Omnilingual ASR) until counsel clears this. | AI v1.1 | ⚠ needs legal confirmation |
| Q24 | Is the President's Office **registered with the ECA as a data controller** under PDPP 1321/2024? (See LQ-04 and LQ-05.) | Legal prerequisite for go-live. | Registration is started in Phase 1A. | Go-live | ⚠ needs legal confirmation |
| Q25 | Should SLA and appeal timers **pause during declared internet or SMS shutdowns**? Who declares a shutdown? | Fairness to citizens and staff. Harar has had shutdowns before. | Yes; the grievance office head declares it, and the toggle is audited. | SLA engine | Open |
| Q26 | Will woreda and bureau staff reach the GMS over **WoredaNet or its successor**, or only over the public internet? | Staff keep working during public-internet shutdowns. | Public internet with VPN; WoredaNet if available. | Network design | Open |
| Q27 | **Receipt format (ADR-0017):** should the receipt stay at 16 characters plus PIN (≈80 bits) with a documented OWASP ASVS deviation, or grow to 20 or 26 characters? | ASVS 5.0 §11.5.1 asks for 128 bits; a longer code is harder for citizens to copy. | 16 characters plus PIN, with compensating controls. **Ramin decides at Gate 0.** | Screens A15/A16, security pack | **Answered 2026-12-09:** 16 characters + PIN, with a documented deviation (ADR-0017). |
| Q28 | Who staffs the **Harari translator queue** for incoming Harari text and voice notes, and with what turnaround? | No AI model supports Harari (ADR-0012). | 2 part-time translators; 2 business days, inside the SLA. | Harari intake | Open |
| Q29 | May the **source code** (no citizen data) be hosted on **GitHub** (a private repository), or must it sit in-country? | ADR-0018. | GitHub private repository; production deploys run only from an in-country runner. | — | Open |
| Q30 | Where should the **staging server** run: an in-country VM (preferred) or a VM abroad? Who pays for it? | ADR-0024. Staging holds synthetic data only, so abroad is allowed, but in-country rehearses production better. | A small in-country VM if available within 4 weeks of Gate 0; otherwise abroad, synthetic data only. | Phase 1B staging deploys | Open |
| Q31 | Does the client contract allow us to **reuse code** from the Harari ITA and President's Office portals in the GMS, and who owns the GMS code? | ADR-0019 ports named parts from both portals. | Yes: the same lead engineer owns both portals, and reused parts are listed with their source. ⚠ needs legal confirmation | Phase 1B ports | Open |
| Q33 | **Harari language details** for the client's translators: (a) Does Harari change a noun or verb for plurals (one/other, or more forms)? (b) Which Ethiopian month names are used in Harari? | Laravel and CLDR have no plural rule for `har`, so plurals would always show the first form. Month names also depend on it (`docs/02-design/i18n.md` §3.4, §6.1). Letter variants for search are Q19. | A26: plurals as in Amharic (one: 0 or 1); Amharic month names. | Harari launch quality | Open |
| Q34 | On the citizen site, do people expect times in **Ethiopian local hours** (counted from 06:00), Western 24-hour East Africa Time, or both? | Deadlines read in the wrong hour system are missed (`docs/02-design/i18n.md` §6.2). | A27: 24-hour East Africa Time, labelled "EAT"; Ethiopian hours not shown. | Citizen-site copy | Open |
| Q32 | When a citizen **withdraws** a case that alleges a serious wrong (e.g. corruption or abuse of office), may the office **continue on its own motion**? If so, who decides, and what does the citizen see? | Withdrawal is transition T19 in `02-design/domain-model.md`. Protecting the public interest can conflict with the citizen's wish, and a withdrawal may be forced by retaliation. | The case closes as `withdrawn`. A supervisor may open a **new staff-initiated case** on the same facts, without the citizen's identity or messages, and must record why. ⚠ needs legal confirmation | Withdrawal flow (T19) | Open |
| Q35 | **Conflict of interest:** how far up the line management does the exclusion go when a grievance names an official, and from which rank is an official "senior", so their cases go to the independent queue? Who handles that queue? | `02-design/domain-model.md` §5. Too narrow leaks cases to the official's allies; too wide leaves offices unable to handle their own cases. | The named official and their direct supervisor are excluded. Office-head rank and above goes to an independent unit in the President's Office. ⚠ client policy | Exclusion rules, RLS (#12), staff console (#16) | Open |
| Q36 | **Case-handling periods** (`docs/02-design/sla-escalation.md` §1): (a) how many transfers before the Grievance Office fixes the lead office; (b) how long a citizen has to answer a request for information; (c) the rating window after a decision; (d) how long after closure a case may be reopened to correct an error; (e) the first-response target; (f) how many deadline extensions, approved by whom; (g) do regional offices work on Saturday; (h) are there Harari regional public holidays besides the federal ones? | Fair, predictable deadlines for citizens and staff; the holiday calendar drives working-day clocks. | A28. | SLA engine config | Open |

## Questions for the client's legal counsel (LQ-01 … LQ-21)

All are **⚠ needs legal confirmation**. Each one is set out in full, with its working assumption, in [`01-research/legal-and-standards.md` §E](01-research/legal-and-standards.md). In brief:

| # | Topic | Blocks |
|---|---|---|
| LQ-01 | Official Negarit Gazeta text of PDPP 1321/2024, plus the ECA directives under it | Every PDPP-derived requirement |
| LQ-02 | Scope of data localisation: does it cover backups, logs and DR copies? | Hosting/DR (ADR-0013) |
| LQ-03 | Is a Telegram bot a cross-border transfer? What authorisation would it need? | ADR-0016 |
| LQ-04 | Who is the controller, and who is the named DPO? | Registration, DPIA |
| LQ-05 | ECA registration for a regional body: process and timeline | Go-live |
| LQ-06 | Lawful basis per purpose; legal instrument for the grievance mandate | Consent and notice text |
| LQ-07 | Must data subjects be notified of a breach within 72 h? | Breach runbook |
| LQ-08 | When is a DPIA mandatory, and in what format? | Go-live gate |
| LQ-09 | Penalties for the institution and for individual staff | Training, risk register |
| LQ-10 | Regional administrative procedure law; appeal window and appellate body | Appeal flow (Q10) |
| LQ-11 | Is the GMS a "service provider" that must keep traffic data under 958/2016? | No-IP-logging design |
| LQ-12 | Legal orders that can compel disclosure of a confidential filer's identity | Unseal workflow |
| LQ-13 | Whistleblower protection the GMS can truthfully promise beyond 699/2010 | Rights page copy |
| LQ-14 | How the 2026 access-to-information law treats grievance records | Transparency, redaction |
| LQ-15 | Nearest Ombudsman office; referral arrangements | Referrals, closure letters |
| LQ-16 | Statutory retention periods and legal hold | Retention (Q11) |
| LQ-17 | Fayda use: relying-party approval, FIN storage | Fayda (Q14) |
| LQ-18 | INSA approval or audit; critical-infrastructure designation | Hosting (Q15a) |
| LQ-19 | Legal validity of electronic notices and letters (1205/2020) | Letter generator |
| LQ-20 | Are civil servants' own grievances in scope? | Scope |
| LQ-21 | Criminal allegations, political opinion and religion as sensitive data | Data classification |
