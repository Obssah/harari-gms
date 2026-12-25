# Data protection impact assessment (draft)

**Phase 1A · Lane 1 (`obssa`) · issue #14 · Status: DRAFT for counsel and the DPO.**

This is the DPIA for the Harari Regional Grievance Management System under the **Personal Data Protection Proclamation No. 1321/2024 (PDPP)**.
- **Nothing here is legal advice.** Every PDPP point comes from the secondary sources in [legal and standards](../01-research/legal-and-standards.md) §A, because the Negarit Gazeta text has not been seen (LQ-01).
- **Points that depend on an unanswered legal question are marked ⚠ needs legal confirmation**, with the LQ number. No article numbers are given except those the research verified (Art. 2(1), 2(2), 2(5)).
- **It is updated** as the LQ answers arrive, before each new channel or AI capability is switched on (LEG-07), and before go-live.

It builds on:
- the [domain model](domain-model.md) (identity modes, exclusion)
- the [data model](data-model.md) (protection classes, retention, no-IP rule)
- the [architecture](architecture.md) (where data flows, which process holds what)
- the [threat model](threat-model.md) (threats and controls)
- the [notification design](notifications.md) and the [SLA design](sla-escalation.md)

## 0. Sign-off

| Role | Name | Decision | Date |
|---|---|---|---|
| Controller (⚠ LQ-04: the President's Office is assumed) | — | — | — |
| Data protection officer (LEG-02) | — | — | — |
| Legal counsel | — | — | — |
| Lead engineer (author) | Obssa | Draft submitted | 2026-12-09 |

## 1. Why a DPIA is needed
- **Reported rule.** Secondary sources report that the PDPP requires a DPIA before high-risk processing, especially of sensitive data, with prior consultation of the Authority where high risk remains (research §A, "DPIA") ⚠ needs legal confirmation (LQ-08).
- **The GMS meets every usual high-risk test:**
  - it processes **sensitive data**: ethnic origin and health appear in complaints (PDPP Art. 2(5), as verified)
  - it processes **whistleblower identities**, which the GMS protects as high-sensitivity by policy (LEG-06)
  - it processes allegations against named officials
  - it serves a whole region
- **Outcome so far:** residual risk is **medium** after the measures in §8. Two items could keep it high, so **prior consultation with the ECA is recommended** for the whistleblower channel unless counsel advises otherwise (LQ-08):
  - the staff second factor (§8 R5)
  - host access to memory (§8 R9)

## 2. The processing

### 2.1 Who is responsible

| Role | Who | Basis |
|---|---|---|
| **Controller** | The Harari Regional President's Office ⚠ LQ-04 | LEG-01 |
| **DPO** | To be named before go-live | LEG-02; PDPP DPO rule for government bodies (verified) |
| **Processors** | The hosting provider (Q15); SMS aggregators (Q13); the support and development team | LEG-01, LEG-31; each needs a written processing agreement |
| **Not processors** (they receive no personal data): GitHub (code only, ADR-0018). **Independent controllers:** Fayda (NIDP) for identity assertions; Google (FCM), which receives device tokens and content-free signals (§6) | | |

**Registration:** the controller and processors register with the ECA before processing starts (LEG-03) ⚠ LQ-05.

### 2.2 Purposes and lawful basis

| # | Purpose | Lawful basis (⚠ LQ-06 for all rows) | Notes |
|---|---|---|---|
| PU1 | Receiving, investigating and deciding grievances | The public-authority mandate of the grievance office | The core purpose |
| PU2 | Communicating with filers about their case | Public-authority mandate | Content-free external notices (§6) |
| PU3 | Protecting filers: confidentiality, the exclusion of reported officials, retaliation check-ins (v1.1) | Public-authority mandate | — |
| PU4 | Appeals and reopening | Public-authority mandate | — |
| PU5 | Accountability: audit log, SLA reporting, escalation | Public-authority mandate; legal obligation for security | — |
| PU6 | Aggregate statistics and open data | Public-authority mandate | k ≥ 5, no free text (§5.3) |
| PU7 | **Optional** extras: Fayda verification, SMS or email notices, a receipt copy by SMS, disaggregation questions, satisfaction rating | **Consent** (LEG-04, LEG-24) | Each can be refused without losing the service |
| PU8 | Security and abuse prevention | Legitimate interest or legal obligation ⚠ | No citizen IP is stored (§4.4) |
| PU9 | Staff account management | Employment relationship ⚠ | Staff IPs at sign-in are logged (ADR-0023) |

**Sensitive data** in free text, such as ethnic origin or health, is processed under PU1. One source reports a basis for "the lawful and non-commercial interest of a public organisation" ⚠ needs legal confirmation (LQ-06, LQ-21).

### 2.3 Data subjects

| # | Who | How they appear |
|---|---|---|
| DS1 | **Filers**: anonymous, confidential or identified | Case text, receipt, account, vault |
| DS2 | **Represented people** (a representative files for them) | Vault (always sealed) |
| DS3 | **Reported officials** | `case_parties` and the case text |
| DS4 | **Third parties** named in the text: witnesses, family, neighbours | Case text and evidence only |
| DS5 | **Staff**: officers, supervisors, admins, translators, the DPO | Accounts, audit log |
| DS6 | **Kebele and woreda staff** doing assisted filing | Accounts, "filed on behalf of" |

## 3. Data inventory
Protection classes are from data model §4. **P1** is disk encryption + roles + RLS; **P2** field encryption; **P3** the vault (name); **P3c** the vault contact.

| Data | Subjects | Collected in mode | Class | Stored in | Who can read | Retention (§5) |
|---|---|---|---|---|---|---|
| Case description, answers, category, woreda, kebele, incident date | DS1, DS3, DS4 | All | P1 | `cases` | Assigned staff under exclusion and RLS | Case period |
| Map pin | DS1 | **Identified only** (CHECK) | P1 | `cases.map_point` | As above | Case period |
| Messages and internal notes | DS1, DS3, DS4, DS5 | All | P1 | `messaging`, `cases` | As above; notes never to citizens | Case period |
| Evidence files (originals and safe copies) | DS1, DS3, DS4 | All | Envelope-encrypted | Object store | As above; originals by audited download | Case period |
| Receipt hash, PIN hash | DS1 | Anonymous, confidential | HMAC, Argon2id | `identity.receipts` | No person; used by `citizen.*` only | Case period |
| **Name** of a confidential filer, represented person | DS1, DS2 | Confidential, representative | **P3** | `identity.vault_entries` | Nobody, except through a dual-approved unseal | Case period |
| **Contact** of a confidential filer | DS1 | Confidential, if given | **P3c** | `identity.vault_contacts` | The notification sender only | **90 days after the last closure** (§5) |
| Name, phone, Fayda pairwise `sub` of an identified filer | DS1 | Identified | P2 | `identity.citizen_accounts` | Assigned staff (name and phone through a reveal action); never excluded staff | Account period |
| Device push token, last-seen **day** | DS1 | App users | P2 | `messaging.devices` | The sender | 180 days inactive |
| Notice outbox rows, delivery attempts | DS1, DS5 | Where notices are chosen | P1, no content | `messaging` | The GMS team | 90 days |
| Disaggregation answers (gender, age band, disability) | DS1 | **Optional**, v1.1, never anonymous | P1 | `analytics` only (§4.3) | Nobody per case; aggregates only | Facts period |
| Satisfaction rating | DS1 | All | P1 | `cases.ratings` | Assigned staff, aggregates | Case period |
| Staff identity, roles, TOTP secret | DS5, DS6 | — | P1, P2 | `access` | Admins | Employment + 2 years |
| Audit events (staff IP at sign-in and step-up) | DS5; DS1 only as "citizen" with no identity | — | P1, hash-chained | `audit.events` | Auditors, the DPO | Audit period |
| App, edge and key-manager logs | DS5; never citizen IPs | — | Scrubbed | Loki (in-country) | The GMS team | 14 days to 1 year (threat model §9) |
| Backups of all of the above | All | — | age-encrypted | DR site, offline in Harar | Custodians (Q40) | §5.2 |
| The sender's number of a text to the short code (v1.1, ADR-0036) | DS1 | Filing, `STATUS`, `STOP` and `CALL` by text | Keyed hash in the counters and the stop list; **P3c** as the confidential contact of a case filed by text; sealed under `contact-kek` in a queued reply, under `callback-kek` in a call-back request | Cache (counters), `messaging.sms_stops`, `messaging.sms_replies`, `identity.vault_contacts`, `intake.call_backs` | The sender; a regional intake clerk for a call-back, each showing audited | Counters 24 hours; a reply's sealed number until sent or given up (at most an hour); a call-back's until closed or 14 days; the stop-list hash with no end date (Q291); the contact as above |

**Never collected:**
- citizen IP addresses or user agents
- device fingerprints
- biometrics
- the Fayda FIN (unless counsel requires it, LEG-25 ⚠ LQ-17)
- precise location for anonymous or confidential filers
- ethnicity or religion as form fields
- contacts from the phone's address book

## 4. Necessity and proportionality

### 4.1 Minimisation per identity mode
- **Anonymous:** nothing about the person. The receipt and PIN are the only link. Free text and evidence can still identify a filer, so:
  - the filing form warns about this
  - image metadata is stripped
  - the redaction preview exists (ADR-0011, ADR-0012)
- **Confidential:**
  - the name, and optionally a contact, are sealed in the vault
  - staff work the case without them
  - the contact is used only to send content-free notices
  - the name is used only after a dual-approved unseal (domain model §4.2)
- **Identified:** a phone number or a Fayda sign-in, plus the name. The citizen chooses this mode; it is never required.
- **Moving between modes** is one-way, towards more identity, and only by the citizen (domain model §4.1).

### 4.2 Fayda (v1.1; LEG-24, LEG-25)
- **Optional**, only for identified filing, after a consent screen. Never offered for anonymous or confidential filing.
- **Claims requested:**
  - `sub`, which is pairwise per relying party, so it cannot be used to link a person across services
  - `name`, only if the citizen ticks "use my verified name"
- **Stored:** the `sub`, encrypted with a blind index (data model §3.2), and the name, if chosen.
- **Not stored:** the FIN, biometrics, photo, date of birth, address or ID tokens.
- ⚠ needs legal confirmation (LQ-17): whether relying-party approval is needed, and whether any other attribute must be kept.

### 4.3 Disaggregation questions (FM-087, v1.1)
- Gender, age band and disability are asked **after** filing. Each is optional, with "prefer not to say", and **never** asked of anonymous filers, where they could identify the person (FM-087).
- **Ethnicity and religion are not asked.** They are sensitive (Art. 2(5) for ethnic origin, LEG-06 by policy), and the benefit does not justify the risk.
- **The answers are written only to `analytics`**, keyed by `case_id_hash`, and never to the case record. Case handlers cannot see them, so they cannot influence the handling. This needs a small data model change (§11).
- **Output** is aggregates only, with k ≥ 5 (data model §3.8). Disability counts as health data (Art. 2(5)), so its aggregates are published only at region level.

### 4.4 No IP addresses for citizens
- Citizens' IP addresses and user agents are never stored, at any layer (ADR-0015, data model §10, architecture §4.1 rule 8).
- Rate limiting uses counters at the edge, which are never stored with a case.
- ⚠ needs legal confirmation (LQ-11): whether Proclamation 958/2016 makes the GMS a "service provider" with a duty to keep traffic data. If it does, network logs must be kept **apart** from case data, with no link from an address to an anonymous case (LEG-22). That would need a new ADR.

### 4.5 AI (ADR-0012)
- Suggestions only (routing, duplicates, spam, redaction preview); a named officer always decides (LEG-14).
- Models run on GMS servers, with no internet. No case text leaves the GMS for AI.
- No machine processing of Harari text (A19).
- Each capability has a kill switch. A new capability needs a DPIA update before it is switched on (LEG-07).

## 5. Retention
Every period below is a **working value** ⚠ needs legal confirmation (LQ-16, Q11). The deletion job, crypto-shredding and legal hold are in data model §9.

### 5.1 Schedule

| Data | Working period | Then | Why this length |
|---|---|---|---|
| Case content, evidence, messages, notes, receipts, vault name | **5 years after closure** (Q11) | Crypto-shred and delete; tombstone kept | Appeals, reopening (90 days), audits and repeat-pattern analysis; Q11 assumption |
| **Vault contact** of a confidential filer | **90 days after the last closure** (an appeal or reopening moves the case out of `closed`, and the clock starts again when it closes again) | Delete and destroy its data key | Notices are no longer needed after the reopen period (SLA design §1.2). Earlier deletion means fewer people at risk |
| Citizen account (identified) | 2 years after the last of its cases closes, or on request | Delete; cases keep only "identified filer" | Re-use for new filings |
| Device tokens | 180 days with no activity | Delete | — |
| Notice outbox and delivery attempts | 90 days | Delete | Notifications design §7.5 |
| Tombstone (reference, category, office, month, closure reason) | 10 years | Delete | Statistics and record of existence ⚠ archives rules |
| Audit events | 10 years | Delete by partition | They hold no citizen identity or text (data model §8) ⚠ LQ-16 |
| `analytics` facts | 10 years | Delete | No identity; month-level dates |
| Staff accounts | Employment + 2 years | Delete; audit events keep the staff id | — |
| App and edge logs | 14–90 days | Delete | Threat model §9 |
| Key-manager audit, bastion logs | 1 year | Delete | Threat model §9 |
| Drafts on the citizen's device | Until submitted or deleted | Cleared | ADR-0021 |
| Staff alerts (`staff.alert` counts) and a disabled person's alert choice with its phone number | 90 days after the alert was queued; 90 days after the account was disabled | Delete | Notifications design §6; Q71 |
| Texts to the short code (v1.1, ADR-0036): the per-number counters and the message ids that refuse a replay | 24 hours | Expire | ADR-0036 points 2 and 6; the words of a text are never kept, only a filing's complaint as the case description |
| A reply by text: its sealed number and detail (receipt and PIN of a filing) | Until sent, or given up after an hour | Wipe the sealed fields; the row keeps the kind and the dates | Q288, Q292 |
| A call-back request by text (`CALL`) | Until a clerk closes it, or 14 days | Wipe the sealed number; the row keeps the dates and the outcome | Q293 |
| The stop list (a keyed hash of each number that sent `STOP`) | No end date, as an opt-out list | — | Q291 |

### 5.2 Backups (LQ-02)
- **What and where:** daily backups kept 35 days, and monthly backups kept 6 months. They are encrypted with the offline `backup` key (threat model §7) and held only in Ethiopia (DR site and Harar).
- **Deleted data survives in backups** for up to **6 months** after the deletion job.
- **A restore re-runs the deletion job** before the system goes live again, so a restore never brings deleted data back into use.
- ⚠ needs legal confirmation (LQ-02, LQ-16): whether backups count for localisation and for the deletion duty.

## 6. Recipients and transfers

| Recipient | What it receives | In Ethiopia? | Measure |
|---|---|---|---|
| Hosting provider (processor) | Encrypted disks, encrypted objects and backups | Yes (ADR-0013) | Processing agreement; client-held keys (H4); no layer-7 logging (H3) |
| SMS aggregators (processors) | Phone number + content-free template or OTP | Yes, required (LEG-31) ⚠ Q13 | Processing agreement; no case content; discreet sender |
| **Google FCM** (independent controller) | Device token + `{"t":"sync"}` | **No** | Content-free. ⚠ It is still a cross-border transfer of a device identifier and the fact that a notice was sent (LEG-12, LQ-03 by analogy). **Measure:** FCM only after the citizen consents at app set-up; ntfy (in-country) or polling as the alternative (notifications design §2) |
| Citizens' own mail providers | Their address + a content-free template | Often not | The citizen chooses email. The message carries no case content |
| Fayda (NIDP) | An OIDC request | Yes | Optional; minimum claims (§4.2) |
| Other bureaus on referral | Only what the case needs | Yes | Need-to-know exchange between government bodies ⚠ (research §A "Scope"); never the vault |
| SMS aggregator, **inbound** (processor; v1.1, ADR-0036) | The sender's number and the text: a complaint, a receipt and PIN in `STATUS`, `STOP` or `CALL`; the replies, which carry a filing's receipt and PIN | Yes, required (LEG-31) ⚠ Q13, Q281 | `channel.sms_inbound` stays off until the processing agreement covers this content, keeps it in Ethiopia and deletes it within 24 hours of delivery (ADR-0036 point 7) ⚠ needs legal confirmation (Q281) |
| Police and courts | Only on a legal order checked by counsel, by a two-person workflow | Yes | LEG-21, LEG-41 ⚠ LQ-12 |
| The public | Aggregates, k ≥ 5; "You said, we did" summaries without personal data | — | LEG-26 ⚠ LQ-14 |
| GitHub | Code and synthetic test data only | No | No personal data ever (ADR-0018) |
| Telegram | Nothing at launch, nothing in v1.1 | — | Off (ADR-0016); no bot in v1.1 (ADR-0037). Any later bot needs its own DPIA entry first |

- **Result (2026-12-12, #329): the public statistics.** The public reads counts and shares by complete month for the region, each woreda, each top-level category or each channel, from the de-identified case facts (screen A28; `database/README.md`, "Public statistics"; Q125). Counts under 5 are hidden, zero included, with one more hidden where a single hidden count could be worked out. A share is shown only when at least 5 cases have the attribute and at least 5 do not, so it never says that every one of a few filers appealed. "You said, we did" summaries come later, after approval ⚠ LQ-14.
- **Result (2026-12-12, #331): "You said, we did".** One story per corrective action that was done: what people raised and what changed, in English, up to 500 characters each (screen A28; `database/README.md`, "You said, we did"; Q126). The office drafts it. A DPO who did not draft it checks it for personal data and publishes it. The database refuses any text with a phone or ID number (7 digits or more in a row) or an email address. A published text never changes; the story can only be withdrawn, with a reason. The number of grievances the action answered shows only from 5 ⚠ LQ-14.
- **Result (2026-12-12, #333): open-data releases.** Each complete month of the public statistics is frozen once, the first night its facts are complete, and published as JSON and CSV (screen A28; `database/README.md`, "Open-data releases"; Q127). A release holds exactly what the statistics page showed that night, with the same k = 5 rules and English names, so it adds nothing a reader could not already see; it only stops the numbers moving. A release never changes, so a correction after release would need a new, separate release ⚠ LQ-14.

## 7. Data subjects' rights (LEG-13) ⚠ LQ-01 for the scope and deadlines of each right

| Right | Anonymous and confidential filers | Identified filers | Reported officials (DS3) | Staff |
|---|---|---|---|---|
| Information | Privacy notice on every channel and language (LEG-15), SMS-length version + link | Same | A general notice on the transparency page; no notice per case while the case is open, because it would endanger the filer ⚠ | Staff privacy notice |
| Access | Receipt + PIN shows the case, the messages and the stage. A request for more goes through the DPO queue (M12) | The account view + the DPO queue | Not to the case while it is open; after closure, only what does not identify the filer ⚠ needs legal confirmation (LQ-14) | Own data and own audit events |
| Rectification | By message on the case | Account and message | By the officer, through the case process | Admin |
| Erasure | Withdrawing a case does not erase it (an audit trail is needed). Erasure is by the retention schedule, or earlier on request where no investigation or hold applies | Account deletion; cases follow the schedule | Not while the case or a legal hold is open | After employment + 2 years |
| Restriction, objection | Through the DPO queue | Same | Same | Same |
| Portability | Download of the citizen's own submissions and letters | Same | — | — |
| No solely automated decisions | None are made (§4.5) | Same | Same | — |

The DPO queue (FM-068) records each request, its deadline and its outcome. An anonymous filer proves control with the receipt and PIN; the GMS never asks them for identity to exercise a right.

- **Result (2026-12-12, #319): the DPO queue.** Built in Phase 1B: `database/README.md`, "Data-subject requests". Each request is due 30 days after receipt ⚠ LQ-01, may be extended once by 30 days, and erasure of a case under a legal hold is never fulfilled (Q120).
- **Result (2026-12-12, #325): the filer's own request.** A filer asks for their rights on the citizen site with the receipt and PIN, never their identity (screen A27b; `database/README.md`, "Data-rights requests from the citizen site"; Q123). The filer sees when a reply is due and the outcome; the DPO's note goes to them through the case messages.

## 8. Risks to people, and measures
Likelihood (L) and severity (S) are rated 1–3. Residual is after the measures. The threat IDs are in the [threat model](threat-model.md).

| # | Risk to data subjects | Before (L×S) | Measures | Residual |
|---|---|---|---|---|
| R1 | **A filer is identified and suffers retaliation** (DS1) | 3×3 | Anonymous mode; vault; dual-approved unseal; exclusion of the reported official and their supervisor in three layers; no IPs; content-free notices; metadata stripping; independent queue for senior officials (TM-1.1, TM-5.1, TM-6.2, TM-8.1, §6.4) | **Medium** (2×3): text and evidence can still identify the filer |
| R2 | **A shared phone reveals that someone complained** (DS1) | 2×3 | Discreet mode; content-free notices; app lock; no lock-screen previews (TM-8.1, TM-9.1) | Low–medium |
| R3 | **A reported official reads the case** (DS1, DS3) | 3×3 | Exclusion: query scope + policy + RLS; Filament features checked one by one; audit of every view (TM-5.1, TM-5.2, threat model §6.3) | Low (1×3) |
| R4 | **Mass leak** from a breach of the public site or the database | 2×3 | Separate sites and roles; `citizen.*` functions only; vault and contacts under keys the public site cannot unwrap; disk and backup encryption (TM-2.1, architecture §7) | Medium (1×3) |
| R5 | **Staff account takeover** | 2×3 | VPN-only staff site, TOTP, step-up, lockout; hardware keys proposed for privileged roles (TM-4.1, TM-4.2, DEV-2, Q38) | Medium until Q38 is decided |
| R6 | **Unfair treatment of a reported official** (DS3): a false accusation, or a decision without a hearing | 2×2 | A reasoned decision with an appeal (LEG-18); the official answers through the case process; spam queue; nothing decided by AI (LEG-14) | Low |
| R7 | **Third parties named in the text** (DS4) | 2×2 | Same access rules as the case; redaction before any disclosure (LEG-26) | Low |
| R8 | **Data kept too long** | 2×2 | Retention classes, deletion job, crypto-shredding, early deletion of contacts (§5) | Low once LQ-16 is answered |
| R9 | **The host or a processor reads data** | 2×3 | Client-held keys; app-level encryption; no layer-7 logging; processing agreements. Memory is not protected (V11.7.1 gap) | Medium (1×3) |
| R10 | **Unlawful disclosure under pressure** | 1×3 | Two-person disclosure workflow; legal order checked by counsel; audit (TM-10.5) ⚠ LQ-12 | Medium (1×3) |
| R11 | **Cross-border transfer without a basis** (FCM, foreign mail) | 2×2 | Content-free; consent for FCM; ntfy alternative; Telegram off | Low ⚠ LQ-03 |
| R12 | **Discrimination in AI suggestions** (language bias) | 2×2 | Suggestions only; acceptance and bias monitoring by language (D15); no Harari machine processing | Low |
| R13 | **A data subject cannot exercise rights** (anonymous) | 2×2 | Receipt + PIN as proof of control; DPO queue | Low |
| R14 | **Loss of the service during unrest** (DS1 cannot complain) | 2×2 | SMS, paper and walk-in channels; clock pauses (architecture §10) | Medium (external) |
| R15 | **A complaint by text is read outside the GMS** (v1.1, ADR-0036): at the aggregator, on the network, or on the sender's phone, which keeps the receipt and PIN of the reply (DS1, DS3, DS4) | 2×3 | The flag stays off until the aggregator's agreement (Q281); the number sealed at once and the words never logged; a filing by text is confidential, never anonymous, and the reply says so and points to the website for anonymity; `STATUS` gives the public stage only, with the website's lockout, and a discreet case answers as a wrong PIN; per-number limits | Medium (2×2): the text is on the sender's phone and passes the operator's network |

## 9. Breaches (LEG-08 to LEG-10)
- **The ECA is notified within 72 hours** of the controller becoming aware of a breach (verified). The runbook starts the clock at detection. The breach log in M12 records detection, scope, records affected and the notification time.
- **Data subjects** are reported to need notice within 72 hours, with exemptions, for example when the data is encrypted ⚠ LQ-07:
  - **Identified filers** are told by SMS or email.
  - **Anonymous filers** are told through a banner on the case page after receipt + PIN, and a public notice.
  - **Confidential filers** are told through the vault contact, if it still exists, and the banner.
- **Processors** tell the controller within 24 hours (LEG-10).
- **Encryption** (P2, P3, P3c, evidence and backups) is recorded per incident. A leak of P1 data alone is never treated as "unintelligible".

## 10. Consultation
- **Recommended:** prior consultation with the ECA for the whistleblower channel. R1, R5 and R9 stay medium with severity 3, and secondary sources report consultation where high risk remains ⚠ LQ-08.
- **Internal:** the DPO, the grievance office, and staff representatives (on staff monitoring through the audit log).
- **Citizens:** usability tests of the privacy notice and the identity-mode choice in four languages, with native speakers, before go-live. Harari is tested only with human-translated text (project rule).

## 11. Actions

| # | Action | Owner | When |
|---|---|---|---|
| 1 | Name the controller and the DPO (LQ-04) | Client | Before Phase 2 |
| 2 | Answer LQ-01, LQ-02, LQ-06, LQ-07, LQ-08, LQ-11, LQ-12, LQ-16, LQ-17 and update this DPIA | Counsel | Phase 1B |
| 3 | Data model: add `citizen_accounts.display_name_enc` (P2) for identified filers; write disaggregation answers to `analytics` only; delete vault contacts 90 days after closure | Lane 1 | With this PR (data model §3.2, §3.8, §9) |
| 4 | FCM only after consent at app set-up; ntfy as the alternative | Lane 2 (#18 notifications, mobile app) | Phase 1B |
| 5 | Privacy notices in four languages (human translation; Harari from translators only) | Lane 2 (#19 i18n), translators | Before go-live |
| 6 | Processing agreements with the host and the SMS aggregators, including in-country storage and 24-hour breach notice | Client | Procurement |
| 7 | ECA registration (LQ-05) | Client | Before go-live |
| 8 | Breach runbook and a tabletop exercise | Lane 1, DPO | Phase 2 |
| 9 | Re-run this DPIA before each new channel or AI capability (LEG-07) | DPO, Lane 1 | Ongoing |
| 10 | Decide Q38 (hardware keys), Q39 (managed devices) and Q40 (custodians) | Client | Phase 1B |
| 11 | Before `channel.sms_inbound` is turned on: a processing agreement with the aggregator that covers inbound content, keeps it in Ethiopia and deletes it within 24 hours of delivery; the short code (Q13, Q13a); counsel's answer on Q281 | Client, counsel | Before SMS filing goes live (ADR-0036 point 7) |

## 12. Citizen accounts with a password (issue #1118; ADR-0046)

Added 2026-12-24, before the feature is switched on, as action 9 asks for each new way in.

- **What is new about a person:** an identified filer's account may now hold an **email address** (optional; P2 for the account page, sealed for the sender) and a **password**, kept only as a keyed, stretched hash that cannot be read back (threat model §14). The name on the account, optional before, is asked for at sign-up (Q151, Q302).
- **Why:** to let a citizen file under their name and see their grievances while there is no SMS aggregator (Q13), and to reset a forgotten password by email. No other use: nothing is sent to the address but codes and notices the citizen asked for.
- **Who sees it:** the address is shown to the citizen on their own account page, and read by the sender to send a code. Officers do not see it. The password is seen by nobody.
- **How long:** as the account (§4.2 row "Name, phone, Fayda pairwise sub of an identified filer").
- **New risks to people, and the answers** (threat model §14): a number typed at sign-up is not proved, so an officer could ring the wrong person (the "not proved" mark; the take-back by the holder of the number); sign-up tells whether a number has an account (accepted for now, TM-14.4; it tells nothing about anonymous or confidential filers); a reused password (the local breached-password list; the pause after 5 wrong tries).
- **Unchanged:** no IP address or device detail is kept; anonymous and confidential filing need no account; data stays in Ethiopia; nothing goes to another company.
- **Staging:** testers may type their own email address to receive a code (part 2). That is real data on a test site, by obssa's decision of 2026-12-24; everything else on staging stays synthetic.
- **⚠ needs legal confirmation:** whether an account with a password changes anything in the notice a citizen is owed under Proclamation No. 1321/2024 (LQ-01). The built-in privacy page now names the address and the password.

## 13. Codes by e-mail for a citizen account (issue #1127; ADR-0046)

Added 2026-12-25, before the feature is switched on.

- **What is new about a person:** nothing is collected that §12 did not name. The address a citizen gave is now used: a code is sent to it when they ask to confirm it or to reset a forgotten password, and a notice when a reset changed the password.
- **What is kept:** for each mail, the account, the purpose, the time, and a keyed hash of the code, for 2 days. Not the address (the sender reads the account's own sealed copy) and not the text.
- **Who processes it:** the mail server named in §7 of notifications.md. On staging that is the hosting account's own mail service, and testers type their own addresses (obssa, 2026-12-24).
- **Risks to people, and the answers** (threat model §16): someone with a person's mailbox could reset their password (a reset needs an address the person confirmed; it ends every sign-in and sends a notice); someone could make the site send codes to a person (3 an hour and 10 a day for one address); the reset could tell who has an account (it answers the same for everyone).
- **⚠ needs legal confirmation:** nothing new beyond LQ-01.

## 14. The pages for the account's e-mail codes (issue #1135; ADR-0046)

Added 2026-12-25, before the feature is switched on.

- **What is new about a person:** nothing is collected or kept that §12 and §13 did not name.
- **What is shown:** the account page and the code form show the account's own address to its signed-in holder with all but the first character and the domain hidden ("f•••@example.org"). The whole address is never put in a page, the session or a log.
- **What the browser's session holds:** the id of the mail and the time its code ends. Not the number, the address, the code or the password.
- **Risks to people, and the answers** (threat model §18): the reset page could tell who has an account (it answers the same for every number and address); somebody else at the same computer could read what was typed (nothing typed is put back, and the pages are not stored).
- **⚠ needs legal confirmation:** nothing new beyond LQ-01.

## 15. Changing the password and the address of an account (issue #1139; ADR-0046)

Added 2026-12-25. No new personal data and no new purpose.

- **Rectification and erasure by the person themselves:** the holder of an account can now replace its email address or take it away on the account page, as they already can with the name. The address the account had before is not kept.
- **What is asked:** the current password, compared in the database. It is not kept, put back into the page or logged.
- **What the audit log holds:** that the password or the address changed, and whether the old address had been confirmed. Never an address.
- **Risks to people, and the answers** (threat model §20): somebody with a borrowed phone could take the account over (the current password is asked); the holder might not learn of a change (a notice goes to the confirmed address; an account with no confirmed address gets none, Q304).
- **⚠ needs legal confirmation:** nothing new beyond LQ-01.
