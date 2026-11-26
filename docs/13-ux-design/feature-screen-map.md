# Feature → screen map

Every baseline requirement (prompt §2) and every target feature (§4) traces to at least one prototype screen. A feature with no screen is listed as backend-only, with its reason. Priorities are the design-stage proposal; Phase 0 research will confirm them.

Legend: **MVP** · **v1.1** · **Later** · ⚙ = backend-only (no dedicated screen)

## §2 Baseline from the client brief

| Requirement | Screens | Priority |
|---|---|---|
| Anonymous or identified reporting; no IP logging when anonymous; OTP verification when identified | A04, A05, A01 (promise), B02 | MVP |
| Structured fields: office, official name/title, infraction type | A07, A08, A09 | MVP |
| Evidence uploads, malware-scanned | A12, B06, C05d | MVP |
| Unique random tracking ID shown immediately (fixed: high-entropy receipt + PIN) | A15 | MVP |
| Receipt by SMS/email if contact given; anonymous warned to save ID | A15, E03 | MVP |
| Automatic internal routing | C06 (rule + AI), D01, D03 | MVP |
| Public tracker, no login | A16, A17 | MVP |
| Status stages (expanded: public stage mapped from internal states) | A17, C05 | MVP |
| Secure two-way messages, including anonymous | A18, B09, C05b | MVP |
| Encryption in transit/at rest, field-level encryption | ⚙ (Phase 1A security pack); A13 privacy notice | MVP |
| Strict RBAC; reported officials never see the case | A09 (promise), C05 (exclusion badge), D01, D11 | MVP |
| Audit trail of view/edit/close | C05g, C20, D17 | MVP |
| Minimal navigation: File · Track · Rights | A01 header | MVP |
| Rights & policies in plain language | A27 | MVP |
| Multiple languages, native-script switcher, `/{lang}/` URLs, language-neutral keys | All A/B screens, A07 note, D03, D14 | MVP |
| Upload whitelist, executables blocked, configurable limits, random rename, outside web root, AV scan | A12, D13/D16 config, C05d | MVP |
| Investigator notes split into public messages and internal notes | C05b vs C05c | MVP |
| In-country hosting with DDoS protection | ⚙ Phase 0 research + D18 outbound list | MVP |

## §4.1 Intake channels

| Feature | Screens | Priority |
|---|---|---|
| Citizen web portal (PWA) | Area A | MVP |
| Native mobile app | Area B | MVP |
| SMS inbound (file + status) | E01, D16 | v1.1 |
| **USSD** | **None — out of scope** | — |
| Telegram bot | E02, D16, D13 flag | v1.1 (needs ADR — data leaves Ethiopia) |
| Assisted / walk-in / call-centre / paper | C14, E05 | MVP |
| Voice note + speech-to-text | A11, D13 flag | v1.1 |
| One case model with `channel` field | C03 (channel column), C05 | MVP |

## §4.2 Identity & anonymity

| Feature | Screens | Priority |
|---|---|---|
| Anonymous / Confidential / Identified modes | A04 (comparison table) | MVP |
| Receipt (16+ chars) + PIN | A15, A16, A16b | MVP |
| Confidential unseal by break-glass, dual approval | C12, C01b, C20 | MVP |
| Upgrade anonymous → identified, never downgrade | A23 | v1.1 |
| Fayda eSignet OIDC (PKCE, private_key_jwt, minimum claims) | A05, B11 | v1.1 (onboarding lead time) |
| Representative and group filing | A06 | MVP / v1.1 (group) |

## §4.3 Smart guided submission

| Feature | Screens | Priority |
|---|---|---|
| "Is this the right place?" pre-triage | A02, A02b, A03 | MVP |
| Dynamic questionnaires, form builder, versioned, conditional | A08, D04 | MVP |
| Office + official directory + "unknown official" | A09 | MVP |
| Date (Ethiopian calendar) and place; map pin off for anonymous | A10, B06 | MVP |
| EXIF/metadata stripping + warning | A12, B06, C05d | MVP |
| Draft autosave (local only for anonymous), progress indicator | Wizard header on A02–A12, A30 | MVP |
| Accessibility: labels, 48 px targets, contrast, no data-losing time-outs | All; A29 | MVP |

## §4.4 Case workflow engine

