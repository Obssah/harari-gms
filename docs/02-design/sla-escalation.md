# SLA and escalation design

- **Deliverable:** Phase 1A, work-plan item 8 (issue #17). **Lane 2.**
- **Builds on:** the case states, transitions and clocks in [`domain-model.md`](domain-model.md) §1 (Lane 1, #9). This page sets the **numbers** that §1.10 hands to Lane 2, and the rules for counting, pausing, extending and escalating.
- **Sources:**
  - [benchmark report](../01-research/benchmark-report.md) §2.1 (CPGRAMS: 21 days, an interim reply, an appeal decided in 30 days, one appeal) and §2.8 (PHSO: acknowledgement within 3 working days)
  - [feature matrix](../01-research/feature-matrix.md) FM-034 to FM-041, FM-048 and FM-049
  - Gate D screens C05, C07, C10, D05, D06 and D07
- **Status:** design only. Every number here is a **default in a versioned `SlaPolicy`** (domain model §6), which an administrator changes on screen D05 without a deploy. Until the client sets local targets (Q08, Q10, Q36), the defaults below are the working assumptions A09 and A28.

## 1. The numbers

### 1.1 Clocks (domain model §1.6)

| Clock | Standard | Urgent | Unit | Source | Status |
|---|---|---|---|---|---|
| Acknowledgement, digital channels (web, app, SMS) | Immediate (the receipt) | Immediate | — | Domain model T1 | Fixed |
| Acknowledgement, **paper and assisted intake** | **3** | **1** | Working days from the date stamped on the form to `registered` | PHSO (benchmark §2.8); A09 | A09 |
| First response (entering `assigned` → `investigation`) | **3** | **1** | Working days. Restarts at each assignment, including a transfer | Gate D D05 | A28 |
| **Resolution** (`registered` → `resolved` or `closed`) | **21** | **5** | Calendar days | CPGRAMS (benchmark §2.1); A09 | A09 |
| Appeal decision (`appeal` → `assigned` or `closed`) | **30** | **10** | Calendar days | CPGRAMS (benchmark §2.1); FM-049 | A09, Q10 |
| Resolution after an upheld appeal (T17) | **21** | **5** | Calendar days, **a new clock** | Domain model T17 | A28 |

### 1.2 Periods named in the domain model (§1.10)

| Period | Default | Rule | Status |
|---|---|---|---|
| **Transfer cap** (T6) | **2** transfers | The case may visit at most 3 offices. After the second transfer, only the Grievance Office supervisor can transfer, and the office they name becomes the **fixed lead office**: it cannot transfer again, and it answers for the outcome (§4) | A28 |
| **No-reply period** (T20) | **14** calendar days if the citizen has a contact channel; **28** if not (receipt-only anonymous filers, who must check in themselves) | At least two reminders where there is a channel (day 5 and day 10). Closing needs supervisor approval (domain model T20) | A28 |
| **Rating window** (T14, T15) | **14** calendar days from `resolved` | If the citizen rates "Poor" within the window, an appeal opens (T14). Any other rating closes the case at once. No rating means it closes when the window ends (T15) | A28 |
| **Appeal window** after `redirected` or `not_accepted` (T16) | **30** calendar days from `closed` | One appeal per case | A09, Q10 |
| **Reopen period** (T22) | **90** calendar days from `closed` | Only to correct an error; never after `withdrawn` (domain model T22) | A28 |
| **On-hold review** (T9, T10) | A review date ≤ **30** calendar days ahead (domain model S6) | The officer is reminded on the review date. If no action is taken within 3 working days, the case escalates to the supervisor (§5) | Domain model |
| **Retaliation check-ins** (v1.1) | 30, 90 and 180 days after closure | Scheduled tasks; not a clock | Domain model §1.2 |

- **Result (2026-12-11, #172): the on-hold review reminder.** On the review date, the hold shows in the staff notification centre of the officer who holds the case and of the person who placed the hold. It stays there while the hold is open (`database/README.md`, "The staff notification centre").
- **Result (2026-12-11, #180): a hold is renewed.** On the review date, a supervisor or the queue handler can give the hold a later review date (at most 30 days ahead) with a public note to the citizen, instead of resuming the case (Q61). The reminder, the review-due queue and the L1 escalation follow the new date (`database/README.md`, "Renewing a hold's review date").
- **Result (2026-12-11, #184): the reopen period is enforced.** Built in Phase 1B: `database/README.md`, "The reopen period". T22 is refused once the case has been closed longer than the `reopen_days` of the policy version it was registered with (90 days by default), and the step-up grant is not spent.

### 1.3 Thresholds

| Threshold | Default |
|---|---|
| SLA health **at risk** | 75 % of the clock's allowed time used |
| SLA health **breached** | 100 % used |
| **First extension** (§3) | Up to **21** calendar days, approved by the supervisor |
| **Further extensions** | Up to 21 days each, approved by the **office head**. At most **2** extensions in total. After that, only the President's Office escalation level (L3, §5) can extend |

## 2. How clocks count

### 2.1 Time and days
- **Instants are stored in UTC** (`timestamptz`). **Days are local days in Africa/Addis_Ababa** (i18n design §6.1, PR #27).
- **Calendar-day clocks** (resolution, appeal, the periods in §1.2) end at **23:59:59 local time** on the last day. Day 1 is the day after the clock starts. Weekends and holidays count. A deadline that falls on a holiday **does not move**: the clock is short, and staff plan around it.
- **Working-day clocks** (acknowledgement of paper intake, first response) count Monday to Friday, minus holidays from the holiday calendar (§6). They end at 23:59:59 local time on the last working day.
- Display: the **date only**, in the citizen's calendar. Staff see the date and the time left, e.g. "4 days 6 h".

### 2.2 Pauses
A clock is paused:
- in `awaiting_citizen` (resolution clock only)
- in `on_hold` (resolution clock only)
- during a **declared shutdown** (§7): every running clock and period

How a pause is counted:
- **Paused time is counted to the minute and added to the deadline.** For calendar clocks the deadline then rounds **up** to the end of that local day, so a pause never shortens anyone's time. For working-day clocks the deadline moves by the number of working days the pause covered, rounded up.
- **Overlapping pauses count once.** For example, a shutdown while the case is `awaiting_citizen` adds the overlapping time only once.
- Each pause is a row on the `CaseClock` (start, end, reason: state or shutdown id). Its effect is never hidden: staff see "+3 days paused (awaiting citizen)".

### 2.3 What never changes a clock
- **A transfer** (T6) does not restart the resolution clock (domain model §1.3; benchmark F02). It does start a new first-response clock at the receiving office.
- **Escalation** changes who is alerted, not the deadline.
- **Changing the category or the urgent flag** after registration changes the clock only if a supervisor confirms it with a reason. The deadline is then recomputed from the original start, never from the change.
- **A policy change** applies to new cases only. A case keeps the `SlaPolicy` version it started with (domain model §6).

### 2.4 Which policy a case gets
- **Policies are set per category and priority** (urgent or standard), as on screen D05. A category with no policy of its own uses the region's default.
- **The urgent flag** is set at triage or by the officer, with a reason. It may be suggested by AI in v1.1 (FM-038), but a person always sets it. Removing it needs a supervisor.
- **Senior-official cases** (the independent queue, domain model §5) use the same numbers. Their escalation ladder is different (§5.2).

## 3. Interim replies and extensions (FM-035)
1. **An extension needs an interim reply first.** The officer cannot move a deadline without sending the citizen an interim reply with:
   - a **reason code**, from a list on D05: waiting for another office, field visit needed, complex matter, legal advice needed, high volume
   - a **public explanation** in the case language
   - the **new expected date**
2. **Approval:** the first extension is approved by the supervisor, and further extensions by the office head (§1.3). Each is an audited action, with step-up for the second and later ones.
3. **The citizen sees the new date** on screen A17 and gets a content-free notification (#18). The reason is shown on the case page, not in the SMS.
4. **Reports count both:** "met the original deadline" and "met the extended deadline". An extension never turns a breach into a success in the statistics (FM-080).
5. **A breach with no interim reply** escalates one level higher than a breach with one (§5.1).

## 4. Transfers and the lead office (FM-041)
1. **Each transfer needs a reason code** (not our mandate, another office's mandate, wrong woreda, conflict of interest) and a note to the receiving office.
2. **The resolution clock keeps running** (§2.3). The receiving office sees the time already used.
3. **The cap:**
   - **Transfers 1 and 2:** by the officer or supervisor of the current lead office.
   - **After the second transfer:** only the **Grievance Office supervisor** can transfer, after checking the case. The office they name becomes the **fixed lead office**. It may ask other offices for help through tasks (v1.1, FM-042), but it cannot hand the case on.
4. **A transfer because of a conflict of interest does not count towards the cap.** The exclusion rules (domain model §5) must never be blocked by the cap.
5. **The citizen gets a content-free "update" notice** (domain model T6). The public stage stays P3.
6. **"Not our office" is never a closure reason** (benchmark §2.1, CPGRAMS §7.1). A case outside the GMS's scope is closed as `redirected`, with a referral from the directory (T4).

## 5. Escalation ladder (FM-039, screen D06)

### 5.1 Standard ladder

| Level | Who is alerted | Triggered when (any of) |
|---|---|---|
| **L0** | The assigned officer | 50 % of resolution time used: a reminder only |
| **L1** | The officer's **supervisor** | 75 % of resolution time used (at risk); the first-response clock breached; an on-hold review date passed by 3 working days; an information request unanswered after the second reminder |
| **L2** | The lead office's **office head** | The resolution clock breached **with** an interim reply; L1 open for 3 working days with no action logged |
| **L3** | The **Grievance Office head** in the President's Office | The resolution clock breached **without** an interim reply; breached by more than 7 days; the transfer cap reached; any breach on an urgent case |

- **What escalation does:**
  - it raises `escalation_level` on the case (an attribute, not a state, domain model §1.1)
  - it alerts that person in the staff site, and by SMS or email if they choose (#18)
  - it shows the case in that person's escalation queue

  It never changes the state or the deadline.
- **The level only goes up.** It returns to L0 only when the case leaves the breach condition, for example after an approved extension. Every change is audited.
- **"No action logged"** means none of these: a state change, a message to the citizen, an internal note or a task.

### 5.2 Exclusions come first
- **An excluded person is skipped.** Before each alert, the recipient is checked against the case's exclusion set (domain model §5). If they are excluded (for example, the office head is the reported official's supervisor), the alert goes to the **next level up**. The skip is audited, without naming why to the skipped person.
- **Senior-official cases** escalate inside the independent queue: the queue handler, then the queue supervisor, then the Grievance Office head. They never go to the reported official's own line.
- **Unassigned and triage cases** escalate to the triage supervisor at L1 and to the Grievance Office head at L2.

### 5.3 The President's Office view
The **President's Office viewer** role (domain model §7) sees L3 counts and ageing on the dashboard (C17), with k ≥ 5. It sees no case text and gets no per-case alerts.

## 6. Holiday calendar (screen D07)
- **One calendar per Ethiopian year** (Meskerem 1 to Pagume 5 or 6), applying to the whole region. Working days are Monday to Friday minus the listed holidays (working assumption A28; ⚠ whether regional offices work on Saturday is asked in Q36).
- **Fixed holidays** are entered once, as Ethiopian dates, and repeat each year. These include Enkutatash (New Year), Meskel, Genna, Timket, Adwa Victory Day, Labour Day, Patriots' Victory Day and the Downfall of the Derg. ⚠ The list is checked each year against the federal list, plus any Harari regional holidays (Q36).
- **Movable holidays** (Siklet, Fasika, Eid al-Fitr, Eid al-Adha, Mawlid) are entered **each year** by a content owner and **confirmed by a second person**. The Islamic holidays depend on moon sighting, so the calendar allows their date to be **corrected up to the day itself**.
- **What a change recomputes:** it recomputes the working-day deadlines of open cases whose clock covers that date. The deadline **never moves earlier** than the one already shown to the citizen. Past dates are read-only.
- **An alert goes to the administrators** 60 days before Meskerem 1 if next year's movable holidays are not yet entered. Until they are, those dates count as working days, which is the stricter reading for staff, not the citizen.

## 7. Shutdown pauses (FM-037, Q25)
1. **Declared by the Grievance Office head**, or a deputy they name (working assumption in Q25), on screen D05, with:
   - the type: internet, SMS, or both
   - the start, which **may be backdated up to 72 hours**, with a reason, because a shutdown may stop anyone from declaring it at once
   - a public note in four languages
2. **Scope:** region-wide in the MVP. Per-woreda declarations are v1.1.
3. **Effect:** **every running clock and period pauses**: first response, resolution, appeal, the rating window and the no-reply period. Citizens cannot reach the system, so they must not lose time either (§2.2).
4. **Ending:** the head declares the end time, which cannot be in the future and cannot be backdated more than 72 hours. A shutdown open for 7 days sends a daily reminder to confirm it is still on.
5. **The citizen sees it:** every open case shows "Time limits were paused from <date> to <date> because of a network shutdown", in the case language.
6. **Audit:** declaring, editing and ending are step-up actions (ADR-0023), each with a reason. A backdated start is shown as backdated in reports.

## 8. What the citizen sees
- **The expected decision date** on A17 is the resolution deadline, including pauses and approved extensions. It shows in the citizen's calendar (i18n §6.1).
- When a date moves because of a pause, an extension or a shutdown, **the reason is shown** in the case timeline. Notifications carry no reasons (#18).
- The citizen never sees SLA health, escalation levels or the names of the people alerted.

**Built (2026-12-10, #129):** the expected decision date, as `expected_by` in `citizen.case_view` and on `GET /api/v1/cases/{caseId}` (`database/README.md`, "The citizen's expected decision date"). An open pause counts as if it ended now. The reasons in the timeline come with M5.

**Built (2026-12-10, #131):** rule 10 for the transfer cap, the rating window and the appeal window. They come from the case's own policy version (`database/README.md`, "The case's own policy numbers"); an urgent case gets the urgent appeal window.

## 9. Rules that become tests in Phase 1B
1. For a resolution clock started at local 2026-09-11 10:00, with no pauses, the deadline is local 2026-10-02 23:59:59 (21 days, day 1 = 12 September).
2. A transfer does not change the resolution deadline, and does start a new first-response clock.
3. Any pause, however short, moves a calendar deadline to the end of a later local day: 3 h 10 min adds 1 day, 25 h adds 2 days.
4. Overlapping pauses (a shutdown during `awaiting_citizen`) count once.
5. A holiday added inside a working-day clock moves its deadline later; deleting a holiday never moves a shown deadline earlier.
6. An extension without an interim reply is refused; a third extension without L3 is refused.
7. "Met the original deadline" stays false after an extension.
8. An alert to an excluded person goes to the next level instead, and the excluded person gets nothing.
9. After 2 transfers, `TransferCase` is refused for everyone except the Grievance Office supervisor; a conflict-of-interest transfer is allowed and does not count.
10. A case keeps its `SlaPolicy` version after the policy changes.
11. Every boundary is tested at 20:59 and 21:00 UTC, the local midnight.

**Built (2026-12-10, #119):** rules 1, 3, 4, 5 and 11, in `App\Domain\Sla\DeadlineCalculator` and `SlaHealth`, with tests in `tests/Unit/Sla/`. Two readings of §2.2 are fixed there:
- A **working-day** deadline moves by the paused seconds that fall on local working days, divided by 24 hours and rounded up. A pause wholly on a weekend or a holiday moves it by nothing.
- **SLA health** compares the time used, less paused time, with the time the clock allows with no pauses.

**Built (2026-12-10, #123):** rules 2, 4, 5, 10 and 11 at the database, in `sla.case_clocks` and `sla.clock_pauses` (`database/README.md`, "Case clocks"). `sla.deadline()` follows the same rules as the PHP calculator, and a test compares the two on random clocks.

**Built (2026-12-10, #125):** rules 6 and 7, in `sla.interim_replies` and `sla.extensions` (`database/README.md`, "Interim replies and extensions"). The approver is never the officer who sent the interim reply.

**Built (2026-12-10, #127):** rule 8 and the ladder of §5.1, in `sla.escalation_events` and the worker command `gms:sla-escalate` (`database/README.md`, "The escalation ladder"). Two readings are fixed there:
- An alert goes to the next level up only when **nobody** is left at its level once the excluded are skipped.
- "Returns to L0" applies when the case is in no breach and should be at a lower level, for example after an extension or at closure.

The triggers that need messages, notes or tasks (§5.1: the on-hold review date, the unanswered information request, "no action logged") come with M5. Who is alerted where §5 names no role: Q50.

- **Result (2026-12-11, #150): the no-reply period and the request reminders.** Built in Phase 1B: `database/README.md`, "Information request reminders and T20". T20 waits for the period of §1 and, with a channel, both reminders. The reminder days and the period both move on by declared shutdown time (§7.3). A case with no policy version uses 14 and 28 days (A28).
- **Result (2026-12-11, #152): the unanswered information request (L1).** Built in Phase 1B: `database/README.md`, "Escalating an unanswered information request". A request still open one day after the second reminder raises the case to L1 (Q54). Once the request ends, the case returns to L0.
- **Result (2026-12-11, #154): the on-hold review date (L1).** Built in Phase 1B: `database/README.md`, "On hold, with its review date". A hold whose review date is passed by 3 working days raises the case to L1. Once the case leaves `on_hold`, it returns to L0. The officer's reminder on the review date (§1) and the review-due queue come later.
- **Result (2026-12-11, #156): L1 with no action (L2).** Built in Phase 1B: `database/README.md`, "L1 with no action". A case at L1 for more than 3 working days with no audit event by staff on the case raises to L2 (trigger `no_action`; Q55). A staff action returns it to L1, or to L0 if no L1 cause remains, and the 3 working days count anew from the new L1 step.
- **Result (2026-12-11, #162): the citizen hears of an interim reply (§3.3).** Built in Phase 1B: `database/README.md`, "Interim replies on the citizen's case page". Sending an interim reply queues a content-free notice (event `interim_reply`). While the resolution clock runs, the case page shows the latest interim reply's reason, explanation and new date. The expected decision date moves only once the extension is approved (Q56).
- **Result (2026-12-11, #168): L0 goes to the officer who accepted the case.** Built in Phase 1B: `database/README.md`, "L0 alerts to the officer who accepted the case". Once someone has accepted the case's open assignment (#164), the L0 reminder goes only to them. If they are excluded or gone, it climbs to L1 (rule 8). Until someone accepts, it goes to the lead office's case officers (Q50).
- **Result (2026-12-11, #192): the urgent flag (§2.4).** Built in Phase 1B: `database/README.md`, "The urgent flag". `SetUrgent` and `ClearUrgent` change the flag with a reason, and each change is kept in `cases.urgency_changes` (Q64). The flag changes the escalation ladder at once; the deadline stays until a supervisor confirms a clock change (§2.3), which is still to build.
- **Result (2026-12-11, #194): manual escalation (§5).** Built in Phase 1B: `database/README.md`, "Escalating a case by hand". `EscalateManually` raises the case one level above both its own level and the person's, with a reason, and alerts through the ladder (Q65). The automatic run no longer resets a case while a manual step stands and its resolution clock runs.
- **Result (2026-12-11, #198): confirming a clock change (§2.3).** Built in Phase 1B: `database/README.md`, "Confirming a clock change". `ConfirmClockChange` moves the case to the policy of its current category and urgent flag, as that policy stood when the case was registered, and recomputes its running clocks from their start (Q67). Each confirmation is kept in `sla.policy_changes`.
- **Result (2026-12-11, #280): the ladder's numbers are in the SLA policy (§5.1, D06).** Built in Phase 1B: `database/README.md`, "Configurable escalation ladders". The L0 share, the L1 share, the days late for L3, the working days past a hold's review date and the working days at L1 with no action are numbers of each SLA policy version (Q105). A case climbs by the version its resolution clock runs on; existing versions keep 50 %, 75 %, 7, 3 and 3. Who is alerted, and the exclusions, stay fixed.
- **Result (2026-12-11, #285): publishing a policy version.** Built in Phase 1B: `database/README.md`, "Publishing SLA policy versions". An administrator publishes a version with a reason and a fresh step-up (`sla.policy_publish`), like declaring a shutdown (§7); both are kept on the version, and the reason is on the audit chain (Q107). `SlaPolicies` lists the policies with the version in force and each policy's history, for D05 and D06.
- **Result (2026-12-11, #287): the holiday calendar screen's actions (§6, D07).** Built in Phase 1B: `database/README.md`, "Holiday calendar actions". `HolidayCalendar` lists an Ethiopian year by date (fixed holidays on that year's date, that year's movable ones), and lets a content owner enter, move and remove holidays; a second content owner confirms. Past dates are read-only.
- **Result (2026-12-12, #327): retaliation check-ins.** Built in Phase 1B: `database/README.md`, "Retaliation check-ins". Each is due 30, 90 or 180 days after the Addis Ababa date the case closed, a date and not a clock; `gms:retaliation-checkins` asks the due ones daily on the worker (Q124).
- **Result (2026-12-12, #358): the citizen sees the shutdowns (§7.5).** Built in Phase 1B: `database/README.md`, "Shutdowns on the citizen's case". After the receipt and PIN, the citizen site and app list each declared shutdown in the case's life, with its start and end in Addis Ababa time, its kind and its public note key, never the staff reason (Q139).
- **Result (2026-12-13, #661): a conflict-of-interest transfer and the cap (§4 rule 4, §9 rule 9).** Built in Phase 1B: `database/README.md`, "Conflict-of-interest transfers and the cap". A T6 with reason code `conflict_of_interest` is allowed past the cap, for any role that may transfer, and does not add to `transfer_count`, so it brings no L3 escalation either. Any other reason keeps the cap. Who may choose the reason, and whether it should need a recorded conflict, is Q187.

## 10. For other lanes and issues
- **#18 Notifications (Lane 2):**
  - reminders to the citizen on day 5 and day 10 of an information request
  - the interim reply and its new date
  - the shutdown note on each open case
  - staff alerts for L0–L3
  - the reminder that next year's holiday calendar is missing
- **#16 Staff console map (Lane 2):**
  - screens D05 (policies, shutdowns), D06 (ladders) and D07 (holidays)
  - the actions `ExtendDeadline`, `DeclareShutdown`, `EndShutdown`, `SetUrgent` and `ClearUrgent`
  - the escalation queues
  - the clock panel on C05
- **#12 Data model (Lane 1):** `SlaPolicy` (versioned per category × priority), `CaseClock` with pause rows, `InterimReply`, `Extension`, `EscalationEvent`, `ShutdownDeclaration`, `HolidayCalendar`. `escalation_level` and `transfer_count` on the case.
- **#13 Threat model (Lane 1):** backdating shutdowns and editing holidays are ways to move deadlines, which is why both need step-up, a second person or an audit trail.

## 11. Open points

| # | Point | Owner | Logged as |
|---|---|---|---|
| 1 | Local SLA targets per category | Client | Q08, A09 |
| 2 | Appeal window and appellate officer | Client | Q10, A09 |
| 3 | Transfer cap, no-reply, rating and reopen periods, first-response target, extension limits; Saturday working; regional holidays | Client | **Q36**, **A28** |
| 4 | Who declares shutdowns, and whether clocks pause | Client | Q25 |
| 5 | Whether a withdrawn serious allegation continues | Client | Q32 (Lane 1) |
