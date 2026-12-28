# Threat model

**Phase 1A · Lane 1 (`obssa`) · issue #13.** This is a STRIDE analysis of each trust boundary in the [architecture](architecture.md), plus the special topics named in the work plan:
- Filament's direct model access
- break-glass unseal
- the receipt deviation (ADR-0017)
- the staff second factor (LEG-39 vs ADR-0023)
- the staff CSP
- deadline tampering
- the notification contact path

It also covers the key-management design and the inventories ASVS asks for. The requirement-by-requirement [ASVS 5.0.0 mapping](asvs-mapping.md) is generated from the official CSV and points back here.

It builds on:
- the [architecture](architecture.md) (zones, processes, roles and keys)
- the [data model](data-model.md) (RLS, encryption classes, audit chain, retention)
- the [domain model](domain-model.md) (exclusion, identity modes, unseal)
- the [risk register](../01-research/risks.md) (R1 de-anonymisation, R2 conflict-of-interest leak, R6 shutdowns, R10 abuse)
- [legal and standards](../01-research/legal-and-standards.md) §C3 (LEG-35 to LEG-41)

Legal points are marked "⚠ needs legal confirmation". Phase 1B turns every **Test** below into code.

## 1. Method
- **Boundaries** come from the architecture's zones (§5 there) and from the people who use the system.
- **STRIDE** is applied to each boundary: Spoofing, Tampering, Repudiation, Information disclosure, Denial of service, Elevation of privilege.
- **Rating:** likelihood × impact, each 1–3. A score of 6–9 is **High**, 3–4 **Medium** and 1–2 **Low**. The rating is of the risk **after** the listed controls (residual). Impact 3 means someone can be put in physical danger, or the whole system fails.
- **Each threat** has an ID (`TM-<boundary>.<n>`), its controls with their sources, and a test. The test is the evidence the control exists.

## 2. Assets

| # | Asset | Why it matters | Where it lives |
|---|---|---|---|
| AS1 | **Identity of a confidential filer** (name, representative) | Disclosure can lead to retaliation or violence (R1) | `identity.vault_entries`, vault KEK |
| AS2 | **Contact of a confidential filer** | It can identify the filer | `identity.vault_contacts`, contact KEK |
| AS3 | **Receipt + PIN** of anonymous filers | The only way back to the case. A guessed receipt exposes the case and lets someone act as the filer | `identity.receipts` (HMAC, Argon2id); the citizen's paper or phone |
| AS4 | **Case content**: descriptions, messages, internal notes | It names officials and events, and can identify the filer by its content | `cases`, `messaging` (P1) |
| AS5 | **Evidence files** | As AS4, plus metadata (GPS, author) | Object store, envelope-encrypted |
| AS6 | **That a person complained at all** | A shared phone, an SMS or a notice can reveal it (FM-032) | Notices, the app, the device |
| AS7 | **The audit log** | Proves who saw and did what. Tampering hides abuse | `audit.events`, anchors |
| AS8 | **Staff accounts and step-up grants** | They unlock everything above | `access`, Valkey sessions |
| AS9 | **Keys**: KEKs, pepper, blind-index keys, `proof` secret, anchor signing key, backup key | Each one unlocks a class of data | OpenBao, offline copies |
| AS10 | **Deadlines and outcomes**: SLA clocks, decisions, statistics | Tampering hides breaches or bends outcomes | `sla`, `cases`, `analytics` |
| AS11 | **Availability** | Citizens must be able to file, especially during unrest | All |

## 3. Adversaries

| # | Adversary | Wants | Typical access |
|---|---|---|---|
| AD1 | **The reported official** | To read the case, learn who filed it, delay or bend it | A staff account, colleagues, influence over IT staff |
| AD2 | **The official's colleagues or supervisor** | The same, on their behalf | Staff accounts in the same office |
| AD3 | **A curious or corrupt staff member** | To browse cases, sell information, help someone | A staff account with real scopes |
| AD4 | **A rogue administrator or operator** | To read data and cover their tracks | Admin roles, SSH, backups |
| AD5 | **An outside attacker** | Data, defacement, ransom | The internet |
| AD6 | **A person with the citizen's phone**: a family member, an abuser, an employer | To find out that the citizen complained, and what about | The device, its SMS inbox, its notifications |
| AD7 | **A spammer or flooder** | Noise, false accusations, denial of service | The internet, SMS |
| AD8 | **A compromised supplier**: the host, an SMS aggregator, FCM, a package, GitHub | Data in transit or at rest, code injection | Their own systems |
| AD9 | **Coercion**: pressure on staff or the operator to reveal an identity outside the law | AS1, AS2 | Legal or physical pressure |

## 4. Trust boundaries

| # | Boundary | Crosses | Architecture |
|---|---|---|---|
| TB1 | Internet → citizen edge → `citizen-web` | Anonymous and signed-in citizens, the mobile app, inbound SMS webhooks | §3, §5 (Z1→Z3) |
| TB2 | `citizen-web` → PostgreSQL (`citizen.*` functions) | Every citizen read and write | Data model §5.3 |
| TB3 | Office network or VPN → staff edge → `staff-web` | Staff sign-in and all staff work | §6 |
| TB4 | `staff-web` → PostgreSQL under RLS | Every staff read and write | Data model §5.2 |
| TB5 | Processes → OpenBao | Key operations | §7.2 |
| TB6 | Uploads → object store → `scanner` | Untrusted files | §3.2, ADR-0011 |
| TB7 | `workers` → `ai-sidecar` | Case text out, suggestions back | §3.2, ADR-0012 |
| TB8 | `sender` → SMS aggregators, FCM, ntfy, mail | Notices leaving the GMS | §3.1, notifications design |
| TB9 | The citizen's device: PWA storage, the mobile app, the SMS inbox | Drafts, receipts, notices | ADR-0009, ADR-0021 |
| TB10 | CI/CD and the supply chain → production | Code and images | ADR-0018 |
| TB11 | Host and operators → VMs, disks, backups | Physical and administrative access | Hosting annex |
| TB12 | Fayda eSignet → `citizen-web` | Identity assertions | ADR-0019 (FaydaClient) |

## 5. STRIDE by boundary

### 5.1 TB1: internet → citizen site

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-1.1 | I | Logs at the edge, in the app or in error tracking record a filer's IP or user agent, which can identify them (R1) | No IP passed past the edge; nginx `access_log off` on citizen paths, or a format without addresses; log scrubber; `source_ip` CHECK (ADR-0015, data model §10, architecture §4.1 rule 8) | Low | Architecture §11 test 7 |
| TM-1.2 | D | A flood stops filing | Host DDoS scrubbing (hosting annex), edge rate limits, adaptive ALTCHA (ADR-0014), static pages cacheable at the edge, offline drafts on the device | Medium (a large volumetric attack depends on the host) | Load test on staging |
| TM-1.3 | T/E | Injection, XSS or mass assignment through the filing forms or `/api/v1` | Form Requests, bound queries, Blade escaping, strict CSP, Coraza CRS (ASVS V1, V3, V15.3) | Low | Larastan, Semgrep, Pest, ZAP baseline scan on staging |
| TM-1.4 | S | A forged inbound SMS webhook files fake cases or reads statuses | Path allow-listed to the aggregators' addresses at the edge; aggregator signature checked; status replies carry no content (notifications design §1) | Low | Webhook signature tests |
| TM-1.5 | I | A third-party script or font reveals who visits | No third-party origins at all (project rule, `check_docs.py`, CSP) | Low | `check_docs.py`; CSP tests |
| TM-1.6 | S | Fake look-alike sites or apps harvest receipts | A `.gov.et` domain with DNSSEC (ADR-0013), the app in official stores only, public guidance "we never ask for your PIN by phone" | Medium (social engineering) | Content check |
| TM-1.7 | D | False accusations flood an official or an office (R10) | Spam review queue; nothing auto-closed; duplicates hinted; officers see volume patterns (ADR-0014, ADR-0012) | Medium | — |

