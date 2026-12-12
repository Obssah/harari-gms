# Staff console map: every staff and admin screen as Filament

- **Deliverable:** Phase 1A, work-plan item 5 (issue #16). **Lane 2.**
- **Builds on:**
  - [ADR-0022](../adr/0022-staff-admin-console.md): two Filament 5 panels, policies everywhere, writes only through actions, exclusions applied three times
  - [ADR-0020](../adr/0020-two-site-split.md) (staff site only) and [ADR-0023](../adr/0023-staff-identity.md) (MFA and step-up)
  - [`domain-model.md`](domain-model.md): transitions T1–T22 (§1.3), modules (§2), roles (§7)
  - the [data model](data-model.md): schemas, `gms_staff`, RLS and `app.purpose`
  - the SLA design (PR #30), the notification design (PR #32), the i18n design (PR #27) and the port list (PR #26)
  - Gate D screens C01–C21 and D01–D18 ([screen index](../13-ux-design/screen-index.md))
- **Status:** design only. The Gate D mock-ups are the reference for content and flows, not for pixels (ADR-0022).

## 1. Rules every screen follows
1. **Two panels on the staff host only** (ADR-0020, ADR-0022):
   - **`staff`** at `/`: case work and oversight (C screens)
   - **`admin`** at `/admin`: configuration (D screens)

   A staff route on the citizen host answers 404. **Every panel route runs behind `RestrictStaffNetwork`** (architecture §6), which replaces the portals' `RestrictAdminByIp` and **fails closed**: if the network check cannot decide, the request is refused.
2. **Sign-in:** every user signs in with MFA (C01). Actions marked **step-up** need a fresh TOTP, valid for one action on one case for 5 minutes (C01b; data model `access.step_up_grants`).
3. **Every resource, page and action has a policy.** A resource or action without one fails CI (architecture test, ADR-0022).
4. **Writes go only through application actions.** Filament forms call the domain actions named in the tables below. **No resource has a default Edit, Delete or bulk action on case data.** `CreateAction`, `EditAction` and `DeleteAction` appear only on configuration resources in the admin panel, and even there they call actions that write the audit log.
5. **Exclusions come first, three times** (domain model §5): the global query scope, the policy, and RLS for `gms_staff`. **Nobody is above the exclusion set**, including administrators, auditors and the DPO (data model §5.2).
6. **Each panel and page sets `app.purpose`** for RLS (data model §5.2):
   - `case_work` for C02–C16
   - `report` for C17–C19
   - `audit_review` for C20 and D17
7. **`identity` is never a Filament resource.** Only the unseal page (C12) calls the vault functions (data model hand-off to #16). Sensitive fields never appear in table columns or in global search; they appear only behind an audited **reveal** action.
8. **No export or bulk action without a named action**, step-up and an audit entry (ADR-0022 rule 4).
9. **Filament global search** is on only for configuration resources, which hold no personal data. Case search is the permission-filtered C04 page.
10. **Jobs started from a screen run as a system actor.** A queued job that a page or action starts runs as a purpose-limited **system actor** (architecture §4.2), never as the user who clicked. The audit log records both: the user who started it and the actor that ran it.
11. **Staff are shown to citizens by role**, unless the client decides otherwise (Q18). Staff see each other by name.

## 2. Screen map: the `staff` panel

**Kinds:**
- **Resource:** a Filament resource with list and view pages. There is no edit page for case data.
- **Page:** a custom Filament page.
- **Modal:** an action modal opened from another screen.
- **Widget:** a dashboard widget.

| Screen | Filament kind and name | Who (domain model §7) | Policy | Actions (domain action, transition) | Step-up | MVP |
|---|---|---|---|---|---|---|
| **C01** Staff sign-in + MFA | Filament auth pages, with `AppAuthentication` required (port list part 6) | Every staff user | — | Sign in; set up MFA; use a recovery code. "My sessions" reads Valkey (data model §3.7) | — | MVP |
| **C01b** Step-up dialog | Modal `StepUpModal`, used by every step-up action | Every staff user | — | Issues a `StepUpGrant` for one action on one case | — | MVP |
| **C02** My work | Page `MyWorkDashboard`, with widgets: today's actions, my SLA list, interim replies due, my escalations | Case officer, supervisor, office head, triage officer | `viewOwnWork` | Links into C05 only | — | MVP |
| **C03** Queues and inbox | Resource `CaseResource`, list page with queue tabs (§4) | Every case role, filtered by scope | `CasePolicy::viewAny` + query scope + RLS | Opens C05. **No bulk actions** in MVP (§6) | — | MVP |
| **C04** Search | Page `CaseSearch`, over the permission-filtered index (ADR-0005; data model §7) | Every case role | `CasePolicy::search` | — | — | MVP |
| **C05** Case workspace | `CaseResource` view page, with tabs as relation managers or infolists: Overview, Messages (C05b), Evidence (C05d), Timeline, Notes, Audit (C05g) | Whoever can view the case | `CasePolicy::view` | Header actions: one per transition T2–T22 (§3), plus SLA, messaging, evidence and conflict actions (§3.2) | As in §3 | MVP |
| **C05b** Public messages | Relation manager `MessagesRelationManager` on C05 | Assigned officer, supervisor | `MessagePolicy::create` | `PostMessage`; `RequestInformation` (T7); template picker per locale (D08). The composer is marked "PUBLIC: the citizen will read this" | — | MVP |
| **C06** Triage | Page `TriageCase`: a guided form over one case | Triage officer | `CasePolicy::triage` | `StartTriage` (T2), `RouteCase` (T3), `CloseEarly` (T4), `SetSensitivity`, `SetUrgent`, `MarkDuplicateSuspected`; AI suggestions accept or reject (M9) | — | MVP |
| **C07** Transfer and escalate | Modals `TransferCaseModal` and `EscalateCaseModal` on C05 | Officer, supervisor; after the cap only the Grievance Office supervisor (SLA §4) | `CasePolicy::transfer`, `::escalate` | `TransferCase` (T6), `EscalateManually` | — | MVP |
| **C08** Merge, split, link | Modals on C05 | Supervisor | `CasePolicy::merge` | `MergeCase` (T21), `SplitCase`, `LinkCases` | Merge: step-up | v1.1 (link: MVP) |
| **C09** Resolution and approval | Modal `ProposeResolution` (officer); page `ApproveResolution` (supervisor), showing the proposal, the citizen explanation and the letter preview side by side | Officer; supervisor ≠ proposer | `ResolutionPolicy::propose`, `::approve` | `ProposeResolution` (T11), `ApproveResolution` (T12), `ReturnProposal` (T13) | Approve: step-up | MVP |
| **C10** Appeal review | Page `ReviewAppeal`: the original decision and the citizen's reasons side by side | Appellate officer: not from the original office, not the original approver | `AppealPolicy::decide` | `UpholdAppeal` (T17), `DismissAppeal` (T18) | Both: step-up | MVP |
| **C11** Conflict of interest | Modal `DeclareConflict` (on C05, and in the user menu for a named official); `ClearConflict` (supervisor) | Every staff user; clearing: supervisor | `ConflictPolicy::declare`, `::clear` | `DeclareConflict` (takes effect at once), `ClearConflict` (reason required) | Clear: step-up | MVP |
| **C12** Identity unseal (break-glass) | Page `UnsealRequest`: **the only screen that calls `identity.*` functions** | Requester (case officer or supervisor); approvers: a supervisor and the DPO | `UnsealPolicy::request`, `::approve` | `RequestUnseal`, `ApproveUnseal` (supervisor, DPO), `ViewUnsealed` (shown once, requester only) | Every step: step-up | MVP. Threat model §6.4: the request **expires 24 h** after the second approval; the page is sent with `Cache-Control: no-store`; **every unseal is listed on the DPO's monthly report** |
| **C14** Assisted and walk-in filing | Page `AssistedIntake`: the citizen form (same field keys as E05), plus "filed on behalf of", the paper scan and a receipt slip to print; the PIN is typed by the citizen on a keypad or handset | Intake clerk | `IntakePolicy::create` | `RegisterCase` (T1, channel `assisted` or `paper`) | — | MVP. **The clerk never sees or keeps an anonymous filer's receipt:** it appears only on the citizen's handset, or on a slip printed face-down or folded. It is never on the clerk's screen, in the page payload or in a log, and there is no "Reprint" |
| **C15** Letter generator | Action `GenerateLetter` on C05 and C09, with a preview modal; templates from D08 | Officer (preview), supervisor (issue) | `LetterPolicy::issue` | Generated with T4, T12, T17, T18, T20 (notifications §8); `ReissueLetter` (reason) | Reissue: step-up | MVP |
| **C16** Root causes and corrective actions | Relation manager on C05 + resource `CorrectiveActionResource` | Officer, supervisor, office head | `CorrectiveActionPolicy` | `TagRootCause`, `TrackCorrectiveAction` | — | v1.1 |
| **C17** Executive dashboard | Page `ExecutiveDashboard`, widgets over `analytics.*` read models only; k ≥ 5 | President's Office viewer, office head | `ReportPolicy::viewRegional` | — (read only) | — | MVP |
| **C18** Office scorecards | Page `OfficeScorecards` | Office head, President's Office viewer | `ReportPolicy::viewOffice` | — | — | v1.1 |
| **C19** Scheduled reports | Resource `ScheduledReportResource` | Office head, President's Office viewer | `ReportPolicy::schedule` | `ScheduleReport` (no personal data, C19) | — | v1.1 |
| **C20** Audit log | Page `AuditLog`: query by actor, case, action and time; chain status | Auditor | `AuditPolicy::view` | `ExportAudit` | Export: step-up | MVP |
| **C21** Data protection | Pages `DataSubjectRequests`, `LegalHolds`, `RetentionRuns`, `BreachRegister` | DPO | `DataProtectionPolicy` | `FulfilSubjectRequest`, `PlaceLegalHold`, `ReleaseLegalHold`, `RecordBreach` | Hold release: step-up | v1.1 |

**C13** is not used: the Gate D index skips from C12 to C14.

## 3. Actions

### 3.1 One Filament action per transition (domain model §1.3)

| # | Domain action | Filament action, where | Shown when | Confirm and inputs |
|---|---|---|---|---|
| T1 | `RegisterCase` | C14 page | — | The full intake form |
| T2 | `StartTriage` | C06, C03 triage tab | `registered` | — |
| T3 | `RouteCase` | C06 | `triage` | Lead office, category, sensitivity, urgent |
| T4 | `CloseEarly` | C06 | `registered`, `triage` | Reason `redirected` (referral picker, D09) or `not_accepted` (reason code + citizen explanation) |
| T5 | `AcceptCase` | C05 header, C03 "my unit" tab | `assigned`, the user's unit | — |
| T6 | `TransferCase` | C07 modal | `assigned`, `investigation` | Office, reason code, note; the cap warning (SLA §4) |
| T7 | `RequestInformation` | C05b | `investigation` | Question (public) |
| T8 | `CancelRequest` | C05 header | `awaiting_citizen` | Reason. `ProvideInformation` is the citizen's action |
| T9 | `PutOnHold` → supervisor `ApproveHold` | C05 header; approval in C03 "approvals" tab | `investigation` | Reason code, public reason, review date ≤ 30 days |
| T10 | `ResumeCase` | C05 header | `on_hold` | — |
| T11 | `ProposeResolution` | C09 modal | `investigation` | Outcome code, citizen explanation (case locale), corrective action, root-cause tag |
| T12 | `ApproveResolution` | C09 page | `pending_approval`, approver ≠ proposer | Step-up |
| T13 | `ReturnProposal` | C09 page | `pending_approval` | Comment |
| T14, T16 | `LodgeAppeal` | — (citizen action) | — | — |
| T15 | `CloseAfterRating` | — (system) | — | — |
| T17 | `UpholdAppeal` | C10 | `appeal`, appellate officer | Reason, new lead office or officer; step-up |
| T18 | `DismissAppeal` | C10 | `appeal`, appellate officer | Written reasons; step-up |
| T19 | `WithdrawCase` | — (citizen action) | — | — |
| T20 | `CloseNoResponse` → supervisor approval | C05 header; approval tab | `awaiting_citizen`, after the no-reply period and one reminder (SLA §1.2) | — |
| T21 | `MergeCase` | C08 | Any open state | Primary case; step-up |
| T22 | `ReopenCase` | C05 header on a closed case | `closed`, within 90 days, not `withdrawn` (SLA §1.2) | Reason; step-up |

A button is **shown** only when the transition is allowed from the current state and the policy passes. The action checks both again on submit; the database checks the transition again (data model §6).

### 3.2 Other case actions

| Action | Where | Who | Step-up | Source |
|---|---|---|---|---|
| `ExtendDeadline` (with an interim reply) | C05 SLA panel | Officer proposes; supervisor, then office head, approves | 2nd extension and later | SLA §3 |
| `SetUrgent`, `ClearUrgent` | C06, C05 | Triage officer, officer (set); supervisor (clear) | — | SLA §2.4 |
| `EscalateManually` | C07 | Officer, supervisor | — | SLA §5 |
| `AddInternalNote` | C05 Notes tab | Whoever can view the case | — | Domain model §3.1 |
| `UploadEvidence`, `ViewSafeCopy` | C05 Evidence tab (C05d) | Assigned officer, supervisor | — | ADR-0011 |
| `DownloadOriginal` | C05 Evidence tab | Assigned officer, supervisor | **Step-up** | ADR-0011, ADR-0023 |
| `RevealContact` (identified filers only) | C05 Overview | Assigned officer | **Step-up**; audited | ADR-0022 rule 5 |
| `RequestTranslation` (citizen text → staff language) | C05 | Officer | — | i18n §3.1; Harari goes to the human translator queue (A19) |
| `AcceptSuggestion`, `RejectSuggestion` | C05 AI panel, C06 | Whoever sees the suggestion | — | ADR-0012 |

## 4. Queues (C03) are filters, not states
Every tab is a query on state and attributes (domain model §1.10), inside the exclusion scope and RLS.

| Tab | Filter | Who sees it |
|---|---|---|
| Triage | `state IN (registered, triage)` | Triage officers |
| My cases | Current assignment = me | Officers |
| My unit, not accepted | `state = assigned` and lead office in my scope | Officers, supervisors |
| Awaiting citizen | `state = awaiting_citizen`, my cases or unit | Officers, supervisors |
| On hold, review due | `state = on_hold` and review date ≤ today | Officers, supervisors |
| At risk / breached | SLA health at risk or breached, my scope (SLA §1.3) | Officers, supervisors, office heads |
| Escalated to me | `escalation_level` routes to me (SLA §5); excluded people never | Supervisors, office heads, Grievance Office head |
| Approvals | Pending T9, T12, T20 and extensions, **excluding my own proposals** | Supervisors, office heads |
| Appeals | `state = appeal`, assigned to me; never cases from my own office | Appellate officers |
| Independent queue | `sensitivity = senior_official` | Independent-queue handlers only (data model §5.2 rule 2) |
| Translation requests | Citizen text waiting for a human translation, per locale | Translators of that locale |

- **Result (2026-12-11, #166): the queue tabs.** Built in Phase 1B: `database/README.md`, "Staff queues". `App\Actions\Cases\ListQueue` answers Triage, My cases, My unit not accepted, Awaiting citizen, On hold review due, Approvals (resolution proposals and interim replies), Appeals and Independent queue. Differences: an appeal is not yet assigned to one appellate officer, so Appeals lists every appeal outside the person's offices; "At risk / breached", "Escalated to me" and "Translation requests" come later.
- **Result (2026-12-11, #170): At risk / breached and Escalated to me.** Built in Phase 1B: `database/README.md`, "At risk / breached and Escalated to me queues". Health comes from `sla.case_health()`: the worst of the running first-response, resolution and appeal-decision clocks (SLA §1.3). Escalated to me lists cases at L1 or above that the ladder alerted me about since the case's last reset, and the case stays there when it climbs higher. "Translation requests" comes later.
- **Result (2026-12-11, #174): appeals are claimed.** An eligible appellate officer claims an appeal from the Appeals tab (`ClaimAppeal`), and only that officer decides T17 or T18. The Grievance Office head can hand a claimed appeal to another eligible officer (`ReassignAppeal`) (Q59). The Appeals tab now lists the appeals I claimed and the unclaimed ones outside my offices (`database/README.md`, "Claiming and reassigning appeals").
- **Result (2026-12-11, #176): appeal decisions are recorded.** The officer who claimed the appeal upholds it (T17, with the new lead office) or dismisses it (T18, with written reasons) through `DecideAppeal`. The decision, the reasons and their language are kept on the appeal and never changed (Q60). The T17 and T18 actions are no longer offered through the general transition action (`database/README.md`, "Recording the appeal decision").
- **Result (2026-12-11, #180): holds are renewed.** From C05, a supervisor or the queue handler gives a case on hold a later review date with a public note (`RenewHold`, Q61). The case stays on hold, and it leaves the "On hold, review due" tab until the new date (`database/README.md`, "Renewing a hold's review date").
- **Result (2026-12-11, #190): internal notes.** The C05 Notes tab has its database and actions: `AddInternalNote` and `ListInternalNotes` (`database/README.md`, "Internal notes"). Case-handling roles write notes (Q63); everyone who can see the case reads them. A note is never changed, and the citizen never sees it.
- **Result (2026-12-11, #192): the urgent flag.** `SetUrgent` (C06, C05) and `ClearUrgent` (C05) have their database and actions (`database/README.md`, "The urgent flag"). Triage, the officer and the roles above them set the flag; a supervisor or above clears it (Q64). Each change keeps its reason.
- **Result (2026-12-11, #194): manual escalation.** `EscalateManually` (C07) has its database and action (`database/README.md`, "Escalating a case by hand"). Officers, triage officers, queue handlers, supervisors and office heads escalate, with a reason; the case goes one level above both its own level and theirs (Q65).
- **Result (2026-12-11, #196): translations of citizen text.** `RequestTranslation` (C05) and the Translation requests tab (C03) have their database and actions: `RequestTranslation`, `ListCaseTranslations`, `ListTranslationQueue` and `SubmitTranslation` (`database/README.md`, "Translations of citizen text"). Translators of the text's language see the text alone (Q66).
- **Result (2026-12-11, #198): confirming a clock change.** `ConfirmClockChange` has its database and action (`database/README.md`, "Confirming a clock change"). After a category or urgent change, a supervisor, office head or Grievance Office head confirms with a reason, and the case's clocks follow the new policy from their start (sla-escalation.md §2.3; Q67).
- **Result (2026-12-11, #214): evidence added by staff.** `UploadEvidence` (C05 Evidence tab) has its database and action (`database/README.md`, "Evidence added by staff"). The assigned officer or a supervisor adds a file or a scanned paper form, up to 50 per case apart from the citizen's 3, through the same encryption, quarantine and scan as a citizen's file (ADR-0011; Q75).
- **Result (2026-12-11, #216): the Evidence tab and who opens evidence.** The C05d tab has its action, `ListCaseEvidence`, with no file name (§6). `ViewSafeCopy` and `DownloadOriginal` (`OpenEvidence`) are now limited to the assigned officer and a supervisor, as above, and the appellate officer who holds the case's appeal (`database/README.md`, "Who opens evidence"; Q76).
- **Result (2026-12-11, #218): conflict declarations on a case.** C11 has its database and actions: `DeclareConflict`, `ClearConflict` and `ListConflictDeclarations` (`database/README.md`, "Conflict-of-interest declarations"). Anyone who sees a case declares and is excluded from it at once; a supervisor other than the declarer clears it with a reason and a step-up (Q77). Declarations about an official wait for a case's reported parties.
- **Result (2026-12-11, #220): linked cases.** `LinkCases` (C08) has its database and actions: `LinkCases`, `UnlinkCases` and `ListLinkedCases` for the related cases on C05 (`database/README.md`, "Linked cases"). A supervisor who sees both cases links them with a reason; a link to a case hidden from the person is never shown (Q78).
- **Result (2026-12-11, #222): a case's sensitivity.** `SetSensitivity` (C06) has its database and actions: `SetSensitivity`, and `ListSensitivityChanges` for the case history on C05 (`database/README.md`, "A case's sensitivity"). Triage, the officer or their seniors raise a case; lowering it needs a supervisor, a reason and a step-up. A `senior_official` case goes to the independent queue at once (Q79).
- **Result (2026-12-11, #224): suspected duplicates.** `MarkDuplicateSuspected` (C06) has its database and actions: `MarkDuplicateSuspected`, `ClearDuplicateSuspicion`, and `ListDuplicateSuspicions` for C05 and C06 (`database/README.md`, "Suspected duplicates"). Triage, the officer or their seniors mark an open case as a suspected duplicate of another case, and it carries the flag `duplicate_suspected` until a supervisor clears the last open suspicion. A suspicion naming a case hidden from the person is never shown (Q80).
- **Result (2026-12-11, #226): reported parties.** The parties on C05 and C06 have their database and actions: `AddReportedParty`, `RemoveReportedParty` and `ListReportedParties` (`database/README.md`, "Reported parties and exclusions"). Naming an official excludes them and their line manager from the case at once, and the exclusions follow the org directory; removing a party needs a supervisor, a reason and a step-up (Q81).
- **Result (2026-12-11, #228): declarations about an official.** C11 also takes a declaration about an official in the directory: `DeclareConflictAboutOfficial`; `ClearConflict` and `ListConflictDeclarations` take both kinds (`database/README.md`, "Conflict declarations about an official"). The declarer is excluded from every case naming the official, now and later, until a supervisor covering the official's office clears it (Q82).
- **Result (2026-12-11, #230): assisted and walk-in filing.** C14 has its database and action: `RegisterAssistedCase`, over `intake.register_assisted_case` and the new `intake` schema (`database/README.md`, "Filing at a desk"). An intake clerk files on the assisted or paper channel at an office their scope covers, after the free-of-charge notice; the receipt is handed back for the citizen only (Q83).
- **Result (2026-12-11, #232): a case handed to another officer.** C05 has `HandOverCase`, with its database (`database/README.md`, "Handing a case to another officer"), and `ListCaseAssignments` for the case's assignment history. A supervisor, or the independent queue, moves an accepted case to another officer of the same office who may accept cases and sees it, with a reason; the state, lead office and clocks stay as they are (Q84).
- **Result (2026-12-11, #236): what a resolution proposal says.** C09 has `ProposeResolution` (T11 with the citizen explanation in the case language, the corrective action and an optional root-cause code) and `ListResolutionProposals` for the approval page (`database/README.md`, "What a resolution proposal says to the citizen"). A proposal without its texts no longer commits (Q86).
- **Result (2026-12-11, #240): the audit log query.** C20 has `SearchAuditLog` (by actor, case, action or action prefix, and time; newest first, 1 to 200 a page) and `ExportAuditLog` (CSV of at most 31 days and 10 000 events, after a step-up for `audit.export`, recorded as `audit.exported`) (`database/README.md`, "The audit log page"). Both read as the caller, so a case's events show only while the reviewer sees the case (Q88).
- **Result (2026-12-11, #242): case search.** C04 has `SearchCases`, over `cases.search_cases` and the folded `description_search` column with its full-text and trigram indexes (`database/README.md`, "Searching cases"). It finds a case by its reference or its description, under the case's own policy, so an excluded person gets no hit (Q89).
- **Result (2026-12-11, #244): the audit integrity page.** D17 has `ShowAuditIntegrity` and `CheckAuditChainNow`, over `audit.integrity_status`, `audit.check_chain_now` and the kept checks in `audit.chain_checks`; the nightly job keeps its check too (`database/README.md`, "The audit integrity page"). The nightly job can now read the anchors it checks (Q90).
- **Result (2026-12-11, #246): the executive dashboard.** C17 has `ShowExecutiveDashboard`, over `analytics.dashboard` and the facts in `analytics.case_facts`, rebuilt nightly by `gms:analytics-refresh` (`database/README.md`, "The executive dashboard"). Counts under 5 are hidden, zero included, with one more hidden where a single hidden count could be worked out; an office head sees only their offices (Q91).
- **Result (2026-12-11, #248): declaring and ending a shutdown.** D05 has `DeclareShutdown` and `EndShutdown`, each behind its own step-up (`sla.shutdown_declare`, `sla.shutdown_end`), over `sla.declare_shutdown` and `sla.end_shutdown`, and `ListShutdowns` for the page, the open one first (`database/README.md`, "Declaring and ending a shutdown").
- **Result (2026-12-11, #250): granting and ending staff roles.** D11 has `RequestRole`, `DecideRoleRequest` (a second administrator, never the requester or the person) and `EndRole`, each behind its own step-up, over `access.request_role`, `access.decide_role_request` and `access.end_role`, and `ListRoleRequests` for administrators, the pending ones first; `access.staff_scopes` follows each grant and end in the same transaction (Q92; `database/README.md`, "Granting and ending staff roles").
- **Result (2026-12-11, #252): feature flags and AI kill switches.** D13 has `SetFeatureFlag` and `SetCapabilitySwitch` over `config.set_feature_flag` and `ai.set_capability_switch`: an administrator turns one on after a step-up, or off at once (for every language, for a kill switch), with a reason; flags that send data abroad stay locked. `ListFeatureSwitches` shows them all (Q93; `database/README.md`, "Feature flags and AI kill switches").
- **Result (2026-12-11, #254): categories.** D03 has `CreateCategory`, `UpdateCategory` and `ListCategories` over `config.categories`: a content owner adds and changes categories in a tree at most three levels deep, with a stable key, a default routing office and a default sensitivity; each change is on the audit chain. Names are translated through the reference-translation flow, and the list flags each name as approved, draft, stale or missing. The citizen site reads the active tree through `citizen.categories` (Q94; `database/README.md`, "Categories").
- **Result (2026-12-11, #256): questionnaires, part a.** D04 has `CreateQuestionnaire`, `SaveQuestionnaireDraft`, `PublishQuestionnaire` and `ListQuestionnaires` over `config.create_questionnaire`, `config.save_questionnaire_draft` and `config.publish_questionnaire`: a content owner drafts a schema the database checks, and publishes it; the version before is retired and never changes. A category asks a questionnaire through `UpdateCategory`, and the citizen site reads the published version through `citizen.category_questionnaire` (Q95; `database/README.md`, "Questionnaires").
- **Result (2026-12-11, #258): questionnaires, part b.** D04 has `ManageQuestionnaireTexts` (`edit`, `approve`, `states`) over `config.edit_questionnaire_text`, `config.approve_questionnaire_text` and `config.questionnaire_text_states`: a translator drafts a field's label or help, or an option's label, a second reviewer approves it, and the page shows each text as approved, draft, stale or missing. The citizen site reads the approved texts through `CitizenDirectory::questionnaireTexts` (Q96; `database/README.md`, "Questionnaire texts").
- **Result (2026-12-11, #260): questionnaires, part c.** A case filed with a questionnaire version is checked in the database: the version is the published one of its category's questionnaire, each answer fits its question's type, each shown required question is answered and no hidden one is, and the case keeps its version and answers. The citizen API answers a misfit with an error on `answers`; `RegisterAssistedCase` tells the clerk the reason (Q97; `database/README.md`, "Questionnaire answers").
- **Result (2026-12-11, #262): categories linked.** Cases and SLA policies point at `config.categories` by foreign key, and a case is filed on or moved to only a category the citizen site offers: active along its chain, with no active child. The citizen API answers an unknown or closed category with the "not known" error; `RegisterAssistedCase` tells the clerk why (Q98; `database/README.md`, "Category links").
- **Result (2026-12-11, #264): templates, part a.** D08 has `ManageMessageTemplates` (`save`, `approve`, `versions`) over `config.save_message_template` and `config.approve_message_template`: a translator or language reviewer for the locale (a content owner for English) saves a draft, a different language reviewer approves it, the linter of notifications.md §5.2 runs on both, and an approved text is kept until the next one retires it (Q99; `database/README.md`, "Message templates").
- **Result (2026-12-11, #266): templates, part b.** The notice sender and the staff alert sender take each text from `TemplateTexts`: down the fallback chain, a locale's approved template, else its language file. `gms:notices-lint` lints the approved templates too (`database/README.md`, "Message templates").
- **Result (2026-12-11, #268): channel settings.** D16 has `ChannelSettings` (`list`, `pause`, `resume`, `setSmsSender`) over `config.set_channel_paused` and `config.set_sms_sender`. An administrator pauses SMS or email at once and resumes it after a step-up; the SMS sender ID and short code need a step-up too. A paused channel stops both senders, and its notices wait (Q100; `database/README.md`, "Channel settings").
- **Result (2026-12-11, #270): closing a case early.** C06 has `CloseEarly` over `cases.close_early`: T4 as `redirected`, with an active referral from the directory, or `not_accepted`, with what the citizen is told in the case language; a reason code goes with both. T4 through `TransitionCase` alone no longer commits (Q101; `database/README.md`, "Early closures").
- **Result (2026-12-11, #272): letters, part a.** C15's letters are queued in the database at T4, T12, T17, T18 and T20, composed by the worker and frozen when issued, with their hash and verification code (Q102; `database/README.md`, "Letters"). `ReissueLetter` is `cases.reissue_letter`: a supervisor, a reason and a step-up, once per letter, from the newest. The preview and the PHP actions come with part b.
- **Result (2026-12-11, #274): letters, part b.** D08 manages the letter texts (`letter.*`) with `ManageMessageTemplates`, like the notice texts; the linter checks their variables only (Q103). The worker composes and issues the letters (`IssueLetters`, `gms:letters-issue`; `database/README.md`, "Composing and issuing letters"). C15's preview comes with the PDF.
- **Result (2026-12-11, #283): the system health page.** D18 has `ShowSystemHealth`, for an administrator in force: the latest stored result of each ported health check, in page order (a check with no result reads `not_run`), and every network destination the configuration points to (`App\Support\Health\OutboundDestinations`). Each is reached over the private network, a local socket or the egress proxy; an outside host not on `GMS_EGRESS_ALLOWED_HOSTS`, the copy of the proxy's allow-list, is flagged (Q106). The page runs no check and calls nothing.
- **Result (2026-12-11, #285): SLA policies.** D05 and D06 have `SlaPolicies` (`list`, `versions`, `publish`) over `sla.sla_policies`, `sla.sla_policy_versions` and `sla.publish_policy_version`. Publishing needs an administrator, a reason and a fresh step-up (`sla.policy_publish`); numbers not given are copied from the version in force, the ladder's numbers included (Q105, Q107).
- **Result (2026-12-11, #287): the holiday calendar.** D07 has `HolidayCalendar` (`year`, `enterFixed`, `enterMovable`, `confirm`, `move`, `remove`) over `sla.holidays` and its functions. Any staff member reads a year; a content owner changes it, and a second content owner confirms. A holiday whose date has passed shows as read-only.
- **Result (2026-12-11, #289): the referral directory.** D09 has `ReferralDestinations` (`list`, `add`, `change`) over `directory.referral_destinations`. Any staff member reads the list, active destinations first, with whether each locale has an approved translation of the current name and hours; a content owner adds and changes destinations, and the code never changes. Translations stay with the translation workflow (#100).
- **Result (2026-12-11, #291): geography.** D02 has `Geography` (`woredas`, `kebeles`, `addWoreda`, `changeWoreda`, `addKebele`, `changeKebele`) over `directory.woredas` and `directory.kebeles`. Any staff member reads them, with kebele counts and whether each locale has an approved translation of the current name. A content owner adds and changes places; codes never change, and a place is retired by making it inactive. D01, D02 and D09 share `DirectoryTable`. ⚠ The official list is still awaited (Q06).
- **Result (2026-12-11, #293): the organisation directory.** D01 has `OrgDirectory`: `tree` (offices, then units, then positions with rank and line manager, then officials with their linked staff account) for any staff member; `addOffice`, `changeOffice`, `addUnit`, `changeUnit`, `addPosition`, `changePosition`, `addOfficial`, `changeOfficial` for a content owner; and `linkOfficial` for an administrator, never on their own account. Moving an official, linking one or changing a line manager recomputes the exclusions of open cases at once (#226).
- **Result (2026-12-11, #295): retention policies.** D10 has `RetentionPolicies` (`list`, `change`) over `config.retention_policies` and `config.change_retention_period`. The DPO changes a class's period (1 to 30 years) with a reason and a fresh step-up (`retention.policy_change`). A shorter period applies in full only 30 days later; the list shows the period in force and when the shorter one takes full effect (Q108). ⚠ The periods need legal confirmation (Q11, LQ-16).
- **Result (2026-12-11, #297): leavers and movers.** D12 has `DisableStaff` over `access.disable_staff`: an administrator, never on their own account, disables a leaver with a reason and a fresh step-up (`access.staff_disable`). Every role in force ends at once, with an `access.role_ends` row each, the case scopes go and the sessions end; it returns the number of open cases left. Nothing is reassigned on its own. `ListCasesWithoutOfficer` (over `cases.cases_without_officer`) shows a supervisor, or the independent queue, the open cases whose officer can no longer act on them, and why: `account_disabled`, `no_officer_role` or `out_of_scope`. The supervisor hands each one on with `HandOverCase`. A mover is a role ended and a role requested on D11, so there is no `MoveStaff` (Q109).
- **Result (2026-12-12, #299): the translation editor, read side.** D14 has `TranslationEditor`. `strings` gives one language's keys with their English, the translation, its state (`missing`, `draft`, `stale` or `approved`) and who translated and approved it, with a state filter, a search over the key, the English and the translation, and paging, for a translator or language reviewer of that language. `coverage` is the `TranslationCoverage` widget: for each language, the number of keys in each state, over all keys and over the citizen set, and whether the language is ready for citizens (Q110). Editing, approval and the kits are `EditUiTranslation`, `ApproveUiTranslation` and the kit actions (#92, #94). Nothing here writes, and there is no machine translation.
- **Result (2026-12-12, #301): AI suggestions and governance.** `ai.suggestions` holds what a capability suggested on a case, in the case's own language. `RecordSuggestion` (worker) refuses while the capability is switched off for that language (D13), on a closed case, and for any machine Harari. The C05 AI panel has `ListCaseSuggestions` and `DecideSuggestion` (accept or reject, once, by staff with a case role who see the case). `gms:ai-ignore-unanswered` counts undecided suggestions on closed or 14-day-old cases as ignored. D15 has `AiGovernance::rates`, for an administrator or the DPO: per capability and language, the suggestions in a period, what became of them and the acceptance rate. No model runs yet (ADR-0012; Q111).
- **Result (2026-12-12, #303): my work.** C02 has `ShowMyWork`, over `cases.my_work_clocks` and the queue tabs (`database/README.md`, "My work"; Q112). For a case officer, independent queue handler, triage officer, supervisor or office head, it gives four things. The first is the running staff clocks of the open cases the person accepted and still sees, soonest due first, each with its due time, the share used and its health. The second is the interim replies due: a resolution clock at risk or breached with no interim reply yet. The third is a count for each queue tab the person may open. The fourth is the cases escalated to them. Every row links into C05.
- **Result (2026-12-12, #305): the breach register.** C21 has `BreachRegister` (`list`, `record`, `regulatorNotified`, `subjectsNotified`, `subjectsExempt`, `close`) over `audit.breaches` and its functions (`database/README.md`, "The breach register"; Q113). The DPO records a breach with when it became known, then the ECA notice (due within 72 hours, LEG-08), then the data-subject notice or the exemption relied on (⚠ LQ-07), and closes it. Auditors and the DPO read the register, with the due time and whether the notice is late.
- **Result (2026-12-12, #307): root causes, part a.** C16 has `RootCauseList` (`list`, `add`, `change`) over `config.root_causes`, and `TagRootCause` (`handle`, `history`) over `cases.root_cause_tags` and `cases.tag_root_cause` (`database/README.md`, "Root causes"; Q114). A content owner keeps the list of codes, each with a kind (law, regulation, service, staff conduct or other; F40) and a label. Case-handling staff who see a case give it a root cause once it has left triage; a new tag replaces the old one, which stays as history. `TrackCorrectiveAction` waits for part b.
- **Result (2026-12-12, #309): corrective actions, part b.** C16 has `CorrectiveActions` (`list`, `cases`, `open`, `change`, `link`, `close`) over `cases.corrective_actions`, `cases.corrective_action_cases` and their functions (`database/README.md`, "Corrective actions"; Q115). A supervisor or office head of an office opens an action for a root cause, with an owner who works there and a due date. The owner or a manager links the cases with that root cause, and a manager closes it as done or dropped with an outcome. The list shows overdue actions first.
- **Result (2026-12-12, #311): office scorecards.** C18 has `ShowOfficeScorecards`, over `analytics.office_scorecards` (`database/README.md`, "Office scorecards"; Q116). For the President's Office viewer (every office) and an office head (their offices), one row per office over 1 to 12 months gives cases filed and still open, the on-time rate, mean rating, appeal rate and overturn rate, all with the C17 rules for small numbers. It also gives the office's corrective actions: open, overdue, and done (with how many late) or dropped in the period.
- **Result (2026-12-12, #313): scheduled reports, part a.** C19 has `ScheduledReports` (`schedules`, `schedule`, `change`, `stop`, `addRecipient`, `removeRecipient`, `reports`, `open`) and `gms:reports-build` (`database/README.md`, "Scheduled reports"; Q117). The President's Office viewer schedules a monthly report for the region, and the viewer or an office head schedules one for an office, in one language and PDF, DOCX or both, with a distribution list of staff who can read that scope. Each month the worker keeps a snapshot of the C18 scorecards for the month before, counts only. Rendering the files and the "report ready" item come in part b.
- **Result (2026-12-12, #315): scheduled reports, part b.** C19 has `DownloadReport`: the file of a built run as PDF or DOCX, in one of the formats its schedule asked for, for the owner or a recipient who can read the report (`database/README.md`, "Report files"; Q118). `ReportLayout` gives both files the same text in the schedule's language, with hidden figures as dashes; `ReportPdf` draws it with dompdf on landscape A4 and `ReportDocx` writes plain WordprocessingML with no new dependency. The files are drawn from the run's snapshot on request and never stored. The "report ready" item in the notification centre is part c.
- **Result (2026-12-12, #317): scheduled reports, part c.** The owner and the recipients of a monthly report find a `report_ready` item in the notification centre once the run is built, while they can read the report (`database/README.md`, "Report ready in the staff notification centre"; Q119). The staff alerts count it as one.
- **Result (2026-12-12, #319): the register of data-subject requests.** C21 has `SubjectRequests` (`list`, `record`, `extend`, `close`) over `audit.data_subject_requests` and its functions (`database/README.md`, "Data-subject requests"; Q120). The DPO records each request with its rights and the case or staff account concerned; it is due 30 days after receipt (⚠ LQ-01), may be extended once, and is closed with an outcome. Erasure of a case under a legal hold is never fulfilled. The list shows the effective due date and whether the request is late.
- **Result (2026-12-12, #321): merges (T21).** `MergeCase` runs through `TransitionCase` and now needs step-up, as this map says. `cases.staff_transition` refuses a primary the supervisor cannot see, as it refuses a missing one, and never merges a case that other cases are merged into. `ListMergedCases` gives C05's related cases the case it was merged into and the cases merged into it (`database/README.md`, "Merging cases"; Q121). `SplitCase` comes later.
- **Result (2026-12-12, #323): splits.** `SplitCase` has its database and action: before routing, a supervisor who sees the case splits off one new case per extra issue, each with a copy of the filing, the original's receipts and exclusions, and a `split_from` link back that is never removed. `ListLinkedCases` gives each link's kind (`link`, `split_from`, `split_into`) (`database/README.md`, "Splitting cases"; Q122).
- **Result (2026-12-12, #325): data-rights requests from the citizen site.** A filer's own request (screen A27b) reaches C21's register as channel `site`, with no recorder, and the DPO extends and closes it like the rest; `SubjectRequests::list` gives `recorded_by_name` null for it (`database/README.md`, "Data-rights requests from the citizen site"; Q123). One such request per case is open at a time.
- **Result (2026-12-12, #335): tasks, hearings and field visits, part a.** C05e has `CaseTasks` (`forCase`, `mine`, `add`, `complete`, `cancel`) over `cases.tasks` (`database/README.md`, "Case tasks, hearings and field visits"; Q128). Staff who handle a case set a task, a hearing (with its start time and place) or a field visit (with its place) for a colleague who sees it, due on an Addis Ababa day; the assignee or a supervisor marks it done, a hearing or visit saying what came of it, and whoever added it or a supervisor cancels it with a reason.
- **Result (2026-12-12, #337): tasks in the notification centre, part b.** The assignee of an open task gets a `task_assigned` item when someone else gives it to them and a `task_due` item from the start of its day until it is closed (`database/README.md`, "Case tasks in the staff notification centre"; Q129).
- **Result (2026-12-12, #340): the paper intake form.** E05 has `PaperIntakeForm`, a blank A4 PDF in the reader's language with each field's `fileCase` key printed beside it, for the clerk who enters it at C14 (`database/README.md`, "The paper intake form"; Q130). Offices fetch it from `GET /api/v1/paper-form`.
- **Result (2026-12-12, #344): help from another office.** C05e has `OfficeHelp` over `cases.help_requests` (FM-042; `database/README.md`, "Help from another office"; Q132). The lead office asks another office one question about a case, due on a day; that office answers it, or a supervisor or office head there declines it, and the asker withdraws it. The office asked sees the question in its inbox, never the case, and nobody excluded from the case acts on it. Requests waiting in the notification centre come in part b.
- **Result (2026-12-12, #346): help requests in the notification centre, part b.** The office asked gets a `help_waiting` item while a request is open, with no case; whoever asked and whoever holds the case get a `help_replied` item once it is answered or declined (`database/README.md`, "Help requests in the staff notification centre"; Q133).
- **Result (2026-12-12, #348): hearings told to the citizen.** A hearing added on C05e, or cancelled while open, sends the citizen the generic notice; the citizen sees its time, place and status, never its title or outcome (`database/README.md`, "Hearings for the citizen"; Q134).
- **Result (2026-12-12, #350): walk-in locations on D01.** A content owner keeps where a citizen can file in person (an office, its kebele desk, days and opening times), with no free text; the citizen site lists them for A29 (`database/README.md`, "Walk-in locations"; Q135).
- **Result (2026-12-12, #360): the suspected spam tab.** Built in Phase 1B: `database/README.md`, "Suspected spam queue". Triage officers see the new cases with an AI spam suggestion nobody rejected (`CaseQueue::SuspectedSpam`). The Triage tab is unchanged, and only a person closes a case (T4; Q140).
- **Result (2026-12-12, #364): hold requests.** Built in Phase 1B: `database/README.md`, "Hold requests". A case officer asks for a hold from C05 (`RequestHold`); a supervisor, or the queue handler on a senior-official case, approves it, which places the hold, or declines it with an internal reason (`DecideHoldRequest`), never their own. Waiting requests show in the C03 Approvals tab and as approvals waiting in the notification centre (Q142).
- **Result (2026-12-12, #366): no-response requests.** Built in Phase 1B: `database/README.md`, "No-response requests". A case officer asks to close a case for no response once its no-reply period has passed (`RequestNoResponseClosure`); a supervisor, or the queue handler on a senior-official case, approves it, which takes T20, or declines it with an internal reason (`DecideNoResponseRequest`), never their own. Waiting requests show in the C03 Approvals tab and as approvals waiting in the notification centre (Q143).
- **Result (2026-12-12, #394): the case audit trail.** Built in Phase 1B: `database/README.md`, "The case audit trail and case views". C05 records `case.viewed` each time the workspace opens (`RecordCaseView`); C05g has `ListCaseAuditTrail`, the case's events newest first with who acted, the role and the action, but not the data, subject or source address, which stay on C20 (Q156).
- **Result (2026-12-12, #396): the case overview.** Built in Phase 1B: `database/README.md`, "The case overview and its SLA clocks". The C05 Overview tab has `ShowCaseOverview` (the internal state beside the public stage, filing, office, officer, SLA health, and the missing-consent and duplicate flags) and `ListCaseClocks` (each clock with its due time now and the share used). The filer, description and map point are not on it (Q157).
- **Result (2026-12-12, #402): hotline and emergency numbers.** Built in Phase 1B: `database/README.md`, "Hotline and emergency numbers". Next to D16, `App\Actions\Config\Hotlines` (`list`, `set`) lets an administrator change a hotline number, mark it confirmed or hide it, with a reason and a fresh `config.hotline` step-up; the A01 strip, A02b and B04 read the shown numbers from `GET /api/v1/hotlines` (Q160).

## 5. Screen map: the `admin` panel

**Administrators cannot read case content by role alone** (domain model §7). The admin panel has no case resource.

| Screen | Filament kind and name | Who | Notes | MVP |
|---|---|---|---|---|
| **D01** Org directory | Resources `OfficeResource`, `UnitResource`, `PositionResource`, `OfficialResource` (schema `directory`) | Content owner; administrator links an official to a staff user | Changing a link or a position triggers exclusion recomputation (data model §5.2) | MVP |
| **D02** Geography | Resources `WoredaResource`, `KebeleResource` | Content owner | Names in four locales; ⚠ official list from the client (Q06) | MVP |
| **D03** Categories | Resource `CategoryResource` (tree) | Content owner | Stable keys; labels per locale with draft/approved state (i18n §3.1); links questionnaire, SLA policy, default route | MVP |
| **D04** Questionnaires | Resource `QuestionnaireResource`, with a custom builder page; versions are read-only once published | Content owner | A case keeps its version (domain model §6) | MVP |
| **D05** SLA policies and shutdowns | Resource `SlaPolicyResource` (versioned; publishing creates a new version) + page `Shutdowns` | Administrator (policies); Grievance Office head (shutdowns) | `DeclareShutdown`, `EndShutdown`: **step-up** (SLA §7) | MVP |
| **D06** Escalation ladders | Resource `EscalationLadderResource` | Administrator | Levels L0–L3 (SLA §5) | MVP |
| **D07** Holiday calendar | Resource `HolidayCalendarResource` (one per Ethiopian year) | Content owner enters; a second person confirms movable holidays | Past dates read-only; uses the ported `CalendarDate` (port list part 1) | MVP |
| **D08** Templates | Resource `TemplateResource` (per id, channel, locale, version) | Content owner; language reviewer approves | The linter runs on save (notifications §5.2) | MVP |
| **D09** Referral directory | Resource `ReferralDestinationResource` | Content owner | Four locales | MVP |
| **D10** Retention policies | Resource `RetentionPolicyResource` | DPO | ⚠ periods need legal confirmation (LQ-16) | v1.1 |
| **D11** Users, roles and scopes | Resource `StaffUserResource` + relation manager `RoleAssignments` | Administrator grants; **a second administrator approves** (data model §3.7) | Shows MFA status, sessions and last sign-in (from the audit log, not a column). Never shows case data | MVP |
| **D12** Joiner, mover, leaver | Actions on D11: `MoveStaff`, `DisableStaff` | Administrator | Revokes sessions; recomputes exclusions; reassigns open cases | v1.1 |
| **D13** Feature flags and AI kill switches | Page `FeatureFlags` | Administrator | Per capability and per language (ADR-0012) | MVP |
| **D14** Translation editor | Page `ManageTranslations` + widget `TranslationCoverage` (**ported**, port list part 3) | Translator (per locale); language reviewer approves | No machine translation; XLIFF, xlsx and csv import and export | MVP |
| **D15** AI governance | Page `AiGovernance` | Administrator, DPO | Acceptance rates per capability and language | v1.1 |
| **D16** Channels | Page `ChannelSettings` | Administrator | SMS aggregator and fallback, sender IDs, short code; Telegram stays off (ADR-0016); no USSD | MVP |
| **D17** Audit integrity | Page `AuditIntegrity` | Auditor | Chain verification and anchoring status (data model §8); `app.purpose = audit_review` | MVP |
| **D18** System health | Page `SystemHealth` (**ported** health checks, port list part 5) | Administrator | Every outbound network call listed (data-residency check) | MVP |

## 6. What Filament must not do
These become architecture tests (§8).
- **No `EditAction`, `DeleteAction`, `ReplicateAction` or bulk action** on any resource over the `cases`, `messaging`, `evidence`, `sla` (case clocks) or `audit` schemas.
- **No `ExportAction` or `ExportBulkAction`** anywhere except the named, step-up actions (`ExportAudit`; reports in v1.1).
- **No table column, filter or global-search attribute** over contact details, names of filers, evidence filenames, or citizen text longer than a 120-character preview. The preview is hidden on sensitive cases.
- **No relation manager that lists `identity` data.**
- **No Livewire property holding a decrypted sensitive value** after the reveal modal closes.

## 7. Roles across the panels (summary)

| Role (domain model §7) | `staff` panel | `admin` panel |
|---|---|---|
| Intake clerk | C14 | — |
| Triage officer | C02–C06, C11 | — |
| Case officer | C02–C05, C07, C09 (propose), C11, C15 (preview) | — |
| Supervisor | As officer, + approvals, C08, C09 (approve), C12 (approve), C15 (issue) | — |
| Office head | C02, C03 (escalated), C17, extensions | — |
| Appellate officer | C10 | — |
| Independent-queue handler | C03 (independent queue), C05–C09 for those cases | — |
| President's Office viewer | C17 (k ≥ 5); C18, C19 in v1.1 | — |
| Auditor | C20 | D17 |
| DPO | C12 (approve), C21 | D10, D15 |
| Translator, language reviewer | C03 (translation requests) | D14, D08 (review) |
| Content owner | — | D01–D04, D07–D09 |
| Administrator | — | D05, D06, D11–D13, D16, D18; **no case content** |
| Grievance Office head | As office head, + L3 escalations | D05 shutdowns |

A user with several roles sees the union, always inside the exclusion set.

## 8. Rules that become tests in Phase 1B
1. **Every Filament resource, page and action has a policy** (architecture test).
2. **No resource over the case, messaging, evidence, SLA-clock or audit schemas** registers Edit, Delete, Replicate, bulk or export actions (§6).
3. **Every case action calls a domain action;** no Filament class calls `Model::create()`, `update()`, `save()` or `delete()` on case data.
4. **Leak tests per screen:** for a case naming official X, X sees nothing on C02–C05, C03 tabs, C04, the C17 counts (below k), notifications, **`ai.suggestions`** (a duplicate hint that links to the excluded case), **escalation alerts and digests** (SLA §5.2, notifications §6) or the audit view; and nor does X's supervisor (Q35 default).
5. **The administrator role** opening any `staff` panel URL for a case gets 403, and RLS returns no rows.
6. **Step-up:** each action marked step-up fails without a fresh grant, and a grant works once.
7. **Transitions:** each button appears only in its allowed states (§3.1), and a forged request for another state is refused.
8. **Network guard:** every panel route is behind `RestrictStaffNetwork`, and a request it cannot decide is refused.
9. **System actor:** a job started from a page runs as the system actor, and the audit log records both the user and the actor.
10. **Anonymous receipt (C14):** the receipt never appears in the clerk's page HTML, Livewire payload or logs, and no reprint route exists.
11. **Unseal (C12):** a request expires 24 h after the second approval; the response has `Cache-Control: no-store`; every unseal appears in the DPO's monthly report.

## 9. Findings and open points

| # | Point | Owner | Logged as |
|---|---|---|---|
| 1 | ADR-0022 names the unseal page "C15" and the dashboard "C18". The screen index has them as **C12** and **C17**; C15 is the letter generator and C18 the scorecards. This map follows the screen index. The ADR's text should be corrected with an amendment note, not rewritten | Lane 1 (ADR owner) | Erratum in PR #38 |
| 2 | Whether staff names appear to citizens | Client | Q18 |
| 3 | How far up the line management the exclusion goes | Client | Q35 |
| 4 | The staff console in four languages, or Amharic and English first | Client | Q16 |
| 5 | Bulk actions in C03 (Gate D shows them with step-up): left out of the MVP until a use case is agreed | Lane 2 | §6 |
