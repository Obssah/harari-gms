# Domain model

**Phase 1A · Lane 1 (`obssa`).** This file grows in two steps:
1. **§1, case states and public stages:** issue #9. This is the interface Lane 2 needs, and it is merged first.
2. **The rest of the domain model:** entities, aggregates and module boundaries, in issue #11.

Until §1 is merged, Lane 2 treats the open pull request as a draft.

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
5. The resolution clock is unchanged by T6. It pauses only in S5 and S6 and during a declared shutdown.
6. The public stage is a pure function of (state, closure reason, flags). Snapshot tests cover every row of §1.5 in all four languages.
7. Every transition writes exactly one `case.state_changed` audit event with:
   - the old and new state
   - the action
   - the actor's role (never a citizen's identity)
   - the reason code
8. After T19 or T21 the receipt and PIN still open the citizen's view.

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