| Feature | Screens | Priority |
|---|---|---|
| Configurable state machine; public stage mapping | C05 (state strip), A17 | MVP |
| SLA policies (ack / first response / resolution), business days, holidays | C05 header, D05, D07 | MVP |
| Auto-escalation ladders, interim replies, breach alerts | D06, C07, C02 | MVP |
| Rules + AI-suggested routing, human confirms | C06 | MVP |
| Transfer between offices with audit | C07 | MVP |
| Merge / split / link; duplicates | C08, C05f | v1.1 |
| Conflict of interest: auto-exclusion, declarations, senior-official queue | C05 badge, C11, C03 tab, D01 | MVP |
| Four-eyes closure, reason code, citizen explanation | C09 | MVP |
| Satisfaction rating → one appeal | A21, A22, C10 | MVP |
| Retaliation check-ins 30/90/180 days | A24 | v1.1 |
| Tasks, hearings, field visits | C05e | v1.1 |

## §4.5 Communication

| Feature | Screens | Priority |
|---|---|---|
| Public message thread (anonymous via receipt + PIN) | A18, B09, C05b | MVP |
| Internal notes as a separate entity | C05c | MVP |
| Content-free notification fan-out (SMS, email, push, Telegram, in-app) | E03, A26, B10, D08 (linter) | MVP |
| Template library per language | D08, C05b | MVP |
| PDF letters on letterhead, Ethiopian date, QR verification | C15, E04, A21 | MVP |

## §4.6 Evidence & records

| Feature | Screens | Priority |
|---|---|---|
| SHA-256 per file + chain of custody | C05d | MVP |
| Malware scan, quarantine; content disarm and reconstruction (CDR) | A12, C05d | MVP (CDR v1.1) |
| Retention, legal hold, deletion certificate, archive export | D10, C21 | v1.1 |

## §4.7 AI assistance (suggest only; humans decide)

| Feature | Screens | Priority |
|---|---|---|
| Language detection, MT for staff (original next to translation) | C05 complaint card, AI panel | MVP |
| Category / office classification | C05 AI panel, C03 "Category (AI)", C06 | MVP |
| Urgency / risk flags | C05 AI panel, C03 flags | v1.1 |
| Duplicate / cluster detection | C05 AI panel, C05f | v1.1 |
| PII redaction for public/analytics | A28 (k-anonymity), ⚙ | v1.1 |
| Summarisation | C05 AI panel | v1.1 |
| Draft replies grounded in policy | C05 AI panel, C05b | v1.1 |
| Spam into a reviewable queue | C03 | MVP |
| Logging, evaluation, bias by language, kill switches | D15, D13 | MVP (kill switches) / v1.1 |

## §4.8 Analytics & transparency

| Feature | Screens | Priority |
|---|---|---|
| Executive dashboard (volume, backlog, ageing, SLA, satisfaction, appeals, kebele heat-map, repeat offices) | C17 | MVP |
| Office scorecards, monthly PDF/DOCX reports | C18, C19 | v1.1 |
| Public transparency page, "You said, we did", open data with k-anonymity | A28 | v1.1 |
| Root-cause tagging and corrective actions | C16, C09 | v1.1 |

## §4.9 Administration

| Feature | Screens | Priority |
|---|---|---|
| Org directory, geography, categories, questionnaires, SLA, ladders, holidays, templates, referrals, retention, flags, translations | D01–D10, D13, D14 | MVP |
| Users, roles + ABAC; MFA mandatory (TOTP / passkeys); sessions | D11, C01, C01b | MVP |
| Joiner / mover / leaver | D12 | v1.1 |

## §4.10 Mobile app (EFPApp-inspired, privacy-hardened)

| Feature | Screens | Priority |
|---|---|---|
| File, track, message, appeal, rate | B05–B09 (+ shared A21/A22) | MVP |
| Push notifications (content-free) | B10 | MVP |
| Fayda verification (optional) | B11 | v1.1 |
| One-tap hotline and emergency | B04 | MVP |
| Location optional, off for anonymous | B06, B12 | MVP |
| Offline drafts, outbox, resumable uploads | B06, B07 | MVP |
| Biometric / PIN app lock | B03, B12 | MVP |
| Screenshot / task-switcher protection | B09 note, B12 | MVP |
| No third-party analytics or crash SDKs | B02 promise; ⚙ build policy | MVP |

## Coverage check

- Every §2 baseline item maps to at least one screen or to a named backend-only (⚙) artefact.
- **USSD is not designed anywhere** (D16 states it is out of scope).
- The quality-bar question "Can a named official ever see a case about themselves?" is reflected at these screens: A09 (promise), C05 (exclusion badge), C04 (hidden-by-scope count), D01/D11 (rule). The no-leak guarantee itself is proven by tests in Phase 1B.
