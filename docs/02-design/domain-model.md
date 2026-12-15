# Domain model

**Phase 1A · Lane 1 (`obssa`).** Issues #9 (§1, merged first as the interface for Lane 2) and #11 (§2–§9).

| § | Contents |
|---|---|
| 1 | Case states, transitions, public stages, clocks |
| 2 | Modules (bounded contexts) and the rules between them |
| 3 | The Case aggregate |
| 4 | Identity and anonymity |
| 5 | Conflict of interest and the independent queue |
| 6 | Other aggregates, module by module |
| 7 | Actors and roles |
| 8 | Domain events |
| 9 | Glossary, open points and hand-offs |

This file is **conceptual**: it names things, their rules and who owns them. Tables, columns, keys and encryption are in the data model (#12, `data-model.md`).

---

## 1. Case states and public stages

### 1.1 Design rules
1. **Few states.** A state answers one question: *who must act next, and is the resolution clock running?* Everything else is an **attribute** of the case, not a state:
   - escalation level
   - SLA health
   - transfer count
   - sensitivity and identity mode
   - flags such as "duplicate suspected" or "retaliation reported"
   - tasks, hearings and field visits
2. **Every change of state is an action** (ADR-0001, ADR-0022):
   - it is checked by a policy
   - it writes one audit event
   - it gives a reason code where the table below says so

   No screen sets the state field directly.
3. **Citizens see public stages only.** Internal state names, staff names (unless configured) and internal notes never appear on the citizen site, in the API or in notifications.
4. **No wrong door.** A transfer never closes a case, and it never restarts the citizen's resolution clock (benchmark F02, Korea "ping-pong").
5. **Closed means closed.** The only ways out of `closed` are an appeal (§1.3) or a supervisor's audited reopen.
6. **The same states apply on every channel:** web, app, SMS, assisted or walk-in, and paper. They also apply in every queue, including the independent senior-official queue.

### 1.2 Internal states

| # | State | Meaning: who acts next | Entered from | Resolution clock | Public stage |
|---|---|---|---|---|---|
| S1 | `registered` | Receipt issued and acknowledgement sent. Waiting in the Grievance Office triage queue; nobody has opened it yet | Intake, any channel. The receipt is issued synchronously, so there is no separate "submitted" state | **Starts** | P1 Received |
| S2 | `triage` | A triage officer is checking scope, category, sensitivity, conflicts and duplicates, and choosing the lead office | S1 | Runs | P2 Initial review |
| S3 | `assigned` | Routed to a lead office; waiting for an officer there to accept it | S2, S3 (transfer), S4 (transfer), S9 (appeal upheld), S10 (reopen) | Runs. The first-response clock runs from here until S4 | P3 Being looked into |
| S4 | `investigation` | An officer owns the case and is working on it: tasks, hearings, field visits, messages | S3, S5, S6, S7 (returned) | Runs | P3 Being looked into |
| S5 | `awaiting_citizen` | A request for information was sent; waiting for the citizen | S4 | **Paused** | P3, with the note "We need information from you" |
| S6 | `on_hold` | Paused for an external reason with a reason code: a court case on the same matter, or another authority's statutory process. Needs supervisor approval and a review date ≤ 30 days | S4 | **Paused** | P3, with the note "Paused" and the public reason |
| S7 | `pending_approval` | The officer proposed an outcome, citizen explanation and corrective action; a supervisor must approve (four-eyes) | S4 | Runs | P3 Being looked into |
| S8 | `resolved` | Decision approved and sent with reasons (letter E04). The citizen may rate it during the rating window | S7 | **Stops** | P4 Decision made |
| S9 | `appeal` | The citizen appealed; an appellate officer outside the original office reviews it | S8 (rating "Poor"); S10 when the closure reason is `redirected` or `not_accepted`, within the appeal window | Appeal clock runs | P5 Appeal |
| S10 | `closed` | Finished. A **closure reason** says how (§1.4) | S1, S2 (early closure); S4, S5 (withdrawn or no response); S8 (rating window over, or rating not "Poor"); S9 (appeal dismissed); any open state (merged) | Stopped | P6 Closed, with the label for its closure reason |

Not states:
- **Drafts** exist only on the citizen's device (ADR-0021).
- **Escalation** raises the escalation level and notifies up the ladder (D06); the state does not change.
- **A declared shutdown** (Q25) pauses every running clock globally; it is not a state of any one case.
- **Retaliation check-ins** (30/90/180 days) are scheduled tasks after closure. A retaliation report opens a **new linked case**, routed outside the original office (LEG-45).

### 1.3 Transitions

Each row is one action in the application layer.

| # | From → to | Action | Who | Conditions and rules | Citizen notified |
|---|---|---|---|---|---|
| T1 | — → `registered` | `RegisterCase` | System (web, app, SMS); staff for assisted or paper intake | Receipt + PIN created (ADR-0017); duplicate hint computed (suggestion only) | Yes: receipt and acknowledgement |
| T2 | `registered` → `triage` | `StartTriage` | Triage officer | Conflict-of-interest exclusion checked before the case opens | No |
| T3 | `triage` → `assigned` | `RouteCase` | Triage officer | Lead office and category set; sensitivity set; senior-official cases go to the independent queue | Yes: stage change |
| T4 | `registered`/`triage` → `closed` | `CloseEarly` | Triage officer | Closure reason `redirected` (referral from the directory is required) or `not_accepted` (reason code + citizen explanation required). Spam or abuse is always confirmed by a human; AI may only suggest | Yes, with the reason and how to appeal |
| T5 | `assigned` → `investigation` | `AcceptCase` | An officer of the lead office | Stops the first-response clock | Yes: stage change, if not already P3 |
| T6 | `assigned`/`investigation` → `assigned` | `TransferCase` | Officer or supervisor | Reason required; transfer count +1; **resolution clock keeps running**. Once the transfer cap is reached (number set in #17), only the Grievance Office supervisor can transfer, and the office they name becomes the fixed lead office | Yes: content-free "update" notice |
| T7 | `investigation` → `awaiting_citizen` | `RequestInformation` | Officer | Question text required; reminders sent; clock paused | Yes: "We need information from you" |
| T8 | `awaiting_citizen` → `investigation` | `ProvideInformation` / `CancelRequest` | Citizen / officer | Clock resumes | Yes, if the officer cancels |
| T9 | `investigation` → `on_hold` | `PutOnHold` | Officer, **supervisor approves** | Reason code + public reason + review date | Yes: "Paused" |
| T10 | `on_hold` → `investigation` | `ResumeCase` | Officer or supervisor; the system prompts on the review date | — | Yes |
| T11 | `investigation` → `pending_approval` | `ProposeResolution` | Officer | Outcome code, citizen explanation in the citizen's language, corrective action, root-cause tag | No |
| T12 | `pending_approval` → `resolved` | `ApproveResolution` | Supervisor; **step-up** (ADR-0023); **approver ≠ proposer** | Letter generated; rating window opens | Yes: decision and reasons |
| T13 | `pending_approval` → `investigation` | `ReturnProposal` | Supervisor | Comment required | No |
| T14 | `resolved` → `appeal` | `LodgeAppeal` | Citizen | Rating "Poor", within the rating window; **one appeal per case** | Yes: appeal received |
| T15 | `resolved` → `closed` | `CloseAfterRating` | System | The window ends, or the rating is not "Poor" | Yes: closed |
| T16 | `closed` → `appeal` | `LodgeAppeal` | Citizen | Only if the closure reason is `redirected` or `not_accepted`, within the appeal window (Q10); one appeal per case | Yes |
| T17 | `appeal` → `assigned` | `UpholdAppeal` | Appellate officer: not from the original office, and not the original approver | Reason required; new lead office or officer; **a new resolution clock** starts | Yes |
| T18 | `appeal` → `closed` | `DismissAppeal` | Appellate officer (same rule) | Written reasons required (Proc. 1183/2020 by analogy, A22) | Yes, with reasons |
| T19 | any open state → `closed` | `WithdrawCase` | Citizen | Closure reason `withdrawn`; never appealable. What happens to serious allegations is open: Q32 | Yes: confirmation |
| T20 | `awaiting_citizen` → `closed` | `CloseNoResponse` | Officer, **supervisor approves** | Only after the no-reply period (set in #17) and at least one reminder; closure reason `no_response` | Yes |
| T21 | any open state → `closed` | `MergeCase` | Supervisor | Closure reason `merged`; points to the primary case. **The receipt keeps working**, and its public view follows the primary case | Yes |
| T22 | `closed` → `investigation` | `ReopenCase` | Supervisor, **step-up**, reason required | Within the reopen period (set in #17); only to correct an error; not after `withdrawn` | Yes |

Any other change of state is refused by the application layer, logged, and fails a test.

### 1.4 Closure reasons and public labels

| Closure reason | Reached by | Public label (working English; strings belong to #19) | Appealable |
|---|---|---|---|
| `resolved` | T15, after T12 | Closed: decision made | Only during the rating window, before closing (T14) |
| `appeal_dismissed` | T18 | Closed: appeal decided | No (one appeal only) |
| `redirected` | T4 | Closed: sent to the right office | Yes (T16) |
| `not_accepted` | T4 | Closed: not accepted, with the reason | Yes (T16) |
| `withdrawn` | T19 | Closed: withdrawn by you | No |
| `no_response` | T20 | Closed: we did not hear back from you | No; the citizen can file again, linked to this case |
| `merged` | T21 | *Shows the primary case's stage* | Through the primary case |

### 1.5 Public stages (what the citizen sees)

These are the five stages of Gate D screen A17, plus **Appeal**, which shows only when one is lodged.

| Stage | Gate D key | Internal states | Sub-note shown |
|---|---|---|---|
| P1 Received | `st.submitted` | `registered` | — |
| P2 Initial review | `st.review` | `triage` | — |
| P3 Being looked into | `st.invest` | `assigned`, `investigation`, `awaiting_citizen`, `on_hold`, `pending_approval` | "We need information from you" (`awaiting_citizen`); "Paused: <public reason>" (`on_hold`); the expected decision date always |
| P4 Decision made | `st.action` | `resolved` | Rate the decision; how to appeal |
| P5 Appeal | *new key, #19* | `appeal` | Expected appeal decision date |
| P6 Closed | `st.closed` | `closed` | The label for its closure reason (§1.4) |

The public stage is **computed** only from the state, the closure reason and these flags. Staff never type it, and no free text from internal notes reaches it.

- **Result (2026-12-11, #238): the decision at P4.** The case page also shows the filer's approved resolution while it stands: the outcome code, the explanation written for them in the case language, the corrective action and the date of the approval (`database/README.md`, "The approved resolution on the citizen's case page"; Q87). It is text staff wrote for the citizen in the proposal (Q86), approved by a supervisor; nothing from internal notes.
- **Result (2026-12-11, #270): a case closed early (P6).** While a case stays closed as `redirected` or `not_accepted`, its page also shows the reason code, the explanation written for the filer in the case language, and, when redirected, the referral: its name and opening hours in the filer's language where approved, and its contact. Once appealed, the appeal is shown instead. Never who closed it (Q101).
- **Result (2026-12-12, #327): retaliation check-ins.** Built in Phase 1B: `database/README.md`, "Retaliation check-ins". The filer chooses them within 30 days of closure; each is asked once by a content-free notice and answered once; a "yes" opens a new case of `senior_official` sensitivity for the independent queue, which sees the case it follows; the original office does not (Q124).

### 1.6 Clocks
The numbers are set in the SLA and escalation design (#17, Lane 2). Until then, A09 applies. This section fixes only *when* each clock starts, pauses and stops.

| Clock | Starts | Paused | Stops |
|---|---|---|---|
| Acknowledgement | Intake | — | `registered`. Immediate on digital channels; paper and assisted intake have a target in #17 |
| First response | Entering `assigned` | Declared shutdown | `investigation` |
| Resolution | `registered` (new clock after T17) | `awaiting_citizen`, `on_hold`, declared shutdown | `resolved` or `closed`. **Not** restarted by a transfer. An interim reply (reason + new date) is required before any extension (FM-035) |
| Rating window | `resolved` | — | `appeal` or `closed` |
| Appeal | `appeal` | Declared shutdown | `assigned` (upheld) or `closed` (dismissed) |

SLA health (on track, at risk or breached) and the escalation level are **computed from these clocks**. They are not states.

### 1.7 Diagram

```mermaid
stateDiagram-v2
  [*] --> registered: T1 RegisterCase
  registered --> triage: T2
  registered --> closed: T4 CloseEarly
  triage --> assigned: T3 RouteCase
  triage --> closed: T4 CloseEarly
  assigned --> investigation: T5 AcceptCase
  assigned --> assigned: T6 TransferCase
  investigation --> assigned: T6 TransferCase
  investigation --> awaiting_citizen: T7
  awaiting_citizen --> investigation: T8
  awaiting_citizen --> closed: T20 no response
  investigation --> on_hold: T9
  on_hold --> investigation: T10
  investigation --> pending_approval: T11
  pending_approval --> investigation: T13 returned
  pending_approval --> resolved: T12 four-eyes + step-up
  resolved --> appeal: T14 rating Poor
  resolved --> closed: T15
  closed --> appeal: T16 redirected / not_accepted
  appeal --> assigned: T17 upheld
  appeal --> closed: T18 dismissed
  closed --> investigation: T22 reopen (supervisor)
  closed --> [*]
```

T19 (withdraw) and T21 (merge) go from any open state to `closed`. They are left out of the diagram to keep it readable.

### 1.8 Rules that become tests in Phase 1B
1. Only the transitions T1–T22 exist; any other is refused and audited.
2. `resolved` is reachable only through `pending_approval`, with approver ≠ proposer and a fresh step-up.
3. At most one appeal per case. The appellate officer is outside the original office and is not the original approver.
4. The conflict-of-interest exclusion holds in **every** state and on every transition, including transfer and appeal.
   - **Result (2026-12-13, #655).** New in `tests/Database/CaseStateMachineTest.php`: a person holding the triage, case officer, supervisor and appellate roles across the region is put on the case's exclusion list. A colleague holds the same roles and is not on the list. The case is put in each of the ten states, and in each the excluded person sees no row of it while the colleague sees it. Every staff transition from that state is then tried by the excluded person, with each role the rules allow: 31 tries, T2–T22 including transfer (T6), hold (T9), merge (T21), reopen (T22) and both appeal decisions (T17, T18). Each is refused as an unknown case (P0002) and the state does not move, while the colleague is never refused as unknown. Two faults put in on purpose were caught: the exclusion lifted while a case is on hold, and the transition function not checking it.
5. The resolution clock is unchanged by T6. It pauses only in S5 and S6 and during a declared shutdown.
6. The public stage is a pure function of (state, closure reason, flags). Snapshot tests cover every row of §1.5 in all four languages.
   - **Result (2026-12-13, #657): the pure function, without the four languages.** `tests/Database/ReceiptCredentialTest.php` opens the citizen's view of one case forced through every row of §1.5: the nine open states, the six closure reasons and `merged`, which shows its primary case. Each row is shown with the case plain, `sensitive`, `sea_sh`, urgent, escalated to level 3, carrying the `duplicate_suspected` and `retaliation_reported` flags, and transferred twice. The stage, the sub-note and the closure reason are the same in every variant and match §1.5. The "flags" of this rule are the two sub-notes, which come from the state; the case's own `flags` column does not change what the citizen sees. The stage labels are not yet in `lang/*.json` (the API returns keys), so the snapshots in four languages wait for them (Q186).
7. Every transition writes exactly one `case.state_changed` audit event with:
   - the old and new state
   - the action
   - the actor's role (never a citizen's identity)
   - the reason code
8. After T19 or T21 the receipt and PIN still open the citizen's view.
- **Result (2026-12-13, #645): each rule traced to its tests.** The tests are under `tests/`:
  - Rule 3 was fully tested already: `Database/CaseStateMachineTest.php` (one appeal; the appellate officer is outside the lead office and is not the approver), `AppealClaimsTest.php` and `AppealDecisionsTest.php`.
  - Rule 2, new: `CaseStateMachineTest.php` "reaches resolved only from pending_approval, by T12". The rule list has no other way into `resolved`. Four-eyes and a fresh step-up were already tested there and in `Staff/StepUpEveryActionTest.php`. A second way into `resolved`, added in a migration on purpose, was caught.
  - Rule 5, new: `Database/SlaClocksTest.php` "never pauses a clock in any other state". A case moves through triage, assigned, investigation, pending_approval, a transfer, and then appeal; no clock pauses and the due dates do not move. The pauses in S5, S6 and a shutdown, and an unchanged clock through T6, were already tested there. A pause in `assigned`, put in on purpose, was caught.
  - Partly tested, each with what is still missing:
    - rule 1: every other transition is refused (`CaseStateMachineTest.php`; `Staff/CaseTransitionStatesTest.php` tries every staff action from every state it does not start from). A refusal writes no audit event, so "and audited" is not built.
    - rule 4: the exclusion is tested in several states, on appeal and in every staff page, but not in every state and on every transition, including T6.
    - rule 6: the public stage of every state is tested in PHP and in the database, but not every closure reason and flag, and there are no snapshots in four languages.
    - rule 7: exactly one `case.state_changed` event is checked for the 8 transitions of the walk to closure. The other 13 transitions are not checked, and the reason code is checked only for a few.
    - rule 8: after T19 the case is opened with its proof, not again with the receipt and PIN; a merged case is set up directly, not through T21.
  - These gaps are the next slices. Rule 1's "audited" needs a decision first: refusals are not audited today (Q185).
- **Result (2026-12-13, #645): rule 7 for every transition.** `tests/Database/CaseStateMachineTest.php` "writes exactly one full case.state_changed event for each of T2–T22" starts a fresh case in the state each transition needs and runs it as its real actor: staff through `cases.staff_transition`, `cases.put_on_hold`, `cases.decide_appeal` or `messaging.request_information`, the citizen through `cases.apply_transition`, and the system as `gms_worker`. T8 runs twice, by staff and by the citizen's answer. For each, exactly one new `case.state_changed` event names the transition, the action, the old and new state, the actor kind, the role (none for the citizen or the system) and the reason code. T1 is covered by the filing tests. Four mutations of `cases.apply_transition`, each caught: the reason code dropped, the role dropped, another action written for T15, and a wrong transition code for T21.
- **Result (2026-12-13, #651): rule 8 after a real T19 and T21.** `tests/Database/CaseStateMachineTest.php` "opens the citizen view with the receipt and PIN after a real T19 or T21" files three cases through `RegisterCase`, each with its own receipt and PIN. One is withdrawn by the citizen through `citizen.withdraw`; one is merged into another by a supervisor with a step-up through `cases.staff_transition`. Afterwards `OpenReceipt` opens each receipt with its PIN, and `citizen.case_view` with the new proof shows the withdrawn case as closed and withdrawn, and the merged case with its primary case's progress. Three faults put in on purpose were caught: no proof for a closed case, the withdrawn case hidden from the view, and a merged case showing itself instead of its primary case.
- **Result (2026-12-15, #1032): rule 6 in four languages.** The citizen case page now shows the §1.5 sub-note under the stage (`awaiting_citizen`, `on_hold`) and, at P6, the closure reason's label (Q296). `tests/Database/TrackPagesTest.php` "shows each public stage with its sub-note and closure reason in all four languages" opens one case through the track form, moves it through every row of the §1.5 table but `merged` (which `ReceiptCredentialTest` covers), and reads the page in en, am, om and har. Each line must be text, never empty or a key; a sub-note shows only in the two states that have one, a closure line only when closed. The lines are kept in a snapshot (`tests/.pest/snapshots/Database/TrackPagesTest/`), so any changed text in any language fails the test until the snapshot is updated with `--update-snapshots`. Until the translators' texts arrive, om shows English and har Amharic, its fallback.

### 1.9 Changes from the Gate D prototype (screen C05 state strip)

| Gate D | Now | Why |
|---|---|---|
| `submitted` → `registered` | `registered` only | The receipt is issued at once (screen A15), so there is nothing to wait for between the two |
| `under_review` + `investigation` | `investigation` | Same actor, same clock. The real distinction (accepted or not) is `assigned` → `investigation` |
| `proposed_resolution` | `pending_approval` | Says who acts next: the approver |
| — | `awaiting_citizen`, `on_hold`, `appeal` | Clock pauses and the appeal need their own states (A19, C10, FM-049) |
| Separate end states | `closed` + closure reason | One terminal state; the public label comes from the reason |

The Gate D public stages are unchanged, apart from the added P5 Appeal.

### 1.10 For Lane 2
- **#17 SLA and escalation:** set the numbers named in §1.3 and §1.6:
  - the transfer cap
  - the no-reply period
  - the reopen period
  - the acknowledgement target for paper intake
  - the rating window
  - the appeal window

  Use the clocks as defined in §1.6.
- **#18 Notifications:** one template per "Citizen notified = Yes" row in §1.3, all content-free on SMS and push.
- **#16 Staff console map:** one Filament action per transition T2–T22. The queues are filters on state + attributes.
- **#19 i18n:** keys for P5 and for each closure-reason label in §1.4.

---

## 2. Modules (bounded contexts)

ADR-0001 named eleven modules and left the module map to Phase 1A. This section fixes it, with one change: **Admin & Config is split in two.**
- **Access** holds staff accounts, roles and MFA: the security-critical part.
- **Configuration & Localisation** holds everything else that admins edit.

That makes **twelve modules**.

| # | Module | Owns (aggregates, §3–§6) | Main screens |
|---|---|---|---|
| M1 | **Intake** | `Submission` (short-lived), `AssistedIntake` record | A02–A15, B05–B07, C14, E01, E05 |
| M2 | **Identity & Anonymity** | `ReceiptCredential`, `CitizenAccount`, `VaultEntry`, `UnsealRequest`, `Representation` | A04–A06, A15–A16b, A23, B11, C12 |
| M3 | **Cases & Workflow** | `Case` (with `ReportedParty`, `Assignment`, `Transfer`, `InternalNote`, `ResolutionProposal`, `Rating`, `Appeal`), `CaseLink`, `ConflictDeclaration`, `Task` (v1.1) | A17, A20–A22, A24, C03–C11, C16 |
| M4 | **SLA & Escalation** | `SlaPolicy` (versioned), `CaseClock`, `InterimReply`, `EscalationLadder`, `ShutdownDeclaration`, `HolidayCalendar` | C05, D05–D07 |
| M5 | **Messaging & Notifications** | `Thread` + `Message`, `InformationRequest`, `Notification` (outbox) + `DeliveryAttempt`, `Template`, `ContactPreference`, `Device` | A18, A19, A26, B09, B10, C05b, D08, D16, E03 |
| M6 | **Evidence** | `EvidenceItem` (file, voice note, scanned paper), `CustodyEvent` | A12, C05d |
| M7 | **Directory & Geography** | `Office`, `Unit`, `Position`, `Official`, `Woreda`, `Kebele`, `ReferralDestination` | A03, A09, A10, D01, D02, D09 |
| M8 | **Analytics & Transparency** | Read models only: `CaseFact`, `OpenDataRelease` | A28, C17–C19 |
| M9 | **AI Assist** | `Suggestion`, `CapabilitySwitch` | C05 AI panel, D13, D15 |
| M10 | **Access** (staff) | `StaffUser`, `RoleAssignment`, `StepUpGrant`, `StaffSession` | C01, C01b, D11, D12 |
| M11 | **Configuration & Localisation** | `Category` tree, `Questionnaire` (versioned), `FeatureFlag`, `RetentionPolicy`, `UiTranslation` (ported, see i18n §7) | D03, D04, D10, D13, D14 |
| M12 | **Audit & Records** | `AuditEvent` (hash chain), `LegalHold`, `DataSubjectRequest`, `DeletionCertificate` | C05g, C20, C21, D17 |

### 2.1 Rules between modules
1. **A module changes only its own data.** It reads another module's data only through that module's public application service, or from a domain event (§8). It never reads another module's tables. Phase 1B architecture tests enforce this (ADR-0001).
2. **Cases & Workflow is the centre.** Other modules refer to a case by its `case_id`; only M3 changes a case's state.
3. **AI Assist (M9) never changes anything.** It writes `Suggestion`s. A person accepts or rejects them through the owning module's action. Everything works with every AI capability switched off (FM-078).
4. **Analytics (M8) only reads.** It builds its own read models from events and writes back to no other module. Small numbers are hidden (k ≥ 5, screen A28).
5. **Identity & Anonymity (M2) is the only module that holds who the citizen is.** Every other module sees an `identity_mode` and an opaque reference (§4).
6. **Audit (M12) is written through one audit writer** in the same database transaction as the change it records (ADR-0001). There is no other way to write an audit event.

```mermaid
flowchart LR
  M1[M1 Intake] --> M3[M3 Cases & Workflow]
  M1 --> M2[M2 Identity & Anonymity]
  M1 --> M6[M6 Evidence]
  M3 --> M4[M4 SLA & Escalation]
  M3 --> M5[M5 Messaging & Notifications]
  M3 -.reads.-> M7[M7 Directory & Geography]
  M3 -.reads.-> M11[M11 Configuration & Localisation]
  M9[M9 AI Assist] -.suggests.-> M3
  M3 -- events --> M8[M8 Analytics]
  M10[M10 Access] -.who may act.-> M3
  M3 & M2 & M6 & M10 --> M12[M12 Audit & Records]
```

## 3. The Case aggregate (M3)

A **Case** is one grievance from one filer (or one representative or group) about one matter. It is the unit of SLA, routing, appeal and audit.

### 3.1 What a case holds

| Part | Contents | Notes |
|---|---|---|
| Identity of the case | Internal `case_id` (random, never shown), **case reference** (e.g. `GMS-2019-000418`) | The reference is **not a secret** and is never accepted as a credential; only receipt + PIN (M2) or a signed-in account opens a case. The year is the Ethiopian year |
| How it came in | `channel` (web, app, sms, assisted, paper, telegram), `filed_by` (self, representative, group), `assisted_by` staff reference | One case model for every channel (FM-011) |
| Who filed | `identity_mode` (anonymous, confidential, identified) + opaque `filer_ref` into M2 | Never a name or phone number (§4) |
| What it is about | `category` + `questionnaire_version` + answers; description (original text + `language`); incident date; woreda and kebele; optional map pin (identified only) | The original text is the record. Translations are separate and never overwrite it (i18n §7.4) |
| Who it is about | `ReportedParty` rows: an office, and optionally an official or "unknown official" | Drives the conflict-of-interest exclusion (§5) |
| Handling | `state` and `closure_reason` (§1); `lead_office`; current `Assignment`; `sensitivity` (normal, sensitive, sea_sh, senior_official); `urgent`; `escalation_level`; `transfer_count`; flags (duplicate suspected, retaliation reported, reasonable adjustment needed) | Escalation, SLA health and flags are attributes, not states (§1.1) |
| History inside the case | `Transfer`s, `InternalNote`s (staff only), `ResolutionProposal`s with their approval, `Rating`, `Appeal` (at most one) | Internal notes are a separate entity and never reach the citizen (FM-055) |
| Preferred language | `locale` (har, om, am, en) for letters and notifications | From the citizen's choice, never auto-detected for Harari (A19) |

### 3.2 Rules the aggregate always keeps
1. **State changes go only through the transitions T1–T22** (§1.3), each as one action.
2. **One lead office at a time.** Other offices may help through tasks (v1.1, FM-042), but one office answers for the clock.
3. **At most one appeal**, and once it is decided the case stays closed except for a supervisor's reopen (T22).
4. **A resolution needs an approved proposal:** outcome code, citizen explanation in the case `locale`, and corrective action (FM-046).
5. **Sensitivity only goes up** without a supervisor's recorded reason. Senior-official cases can only be handled in the independent queue (§5).
6. **Nothing that identifies the filer lives on the case.** Contact details, Fayda subject, phone and names are in M2 only.
7. **Deleting is not an action.** Cases end in `closed`; removal happens only under a retention policy (M12) with a deletion certificate.

### 3.3 Merge, split and link (v1.1, C08)
- **Link:** two cases point at each other. Both continue on their own.
- **Merge** (T21): the secondary case closes as `merged` and points to the primary. Messages and evidence stay attached to the case they came in on. Each filer sees **only their own** messages, and the public stage of the primary case. Both receipts keep working.
- **Split:** a multi-issue case becomes two or more new cases, each with a copy of the original text and a pointer back. The filer's receipt opens all of them.

## 4. Identity and anonymity (M2)

### 4.1 Three modes, chosen by the citizen (A04)

| Mode | What staff see | What the system holds | How the citizen gets back in |
|---|---|---|---|
| **Anonymous** | "Anonymous filer" | Nothing about the person. **No IP address or user agent** (FM-022). Messages go only through the case thread | Receipt + PIN (ADR-0017) |
| **Confidential** | "Confidential filer". The name and contact are **sealed** | A `VaultEntry` with name and contact, encrypted under the vault's own key, separate from case data | Receipt + PIN; or the signed-in account |
| **Identified** | Name and contact, to assigned staff only. **Never** to an excluded official (§5) | A `CitizenAccount` (phone OTP, or Fayda pairwise subject in v1.1) and its contact details | Signed-in account (A25), or receipt + PIN |

- **Moving between modes is one-way, towards more identity:** anonymous → confidential → identified (A23, v1.1). The citizen does this, never staff.
- **Result (2026-12-12, #398): adding an identity, part a.** Built in Phase 1B: `database/README.md`, "Adding your identity to an anonymous case, part a". A signed-in citizen holding the proof makes an open anonymous case identified, with their account as the filer; the database refuses any move back and any change of filer, for every case. Anonymous or confidential to a sealed confidential identity is part b (Q158).
- **Result (2026-12-12, #400): adding an identity, part b.** Built in Phase 1B: `database/README.md`, "Adding your identity to an anonymous case, part b: confidential". The holder of the proof for an open anonymous case seals a name (and contact) in the vault, as at T1, and the case becomes confidential; no sign-in is needed (Q159).
- **A representative** (A06) is recorded as a `Representation`: the representative's own identity mode and contact, plus the represented person's details in the vault, and the represented person's consent.
- **Group filing** (v1.1) names one contact person, held the same way.

### 4.2 The vault and unsealing (C12)
- `VaultEntry` lives in M2 under its own database role and encryption key. The data model (#12) gives the detail. A case holds only an opaque `filer_ref`.
- **Unsealing a confidential filer** is an `UnsealRequest`:
  1. A staff member requests it, with a reason and a legal basis (LQ-12, ⚠ needs legal confirmation).
  2. **Two other people** approve: a supervisor and the DPO, each with step-up (ADR-0023).
  3. The identity is shown **once, to the requester only, for that case**. It is not stored anywhere else.

  Every step is audited. The unseal does not change the case state.
- Whether and when the citizen is told about an unseal depends on LQ-12. The working assumption is that they are told, unless a court order forbids it.

### 4.3 The receipt credential
- `ReceiptCredential` belongs to M2 and points to one or more cases (after a split).
- The receipt is shown once. The citizen chooses the PIN. The lookup and lockout rules are in ADR-0017.
- No staff action can reset or reissue it, because that would need an identity the system does not have.

## 5. Conflict of interest and the independent queue (M3)

The brief's hardest rule: **the official a grievance is about must never see it.** The rule is applied in the application layer, again in query scopes, and again in PostgreSQL row-level security (ADR-0003, ADR-0022).

1. **Exclusion set.** For each case, the system works out the staff who may not see it:
   - the staff account linked to each named `ReportedParty` official
   - their direct supervisor in the org directory (M7)
   - anyone with a `ConflictDeclaration` on the case or the official
   - for "unknown official", nobody is excluded automatically; triage may add names

   How far up the line management the exclusion goes is open: **Q35**.
2. **The exclusion covers everything:** viewing, search, queues, dashboards, notifications, exports, AI suggestions and the case's audit trail. Counts in dashboards follow the k ≥ 5 rule, so a small office cannot infer that a case about it exists.
3. **Recomputed when facts change:** a new reported party, a new declaration, or an org-directory change (mover or leaver, D12).
4. **Senior-official cases** go to the **independent queue**, handled by a unit outside the line of the reported official. A senior official is someone at office-head rank or above (the working assumption in Q35). That queue's handlers are themselves checked against the exclusion set.
5. **Staff declare conflicts** (C11) at any time. A declaration excludes them at once, and only a supervisor can clear it, with a reason.

## 6. Other aggregates, module by module

| Module | Aggregate | Key rules |
|---|---|---|
| M1 Intake | `Submission` | Exists only during submission. A valid submission creates the Case (M3), the receipt or account link (M2) and the evidence (M6) in **one transaction**, or nothing at all. Proof-of-work is checked (ADR-0014). Anonymous drafts never reach the server (ADR-0021) |
| M1 | `AssistedIntake` | Records who filed on the citizen's behalf, where, and that the free-of-charge notice was given (FM-003). Paper forms keep the scanned page as evidence |
| M4 SLA | `SlaPolicy` | Versioned. A case keeps the version it started with. Numbers are set in #17 |
| M4 | `CaseClock` | One per clock in §1.6. Driven only by M3 events and shutdown declarations. Computes SLA health |
| M4 | `InterimReply` | Required before an extension. Gives a reason and a new date; the citizen sees both (FM-035) |
| M4 | `ShutdownDeclaration` | Declared and ended by the grievance office head; audited; pauses all running clocks (Q25) |
| M5 Messaging | `Thread` + `Message` | One public thread per case per filer. Survives closure (FM-054). Attachments go through M6. Staff are shown by role, not name, unless configured |
| M5 | `InformationRequest` | Opens T7 and closes with T8; carries the question and reminders |
| M5 | `Notification` | Written to an outbox in the same transaction as its cause. **Content-free** on SMS, push and Telegram: "Your case has an update". Templates come per locale (D08, #18) |
| M6 Evidence | `EvidenceItem` | SHA-256 at upload; scan status (pending, clean, quarantined); metadata stripped; encrypted with its own data key (ADR-0006). The original filename is encrypted metadata. Never deleted except by retention |
| M6 | `CustodyEvent` | Every upload, scan, view, download and export, with actor and reason. Downloads need step-up (ADR-0023) |
| M7 Directory | `Office`, `Unit`, `Position`, `Official` | An official may or may not have a staff account. Movers and leavers update exclusion sets (§5). Names are translated in four locales |
| M7 | `Woreda`, `Kebele`, `ReferralDestination` | Reference data in four locales; referrals include FEACC and the Ombudsman (FM-092) |
| M9 AI | `Suggestion` | Type (category, office, duplicate, spam, redaction, language hint), model and version, input hash, output, and who accepted or rejected it and when. Never stores more citizen text than the case already holds |
| M10 Access | `StaffUser`, `RoleAssignment` | Roles are scoped to an office or unit, and translator roles to a locale (§7). MFA is required (ADR-0023) |
| M10 | `StepUpGrant` | A fresh TOTP, valid for **one** named action on **one** case for 5 minutes |
| M11 Config | `Category`, `Questionnaire` | Questionnaires are versioned. A case keeps the version it was filed with, so old answers always render |
| M12 Records | `AuditEvent` | Append-only and hash-chained. Written with the change, in the same transaction. Holds roles and ids, never a citizen's identity |
| M12 | `LegalHold`, `RetentionPolicy` (M11), `DeletionCertificate` | A hold blocks deletion. Deletion produces a certificate (v1.1, FM-067) |
| M12 | `DataSubjectRequest` | Access and correction for identified users (FM-068, MVP). Anonymous filers cannot be identified, so their rights are exercised through the receipt |

## 7. Actors and roles

These are the conceptual roles. Permissions per action and the ABAC rules are in the data model (#12). Lane 2 maps them to Filament in #16.

| Role | Site | Scope | Can (in short) |
|---|---|---|---|
| Citizen | Citizen | Own cases (receipt or account) | File, track, message, answer requests, withdraw, rate, appeal |
| Representative | Citizen | Cases filed for someone | As citizen, for those cases |
| Intake clerk | Staff | Office | Assisted and paper intake (C14) |
| Triage officer | Staff | Grievance Office | T2–T4; sensitivity; duplicate checks |
| Case officer | Staff | Unit | T5–T11, T20 request; messages; evidence; tasks |
| Supervisor | Staff | Unit or office | Approve T9, T12, T20; T13; T21, T22; clear conflict declarations; approve unseal |
| Office head | Staff | Office | Escalation target; declares shutdowns (grievance office head); office reports |
| Appellate officer | Staff | Outside the original office | T17, T18 |
| Independent-queue handler | Staff | Senior-official cases | As case officer and supervisor, for that queue only |
| President's Office viewer | Staff | Region | Dashboards and reports (k ≥ 5); no case text |
| Auditor | Staff | Region | Read the audit log and integrity status (C20, D17); no case text unless granted per case |
| DPO | Staff | Region | Data-subject requests, retention, legal hold; approves unseal |
| Translator (per locale) | Staff | One locale | Draft UI and reference-data strings (i18n §4); translate citizen text for staff |
| Language reviewer (per locale) | Staff | One locale | Approve another person's strings |
| Content owner | Staff | Reference data | Categories, questionnaires, templates, referral directory |
| Administrator | Staff | System | Users and roles, flags, channels. **Cannot read case content** by role alone |

Rules:
- **Separation of duties:** proposer ≠ approver (T12); requester ≠ approvers (unseal); translator ≠ reviewer for the same string.
- **Every role is subject to the exclusion set** (§5), including administrators and auditors.

## 8. Domain events

These are the events the AsyncAPI spec will describe in Phase 1B. Payloads carry **ids, codes and timestamps only**: no citizen text, names or contact details.

| Event | Emitted by | Used by |
|---|---|---|
| `case.registered` | M3 (T1) | M4 clocks, M5 acknowledgement, M8, M9 suggestions |
| `case.state_changed` | M3 (every transition) | M4, M5, M8 |
| `case.transferred`, `case.escalated` | M3, M4 | M5, M8 |
| `case.sla_at_risk`, `case.sla_breached` | M4 | M3 escalation, M5 staff alerts, M8 |
| `case.exclusions_changed` | M3 (§5) | RLS helper tables, search index |
| `message.posted`, `information.requested` | M5 | M5 notifications, M8 |
| `evidence.uploaded`, `evidence.scanned` | M6 | M3 workspace, M9 |
| `identity.unseal_requested`, `identity.unsealed` | M2 | M12, M5 (staff alerts) |
| `rating.recorded`, `appeal.lodged` | M3 | M4, M5, M8 |
| `shutdown.declared`, `shutdown.ended` | M4 | M4 clocks, M5 |
| `suggestion.created`, `suggestion.decided` | M9 | M8 (AI governance, D15) |

- **Result (2026-12-12, #404): how these events are carried.** Built in Phase 1B: [`api/asyncapi.yaml`](api/asyncapi.yaml) and Q161. There is no broker: each event is an `audit.events` row (and, for the citizen, a notice in the outbox) written in the same transaction as the change; Q161 maps each event above to the audit action that carries it. The AsyncAPI spec describes what crosses a process boundary: the `evidence-scan` queue, outside notices through the `NoticeGateway` port, and app sync by push (planned).

## 9. Glossary, open points and hand-offs

### 9.1 Glossary
English working terms, used in code and docs. Translations go through the translators (#19).

| Term | Meaning |
|---|---|
| Case | One grievance; the unit of SLA, routing, appeal and audit |
| Case reference | The human-readable number (`GMS-2019-000418`). Not a secret |
| Receipt | The secret 16-character code that, with the PIN, opens an anonymous or confidential case |
| Filer | Whoever filed: the aggrieved person, a representative or a group |
| Reported party | The office and, optionally, the official a case is about |
| Lead office | The one office answerable for the case's clock |
| Exclusion set | Staff who must never see a case (§5) |
| Public stage | What the citizen sees (§1.5); computed, never typed |
| Closure reason | How a case ended (§1.4) |
| Vault | Where confidential identities are sealed (§4.2) |
| Unseal | The break-glass act of revealing a sealed identity |

### 9.2 Open points
- **Q35:** how far up the line management the conflict exclusion goes, and who counts as a senior official. Working assumption: the named official and their direct supervisor are excluded; office-head rank and above goes to the independent queue. ⚠ client policy.
- **LEG-39 vs ADR-0023:** LEG-39 asks for a phishing-resistant or hardware factor for admins and vault roles (supervisor and DPO approving unseal). ADR-0023 has TOTP at MVP and passkeys in v1.1. This is for the threat model (#13) to weigh: either bring passkeys forward for those roles or record a deviation.

### 9.3 Hand-offs
- **#12 data model (Lane 1):** tables for every aggregate in §3–§6; the vault's separate role and key; the RLS helper for exclusion sets; the locale type and translation storage from i18n §7.
- **#13 threat model (Lane 1):** the vault and unseal (§4.2), exclusion sets (§5), receipt (§4.3), LEG-39.
- **#16 staff console map (Lane 2):** roles in §7; one Filament action per transition; the independent queue.
- **#18 notifications (Lane 2):** the events in §8 that notify someone.