- **Result (2026-12-13, #689): TM-1.7, nothing auto-closed.** `tests/Database/StaffQueuesTest.php` "never closes or moves a case the AI flagged as spam, whatever becomes of the flag": a triage officer accepting a spam flag, and a flag nobody answered being set aside, leave both cases in their state and in the triage queue. In the database, only `ai.acceptance_rates` mentions spam and no `ai.*` function writes to a case, SLA or messaging table (the same search finds the case functions' own writes). It fails on a probe function in `ai` that closes a case.
- **Result (2026-12-13, #713): TM-1.5, third-party origins.** `tests/Feature/SecurityHeadersTest.php` "allows no external origin in either policy" and "catches an external origin if one is added" check both sites' CSP, and "sends the citizen site a strict policy with a fresh nonce"; `tools/check_docs.py` check 3 fails on banned third-party hosts (font and script CDNs, trackers) anywhere outside `docs/`.
- **Result (2026-12-13, #731): TM-1.3, injection and XSS.**
  - *SQL:* every query runs through the DB facade with bound values (LayersTest keeps it out of Http, Filament, Jobs and Console). `tests/Architecture/SqlBuildingTest.php` lists, by file, each call whose SQL text is built from anything but literals and constants: 11 files, each built part an enum-driven filter, a column name checked against a fixed list, or a fixed table or function name. A new one fails the test until it is reviewed. A scanner self-test and a fault put into `DeskReceipts` both fail it.
  - *XSS:* the same test checks that no view under `resources/views` prints with `{!! !!}`, and adding one fails it. The strict CSP is `tests/Feature/SecurityHeadersTest.php`.
  - *Mass assignment:* see TM-5.6, `tests/Staff/ModelMassAssignmentTest.php`.
  - *Input checks:* `/api/v1` input goes through Form Requests or validation, refused with 422 (`tests/Database/CitizenFilingApiTest.php`, "refuses a place the directory does not have" and others).
  - *Not yet in CI:* Semgrep, Coraza CRS and the ZAP baseline scan wait for staging (Q30).
- **Result (2026-12-15, #1030): TM-1.4, the signed SMS webhook.** ADR-0036 part a (#1011) built the aggregator's webhook behind the D13 flag `channel.sms_inbound`, which is off. `tests/Database/SmsInboundTest.php`:
  - *Signature:* "refuses a missing or wrong signature with 401, and a signed body that is not a message with 400": no signature, another secret's signature, and one extra byte after signing are all refused; the body is parsed only once its signature holds.
  - *Off by default:* "answers 404 while the flag is off, and while no gateway is set up".
  - *Replays:* "takes a signed message once, with no proof-of-work, session or cookie, and acknowledges a replay" and "keeps only a keyed hash of the message id, for 24 hours".
  - *Size and logs:* "refuses a body over the limit unread with 413" and "writes nothing of the body to the log and repeats none of it in an answer".
  - *No content in a reply:* "answers STATUS with the public stage only, sealed with the number, and wipes both once sent", "gives a case in discreet mode the same reply as a wrong PIN" and "counts each try against the receipt and shares its lockout with the website"; the reply texts are linted as D08 templates, the stage named only after the PIN (#1023).
  - *Not yet:* the edge allow-list of the aggregator's addresses waits for the aggregator (Q13, Q13a, Q281) and staging (Q30).
- **Result (2026-12-15, #1034): TM-1.6, "we never ask for your PIN".** The sentence (`receipt_sheet.never`) was printed only on the receipt sheet. It now also stands under the PIN on the track form (A16), tied to the field with `aria-describedby`, and on the receipt screen (A15) after the line that keeps the PIN apart. `tests/Database/PinGuidanceTest.php` checks both pages in en, am, om and har (om and har show their fallback until the translators write it) and that the sheet still prints it. The SMS filing reply already says staff cannot read the receipt and PIN back (#1019). The `.gov.et` domain with DNSSEC (ADR-0013) and the app in official stores wait for hosting (Q15, Q22) and the app (ADR-0031).

### 5.2 TB2: `citizen-web` → database

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-2.1 | E/I | A compromised citizen site reads other cases, the vault or staff data | `gms_citizen` has no table rights. It reaches data only through `citizen.*` functions, which need a `proof` for one case (data model §5.3) | Low | Data model §11 tests 1, 9 |
| TM-2.2 | S | A forged or replayed `proof` opens another case | HMAC under a secret the site never holds; bound to receipt or account, case and expiry (§7.5) | Low | Data model §11 test 9 |
| TM-2.3 | T | The citizen site writes a state change or audit event it should not | Transitions only through `cases.transition`, called by the `citizen.*` functions with the citizen's allowed actions; audit in the same transaction | Low | Data model §11 test 4 |
- **Result (2026-12-13, #719): TM-2.1 to TM-2.3, the citizen site's database rights.** TM-2.1: `tests/Database/RolesTest.php` "keeps the citizen role out of every schema except citizen" and "denies the citizen role any direct read of cases or staff data". TM-2.2: `tests/Database/ReceiptCredentialTest.php` "opens only the case a proof was made for", "refuses an expired proof", "keeps a proof valid across one secret rotation, not two" and "stops a proof once its receipt no longer opens the case". TM-2.3: `tests/Database/CaseStateMachineTest.php` "refuses a state change outside the transition function, even for the owner", `tests/Database/CitizenCaseActionsTest.php` "lets the citizen role act only through these functions, and staff not at all", and `tests/Database/AuditChainTest.php` "keeps the citizen and report roles out of the audit schema".

### 5.3 Citizen authentication (TB1, TB2, TB12)

**Pathways** (ASVS V6.1.3). There are exactly four, and no others:
1. **Receipt + PIN** (anonymous and confidential filers): ADR-0017 and §6.1.
2. **Phone OTP** (identified filers): 6 digits, 5 minutes, single use, bound to the request. Ethiopian `+2519`/`+2517` numbers only. Limits per phone, per prefix and per day (ADR-0014).
3. **Fayda eSignet** (identified filers): the ported FaydaClient with PKCE S256, `private_key_jwt`, and nonce and JWKS checks. The account is keyed by the pairwise `sub` (domain model §4.1).
4. **The mobile app** uses pathways 1–3 through `/api/v1`. It holds a session token in the OS keystore, behind the app lock.

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-3.1 | S | Online guessing of receipts | ≈80-bit receipts, PIN, lockout, global failure-rate alert (DEV-1, §6.1) | Low | §6.1 tests |
| TM-3.2 | I | **Enumeration:** "this receipt is locked" reveals that the receipt exists | Unknown receipts behave like known ones: same message, same timing (Argon2id against a dummy hash), same lockout counter kept in Valkey by lookup hash | Low | Timing and message equality tests |
| TM-3.3 | S | SIM swap or a shared phone takes over an identified account (AD6) | OTP only on validated numbers; Fayda as the stronger option; after a correct PIN or OTP, the citizen sees the failed attempts since their last visit | Medium | — |
| TM-3.4 | S | A forged or replayed Fayda token | Signature against the pinned JWKS, plus `iss`, `aud`, `exp`, `nonce` and `acr` checks (ASVS V9, V10.5) | Low | Forged-token tests |
| TM-3.5 | I | OTP SMS bombing costs money and harasses a person | Per-phone, per-prefix and daily budgets with an alert (ADR-0014) | Low | Budget tests |

- **Result (2026-12-13, #679): TM-3.4, the `acr` check.** `EsignetClient` checked `iss`, `aud`, `exp`, `nonce` and the signature, but not `acr`, so a token showing a weaker sign-in than the one asked for was accepted. It now refuses an id_token whose `acr` is missing or not one of `GMS_FAYDA_ACR_VALUES`, the values it asks eSignet for (OpenID Connect Core 1.0 §3.1.3.7, step 12). `tests/Unit/FaydaClientTest.php`: "refuses an id_token that shows another kind of sign-in, or none (TM-3.4)" and "takes any of the kinds asked for, and asks for exactly those". That eSignet puts `acr` in its id_token is to be confirmed against the Fayda sandbox (Q190). The JWKS is still re-read for an unknown key rather than pinned; pinning waits for the production keys.
- **Result (2026-12-13, #691): TM-3.5, the per-prefix budget.** The GMS kept per-number and daily limits, and left per-prefix limits to the edge (Q145). The edge sees addresses, not numbers, so one block of numbers could still take the whole daily budget. `citizen.start_phone_otp` now takes the block of the number (`+251` and three digits, e.g. `+251911`; `PhoneSignIn::prefix`) and refuses a 101st code for one block in a rolling hour; a call without a block, or with one that is not `+2517xx`/`+2519xx`, is refused. `tests/Database/PhoneOtpSignInTest.php`: "spends at most 100 codes an hour on one block of numbers (threat model TM-3.5; Q191)" and "refuses a code without its block, or with a block that is not one". The number 100 and whether the block limit gets its own alert are Q191.
- **Result (2026-12-13, #699): TM-3.3 part a, the receipt.** A correct PIN reset the receipt's failure counter and said nothing, so a citizen whose receipt someone else had found never learned of the tries. `identity.receipts.failed_since_open` now counts every wrong PIN checked since the last opening, across locks; `citizen.receipt_attempt` returns it with the proofs and resets it, and `/api/v1/receipts/open` answers `failed_since_last_open` with a warning in the asked language when it is above 0. Tries refused while the receipt is locked never reach the PIN check and are not counted. `tests/Database/ReceiptCredentialTest.php` and `tests/Database/CitizenFilingApiTest.php`. The phone account already had this: `citizen.sign_in_phone_otp` returns `failed_tries`, the wrong codes on the number since the last sign-in (#374, `tests/Database/SignInApiTest.php`), counted from code rows kept 2 days. What the citizen is shown is Q195.
- **Result (2026-12-13, #703): TM-3.3 part b, phone sign-in.** The phone side was built with the citizen accounts (#374): a correct code answers `failed_tries`, the wrong codes since the last sign-in. `tests/Database/SignInApiTest.php` "signs in with the right code once, telling of the wrong tries". OTP goes only to an Ethiopian mobile number ("refuses a number that is not an Ethiopian mobile, and a fourth code in an hour"); Fayda is the stronger option (`tests/Database/FaydaSignInTest.php`). With part a (#699) the row's Test is covered.
- **Result (2026-12-13, #727): TM-3.1, online guessing of receipts.** The §6.1 controls are each tested: receipts from the CSPRNG with a check character (1a, 1b), lookup by HMAC with no plain hash stored (2a), Argon2id PINs (3a, 3b), and the lockout. `tests/Database/ReceiptCredentialTest.php`: "locks after 5 wrong PINs and refuses even the right one while locked (control 4a)", "lifts the lock after it ends, and doubles the next one (control 4b)", "caps a lock at 24 hours", "gives staff and the citizen site no way to read or reset a receipt (control 4c)" and "refuses the right PIN at the database while the receipt is locked, whatever the site claims". Distributed guessing is counted in `identity.receipt_guesses` (control 5, #717); the alert itself, Alertmanager and the staging run (5a, 5b) wait for staging (Q30).
- **Result (2026-12-13, #727): TM-3.2, enumeration.** An unknown receipt costs one Argon2id check like a known one, and none while either is locked (`tests/Database/ReceiptPinTimingTest.php`, #639). It locks the same way (`ReceiptCredentialTest` "treats an unknown receipt like a known one: same answer, same lock (control 4d, TM-3.2)"). On `/api/v1/receipts/open`, a wrong PIN and an unknown receipt get the same 401 body (`tests/Database/CitizenFilingApiTest.php` "answers a wrong PIN and an unknown receipt alike"). A locked known receipt and a locked unknown one get the same 423, keys, message, `Cache-Control` and `Content-Type`, with lock times within 5 seconds, even when the right PIN is tried ("answers a locked unknown receipt as it answers a locked known one, even to the right PIN (TM-3.2)"). Two faults put into `OpenReceipt` on purpose, a longer lock and no lock time for an unknown receipt, each fail it. The saved receipt sheet runs no query (#723).

### 5.4 TB3: staff network → staff site

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-4.1 | S | A stolen password signs in from anywhere | VPN or office network only, edge allow-list, `RestrictStaffNetwork`, required TOTP, lockout (architecture §6, ADR-0023) | Low | Architecture §11 test 6 |
| TM-4.2 | S | **Phishing of TOTP codes**: a fake staff site relays the code in real time | The staff host is not reachable without the VPN, so a phishing site cannot complete the relay from outside; step-up for sensitive actions; hardware keys proposed for privileged roles (DEV-2, §6.2) | Medium | — |
| TM-4.3 | E | A leaver keeps access | Same-day disable, WireGuard peer removed, sessions revoked (ADR-0023, D12) | Low | Leaver tests |
| TM-4.4 | S | Session theft on a shared office PC | 15-minute idle and 10-hour absolute timeouts; `__Host-` cookies; sessions listed and revocable | Medium | Session tests |
| TM-4.5 | D | Internet shutdown cuts staff off (R6) | WoredaNet if available (Q26); outbox and clock pauses (SLA design §7) | Medium | — |

- **Result (2026-12-13, #685): TM-4.4, the `__Host-` cookie.** On the staff site the session cookie is now `__Host-gms-staff-session`: Secure, HttpOnly, `Path=/`, no `Domain` (`StaffSiteServiceProvider::SESSION_COOKIE`). A browser keeps a `__Host-` cookie only on those terms, so no other host under the same domain can set or overwrite the staff session. The citizen site is unchanged. `tests/Staff/StaffSessionCookieTest.php` reads the cookies the sign-in page sends, the session and `XSRF-TOKEN`; it fails when the setting is taken out. The timeouts and the list of sessions were already tested (`StaffLockoutAndSessionTest.php`, `MySessionsTest.php`).
- **Result (2026-12-13, #703): TM-4.2, no relay from outside, and step-up.** `tests/Feature/RestrictStaffNetworkTest.php` and `tests/Feature/StaffSiteRoutesGuardTest.php` "refuses a client outside the ranges on every route of the staff site" (fail closed when no range is set; X-Forwarded-For believed only from the trusted edge proxy), so a phishing site outside the network cannot complete a relay. `tests/Staff/StepUpEveryActionTest.php` checks that every sensitive action spends a step-up for that action and target, once. Hardware keys for privileged roles (DEV-2, §6.2) are still a proposal; no test yet.
- **Result (2026-12-13, #703): TM-4.5, clocks during a shutdown.** `tests/Database/SlaClocksTest.php` "pauses every running clock during a shutdown, from a backdated start, and starts new clocks paused", "counts a backdated shutdown from its start, not from its declaration" and "counts a shutdown during awaiting_citizen once (rule 4)"; `tests/Database/InformationRemindersTest.php` moves reminders on by the shutdown; `tests/Database/ShutdownActionsTest.php` and `tests/Staff/ShutdownsPageTest.php` cover declaring and ending one with a step-up. WoredaNet (Q26) is a hosting matter and has no test.
- **Result (2026-12-13, #713): TM-4.3, leavers.** `tests/Database/StaffLeaversTest.php` "disables a leaver, ends every role in force and keeps their cases for a supervisor" (the account is disabled and `sessions_valid_after` moves, so every session ends); `tests/Staff/StaffLockoutAndSessionTest.php` "ends a session at once when a role changes, or the account is locked or disabled"; `tests/Staff/StaffAccountsPageTest.php` covers D12 on the page. Removing the WireGuard peer is the hosting annex's runbook, with no test here.
- **Result (2026-12-13, #733): TM-4.1, a stolen password.** A password alone does not sign in, and only from the staff network. `tests/Feature/RestrictStaffNetworkTest.php` refuses a client outside the ranges, refuses everyone when none is set, and believes `X-Forwarded-For` only from the trusted edge proxy. `tests/Staff/StaffNetworkSessionTest.php` (architecture §11 test 6, #633) refuses a valid session from outside on every page. `tests/Staff/StaffSignInTest.php` "asks for a TOTP code after the password, and signs in only with a valid one" and sends an account without an authenticator to set one up first. `tests/Staff/StaffLockoutAndSessionTest.php` "locks the account at the tenth failure, and then refuses even the right password" and counts wrong TOTP codes. The VPN and the edge allow-list are the hosting annex's and have no test in this repository.

### 5.5 TB4: `staff-web` → database (the conflict-of-interest boundary)

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-5.1 | I | **The reported official, or their supervisor, sees the case** (AD1, AD2, R2) | Exclusion three times: query scope, policy, RLS (ADR-0022 rule 3); senior-official cases in the independent queue; sensitive fields behind reveal actions | Low | Leak tests through the app and in raw SQL (data model §11 test 2) |
| TM-5.2 | I | **A Filament feature bypasses the policy**: global search, relation managers, table filters, exports, `Select` option lists, notifications, attachments | §6.3 | Medium (new Filament features can add paths) | Architecture tests; per-feature leak tests |
| TM-5.3 | I | An exclusion is missing because the directory changed (a new supervisor) | The exclusion set is recomputed in the same action as the directory change, and re-checked nightly with an alert on drift (§6.8) | Low | Exclusion recompute tests |
| TM-5.4 | I | **Bulk browsing** by a curious staff member (AD3) | Office scopes; every case view is an audit event (`case.viewed`); unusual-volume alert to the DPO; no bulk export without step-up and an action (ADR-0022 rule 4) | Medium | Audit tests |
| TM-5.5 | T/R | A staff member changes a decision or a deadline and denies it | State only through `cases.transition`; append-only tables; hash-chained audit with anchors (data model §6, §8) | Low | Data model §11 tests 4, 7 |
| TM-5.6 | E | Mass assignment or IDOR in a Filament form | Writes only through actions with explicit fields (ADR-0022 rule 2); `$fillable` empty | Low | Architecture tests |
| TM-5.7 | I | **The intake clerk learns an anonymous filer's receipt** during assisted or paper filing (C14), and can later open the case as the filer | The receipt appears only on the citizen-facing handset or on a slip printed face-down; never on the clerk's screen, in the page payload or in a log; no reprint. The citizen types the PIN (staff console map C14) | Medium (a clerk who looks over the citizen's shoulder) | Pest: the C14 response and logs never contain the receipt |

- **Result (2026-12-13, #687): TM-5.6, mass assignment.** The `$fillable` lists are not empty, but hold no column that grants anything: `StaffUser` takes `name` and `email`; `MfaRecoveryCode` takes `staff_user_id` and `code_hash`, which `StaffUser` uses to save new codes. Case data has no model (`FilamentWritesTest.php` item 3). `tests/Staff/ModelMassAssignmentTest.php` reads each table's columns from the database and checks that only those are fillable, so a new column starts out guarded, and that a mass assignment with status, password, authenticator secret, MFA confirmation, lockout or `used_at` keeps none of them. It fails when `status` is made fillable or a model is unguarded.
- **Result (2026-12-13, #725): TM-5.3, exclusions across a merge.** A merged case and its primary now share their derived exclusions while the merge stands (Q202): migration `2026_12_10_016800_share_exclusions_on_merge.php` adds both edges of a merge to `cases.case_descent`, and a trigger syncs both cases when `primary_case_id` changes. Before this, an official named on the primary could open the merged case and follow its link to the primary's id. `tests/Database/ReportedPartyTest.php` "shares exclusions both ways between a merged case and its primary while the merge stands (Q202)" checks visibility as `gms_staff`, a later directory change reaching both cases, the separation on reopening, and that the nightly re-check finds nothing to repair.
- **Result (2026-12-13, #725): TM-5.3, the merge link on the case page.** The case page now links the case a case was merged into only when the viewer may open that case; otherwise it says "A case you cannot open" and the primary's id is not in the page (`CasePage::visibleCase`). This covers a viewer who sees the merged case but not the primary for reasons other than exclusions, such as office scope. `tests/Staff/CaseMergePageTest.php` "links the case it was merged into only for a person who may open it (Q202)" checks both viewers; a mutation that always links fails it.
- **Result (2026-12-13, #711): TM-5.4, the unusual-volume alert to the DPO.** Every opening of the case workspace was recorded as `case.viewed` (#394, Q156), but nothing looked at how many. The DPO now gets a system alert `case_views_unusual` when a staff member has opened at least 50 different cases since midnight in Addis Ababa and at least three times their average day over the 7 days before (Q198). It says how many people are over the line and the most cases one of them opened, but names nobody; the DPO finds them in the audit log (C20) by `case.viewed`. Lists and search results are not openings, so this does not see browsing through a queue's table. Migration `016500` (with an index on `audit.events` for `case.viewed`); `tests/Database/StaffSystemAlertsTest.php` (three tests; 9 mutations caught: the 50, the three times, the 7 days, the date, the time asked, the role, the action, distinct cases, the most).
- **Result (2026-12-13, #713): TM-5.7, the clerk and the receipt.** `tests/Staff/DeskReceiptNeverKeptTest.php` "keeps the receipt, the phone and the PIN in no log, table, page or payload" files a case at the desk and searches the Livewire payload, the logs and the tables, and "has no route on the staff site and no action on the desk page that prints a receipt again"; the receipt goes to the paired display (`tests/Database/DeskDisplayPageTest.php`, ADR-0030) or by SMS (`tests/Database/DeskReceiptTest.php`, ADR-0027). A clerk looking over the citizen's shoulder stays the Medium residual.
- **Result (2026-12-13, #719): TM-5.1 and TM-5.5.** TM-5.1 through the pages: `tests/Staff/ExclusionLeakTest.php` (#580), which shows the official and their line manager nothing on My work, the queues, search or notifications, nothing in the Livewire state, no duplicate hint, and a 404 on the case page. In the database: `tests/Database/CaseStateMachineTest.php` "hides the case from excluded staff and from no one signed in". TM-5.5: `CaseStateMachineTest` "refuses a state change outside the transition function, even for the owner" and "writes exactly one full case.state_changed event for each of T2–T22"; `tests/Database/AuditChainTest.php` "refuses updates, deletes and truncation even to the owner"; anchors as in the TM-10.4 Result.

### 5.6 TB6: uploads → object store → scanner

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-6.1 | E | A malicious file exploits libvips, ClamAV or a PDF parser | Parsing only in the scanner (Z5): no database, no internet, its own queue and bucket rights (architecture §3.2) | Medium (parsers will have bugs; the blast radius is small) | Zone scan; scanner fixture suite |
| TM-6.2 | I | Photo GPS or document metadata identifies the filer (R1) | Images re-encoded by libvips (ADR-0011). **Proposed for MVP:** strip PDF and Office document properties with a metadata tool in the scanner, instead of waiting for the v1.1 CDR | Medium until the proposal is adopted | Metadata fixtures |
| TM-6.3 | I | Staff open a malicious original | Safe copy by default; the original only by an audited, step-up download with a warning (ADR-0011, ADR-0023) | Low | Download action tests |
| TM-6.4 | D | Zip bombs, pixel floods, quota exhaustion | Allow-list (no archives), unpacked-size and pixel limits, per-case and per-day quotas (ASVS V5.2) | Low | Fixture suite |
| TM-6.5 | T | Evidence is replaced after upload | SHA-256 of the original and the safe copy, recorded in custody events; write-once by policy; hashes shown to staff (ADR-0006) | Low | Custody tests |

- **Result (2026-12-13, #695): TM-6.4, the per-day quota.** Citizen uploads had a per-file limit (5 MB) and a per-case limit (3 files, Q45), but nothing across cases, so a script filing cases could fill the evidence store. `citizen.add_evidence` now refuses an upload that would take all citizens' uploads in the Addis Ababa day past `evidence.citizen_daily_bytes()` (2 GiB), summed under an advisory lock; staff, desk and paper-scan uploads do not count. `/api/v1` answers 503 with `Retry-After` set to midnight in Addis Ababa. `tests/Database/EvidenceDailyQuotaTest.php` (3 tests). The number, and whether reaching it alerts administrators, are Q193; zip bombs and pixel floods are the scanner's limits, already covered.
- **Result (2026-12-13, #701): TM-6.4, warning before the quota is reached.** The per-day quota (#695) refuses uploads past 2 GiB, but a refusal leaves no row, so nobody was told. Administrators now get a system alert, `evidence_quota_near`, once citizen uploads since midnight in Addis Ababa reach 90% of the quota: one a day, dated at the upload that reached it, counting the day's citizen uploads, naming no case or file. Staff uploads and uploads from the day before do not count. `tests/Database/StaffSystemAlertsTest.php`; Q196; `database/README.md`, "The alert before the quota on citizen files (issue #701)".
- **Result (2026-12-13, #697): TM-6.2, Office document properties.** Only images got a safe copy; a DOCX or XLSX reached staff with its author, last editor, company, template path and the names on its comments and tracked changes. `OfficeMetadataStripper` now gives a clean DOCX or XLSX a safe copy with every part kept but the core, extended and custom properties emptied (wherever `_rels/.rels` puts them), the `author`, `initials`, `userId` and `providerId` attributes in the document's own parts blanked, a workbook's comment authors and people list blanked, and every zip entry dated 1980-01-01. A package with more than 2000 parts or 100 MB unpacked, or one it cannot read, gets no safe copy, as before. `evidence_items.safe_mime_type` takes the two Office types (migration `016100`). `tests/Unit/OfficeMetadataStripperTest.php` (5 tests) and `tests/Database/EvidenceTest.php` "gives a clean DOCX a safe copy". PDFs still keep the original only, behind the download warning, until a tool is chosen (Q194); macros and outside links are the v1.1 CDR's.
- **Result (2026-12-13, #705): TM-6.2, PDF metadata.** A PDF reached staff with its document information (author, creator, producer, dates), its XMP streams and the names on its comments. `QpdfMetadataStripper` now gives a clean PDF a safe copy through qpdf (Q194's working choice), run without a shell in the worker: the trailer's `/Info` and `/ID` are dropped, every `/Metadata` (document, page, image, font) and `/PieceInfo` is dropped, the author (`/T`) of each markup annotation is blanked while form field names are kept, and qpdf writes a new file of the objects still referenced, unencrypted, with a file id computed from the content. A PDF that needs a password, one qpdf cannot read, or every PDF when qpdf is missing, keeps the original only, as before. `evidence_items.safe_mime_type` takes `application/pdf` (migration `016400`); CI installs qpdf. `tests/Unit/QpdfMetadataStripperTest.php` (6 tests, checked on an uncompressed rendering so no name can hide in a compressed stream) and `tests/Database/EvidenceTest.php` "gives a clean PDF a safe copy". Attachments, JavaScript and page content are the v1.1 CDR's. With #697, §10 item 2 is Low for PDFs and Office files; qpdf on the worker host is Q197.
- **Result (2026-12-13, #709): TM-6.2, qpdf on the worker.** A worker without qpdf, or with one older than 11.0, gave every PDF the original only and said nothing (Q197). The health page now has a `pdf_tool` check on the worker host (where `GMS_CLAMD` is set): it runs `qpdf --version` without a shell, with a 5-second limit, and shows the version; it fails as `missing` when the program does not run or prints no version, and fails when the major version is below 11. `tests/Feature/Health/HealthChecksTest.php` "tells whether qpdf runs and is new enough" (the installed qpdf, a fake 10.6.3, a failing program, other output, no program) and "runs the qpdf check only on the worker host". Who updates qpdf stays with the hosting annex (Q197).
- **Result (2026-12-13, #719): TM-6.3 and TM-6.5.** TM-6.3: `tests/Staff/CaseEvidenceOpenPageTest.php` "lets the assigned officer view the safe copy, recorded in its custody", "downloads the original only with a fresh code" and "offers only clean items, and hides the action while none is". TM-6.5: `tests/Database/EvidenceTest.php` "stores only ciphertext, in quarantine, with the plaintext hash and an encrypted name" and "keeps custody events append-only and the tables closed to direct writes"; the scanner records the safe copy's own SHA-256 (`safe_sha256`), and the case page shows each item's SHA-256 (`tests/Staff/CaseEvidencePageTest.php` "lists the evidence in upload order, with who added it, and never a file name or key").
- **Result (2026-12-13, #735): TM-6.1, what a parser bug could read.** The worker (`gms_worker`) runs the scan in this build; the separate scanner zone (Z5) is the hosting annex's. Its database rights were checked table by table. It could read every interim reply's free-text explanation to the citizen and each extension's approver, though nothing it runs reads them. Migration `2026_12_10_016900_keep_interim_replies_from_worker.php` takes both away (Q203). `tests/Database/RoleMatrixTest.php` holds the worker's remaining rights: directory, configuration, SLA clocks and escalation tables, none with case text. It fails if the migration keeps either grant. The parsers' own inputs are tested in `tests/Unit/EvidenceTypeTest.php` (broken images and a decompression bomb get no copy), `OfficeMetadataStripperTest.php` (no copy of an unreadable or oversized package) and `QpdfMetadataStripperTest.php` (no copy of an encrypted PDF or a non-PDF). The zone scan waits for staging (Q30).

### 5.7 TB7: workers → AI sidecar

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-7.1 | I | The sidecar leaks case text | No internet, no database, mTLS from workers only; no logging of inputs (ADR-0012, architecture §3.2) | Low | Zone scan |
| TM-7.2 | T | A crafted complaint (prompt or data poisoning) steers routing or hides duplicates | Suggestions only, never decisions; staff accept or reject; acceptance rates watched (D15); no generative models in MVP | Low | — |
| TM-7.3 | I | A suggestion reveals a link between cases to someone excluded from one of them | Duplicate hints are computed and shown under the same RLS as the cases | Low | Leak tests include `ai.suggestions` |

- **Result (2026-12-13, #703): TM-7.2, suggestions only.** `tests/Database/AiSuggestionsTest.php`: a suggestion is recorded and decided once ("keeps a suggestion as recorded and decided once"), only staff with a case role accept or reject it, Harari is never translated or transcribed by machine, and administrators and the DPO get the acceptance counts per capability and language (D15). `tests/Database/AiOffPathTest.php` takes a grievance from filing to closure with every AI capability off, and `tests/Database/StaffQueuesTest.php` (#689, TM-1.7) shows a spam flag never closes or moves a case. `tests/Staff/CaseSuggestionsPageTest.php` shows suggestions as plain text and never what a duplicate hint names.
- **Result (2026-12-13, #721): TM-7.3, a duplicate hint never names the other case.** Migration `2026_12_10_016700_keep_duplicate_hints_unnamed.php` lets a `duplicate` output hold at most a numeric score, so the row a staff member reads never names a case they may be excluded from (Q200). `tests/Database/AiSuggestionsTest.php` has the worker refused a hint naming a case, one with a case id beside a score, and one with a reference as the score; `tests/Staff/ExclusionLeakTest.php` "refuses a duplicate hint that would name the case, even from the table owner (TM-7.3)" and "never names the case in a duplicate hint on another case" for the excluded official and their manager. The officer finds the match by search and marks it through `cases.duplicate_suspicions`, which needs both cases visible.

### 5.8 TB8: notices leaving the GMS (AD6, AD8)

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-8.1 | I | An SMS, push or email reveals what the case is about | One generic, content-free template; a deny-list linter; discreet mode with a neutral sender (notifications design §1, §3, §5.2) | Low | Template linter in CI |
| TM-8.2 | I | **The notice tag weakens the receipt** | The tag is random and separate from the receipt (data model §3.1, notifications design §1.3) | Low | Tag generator test |
| TM-8.3 | I | A compromised sender reads every contact | It reads only contacts with a queued notice, through `identity.notification_contact`, and every read is audited (§6.7) | Low | Data model §11 test 13 |
| TM-8.4 | I | An aggregator or FCM keeps or leaks metadata (phone number + "GMS" sender) | Discreet mode; FCM carries only `{"t":"sync"}`; ntfy as an alternative; no content in any notice. The aggregator still knows that a number got a message from the GMS ⚠ needs legal confirmation (the DPIA covers the contract terms) | Medium | — |

- **Result (2026-12-13, #703): TM-8.4, no content in any notice.** `tests/Unit/TemplateLinterTest.php` holds every outside text to the template's variables and refuses the deny-list words (rule 3: category, office and place names, state labels, decision words), and `gms:notices-lint` re-checks approved templates (notifications design, Results #186 and #264). The push channel is not built, so the FCM payload `{"t":"sync"}` has no test yet; the aggregator's metadata is the DPIA's (⚠ needs legal confirmation).
- **Result (2026-12-13, #719): TM-8.1 and TM-8.2.** TM-8.1: `tests/Database/NoticeLintTest.php` runs the deny-list linter over the notice texts in all four locales and fails the command on a problem; `tests/Database/SendNoticesTest.php` "sends a due SMS to the opened contact with the generic text" and "sends the discreet text in discreet mode, with no case word". TM-8.2: `tests/Database/NoticeTagTest.php` "makes the tag from nothing", "draws tags evenly from the 32 characters, in every position, with few repeats" and "gives no link between one tag and the next".
- **Result (2026-12-13, #733): TM-8.3, the sender's reads.** `tests/Database/NoticeSenderTest.php` "the contact path" (data model §11 rule 13): `identity.notification_contact` "gives the sealed contact of a notice being sent, and audits the read without the value" and "gives each notice its own case's contact, never another case's". It refuses a notice that is not being sent, an unknown or push notice, and one claimed before the citizen turned the channel off or went discreet. It "stops after 600 reads in an hour", "is not open to the citizen site or staff", and the worker "never" reads the vault or the sender tables directly. The contact stays sealed; unwrapping it is OpenBao's (`contact-kek`), and that policy comes with the OpenBao adapter.

### 5.9 TB9: the citizen's device

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-9.1 | I | Someone with the phone opens the app and reads the case (AD6) | App lock (PIN or biometric), screenshot protection, no lock-screen preview, badge off in discreet mode (ADR-0009, notifications design §3) | Medium (a person who knows the app PIN) | App tests |
| TM-9.2 | I | A PWA draft is read from browser storage | Drafts encrypted with an in-memory key and cleared after submit; no receipt or PIN in storage (ADR-0021) | Low | Browser tests |
| TM-9.3 | I | The receipt copy SMS is read by someone else | Opt-in only, with a warning; never in discreet mode; useless without the PIN (notifications design §5.4) | Medium | — |

- **Result (2026-12-13, #703): TM-9.3, the receipt copy.** `tests/Database/ReceiptCopiesTest.php`: the copy is opt-in, one per case, only within the hour of filing ("takes a request only within the hour of filing"), "never offers a copy in discreet mode, chosen or by default", gives up once the case goes discreet, keeps the address sealed and forgets it once sent, and audits only the channel. The PIN never travels with it (notifications design §5.4).
- **Result (2026-12-15, #1038): TM-9.2, in a browser.** The citizen site keeps no draft in the browser at all: a form sent with no connection stays on the page (ADR-0021; Q267), so there is no draft to encrypt. `tests/prototype/citizen-storage-check.js` (CI job `prototype`, step "The citizen site keeps no receipt, PIN or draft on the device") runs the real `public/js/citizen.js` and `public/sw.js` in Chromium against a local server: the service worker installs; the track form, filled with a synthetic receipt, PIN and words, is sent with no connection and held, then sent once the connection is back; a page opened offline shows the offline page. After that, the receipt, the PIN and the words are in no `localStorage`, `sessionStorage`, IndexedDB database, cookie or Cache Storage entry (which holds only the offline pages and the site's own files), and in no file of the browser profile on disk once the browser is closed. Three changes were each caught before the check was kept: the script writing the held form to `localStorage`, pages sent without `no-store` (the disk cache then holds the receipt and the PIN), and a service worker that caches the pages it sees.
  - The check's pages carry the headers `NoStore` sends; `tests/Feature/Citizen/CitizenNoStoreRoutesTest.php` holds the two to each other, and holds every citizen route behind the receipt, the PIN or a sign-in to `NoStore`.
  - *Not yet:* the mobile app's storage (TM-9.1) waits for the app.

### 5.10 TB5, TB10, TB11: keys, supply chain, host

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-10.1 | I | A process uses a key it should not | Per-process OpenBao policies (architecture §7.2); keys never leave OpenBao | Low | Architecture §11 test 4 |
| TM-10.2 | E | A malicious dependency or a compromised CI injects code (AD8) | Lockfiles; Dependabot; SBOM; images signed; production deploys only from the in-country runner with two-person approval; GitHub holds no production secrets (ADR-0018) | Medium | CI checks |
| TM-10.3 | I | The host reads disks or backups (AD8, TB11) | LUKS disks; app-level encryption for P2/P3/evidence with keys the host never holds; backups encrypted with an offline key (H4, §7) | Medium (a host with hypervisor access can read memory: ASVS V11.7.1 gap) | — |
| TM-10.4 | T/R | A rogue admin deletes audit rows or edits the database directly (AD4) | Append-only grants; the audit chain with daily anchors kept **outside** the database (§7.7); OpenBao audit device; bastion sessions logged; two people for production deploys | Medium | `audit.verify` tests |
| TM-10.5 | I | Coercion to reveal an identity outside the law (AD9) | Unseal needs two people with step-up, and every attempt is audited; disclosure to outside bodies only through the two-person workflow and a legal order checked by counsel (LEG-21, LEG-41) ⚠ needs legal confirmation | Medium | Unseal tests |

- **Result (2026-12-13, #703): TM-10.3, keys the host never holds.** `tests/Unit/FieldCipherTest.php` checks the field encryption (a new envelope each time, bound to its column, a changed envelope refused), and `tests/Database/EvidenceTest.php` "stores only ciphertext, in quarantine, with the plaintext hash and an encrypted name". LUKS disks and backups under an offline key are the hosting annex's and ADR-0025's (proposed); they have no test in this repository. The memory gap (ASVS V11.7.1) stays.
- **Result (2026-12-13, #713): TM-10.4, audit rows.** `tests/Database/AuditChainTest.php` "refuses updates, deletes and truncation even to the owner", "denies every runtime role a direct insert, and the writer any read or change", and finds a changed row, a recomputed hash, removed rows and a moved chain head; `tests/Database/AuditAnchorTest.php` "catches a chain rewritten whole with recomputed hashes, through the anchors" and "catches anchors rewritten too, by someone without the signing key", with the signed export kept outside the database (§7.7). The OpenBao audit device, bastion logs and two-person deploys belong to the hosting annex.
- **Result (2026-12-13, #713): TM-10.5, unseal under pressure.** `tests/Database/VaultUnsealTest.php` "unseals once, to the requester, after a supervisor and the DPO approve with step-up", "keeps the requester and any one person from deciding alone", "expires an approval after 24 hours" and "checks the approvals again at read time, whatever the status says"; each step is an `identity.*` audit event, and the DPO's monthly report lists them (`tests/Staff/UnsealMonthlyReportTest.php`, §6.4). The legal-order rule for outside bodies is not built: §10 item 8 and LQ-12 stay open. ⚠ needs legal confirmation
- **Result (2026-12-15, #1044): TM-10.2, the CI half.** Writing the test found a hole: `deploy-staging.yml` runs on `workflow_run` of CI with `branches: [main]`, a filter on the branch *name*, which a fork's pull request from a branch called `main` also matches. Once CI passed on such a pull request, the deploy job would have checked out the fork's commit, run `composer install` on its `composer.json` and held the staging SSH key. It was not reachable only because `STAGING_HOST` is unset. The job now deploys a `workflow_run` only when the run was a `push` to `main` of this repository (`head_repository.full_name == github.repository`), and a manual run only from `main`. `tests/Architecture/WorkflowSupplyChainTest.php` holds every workflow to: `contents: read` at the top, no `pull_request_target`, that guard on the one `workflow_run` deploy, packages only from the lockfiles (`composer install`, `npm ci`; never `composer update` or `require`, `npm install`, yarn or pnpm), every action at a version tag or a full commit, nothing downloaded piped into a shell, and `composer audit` on every change and weekly from the lockfile. The old guard, an `npm install`, an action at `@main` and a `pull_request_target` trigger each fail it. Dependabot watching the lockfiles is `DependabotTest` (#815).
  - *Not yet:* the SBOM, signed images and the in-country runner with two-person approval (ADR-0018) wait for hosting (Q15, Q22, Q30). Actions are pinned to version tags, not full commits; a tag can be moved by its owner, so pinning to commits is a further step Dependabot can keep up to date.
- **Result (2026-12-15, #1046): TM-10.2, actions pinned to commits.** Every outside action in the four workflows (`actions/checkout`, `setup-node`, `setup-python`, `upload-artifact`, `cache`, `shivammathur/setup-php`, `gitleaks/gitleaks-action`) is now taken at the full commit its major tag pointed to on 15 December 2026, read with `git ls-remote`, with the tag in a comment (`@11d5960… # v4`), so a moved tag no longer changes what runs. Dependabot (github-actions, weekly) updates both the commit and the comment. `WorkflowSupplyChainTest` now fails a tag-only or branch reference, and a pinned commit with no `# vN` comment; putting `@v2` back and dropping a comment each fail it. The local reusable workflow (`./.github/workflows/ci.yml`) is our own code and stays a path.
- **Result (2026-12-16, #1066): the pinned actions moved to their current majors.** Dependabot proposed `actions/checkout` v7.0.1, `setup-node` v7.2.0, `setup-python` v7.1.0, `upload-artifact` v7.0.2 and `gitleaks/gitleaks-action` v3.0.0 (#1056, #1057, #1058, #1059, #1061). Before any was taken, `git ls-remote` confirmed that each pinned commit is the one its tag points to. The pins are applied in one change with the full version in the comment (`# v7.0.1`), and `WorkflowSupplyChainTest` passes on them. The five Dependabot pull requests are closed as superseded.
- **Result (2026-12-24, #1083): `shivammathur/setup-php` moved to 2.41.0.** Dependabot proposed it (#1071). Before it was taken, `git ls-remote` confirmed that `c91f2a269170e088f7ac26baf75b2ed61772ce8a` is the commit both `2.41.0` and `v2` point to. The pin and its `# v2` comment are applied in `ci.yml`, `deploy-staging.yml` and `security-audit.yml`, identical to Dependabot's change.

## 6. Special topics

### 6.1 DEV-1: the receipt deviation (ADR-0017)
**Deviation entry for the ASVS register:**

| Field | Value |
|---|---|
| Requirements | **V11.5.1** (128-bit non-guessable strings). **V6.5.2** for the receipt half: the PIN half is met with Argon2id and a salt |
| What we do instead | 16 Crockford base32 characters from a CSPRNG (≈80 bits) + a check character + a PIN |
| Why | Citizens copy the receipt by hand, and many have low literacy; a lost receipt cannot be recovered (ADR-0017 context) |
| Accepted by | Obssa at Gate 0 (2026-12-09), ADR-0017 |
| Review | At each yearly security review, and at once if the alert in control 5 fires |

**The six compensating controls and their tests:**

| # | Control (ADR-0017) | Implementation | Tests (Phase 1B) |
|---|---|---|---|
| 1 | CSPRNG, 16 characters, check character | `random_bytes`, Crockford alphabet, check character mod 37 | 1a. 10⁶ generated receipts: no duplicates, and the character frequencies pass a chi-square test. 1b. Every single-character typo and every swap of adjacent characters is caught by the check character. 1c. Semgrep: no `rand`/`mt_rand` in receipt code |
| 2 | Lookup by HMAC-SHA256 with a pepper in the key manager | OpenBao Transit `hmac` with key `receipt-pepper`; the pepper never leaves OpenBao; the hash stores the key version (§7.4) | 2a. A database dump alone cannot confirm a known receipt: test that no stored column equals a plain SHA-256 of it. 2b. Only `citizen-web` may call `hmac` on that key (policy test) |
| 3 | PIN with Argon2id and a per-record salt | `password_hash(PASSWORD_ARGON2ID)` with parameters tuned to about 250 ms on the production VM | 3a. The stored PIN hash has the Argon2id prefix and parameters. 3b. A wrong PIN takes the same time as a right one (±10 %) |
| 4 | Lockout: 5 failures → 15 minutes, then exponential; staff cannot unlock | Counter in `identity.receipts` (known) or Valkey (unknown, TM-3.2) | 4a. The 6th attempt is refused even with the right PIN. 4b. The lock lifts after 15 minutes and doubles after the next 5 failures. 4c. No staff action or route can reset a lock. 4d. Unknown receipts lock the same way, with the same message |
| 5 | A deviation-monitoring alert on distributed guessing | A global PIN-failure rate and a count of receipt lookups that match nothing, per 5 minutes; alert at 5× the 7-day baseline | 5a. Synthetic guessing on staging raises the alert within 10 minutes. 5b. The alert reaches the on-call officer (Alertmanager) |
| 6 | Help citizens keep the receipt | Save as image or PDF; opt-in SMS or email copy; storage in the app (notifications design §5.4) | 6a. The PDF and the image contain only the receipt, the notice tag and instructions, with no case content. 6b. The SMS copy is never offered in discreet mode |

**Built (2026-12-10, #64):**
- **Controls 1–4** are in place (`database/README.md`, "The receipt credential"). Their tests:
  - **1a:** 50,000 receipts with a chi-square check, instead of 10⁶, to keep CI fast.
  - **1b:** every substitution and swap of neighbours, on 25 receipts.
  - **1c:** Pest's security preset bans `rand` and `mt_rand` throughout `app/`.
  - **2a, 3a, 4a–4d:** in `tests/Database/ReceiptCredentialTest.php`.
- **Still to build:**
  - **2b,** the OpenBao policy: comes with the OpenBao adapter
  - **3b,** a timing test
  - **control 5,** the alert: Lane 2, observability
  - **control 6,** keeping the receipt: Lane 2 screens

- **Result (2026-12-13, #639): test 3b.** `tests/Database/ReceiptPinTimingTest.php`.
  - *Counted:* a right PIN, a wrong PIN and an unknown receipt each make exactly one Argon2id check, against a hash with the same parameters as a stored PIN hash. While a receipt is locked, known or unknown, no check is made. So the time of an answer tells a guesser neither whether the PIN was right nor whether the receipt exists.
  - *Measured:* at a cost near production (19 MiB, two passes), the median times to check a right and a wrong PIN, over 11 interleaved rounds, are within 10% of each other.
  - Four faults put into `OpenReceipt` on purpose were each caught: no work for an unknown receipt, a cheaper dummy hash, and a check made while a known or an unknown receipt is locked.
  - The same measurement at the production cost, on the production VM, waits for staging (Q30).

**Residual:** an attacker needs both a database copy and use of OpenBao's `receipt-pepper` key to attempt offline guessing, and then still faces about 2⁸⁰ receipts per PIN combination. Online guessing is bounded by control 4. Rated **Low**.
- **Result (2026-12-13, #717): control 5, the guessing alert in the GMS.** `identity.receipt_guesses` counts, per 5 minutes, the wrong PINs checked on known receipts and the receipt lookups that matched nothing, inside `citizen.receipt_attempt` and `citizen.receipt_lookup`, so the citizen site makes no extra call and a right and a wrong PIN still take the same time. It holds counts only. Administrators get a system alert `receipt_guessing` when a 5-minute bucket of the past hour reaches five times the usual bucket of the 7 days before, and at least 20 (Q199). `tests/Database/ReceiptCredentialTest.php` "counts each wrong PIN checked and each receipt that matches nothing" and `tests/Database/StaffSystemAlertsTest.php` (three tests; 11 mutations caught). Still to come: 5a on staging and 5b, the page to the on-call officer through Alertmanager (Q30).
- **Result (2026-12-13, #723): control 6a, the saved receipt sheet.** `POST /api/v1/receipts/sheet` (`App\Actions\Intake\ReceiptSheet`) gives an A5 PDF with the receipt, the notice tag when given, and how to keep and use them; no PIN and nothing about the case (Q201). It runs no query, so it cannot tell a known receipt from an unknown one (TM-3.2). `tests/Database/ReceiptSheetTest.php`: "prints the receipt and the tag, escaped, with no PIN field and nothing about a case", "runs no query, so it cannot tell a receipt that exists from one that does not (TM-3.2)", "serves the sheet on /api/v1 as a PDF in the asked language, never cached", and refusals of a mistyped receipt or a bad tag. An image of the receipt is not made (Q201).

### 6.2 DEV-2: the staff second factor (LEG-39 vs ADR-0023)
- **The conflict.** ASVS **V6.3.3** at L3 requires that one factor is **hardware-based**, and LEG-39 asks for a phishing-resistant factor for admins and identity-vault roles. ADR-0023 ships **TOTP** at launch, with passkeys in v1.1.
- **The risk.** A TOTP code can be phished in real time (TM-4.2). Here that is harder than usual, because the staff host is reachable only through the VPN.
- **Proposal (Q38):** issue **FIDO2 hardware security keys** before go-live to the roles that can do the most harm:
  - administrators
  - the DPO
  - unseal approvers
  - the Grievance Office head and their deputy

  That is about 10–20 keys. Everyone else keeps TOTP (L2) until passkeys arrive in v1.1. This needs:
  - a maintained WebAuthn package that passes review in the Phase 1B skeleton
  - the client's agreement to buy the keys

  If both are in place, a new ADR supersedes ADR-0023 on this point. If not, DEV-2 stands as a recorded deviation, with these compensating controls:
  - the VPN-only staff host
  - step-up for every sensitive action
  - two people for unseal, export and purge
  - an alert on step-up from a new network

### 6.3 Filament's direct model access (TM-5.2)
Filament reads Eloquent models directly, not through our API. Every place Filament can query is a possible leak:

| Filament feature | Risk | Rule |
|---|---|---|
| Resource tables and filters | Rows from cases the user is excluded from | The global exclusion scope on every case-linked model, plus RLS underneath |
| **Global search** | Titles and snippets of excluded or senior-official cases | Global search **off** for case-linked resources; staff use the search page, which runs through the same scope (ADR-0005) |
| Relation managers | Child rows (notes, messages, evidence) through a parent | Child models carry the same scope; RLS joins to the case (data model §5.2) |
| `Select` and option lists | Names of officials or cases in dropdowns | Option queries go through the scope; official lists come from the directory, not from cases |
| Exports and bulk actions | Mass extraction | Off by default (ADR-0022 rule 4); allowed only as actions with step-up and audit |
| Database notifications | A notification about an excluded case | The sender checks exclusion (notifications design §6) |
| Attachments and file columns | Direct object URLs | No public URLs; downloads only through the audited action |
| Livewire component state | Hidden model data in the page payload | Properties hold ids only; sensitive fields are loaded by the reveal action |

**Architecture tests** (architecture §11) fail if a case-linked resource enables global search or a bulk action without an allow-listed action class. The **leak tests** run each feature above against a seeded case with an excluded user.

**Result (2026-12-13, #683): global search, database notifications and broadcasts are off by name.** The GMS has no Filament resources (`tests/Architecture/FilamentWritesTest.php`), so global search had nothing to search, but both panels still carried Filament's default search provider and broadcasting. Both panel providers now call `globalSearch(false)`, `databaseNotifications(false)` and `broadcasting(false)`.
- `tests/Staff/PanelFeaturesOffTest.php`: both panels have no search provider, no database notifications, no broadcasts and no resources; My work and an admin page carry no global search field and no database-notifications component. It fails when the staff panel's lines are taken out.
- `tests/Architecture/FilamentSearchTest.php`: no relation manager, no global search provider, and no use of Filament's global search or database-notifications components in App. It fails on a relation manager.
- Staff search stays on C04, through the same scope (ADR-0005). Bulk actions: FilamentWritesTest item 2.
- **Result (2026-12-13, #715): §10 item 6, each Filament upgrade.** `tests/Architecture/FilamentUpgradeReviewTest.php` holds the Filament and Livewire versions last reviewed against this table (Filament 5.12.5, Livewire 4.4.12) and fails when `composer.lock` moves one of them, drops one, or adds a package that requires Filament or Livewire (a plugin). Its header lists the review: the release notes since the reviewed version, `tests/Staff/ExclusionLeakTest.php`, `tests/Staff/PanelFeaturesOffTest.php`, `FilamentSearchTest` and `FilamentWritesTest`, then a new list and a Result here. Composer packages are not in Dependabot, so upgrades are made by hand and meet the test in CI. Item 6 stays Medium: the review is by people.
- **Result (2026-12-13, #729): Livewire component state.** `tests/Architecture/LivewireStateTest.php` checks every page and component under `app/Filament`. Each public property the GMS declares is a typed string, int, float or bool, so no model, collection, array or untyped value can carry case data into the Livewire snapshot. The properties Filament's and Livewire's own traits add, such as table filters and search, are left to the upgrade review above. The test names each bad property. It checks itself against a page with an array, a model and an untyped property, and fails when an array property is added to `CasePage`. Today the pages hold only ids, filters, page numbers and messages.
- **Result (2026-12-16, #1050): the browser can no longer change what a page set itself.** A public Livewire property comes back from the browser on every request and could be changed there: an id, a filter or a result the page set for itself would then point an action at another case or show another figure. The database already refuses what the staff member may not do (the desk scan, for one, only reaches a case the same clerk filed in the last 30 minutes), but the page should not take the change at all. Every public property a GMS page declares now carries `#[Locked]` (the audit log's paging, the AI governance period, the desk filing's last case, the call-back number shown, the DPO's report month, the dashboards' build time), except three the person really chooses, each named with its reason in the test: the two password fields of the invitation page, which a form binds and checks, and the holiday calendar's year, which only picks the year shown. A browser that changes a locked property gets an error and nothing runs; the tests that changed the desk filing's case and the report month by hand now expect that refusal, and still show the database guard and the page's own month check behind it. `tests/Architecture/LivewireStateTest.php` "locks every public property a GMS page sets itself, so the browser cannot change it (issue #1050)" fails on a new unlocked property, and "bounds every text field of both panels: a length, a pattern, a number or the same as a bounded field" fails on a `TextInput` or `Textarea` with no upper limit (ASVS 5.0 V2.2.1).
- **Result (2026-12-16, #1064): Filament 5.12.6 and Livewire 4.4.13 reviewed under §10 item 6.** The PHP and Blade diff from 5.12.5 and 4.4.12 was read against this table, leaving out the language files and built assets, and with the `declare(strict_types=1)` lines that 5.12.6 adds set aside. Nothing new queries a model by itself, and no download route, notification, broadcast, Livewire state or sign-in path is added. Export download checks, sign-in rate limits, the second factor and recovery codes are unchanged. Filament's own search now lowercases in SQL, with the term still a bound parameter; the GMS never reaches it, because it has no resources, relation managers or relationship selects, global search is off, and every table reads `records()` with the app's own search. Livewire now reads a path the browser sends only through its synthesizers, and a request header no longer stops a redirect made in `mount()`; both narrow what a request can do. The files that call the app's closures and format their values stay without `strict_types`, so typed closures such as `fn (int $state)` behave as before. Only the 11 Filament and Livewire packages move; the other packages in Dependabot's #1060 are left to their own updates. `FilamentUpgradeReviewTest` now holds 5.12.6 and 4.4.13, and the full suite passes on them, `ExclusionLeakTest`, `PanelFeaturesOffTest`, `FilamentSearchTest` and `FilamentWritesTest` included.

### 6.4 Break-glass unseal (AS1)
The flow is in domain model §4.2, data model §5.4 and architecture §8.3.

| Threat | Control | Test |
|---|---|---|
| One person unseals alone | Supervisor + DPO approvals, neither the requester, each with a fresh TOTP step-up (DEV-2: hardware keys proposed) | Data model §11 test 6 |
| Approvers rubber-stamp | The request carries a reason code and free text, shown to both approvers. Every unseal is listed on the DPO's monthly report and the D17 audit screen | — |
| The revealed identity spreads | Shown once on C12; never stored in a session, log, export or notification; the page is `no-store`; copying is not blocked (it cannot be), but the view is audited | Pest tests on C12 |
| Reuse of an approval | The request is single-use and expires 24 hours after the second approval | Data model §11 test 6 |
| A colluding supervisor and DPO | Both are named in the audit; the chain is anchored outside the database. ⚠ needs legal confirmation: whether unseal also needs a written order (LQ-12, LEG-21) | — |

**Built (2026-12-10, #74):**
- **Two people, step-up, single use and expiry** are enforced in the database (`database/README.md`, "Confidential filing and unseal"):
  - the requester and any one person cannot decide alone
  - each approval spends a step-up grant for the case
  - the read is single-use, for the requester only, within 24 hours of the second approval
  - the approvals are checked again at read time
- **Data model §11 test 6** is `tests/Database/VaultUnsealTest.php`.
- **The vault KEK split:** the citizen site seals with `vault-kek` and `contact-kek` and never unwraps.
- **Call-back numbers (ADR-0036 part c2, Q293):** sealed by the citizen site under `callback-kek`; the staff site unwraps one only when an intake clerk of a regional office shows it on the call-backs page, and each showing is an audit event. Closing a request, or 14 days without one, wipes the number.
- **Still to build:**
  - the OpenBao policy that enforces that split: comes with the OpenBao adapter
  - the C12 screen and its `no-store` page
  - the reason-code list
  - the DPO's monthly report

**Result (2026-12-13, #681): row 3, the revealed identity is kept nowhere.** `tests/Staff/UnsealPageTest.php` "keeps the revealed identity out of the session, the log, notifications, queued jobs and every table (threat model §6.4)" takes a request through both approvals to the one view, then reads:
- the session;
- every log message (a listener on `MessageLogged`, which hears a control line);
- Filament's pop-up notifications, which Filament keeps in the cache until the browser pulls them (the two "Saved" are there; nothing with the name);
- outside notifications and mail (none), and the queued jobs;
- every table in the database, each row read whole as text (the case's description is found; the name and the person filed for are not: they are only in the vault, sealed).

It fails when the page logs the name, puts it in the session, shows it in a pop-up, or writes anything to a table. The earlier lines of this section that list the C12 screen, its `no-store` page, the reason-code list and the monthly report as still to build are out of date: they are built (#544, #546, #590; §11 item 4 below lists their tests). The OpenBao policy is still to build.

**Result (2026-12-13, #703): row 2, approvers rubber-stamp.** `tests/Staff/UnsealMonthlyReportTest.php` "lists every request asked in the chosen month, with what became of them, for the DPO" and "gives the report to the DPO alone" (#590, Q180); `tests/Staff/UnsealPageTest.php` "labels the reasons, and shows an unknown code as itself", so both approvers see the reason code with the free text. Whether the approvers look at it is a matter for audit, not a test.

### 6.5 The staff site's CSP (`unsafe-eval`)
- **The citizen site** runs a strict CSP: nonces, `'self'` only, no `unsafe-eval`, no `unsafe-inline`.
- **The staff site** runs Filament, which uses Livewire and Alpine.js. Alpine's standard build evaluates expressions with `new Function`, which needs `unsafe-eval`. Alpine also offers a CSP build that avoids it. ⚠ Whether Filament 5's components work with a CSP-safe Alpine has to be verified in the Phase 1B skeleton.
- **Decision rule:**
  1. Use the CSP-safe build if the Filament components we use work with it.
  2. If not, allow `unsafe-eval` **on the staff host only**, with:
     - nonces for every script
     - no `unsafe-inline` for scripts
     - no third-party origins
     - `frame-ancestors 'none'`
     - output escaping by Blade and Filament
     - no user-supplied HTML anywhere in Filament views (rich text sanitised, Markdown subset)
     - the VPN-only host
  3. Record the exception in the ASVS mapping (V3.4.3 `partial`) and re-check it at each Filament major release.
- **Result (2026-12-10, #47):** rule 1 fails, so rule 2 applies.
  - **Checked:** Filament 5.12.5 and Livewire 4.4.12, with `livewire.csp_safe` on. Filament's templates call `JSON.parse` inside Alpine expressions, which the CSP-safe build cannot evaluate ("Undefined variable: JSON"). Sign-in stops at the TOTP step.
  - **Staff policy** (`App\Http\Middleware\SecurityHeaders::staffPolicy`):
    - `script-src 'self' 'nonce-…' 'unsafe-eval'`, so scripts still need the nonce and `unsafe-inline` is not allowed for scripts;
    - `style-src 'self' 'unsafe-inline'`, because Filament sets inline style attributes and `<style>` elements without a nonce;
    - everything else as strict as the citizen policy.
  - **Verified in Chromium:** sign-in with password and TOTP, and the forced MFA set-up page, raise no CSP violation and make no request to another origin.
  - **Tests:** `tests/Feature/SecurityHeadersTest.php` fails if `unsafe-eval` or `unsafe-inline` reaches the citizen policy, or if `unsafe-inline` reaches the staff `script-src`.

### 6.6 Deadline tampering (from the [SLA design](sla-escalation.md) §10)

| Lever | Abuse | Control |
|---|---|---|
| Declaring a shutdown | Pausing every clock to hide breaches | Grievance Office head or named deputy only, with step-up; backdating capped at 72 hours (CHECK); backdated starts shown as such in reports; a daily reminder after 7 days (SLA design §7, data model §3.3) |
| Editing holidays | Adding a "holiday" to stretch working-day clocks | A second person confirms (CHECK); deadlines never move earlier than the date shown; every change audited |
| Extensions | Repeated extensions to avoid a breach | An interim reply is required first; approver levels enforced by CHECK and trigger; at most 2 without L3; `met_original` never changes, so statistics still show the original miss |
| Changing urgency or category | Moving a case onto a slower clock | Supervisor confirmation with a reason; the deadline is recomputed from the original start |
| Editing clocks directly | — | `sla` tables written only through actions; `gms_staff` has no `UPDATE` on `due_at` outside them (data model §5.1) |

### 6.7 The notification contact path (AS2)
- **Design:** data model §5.4 and architecture §8.2. The `sender` alone holds `contact-kek`. `identity.notification_contact` returns a contact only for a row that is `sending`, and every read is an audit event.
- **Residual threats:**
  - **A sender bug that loops** would read many contacts. Mitigation: a per-hour cap on `contact.resolved` events, with an alert and an automatic pause of the queue.
  - **An insider who can insert outbox rows** could make the sender read a chosen contact. Mitigation: `gms_staff` cannot insert outbox rows directly; only actions do, and each row ties to an audited event on its case.
- **Result (2026-12-13, #671): the alert (§11 item 5).** The cap and the pause were built with the sender (#146, #148): `identity.notification_contact` refuses with 53400 once 600 contacts were read in the past hour, and `SendNotices` stops its batch at that refusal. Nobody was told. Migration `2026_12_10_015800_alert_on_contact_read_cap.php` adds the system alert `contact_reads_capped` for administrators and the DPO: dated at the last read in the past 24 hours that brought the hour up to it to 600, with the reads in those 24 hours, and no case or contact. `tests/Database/StaffSystemAlertsTest.php` "tells administrators and the DPO for 24 hours …" and "shows administrators the cap reached …"; both failed before the migration. The pause stays the rolling refusal; whether the queue should stay paused until someone acts is Q189.

### 6.8 RLS performance and the exclusion re-check
- **Performance:** `cases.staff_can_see` runs per row.
  - **Indexes:** `case_exclusions (case_id, staff_id)` as the primary key; `staff_scopes (staff_user_id, office_id)`; `role_assignments (staff_user_id, scope_kind)`.
  - **Target:** a 50-row case list over **200,000** synthetic cases at p95 < 200 ms on staging-class hardware (A17).
  - **If that fails:** a `cases.visibility (staff_id, case_id)` table kept by triggers, with RLS reading only that table. That is a data model change, recorded in a follow-up.
- **Re-check:** exclusions are recomputed:
  - in the same transaction as any directory change that affects them: a new supervisor, an official moving offices, a new conflict declaration
  - nightly, by a full re-check that compares the stored sets with recomputed ones and alerts the DPO on any difference
- **Result (2026-12-13, #665): the re-check, part a.** Migration `2026_12_10_015600_inherit_and_recheck_exclusions.php` and `gms:exclusions-check`, nightly at 02:25 on the worker. It derives every case's exclusions again, repairs any drift, writes one `case.exclusions_repaired` audit event per repaired case (counts only), and records the run in `cases.exclusion_checks`. The DPO alert is part b. Writing it found a leak: a split part or a retaliation follow-up kept the exclusions copied when it was made, so a new line manager of the original's official could open it, and naming a party on a part dropped them. Exclusions of such a case now also come from every case it was made from (Q188). `tests/Database/ReportedPartyTest.php` covers both: "keeps a split part and a retaliation follow-up excluded as their original is …" failed before the migration, with the old manager still excluded and the new one not; "repairs drift each night …" and "runs the re-check only as the worker …" cover the check.
- **Result (2026-12-13, #667): the DPO alert, part b.** Migration `2026_12_10_015700_alert_dpo_on_exclusion_drift.php`: the DPO's notification centre shows `exclusion_drift` for each run in the past 7 days that repaired a case, with the cases checked and repaired, and no case or person. `tests/Database/StaffSystemAlertsTest.php` "tells the DPO of each exclusion re-check …" and "shows the DPO a real run …"; both failed before the migration.

### 6.9 The shared phone and discreet mode (AS6, AD6)
Covered by TM-8.1, TM-9.1 and TM-9.3. One more rule: **a citizen can switch discreet mode on at any time**, and doing so immediately cancels any queued external notice for their cases that is not in discreet form.

## 7. Keys

### 7.1 The key manager
**Choice: OpenBao** (the open-source fork of HashiCorp Vault, under the Linux Foundation, MPL-2.0), as a 3-node Raft cluster in zone Z6 (architecture §5).
- **Why:** it is self-hosted and in-country (D3). It has a Transit engine for wrap, unwrap, HMAC and sign, so keys never leave it (ASVS V13.3.3). It has per-path policies, so one process can be "wrap only" (architecture §7.2), and audit devices.
- **Unsealing** uses Shamir's scheme, 3 of 5 shares, held by named people (§7.3). If the host offers an **HSM**, OpenBao can use it for auto-unseal. ⚠ Check that the OpenBao release we deploy supports the host HSM's interface (PKCS#11 or a cloud KMS API) before relying on it.
- **Fallback:** if OpenBao cannot be operated, use the host's HSM directly through PKCS#11 for the KEKs. That would need a new adapter behind the `KeyManager` port, and no other code change.

### 7.2 Inventory (ASVS V11.1.2)

| Key | Type | Location | Used by (architecture §7.2) | Protects |
|---|---|---|---|---|
| `receipt-pepper` | HMAC-SHA256, 256-bit | OpenBao Transit | `citizen-web` (hmac) | AS3 |
| `blind-index` | HMAC-SHA256, 256-bit | OpenBao Transit | `citizen-web`, `staff-web` (hmac) | P2 lookups |
| `p2-kek` | AES-256-GCM | OpenBao Transit | `citizen-web`, `staff-web`, `sender` | P2 fields |
| `vault-kek` | AES-256-GCM | OpenBao Transit | `citizen-web` (wrap), `staff-web` unseal (unwrap) | AS1 |
| `contact-kek` | AES-256-GCM | OpenBao Transit | `citizen-web` (wrap), `sender` (unwrap) | AS2 |
| `callback-kek` | AES-256-GCM | OpenBao Transit | `citizen-web` (wrap), `staff-web` call-back showing (unwrap, audited) | AS2 |
| `evidence-kek` | AES-256-GCM | OpenBao Transit | `citizen-web`, `staff-web`, `scanner` | AS5 |
| `audit-anchor` | Ed25519 | OpenBao Transit | `workers` (sign) | AS7 |
| `sms-inbound` | HMAC-SHA256, 256-bit | OpenBao Transit | `citizen-web` (hmac) | The 24-hour replay record of SMS message ids (ADR-0036; #1010) |
| `sms-stop` | HMAC-SHA256, 256-bit | OpenBao Transit | `citizen-web` (hmac), `sender` (hmac) | The numbers that replied STOP, kept only as this hash (ADR-0036; #1016; Q291) |
| `proof` secret | HMAC-SHA256, 256-bit | A table readable only by the `citizen.*` owner role, set by the deploy step from OpenBao | PostgreSQL functions | `proof` tokens |
| `backup` | age X25519 | Public key on the database host; private key offline (§7.3) | Backup job | Backups |
| TLS keys | ECDSA P-256 | Edges; internal CA in OpenBao PKI | nginx, services | Transport |
| Staff TOTP secrets | 160-bit random | `access` (P2) | `staff-web` | AS8 |
| Data keys | AES-256-GCM, one per row or object | Wrapped next to the data | All, after unwrap | Everything above |

**Discovery (V11.1.3):** a Semgrep rule set lists every call to `openssl_*`, `sodium_*`, `hash_hmac`, `random_bytes`, `password_hash` and the `KeyManager` port. CI fails if a call appears outside the allowed classes.
- **Result (2026-12-13, #669): the rule is a Pest test, not Semgrep.** `tests/Architecture/CryptoDiscoveryTest.php` tokenises every PHP file under `app`, `bootstrap`, `config`, `database` and `routes`. It lists each file's calls to `openssl_*`, `sodium_*`, `hash_hmac`, `hash_hkdf`, `random_bytes`, `random_int`, `password_hash` and `password_verify`, and its use of the `KeyManager` port. The list must equal a reviewed inventory of 28 files, each with a note on what the call is for. It runs in the existing test job, so CI needs no new tool. A call in a new file and a new kind of call in a listed file, both added on purpose, were each caught. Plain digests (`hash`, `hash_equals`) are not listed, as they hold no key and make no secret.

### 7.3 Custodians
- **OpenBao unseal shares:** 5 people, 3 needed, with no two from the same chain of command (Q40). Suggested holders: the lead engineer, a second engineer, the DPO, the client's ICT head, and a sealed copy in the President's Office safe.
- **Backup private key:** two sealed copies, held by two of the same people, stored apart (one in Addis, one in Harar).
- **Changes of custodian** re-key the shares (`operator rekey`) and are recorded in the audit log by the DPO.

### 7.4 Rotation (ASVS V13.3.4, V13.1.4)

| Key | Rotation | How |
|---|---|---|
| `p2-kek`, `vault-kek`, `contact-kek`, `evidence-kek` | Yearly, and at once on suspected compromise | New Transit key version; new writes use it; a background job rewraps data keys (`rewrap`). Old versions are retired once nothing uses them. Data is never decrypted in bulk |
| `receipt-pepper`, `blind-index` | Only on suspected compromise | HMACs cannot be recomputed without the plain value. New lookups store the new version; at each successful sign-in the stored hash is replaced. Both versions are tried during lookup until the old one has no rows left or its cases reach retention |
| `proof` secret | Monthly | Two secrets are active at once, so tokens issued under the old one stay valid until they expire (≤ 15 minutes) |
| `audit-anchor` | Yearly | The new public key is written into the next anchor; old public keys stay published with the anchors |
| `backup` | When a custodian changes, and every 2 years | New recipient for new backups; the old private key is kept until the old backups expire |
| TLS | 90 days (automated) | Internal CA; public certificates by ACME or the domain's CA |
| Service credentials (database, Valkey, object store) | Short-lived from OpenBao where possible, otherwise every 90 days | OpenBao database secrets engine |

### 7.5 The `proof` secret
- `proof = HMAC(secret, receipt_id or account_id ‖ case_id ‖ expiry)`, with a 15-minute expiry.
- The secret lives only where the `citizen.*` functions can read it, so the citizen site cannot mint proofs (TM-2.2).
- If the database itself is compromised, the attacker already has the data, so the secret adds nothing for them.

### 7.6 Cryptographic agility and post-quantum plan (V11.1.4, V11.2.2)
- **Every wrapped value and hash stores its `key_id` and version** (data model §4). An algorithm can then change per key without a flag day.
- **Symmetric choices** (AES-256, SHA-256, HMAC-SHA256, Argon2id) are already considered adequate against quantum attacks at these sizes.
- **Exposed to quantum attack:** TLS key exchange, and Ed25519 and ECDSA signatures (the anchors and the internal CA).
  - **Plan:** enable hybrid ML-KEM key exchange at the edges once the OpenSSL and nginx versions we run support it.
  - Move anchor signatures to ML-DSA when OpenBao supports it.
  - Re-check yearly.

### 7.7 Anchoring the audit chain
The latest audit hash is anchored every day (data model §8) in three places that a database administrator cannot all reach:
1. **A signed anchor file** (`audit-anchor` key), stored with the backups at DR and offline in Harar.
2. **A digest e-mail to the DPO** through the GMS mail relay. The DPO keeps it outside the GMS.
3. **Proposed:** the daily hash, published on the public transparency page (screen A28). A hash reveals nothing. Anyone who saved an old page can then prove that history was rewritten. This is a product decision for the transparency page (Lane 2).

`audit.verify` runs nightly and compares the recomputed chain with all three.

## 8. Resource-heavy features (ASVS V15.1.3)

| Feature | Why heavy | Defence |
|---|---|---|
| Uploads and scanning | Large files, CPU-bound parsing | Size and quota limits; the scan queue with fixed concurrency; scanner VMs separate |
| Search (full-text, trigram, vector) | Wide queries over all cases | Minimum query length; result caps; per-user rate limit; statement timeout for `gms_staff` |
| Exports and reports | Large reads | Only as queued actions with step-up; nightly analytics read models (`analytics.*`) |
| AI calls | CPU per call | Queued; per-capability switches; timeouts; the system works without AI (ADR-0012) |
| Argon2id PIN checks | CPU per attempt | Lockout and rate limits; parameters sized to the VM |
| Notification bursts after a shutdown | SMS route flooding | Coalescing and batched sending (notifications design §7.4) |
| `audit.verify` | Full chain scan | Nightly, incremental from the last verified id |

- **Result (2026-12-13, #739): §8, staff search and statement timeouts.** The minimum length (2 characters) and the result cap (100) were already in `cases.search_cases` (#242). New: `database/sql/roles.sql` gives `gms_staff` a 30 s statement timeout and a 60 s idle-transaction timeout, and `gms_citizen` 15 s and 30 s; the worker and report roles have none (Q204, working values). `SearchCases` sets its own 5 s timeout for its transaction, and a cancelled search becomes `SearchTimedOut`. The C04 page runs at most 60 searches a minute for each staff member, counted by their id, then runs none and says to wait; a stopped search says to add words or choose a state. Tests: `tests/Database/RolesTest.php` "gives the two sites a statement timeout …"; `tests/Database/CaseSearchTest.php` "runs the search under its own statement timeout …" and "stops a search that runs past its timeout …", with a search function made slow inside the test; `tests/Staff/SearchPageTest.php` "runs at most the searches a minute each person has …" and "says when the database stopped a search …". Removing the timeout line, or the count of a search, each failed these tests.
- **Result (2026-12-13, #741): §8, notification bursts after a shutdown.** `messaging.claim_notices` now claims nothing on a channel a declared shutdown stops (an `sms` shutdown stops SMS; `internet` or `both` stops every channel; Q205), and an event joins any notice of the case still queued, so a case gets one notice per channel when the shutdown ends. The sender sends at most 50 a minute per channel (`gms:notices-send --limit`). Tests: `tests/Database/NoticeSenderTest.php`, "a declared shutdown (#741, Q205)" (4 tests), and `tests/Database/NotificationOutboxTest.php` "adds events to a notice that is due but still queued …". Claiming on every channel again, with the old join rule, failed 3 of them.

## 9. Log inventory (ASVS V16.1.1)

| Log | Layer | Contents | Never contains | Where | Who reads | Kept |
|---|---|---|---|---|---|---|
| Audit chain | Application (PostgreSQL) | Who, what, which case, when; staff IP at sign-in and step-up | Citizen IP or user agent, case text, contact data | `audit.events` | Auditors, the DPO, supervisors for their scope (RLS) | Per case retention class (DPIA, #14) |
| App log | Laravel | Errors and warnings, request ids, job ids | Citizen IP, user agent, receipt, PIN, names, phone numbers, case text (allow-list scrubber, ADR-0015) | Loki (Z8) | The GMS team | 30 days |
| Error tracking | GlitchTip | Exceptions after scrubbing | As the app log | Z8 | The GMS team | 30 days |
| Edge, citizen host | nginx | Status, path template, timing | Client IP, user agent, query strings | Loki | The GMS team | 14 days |
| Edge, staff host and VPN | nginx, WireGuard | Client IP, path, peer | Request bodies | Loki | The GMS team, auditors | 90 days |
| OpenBao audit | OpenBao | Operation, path, accessor (HMAC'd values) | Plain key material | Local file → Loki | The GMS team, auditors | 1 year |
| Bastion | OS | SSH sessions, commands | — | Loki | Auditors | 1 year |
| Delivery attempts | Application | Provider ids, status | Message text, full numbers | `messaging.delivery_attempts` | The GMS team | 90 days (notifications design §7.5) |

The retention periods above are working values, to be confirmed in the DPIA (#14).

- **Result (2026-12-13, #693): TM-1.1 and the app log, the scrubber.** ADR-0015's allow-list scrubber did not exist; an error's message, its context and the shared context went to the log as they were, and a database error's message holds the values bound to its query. `App\Support\Logging\ScrubbingLogProcessor` now wraps Laravel's context processor, which Laravel adds to every channel it builds, so every record is cleaned before a handler sees it (`LogScrubber`). Context and extra fields not on the allow-list (`exception`, `request_id`, `job`, `job_id`, `queue`, `attempts`, `count`, `status`, `duration_ms`) are written as `[scrubbed]`, and no array or object is written. Addresses, Ethiopian phone numbers, email addresses, receipts, runs of seven or more digits and tokens of 16 or more letters and digits are masked in the message and the fields left. An exception is written as its class, cleaned message, place and frames without arguments; a database error with its SQL and placeholders and the first line of the server's message, without PostgreSQL's DETAIL. `tests/Feature/LogScrubberTest.php` (5 tests); `tests/Database/NoClientTraceTest.php`'s probe now writes its planted line past the scrubber. Free text that is not shaped like any of these (a name, case text) is kept out only by the allow-list and by the code not putting it in a message (Q192). GlitchTip, when it is added, needs the same rules in its own SDK (Q192).

## 10. Residual risks and decisions needed

| # | Residual risk | Rating | Decision or action | Owner |
|---|---|---|---|---|
| 1 | TOTP phishing for privileged staff (DEV-2) | Medium | Hardware keys for privileged roles before go-live (Q38) | Client, Lane 1 |
| 2 | PDF and Office metadata until v1.1 CDR (TM-6.2) | Medium | Strip document properties in the MVP scanner | Lane 1 (Phase 1B) |
| 3 | Host access to VM memory (V11.7.1 gap) | Medium | Ask for confidential-computing VMs as a priced option in the quotes | Lane 2 (hosting annex) |
| 4 | Aggregator metadata (TM-8.4) | Medium | DPIA and contract terms (#14) | Lane 1, client |
| 5 | Unmanaged office devices (V8.4.2 partial) | Medium | Ask whether staff devices are managed (Q39) | Client |
| 6 | New Filament features bypass the scope (TM-5.2) | Medium | Architecture tests + leak tests on each Filament upgrade | Lane 1 |
| 7 | Volumetric DDoS beyond the host's scrubbing (TM-1.2) | Medium | Contractual scrubbing (hosting annex D-rows) | Lane 2 |
| 8 | Coercion of unseal approvers (TM-10.5) | Medium | Legal order rule (LQ-12) | Client, counsel |

## 11. Tests for Phase 1B (summary)
Every **Test** column above, plus the [ASVS mapping](asvs-mapping.md) "Verification" lines. The new ones not already listed in the data model (§11) or the architecture (§11) are:
1. receipt controls 1a–6b (§6.1)
2. enumeration safety (TM-3.2)
3. Filament feature leak tests (§6.3)
4. unseal C12 `no-store` and single-use (§6.4)
5. contact-read cap and auto-pause (§6.7)
6. the exclusion drift check (§6.8)
7. the crypto discovery rule (§7.2)
8. the anchor comparison in `audit.verify` (§7.7)
9. the discreet-mode switch cancelling queued notices (§6.9)

- **Result (2026-12-13, #673): items 1–4, 8 and 9.** Items 5–7 have their own Results (§6.7 #671, §6.8 #665 and #667, §7.2 #669).
  1. **Receipt controls (§6.1).**
     - *Built:*
       - 1a, 1b and the check character: `tests/Unit/ReceiptCodeTest.php`.
       - 1c: Pest's security preset.
       - 2a, 3a and 4a–4d: `tests/Database/ReceiptCredentialTest.php`.
       - 3b: `tests/Database/ReceiptPinTimingTest.php` (#639).
       - 6b: `tests/Database/ReceiptCopiesTest.php` "never offers a copy in discreet mode, chosen or by default" (Q141).
     - *Still to build:*
       - 2b, the OpenBao policy: comes with the OpenBao adapter.
       - 5a and 5b, the guessing alert: wait for staging and Alertmanager (Lane 2, observability; Q30).
       - 6a, the saved receipt as a PDF or image: no such file is made yet (Lane 2, citizen screens).
  2. **Enumeration safety (TM-3.2).** `ReceiptCredentialTest` "treats an unknown receipt like a known one: same answer, same lock (control 4d, TM-3.2)". `ReceiptPinTimingTest` "makes one Argon2id check with the same parameters for a right PIN, a wrong PIN and an unknown receipt" and "makes no check while a receipt is locked, whether it is known or not". `App\Actions\Intake\OpenReceipt` counts the lock for an unknown receipt in the cache by lookup hash, as TM-3.2 says.
  3. **Filament leak tests (§6.3).** The table's rows are covered as follows:
     - **Resource tables, global search and relation managers:** the GMS has no Filament resource, so none of the three exists (`tests/Architecture/FilamentWritesTest.php` "item 2: no Filament resource exists"). Every staff table is a page reading through a domain action as `gms_staff`, under RLS and the exclusion set.
     - **Exports and bulk actions:** none of Filament's ready-made ones is used, and no table can select rows (`FilamentWritesTest` item 2). The C20 export is a plain action with step-up and audit (#548).
     - **Notifications, the case page and the lists:** `tests/Staff/ExclusionLeakTest.php` (#580) shows an excluded official and their line manager nothing of a case on C02, every C03 tab, C04, the notification centre and duplicate hints, and a 404 on C05. A colleague who is not excluded sees it on each.
     - **Livewire component state:** new in that file, "keeps the case out of each page's Livewire state too, not only its text" reads what the browser gets, the HTML and the component snapshot, on C02, every C03 tab, C04 and the notification centre: neither the case's reference nor its id is there. (`assertDontSee` alone strips the snapshot.) It fails when the official is not named on the case.
     - **Attachments:** evidence opens only through the audited action (`tests/Staff/CaseEvidenceOpenPageTest.php`).
     - *Not tested on its own:* `Select` option lists. No staff page offers cases in a `Select`, and official pickers come from the directory.
  4. **Unseal C12 `no-store` and single use (§6.4).**
     - `tests/Staff/StaffPagesNoStoreTest.php`: "sends every page of both panels with no-store, whatever its status" and "sends a Livewire update of the unseal page with no-store too".
     - `tests/Staff/UnsealPageTest.php` "takes a request through both approvals to one view of the identity by the person who asked".
     - Single use and expiry in the database: `tests/Database/VaultUnsealTest.php` (data model §11 test 6).
     - The monthly report for the DPO: `tests/Staff/UnsealMonthlyReportTest.php` (#590).
  8. **The anchor comparison in `audit.verify` (§7.7).** `tests/Database/AuditAnchorTest.php`:
     - "catches a chain rewritten whole with recomputed hashes, through the anchors"
     - "catches anchors rewritten too, by someone without the signing key"
     - "checks the chain again itself before it records an anchor"
     - "refuses an export with another key, a bad signature, or no anchor behind it"
  9. **The discreet-mode switch (§6.9).** `tests/Database/NoticeSenderTest.php` "cancels every queued generic notice and refuses a claimed one when the citizen goes discreet (data model §11 rule 14)" goes through `citizen.set_notice_preferences` (#647). `ReceiptCopiesTest` "gives up a copy not sent within the hour, or once the case goes discreet, and sends neither".

## 12. Hand-offs
- **#14 DPIA:**
  - log retention (§9)
  - aggregator and FCM metadata (TM-8.4)
  - the custodians (§7.3)
  - staff IP logging
- **#16 staff console map (Lane 2):**
  - global search off for case-linked resources (§6.3)
  - C12 rules (§6.4)
  - the step-up screens
- **#20 hosting annex (Lane 2):**
  - a confidential-computing option (residual 3)
  - the HSM interface (§7.1)
- **Transparency page (Lane 2):** the published daily anchor (§7.7).
- **Port list (#15, Lane 2):** the security rows reviewed against this model in my review of PR #26: `RestrictAdminByIp` is replaced by `RestrictStaffNetwork` (architecture §6); `SecurityHeaders` follows §6.5.
- **New questions:**
  - **Q38:** hardware keys for privileged staff
  - **Q39:** managed staff devices
  - **Q40:** key custodians

  These are added in a separate shared-file PR.

## 13. Installing the citizen site as an app (issue #1110)

Added 2026-12-24. ADR-0021 asked for an installable citizen site; obssa asked for an install button on phones and computers.

- **What is added:** a web app manifest per language at `/{locale}/manifest.webmanifest` (served without a session, so it sets no cookie), icons drawn from the site's own mark (`tools/make_app_icons.py`; never the regional emblem, Q02), and an install button in the header (a strip under the header on a phone). The installed app is the same site in its own window; the service worker is unchanged (offline page only), so the installed app keeps nothing more on the device than the site does, and the storage check of §TM-9.2 still holds.
- **Where it shows:** only where the browser can install: Chrome, Edge and Samsung Internet offer it themselves (`beforeinstallprompt`); Safari on iPhone, iPad and Mac gets the steps for its own menu. Firefox offers no install, so no button. Never inside the installed app.
- **New risk, and the answer:** an icon on a shared phone's home screen tells anyone who picks the phone up that its owner uses the grievance portal (the same people discreet mode and "Leave now" protect). The install panel says so before anything is installed: "Anyone who uses this device can see the icon. If you share the device, or want to keep this private, you may prefer not to install it." The button opens that panel; it never installs at once. The app's name is the portal's own name, with no case detail.

## 14. Citizen accounts with a password (issue #1118; ADR-0046)

Added 2026-12-24. §5.3 named four ways in and no others. obssa asked for a fifth while there is no SMS aggregator (Q13): an account made with a name, a phone number and a password, and an email address as an option. This section adds it; §5.3 is otherwise unchanged.

**Pathway 5: phone number or confirmed email address, with a password** (identified filers; ASVS V6.1.3). It opens the same account and the same sessions as pathway 2 (§5.3, TM-3.3). It opens nothing of an anonymous or confidential filer: those stay behind the receipt code and PIN.

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-14.1 | S | Guessing a password online, or trying passwords leaked from other sites | 8 to 128 characters, refused if in the local breached list; 5 wrong tries pause the account for 15 minutes, and every 5th after; the sign-in limit and the adaptive proof-of-work check count these forms (ADR-0014); the next right sign-in is told of the wrong tries | Medium: one factor, chosen by the citizen | `AccountPasswordsTest` "pauses the account…", "counts wrong passwords…"; `WebAccountPasswordTest` "asks for the proof-of-work check…" |
| TM-14.2 | I | A copy of the database gives passwords, or something that signs in | The database keeps only the SHA-256 of a verifier. The verifier is Argon2id (64 MiB, 3 passes, a 16-byte salt per account) keyed with `blind-index`, which is not in the database. The site's role cannot read the column | Low | "makes an account…", "keeps the password, the name, the number and the address in no readable form", "lets the citizen role do nothing to accounts but through the functions" |
| TM-14.3 | I | **Enumeration at sign-in:** the answer or the time tells whether a number or address has an account | One message for unknown, wrong and paused; an unknown one still costs the same Argon2id work, with a stand-in salt; the database function returns no row for all three | Low | "answers alike for an unknown number…"; `WebAccountPasswordTest` "answers a wrong password and an unknown number alike…" |
| TM-14.4 | I | **Enumeration at sign-up:** "this number already has an account" tells that its holder is an identified user | Not hidden: with no channel to the number, sign-up cannot hide it and still work. Slowed by the sign-in limit, the proof-of-work check and a budget of 500 unproved new accounts a day. It tells nothing of anonymous or confidential filers, who have no account. Closes when sign-up asks for an SMS code (Q302) | **Medium, accepted for now** (ASVS V6.3.8 asks this of registration too) | "makes no second account for a number", "stops making accounts once 500 numbers nobody proved were added today" |
| TM-14.5 | S | Someone makes an account with a number that is not theirs, and files under it | The number is marked not proved (`phone_verified_at`); officers will see that mark (part 2 of #1118); the account gives nothing of the holder's; the first SMS code that proves the number takes the account back: password, name and address removed, sign-ins ended | Medium until SMS exists | "gives the account back to whoever proves the number with a code…", "takes nothing from an account whose number a code already proved" |
| TM-14.6 | D | Someone pauses a person's account by typing wrong passwords for their number | The pause is 15 minutes, not a lock; the limits and the proof-of-work check make it cost work; each case still opens with its receipt code and PIN | Low to Medium | "pauses the account for 15 minutes…" |
| TM-14.7 | D | A script fills the table with accounts for numbers nobody proved, or makes the server stretch passwords all day | The daily budget of 500; one Argon2id run per request, behind the sign-in limit and the proof-of-work check; a password over 512 bytes is refused before any work | Low | "stops making accounts…", "answers alike…" (over-long password) |
| TM-14.8 | I | The password, the number or the address leaks through a form, the session or a log | Only the name is put back into a form; the session keeps only the token; every such parameter is marked sensitive; the audit trail records the account and a count, never what was typed | Low | `WebAccountPasswordTest` "makes the account, signs in at once…", "asks again without putting the number, the address or the password back" |
| TM-14.9 | S | An email address typed at sign-up is someone else's | An address opens nothing until confirmed by a code sent to it (part 2); an unconfirmed one reserves nothing; one confirmed address belongs to one account | Low | "signs in by an email address only once it is confirmed…", "lets two accounts name one address, and only one confirm it" |

- **Keys.** No new key. `blind-index` gets two more prefixes, `password:` and `password-salt:`, beside `phone:`, `email:` and `otp:` (§7). The email address for the sender is sealed with `contact-kek`, as a contact is.
- **Logs** (§9). New audit actions: `citizen_account.created` now also says `by: password` and whether an address was given; `citizen_password.wrong` (the account, the count, whether it paused); `citizen_account.taken_back`. None holds a number, an address, a name or a password.
- **Not yet built, and said on the form:** a forgotten password cannot be reset. Part 2 adds the reset by a code sent to a confirmed email address, with a notice to the account and the end of its other sign-ins (ASVS V6.3.7, V6.4.3).
- **Open for the owner** (Q302): whether sign-up must ask for an SMS code once SMS is connected (which closes TM-14.4 and TM-14.5), and whether the shortest password should be 15 characters, as ASVS V6.2.1 strongly recommends where a password is the only factor.

## 15. The regional emblem as an image file (issue #1122; ADR-0045)

- **TM-15.1, an SVG file can carry script.** The emblem is served from this site and shown with `<img>`, where a browser runs no script and loads nothing the file refers to. The file itself is six `<path>` elements and nothing else; `tests/Feature/Citizen/EmblemTest.php` fails if anything but those paths is in it, or if it grows past 40 KB.
- **TM-15.2, the policy is unchanged.** `img-src 'self' data: blob:` already allowed an image from this site. No new origin, no inline style or script.
- **TM-15.3, a look-alike site.** The emblem is public and anyone can copy it, as they could copy the gate mark. What tells the real site apart is its address, which the citizen texts and printed letters give; the emblem proves nothing and no text says it does.
- **TM-15.4, downloaded material.** The supplied picture and the tracing library (potrace 2.1.8, used on a developer's machine only) are not part of what is deployed. Photographs, when they come, are read and re-encoded before they are stored, so no metadata or embedded content travels with them.

## 16. Codes by e-mail for a citizen account (issue #1127; ADR-0046)

Added 2026-12-25. §14 left two things for part 2: confirming an email address, and resetting a forgotten password. This section adds both. They go by e-mail because there is no SMS aggregator (Q13); a reset by SMS waits for one. No new way in: a reset ends in pathway 5 (§14), with a new password.

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-16.1 | S | Guessing a 6-digit code | 5 tries for one code, then it ends; 15 minutes; one use; 3 codes an hour and 10 a day for one address; the database compares and counts, and keeps only a keyed hash bound to the mail (`mail:<id>:<code>` under `blind-index`); the sign-in limit and the proof-of-work check cover the forms (part 2b) | Low: about 15 guesses an hour in a million | `AccountMailsTest` "counts a wrong code and ends the code at the fifth", "counts a wrong reset code…", "sends 3 codes an hour and 10 a day…" |
| TM-16.2 | S | **Taking over an account through the reset** | A reset code goes only to an address the account's holder confirmed with a code; an unconfirmed address resets nothing; a right reset ends every sign-in of the account and sends a notice to the address (ASVS V6.3.7); the old password stops at once | Medium: whoever reads the mailbox can reset. Stated on the form (part 2b) | "resets a forgotten password with a code sent to the confirmed address", "answers the same and sends nothing when no account can be reset" |
| TM-16.3 | I | **Enumeration at the reset:** the answer tells whether a number or address has an account | `PasswordReset::start` returns a mail id for every input, and the function answers nothing; the limits refuse silently too; a wrong, old, used or unknown code all answer false. The database writes one row more for a real account: a small timing difference, behind the sign-in limit | Low | "answers the same and sends nothing…", "refuses a fourth reset code in an hour without saying so" |
| TM-16.4 | D | **Mail bombing:** someone makes the site send codes to an address, theirs or not | 3 an hour and 10 a day for one address, counted across every account that names it; 2000 codes a day in all; a confirmation code needs a signed-in account that names the address; a reset code needs a confirmed address | Low | "sends 3 codes an hour and 10 a day to one address, whoever asks" |
| TM-16.5 | I | The code or the address leaks from the database, a log or a subject line | The mail row has no address: the sender reads the account's own sealed copy at the claim. The code is sealed with `contact-kek`, which only the sender opens, and wiped once sent, used, tried out or 15 minutes old. The code is in the body only. Nothing logs the address, the code or the text; the audit trail names the mail and its purpose | Low | "queues a code to the account's own address, sends it once…", "wipes old codes and deletes the mails older than 2 days…" |
| TM-16.6 | S | A code reaches an address the account no longer has (after a take-back, §14 TM-14.5) | A mail remembers the blind index of the address it was asked for; the sender gives it up, and the code ends, when the account's address is no longer that one | Low | "gives up a mail once its account no longer has the address" |
| TM-16.7 | S | Using a code of one kind for the other, or one account's code for another | A code is bound to its mail, its purpose and, to confirm, the signed-in account | Low | "does not take a confirmation code for a reset…", "ends a code after 15 minutes, with another sign-in, or for another account" |
| TM-16.8 | S | Two accounts name one address | Only one can confirm it (§14 TM-14.9); the second is told the address is taken, and keeps it unconfirmed | Low | "gives a confirmed address to one account only" |

- **Keys.** No new key. `blind-index` gets one more prefix, `mail:`. The code is sealed with `contact-kek` under the table name `identity.account_mails`.
- **Logs** (§9). New audit actions: `account_mail.requested` (the purpose), `account_mail.refused`, `account_mail.wrong_code` (the count), `account_mail.sent`, `account_mail.given_up`, `citizen_account.email_confirmed`, `citizen_account.email_taken`, `citizen_account.password_reset`. None holds an address, a code or a password.
- **Paused e-mail** (D16). The citizen site promises no code while an administrator has paused e-mail (`citizen.email_open`); the sender sends none.
- **An account with no confirmed address has no reset.** Its grievances stay reachable with each receipt code and PIN; the holder of the number takes the account back with an SMS code once SMS is connected (§14). This is said at sign-up (obssa, 2026-12-24).
- **Not yet built:** the pages (part 2b), and changing the password or the address while signed in (part 2c).

## 17. Photographs on the citizen site (issue #1131; ADR-0045)

- **TM-17.1, a picture file can carry more than a picture.** A photograph taken from elsewhere can hold the camera's data, a place, a thumbnail of the uncropped picture or text in a comment. `tools/photos/prepare.py` copies only the pixels into a new image and saves that, so nothing of the original file but its picture reaches the site; a test looks for the marks of metadata in every served file. The originals are not in the repository.
- **TM-17.2, nothing is loaded from another origin.** The pictures are files of this site under `public/img/harar/`, shown with `<img>` and `<picture>`; the content security policy (`img-src 'self' data: blob:`) is unchanged, and no request goes to Wikimedia when a citizen opens a page.
- **TM-17.3, links that leave the site.** The "Photo credits" page links each picture's licence and its page on Wikimedia Commons, because the licence asks for both. They are the citizen site's only links to another origin. Each carries `rel="noopener noreferrer"`, so the other site learns neither the page the visitor came from nor gets a handle on the window, and the page says that the links lead elsewhere. No such link is on a page that shows a citizen's case. A test holds the list of outside addresses to exactly these.
- **TM-17.4, a wrong or withdrawn licence.** Each picture's licence was read on its own Commons page on 2026-12-25 and recorded with author and source in `docs/13-ux-design/photo-credits.md`. A Creative Commons licence is not revocable for copies already taken under it; should a file prove to have been uploaded without the right to license it, the picture is removed from `App\Support\Photos` and its folder, and the hero falls back to the teal background it already has when the picture does not load. Likelihood low, impact low.
- **TM-17.5, a person in a picture.** Only pictures with no recognisable face are used (rule 2 of the credits notes).
- **TM-17.6, weight.** The hero picture is under 150 KB and is the one image asked for with high priority; the others load when they are reached. The page works without any of them.


## 18. The pages for a citizen account's e-mail codes (issue #1135; ADR-0046)

Added 2026-12-25. §16 built the codes; this section adds the pages a citizen uses them on: "Forgot your password?" (two forms), the form for the code that confirms an address, and the address on the account page. No new way in, no new key, no new table.

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-18.1 | I | **Enumeration on the reset pages:** the page tells whether a number or an address has an account, or has a confirmed address | Every input leads to the same code form with the same words ("if that account has a confirmed email address…"); a wrong, old or never-sent code gets one answer; the first form holds a standing note that an account without a confirmed address gets no code, shown to everyone | Low (the timing difference of TM-16.3 stays) | `PasswordResetPagesTest` "answers the same when no code was sent" |
| TM-18.2 | I | The number, the address, the code or the password is kept by the browser, the session or a shared computer | None of them is put back into a form after a refusal; the session holds only the mail's id and when its code ends; every page of the flow is sent with `no-store` (`NoStore`); the code and password fields carry `autocomplete="one-time-code"` and `new-password` | Low | "sets a new password with the code from the email…", "asks again for a wrong code…"; `AccountEmailPagesTest` "takes a new account with an address on to the code form…"; `CitizenNoStoreRoutesTest` |
| TM-18.3 | I | **The address is read over a shoulder or from a screenshot** of the account page | The pages show the address with all but its first character and its domain hidden, and only to its signed-in holder; the whole address is never in a page | Low: the domain is shown so that the holder can tell two addresses apart | "takes a new account…", "hides all of an address but its first character and its domain" |
| TM-18.4 | S | Guessing codes through the forms | The database counts (TM-16.1); the posts are under the sign-in limit; the first reset form is under the proof-of-work check when it is on; a code that is not 6 digits is refused before the database and does not use a try | Low | "asks for the proof-of-work check when it is on…", "counts a wrong code, does not count one that is not six digits…" |
| TM-18.5 | S | **Session fixation across the reset:** a session that an attacker planted lives on after the new password | The session id changes when the reset is done, and the visitor is not signed in by the reset: they sign in with the new password. Every other sign-in of the account has ended (TM-16.2) | Low | "sets a new password with the code from the email, and ends every sign-in" |
| TM-18.6 | D | Someone signed in makes the site send codes to the account's own address over and over | The limits of TM-16.4; the page says when no more codes can go for now | Low | "says when no more codes can go to the address for now" |
| TM-18.7 | S | Cross-site request forgery on the new posts | They are ordinary posts of the citizen site with its CSRF token; a forged "send me a code" could at most send the holder one of their 3 codes an hour | Low | none of its own: the framework's check, on for every post of the citizen site |

- **Sign-up with an address** sends the first code at once and shows the form for it. "Do this later" is allowed: the account works, and the address opens nothing until it is confirmed (§14).
- **Paused e-mail** (D16): the reset page shows no form and says why; the account page shows no "send me a code" button; sign-up still makes the account.
- **Open-redirects:** none of the new pages takes an address to go to from the request.
- **Not yet built** (part 2c): changing the password or the address while signed in, adding an address to an account that has none, and the same steps in the API.

## 19. The photograph beside the sign-in forms (issue #1137; ADR-0045)

Added 2026-12-25. §17 holds for the new crop: pixels only, served from this site, credited.

- **TM-19.1, the staff sites now show a picture file too.** It is the citizen site's own file under `public/img/harar/`, served from the staff host itself; the staff content security policy (`img-src 'self' data: blob:`) is unchanged and nothing is asked of another origin. A test holds every address in the panel to the site's own.
- **TM-19.2, no new link out of the staff site.** The credit on the staff sign-in is text; the licence's address is written out, not linked.
- **TM-19.3, the sign-in pages stay as light as before for a slow line.** The picture is 46 KB as WebP; on the staff sign-in it is fetched only when the panel is shown (from 64rem). The forms work without it.
- **TM-19.4, nothing about the visitor is shown.** The panel is the same for everyone and holds no state, so it cannot tell a signed-in visitor from another.

## 20. Changing the password and the address while signed in (issue #1139; ADR-0046)

Added 2026-12-25. The account page ("Your name and sign-ins") gets two forms: one for another password, one for another email address or none. No new way in, no new key, no new table. The asset is the account itself: whoever can change its password or its address can keep it.

| ID | S/T/R/I/D/E | Threat | Controls | Residual | Test |
|---|---|---|---|---|---|
| TM-20.1 | E | **A borrowed or stolen sign-in takes the account over** (a shared phone, a browser left open): it sets a new password, or moves the address to one of the thief's and resets the password from there | Both forms ask the current password, and the database compares it (`identity.check_account_password`), not the site; the site's database role cannot change either without it | Low for an account with a password. See "An account with no password" below | `AccountChangesTest` "counts a wrong current password as sign-in does…", "asks the current password before the address changes…", "has the database refuse a missing current password…" |
| TM-20.2 | S | **Guessing the current password through these forms**, past the sign-in form's count | One count and one pause for the account, shared with sign-in: every wrong try counts wherever it was typed, every 5th pauses the account for 15 minutes, and a paused account is not compared at all. The posts are under the sign-in limit | Low | "counts a wrong current password as sign-in does, pauses at the fifth and keeps the password"; `AccountChangePagesTest` "pauses after five wrong current passwords, and says so" |
| TM-20.3 | D | **Locking the holder out:** someone who knows the phone number types wrong passwords at sign-in, so that the holder cannot change the password for 15 minutes | Accepted: the pause is what stops guessing (TM-14); it ends by itself, the holder stays signed in, and a reset by e-mail clears it | Low | "counts a wrong current password…" (the sign-in stays) |
| TM-20.4 | S | **An old sign-in outlives the old password** | A changed password ends every sign-in of the account, this browser's too; the session id changes and the browser's cache is dropped; the holder signs in with the new password | Low | "changes the password after the current one, ends every sign-in…"; pages: "changes the password, signs this browser out…" |
| TM-20.5 | R | The holder does not learn that the password was changed | A `password_changed` notice goes to the confirmed address, the same mail as after a reset (§16); the change is in the audit log (`citizen_account.password_changed`) | Medium for an account with no confirmed address: it gets no notice (there is no SMS; Q13) | "changes the password after the current one…", "queues no notice for an account with no address…" |
| TM-20.6 | S | **A new address is used before its holder proved it** | A new address is never confirmed: it signs nobody in and resets nothing until its own code is typed (§16). The code that went to the old address resets nothing once the address changed. An address already confirmed on another account can be typed here but cannot be confirmed (TM-16) | Low | "gives the account another address, not confirmed, after the current password" |
| TM-20.7 | I | **Enumeration:** the form tells whether an address belongs to another account | It does not: every usable address is accepted. Only the code step answers "taken", to someone who holds the address's mailbox | Low | `AccountMailsTest` "gives a confirmed address to one account only" |
| TM-20.8 | D | **One account is used to send codes to address after address** (mail-bombing strangers, burning the day's budget of 2000) | An account that asked for codes to 3 other addresses in 24 hours cannot move to one more (`limit`, recorded as `citizen_account.email_refused`); each address still has its own 3 an hour and 10 a day (TM-16.4) | Low | "stops one account from sending codes to address after address" |
| TM-20.9 | I | A password or the new address is kept by the browser, the session or a log | Neither is put back into a form after a refusal, kept in the session or logged; the page is sent with `no-store`; the fields carry `autocomplete="current-password"`, `new-password` and `email`; the audit events hold no address | Low | pages: "refuses a wrong current password, counts it, and puts neither password back", "asks the current password before the address changes, and puts nothing back" |
| TM-20.10 | S | Cross-site request forgery on the two posts | Ordinary posts of the citizen site with its CSRF token; without the current password a forged post changes nothing | Low | none of its own: the framework's check |

- **An account with no password** (made with an SMS code, or taken back by one) has no secret to ask for. It may set its first password and give itself an address with nothing asked: the sign-in is the only proof there is. This cannot be reached today, because SMS is not connected and such an account cannot sign in. ⚠ Before SMS sign-in is opened, decide whether these two steps should ask for a fresh SMS code (Q304).
- **Removing the address** leaves the account with no way to reset a forgotten password. The form says so beside the button.
- **No notice goes to the address the account had before** (Q304): a mail row does not carry an address, and the old one is gone once it is replaced. The current password is the control.
- **The new password** follows the same rules as at sign-up (8 to 128 characters, not in the list of leaked passwords) and may not be the current one. No password history is kept.
- **Logs** (§9). New audit actions: `citizen_account.password_changed`, `citizen_account.email_changed`, `citizen_account.email_removed`, `citizen_account.email_refused`; `citizen_password.wrong` says when it was typed while signed in.
- **Not yet built:** the same steps in the API; "Verify my phone" (waits for SMS).

## 21. A filer's number that nobody proved, as officers see it (issue #1141; ADR-0046)

Added 2026-12-25. §14 recorded that an account made with a password keeps a phone number nobody proved, and TM-14.5 promised that officers would see that mark (Q302). This section builds it.

- **TM-21.1, a false number draws an officer into telling a stranger about a case (S, I).** Somebody makes an account with another person's number, or a mistyped one, and files under their name. The officer on the case opens "Show who filed" and calls the number. **Control:** the dialog marks the number "Number not proved" and tells the officer, in one sentence, that it was typed at sign-up, may belong to someone else, and that they should make sure they are speaking to the filer before sharing anything. A number an SMS code proved is marked so. The mark comes from the database (`cases.identified_filer`, column `phone_proved`), not from the page. **Residual:** medium until SMS is connected; the officer still has to check. **Tests:** `IdentifiedFilerViewTest` "says whether an SMS code ever proved the filer's number"; `CaseFilerPageTest` "marks a number that nobody proved, and one an SMS code proved".
- **TM-21.2, the mark tells staff more about the filer than before (I).** It adds one fact, whether a code proved the number, to what the assigned officer already sees, behind the same rule (the officer on the open assignment only) and the same audit event. Nobody else sees it.
- **Not covered here:** the name is as the citizen typed it, proved by nobody, as before (Q150). ⚠ What an officer must do to identify a caller is the office's procedure, not this system's; it should be written into the officers' handbook (Lane 2).

## 22. A header that knows the visitor is signed in (issue #1143; ADR-0046)

Added 2026-12-25. Since issue #1129 every page showed "Sign in" and "Create account" to everyone, so that a page kept for offline use could never say who had been signed in (ADR-0046, Consequences). A signed-in citizen then saw "Sign in" on their own account page. The plan obssa approved on 2026-12-24 already said what to do: "My grievances" and "Sign out" on the pages served fresh, the two links on the pages a phone may keep. This section builds that and keeps the reason.

- **TM-22.1, a kept page tells the next person at a shared phone that somebody was signed in (I).** **Control:** the header changes only on routes that carry both `NoStore` and `SignedInHeader`; those answers are sent `no-store` and the offline worker does not keep them. The home page, the rights pages, the photo credits and the offline page do not carry the middleware and show the two links to everyone. **Tests:** `HeaderSignedInTest` "shows a signed-in citizen the same header as everyone on a page that may be kept" and "asks about the account only where pages are never stored".
- **TM-22.2, one visitor's answer shows on another visitor's page (I).** **Control:** the middleware puts the answer on the request (an attribute), not in anything shared between requests, so a long-running worker cannot carry it from one visitor to the next. The answer is asked of the database each time (`citizen.account_session` through `AccountSessions::check`), so an ended or expired sign-in shows the two links again at once. **Test:** "goes back to the two links once the citizen signs out from the header".
- **TM-22.3, the sign-out form in the header is sent by another site (T).** It is a POST form with the session's anti-forgery token, like the "Sign out" button on the account page; the token appears only in pages sent `no-store`. A forged sign-out would do no more than sign the visitor out.
- **TM-22.4, the header shows who the visitor is (I).** It does not: no name, no number, no count of cases; only that this browser is signed in, to the person holding it.
- **Cost:** one more database question on each fresh page for a browser that holds a sign-in; none for a browser that holds none.
- **Residual:** low. A page that answers a POST by drawing itself, not by redirecting, shows the two links for that one answer.

## 23. The password account steps in the app's API (issue #1145; ADR-0046)

Added 2026-12-25. §14, §16 and §20 describe an account with a password on the site. The app's API now offers the same steps (`registerAccount`, `signInWithPassword`, `startPasswordReset`, `finishPasswordReset`, `showAccountEmail`, `setAccountEmail`, `sendEmailCode`, `confirmAccountEmail`, `showAccountPassword`, `changeAccountPassword`). Each calls the same action and the same database function as its page, so every control of those sections holds unchanged: the database compares and counts; the site's role reads no verifier and starts no session by itself. This section lists only what differs because the caller is an app and not a browser session.

- **TM-23.1, the API tells who has an account (I).** As on the site: sign-in gives one 401, after the same work, for no account, a wrong password and a paused account; a reset answers 202 with an id for every `login`. Only sign-up says that a number has an account (409), as TM-14.4 records. **Tests:** `AccountApiTest` "signs in with the number and the password, telling of the wrong tries"; "answers a reset the same for an account that cannot get a code and for nobody".
- **TM-23.2, the open steps are flooded or used to guess (D, S).** `registerAccount`, `signInWithPassword` and `startPasswordReset` sit behind the sign-in backstop limit and count towards its proof-of-work check, with the phone-code sign-in; the per-account pause (5 wrong passwords, 15 minutes) and the per-address code limits are the database's. **Test:** "holds the open steps to the sign-in limit and its proof-of-work check".
- **TM-23.3, a stolen session token changes the password or the address (E).** Both ask the current password, compared by the database and counted with sign-in's tries; a new address opens nothing until its own code is typed. An account made with an SMS code has no password to ask for, as Q304 records. **Tests:** "changes the password after the current one, and ends every sign-in"; "gives the account another address, not confirmed, after the current password"; "pauses the account at the fifth wrong current password".
- **TM-23.4, a stolen session token reads the address (I).** `showAccountEmail` and `setAccountEmail` answer the address with its name part hidden, as the site shows it. No answer repeats a number, a full address or a password. **Tests:** "sends a code to the address given at sign-up, and confirms it with the right code only"; "makes an account with a name, a number and a password, signed in at once".
- **TM-23.5, a reset id or a confirmation id is guessed (S).** It is a random UUID that opens nothing by itself: the code is still needed, 5 tries, 15 minutes, and a confirmation id works only with the session of its own account. A wrong code, an ended one and an unknown reset id get the same 401.
- **TM-23.6, answers are kept (I).** Every answer is `Cache-Control: no-store`; the API sets no cookie and holds no session of its own. The session token is answered once.
- **Invalid input (ASVS V2.2).** Every new write is named in `ApiInvalidInputTest` and answers 422, running nothing, for an empty body and for one of the wrong type.
- **Status codes.** On the signed-in steps 401 always means the session; a wrong current password or code is 403, so an app never mistakes it for a lost sign-in.
- **Residual:** as §14: medium until SMS is connected, because a number is not proved at sign-up.
- **Not yet built:** "Verify my phone" (waits for SMS).

## 24. The emblem in printed documents (issue #1148; ADR-0045)

Added 2026-12-25. The letterhead of the four PDFs now sets the regional emblem inline, where it drew the site's own gate mark.

- **TM-24.1, the PDF renderer is made to read or run something through the picture (T, E).** The letterhead reads one file of the release, `public/img/emblem.svg`, and hands it to dompdf as a `data:` address; dompdf still reads no remote file and runs no script (`LetterPdf`). The file is the site's own, never a citizen's or a staff member's upload. **Control:** it must hold only `<svg>` and `<path>`: no script, no picture, no link, no entity and no `url()`. **Test:** `PrintLetterheadTest` "sets an emblem inline that is paths only: no script, no picture, no link and no text".
- **TM-24.2, a wrong emblem on an official letter (R).** A letter with a misdrawn emblem would look forged. **Control:** the renderer was checked by eye against the PNG of the same drawing before this was built, and `tools/emblem/check_pdf.php` repeats the check when the file or the renderer changes. ⚠ The emblem is still the redraw of the picture obssa supplied; the official vector and its rules of use are the client's to give (Q02) before go-live.
- **Cost:** about 24 KB more in each PDF and under a tenth of a second to draw, measured on a laptop.

## 25. The staff member's database context on a Livewire update (issue #1151)

Added 2026-12-25. Every staff request runs with `app.staff_id` set from the signed-in staff member, and the row policies read it (architecture.md §4.2). `SetStaffContext` set it by wrapping the rest of the request in a transaction. On a Livewire update, though, Livewire runs the panel's persistent middleware, `SetStaffContext` among them, before it calls the component, so that transaction had ended before the action ran. On staging, "Set up two-factor" in both consoles then failed with a 500: saving the staff member's own secret broke the `own_credentials` policy of `access.staff_users`, because no staff member was set.

- **TM-25.1, a staff action runs with no staff member set (E, R).** The policies are written to refuse when `app.staff_id` is empty, so the failure was closed: nothing was written as nobody. The fault was lost work, and a gap in the audit, because a refused write records no actor. **Control:** on a Livewire update, `HoldStaffContextForLivewire` (in the `web` group, only for the `livewire.update` route) opens a hold; `SetStaffContext` then starts the transaction and sets `app.staff_id` but leaves it open, and the hold ends it when the update's answer is ready: committed for an answer under 500, rolled back for a 500 or a throw. Every other request keeps the wrapping transaction it had. **Tests:** `LivewireStaffContextTest` "calls the component inside the staff member transaction"; "lets the staff member save their own two-factor secret from a Livewire update".
- **TM-25.2, one update acts for two staff members (S, E).** The hold takes one staff member per update and refuses a second with an error, so a mixed context cannot happen silently. **Test:** "rolls back when the update throws, and refuses a second staff member".
- **TM-25.3, a failed update leaves half its writes (T).** A 500 or a throw rolls the whole update back, the setting with it. **Test:** "keeps the setting after a good update and drops it after a failed one".
- **Why the tests did not see it.** Database tests run inside one outer transaction, where a local setting survives the end of a savepoint, so `app.staff_id` was still there when the component ran. The new test checks the transaction level the component runs at as well as the setting.
- **Residual:** low.

## 26. The one-time second administrator (issue #1157; ADR-0047)

Added 2026-12-25. With one administrator, nothing under the two-person rule can be decided (Q301). `gms:second-admin` decides the one administrator's own account request, once, with the disabled installation account, and makes the account an administrator with the usual invitation.

- **TM-26.1, an administrator made without a second person (E).** The approver is the installation account, not a person. **Control:** owner-only (no runtime role may call the function), only while exactly one administrator is active, once ever (a unique index), for a request that carries the real administrator's step-up, and audited as `access.second_admin_created`, with the installation account named in the role and the request. **Test:** "runs once: never again, even when the installation is back to one administrator"; "is the owner's alone".
- **TM-26.2, the operator learns the new administrator's password (I).** No password is typed: the account gets a sealed 24-hour invitation, as in D12, and sets its own. **Test:** "decides the one administrator's own request … with an invitation" checks there is no password and the sealed address.
- **TM-26.3, the exception widens the decision check (T).** Every other decision of an account request still needs a step-up. **Test:** "still needs a step-up for every other decision of an account request".
- **Residual:** low. Whoever holds the migrator's settings can already change the schema.

## 27. Demo staff and one-click demo sign-in on staging (issue #1163; ADR-0048)

Added 2026-12-26. On staging only, `gms:demo-staff` makes one marked demo account per staff role, and the staff sign-in page offers a button per account that signs in without a password or a code, to anyone who opens the page.

- **TM-27.1, the password-free sign-in reaches production (S, E).** **Control:** three locks: the installation is not production (`DemoMode::allowedHere`, and the command refuses there), the staff site's settings switch the buttons on (`GMS_DEMO_SIGN_IN`, off by default), and the button signs in only an account the database marks as demo. The `demo_staff` health check fails if a production installation holds an active demo account. **Tests:** `DemoStaffTest` "refuses on a production installation, where removing still works"; "shows no demo sign-in and signs in nobody while it is switched off"; "fails the health check only for demo staff on a production installation".
- **TM-27.2, a real account entered through the demo path (S).** **Control:** only an active account with `demo_key` signs in; no runtime role may set `demo_key` (`access.guard_demo_staff`). **Tests:** "signs in no real account through the demo path"; "lets nobody but the owner change a demo account's key …".
- **TM-27.3, a demo account made an administrator (E).** **Control:** `access.no_demo_administrator` refuses the role however it is asked for, and the demo command never asks for it. **Test:** "never lets a demo account be an administrator, however it is asked for".
- **TM-27.4, a visitor takes the shared account over (T, D).** Changing its password or authenticator would shut the others out; a lock would shut the demo. **Control:** the profile page is closed to a demo session, the database refuses a change of its credentials except by the owner, and a demo account is never locked (wrong codes are still counted and audited). Its other sessions cannot be ended from "My sessions". **Tests:** "lets nobody but the owner change …, and never locks it"; "keeps a demo account away from its profile, sessions and alerts, and keeps no address".
- **TM-27.5, strangers' addresses kept, or real people's shown (I).** **Control:** a demo session keeps no address (`StaffAddress::current()` gives none; the sign-in event has none). In the audit log a demo session sees no address column, no export, no search by email, and real staff only as "A staff account". No alerts by SMS or email, so a visitor cannot send texts or mails to a number of their choice. **Tests:** "offers a button per demo account and signs in as one, with no address on the audit chain"; "shows a demo auditor no address and no real staff name, and no export".
- **TM-27.6, visitors change test data and citizen-site content (T).** Accepted by obssa on 2026-12-26: staging holds synthetic data only, every change is audited under a demo account, and the switch and `--remove` end it in one step. Staging must hold no real person's details while the switch is on.
- **Residual:** medium while the switch is on (anyone may act as demo staff on staging); none on production.

## 28. The staging deploy-only key (issue #1202; ADR-0049)

Added 2026-12-26. The workflow's job `deploy-cpanel` deploys staging on the shared cPanel account with a key whose forced command accepts only `deploy <commit>` and `rollback` (`scripts/deploy/cpanel/deploy-only.sh`).

- **TM-28.1, the GitHub secret leaks or an action is compromised (E).** **Control:** the key runs only the forced command, under `restrict` (no terminal, no forwarding). The command builds only the commit that is the head of main on GitHub at that moment, and rolls back once at most. **Tests:** "lets the deploy key ask for \"deploy <commit>\" or \"rollback\" only…" (twelve other requests refused before anything is written).
- **TM-28.2, a request smuggles a command (E).** **Control:** the request is split with globbing off and is never run: no `eval`, no `bash -c`. The commit id must be 40 lowercase hex characters, and the settings cannot be changed through the environment. **Tests:** the refusal cases "a command in the id", "a pattern", "a second command"; "deploys only the head of main…".
- **TM-28.3, two deploys at once break a release (T, D).** **Control:** `flock` on one lock file for this job and for the hand-run deploy. A process the release starts does not inherit the lock.
- **TM-28.4, the forced command is lost (E).** **Control:** cPanel's "SSH Access" page could write the line again without the forced command. The public key is kept out of `~/.ssh` as a file, so the page does not list it, and the README says to edit the line by hand. **Check:** after any change to the account's keys, `ssh ... ls` with this key must be refused.
- **TM-28.5, the logs show the account (I).** **Control:** the host and the account are GitHub secrets, which GitHub masks in the public run logs. The build log stays on the server.
- **TM-28.6, the secret read by a branch's workflow (I).** The settings are repository secrets until an admin makes the environment `staging` (Q312), so a workflow run on any branch of this repository could read them. **Control:** only people who can push here start such runs, and fork pull requests get no secrets; with the secret they can do no more than with push rights (TM-28.1).
- **Residual:** low. Whoever can push to main can already run code on staging through a release (TM-10.2).
- **TM-28.6, update (2026-12-26):** the secrets are now in the environment `staging`, and the repository copies are deleted. Until an admin limits the environment to `main` (Q312), a run on another branch that names the environment can still read them, so the control and the residual above stand.

## 29. Sign-in by the mobile number only (issue #1254; ADR-0050)

Added 2026-12-27. Pathway 5 (§14) now takes the account's Ethiopian mobile number only. An email address, confirmed or not, signs in nobody on the web or on `/api/v1` (§23). It is kept, optional, to receive the code for a forgotten password (§16), whose first step also asks for the number.

- **TM-14.6 and TM-14.3, narrowed (D, I).** Wrong passwords can be typed against the number only, so nobody can pause an account through its address, and an address can no longer be tried for "has an account". **Control:** `PasswordSignIn` and `PasswordReset` look up the number only; an address gets the same work and the same answer as an unknown number. **Tests:** "never signs in by an email address, confirmed or not, and counts no wrong try for one…", "lets no address sign in, confirmed or not…", "finds the account by its number only, never by its address…".
- **TM-29.1, the form tells which text is a number (I).** On the web and the API, text that is not an Ethiopian mobile number is refused for its form, before anything is looked up. This tells the visitor only what they typed, nothing about accounts; unknown, wrong and paused still share one answer. **Tests:** "signs in by the mobile number only: an email address, even a confirmed one, is refused…" (web and API), "asks for the mobile number, not an email address, before anything is looked up…".
- **TM-29.2, the browser's check and the server's disagree (T).** **Control:** the box's `pattern` is `ContactAddress::MOBILE_PATTERN`; a test runs the same numbers through it and through the server's rule, and the server checks again whatever the browser lets through. **Test:** `tests/Unit/ContactAddressMobileTest.php`.
- **Not changed:** the database functions still accept the kind `email`; the site never sends it (ADR-0050, follow-up). The number is never put back into a form or kept in the session (TM-14.8).
- **Residual:** low, and lower than §14's.

## 30. The database takes the number only (issue #1257; ADR-0050 follow-up)

Added 2026-12-28. §29 left the database functions taking the kind `email`, though the site never sent it. `2026_12_10_021300_sign_in_by_phone_only.php` closes that: `citizen.password_salt` gives a salt for kind `phone` only, and `citizen.sign_in_password` and `citizen.start_password_reset` refuse any other kind (22023). A future caller, or a bug in one, can no longer sign in, count a wrong password, or start a reset by an address.

- **Control:** the three functions, as `gms_citizen` may call them; the grants and arguments are unchanged.
- **Tests:** "takes only a phone number in the database functions: an address gets no salt and is refused…", "refuses a reset asked of the database by an address, even a confirmed one…", and the "a sign-in by an email address" case of "refuses a call that is not a sign-in or an account, as invalid".
- **Residual:** as §29.
