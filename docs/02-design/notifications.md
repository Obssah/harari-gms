# Notification design

- **Deliverable:** Phase 1A, work-plan item 9 (issue #18). **Lane 2.**
- **Builds on:**
  - [`domain-model.md`](domain-model.md) §1.3 (each transition with "Citizen notified = Yes"), §6 (`Notification` outbox) and §8 (events)
  - the SLA and escalation design (`sla-escalation.md`, PR #30)
  - the i18n design (`i18n.md`, PR #27)
  - [integrations research](../01-research/integrations-and-hosting.md) §2 (SMS), §5 (push), §6 (email)
  - ADR-0016 (Telegram off at launch) and ADR-0017 (receipt)
  - Gate D screens A26, B10, C05b, C15, D08, D16, E03 and E04
- **Status:** design only.

## 1. Principles
1. **Notifications outside the GMS carry no case content.** SMS, push, email and Telegram say only that something happened. They never contain a category, office, official, place, state, decision, date or any text from the case (content style guide; FM-056). The content is read **inside** the citizen site or app, after the receipt + PIN or sign-in.
2. **One message for citizens:** "Your case <tag> has an update." Every citizen event uses it (§4). Varying the wording by event would leak what happened ("decision made", "request for information"), so the wording does not vary. Only OTP codes and the optional receipt copy use other templates (§5.3).
3. **A notice tag, not part of the receipt.** The tag that tells a citizen *which* case is a **random 4-character code of its own**, made when the case is registered and shown with the receipt (A15). It is **not** derived from the receipt or the case reference. *This replaces the Gate D rule "plus the last 4 characters of the receipt"*: every SMS would otherwise give away 20 of the receipt's ~80 bits, which weakens ADR-0017's compensating controls. The content style guide is updated in this PR.
4. **The outbox is written with the change.** A `Notification` row is written in the same database transaction as the event that causes it (domain model §6). A worker sends it. If the change rolls back, nothing is sent; if sending fails, the change stands and the send is retried.
5. **The full text is never stored after it is sent.** A notification row keeps the template id, the locale, the tag and a reference to the contact, not the rendered message or the phone number (§7).
6. **Silence is safe.** If a citizen has no channel, nothing is sent; they see everything next time they open their case. No event depends on a notification being delivered.

## 2. Channels

| Channel | Who | What it may carry | Provider and route | MVP |
|---|---|---|---|---|
| **In-app and citizen site** | Every citizen, after receipt + PIN or sign-in | **Full content**: messages, the stage, dates, letters | GMS servers in Ethiopia | Yes |
| **SMS** | Citizens who gave a phone number (confidential or identified); staff who opt in | The generic notice (§4), OTP codes, the opt-in receipt copy | A local aggregator behind an `SmsGateway` interface, with a second aggregator as fallback; a registered sender ID; one short code on Ethio telecom and Safaricom ET (Q13) | Yes |
| **Push (mobile app)** | App users, including anonymous filers who saved their receipt in the app | **Only `{"t":"sync"}`**. The app then fetches the content from the GMS API and shows "Your case <tag> has an update" locally, after the app lock (B10) | Default: FCM data message, content-free. Opt-in: UnifiedPush through the GMS's own ntfy server. Floor: polling every 15 minutes (research §5) | Yes |
| **Web Push (PWA)** | Citizen-site users who opt in | Same as push | The browser's push service, content-free | v1.1 |
| **Email** | Citizens who gave an address; staff | The generic notice; staff digests (§6) | Outbound-only MTA in the GMS data centre, with SPF, DKIM and DMARC. Many inboxes are abroad, so the same content-free rule applies (research §6) | Yes |
| **Letters (PDF)** | Every citizen with a decision or a closure | **Full content**: the decision, its reasons and how to appeal (E04) | Made on the GMS servers; downloaded in the citizen site or app; printed for collection where the case was filed on paper (§8) | Yes |
| **Telegram** | — | — | Off at launch (ADR-0016). In v1.1 it uses the same generic notice, never for anonymous or confidential cases | No |
| **USSD** | — | — | Out of scope (project rule) | No |

## 3. Who chooses (screen A26)
- **Citizens choose their channels** on A26, per case or for their account. All channels are off until chosen, except the in-app view.
  - **Anonymous:** no phone or email is held (domain model §4.1). Only app push is possible, through the app's own device registration, which is tied to the receipt token on the device and not to a person.
  - **Confidential:** the phone or email is sealed in the vault (domain model §4.2). The notification sender may read **only the contact field**, only to send, and only through a vault function that logs the read. The contact is wrapped under its own **contact key**, held only by the sender process; the name stays under the vault key, which only the unseal page can use. `identity.notification_contact(outbox_id)` returns the contact for one outbox row that is being sent and writes a `contact.resolved` audit event with no value. ⚠ Data model follow-up (Lane 1), with the threat model (#13): this is the one place a routine job reads vault data.
  - **Identified:** contact details from the citizen account.
- **Discreet mode** is on by default for the `sensitive` and `sea_sh` categories, and for any case the citizen marks as such. In discreet mode:
  - SMS and email come from a neutral sender: "Harari Service" (working assumption; see Q37), not "Grievance"
  - the notice reads "You have a new message from Harari Service. Code <tag>." Nothing says "grievance" or "case"
  - the app icon badge is off, and push notifications show no text until the app is unlocked

  A shared phone must not reveal that someone complained (FM-032).

  **The citizen can switch discreet mode on at any time** (A26), for one case or all of them. Switching it on **cancels at once every queued external notice** for those cases that is not in discreet form; the next notice is rendered from `citizen.notice.discreet` (threat model §6.9).
- **Quiet hours:** no SMS between **21:00 and 07:00** local time, except OTP codes the citizen has just asked for. Notices raised at night go out at 07:00 (A29).
- **Unsubscribing** is one tap in A26, or the reply `STOP` to the short code (when two-way SMS works, E01, v1.1). The case continues; the citizen checks it themselves.

## 4. Citizen notifications by event

**Rule:** each event below sends the **generic notice** on the citizen's chosen channels **and** puts the full in-app text on the case timeline. The in-app text is per locale, from D08; it is the only place where the event is named.

| Event (domain model §1.3, SLA design) | In-app text (working English) | External notice |
|---|---|---|
| T1 Registered | Receipt screen (A15); "We received your grievance" | Opt-in receipt copy (§5.3) if the citizen asks for it; otherwise none |
| T3 Routed | "Your case is being looked into by the responsible office" | Generic |
| T4 Closed early (`redirected`, `not_accepted`) | The reason, the referral or explanation, and how to appeal; letter E04 | Generic |
| T5 Accepted (only if the stage changes) | "An officer is working on your case" | Generic |
| T6 Transferred | "Your case was passed to the right office. Your deadline has not changed" | Generic |
| T7 Information requested | The question (A19); the date by which to answer | Generic |
| Reminders, day 5 and day 10 of a request (SLA §1.2) | "We are still waiting for your answer" | Generic |
| T8 Request cancelled by the officer | "We no longer need the information" | Generic |
| T9 On hold / T10 Resumed | The public reason and the review date / "Work on your case has resumed" | Generic |
| Interim reply and extension (SLA §3) | The reason and the new expected date | Generic |
| T12 Decision made | The decision, the reasons and the rating request; letter E04 | Generic |
| Rating window ending in 3 days (SLA §1.2) | "You can still rate the decision or appeal until <date>" | Generic |
| T14, T16 Appeal received | "Your appeal was received; expected decision by <date>" | Generic |
| T17 Appeal upheld / T18 Appeal dismissed | The outcome and the reasons; letter E04 | Generic |
| T15 Closed after rating | "Your case is closed" | **None** (the citizen has just acted) |
| T19 Withdrawn | "Your case is withdrawn" | **None** (the citizen has just acted) |
| T20 Closed, no response | The reason; how to file again | Generic |
| T21 Merged | "Your case was joined to a related case. Your receipt still works" | Generic |
| T22 Reopened | "Your case was reopened to correct an error" | Generic |
| Staff message posted (C05b) | The message | Generic |
| Shutdown pause (SLA §7) | The pause dates | **None**: one notice per affected case would flood the SMS route as the network returns. The timeline shows it |

**Coalescing.** Notices for the same case within **15 minutes** are merged into one. No case sends more than **3 external notices a day**; the rest are summarised in the next one.

## 5. Templates (screen D08)

### 5.1 What a template is
- An **id** (`citizen.notice.generic`, `citizen.notice.discreet`, `citizen.otp`, `citizen.receipt_copy`, `staff.digest`, `staff.alert`, and the in-app texts `case.timeline.*`), a **channel**, a **locale**, a **version** and a **state** (draft or approved, i18n §4.1).
- **Variables come from an allow-list per template.** External templates may use only `:tag`, `:code` (OTP) and `:receipt` (receipt copy only). In-app texts may use the case's own dates and the public reason.
- Templates are translated by the translators and approved by a language reviewer (i18n §4). `har` falls back to `am` (i18n §2).

### 5.2 The template linter (D08; runs on save and in CI)
1. **Only allow-listed variables.** Any other `:name` is refused.
2. **Length:**
   - **Ethiopic** templates (`am`, `har`) must fit **one UCS-2 segment: 67 characters**, including the longest variable values. 67, not 70, leaves room for an aggregator prefix (research §2.6).
   - **Latin** templates (`om`, `en`) must be pure GSM-7 and **≤ 153 characters**. One non-GSM character, such as a typographic apostrophe, makes the whole message UCS-2, so the linter flags it.
3. **Deny-list:** external templates may not contain any category name, office name, woreda or kebele name, state or stage label, or the words for *decision*, *appeal*, *rejected*, *investigation* or *official*, in any of the four languages. The lists come from the reference data in M7 and M11 and from the glossary.
4. **The same placeholders in every locale** as the English source (i18n §3.3).
5. **No web or email address of its own** (issue #1052; Q299). A phone turns an address into a link, so the only address an outside text carries is the GMS site's, through `:site`.

- **Result (2026-12-11, #186): the linter for the fixed texts.** Built in Phase 1B: `database/README.md`, "Linting the outside notice texts". `gms:notices-lint` checks the language files' `notice.generic` and `notice.discreet` in every locale against rules 1–4. The host name length and the Ethiopic word match follow Q62. The deny-list holds the reference names that exist now and the approved glossary terms for the fixed words; category names and state labels join it when they exist. Linting on save comes with D08.
- **Result (2026-12-11, #264, #266): templates in the database, linted on save.** Built in Phase 1B: `database/README.md`, "Message templates". A template is saved and approved per locale and version (Q99). The linter runs on save and again on approval, and `gms:notices-lint` also lints every approved template with today's deny-list, so a name added later shows on a text already approved. The senders use the approved template, else the language file, down the fallback chain; one text serves every channel for now.
- **Result (2026-12-15, #1022): the SMS replies are templates too (ADR-0036 part d1).** The replies to texts on the short code (`sms.reply.*`: help, status, stopped, the filing menu, the filed reply and the call-back reply) are D08 templates with their own variables, so a translator can change them in D08 and the linter covers them (Q294). The linter measures the longest stage label and expected date in each language, holds a Latin text that carries Ge'ez through a variable (the language menu) to 67 code units, exempts the status replies from the deny-list (they go only after receipt + PIN) and lets the reply to a cut complaint take 2 messages.
- **Result (2026-12-15, #1024): each language's keyword aliases (ADR-0036 part d2).** Translators may give the short code's keywords words in their own language, approved in D08 as `sms.keyword.*` templates; the Latin keywords keep working in every language. The linter checks that each alias is one word of letters and clashes with no other keyword in any language. An alias that only one language has also sets the language of the reply (Q295).
- **Result (2026-12-16, #1052): rule 5.** The linter refuses a scheme (`https:`, `javascript:`, `tel:` and the like), `//`, `www.`, an email address or a Latin host name with a top-level domain in an SMS or email template, as written and with the placeholders taken out (`TemplateProblem::WebAddress`). Letters and keyword templates are not outside texts and are left out (Q299).

### 5.3 Fixed external texts (working English; translated per §5.1)

| Template | Text |
|---|---|
| `citizen.notice.generic` | `Harari GMS: your case :tag has an update. Open the app or gms.<domain> to see it.` |
| `citizen.notice.discreet` | `Harari Service: you have a new message. Code :tag.` |
| `citizen.otp` | `Harari GMS code: :code. It expires in 5 minutes. Never share it.` |
| `citizen.receipt_copy` (opt-in, §5.4) | `Harari GMS receipt: :receipt. Keep it secret. You also need your PIN.` |
| `staff.alert` | `Harari GMS: you have :count cases that need attention.` |

### 5.4 The receipt copy
- It is sent **only if the citizen asks** on A15, and only to a phone or email they enter there (ADR-0017 control 6). A15 warns them first: "Anyone who can read your messages will see your receipt. Your PIN keeps it safe."
- It is **never** offered in discreet mode, and never resent: staff cannot reissue a receipt (domain model §4.3).
- The rendered text is **not** stored. Only the fact of sending is stored.

## 6. Staff notifications
- **In the staff site first:** a notification centre lists escalations (SLA §5), new assignments, information answered by the citizen, approvals waiting (T9, T12, T20 and unseal requests), translator queue items and system alerts.
- **External staff notices are content-free too.** A staff phone or inbox may be lost. Staff choose SMS or email, a daily digest or immediate notices, but the text is only counts: `staff.alert` (§5.3). There are no citizen names, case text or references.
- **Exclusions apply to notifications** (domain model §5). An alert, digest count or escalation is never sent to someone in the case's exclusion set. Escalations skip them (SLA §5.2), and digests leave the case out of their counts.
- **System alerts** to administrators: the holiday calendar is missing (SLA §6); a shutdown is still declared after 7 days (SLA §7); the SMS gateway has failed over; delivery failures are above a threshold; an unseal was requested (to the DPO and supervisor).
- **Result (2026-12-11, #172): the notification centre's feed.** Built in Phase 1B: `database/README.md`, "The staff notification centre". `App\Actions\Messaging\ListStaffNotices` lists escalation alerts (L0 reminders included), unaccepted assignments in the person's offices, answered information requests, and hold reviews that are due (the officer's reminder in SLA §1.2). There is one "seen until" mark per person (Q58). Approvals waiting are in the Approvals queue (#166) for now. Translator items, system alerts and external staff digests (`staff.alert`) come later.
- **Result (2026-12-11, #182): approvals waiting in the notification centre.** Supervisors and office heads see each resolution proposal and interim reply that waits for their approval, never their own, for as long as it waits (`database/README.md`, "Approvals waiting in the staff notification centre").
- **Result (2026-12-11, #200): staff alert choices.** Built in Phase 1B: `database/README.md`, "Staff alert choices". Each person chooses SMS or email, a daily digest or immediate alerts, and a language (`SetStaffAlerts`, `ShowStaffAlerts`; Q68). The centre's items now come from one SQL function, `messaging.staff_notice_items`, which checks visibility itself, so the alert queue (next slice) counts the same items and leaves out excluded cases.
- **Result (2026-12-11, #202): the staff alert queue.** Built in Phase 1B: `database/README.md`, "The staff alert queue". Every 15 minutes the worker queues, in `messaging.staff_alerts`, the content-free counts that are due: a daily digest from 07:00 local, or immediate alerts at most once an hour, and no SMS from 21:00 to 07:00 (Q69). The queue is separate from the citizen outbox in §7 and holds no contact, case or text. The sender is the next slice.
- **Result (2026-12-11, #204): the staff alert sender.** Built in Phase 1B: `database/README.md`, "The staff alert sender". Every minute the sender claims the due staff alerts on each enabled channel, cancels those that may no longer go (opted out, choice changed, account disabled, or more than 6 hours old), and sends `staff.alert` with only the count, in the person's language, to their chosen number or account address. A failed try is retried twice, 10 and 20 minutes later (Q70). The linter checks `staff.alert` with the citizen texts.
- **Result (2026-12-11, #206): staff alerts are deleted after 90 days.** Built in Phase 1B: `database/README.md`, "Deleting staff alerts after 90 days". The daily retention run deletes ended staff alerts 90 days after they were queued, and a disabled person's alert choice, with its number, 90 days after the account was disabled (Q71; DPIA §5.1).
- **Result (2026-12-11, #208): system alerts in the notification centre.** Built in Phase 1B: `database/README.md`, "System alerts in the staff notification centre". `ListSystemAlerts` shows administrators and content owners a year with no confirmed movable holiday (the next year from 60 days before Meskerem 1), the Grievance Office head and shutdown deputies a shutdown still declared after 7 days (again each day), and administrators a channel where a quarter or more of at least 10 tries at citizen notices failed in the past hour (Q72). The SMS gateway failover and unseal requests waiting come later.
- **Result (2026-12-11, #210): unseal requests waiting in the notification centre.** Built in Phase 1B: `database/README.md`, "Unseal requests waiting in the staff notification centre". A pending unseal request is an approval waiting for each supervisor and DPO who could still decide it, never the requester, with the case reference and time only (Q73). The staff alert queue counts it.
- **Result (2026-12-11, #212): translator queue items in the notification centre.** Built in Phase 1B: `database/README.md`, "Translator queue items in the staff notification centre". Each open translation request is an item for the translators of the text's language who are not excluded from the case, with no case and no reference (Q66, Q74). It stays while the request is open, and the staff alert counts each as one.
- **Result (2026-12-13, #578): the notification centre page.** The staff site has a "Notifications" page for every staff member, with the items, the system alerts, "Mark all as seen" and the choice of alerts outside the site (staff-console-map.md, Result #578; Q178).
- **Result (2026-12-13, #667): exclusion drift for the DPO.** The DPO gets a system alert for each nightly exclusion re-check in the past 7 days that repaired a case: ":failed of :tries cases" repaired, and where to find them in the audit log (threat model §6.8; Q188). `database/README.md`, "The DPO alert on exclusion drift".
- **Result (2026-12-13, #671): the contact-read cap for administrators and the DPO.** When the sender reaches its cap of 600 contact reads in an hour (threat model §6.7), administrators and the DPO get a system alert for 24 hours, with the reads in that time and where to find them in the audit log (`contact.resolved`). Q189. `database/README.md`, "The alert on the contact-read cap".
- **Result (2026-12-13, #701): the evidence quota for administrators.** When citizen uploads since midnight in Addis Ababa reach 90% of the day's quota (threat model TM-6.4; Q193), administrators get a system alert for the rest of the day, with the day's citizen uploads and where to find them in the audit log (`evidence.uploaded`). The DPO is not told. Q196. `database/README.md`, "The alert before the quota on citizen files".
- **Result (2026-12-13, #711): unusual case openings for the DPO.** When a staff member opens at least 50 different cases in a day (Addis Ababa), and three times their average day over the week before, the DPO gets a system alert for the rest of the day (threat model TM-5.4; Q198). It gives how many staff members are over the line and the most cases one opened, not who, and points to the audit log (`case.viewed`). Nobody else is told. `database/README.md`, "The alert on unusual case openings".
- **Result (2026-12-13, #717): receipt guessing for administrators.** When wrong PINs and receipts that do not exist, together, reach five times the usual 5 minutes (and at least 20), administrators get a system alert for the next hour, dated at the latest such 5 minutes (threat model §6.1 control 5; Q199). It says how many of each, and nothing about which receipt or who. `database/README.md`, "Counting receipt guesses".
- **Result (2026-12-13, #795): a new staff account's invitation link, by email.** Built in Phase 1B: `database/README.md`, "Sending staff invitations". Every minute the sender e-mails each new account's one-use link to the joiner's work address, in the body only, under the subject "Your Harari GMS staff account" (ADR-0033; Q225). It is not content-free, unlike the alerts above, but it names no case and no citizen. Plain English, as the staff site. A failed try is retried twice; the sealed link is wiped once sent or given up.
- **Result (2026-12-13, #801): an undelivered staff invitation for administrators.** Built in Phase 1B: `database/README.md`, "The alert on undelivered staff invitations". When the sender gives up on a new staff account's invitation and the account is still active with no password, administrators get a system alert with the number of accounts waiting for a resend, dated at the latest give-up. It names no one, and goes once each is resent, used or disabled (Q228).
- **Result (2026-12-13, #805): a staff member's sign-in reset, by email.** Built in Phase 1B: `database/README.md`, "Saying which invitation is a reset". After two administrators reset a staff member's sign-in (ADR-0034, #803), the sender e-mails the one-use link to the account's own work address under the subject "Your Harari GMS sign-in was reset". The text says that the old password, authenticator app and recovery codes no longer work and the roles have not changed, gives the link and its 24 hours, and says to set up the authenticator again. If the person did not ask for this, it tells them not to open the link and to call their administrator. The link is in the body only. The e-mail for a new account is unchanged.

## 7. Sending and storing
1. **Outbox row** (M5 `Notification`): case or staff id, event, template id and version, locale, channel, the tag, a **contact reference** (into M2 or the staff account), the earliest send time (quiet hours), the state and the attempts.
2. **The worker** renders the template at send time, sends it, and records a `DeliveryAttempt` (queued, accepted by the provider, delivered or failed). "Delivered" is recorded only where the aggregator documents delivery reports; an API "accepted" means queued, not delivered (research §2.5).
3. **Retries:** exponential back-off over **24 hours**. On SMS, retry on the fallback aggregator after 3 failures. Then the notice is marked failed; the in-app timeline still has the event.
4. **During a shutdown** (SLA §7), the outbox keeps everything. When it ends, notices are coalesced (§4) and sent in batches, so the SMS route is not flooded.
5. **Logs and storage** never hold a full phone number or email address. Logs show the last 2 digits at most. Message bodies are not logged. Delivery attempts are kept for **90 days**, then deleted (retention to be confirmed in the DPIA, #14).
6. **Idempotency:** each notice has an id, sent to the aggregator as the client reference, so a retry never sends twice.

- **Result (2026-12-11, #141, #146, #148): built in Phase 1B.** The outbox and the citizen's choices are in `database/README.md`, "The notification outbox"; claiming, the contact path and tries are in "The notice sender". The sender process is `App\Actions\Messaging\SendNotices`, run every minute by `gms:notices-send` for the channels a deployment enables (`GMS_NOTICE_CHANNELS`). Differences from this design so far:
  - The texts are the fixed ones in §5.3, as language-file keys `notice.generic` and `notice.discreet`, until templates and their linter are built (§5.1, §5.2). The Amharic texts are drafts for the language reviewer; Afaan Oromoo and Harari fall back until translated.
  - The generic text takes the citizen site's host name as `:site`, from configuration (`GMS_CITIZEN_HOST`), not from the case. The linter must allow it.
  - Email goes through the mailer, from "Harari GMS", or "Harari Service" in discreet mode (Q37). SMS has no gateway until the aggregator is chosen (Q13). A channel without a gateway claims nothing and reads no contact; its notices wait.
  - Push waits for devices. Delivery reports and the fallback aggregator after 3 failures come with the aggregator.
- **Result (2026-12-11, #188): the sender's records go after 90 days (point 5).** Built in Phase 1B: `database/README.md`, "Deleting the sender's records after 90 days". The daily retention run deletes delivery attempts and contact reads older than 90 days, then the ended notices made more than 90 days ago (DPIA §5), except for a case on a legal hold.
- **Result (2026-12-11, #234): a case handed to me.** Built in Phase 1B: `database/README.md`, "A case handed to me in the staff notification centre". The officer a supervisor hands a case to (#232) gets a `case_handed_over` item for 30 days while they hold it and see it, and so an external staff alert; nobody else is told (Q85).
- **Result (2026-12-11, #268): an administrator can pause a channel.** Built in Phase 1B: `database/README.md`, "Channel settings". While SMS or email is paused (D16), the notice sender and the staff alert sender claim nothing on it and its notices wait; resuming needs a step-up. The SMS sender ID and short code are kept for the aggregator adapter (Q13, Q100). The fallback aggregator after 3 failures still comes with the aggregator.
- **Result (2026-12-13, #741): notices wait during a shutdown (point 4).** Built in Phase 1B: `database/README.md`, "Notices held during a shutdown". While a declared shutdown is in force, the sender claims nothing on the channels it stops: SMS for an `sms` shutdown, every channel for `internet` or `both` (Q205). Held notices stay queued and later events join them, so each case gets one notice per channel when it ends, sent 50 a minute per channel. The receipt copy and OTP codes are not held.

## 8. Letters (E04, C15)
- **Made for:** T4 (`redirected`, `not_accepted`), T12 (decision), T17 and T18 (appeal outcome), and T20 (no response). Each letter is a PDF in the **case locale**, with English on request, and the Ethiopian date with the Gregorian date beside it (i18n §6.1).
- **It is content, so it stays inside:** the letter is downloaded from the citizen site or app after receipt + PIN or sign-in. It is **never attached to email or sent by SMS**. The notice says only that there is an update.
- **Paper filers:** for cases filed on paper or assisted at an office, the letter is printed for **collection at that office**, against the receipt, and the citizen is told through any channel they gave. Posting it is out of scope until the client decides (Q37).
- **Verification:** a QR code points to a public page that confirms the letter's hash and date, without showing its content (E04, FM-059).
- **Result (2026-12-11, #272): letters, part a, in the database.** Built in Phase 1B: `database/README.md`, "Letters". A letter is queued at each of the decisions above, claimed by the worker, composed from the case's facts in the case language and issued once: its content is frozen with its SHA-256 and a 20-character verification code (Q102). The filer sees their issued letters after receipt + PIN; anyone can check a code, which answers the date, the hash and whether the letter is still current, never the content. A supervisor may ask for the newest letter again, with a reason and a step-up. Part b adds the composer from the D08 templates, the PDF, the download and the public check page.
- **Result (2026-12-11, #274): letters, part b, composed and issued.** Built in Phase 1B: `database/README.md`, "Composing and issuing letters". Every five minutes the worker (`gms:letters-issue`) composes each due letter from the D08 letter templates in force, in the case language, each paragraph saying the language it is in, with what the office wrote kept as written and the dates in the Ethiopian calendar with the Gregorian beside them (Q103). The letter texts are saved, approved and linted (for their variables only) like the notice texts. Still to come: the citizen download and the public check page, then the PDF.
- **Result (2026-12-11, #276): letters, part c, on /api/v1.** Built in Phase 1B: `database/README.md`, "Letters on /api/v1". The citizen site and app list a case's issued letters with the case proof (`GET /api/v1/cases/{case}/letters`), and anyone holding a letter can check its code (`GET /api/v1/letters/{code}`), which answers the day it was issued, its hash and whether it is still current, never its content. Still to come: the PDF with its QR code.
- **Result (2026-12-11, #278): letters, part d, the PDF.** Built in Phase 1B: `database/README.md`, "Letter PDFs and the check page"; ADR-0026 (Proposed). The filer downloads each letter as a PDF drawn on request from its issued content (`GET /api/v1/cases/{case}/letters/{letter}/pdf`), with the Ge'ez and Latin fonts embedded, the Ethiopian date with the Gregorian beside it, each paragraph in its own language, the verification code, the hash and a QR code. The QR code opens `/letters/{code}`, which sends the reader to the check page in their language (Q104). Still to come: the emblem on the letterhead (Q02), English on request, and printing from the staff console (C15).
- **Result (2026-12-12, #317): a monthly report ready.** Built in Phase 1B: `database/README.md`, "Report ready in the staff notification centre". The owner and each recipient of a scheduled report who can read it now get a `report_ready` item, with no case and no reference, at the time the run was built; it shows for 30 days, and the staff alerts count it as one (Q119).
- **Result (2026-12-12, #337): case tasks.** Built in Phase 1B: `database/README.md`, "Case tasks in the staff notification centre". The assignee of an open task, hearing or field visit gets a `task_assigned` item when someone else gives it to them (for 30 days) and a `task_due` item from the start of its Addis Ababa day until it is closed; neither names the task. A daily digest counts a case with a task due; an immediate alert counts a newly given task once (Q129).
- **Result (2026-12-12, #346): help from another office.** Built in Phase 1B: `database/README.md`, "Help requests in the staff notification centre". The case officers, supervisors and office heads of the office asked get a `help_waiting` item, with no case and no reference, while a request is open; whoever asked and whoever holds the case get a `help_replied` item when it is answered or declined, for 30 days. Neither says what was asked. A daily digest counts each request waiting; an immediate alert counts a new request or reply once (Q133).
- **Result (2026-12-12, #348): hearings.** Built in Phase 1B: `database/README.md`, "Hearings for the citizen". Setting a hearing, and cancelling an open one, sends the generic notice on the citizen's chosen channels; the citizen site and app list the case's hearings with their time, place and status after the receipt and PIN (Q134).
- **Result (2026-12-12, #352): hearing reminders.** Built in Phase 1B: `database/README.md`, "Hearing reminders". The citizen gets the generic notice once more within the 24 hours before an open hearing, unless the hearing was set less than a day ahead; the worker checks every hour (Q136).
- **Result (2026-12-12, #356): rating window ending.** Built in Phase 1B: `database/README.md`, "Rating reminders". The "Rating window ending in 3 days" row of §4: the generic notice goes once per decision, within the last 3 days of the case's own rating window, while the case waits for its rating; the worker checks every hour (Q138).
- **Result (2026-12-12, #362): the opt-in receipt copy (§5.4).** Built in Phase 1B: `database/README.md`, "The opt-in receipt copy". Within the hour of filing, the filer may ask once for a copy of their receipt by SMS or email, to an address they give then, never in discreet mode. The address and the receipt are sealed for the sender only, sent in the case's language, and wiped once sent or given up after an hour; only the dates and the channel stay (Q141).
- **Result (2026-12-12, #368): a decided request in the notification centre (§6).** Built in Phase 1B: `database/README.md`, "Decided requests in the staff notification centre". The officer who asked for a hold or for a closure for no response gets a `request_decided` item once a supervisor approves or declines it, on a case they still see, for 30 days; a lapsed request is not listed, and the item never says why a request was declined (Q144).
- **Result (2026-12-12, #370): phone OTP sign-in, part a (§9).** Built in Phase 1B: `database/README.md`, "Citizen accounts and phone OTP sign-in, part a". A 6-digit code, 5 minutes, once, 5 wrong tries; 3 codes per number per hour and 10 per day, and a daily budget across all numbers. Only the code's keyed hash is kept; the number and the code are sealed for the sender and wiped once not needed. The sender comes in part b (Q145).
- **Result (2026-12-12, #372): sending the OTP codes (§5.3, §9).** Built in Phase 1B: `database/README.md`, "Sending the phone OTP codes, part b". By SMS only, every minute, in the language asked in, with the `citizen.otp` text and `:code` only; quiet hours and discreet mode do not apply. A failed send gives the code up, and the citizen asks again. Administrators get a system alert once the day's budget is spent (Q146).

## 9. OTP (identified sign-in and contact checks)
- A 6-digit code, valid for **5 minutes**, one use only.
- **Limits:** 3 sends per number per hour and 10 per day; 5 wrong tries per code. Per-IP limits are generous, because of carrier NAT, and come from the edge (research §8.2).
- The OTP text holds the code and nothing else (§5.3). OTPs ignore quiet hours, because the citizen has just asked for one.

## 10. Rules that become tests in Phase 1B
1. Every external template passes the linter in all four locales: allow-listed variables, length, deny-list and placeholders.
2. A citizen event writes exactly one outbox row per chosen channel, in the same transaction; a rolled-back change sends nothing.
3. The rendered text and the full phone number appear in no table and no log after sending.
4. The notice tag is random and independent: no function of the receipt or the case reference produces it.
5. No notice goes to anyone in a case's exclusion set; a staff digest leaves out excluded cases.
6. Discreet-mode cases never send `citizen.notice.generic`.
7. Quiet hours hold notices until 07:00 local, except `citizen.otp`.
8. Coalescing: 5 events within 15 minutes send 1 notice; a fourth notice in a day waits.
9. A retry after a timeout does not send twice (idempotency key).
10. FCM payloads are exactly `{"t":"sync"}`.
11. Switching discreet mode on cancels every queued non-discreet notice for the affected cases before the next send.
- **Result (2026-12-13, #641): each rule traced to its tests.** The tests are under `tests/`:
  - Rules 1, 2, 5, 6, 8 and 11 were tested already:
    - rule 1: `Database/NoticeLintTest.php` and `Unit/TemplateLinterTest.php`, plus the staff alert, OTP and receipt copy texts in their own tests;
    - rule 2: `Database/NotificationOutboxTest.php`, "queues one notice per chosen channel" and "is written in the same transaction as its cause";
    - rule 5: `Database/StaffAlertQueueTest.php`, `StaffAlertChoicesTest.php` and `StaffNoticesTest.php`; a citizen notice goes only to the case's own contact;
    - rule 6: `NotificationOutboxTest.php` (the database refuses to claim the wrong form), `SendNoticesTest.php` and `NoticeSenderTest.php`;
    - rule 8: `NotificationOutboxTest.php` (citizen coalescing and the daily cap);
    - rule 11: `NotificationOutboxTest.php`, `NoticeChoicesApiTest.php`, and `NoticeSenderTest.php` for a notice claimed just before discreet mode went on.
  - Rule 4, new: `Database/NoticeTagTest.php`.
    - `cases.new_notice_tag()` takes no argument and is volatile.
    - Every function that writes a case takes its tag from it, and nothing but retention changes a tag later.
    - 8,000 tags are spread evenly over the 32 characters in each position (chi-square, p = 1e-6).
    - One tag's first character repeats the one before about once in 32.
    - Two faults put in on purpose were each caught: a tag from the clock, and a tag from the receipt's lookup hash.
  - Rule 7: the hold for SMS was tested (`NotificationOutboxTest.php`). New in `Database/OtpSenderTest.php`:
    - a code never goes through the outbox and is sent at once;
    - no OTP database step reads the local hour.
    - The test passes at any hour. Run at night, it also shows a code going while a notice waits.
    - A fault put in on purpose, an hour check in the OTP claim, was caught.
  - Rule 3: `SendNoticesTest.php` "never stores or audits the contact or the text" looked at the audit log, the delivery attempts and the outbox, after a failed SMS only. New in the same file:
    - after an SMS sent, an SMS failed and an email sent, every table in the database is read whole, as the owner, past row security, with bytea as hex;
    - none holds the number (with or without its spaces), the address or the text sent;
    - no log message or its context holds them either.
    - Two faults put in on purpose were each caught: the number kept as the provider's message id on a sent notice, and the number written to the log.
  - Rule 9, not yet: only the fake and email gateways exist. The outbox id goes as the client reference (`X-GMS-Reference` on email), and nothing yet checks a retry against it. The test comes with the SMS aggregator adapter (Q13).
  - Rule 10, not yet: there is no push sender and no device table. Push notices are queued but never sent (`SendNoticesTest.php`, "has no sender for push yet"). The test comes with the app's push slice.

## 11. For other lanes and issues
- **#12 Data model (Lane 1):**
  - `Notification` with a contact reference, `DeliveryAttempt`, `Template` (versioned, per locale and channel), `ContactPreference` (per channel, discreet mode, quiet hours), `Device` (push token, linked to a receipt token or an account)
  - the **notice tag** on the case
  - the vault function that returns only the contact for sending (§3)
- **#13 Threat model (Lane 1):**
  - the worker reading vault contact data (§3)
  - the opt-in receipt copy (§5.4)
  - the change from "last 4 of the receipt" to an independent tag (§1)
- **#16 Staff console map (Lane 2):** D08 (templates and linter), D16 (channels, aggregator fail-over), the staff notification centre, and the letter actions in C15.
- **#19 i18n (Lane 2):** the template ids above as translation keys; the Ethiopic one-segment limit.

## 12. Open points

| # | Point | Owner | Logged as |
|---|---|---|---|
| 1 | The SMS aggregator and short code on both networks | Client | Q13 |
| 2 | The neutral sender name for discreet mode; quiet hours; whether letters are posted to paper filers | Client | **Q37**, **A29** |
| 3 | Whether staff names appear in messages | Client | Q18 |
| 4 | Telegram | Client's counsel | Q12, LQ-03 |
| 5 | Retention of delivery records | Lane 1 (DPIA, #14) | §7 |

## 13. SMS paused: what the citizen sees (issue #1108)

Added 2026-12-24. While an administrator has paused SMS on Admin → Channels (D16), the senders send nothing by SMS (§7), and the citizen site and the app also stop offering it, through `citizen.sms_open()`:

| Where | While SMS is paused |
|---|---|
| Sign in (A05), web | No phone form; a notice, the link to open a grievance with its receipt code and PIN, and Fayda if it is set up. A code asked for anyway is refused. |
| Sign in, app (`startPhoneSignIn`) | 503, nothing started |
| Links to sign in (track page, "How do you want to file?", the case page) | Hidden, unless Fayda is set up |
| Receipt copy (A15), web and app | Email only; a copy by SMS is refused (app: 503) |
| Contact for updates (A04, A23), web and app | Email only; SMS is refused |

Email, the receipt code and PIN, and the notices already queued are unchanged; queued SMS notices wait until SMS is resumed.

## 14. Accounts with a password: what is sent (issue #1118; ADR-0046)

Added 2026-12-24.

- **Making an account or signing in with a password sends nothing.** No SMS and no email: §9 applies only to the code by SMS, which stays a second way in while SMS is open (§13).
- **Part 2 of #1118 adds email codes:** to confirm an address and to reset a forgotten password. They will follow §9's shape (6 digits, one use, a few tries, limits per address and per day), go through the email gateway, obey the email pause on the Channels page, and hold the code and nothing else. Until then no code goes by email.

## 15. Account mails: the codes and the notice (issue #1127; ADR-0046)

Added 2026-12-25. This is what §14 said part 2 would add.

| Mail | When | Holds |
|---|---|---|
| Confirm your address | A signed-in citizen asks to confirm the address on their account | A 6-digit code |
| Password reset code | Someone asks to reset the password of an account that has a confirmed address | A 6-digit code |
| Password changed | A reset set a new password | No code; says the account was signed out everywhere and what to do if it was not them |

- **By e-mail only**, through the email gateway (§7), from the generic sender name. There is no SMS version until SMS is connected (Q13).
- **A code** is 6 digits, works once, for 15 minutes and 5 tries. One address gets 3 codes an hour and 10 a day; 2000 codes a day in all. It is in the body, never the subject.
- **Sent every minute** by `gms:account-mails-send` on the sender. A mail that fails is given up, not retried: a retry would come too late, and the citizen asks again. A code not sent within its 15 minutes is given up.
- **Paused e-mail** (D16): the site promises no code, and the sender sends none.
- **Quiet hours and discreet mode do not apply:** the citizen just asked, as for an OTP (§9). The notice of a changed password is a security notice and goes at once.
- **Texts** come from the language files (`mail.account.confirm.*`, `mail.account.reset.*`, `mail.account.changed.*`), in the language the citizen was using, down the usual fallback. They are not D08 templates yet: an administrator cannot edit them on the staff site (Q303).
- **Nothing about a grievance** is in any of them, and nothing is kept of the text once sent.

### 15.1 Where a citizen asks for these mails (issue #1135)

Added 2026-12-25.

- **The code that confirms an address** is asked for at sign-up, when the citizen gave an address, and again from "Your name and sign-ins" with the button "Send me a code to confirm it". The page shows the address with its name part hidden.
- **The password reset code** is asked for from "Forgot your password?" under the sign-in form, with the account's phone number or its confirmed address.
- **While e-mail is paused** neither is offered: the reset page and the account page say so, and no mail is queued.
- **What the pages promise:** "it works for 15 minutes" and "a code takes 5 tries", as the database holds them (§15). They tell the citizen to look in the spam folder.

### 15.2 The notice after a password change on the account page (issue #1139)

Added 2026-12-25.

- **The same notice as after a reset** (`password_changed`, `mail.account.changed.*`) is queued when the holder changes the password on "Your name and sign-ins", in the language of the page. Its words already fit: the password was changed and the account was signed out on every device.
- **Only to a confirmed address.** An account with no address, or one nobody confirmed, gets no notice.
- **A new address gets its confirmation code at once** (§15, the same mail and limits). While e-mail is paused the address is saved and the page says that it is not confirmed yet.
- **No mail goes to the address an account had before** when the address is changed or removed (Q304).
