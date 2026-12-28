# Database (Phase 1B, issue #45)

PostgreSQL 18. The roles, schemas and row-level security follow `docs/02-design/data-model.md` §5 and ADR-0003.

## Order of steps on a new cluster
1. **Roles, once per cluster.** A database administrator runs the roles script while connected to the GMS database:

   ```bash
   psql -v ON_ERROR_STOP=1 -d gms -f database/sql/roles.sql
   ```

   It is idempotent and sets no passwords. Login roles get their passwords from the operator or the key manager, never from this repository.
2. **Migrations, on every deploy.** These run as `gms_migrator`, whose sessions start as `gms_owner`:

   ```bash
   php artisan migrate --force
   ```

   Every migration extends `App\Database\OwnerMigration` and calls `$this->asOwner()`. That way `gms_owner` owns every object even where the migrations run as another role, such as a superuser in CI.

## Roles

| Role | Logs in | What it may do |
|---|---|---|
| `gms_owner` | no | Owns every schema, table and function. BYPASSRLS, so that its SECURITY DEFINER policy helpers can read the tables they check. |
| `gms_migrator` | yes | DDL only, as `gms_owner`. Member with INHERIT FALSE and SET TRUE. |
| `gms_citizen` | yes | Only the `citizen` schema. |
| `gms_staff` | yes | Case data, under forced row-level security. |
| `gms_worker` | yes | Queue workers, the sender and the scheduler. |
| `gms_report` | yes | Only `analytics`. |
| `gms_audit` | no | Writes the audit log. Runtime roles reach it with `SET ROLE`; they never inherit it. |

No runtime role is a superuser, has BYPASSRLS or can create roles, databases or schemas. PUBLIC has no right on any GMS schema, table or function.

## Staff visibility of cases
`cases.staff_can_see(case)` is the only policy on `cases.cases`. It reads the staff member from `app.staff_id`, a transaction-local setting written by the staff site per request (#47). Without it, a staff member sees nothing.

A case is visible when all of these hold:
- the staff member is not in `cases.case_exclusions` for that case, whatever the source;
- for a `senior_official` case: they hold a valid `independent_queue` role assignment;
- for any other case: they hold a regional scope, or an office scope for the case's lead office.

The function is SECURITY DEFINER, owned by `gms_owner`, with a fixed `search_path`. Row-level security is also FORCEd on every table in `cases`, so that a future table owner without BYPASSRLS stays under the policy. Only `gms_owner`, which never logs in, bypasses it.

## Scope of this step
- In: the roles, the 12 schemas and their USAGE grants, the minimal access tables (`staff_users`, `role_assignments` with approver ≠ granter, `staff_scopes`), and a minimal `cases.cases` with `case_exclusions` and the policy.
- Later, with the feature that needs it: the `citizen.*` functions (intake and tracking), the full case columns, evidence, and the audit tables and their hash chain.

## Tests
`tests/Database/` (Pest group `database`) needs a PostgreSQL connection with a superuser, because it recreates the roles and schemas before the first test:

```bash
DB_PASSWORD=gms_dev vendor/bin/pest --group=database
```

- `RolesTest` checks role attributes, ownership, the absence of PUBLIC grants, which schemas each role can use, and the audit membership.
- `RowLevelSecurityTest` checks every visibility rule above as `gms_staff`, with synthetic data.

Each test runs in a transaction that is rolled back. On PostgreSQL older than 18 the test case adds a `uuidv7()` stand-in. That is for local runs only; CI uses PostgreSQL 18.

## The audit chain (issue #56)
Migration `2026_12_10_000500_create_audit_chain.php` implements data-model.md §8.

- **`audit.events`:**
  - append-only: a trigger refuses `UPDATE`, `DELETE` and `TRUNCATE`, even to the owner, and no runtime role has those rights
  - partitioned by year; the migration creates 2026 to 2036, and a scheduled job will add later years
- **Each row's hash** is `SHA-256(prev_hash || canonical form)`. The canonical form is the `jsonb` text of the row's ten fields, with the time in UTC to the microsecond. The first row links to 32 zero bytes. `audit.digest` is the one definition; `AuditChainTest` rebuilds it in PHP from its description.
- **One way in.** A runtime role switches to `gms_audit` with `SET LOCAL ROLE` inside the transaction of the change, and calls `audit.append(...)`. `gms_audit` may insert eight columns and nothing else, and cannot read anything.
  - The `audit.chain` trigger sets the id, the previous hash and the hash under a row lock on `audit.chain_head`, so ids have no gaps and follow commit order.
  - Under `REPEATABLE READ`, a concurrent append fails with a serialization error instead of forking the chain.
  - A rolled-back change takes its event with it.
- **`audit.verify(from, to)`** returns the number of rows checked, and the first bad id with its problem:
  - `missing`: a gap, or rows removed from the end
  - `broken_link`: a row's hash was recomputed after a change
  - `altered`: a changed row
  - `head_mismatch`: the chain head was moved

  `gms_staff` and `gms_worker` may run it.
- **Staff read events under row-level security:**
  - a case's events only when they can see the case, so the exclusion set applies to auditors too
  - events with no case when they hold a valid `auditor` or `dpo` role
  - their own events
- **IP addresses:** only staff events may carry one (`events_source_ip_staff_only`), and only a single address. `NoIpColumnsTest` fails on any other column named or typed like an IP address or a user agent (data-model.md §10).
- **In the application,** `App\Audit\AuditWriter` is the one writer (architecture.md §4.1 rule 3):
  - It refuses to write outside a transaction.
  - It takes `gms_audit` for one statement in its own savepoint, then gives the caller back its role.
  - `App\Audit\AuditEvent` refuses free text in `data`: strings of at most 100 characters, no floats, no nested maps.

The daily anchor and the nightly verify are in "The audit anchor" below. The yearly partition job is in "Yearly audit partitions" below, legal holds in "Legal holds", and retention and deletion certificates in "Retention and deletion". Not yet: data-subject requests.

## Staff lockout and session limits (issue #47)
Migration `2026_12_10_000600_add_staff_lockout_and_session_revocation.php` implements the lockout and session rules of ADR-0023. It adds three columns to `access.staff_users`:
- `failed_sign_ins`
- `locked_at`
- `sessions_valid_after`

Staff cannot change any of them directly. Three `SECURITY DEFINER` functions do:

| Function | Who calls it | What it does |
|---|---|---|
| `access.sign_in_failed(staff_id)` | The sign-in page, for a known account | Counts a failure, and locks the account at `access.sign_in_failure_limit()` (10, Q41). Returns true when that failure locked it |
| `access.sign_in_succeeded()` | The sign-in page, in the person's own RLS context | Resets the count; never unlocks |
| `access.unlock_staff(staff_id)` | An administrator, through `UnlockStaffAccount` | Requires a valid `administrator` assignment and refuses the person themselves |

`sessions_valid_after` moves to `clock_timestamp()`:
- when a role assignment for the person is added, changed or removed
- when the account is locked
- when the account is disabled

**In the application:**
- **`App\Filament\Auth\Login` counts failures.**
  - A wrong password is counted inside Filament's timebox, so the extra work does not reveal which addresses exist.
  - A wrong TOTP or recovery code is counted too.
  - Unknown addresses store nothing.
- **Audit events,** all with the staff IP address:
  - `auth.sign_in_failed` (with the factor)
  - `auth.account_locked`
  - `auth.signed_in`
- **`App\Http\Middleware\AuthenticateStaff`** replaces Filament's `Authenticate`. It ends a session after 15 idle minutes, after 10 hours in all, or once `sessions_valid_after` has passed its start. It audits `auth.session_ended` with the reason and sends the person to the sign-in page.
  - **Why a subclass:** it is Filament's `Authenticate` with the check added, because Laravel moves authentication middleware to the front of the stack.

`tests/Staff/StaffLockoutAndSessionTest.php` covers these rules as `gms_staff`. The rest of #47 follows: step-up, the profile page with the breached-password list (`resources/security/README.md`), and the list of own sessions.

## Step-up (issue #47)
Migration `2026_12_10_000700_create_step_up_grants.php` creates `access.step_up_grants` (ADR-0023; staff-console-map.md C01b). A fresh TOTP code buys one grant:
- one named action
- on one case, or on none
- for 5 minutes
- spent once

| Function | Who calls it | What it does |
|---|---|---|
| `access.record_step_up(action, case_id)` | `GrantStepUp`, after it has checked the code | Inserts a grant for the signed-in person, with times from the clock |
| `access.use_step_up(action, case_id)` | `App\Support\Auth\StepUp::consume()`, inside the sensitive action's transaction | Spends the newest matching grant and returns its id; otherwise fails with `insufficient_privilege`, which the application turns into `StepUpRequired` |

- **Staff rights:** staff read only their own grants and cannot insert, change or delete any.
- **Checking the code:** `App\Support\Auth\TotpVerifier` checks it with the staff panel's own provider, with replay protection on, so a code used to sign in cannot be used again for step-up.
- **A wrong code** counts towards the account lock like a failed sign-in.
- **Audit events,** with the staff IP: `auth.step_up` and `auth.step_up_failed`.
- **Limit:** step-up stops a stolen or unattended session, which has no authenticator app. It does not stop someone who can run SQL as `gms_staff`, who could call `access.record_step_up` directly. Network zones, row-level security and the audit chain cover that case.

`tests/Staff/StepUpTest.php` covers these rules. The dialog itself (C01b) comes with the first screen that needs it.

## Own sessions (issue #47)
Staff see their open sessions at **My sessions** (user menu, `/my-sessions`) and can end any of them except the one they are using (ADR-0023; data-model.md §3.7: "See and end my sessions" reads Valkey, not the database). Nothing here is in PostgreSQL.

- **Where the list lives:** `App\Support\Auth\StaffSessionRegistry` keeps one cache entry per person (`staff-sessions:{staff id}`) in the cache store, Valkey in production. Each entry holds the session's start and last-seen time. It holds no IP address or user agent.
- **What a page sees:** a session is shown by an opaque handle, the SHA-256 of its id. The session id itself never reaches a page.
- **Keeping it current:**
  - a successful sign-in adds the session
  - `AuthenticateStaff` updates its last-seen time on each request, and removes it when the site ends the session (idle, absolute limit, revoked)
  - entries whose session has gone are dropped when the list is read
- **Ending a session:** `App\Actions\Access\EndOwnSession` destroys the session in the session store and writes `auth.session_ended` with reason `ended_by_owner` to the audit chain. It refuses the current session (use sign out) and handles that are not the person's own.
- **Ending all other sessions (issue #753, Q209):** `App\Actions\Access\EndOwnOtherSessions` ends every one of the person's sessions but the current one, and writes one `auth.session_ended` per session that was still open. It runs from "End all other sessions" on My sessions (reason `ended_by_owner`) and by itself after a password change on the profile page (reason `password_changed`).
- **Second-factor changes (issue #761, Q213):** `App\Actions\Access\RecordSecondFactorChange` writes `auth.mfa_set_up`, `auth.mfa_turned_off` or `auth.mfa_recovery_codes_renewed` to the audit chain, then runs `EndOwnOtherSessions` with reason `mfa_changed`. `App\Filament\Auth\StaffAppAuthentication` calls it after each of Filament's three profile actions that went through.

`tests/Staff/MySessionsTest.php` covers these rules.

## The case state machine (issue #62)
Migration `2026_12_10_000800_create_case_state_machine.php` builds the state machine of domain-model.md §1 and data-model.md §6.

- **Columns on `cases.cases`:**
  - `state` and `closure_reason`, with the lists of domain-model §1.2 and §1.4
  - `state_changed_at`, `closed_at` and `primary_case_id` (for merged cases)
  - `transfer_count` and `appeal_count` (at most 1)

  CHECKs tie them together: a closure reason exactly when closed, and a primary case exactly when merged.
- **`cases.transition_rules`:** T2–T22 as rows, one per action and starting state. Each row says who acts (staff with which roles, the citizen, or the system) and what the action needs (a reason code, an office, a closure reason, step-up). Staff and the worker can read it, so the console can offer only the actions that apply.
- **`cases.apply_transition`:** the one place a state changes. It is granted to nobody. Staff call `cases.staff_transition`; the worker calls `cases.system_transition`; the citizen functions will call it when intake lands. In one transaction it:
  1. locks the case
  2. checks the rule and the actor
  3. updates the row
  4. writes one `case.state_changed` audit event, holding the transition, the old and new state, the reason code and the closure reason
- **A trigger** refuses any other change to the state columns or the lead office, even by the owner, and makes every new case start as `registered` (T1).
- **Checked in the database** (domain-model §1.8):
  - the actor can see the case, so the exclusion set and the independent queue hold on every transition; an unseen case reads as "no such case"
  - the actor holds the role now; the independent-queue role acts on senior-official cases only
  - four-eyes on T12 (`cases.resolution_proposals`, approver ≠ proposer)
  - step-up on T12 and T22 (grant actions `case.approve_resolution` and `case.reopen_case`)
  - one appeal; only `redirected` and `not_accepted` closures can be appealed (T16); a withdrawn case is never reopened (T22)
  - the transfer cap (A28): after 2 transfers only a supervisor transfers, once more
  - the appellate officer (T17, T18): no staff scope on the lead office, and not the person who approved the decision
- **Errors** (SQLSTATE): `42501` the actor may not; `55000` not from this state; `22023` a needed value is missing; `P0002` no such case; `23514` four-eyes or one appeal. `App\Actions\Cases\TransitionCase` turns them into exceptions, and a missing step-up into `StepUpRequired`.

Not here yet:
- The clocks (SLA module, #17, Lane 2) and the outbox (messaging, Lane 2). Both will be called from `cases.apply_transition`, in the same transaction.
- The time periods: rating, appeal, no-reply and reopen. A declared shutdown can extend them, so the application checks them against `state_changed_at`.
- Matching a role's scope to the case: Q42.

`tests/Database/CaseStateMachineTest.php` and `tests/Database/TransitionCaseTest.php` cover these rules.

## The receipt credential (issue #64)
Migration `2026_12_10_000900_create_receipt_credential.php` builds ADR-0017 and the citizen path of data-model.md §5.3, for receipts.

- **`identity.receipts`** holds no receipt text:
  - `lookup_hash`: the key manager's HMAC (`receipt-pepper`) of the normalised receipt, with its key version
  - `pin_hash`: Argon2id only (CHECK)
  - the lock state

  `identity.receipt_cases` says which cases a receipt opens. No runtime role can read or change these tables, so staff cannot unlock a receipt.
- **Opening a receipt** (`App\Actions\Intake\OpenReceipt`):
  1. `App\Domain\Intake\ReceiptCode` checks the check character, so a typo never reaches the database.
  2. The site computes the lookup hash with the key manager and calls `citizen.receipt_lookup`, which returns the PIN hash and the lock state.
  3. The site checks the PIN with Argon2id and reports the result to `citizen.receipt_attempt`.
- **Lockout** (in `citizen.receipt_attempt`): 5 failures lock the receipt for 15 minutes; each further lock doubles, up to 24 hours (Q43). A success resets it. While locked, the database refuses even a correct PIN.
- **Unknown receipts** get the same Argon2id work (against a dummy hash), the same answer and the same lockout, counted in the cache by lookup hash (TM-3.2).
- **The proof:**
  - On success, the database returns one proof per case: `HMAC(secret, receipt ‖ case ‖ expiry)`, valid 15 minutes.
  - The secret is in `identity.proof_secrets`, which only `gms_owner` reads, so the citizen site cannot mint a proof.
  - `identity.rotate_proof_secret()`, for the worker, runs monthly and keeps two secrets.
  - HMAC is built from the built-in `sha256()` (`identity.hmac_sha256`), so no extension is needed.
- **`citizen.case_view(case, proof)`** returns the reference, the public stage, a note (`information_needed` or `paused`), the closure reason and the date of the stage. It never returns the internal state, staff or notes. A merged case shows its primary case's stage.
- **`gms_citizen`** may execute the three `citizen.*` functions and nothing else.

Not here yet:
- `citizen.register_case` (T1), which issues receipts
- citizen accounts (phone, Fayda)
- trying the old `receipt-pepper` version during a rotation (threat-model §7.4)

`tests/Unit/ReceiptCodeTest.php` and `tests/Database/ReceiptCredentialTest.php` cover DEV-1 controls 1–4.

## Registering a case: T1 (issue #66)
Migration `2026_12_10_001000_create_case_registration.php` adds the rest of `cases.cases` (data-model.md §3.1), `cases.case_answers` and the citizen's T1.

- **Columns:** notice tag, channel, filed by, identity mode, filer reference, locale, category, questionnaire version, description and its language, incident date, woreda, kebele, map point, urgency, escalation level, flags, SLA policy version and retention class.
  - Directory and configuration ids have no foreign key yet: those tables are Lane 2's.
  - A map point is allowed only on an identified case, and an anonymous case has no filer reference (CHECKs).
- **The reference** is `GMS-<Ethiopian year>-<6 digits>`.
  - `cases.ethiopian_year()` takes the local day (Africa/Addis_Ababa, i18n.md §6.1). Meskerem 1 falls on 11 September, or on 12 September before a Gregorian leap year. It is right for 1901–2099.
  - `cases.reference_counters` keeps one row per year. The row stays locked until the registration commits, so the numbers have no gaps.
- **The notice tag:** 4 random Crockford characters, independent of the receipt and the reference (notifications.md §1.3).
- **`citizen.register_case(submission, lookup_hash, pin_hash)`** does T1 in one transaction:
  1. checks the submission: anonymous (or confidential since #74), a citizen channel, a description with its language, no incident date in the future, no map point
  2. writes the case and its answers
  3. writes the receipt (keyed hash and PIN hash only) and its link to the case
  4. writes the T1 `case.state_changed` audit event, as a citizen with no reference or address

  It returns the reference, the notice tag and a 15-minute proof.
- **`App\Actions\Intake\RegisterCase`** checks the PIN rules (Q43), makes the receipt code and hashes the PIN. The receipt leaves only in the returned `RegisteredCase`, for screen A15: it is never stored, logged or sent to the database in clear.

Not here yet:
- Confidential filing (the vault) and identified filing (citizen accounts) are refused with SQLSTATE `0A000` until they land.
- Assisted and paper intake (C14), evidence, the message thread, the clocks and the outbox come with their own modules.

`tests/Database/RegisterCaseTest.php` covers these rules.

## The citizen's own actions (issue #68)
Migration `2026_12_10_001100_create_citizen_case_actions.php` adds `cases.ratings`, `cases.appeals` and three `citizen.*` functions. Each one needs a valid proof for the case, and changes the state only through `cases.apply_transition`, which writes the audit event.

| Function | Screen | Does |
|---|---|---|
| `citizen.withdraw(case, proof)` | A17 | T19, from any open state. Never appealable |
| `citizen.rate(case, proof, score, comment, language)` | A21 | One rating per case, while it is `resolved` and within the 14-day rating window. Writes `case.rated`. A score above 2 closes the case at once (T15, as the system); 2 or lower returns `true` and unlocks the appeal (Q44) |
| `citizen.lodge_appeal(case, proof, grounds_code, grounds, language)` | A22 | T14 after a Poor rating, within the rating window; or T16 within 30 days of a `redirected` or `not_accepted` closure. Writes the grounds to `cases.appeals` (one per case) |

- **The windows** come from `cases.rating_window()` (14 days, A28) and `cases.appeal_window()` (30 days, A09/Q10), measured from `state_changed_at` and `closed_at`. The SLA module (#17, Lane 2) will extend them over a declared shutdown.
- **Staff read** ratings and appeals under the case's RLS. The appeal decision columns are filled by the appeal review screen.
- **`App\Actions\Citizen\CitizenCaseActions`** wraps the three functions. `App\Actions\Cases\TransitionErrors` maps their SQLSTATEs to the same exceptions as `TransitionCase`.

Not here: `provide_information` (T8), which needs information requests from messaging (Lane 2).

`tests/Database/CitizenCaseActionsTest.php` covers these rules.

## Evidence (issue #70)
Migration `2026_12_10_001200_create_evidence.php` adds `evidence.evidence_items` and `evidence.custody_events` (data-model.md §3.5, ADR-0011).

**What is stored where**
- **The object store** holds only ciphertext, under a random 64-hex-character key, first in `quarantine` and then, once scanned clean, in `evidence`. It is the `App\Ports\EvidenceStore` port. Development and tests use `FilesystemEvidenceStore` under `storage/app/evidence`. Production needs an in-country S3-compatible adapter, which comes with staging; until then the binding refuses to start in production.
- **Each object** is AES-256-GCM with its own data key (`App\Support\Crypto\ObjectCipher`). The data key is wrapped by the key manager's `evidence-kek` and kept in `wrapped_dek`. The object key is the associated data, so an object copied under another key does not decrypt. Destroying `wrapped_dek` destroys the evidence (crypto-shredding, data-model.md §9).
- **The row** holds the type, size and SHA-256 of the plaintext, and the file name P2-encrypted (`FieldCipher`, context `evidence.evidence_items.filename_enc`).

**Functions**

| Function | Role | Does |
|---|---|---|
| `citizen.add_evidence(case, proof, kind, object_key, filename_enc, mime_type, size, sha256, wrapped_dek)` | `gms_citizen` | Needs the case's proof and an open case; at most `evidence.citizen_file_cap()` (3) citizen files per case (Q45). Writes the item as `pending`, custody `uploaded`, audit `evidence.uploaded` (no actor, no IP) |
| `evidence.record_scan(item, clean, …)` | `gms_worker` | Once, on a `pending` item: `clean` or `quarantined`; custody `scanned`; audit `evidence.scanned`. Returns the object key, so the worker can move a clean object out of quarantine. Its arguments changed in #72: see "The evidence scan" |
| `evidence.record_access(item, 'viewed' or 'downloaded', reason, source_ip)` | `gms_staff` | Only a `clean` item on a case the signed-in person can see; anything else is "no such evidence". A download spends `access.use_step_up('evidence.download', case)`. Writes custody (with the grant for a download) and audit `evidence.viewed` or `evidence.downloaded` with the staff IP. Returns what is needed to fetch and decrypt the object. Since #72, a view opens the safe copy |

- **Custody events are append-only:** a trigger refuses UPDATE, DELETE and TRUNCATE, and a CHECK refuses a `downloaded` row without a step-up grant.
- **Staff read** items and custody under the case's RLS. Citizens and the worker read neither table.

**Application side**
- **`App\Actions\Citizen\AddEvidence`:**
  - checks the size (1 byte to 5 MB, A12) and the type from the bytes (`EvidenceType`)
  - opens ZIPs to tell DOCX and XLSX apart, and refuses macro files
  - cleans the file name (no path, control or bidi characters)
  - hashes, encrypts and puts the object in quarantine, then calls `citizen.add_evidence`; if that fails, it deletes the object again
- **`App\Actions\Evidence\ScanEvidence`** (#72) scans the item, records the verdict and moves a clean object. The move is safe to retry.
- **`App\Actions\Evidence\OpenEvidence`** calls `evidence.record_access`, then fetches, decrypts and checks the object against the upload SHA-256 (`EvidenceTampered` if it differs). A missing step-up grant becomes `StepUpRequired('evidence.download')`, which the staff site answers with the step-up dialog (C01b) for the case on screen.

**Not here yet:** resumable (tus) uploads above 5 MB, evidence on messages (`message_id`) and staff-added evidence (paper scans, C14), export and shredding.

`tests/Database/EvidenceTest.php` and `tests/Unit/EvidenceTypeTest.php` cover these rules.

## The evidence scan (issue #72)
Migration `2026_12_10_001300_create_evidence_scan_pipeline.php` builds ADR-0011 steps 3, 4 and 6 for the MVP. Step 5, the full re-rendering of PDF and Office files (CDR), is v1.1.

**The worker's steps** (`App\Actions\Evidence\ScanEvidence`, as `gms_worker`):
1. `evidence.scan_input(item)` gives a `pending` item's object key, wrapped data key, type and SHA-256. Nothing else can read it.
2. The object is decrypted and checked against the upload SHA-256. An object that does not decrypt or does not match is quarantined, with the finding `GMS.Integrity.Undecryptable` or `GMS.Integrity.HashMismatch`: it is not what the filer sent.
3. The `MalwareScanner` port gives the verdict. The production adapter is `ClamdScanner`: clamd's INSTREAM command over `GMS_CLAMD` (`unix:///…` or `tcp://host:port`), with no file written. If there is no verdict (`ScannerUnavailable`: clamd down, timed out or erroring), the item stays pending in quarantine and the scan is retried. Without `GMS_CLAMD`, resolving the port fails closed.
4. A clean JPEG, PNG or WebP gets a **safe copy** through the `MetadataStripper` port. The image is re-encoded, so no EXIF, GPS, XMP or comments survive. The pixel count is checked first (at most 50 million), against decompression bombs. The safe copy is encrypted under its own data key and stored in the evidence area.
5. `evidence.record_scan(item, clean, finding, safe copy…)` records it all. A clean original moves out of quarantine. If recording fails, the safe copy is deleted again.

**The table** gains `scan_finding` and the safe-copy columns (`safe_object_key`, `safe_mime_type`, `safe_size_bytes`, `safe_sha256`, `safe_wrapped_dek`). CHECKs keep them consistent:
- the safe-copy columns are all set or all empty
- a safe copy exists only on a `clean` item
- `metadata_stripped` means there is a safe copy
- a finding exists only on a `quarantined` item

`record_scan` also refuses a clean item with a finding, and a quarantined item without one or with a safe copy.

**Opening** (`evidence.record_access`, ADR-0011: "originals viewable only by download, behind a warning"):
- a **view** opens only the safe copy, without step-up; items without one (PDF, audio, video, Office) cannot be viewed
- a **download** opens the original, spends the step-up grant, and comes back with `isOriginal`, so the staff site shows the warning
- custody and audit record which copy was opened

**Deviation from ADR-0011 (to replace):** the stripper adapter is `GdMetadataStripper` (GD, already in PHP), not libvips. GD does not apply the EXIF orientation before stripping it, so a sideways photo shows sideways in the safe copy. A libvips adapter can replace it behind the same port once the worker image (Lane 2, deploy) carries libvips.

**Not here yet:**
- dispatching the scan from the intake request (a queued job): done in #78, see "The scan job" below
- the staff alert on an infected file (notifications)
- the clamd service in the worker image, and the freshclam private mirror (ADR-0011 follow-ups)

`tests/Database/EvidenceTest.php` and `tests/Unit/EvidenceTypeTest.php` cover these rules. A fake scanner flags a synthetic marker, and a small clamd-like server checks the socket protocol. No real malware sample is in the repository.

## The scan job (issue #78)
Nothing ran `ScanEvidence` until this. Now:

- **`App\Jobs\ScanEvidenceJob`** scans one item on the worker, on the `evidence-scan` queue.
  - **Payload:** the item id only, with no file, file name or case.
  - **Scanner down** (`ScannerUnavailable`): the job is retried with backoff (30 s, 2 min, 10 min, then every 30 min) for a day, and the item stays pending.
  - **Already scanned:** the job does nothing.
  - **Unknown item, or its object is gone:** the job fails at once, for the failed-jobs list.
  - **One job per item at a time** (`ShouldBeUnique`).
- **`AddEvidence`** queues the job once the upload commits (`afterCommit`). If the queue is down, the upload still stands: the error is reported, and the sweep finds the item.
- **The sweep** (`gms:evidence-sweep`, every 15 minutes, on one server; `App\Actions\Evidence\SweepPendingScans`) queues the scan again for items still pending after 15 minutes, up to 500 at a time.
  - It reads them through `evidence.pending_scans(interval, limit)` (migration `2026_12_10_001600_add_evidence_pending_scans.php`), which returns ids only, oldest first, and is for `gms_worker` only.
- **Lane 2 (deploy):** the worker runs `queue:work --queue=evidence-scan` as `gms_worker`, next to clamd. The citizen site only queues.

`tests/Database/EvidenceScanJobTest.php` covers these rules. With the `sync` queue of the test suite, an upload is scanned as soon as it commits; `EvidenceTest` fakes the job and runs the scan itself.

## Confidential filing and unseal (issue #74)
Migration `2026_12_10_001400_create_vault_and_unseal.php` builds the identity vault and the break-glass unseal (domain-model §4.2, data-model §3.2 and §5.4, threat-model §6.4).

**Filing.** `citizen.register_case` takes a fourth argument, the sealed values, for a confidential filing. `App\Actions\Intake\RegisterCase` builds it from a `ConfidentialIdentity`:
- **Name:** the name, and the represented person for a representative filing, sealed by `VaultCipher` under `vault-kek` into `identity.vault_entries`.
- **Contact:** optional; a phone normalised to +251, or an email. Sealed under `contact-kek` into `identity.vault_contacts`.
- **The case:** `identity_mode = 'confidential'` and a random `filer_ref` pointing at the vault entry. The T1 audit event records the mode, never the values.

The function refuses:
- vault material on an anonymous filing
- a confidential filing without a sealed name and wrapped key
- a malformed contact
- a representative filing without the represented person

Identified filing still waits for citizen accounts (`0A000`).

**Nobody reads the vault tables:** RLS is forced and there is no policy. The citizen site can seal, but the key manager will not let it unwrap.

**Unseal** (`App\Actions\Identity\Unseal`, all as `gms_staff` for the signed-in person):

| Function | Who | Does |
|---|---|---|
| `identity.request_unseal(case, reason_code, reason, legal_basis, ip)` | Anyone who can see a confidential case | Opens a request: one open request per case; reason 10–2000 characters. Audit `identity.unseal_requested` |
| `identity.decide_unseal(request, role, approve, ip)` | A supervisor and the DPO | Each holds the role, is not the requester, decides once, and spends a step-up grant (`identity.unseal`) for the case. A rejection ends the request; the second approval makes it `approved`. Audit `identity.unseal_decided` with the role |
| `identity.unseal_read(request, ip)` | The requester only | Once, within 24 hours of the second approval (`identity.unseal_window()`), while they can still see the case. Checks the two approvals again, marks the request `used`, audits `identity.unsealed`, and returns the sealed name and wrapped key. The application unwraps with `vault-kek` and returns an `UnsealedIdentity` to show once |

- **What staff can read:** staff read requests and approvals on cases they can see. The unseal does not change the case's state.
- **The contact:** an unseal does not reveal it (Q46). `identity.notification_contact` comes with the outbox (Lane 2).

**Not here yet:**
- the C12 screen (`no-store`, shown once)
- the reason-code list
- telling the citizen (LQ-12)
- the DPO's monthly report
- the OpenBao policy that keeps `vault-kek` wrap-only on the citizen site

`tests/Database/VaultUnsealTest.php` covers these rules (data model §11, test 6).

## The audit anchor (issue #76)
Migration `2026_12_10_001500_create_audit_anchors.php` implements the anchoring and nightly check of data-model.md §8. The hash chain alone does not stop someone with owner rights from rewriting the whole chain and recomputing every hash; a signed anchor kept outside the database does.

- **`audit.chain_anchors`:** one row per anchor, with `up_to_event_id`, its `hash`, the signed `statement` and its `signature`.
  - append-only: a trigger refuses `UPDATE`, `DELETE` and `TRUNCATE`
  - only the worker writes it, through `audit.record_anchor`; auditors and the DPO read it (D17), other staff see no rows
- **The statement** (`App\Audit\AnchorStatement`) is compact JSON with its keys in a fixed order: `system`, `key`, `key_fingerprint`, `up_to_event_id`, `hash`, `previous_up_to` and `issued_at` (UTC). The signature is over exactly those bytes, which are stored and exported unchanged, so a verifier never rebuilds them. `parse()` refuses any text that is not the canonical form of its own fields.
- **Signing:** the key manager port gains `sign`, `verify` and `publicKey`. The local adapter derives an Ed25519 key per key name from its root key; the anchor key is `audit-anchor`. The production adapter (key manager, Lane 2) keeps the private key out of the application.
- **The daily run** (`gms:audit-anchor`, scheduled at 01:40, `App\Actions\Audit\AnchorAuditChain`):
  1. `audit.anchor_candidate()` gives the chain head and verifies the events since the last anchor. A broken chain is an incident: nothing is anchored, and the command fails.
  2. The statement is signed.
  3. `audit.record_anchor` locks the table and refuses: an event at or before the last anchor (55000, "nothing new"), a hash that is not that event's (XX001), a chain since the last anchor that no longer verifies (XX001), or a statement that does not name the event and hash (22023). It then inserts the anchor and appends an `audit.anchored` event, which the next anchor covers.
  4. The statement, signature and public key are written to `storage/app/private/audit-anchors/anchor-<event id>.json`, the directory the backups take.
- **The nightly check** (`gms:audit-verify`, scheduled at 01:10, `App\Actions\Audit\VerifyAuditChain`) runs `audit.verify()` over the whole chain and `audit.verify_anchors()`, which lists anchors whose event is missing or has another hash. It also checks each anchor's signature and that its statement names its own event and hash (`bad_signature`, `bad_statement`, `statement_mismatch`). It fails on any problem.
- **Checking an export** (`gms:audit-check-export <file>`, `App\Actions\Audit\CheckAnchorExport`): the file's public key must be the key manager's own; the signature must hold; the anchor row and the event must still have the hash it names (`unknown_key`, `bad_signature`, `bad_statement`, `anchor_missing`, `anchor_differs`, `event_differs`).
- **What each layer catches,** tested in `AuditAnchorTest` with triggers off, as an attacker with owner rights could:
  - one altered event: `audit.verify()`
  - the whole chain rewritten with recomputed hashes: the anchors (`hash_mismatch`) and the export (`event_differs`)
  - the chain and the anchors rewritten, without the signing key: the signatures (`bad_signature`) and the export (`anchor_differs`)

Not yet: the e-mailed or printed digest to the DPO (it needs notifications), and the D17 chain-status screen.

## Yearly audit partitions (issue #80)
`audit.events` is partitioned by year, and the audit chain migration made 2026 to 2036. An event in a year without a partition cannot be written. Because an audit event goes in the same transaction as its change, every audited change would then fail. Migration `2026_12_10_001700_create_audit_partition_job.php` adds:

- **`audit.ensure_partitions(years_ahead)`**, for `gms_worker` only, takes 1 to 10 years ahead (22023 otherwise). For each year from this one onward that has no partition, it creates one like the others and records an `audit.partition_created` system event:
  - row-level security forced, with no grant and no policy, so it is read through `audit.events` only
  - the parent's row triggers (the chain and append-only) cloned onto it
  - the statement-level TRUNCATE guard added, since Postgres does not clone it

  A table with the partition's name that is not a partition of `audit.events` is refused (42P07).
- **`audit.has_partition(year)`** and **`audit.partitioned_through()`**: the last year covered from this one onward without a gap, counting real partitions only. `gms_worker` and `gms_staff` may read it, for the health check (Lane 2).
- **`gms:audit-partitions`** (`App\Actions\Audit\EnsureAuditPartitions`) runs monthly on the 1st at 02:10, on one server, and keeps two years ahead. It fails if next year is still not covered, so the alert fires a year early.
- **Rollback** drops the functions but keeps the partitions, which may hold events.

`tests/Database/AuditPartitionTest.php` drops an empty later year inside the test's transaction and checks the job makes it again exactly like the others.

## Legal holds (issue #82, Q47)
Migration `2026_12_10_001800_create_legal_holds.php` adds `audit.legal_holds` (data-model.md §9). A hold stops every retention and deletion step for the cases it covers. The rules below are Q47's working assumption.

- **Scope:**
  - one case (`case`)
  - every case whose lead office is one office (`office`), checked when the deletion job asks
  - all cases (`all`)

  Each hold has a reason code (`litigation`, `investigation`, `regulator`, `audit` or `other`) and a reason of 10 to 2,000 characters. Staff write the reason; the audit event carries only the code.
- **Placing** (`audit.place_legal_hold`, `App\Actions\Audit\LegalHolds::place`):
  - only a DPO
  - a case hold needs a case the DPO can see; an excluded DPO cannot hold it
  - a fresh `legal_hold.place` step-up grant, on the case, or on no case for a wider hold
  - audited as `legal_hold.placed`, with the staff IP
- **Lifting** (`audit.release_legal_hold`, `LegalHolds::release`):
  - a DPO or an auditor, never the person who placed it (`legal_holds_four_eyes`)
  - a fresh `legal_hold.release` step-up grant
  - only once
  - audited as `legal_hold.released`
- **Never deleted.** A trigger refuses `DELETE` and `TRUNCATE`. Its only `UPDATE` is the release, once: all four release columns from empty (`legal_holds_release_whole`). Staff have no insert or update rights; the functions do it.
- **`audit.case_on_hold(case)`** is what the deletion job asks; `gms_worker` and `gms_staff` may run it.
- **Reading:** auditors and the DPO read holds; other staff see none.

`tests/Database/LegalHoldTest.php` covers these rules; 15 of 15 mutations of the migration are caught.

## Retention and deletion (issue #84)
Migration `2026_12_10_001900_create_retention_job.php` implements data-model.md §9 for the case data that exists so far.

- **`config.retention_policies`:** how long a closed case is kept (`keep_for`) and what happens then (`then_do`). It is seeded with Q11's working value: `standard`, 5 years after closure, then `anonymise`. ⚠ needs legal confirmation (LQ-16). A case with no `retention_class` takes the default; the class is written on the case when it is reduced. Deleting the case row as well (`delete`) waits until the tables that point at it can go too.
- **`audit.retention_due(limit)`** (worker only) lists the closed cases past their period that have not been reduced and are not on a legal hold (#82), oldest closure first.
- **`audit.purge_case(case)`** (worker only) checks all of that again under a row lock (55000 otherwise), then:
  1. deletes the vault entry, the vault contacts and the unseal requests with their approvals
  2. **crypto-shreds the evidence:**
     - destroys the data keys, the encrypted file names and the safe copy's columns
     - sets `shredded_at` and adds a `shredded` custody event (reason `retention`)
     - quarantines a still-pending item with the finding `GMS.Retention.Shredded`, so it is never scanned
     - returns the original and safe-copy object keys, with their storage area
  3. deletes the questionnaire answers and the receipt links, and any receipt left with no case
  4. clears the free text of the rating (the score stays) and of the appeal
  5. reduces the case to a **tombstone**: `cases_tombstone_is_empty` keeps the filer pointer, description, incident date, places, map point, notice tag and flags empty from then on. The reference, category, office, state, closure reason and dates stay.
  6. writes a **deletion certificate** (`audit.deletion_certificates`): the reference, the class, the month of closure and the counts of what went, never the content. Its `hash` is the SHA-256 of the `jsonb` text of the other fields. It writes a `retention.case_deleted` audit event carrying that hash.

  Certificates are append-only. Auditors and the DPO read them.
- **A destroyed item is never opened again.** A trigger refuses any `viewed`, `downloaded` or `exported` custody event for it (55000). `evidence_shredded_has_no_keys` stops the keys coming back.
- **`audit.purge_expired_contacts()`** (worker only) deletes the vault contacts of cases closed for 90 days (`audit.contact_retention()`, DPIA §5.1), unless they are on hold. The name stays until the case's own period ends. One `retention.contacts_deleted` event is written per case.
- **`gms:retention`** (`App\Actions\Audit\ApplyRetention`) runs daily at 03:10 on one server. It runs the contacts step, then purges each due case in its own transaction, then deletes the objects from storage.
  - An object that cannot be deleted is reported, and the command fails; with its key destroyed, the object can no longer be read.

Messages, notes, translations and AI suggestions get their own steps in `audit.purge_case` when those tables exist. `tests/Database/RetentionTest.php` covers these rules; 17 of 17 mutations of the migration are caught.

## The directory (issue #86)
Migration `2026_12_10_002000_create_directory.php` builds the `directory` schema of data-model.md §3.6. It is the source for screens D01, D02 and D09 (staff-console-map.md §5).

- **Tables:**
  - geography: `woredas` (urban or rural) and their `kebeles`
  - the org tree: `offices` (a woreda, or none for a regional office), `units`, `positions` and `officials`
    - a position has a `rank` (higher is more senior, for Q35's threshold) and a line manager's position; a trigger refuses cycles (23514)
    - an official holds a position and may be linked to one staff account
  - `referral_destinations`, for "Is this the right place?"

  Each row has a stable `code` and an English canonical name. Names in the other locales come with `config.reference_translations`.
- **Who changes what:**
  - Every staff member and the worker read the directory.
  - The `content_owner` role adds rows, renames them and deactivates them (RLS and column grants). The role must be current and the account active.
  - Codes and parents never change, and nothing is deleted, so a case keeps pointing at what it pointed at. No role on the site has `DELETE`.
  - **Only an administrator** links an official to a staff account, through `directory.link_official`. That link decides whom a case excludes (§5.2), so an administrator may never make or undo a link that involves their own account. One staff account is linked to at most one official.
- **Audit:** every insert writes `directory.created` and every real change `directory.updated`, with only the changed columns. A link writes `directory.official_linked`. Rows the seeder writes are recorded as `system`.
- **The citizen site** reads `citizen.geography()` (active woredas and their active kebeles) and `citizen.referral_destinations()` (active ones), and nothing else from `directory`.
- **Cases:** `cases.woreda_id` and `kebele_id` now have foreign keys. A composite foreign key keeps a case's kebele inside its woreda, and a kebele needs a woreda. A new or changed place must be active (22023); a place deactivated later does not touch the cases already there.
- **`DirectorySeeder`** (called by `DatabaseSeeder`) writes a synthetic directory. It can be run again safely:
  - the nine woredas of A08, each with three synthetic kebeles
  - five synthetic offices, each with a head and an officer
  - five referral destinations whose names and contacts are placeholders (Q48)

  The official list waits on Q06.

Not yet:
- foreign keys from offices to cases, staff scopes and legal holds
- recomputing exclusions when the org tree or a link changes (§5.2)
- the Filament resources D01, D02 and D09, which come with the admin panel (#47)
- translated names

`tests/Database/DirectoryTest.php` covers these rules; 27 of 27 mutations of the migration are caught.

## UI translations (issue #92)
Migration `2026_12_10_002100_create_ui_translations.php` holds the translators' work on UI strings (i18n.md §4; data-model.md §3.6). It is the database side of screen D14. Human translators only: there is no column or code path for any other source of text.

- **Tables:**
  - `config.ui_source_strings`: the English text of each key in `lang/en.json`
    - `php artisan gms:translations:sync` copies it on the worker at each release
    - a key that leaves the file is retired, never deleted, so its translations and their history stay
    - each sync that changes something writes `translation.source_synced` (system), with the changed keys
  - `config.ui_translations`: one string per key and locale (`har`, `om`, `am`; English is the source). Each string records the English text it was made from.
  - `config.ui_translation_revisions`: append-only; one row per edit and per approval
- **Edit** (`config.edit_ui_translation`):
  - only a translator or language reviewer whose role is scoped to that locale; the role must be current and the account active
  - every edit is a draft, and an approved string whose text changes goes back to draft
  - the text keeps exactly the `:name` placeholders of the English text (case counts) and its number of plural forms (`|`)
  - saving the same text against the same English changes nothing, whoever saves it
  - writes a revision and `translation.edited`
- **Approve** (`config.approve_ui_translation`):
  - only a language reviewer for that locale, and **never for a string they saved** (domain-model.md §7). The table holds the same rule in a CHECK.
  - not a draft made from older English: saving it again checks it against the new English first. Not a retired key.
  - writes a revision and `translation.approved`
- **Nobody writes the tables directly.** Staff and the worker read them; the citizen site does not.
- **To a release:** `php artisan gms:translations:export [har|om|am …]` writes the approved strings into `lang/{locale}.json` for a person to commit in a pull request (i18n §4.3).
  - The file keeps exactly the keys of `lang/en.json`, in the same order.
  - A key with no approved string keeps what the file had, or stays empty and falls back.
  - An approved string whose English changed since is still written, and listed for the reviewers to check again. Working rule: a key never changes meaning (i18n §3.2), so an older approved wording is better than a fallback.
  - Nothing reads these tables at request time; the site serves the files.

Not yet (3.4b): import and export of the translator kit (xlsx, csv, json, XLIFF 1.2), plural fields in the kit, the glossary, coverage, and screen D14 in the staff panel.

`tests/Database/UiTranslationTest.php` covers these rules; 27 of 29 mutations of the migration are caught, and the other two change nothing (the locale scope is already tied to its locale by a CHECK; placeholder names keep their case either way). `tests/Architecture/HumanTranslatorsOnlyTest.php` fails if any file in `app/`, `config/`, `database/` or `routes/` names a machine-translation provider.

## The translator kit (issue #94)
Translators can work outside the staff site in a kit file per locale (i18n.md §4.2), in XLIFF 1.2 (the Gate D layout), xlsx, csv or flat json.

- **Export** (`ExportTranslationKit`; `php artisan gms:translations:kit {har|om|am} --format=xliff|xlsx|csv|json --out=…`):
  - one unit per live key, and one per plural form: `key#one` and `key#other` for plain two-form English, `key#1`, `key#2` … for English with Laravel ranges. Translators never edit pipes.
  - for each unit:
    - the English
    - the Amharic reference (Harari kits only): the approved Amharic string, or else `lang/am.json`
    - the current text: the saved string of any state, or else the released file
    - the state, as XLIFF target states in every format: `new`, `translated` (released, not yet through the tool), `needs-review-translation` (a draft, or English changed since) and `final`
    - a note when the English changed
  - csv and xlsx cells that start with `=`, `+`, `-`, `@`, a tab or a carriage return get a leading apostrophe (asvs-mapping.md V5); the import takes it off again.
- **Import** (`ImportTranslationKit`, for screen D14):
  - only a translator or language reviewer for the locale; otherwise nothing is read into the database
  - every string goes through `config.edit_ui_translation`, so it lands as a **draft** with its revision and audit event, and a second person approves it
  - per key:
    - skipped: left out, or every form empty
    - unknown: not a live key or form
    - unchanged: the same as the current text
    - rejected, with a reason: `plural_incomplete`, `placeholders` (§3.3), `script` (no Ethiopic letter for `har`/`am`, no Latin letter for `om`), `refused` by the database
    - saved, with warnings: `mixed_script`, `length` (over 1.5× the English)
  - each import is recorded in `config.translation_imports` (migration `2026_12_10_002200`) through `config.record_translation_import`, with `translation.imported`. The report holds key names and reason codes only.
- **File safety:** 5 MB at most; an xlsx may unpack to 50 MB at most; XLIFF with a DOCTYPE or entity declaration is refused, and nothing is fetched while parsing; files that are not UTF-8 are refused.

Not yet: the glossary and its term check, screen IDs and context notes in the kit, coverage, screen D14, and the mobile app's message files (i18n §5).

`tests/Unit/Translation/` covers the file formats, plural forms and checks; `tests/Database/TranslationKitTest.php` covers export, import and the record. 10 of 11 mutations of the migration are caught; the other (dropping the `saved` type check) is refused anyway, by `jsonb_array_length`, with the same SQLSTATE.

## The glossary (issue #98)
Agreed terms come first (i18n.md §4.1 rule 4). Migration `2026_12_10_002300_create_glossary.php`:

- **`config.glossary_entries`:** an English term ("receipt", "grievance", an office name) and notes on its use.
  - Any translator or language reviewer, for any locale, adds one (`config.add_glossary_entry`) and changes its notes or active flag (`config.update_glossary_entry`).
  - The English is fixed once written, and unique regardless of case, so a term never changes meaning under its translations. Nothing is deleted.
- **`config.glossary_terms`:** one term per entry and locale, under the same rules as UI strings (#92):
  - a translator or language reviewer for the locale drafts it (`config.edit_glossary_term`), and every change is a draft
  - a **different** language reviewer for the locale approves it (`config.approve_glossary_term`); the table holds the same rule in a CHECK
  - an inactive entry takes no new terms
- **What counts:** only approved terms of active entries (`config.approved_glossary`).
  - The kit export names them in each unit's note ("Glossary: receipt → …").
  - The kit import warns with `glossary` when a saved string's English uses a term and the translation does not contain it. English terms match as whole words, case aside.
- **Audit:** `glossary.entry_added`, `glossary.entry_updated` (changed fields only), `glossary.term_edited` (old and new term) and `glossary.term_approved`. Staff and the worker read; nobody writes the tables directly.

`tests/Database/GlossaryTest.php` and `tests/Unit/Translation/GlossaryTest.php` cover these rules; 19 of 19 mutations of the migration are caught.

## Reference-data translations (issue #100)
Migration `2026_12_10_002400_create_reference_translations.php` adds `config.reference_translations`: one table for the translated fields of reference data (data-model.md §3.6). The English stays on its own row; this table holds `har`, `om` and `am`.

- **What can be translated:** an allow-list of table and field pairs (`config.reference_fields()`, also held in a CHECK):
  - woreda, kebele, office and unit names
  - position titles
  - referral destination names and hours; contacts stay as they are

  Categories, holidays and reason codes join the list as their tables land. Table and column names reach the dynamic lookup only from the allow-list.
- **Rules:** the same as UI strings (#92):
  - a translator or language reviewer for the locale drafts (`config.edit_reference_translation`), and every change is a draft
  - a **different** language reviewer for the locale approves (`config.approve_reference_translation`); the table holds the second-person rule in a CHECK
  - each translation records the English it was made from, and a draft of English that has changed since cannot be approved until it is saved again
  - audit events: `translation.reference_edited` and `translation.reference_approved`
- **The citizen site:** `citizen.geography(locales)` and `citizen.referral_destinations(locales)` take the translated part of the locale's fallback chain (`CitizenDirectory` passes `Locales::fallbackChain()`).
  - Each name comes in the first locale with an approved translation of the **current** English, else in English, with a `…_lang` column saying which.
  - So a renamed office shows its new English name until its translations are checked again, and the page can set `lang` on a name that fell back.
  - Without an argument they answer in English, as before.

`tests/Database/ReferenceTranslationTest.php` covers these rules; 17 of 18 mutations of the migration are caught. The other drops a `REVOKE … FROM PUBLIC` that the schema's default privileges already make (`2026_12_10_000100`).

## SLA policies, holidays and shutdowns (issue #121)
Migration `2026_12_10_002500_create_sla_calendar.php` adds the first part of the `sla` schema (data-model.md §3.3; sla-escalation.md §1, §2.4, §6, §7).

- **Policies:** `sla.sla_policies` (one per category and priority; a NULL category is the region's default) and `sla.sla_policy_versions`.
  - The region's defaults for standard and urgent cases are seeded from SLA design §1 (A09, A28).
  - A version is never changed or deleted, not even by the owner (a trigger). An administrator publishes a new one with `sla.publish_policy_version(category, priority, numbers)`; numbers not given are copied from the version in force. Audit event: `sla.policy_published`.
  - `sla.policy_version_for(category, urgent)` gives a new case the latest version of its category's policy, or of the region's default.
- **Holidays:** `sla.holidays`. A fixed holiday is an Ethiopian month and day (not Pagume); a movable one is a Gregorian date.
  - A content owner enters one (`sla.enter_holiday`); a **different** content owner confirms it (`sla.confirm_holiday`, and a CHECK). Only confirmed rows count.
  - Past dates are read-only: a movable holiday is entered, moved, confirmed or removed only for today or later. A moon-sighting correction (`sla.move_holiday`) needs a second person again.
  - A fixed holiday counts every year from the day it was confirmed until the day it was removed (`sla.remove_holiday`).
  - `sla.holiday_dates(from, to)` lists the local dates, at most 1100 days at a time; `App\Actions\Sla\HolidayDates` passes them to the deadline calculator. `sla.gregorian_of()` converts Ethiopian dates through the Julian day number and agrees with the PHP calendar.
  - Audit events: `sla.holiday_entered`, `sla.holiday_confirmed`, `sla.holiday_moved` and `sla.holiday_removed`.
- **Shutdowns:** `sla.shutdown_declarations`. Declared and ended by the Grievance Office head (role `grievance_office_head`) or a deputy they name (role `shutdown_deputy`), each with a fresh step-up (`sla.shutdown_declare`, `sla.shutdown_end`).
  - The start and the end may be backdated up to 72 hours and never lie in the future (CHECKs); a backdated start is marked `backdated`. One declaration is open at a time.
  - Audit events: `sla.shutdown_declared` and `sla.shutdown_ended`. Editing a declaration, and the clock pauses it causes, come with the clocks.
- Staff and the worker read all four tables; nobody writes them directly.

`tests/Database/SlaCalendarTest.php` covers these rules; 31 of 32 mutations of the migration are caught. The other drops the "confirmed" filter for fixed holidays, which the confirmation-date filter already holds.

## Case clocks (issue #123)
Migration `2026_12_10_002600_create_sla_clocks.php` adds `sla.case_clocks` and `sla.clock_pauses` (data-model.md §3.3; domain-model.md §1.6; sla-escalation.md §2).

- **Which clocks run** follows the case's state, through an `AFTER INSERT OR UPDATE OF state, transfer_count` trigger on `cases.cases`. Nothing else starts or stops a clock.

  | Clock | Runs in | Unit |
  |---|---|---|
  | `resolution` | `registered` … `pending_approval`; a new run (generation) after T17 or a reopen (Q49) | calendar days |
  | `first_response` | `assigned`; a new run at each transfer | working days |
  | `rating_window` | `resolved` | calendar days |
  | `appeal` | `appeal` | calendar days |

  A transfer never restarts the resolution clock. A clock stops when its state is left, and `met_original` is set then: stopped by `original_due_at`.
- **Pauses** (`sla.clock_pauses`):
  - the resolution clock pauses in `awaiting_citizen` and `on_hold`
  - every running clock pauses during a declared shutdown, from its start (even if backdated) to its end; a clock that starts during a shutdown starts paused
  - a stop closes any open pause first
  - overlapping pauses count once (`range_agg`)
- **Deadlines:** `sla.deadline(started, working, days, paused)` follows the same rules as `App\Domain\Sla\DeadlineCalculator`. A test compares the two on 150 random clocks with pauses and holidays.
  - `original_due_at` includes pauses but no extensions; `due_at` also adds `extension_days`, which the next slice sets.
  - Both are recomputed when a pause ends, and for running first-response clocks when a holiday changes. They never move earlier.
- **Policy:** a case gets `sla.policy_version_for(category, is_urgent)` when it is registered and keeps it (a trigger refuses a change).
- **Guards:** a stopped clock never changes, a running clock only moves later, and clocks are never deleted. A case's deletion (#84) tombstones the case row, so its clocks stay; they hold no personal data.
- **Reads:** staff see the clocks and pauses of the cases they can see (the policy runs through `cases.cases` and its RLS); the worker reads all. Nobody writes directly.
- **Not yet:** the acknowledgement clock for paper intake, the no-reply and reopen periods, and changing the urgent flag after registration come with the features that need them.

`tests/Database/SlaClocksTest.php` covers these rules and SLA design §9 rules 2, 3, 4, 5, 10 and 11; 25 of 25 mutations of the migration are caught.

## Interim replies and extensions (issue #125)
Migration `2026_12_10_002700_create_sla_extensions.php` adds `sla.interim_replies` and `sla.extensions` (sla-escalation.md §1.3, §3; FM-035; data-model.md §3.3). The resolution clock only, in the MVP.

- **Interim reply first:** `sla.send_interim_reply(case, reason_code, explanation, language, new_due_date)`.
  - Who: a case officer, a supervisor, or the independent-queue handler on senior-official cases, who can see the case.
  - What: a reason code (`waiting_other_office`, `field_visit_needed`, `complex_matter`, `legal_advice_needed`, `high_volume`), a public explanation in the case language, and a new date 1 to `extension_max_days` days after the current deadline.
  - One reply waits for approval at a time. Audit event: `sla.interim_reply_sent`, without the explanation.
- **Approval:** `sla.approve_extension(reply)`, never by the officer who sent the reply.
  - Extension 1: a supervisor.
  - Extensions 2 to `extension_max_count`: the office head (or the Grievance Office head), with step-up `sla.extension_approve`.
  - Beyond that: only the Grievance Office head (level `l3`), with step-up.
  - Audit event: `sla.extension_approved`.
- **At the database** (data-model.md §11 item 12): `interim_reply_id` is NOT NULL and UNIQUE; a CHECK ties level 1 to `supervisor`; and a trigger refuses, whoever inserts:
  - a sequence beyond the policy's maximum unless `l3`
  - more days than `extension_max_days`
  - a stopped clock
  - the reply's own sender as approver
- **The clock:** an extension raises `extension_days` and moves `due_at` to the reply's date. `original_due_at` and `met_original` never move. Reports count "met the original deadline" (`met_original`) and "met the extended deadline" (`stopped_at <= due_at`) apart. If a pause has already moved the deadline past the reply's date, approval is refused.
- **Never changed:** replies and extensions are never changed or deleted. The one exception is the explanation, which is cleared when the case is tombstoned (#84).
- **Reads:** staff see the replies and extensions of the cases they can see; the worker reads all.

`tests/Database/SlaExtensionsTest.php` covers these rules and SLA design §9 rules 6 and 7. 26 of 27 mutations of the migration are caught; the other removes the function's own-reply check, which the trigger repeats.


## The escalation ladder (issue #127)
Migration `2026_12_10_002800_create_sla_escalation.php` adds `sla.escalation_events`, `sla.escalation_alerts` and `sla.escalation_skips` (sla-escalation.md §5; FM-039; data-model.md §3.3). Escalation never changes the state or a deadline.

- **The run:** `php artisan gms:sla-escalate`, every 15 minutes on the worker, as `gms_worker`. It calls `sla.escalate(case)` for each case from `sla.cases_to_escalate()` (a running resolution clock, or a raised level), each in its own transaction. The worker can call nothing else here; staff can call neither.
- **The level a case should be at**, from its running clocks:

  | Level | When (any of) | Reason |
  |---|---|---|
  | L0 | 50 % of the resolution time used: a reminder, once per clock run | `half_time` |
  | L1 | the policy's `at_risk_pct` used; the first-response clock breached | `at_risk`, `first_response_breach` |
  | L2 | the resolution clock breached with an interim reply sent | `breach_with_reply` |
  | L3 | breached without an interim reply; more than 7 days late; any breach on an urgent case; the transfer cap reached | `breach_without_reply`, `breach_over_7_days`, `urgent_breach`, `transfer_cap` |

  - **"Used"** is the time since the start, less paused time, over the time the clock allows with no pauses plus its extensions, as `App\Domain\Sla\SlaHealth`.
  - **A breach** is now past the deadline the clock would have if its open pauses ended now, so a case waiting on the citizen is not breached.
- **Only up:** the level only goes up. It returns to L0 (reason `left_breach`, nobody alerted) once the case is in no breach and should be lower, for example after an approved extension or when the case is closed.
- **Who is alerted** (role assignments in force, active staff; Q50):

  | Case | L0 | L1 | L2 | L3 |
  |---|---|---|---|---|
  | Routed | case officers of the lead office | supervisors of the lead office | office heads of the lead office | Grievance Office head |
  | Not yet routed (`registered`, `triage`) | triage officers | regional supervisors | Grievance Office head | Grievance Office head |
  | Senior official | independent-queue handlers | queue supervisors | queue supervisors | Grievance Office head |

- **Exclusions first** (rule 8): a person in the case's exclusion set is never alerted, and is recorded in `sla.escalation_skips`. When nobody is left at a level, the alert goes to the next level up. When nobody is left at L3, the step is still recorded, with no alert.
- **Rows never change.** Audit events: `sla.escalated` (levels, trigger, reason, the number alerted and skipped, never who) and `sla.escalation_reset`.
- **Reads:** staff see the steps and alerts of the cases they can see; the worker reads steps and alerts. The skips are read only by an auditor or the DPO, under `app.purpose = 'audit_review'`, and never by the skipped person.
- **Not yet:** the on-hold review date and the unanswered information request (L1), and "L1 open for 3 working days with no action" (L2). These need messages, notes and tasks (M5). Manual escalation and configurable ladders (screen D06) also come later.

`tests/Database/SlaEscalationTest.php` covers these rules and SLA design §9 rule 8.
44 of 45 mutations of the migration are caught. The other removes the explicit `REVOKE … FROM PUBLIC` on `sla.escalate_at`, which no role has anyway; a test checks that no runtime role can call the internal functions.

## The citizen's expected decision date (issue #129)
Migration `2026_12_10_002900_add_expected_date_to_case_view.php` adds `expected_by` to `citizen.case_view` (sla-escalation.md §8; screen A17). The API returns it as `expected_by` on `GET /api/v1/cases/{caseId}`.

- **What it is:** the local date (Africa/Addis_Ababa, Gregorian) of the running resolution clock's deadline, with pauses and approved extensions. The client shows it in the citizen's calendar.
- **An open pause** counts as if it ended now, so the date never shows as passed while the case waits on the citizen or a shutdown lasts.
- **A merged case** shows its primary case's date.
- **NULL** when no resolution clock runs: once a decision is made, during an appeal, and when closed.
- The citizen still never sees SLA health, escalation levels, who was alerted, or a deadline as a time. The reasons a date moved belong in the case timeline, which comes with messages (M5).

`tests/Database/SlaExpectedDateTest.php` covers these rules. 4 of 5 mutations of the migration are caught. The other casts the deadline to a date without the local time zone, which gives the same day, because every deadline ends at 23:59:59 local time (20:59:59 UTC).

## The case's own policy numbers (issue #131)
Migration `2026_12_10_003000_use_case_policy_numbers.php` makes three numbers come from the SLA policy version the case was registered with (A28; sla-escalation.md §2.4, rule 10). Before this, they were constants:

| Number | Function | Used by |
|---|---|---|
| Transfer cap | `cases.transfer_cap(case)` | T6 in `cases.apply_transition`; the escalation ladder |
| Rating window | `cases.rating_window(case)` | `citizen.rate`; `citizen.lodge_appeal` after a decision |
| Appeal window | `cases.appeal_window(case)` | `citizen.lodge_appeal` after a redirected or not-accepted closure |

- A new policy version never alters a case already filed.
- An urgent case gets the urgent policy's appeal window, which is 10 days in the seeded policy.
- The old constants (`cases.transfer_cap()`, `cases.rating_window()`, `cases.appeal_window()`) stay as the fallback for a case with no version.
- The migration replaces the four calling functions with the one change; `down()` puts their earlier bodies back.
- No runtime role calls the new functions directly.

`tests/Database/SlaCasePolicyTest.php` and a new test in `CaseStateMachineTest.php` cover these rules. 13 of 13 mutations of the migration are caught.

## Case threads and messages (issue #133)
Migration `2026_12_10_003100_create_messaging_threads.php` adds `messaging.threads` and `messaging.messages` (domain-model.md §3.3, M5; data-model.md §3.4; screens A18, C05b).

- **One public thread per case**, made with its first message. It survives closure (FM-054). A merged case keeps its own thread, so each filer sees only their own messages.
- **Append-only:**
  - a message is never changed or deleted;
  - `read_at` (when the other side first read it) is set once;
  - the body and its language are cleared when the case is tombstoned (#84), and at no other time.
- **The citizen**, with the proof of the case:
  - `citizen.post_message(case, proof, body, language)`: while the case is open, and for the policy's `reopen_days` after it closed; at most 20 citizen messages per case per local day (Q51).
  - `citizen.case_messages(case, proof)`: the thread, oldest first. Staff are shown by role (`author_role`), never by name or id. Reading marks the staff messages read.
- **Staff:**
  - `messaging.post_message(case, body, language, source_ip)`: a case officer, a supervisor or the independent-queue handler who can see the case.
  - `messaging.mark_read(case)` marks the citizen's messages read.
  - Staff read threads and messages of the cases they can see (RLS). Nobody writes to the tables directly.
- **Texts:** 1 to 4,000 characters after trimming, with their language (`har`, `om`, `am`, `en` or `und`).
- **Audit:** `message.posted`, with the author kind and, for staff, the source address. Never the text.
- **Later slices:** the notification outbox (the generic notice for a staff message), information requests (T7/T8), attachments, and the `/api/v1` endpoints.

`tests/Database/MessagingThreadsTest.php` covers these rules. 29 of 29 mutations of the migration are caught.

## Information requests (issue #137)
Migration `2026_12_10_003200_create_information_requests.php` adds `messaging.information_requests` (domain-model.md §1.3 T7 and T8, M5; data-model.md §3.4; screens A19, C05b).

- **One request per T7.** Its question is a staff message in the case thread (`message_id`), so the citizen reads it there, and the tombstone clears it with the rest of the thread. At most one request is open per case.
- **T7 needs its question.** Staff ask through `messaging.request_information(case, question, language, source_ip)`, as a case officer, or as the independent-queue handler on a senior-official case. `cases.staff_transition` now refuses `request_information` (22023); its other actions are unchanged.
- **The citizen answers** with `citizen.provide_information(case, proof, answer, language)`:
  - the answer is a message in the thread (`answer_message_id`);
  - T8 resumes the case and its resolution clock;
  - the answer is not held to the daily message cap (there is one per request).
- `citizen.open_information_request(case, proof)` says which message asks, while the request is open.
- An ordinary message does not answer the request (Q52).
- **Ending.** Leaving `awaiting_citizen` any other way ends the open request:
  - staff taking the case back (T8 `cancel_request`): `cancelled`;
  - withdrawal, merger or no response (T19, T21, T20): `case_closed`.
- **Never deleted.** A request changes only to count reminders (`reminders_sent` up by one, each with `last_reminder_at`) and to end once. Nothing changes after it ends.
- Staff read the requests of the cases they can see (RLS). Nobody writes to the table directly.
- **Later slices:** reminders on day 5 and day 10 and the T20 no-reply checks come with the outbox, and the `/api/v1` endpoints come separately.

`tests/Database/InformationRequestsTest.php` covers these rules, and the walk in `CaseStateMachineTest.php` now asks its question through `messaging.request_information`. Of 34 mutations of the migration, 30 are caught. The 4 that survive are equivalent, because the state machine refuses the same requests on its own: the two role checks, the state check on an answer, and the end trigger's `OLD.state` condition.

## The notification outbox (issue #141)
Migration `2026_12_10_003300_create_notification_outbox.php` adds `messaging.notice_preferences` and `messaging.notification_outbox` (notifications.md §1, §3, §4, §7; data-model.md §3.4; screen A26).

- **The citizen's choices**, one row per case. No row means no external notice: every channel is off until chosen.
  - `citizen.set_notice_preferences(case, proof, channels, discreet)` takes `sms`, `email` and `push`.
  - SMS and email need a sealed contact for that channel (`identity.vault_contacts`).
  - Until the citizen chooses, `discreet` stays NULL: discreet mode is on while the case is `sensitive` or `sea_sh`, read when each notice is queued. A NULL argument keeps the last choice.
  - Each change writes `notice.preferences_changed` with the channels, the mode and whether it is the default, never a contact.
  - `citizen.notice_preferences(case, proof)` returns the choices and the channels the case can use.
- **The outbox:** one row per notice and channel, written in the same transaction as its cause. A rolled-back change sends nothing.
  - Each row holds the template (`citizen.notice.generic`, or `citizen.notice.discreet` in discreet mode), the case locale (Amharic without one), the events it covers and `available_at`.
  - It holds no text and no contact: the sender renders the notice and resolves the contact when it sends.
- **Which events:**
  - T3, T4, T6 (a transfer), T7, T9, T10, T12, T14, T16, T17, T18, T20, T21, T22, and a staff message.
  - T8 only when the officer cancels; the citizen's own answer sends nothing.
  - Nothing for T2, T5 (no stage change), T11, T13, T15 or T19.
  - Nothing for a tombstoned case.
- **Coalescing:**
  - One notice per case and channel within 15 minutes; later events join it, as they join a notice still waiting to go.
  - At most 3 a local day (cancelled ones aside); the next waits for 07:00 the next day.
  - No SMS between 21:00 and 07:00 local (`messaging.notice_time`); it waits for 07:00.
- **Cancelling:** turning a channel off cancels its queued notices. Switching discreet mode on, or a case becoming `sensitive` or `sea_sh` while discreet is the default, cancels the queued generic ones; later notices are discreet.
- **Claiming:** a notice moves from `queued` to `sending` only while its channel is still chosen and its form matches discreet mode now (`messaging.notice_allowed`).
- **Never deleted:** a notice only gains events, and its status moves `queued` → `sending` → `sent` or `failed`, `sending` → `queued` for a retry, or `queued` → `cancelled`.
- No runtime role reads or writes the tables, or calls `messaging.queue_notice`.
- The default that follows the case, the sensitivity cancel and the claim check came from a parallel draft of this issue (PR #142).
- **Later slices:** the sender and delivery attempts, templates and the linter, devices, the reminders on day 5 and day 10 of an information request, interim-reply and extension notices, and the API for A26.

`tests/Database/NotificationOutboxTest.php` covers these rules. Of 72 mutations of the migration, 71 are caught. The survivor is equivalent: every real move into `assigned` other than T3 is a transfer or T17.

## The notice sender (issue #146)
Migration `2026_12_10_003400_create_notice_sender.php` adds the database side of sending notices (notifications.md §7; data-model.md §5.4; threat model §6.7). Only `gms_worker` may call its functions, and it reads no table directly.

- **Claiming:** `messaging.claim_notices(limit, channels)` (1 to 500) moves due notices on those channels from `queued` to `sending`, oldest first, and skips rows another worker holds. Each channel has its own sender.
  - It returns what the sender needs: the id (the provider's client reference), the channel, template, locale, notice tag and the tries so far.
  - A claim older than 15 minutes is taken again (`claimed_at`).
  - Due notices that are no longer allowed (channel off, wrong form for discreet mode), or whose case is tombstoned, are cancelled.
- **The contact path:** `identity.notification_contact(outbox_id)` is the only routine read of the vault.
  - It returns the sealed contact only for a notice that is `sending` and still allowed, on a channel the case has a contact for.
  - Each read writes `contact.resolved` (the channel, no value) and a row in `messaging.contact_reads`.
  - Past 600 reads in an hour it refuses with 53400, so a looping sender stops (Q53).
- **Tries:** `messaging.record_attempt(outbox_id, provider, accepted, provider_message_id, error_code)` writes `messaging.delivery_attempts`: no text, no contact.
  - Accepted: `sent`.
  - Failed: back to `queued` after 5 minutes, doubling each try (`messaging.retry_time`), with SMS kept out of 21:00–07:00. It becomes `failed` once the next try would fall more than 24 hours after the notice was made.
- The outbox guard now lets `available_at` grow, but only for such a retry.
- Attempts and contact reads are never changed and may be removed only after 90 days.
- **Later slices:** the PHP sender and its gateway ports, rendering, delivery reports, the fallback SMS aggregator after 3 failures, the 90-day deletion job and the shutdown hold.

`tests/Database/NoticeSenderTest.php` covers these rules. Of 36 mutations of the migration, 35 are caught. The survivor is equivalent: for a notice that is not being sent, the outbox guard refuses the status change anyway.

## Information request reminders and T20 (issue #150)
Migration `2026_12_10_003500_create_information_reminders.php` adds the two time rules of an information request (sla-escalation.md §1, §7; domain model T20; A28).

- **Reminders:** `messaging.send_information_reminders()`, for `gms_worker` only, is run every hour by `gms:information-reminders` (`App\Actions\Messaging\SendInformationReminders`).
  - It reminds an open request on day 5 and again on day 10, never a third time, and never twice within a day.
  - Each reminder queues a `reminder` notice in the outbox (it joins a queued one) and writes `information_request.reminded` with the reminder's number.
  - A case with no channel gets no notice, but the reminder is still counted, so T20 does not wait for it.
- **Closing with no response (T20):** `cases.staff_transition` now refuses `close_no_response` with 55000 until `messaging.no_reply_due` holds:
  - the case has an open request;
  - its no-reply period has passed: 14 days with a chosen channel, 28 without, from the case's own policy version (`no_reply_days_with_channel`, `no_reply_days_without_channel`; 14 and 28 when the case has none);
  - and, with a channel, both reminders have gone.
  - A case the staff member cannot see is still answered as not found (P0002), never as "not yet".
- **Shutdowns:** `sla.shutdown_time(from, to)` is the time of declared shutdowns in a window, overlaps counted once and an open shutdown counted up to `to`. Both the reminder days and the no-reply period move on by it (§7.3).
- Closing a case ends its open requests (#137), so a tombstoned case never has one.
- **Later slices:** escalation of a request unanswered after the second reminder (§5.1, L1), and the reminder's own template.

`tests/Database/InformationRemindersTest.php` covers these rules. Of 29 mutations of the migration, 27 are caught. The two survivors are equivalent: they drop a `REVOKE ... FROM PUBLIC` that the schema's default privileges already apply.

## Escalating an unanswered information request (issue #152)
Migration `2026_12_10_003600_escalate_unanswered_requests.php` adds the information-request trigger of the L1 row (sla-escalation.md §5.1) to `sla.wanted_escalation`, as replaced in 003000.

- A case whose open request is still unanswered one day after the second reminder wants L1: the officer's supervisor is alerted. The trigger is `information_request` and the reason `information_unanswered` (Q54).
- It ranks after the breaches and the transfer cap, so a higher level stays.
- It is not a breach: once the request ends, the existing reset returns the case to L0.
- `sla.escalation_events` accepts the new trigger and reason. Rolling back fails while such events exist, as events are never changed or removed.

`tests/Database/SlaEscalationTest.php` covers it. Of 7 mutations of the migration, 6 are caught. The survivor is equivalent: it widens the trigger list, but the reason check already ties each reason to one trigger.

## On hold, with its review date (issue #154)
Migration `2026_12_10_003700_create_case_holds.php` builds T9 as the domain model describes it (S6, T9, T10; sla-escalation.md §1, §5.1).

- **`cases.holds`:** one per T9, at most one open per case. It holds:
  - the reason code, `court_case` or `statutory_process`;
  - the public reason, as a staff message in the case thread, so the citizen reads it there;
  - the review date, at most 30 days after the hold was placed;
  - who placed it and when.

  It is never deleted, and it is changed only once, to end it.
- **`cases.put_on_hold(case, reason_code, public_reason, language, review_on, source_ip)`:** T9 for a supervisor or the queue handler, as the transition rules say. The review date is after today and at most 30 days ahead. `cases.staff_transition` refuses `put_on_hold` without these details (22023).
- **Ending:** leaving `on_hold` ends the hold: `resumed` back to investigation (T10), `case_closed` otherwise.
- **Escalation:** `sla.wanted_escalation`, as replaced in 003600, raises a case to L1 when its open hold's review date is passed by 3 working days (`sla.add_working_days`). The trigger is `on_hold_review` and the reason `hold_review_overdue`. It is not a breach: once the case leaves `on_hold`, it returns to L0.
- Staff who see the case can read its holds.
- **Later slices:** moving the review date, the officer's reminder on the review date (L0), the "On hold, review due" queue, and the citizen notice of T9.

`tests/Database/CaseHoldsTest.php` and `tests/Database/SlaEscalationTest.php` cover these rules. Of 27 mutations of the migration, 25 are caught. The two survivors are equivalent, because `cases.apply_transition` already checks them: letting a case officer through the function's own role check, and reading the case without `sla.visible_case`.

## L1 with no action (issue #156)
Migration `2026_12_10_003800_escalate_l1_without_action.php` adds the second trigger of the L2 row (sla-escalation.md §5.1) to `sla.wanted_escalation`, as replaced in 003700.

- **When:** L1 has been open for more than 3 working days and no action is logged. The case then wants L2, and the lead office's head is alerted. The trigger is `no_action` and the reason `l1_no_action`. It ranks after the L2 breach and before the L1 rules.
- **"L1 open since":** the latest escalation step to L1 with no reset after it. A reset and the new L1 step written at the same moment count in that order.
- **"Action logged" (Q55):** any audit event on the case by a staff member after that step.
- **After a staff action:** the case drops back through the existing reset, to L0, and is raised to L1 again at once if an L1 cause remains. The 3 working days then count from that new step.
- Rolling back fails while `l1_no_action` events exist, as events are never changed or removed.

`tests/Database/SlaEscalationTest.php` covers it. Of 10 mutations of the migration, 9 are caught. The survivor is equivalent: it takes the earliest L1 step in place of the latest, but every earlier L1 step has a reset after it.

## Staff actions for T7 and T9 (issue #158)
Two transitions need more than `cases.staff_transition`, so the staff site has its own entry point for each (staff-console-map.md T7, T9).

- `App\Actions\Cases\RequestInformation`: T7 with its question, through `messaging.request_information`. It returns the request id.
- `App\Actions\Cases\PutOnHold`: T9 with its reason (`App\Domain\Cases\HoldReason`), public reason and review date, through `cases.put_on_hold`. It returns the hold id.
- Both run in the staff RLS context. Like `TransitionCase`, they turn the database's refusals into exceptions through `TransitionErrors`. `TransitionCase` refuses both actions.
- **Difference from the console map:** T9 is taken by the supervisor (or the queue handler) directly, as the transition rules say. An officer's request for a hold that the supervisor approves (`ApproveHold`) comes with the staff console.

`tests/Database/StaffCaseStepsTest.php` covers them, including that `HoldReason` matches the database's list.

## Staff actions for interim replies and extensions (issue #160)
The SLA functions from issue #125 now have staff-site entry points (sla-escalation.md §3).

- `App\Actions\Sla\SendInterimReply`: the officer or supervisor sends the citizen a reason (`App\Domain\Sla\InterimReason`), an explanation and a new expected date, through `sla.send_interim_reply`. It returns the reply id. The deadline does not move yet.
- `App\Actions\Sla\ApproveExtension`: approves an interim reply as an extension, through `sla.approve_extension`, and returns the extension id. Later extensions need a step-up. A missing step-up comes back as `StepUpRequired` for `sla.extension_approve` on the reply's case, so the site can show the step-up dialog (C01b).
- Both run in the staff RLS context and map refusals through `TransitionErrors`. An explanation outside 10–2000 characters, or a language that is not a case language, is refused by the table's CHECK; `SendInterimReply` turns that into `InvalidArgumentException`, like a date outside the allowed range.

`tests/Database/StaffSlaStepsTest.php` covers them, including that `InterimReason` matches the database's list.

## Interim replies on the citizen's case page (issue #162)
The citizen now hears of an interim reply (sla-escalation.md §3.3; Q56).

- Sending an interim reply queues a content-free notice, event `interim_reply`, on the channels the citizen chose (`sla.interim_reply_notice`, a trigger on `sla.interim_replies`). Approving the extension sends nothing more.
- `citizen.case_view` returns the latest interim reply on the running resolution clock of the shown case. The columns are `interim_reason`, `interim_explanation`, `interim_language` and `interim_new_date`. "Latest" means the reply waiting for approval (at most one per clock), or else the one with the newest extension. A merged case shows its primary case's reply. Nothing is shown once the clock stops.
- `expected_by` still moves only with an approved extension, so before approval the page can show the proposed date and the expected date side by side.
- `App\Actions\Citizen\ViewCase` and `GET /api/v1/cases/{case}` return the reply as one `interim_reply` object, or null (`CaseView` in `openapi.yaml`).

`tests/Database/InterimReplyNoticeTest.php` covers it.

## Case assignments (issue #164)
`cases.assignments` records which office a case was given to and which officer accepted it (data-model.md §3.1). There is one open assignment per case. The staff queues "My cases" and "My unit, not accepted" read it (staff-console-map.md §4).

- **Kept by triggers on `cases.cases`, so no transition skips it:**
  - `cases.reassign`: entering `assigned` (T3, T17), or a new lead office while assigned (T6), ends the open assignment and opens one for the lead office. The new one starts when the old one ends. A case forced into `assigned` with no lead office gets none; no transition does that.
  - `cases.accept_assignment`: T5 (`assigned` → `investigation`) records the signed-in staff member (`app.staff_id`) as the officer, and when. With no one signed in, it records nothing.
- **Closing a case leaves its last assignment open**, so a case reopened by T22 goes back to the same officer (Q57). An assignment nobody accepted stays unaccepted.
- **Never deleted; accepted once and ended once** (`cases.guard_assignment`). `officer_id` and `accepted_at` are set together. No role may insert, update or delete. Row-level security is on and forced: staff read the assignments of the cases they see.
- `office_id` has no foreign key, like `cases.lead_office_id`. There is no `unit_id` yet; unit routing comes with the staff console.

`tests/Database/CaseAssignmentsTest.php` covers it.

## Staff queues (issue #166)
The queue tabs of the staff console (screen C03; staff-console-map.md §4) are filters over cases, not states.

- `App\Domain\Cases\CaseQueue` lists the tabs and the roles that see each. `App\Actions\Cases\ListQueue` returns one tab's cases, longest-waiting first (`state_changed_at`). Each case comes with `id`, `reference`, `state`, `lead_office_id`, `escalation_level` and `since`.
- It runs in the staff RLS context, so a case outside the person's scope, or one they are excluded from, never appears. A tab the person holds no current role for is refused (`QueueNotAllowed`).
- **The tabs:**

| Tab | Filter |
|---|---|
| Triage | `registered`, `triage` |
| My cases | my open assignment, not closed |
| My unit, not accepted | `assigned`, open assignment with no officer |
| Awaiting citizen | `awaiting_citizen` |
| On hold, review due | open hold with `review_on` ≤ today (Addis Ababa) |
| Approvals | an undecided resolution proposal, or an interim reply waiting for approval on a running clock, made by someone else |
| Appeals | `appeal`, lead office not one of mine |
| Independent queue | `senior_official`, not closed |

- RLS already limits normal cases to the person's scope, so "my unit" needs no filter of its own.
- **Later:**
  - "At risk / breached" and "Escalated to me" (SLA health and ladder routing)
  - "Translation requests"
  - an appeal assigned to one appellate officer

`tests/Database/StaffQueuesTest.php` covers it.

## L0 alerts to the officer who accepted the case (issue #168)
SLA design §5 sends L0 to "the assigned officer". Until case assignments existed, Q50's working assumption sent it to every case officer of the lead office.

- `sla.escalation_candidates` now sends L0 only to the person who accepted the case's open assignment (`cases.assignments`, #164) once someone has. This includes an independent-queue handler on a senior-official case.
- Until someone accepts, the earlier rule stands: the lead office's case officers, the independent-queue handlers, or the triage officers.
- Only the open assignment counts. An officer from before a transfer is not reminded.
- If the accepting officer is excluded, disabled, or holds no current role, nobody is left at L0 and the alert climbs to L1 (rule 8).
- L1 and above are unchanged.

`tests/Database/SlaEscalationTest.php` covers it.

## At risk / breached and Escalated to me queues (issue #170)
Two more tabs of `ListQueue` (staff-console-map.md §4).

| Tab | Filter | Roles |
|---|---|---|
| At risk / breached | `sla.case_health(c.id)` is `at_risk` or `breached` | case officer, supervisor, office head |
| Escalated to me | case at L1 or above, and the ladder alerted me at L1 or above since the case's last reset | supervisor, office head, Grievance Office head |

- **`sla.case_health(case)`** is the worst health of the case's running staff clocks: first response, resolution and appeal decision. The rating window is the citizen's deadline, so it does not count.
  - `breached`: now is past the deadline the clock would have if its open pauses ended now. This is the escalation ladder's reading.
  - `at_risk`: the policy's at-risk share of the allowed time is used, with paused time left out (SLA §1.3, as `SlaHealth`).
  - `on_track`: otherwise.
- `case_health` returns NULL when no staff clock runs, or when the signed-in person may not see the case (`cases.staff_can_see`).
- It is SECURITY DEFINER because staff cannot run the clock functions themselves. It is executable by `gms_staff` only.
- **Escalated to me** reads `sla.escalation_alerts`. Two things never put a case in this tab:
  - an L0 reminder, even one that climbed to a supervisor because nobody was at L0 (rule 8). The case stays at L0.
  - an alert from before a reset. A step that escalates again at the moment of a reset counts.

  Once escalated to me, the case stays in my tab when it climbs higher, until it is reset. An excluded person is never alerted and never sees the case.

`tests/Database/StaffQueuesTest.php` covers it.

## The staff notification centre (issue #172)
The staff site's notification centre (notifications.md §6). Its items come from the case records, so nothing is stored per notice (Q58).

`App\Actions\Messaging\ListStaffNotices` lists the signed-in person's items, newest first. Each item has `kind` (`StaffNoticeKind`), `case_id`, `reference`, `at`, `level` (escalations only) and `unread`.

| Kind | Who gets it | `at` |
|---|---|---|
| `escalation` | Everyone the escalation ladder alerted, L0 reminders included | When the step happened |
| `assignment` | Case officers of the office, while the case's open assignment there has no officer | When it was assigned |
| `information_answered` | The person who asked, and the officer who holds the case | When the citizen answered |
| `hold_review_due` | The officer who holds the case, and the person who placed the hold, from the review date while the hold is open | The start of the review day in Addis Ababa |

- "The officer who holds the case" is the person who accepted its open assignment (#164).
- It runs in the staff RLS context, so a case outside the person's scope, or one they are excluded from, never appears.
- Items show for 30 days, at most 100. A hold review shows for as long as it is due.
- **Unread:** `access.staff_notice_reads` holds one "seen until" mark per person. An item after the mark is unread.
  - Staff read only their own mark.
  - Staff change it only through `access.mark_notices_seen()` (`MarkStaffNoticesSeen`). It sets the mark to now for the signed-in person and never moves it back.
- **Later:**
  - approvals waiting (the Approvals queue lists them, #166)
  - translator queue items
  - system alerts
  - external staff digests (`staff.alert`)

`tests/Database/StaffNoticesTest.php` covers it.

## Claiming and reassigning appeals (issue #174)
An appeal has one appellate officer (`cases.appeals.appellate_officer_id`, data-model.md §3.1). Q59 sets who that is.

- **Eligible** (`cases.appellate_eligible`): someone who meets all of these:
  - holds a current `appellate_officer` role and is active
  - has no staff scope on the lead office
  - is not the approver of the decision appealed
  - is not excluded from the case
- **`cases.claim_appeal`** (`App\Actions\Cases\ClaimAppeal`): the signed-in person, if eligible, claims an appeal under review that nobody has claimed. A claim is final. It is audited as `appeal.claimed`.
- **`cases.reassign_appeal`** (`ReassignAppeal`): the Grievance Office head hands a claimed appeal under review to another eligible appellate officer. It is audited as `appeal.reassigned`, with `from` and `to`.
- **T17 and T18** (`cases.staff_transition`) are only for the officer who claimed the appeal. A case the person cannot see is reported as not found first. The rules in `apply_transition` still apply on top.
- **The Appeals queue** lists the appeals I claimed, and the unclaimed ones outside my offices.
- Errors map as usual (`TransitionErrors`):

| Error | When |
|---|---|
| `TransitionRefused` | The person is not eligible, or is not the Grievance Office head |
| `TransitionNotAllowed` | The case is not under appeal, or the appeal is already claimed, or not yet claimed |
| `InvalidArgumentException` | A reassignment to the same officer |

`tests/Database/AppealClaimsTest.php` covers it.

## Recording the appeal decision (issue #176)
The appellate officer who claimed an appeal (#174) decides it with **`cases.decide_appeal`** (`App\Actions\Cases\DecideAppeal`, with `App\Domain\Cases\AppealDecision`). Q60 sets what a decision needs.

- **Upheld (T17):** a reason code and the new lead office. The case goes back to `assigned`, with a new resolution clock and a new assignment. Written reasons are optional.
- **Dismissed (T18):** a reason code and **written reasons** (domain-model.md T18; Proc. 1183/2020 by analogy, A22). The case closes as `appeal_dismissed`.
- **Written reasons:**
  - trimmed, 1–5000 characters
  - their language is required: `har`, `om`, `am` or `en`
- **Where it is recorded:** in the same transaction as the transition, on `cases.appeals`:
  - `decision`
  - `decision_reasons`
  - `decision_language` (new column)
  - `decided_at`
- **Audit:** the decision is audited as `appeal.decided`, with the decision, the reason code and whether there were written reasons. The reasons' text is never in the audit log, so the tombstone can still clear it.
- **Order of checks:**
  1. A case the person cannot see is reported as not found.
  2. Then: the case must be under appeal, and the person must have claimed it.
  3. Then: the decision and its reasons.
  4. Then: the rules of `apply_transition` (outside the lead office, not the approver, reason code, office).
- **`cases.staff_transition`** refuses `uphold_appeal` and `dismiss_appeal`, and so does `TransitionCase`, as for T7 and T9.
- **A decision is never changed** (trigger `appeal_decision_guard`):
  - Once decided, the decision, its time, its officer and the reasons' language are fixed. The reasons can only be cleared, which the retention job does at the tombstone.
  - A decided appeal cannot be decided again or reassigned (`TransitionNotAllowed`).
- **Table checks:**
  - a decision has its time and its officer
  - reasons have a language
  - no reasons before a decision

| Error | When |
|---|---|
| `TransitionRefused` | The person did not claim the appeal, or `apply_transition` refuses them |
| `TransitionNotAllowed` | The case is not under appeal |
| `InvalidArgumentException` | Missing written reasons for a dismissal; reasons without a language; reasons over 5000 characters; no office when upheld; a bad reason code; T17 or T18 through `TransitionCase` |

Showing the reasons to the citizen (the decision letter, notifications.md §8, and the case page) is a later slice.

`tests/Database/AppealDecisionsTest.php` covers it.

## Step-up on the appeal decision, and who an appeal can be handed to (issue #504)
Migration `2026_12_10_014300_guard_appeal_decisions`.

- **T17 and T18 need step-up**, as staff-console-map.md C10 says ("Both: step-up") and as T12, T21 and T22 do (ADR-0023). `cases.transition_rules.needs_step_up` is true for both. The grant is for `case.uphold_appeal` or `case.dismiss_appeal` on the case, spent by `cases.apply_transition` inside `cases.decide_appeal`.
  - `cases.decide_appeal` checks the appeal, the officer and the reasons first, so a refused decision does not spend the grant.
  - `DecideAppeal` reports a missing grant as `StepUpRequired`. `CaseAction::needsStepUp()` lists the same five actions.
- **`cases.appellate_candidates(case)`** (`App\Actions\Cases\ListAppellateCandidates`): for the Grievance Office head, the appellate officers a claimed appeal under review can be handed to:
  - eligible for the case (`cases.appellate_eligible`, #174)
  - other than the officer holding it
  - by name

  `cases.reassign_appeal` still decides. EXECUTE is revoked from PUBLIC and granted to `gms_staff`.

| Error | When |
|---|---|
| `CaseNotFound` | The case is not visible, or the id is not a uuid |
| `TransitionRefused` | The person is not the Grievance Office head |
| `TransitionNotAllowed` | The case is not under appeal, or the appeal is not claimed |

`tests/Staff/CaseAppealPageTest.php` and the appeal tests in `tests/Database` cover it.

## The appeal decision on the citizen's case page (issue #178)
Once the appellate officer records the decision (#176), `citizen.case_view` returns it on the filer's own case. `ViewCase` and `GET /api/v1/cases/{caseId}` return it as `appeal_decision`:

- **`decision`:** `upheld` or `dismissed`.
- **`reasons` and `language`:** the written reasons and their language. They are always given for a dismissal, and may be null for an upheld appeal. Once the tombstone clears the reasons, both are null and the decision stays.
- **`decided_on`:** the local date (Africa/Addis_Ababa, Gregorian) of the decision. The client shows it in the citizen's calendar.
- **Null** while no appeal has been decided, including while the appeal is under review.
- **Never shown:** the appellate officer.
- **Merged cases:** a merged case shows the filer's own appeal, not the primary case's. A case merged after its upheld appeal still shows that decision.

The decision letter (PDF, notifications.md §8) is a later slice.

`tests/Database/CitizenAppealDecisionTest.php` covers it, with the key list in `tests/Database/CaseApiTest.php`.

## Renewing a hold's review date (issue #180)
A hold's review date is at most 30 days ahead, but a court case or a statutory process can last longer. **`cases.renew_hold`** (`App\Actions\Cases\RenewHold`) gives an open hold a later review date without resuming the case. Q61 sets the rules.

- **Who:** the people who place a hold, a supervisor or the queue handler, on a case they can see.
- **What it needs:**
  - **A public note** to the citizen. It is posted in the case thread, in its language.
  - **A new review date:** after today, after the current review date, and at most 30 days ahead.
- **What it does:**
  - The case stays `on_hold`, and its pause goes on.
  - The open hold ends with the outcome `renewed`. A new hold, with the same reason code, the note and the new date, takes its place. Holds are never changed, so every review date stays on record.
  - It is audited as `hold.renewed`, with the previous hold and the old and new dates.
- **What follows the new date:** everything that reads the open hold's review date, with no change of its own:
  - the "On hold, review due" queue
  - the review reminder in the notification centre
  - the L1 escalation for an overdue review. At the case's next escalation step, a case at L1 for an overdue review returns to L0.
- **Resuming** (T10) or closing ends the latest hold as before.
- **Rolling back** fails while renewed holds exist, as holds are never changed or removed.

| Error | When |
|---|---|
| `CaseNotFound` | The person cannot see the case |
| `TransitionRefused` | The person is not a supervisor or the queue handler |
| `TransitionNotAllowed` | The case is not on hold, or has no open hold |
| `InvalidArgumentException` | No note, a note's unknown language, or a review date outside the rules |

`tests/Database/HoldRenewalsTest.php` covers it.

## Approvals waiting in the staff notification centre (issue #182)
The notification centre (#172) also lists **approvals waiting** (`StaffNoticeKind::ApprovalWaiting`, kind `approval_waiting`). These are the same items as the Approvals tab:

- **A resolution proposal with no decision** (T12/T13), dated when it was proposed.
- **An interim reply waiting for its extension:** a reply on a running resolution clock with no extension yet, dated when it was sent.
- **Who sees them:** supervisors and office heads, on cases they can see, never for their own proposal or reply.
- **How long they stay:** like a due hold review, for as long as they wait, past the 30-day window. They are counted as unread until the person's mark passes them.

There is no database change: `App\Actions\Messaging\ListStaffNotices` reads them from the case records. `tests/Database/StaffNoticesTest.php` covers it.

## The reopen period (issue #184)
A supervisor or the queue handler can reopen a closed case (T22) only **within the reopen period** (SLA design §1; A28). `cases.staff_transition` checks it before the transition, so `App\Actions\Cases\TransitionCase` needs no change.

- **The period** comes from **`cases.reopen_window(case)`**: the `reopen_days` of the policy version the case was registered with, or 90 days for a case with no policy version. A later policy version does not change the period of a case registered before it.
- **It counts from `closed_at`**, in calendar days, to the moment of the request.
- **After the period**, T22 is refused with `TransitionNotAllowed` (SQLSTATE 55000). The case stays `closed`, nothing is audited, and the step-up grant is not spent.
- **A case the person cannot see** is reported as not found (`CaseNotFound`) before the period is checked.
- **The citizen's messages** already stop at the same period after closure (#133).

`tests/Database/ReopenPeriodTest.php` covers it.

## Linting the outside notice texts (issue #186)
The outside notice texts (SMS and email) must pass the template linter of notifications.md §5.2 in every locale. Until templates move to the database (D08), these are the language files' `notice.generic` and `notice.discreet`. **`gms:notices-lint`** (`App\Actions\Messaging\LintNoticeTemplates`) checks them and exits non-zero on any problem. The test suite runs it in CI; run it at each release too.

`App\Support\Messaging\TemplateLinter` checks one text against four rules. An empty text is not translated yet and falls back, so it is skipped.

| Rule | Problem (`TemplateProblem`) |
|---|---|
| 1. Only the template's variables: `:tag` and `:site` for the generic notice, `:tag` for the discreet one | `unknown_variable` |
| 2. With the longest values, one segment: Amharic and Harari 67 UCS-2 units; Afaan Oromoo and English GSM-7 only and 153 septets | `too_long`, `not_gsm` |
| 3. No word of the deny-list, case aside | `denied_word` |
| 4. The same placeholders as the English source | `placeholders_differ` |

- **The longest values:** a 4-character tag, and the configured `GMS_CITIZEN_HOST`, or a 24-character stand-in while none is set (Q62).
- **The deny-list:**
  - the fixed words of §5.2 (*decision*, *appeal*, *rejected*, *investigation*, *official*) and their approved glossary terms in the other languages
  - the names of woredas, kebeles, offices, units and referral destinations, with their approved translations

  Category names and state labels join it when they exist.
- **Matching:** a word counts anywhere in Ethiopic script, where words take prefixes and suffixes, and as a whole word in Latin script (Q62).

`tests/Unit/TemplateLinterTest.php` and `tests/Database/NoticeLintTest.php` cover it. The second also lints the real language files in all four locales (§10 rule 1).

## Deleting the sender's records after 90 days (issue #188)
The notice sender keeps three kinds of record, none with a text or a contact: the notices (`messaging.notification_outbox`), each try to send one (`messaging.delivery_attempts`), and each read of a sealed contact for the hourly cap (`messaging.contact_reads`). All three are kept **90 days** (notifications.md §7.5; DPIA §5).

- **`messaging.purge_sender_log()`**, for `gms_worker`, deletes:
  1. the attempts and reads older than 90 days
  2. then the notices made more than 90 days ago that have ended (`sent`, `failed` or `cancelled`) and that no attempt or read still points to

  It returns how many of each went.
- **Kept:** a notice still `queued` or `sending` stays, and so does every record of a case on a legal hold until the hold is released.
- **When anything went**, one audit event, `retention.sender_log_deleted`, records the three counts.
- **The daily retention run** (`gms:retention`, `App\Actions\Audit\ApplyRetention`) calls it last and reports the counts.
- **Nothing else deletes them.** The guards still refuse any delete of a younger attempt or read, and of a notice that has not ended or is younger than 90 days.

`tests/Database/SenderLogRetentionTest.php` covers it.

## Internal notes (issue #190)
**`cases.internal_notes`** holds the staff-only notes on a case (domain-model.md §3.1; the C05 Notes tab). The citizen never sees them: no citizen function reads the table, and only `gms_staff` has a grant on it.

- **Writing:** `cases.add_internal_note` (`App\Actions\Cases\AddInternalNote`).
  - **Who:** a person who can see the case and holds a case-handling role (Q63): case officer, supervisor, office head, triage officer, queue handler, appellate officer or Grievance Office head.
  - **What:** a body of 1–4000 characters, trimmed, with its language (`har`, `om`, `am`, `en` or `und`).
  - **Audit:** `note.added`, with no text. As a staff event on the case, it counts as action for the L1 to L2 escalation (#156).
- **Reading:** through RLS, on the cases the person can see (`App\Actions\Cases\ListInternalNotes`), oldest first, with the author's name and role.
- **Never changed:** a note is never edited or deleted, even by its author. A correction is a new note.
- **At the tombstone,** the body and its language are cleared; the author and time stay.

| Error | When |
|---|---|
| `CaseNotFound` | The person cannot see the case, or it is tombstoned |
| `TransitionRefused` | The person holds no case-handling role |
| `InvalidArgumentException` | An empty or too long note, or an unknown language |

`tests/Database/InternalNotesTest.php` covers it.

## The urgent flag (issue #192)
**`cases.set_urgent`** sets or clears `cases.cases.is_urgent` (sla-escalation.md §2.4; screens C06 and C05). Each change is a row in **`cases.urgency_changes`**, with who made it, in which role, and why.

- **Setting:** `App\Actions\Cases\SetUrgent`, by a triage officer, case officer, queue handler, supervisor, office head or Grievance Office head (Q64).
- **Clearing:** `App\Actions\Cases\ClearUrgent`, by a supervisor, office head or Grievance Office head (§2.4; Q64).
- **Rules:**
  - the person must see the case
  - the case must be open: not resolved or closed
  - the flag must change (it cannot be set twice)
  - the reason has 10–2000 characters, trimmed
- **Audit:** `case.urgent_set` or `case.urgent_cleared`, with no text. As a staff event on the case, it counts as action for the L1 to L2 escalation (#156).
- **Effect:** the escalation ladder reads the flag at once, so any breach on an urgent case goes to L3 (§5.1). No deadline moves: the case keeps its policy version and clocks until a supervisor confirms a clock change (§2.3), which is still to build.
- **Reading:** through RLS, on the cases the person can see. Only `gms_staff` has a grant on the table.
- **Never changed:** a change is never edited or deleted. At the tombstone, the reason is cleared; who, when and the direction stay.

| Error | When |
|---|---|
| `CaseNotFound` | The person cannot see the case, or it is tombstoned |
| `TransitionRefused` | The person's role may not set, or clear, the flag |
| `TransitionNotAllowed` | The case is resolved or closed, or the flag already has that value |
| `InvalidArgumentException` | The reason is shorter than 10 or longer than 2000 characters |

`tests/Database/UrgentFlagTest.php` covers it.

## Escalating a case by hand (issue #194)
**`sla.escalate_manually`** (`App\Actions\Sla\EscalateManually`) raises a case on the escalation ladder by hand (sla-escalation.md §5; screen C07). Each step is an `sla.escalation_events` row with trigger and reason `manual`; **`sla.manual_escalations`** keeps who made it, in which role, and why.

- **Who:** a person who can see the case and is an officer, triage officer, queue handler, supervisor or office head (Q65). A person with several of these roles acts in the most senior one.
- **To which level:** one above both the case's level and the person's own level. An officer raises the case to L1, a supervisor to L2 and an office head to L3. Nothing goes above L3.
- **When:** while the case's resolution clock runs, paused or not.
- **Reason:** 10–2000 characters, trimmed.
- **Alert:** through `sla.route_alert`, as on the automatic ladder, so an excluded person is skipped and the next level up is alerted (§5.2).
- **Audit:** `sla.escalated_manually`, with the levels and the number alerted, and no text.
- **How long it holds:** `sla.escalate_at` still raises the case when a rule wants a higher level. It does not reset the case to L0 while a manual step stands, meaning one with no reset after it, and the resolution clock runs (`sla.manual_step_stands`). Once the clock stops, the reset works as before.
- **Reading:** through RLS, on the escalation events the person can see. Only `gms_staff` has a grant.
- **Never changed:** a manual step is never edited or deleted. At the tombstone, the reason is cleared.
- **Rollback:** it fails while manual events exist, as events are never changed or removed.

| Error | When |
|---|---|
| `CaseNotFound` | The person cannot see the case, or it is tombstoned |
| `TransitionRefused` | The person's role does not escalate |
| `TransitionNotAllowed` | The resolution clock has stopped, or the step would go above L3 |
| `InvalidArgumentException` | The reason is shorter than 10 or longer than 2000 characters |

`tests/Database/ManualEscalationTest.php` covers it.

## Translations of citizen text (issue #196)
Staff who do not read the citizen's language ask a **human translator** for the text (i18n.md §3.1; A19). The original is the record and never changes. The translation is a separate row in **`cases.case_text_translations`**, made for one request in **`cases.translation_requests`**.

- **Asking:** `cases.request_translation` (`App\Actions\Cases\RequestTranslation`).
  - **Who:** the case-handling roles of internal notes (Q63), on a case they can see.
  - **What:** the case description (`case_description`, the case's id) or a citizen message (`message`, the message's id). A staff message, another case's text or a tombstoned case is not found.
  - **Languages:** the text's language must be known (not `und`). The target is another of `har`, `om`, `am` and `en`.
  - **Once:** one request per text and target language.
- **The queue:** `cases.translation_queue()` (`App\Actions\Cases\ListTranslationQueue`), oldest first. It shows the open requests whose text is in a language the person is a translator for, with the text alone: no case reference, filer or other content (Q66). A translator excluded from the case never sees its requests. Translators get no other access to the case.
- **Translating:** `cases.submit_translation` (`App\Actions\Cases\SubmitTranslation`), by such a translator. The translation has 1–20000 characters, trimmed, and `method` is `human` only. It closes the request.
- **Reading:** through RLS, on the cases the person can see (`App\Actions\Cases\ListCaseTranslations`), with each request and its translation once made.
- **Audit:** `translation.requested` and `translation.submitted`, with the two languages and no text.
- **Never changed:** requests and translations are never edited or deleted; a request only closes, once. At the tombstone, translation texts are cleared and open requests leave the queue.

| Error | When |
|---|---|
| `CaseNotFound` | The case or the text is not found, or, for a translator, the request is not theirs to see |
| `TransitionRefused` | The person holds no case-handling role |
| `TransitionNotAllowed` | The text's language is unknown, the translation is already asked for, or the request is already translated |
| `InvalidArgumentException` | The target is not another of the four languages, or the translation is empty or too long |

`tests/Database/CaseTranslationsTest.php` covers it.

## Confirming a clock change (issue #198)
Migration `2026_12_10_005400_create_clock_change_confirmation.php` lets a supervisor confirm a clock change after a case's category (T3) or urgent flag (#192) changed (sla-escalation.md §2.3; Q67). Until then, the case keeps the policy version and clocks it was registered with.

- **Who:** `sla.confirm_clock_change(case, reason, ip)`, for `gms_staff`.
  - A supervisor, office head or Grievance Office head who can see the case, with a reason of 10 to 2000 characters.
  - The resolution clock must be running.
- **Which policy:** the policy of the case's current category and urgent flag, as it stood when the case was registered (`sla.policy_version_at`). A version published later never applies. A category with no policy of its own then uses the region's default.
- **The clocks:**
  - Each running clock (resolution, first response) is recomputed from its own start with the new numbers and its closed pauses. An open pause counts when it ends, as before.
  - An approved extension keeps its length.
  - The deadline may move earlier: this is the one path where a running clock does.
  - Stopped clocks never change.
  - The escalation ladder follows at its next run.
  - The transfer cap and the rating and appeal windows follow the new version too (#131).
- **The record:** `sla.policy_changes` keeps who confirmed which change, from which version to which, and why.
  - Never changed or deleted.
  - The reason is cleared when the case is tombstoned (#84).
  - Audit event: `sla.clock_change_confirmed`, with no text.
- **Guards:** the trigger that keeps a case's policy version (`sla.case_policy`) and the guard on the clocks (`sla.guard_clock`) are rebuilt. They allow the change only while `app.clock_change` is on, which only this function sets. Even then a clock keeps its case, kind, run, start, extension days and paused time. No runtime role updates either table directly.
- **Reads:** staff read `sla.policy_changes` on the cases they can see, through RLS; no other role reads it.

Errors from `App\Actions\Sla\ConfirmClockChange`:

| Exception | When |
|---|---|
| `CaseNotFound` | The case does not exist, is tombstoned, or the person cannot see it |
| `TransitionRefused` | The person is not a supervisor, office head or Grievance Office head |
| `TransitionNotAllowed` | No resolution clock runs, or the case already follows the policy of its category and urgent flag |
| `InvalidArgumentException` | The reason is shorter than 10 or longer than 2000 characters |

`tests/Database/ClockChangeTest.php` covers it.

## Staff alert choices (issue #200)
Migration `2026_12_10_005500_create_staff_alert_choices.php` is the first of three slices of the external staff alerts (`staff.alert`, notifications.md §5.3, §6; Q68). The queue and the sender come next.

- **One feed:** `messaging.staff_notice_items(day)` gives the notification centre's items for the person in `app.staff_id`: escalations, unaccepted assignments, answered information requests, due hold reviews and approvals waiting (#172, #182).
  - Each item's case passes `cases.staff_can_see` inside the function. So a caller outside the person's own RLS context, such as the alert queue, counts the same items and never a case the person is excluded from.
  - `ListStaffNotices` now reads it; what it shows is unchanged.
- **The choices:** `access.staff_alert_choices`, one row per person who wants alerts outside the staff site.
  - Channel: SMS or email.
  - Cadence: a daily digest or immediate alerts.
  - Language: `har`, `om`, `am` or `en`.
  - Email goes to the account address. SMS goes to an Ethiopian mobile number (`+2519…` or `+2517…`), kept only while SMS is chosen.
  - No row means no external alert. The centre in the staff site still lists everything.
- **Setting them:** `access.set_staff_alerts(channel, cadence, locale, phone, ip)`, for the signed-in person only (`SetStaffAlerts`).
  - A NULL channel turns the alerts off and removes the row.
  - Audit event: `staff.alerts_changed`, with the channel, cadence and language, never the number. Turning off alerts that were not on records nothing.
- **Reading them:** staff read only their own row (`ShowStaffAlerts`, which shows the last two digits of the number). No other runtime role reads the table or calls the functions.

Errors from `App\Actions\Messaging\SetStaffAlerts`:

| Exception | When |
|---|---|
| `TransitionRefused` | No signed-in staff member |
| `InvalidArgumentException` | An unknown channel, cadence or language, or SMS without an Ethiopian mobile number |

`tests/Database/StaffAlertChoicesTest.php` and `tests/Database/StaffNoticesTest.php` cover it.

## The staff alert queue (issue #202)
Migration `2026_12_10_005600_create_staff_alert_queue.php` is the second of three slices of the external staff alerts (`staff.alert`, notifications.md §6; Q68, Q69). The sender comes next.

- **The queue:** `messaging.staff_alerts`, separate from the citizen outbox.
  - Each row holds the person, the cadence, the channel and language as chosen, a count of cases, the time of the newest item counted, the status (`queued`, or `empty` for a daily check that found nothing) and the time it was queued for.
  - It holds no contact, case or text. The sender reads the person's choice when it sends.
  - Rows are never changed or deleted in this slice (55000). No runtime role reads the table; it has FORCE RLS and no policies.
- **Queueing:** `messaging.queue_staff_alerts()`, for `gms_worker` only, runs `messaging.queue_staff_alerts_at(now())`. The `_at` form is for the owner only, so tests can choose the time.
  - Every 15 minutes: `gms:staff-alerts-queue` (`QueueStaffAlerts`).
  - Only active staff with a choice are checked. Their items come from `messaging.staff_notice_items` with `app.staff_id` set to each person in turn, then put back, so exclusions and visibility hold.
  - **Daily:** from 07:00 local, once a local day. It counts the cases with an unread item or a standing item (an unaccepted assignment, a hold review due, an approval waiting). A day with nothing leaves an `empty` row.
  - **Immediate:** at most once an hour. It counts the cases with unread items newer than the newest item of the last immediate alert. Nothing is queued when there are none.
  - **SMS:** nothing is queued from 21:00 to 07:00 local.
  - The day is Harar's local day, also between 00:00 and 03:00, when the UTC date is a day behind.
  - Runs are serialized by a transaction advisory lock.

`tests/Database/StaffAlertQueueTest.php` covers it.

## The staff alert sender (issue #204)
Migration `2026_12_10_005700_create_staff_alert_sender.php` is the last of three slices of the external staff alerts (`staff.alert`, notifications.md §5.3, §6; Q68-Q70).

- **New columns on `messaging.staff_alerts`:** `claimed_at`, `attempts` (at most 3), `retry_at`, `provider`, `provider_message_id`, `error_code`, `ended_at` and `cancel_reason`. Still no contact and no text.
  - The status may now be `queued`, `empty`, `sending`, `sent`, `failed` or `cancelled`. Constraints keep `ended_at` set exactly on the three end states, a reason on each cancelled alert, a claim time while sending, and a provider on each sent alert.
  - The guard lets an alert move only from queued to sending or cancelled, and from sending to sending (a new claim), sent, queued (a retry), failed or cancelled. What was queued (person, cadence, channel, language, count, newest item, queue time) never changes, tries only grow, and alerts are never deleted (55000).
- **Claiming:** `messaging.claim_staff_alerts(limit, channel)`, for `gms_worker` only, runs `messaging.claim_staff_alerts_at(limit, channel, now())`. The `_at` form is for the owner only, so tests can choose the time. On that channel it:
  1. Cancels the due alerts that may no longer go:
     - `account_disabled`: the account is disabled.
     - `opted_out`: the person no longer has a choice.
     - `choice_changed`: their channel or cadence changed.
     - `stale`: the alert was queued more than 6 hours ago.
  2. Claims the due alerts, oldest first, skipping rows another worker holds. A due alert is queued with no retry time, or a retry time that has passed; a claim older than 15 minutes is taken again. No SMS is claimed from 21:00 to 07:00 local.
  3. Returns each claimed alert with the person's current language and contact: the number they chose for SMS, or their account address for email.
- **Recording a try:** `messaging.record_staff_alert_attempt(alert, provider, accepted, provider_message_id, error_code)`, for `gms_worker` only, on an alert being sent.
  - Accepted: `sent`.
  - Failed: back to `queued` after 10, then 20 minutes; `failed` after the third try.
- **The process:** `SendStaffAlerts` (every minute: `gms:staff-alerts-send`, on the channels in `GMS_NOTICE_CHANNELS`) uses the citizen notices' gateways. `StaffAlertRenderer` renders `staff.alert` with the count only, in the person's language with the usual fallback. `gms:notices-lint` checks `staff.alert` too.

`tests/Database/StaffAlertSenderTest.php` covers it.

## Deleting staff alerts after 90 days (issue #206)
Migration `2026_12_10_005800_purge_staff_alerts.php` adds `messaging.purge_staff_alerts()`, for `gms_worker` only, to the daily retention run (`ApplyRetention`, `gms:retention`; Q71, DPIA §5.1).

- **What goes:**
  - Staff alerts that ended (`sent`, `failed`, `cancelled`) or found nothing (`empty`), once queued more than 90 days ago. Queued and sending alerts stay.
  - The alert choice, with any phone number, of an account disabled more than 90 days ago.
- **No legal hold:** staff alerts belong to no case.
- **The record:** it returns both counts. When anything went, one audit event, `retention.staff_alerts_deleted`, records them.
- **The guard:** `messaging.guard_staff_alert` now lets exactly those alerts be deleted, and refuses any other delete as before (55000).

`tests/Database/StaffAlertRetentionTest.php` covers it.

## System alerts in the staff notification centre (issue #208)
Migration `2026_12_10_005900_create_staff_system_alerts.php` adds `messaging.staff_system_alerts()`, for `gms_staff` only (notifications.md §6; Q72). It returns the system alerts for the signed-in person's roles, worked out when asked. Nothing is stored per alert, and no alert carries case data. The `_at(at)` form is for the owner only, so tests can choose the time.

| Kind | For | When |
|---|---|---|
| `holiday_calendar_missing` | administrators, content owners | An Ethiopian year has no confirmed movable holiday that was not removed. The current year is always checked; the next one from 60 days before its Meskerem 1 (sla-escalation.md §6). |
| `shutdown_still_declared` | Grievance Office head, shutdown deputies | The open shutdown started 7 or more days ago. Its time is the start plus whole days, so it is unread again each day (sla-escalation.md §7). |
| `delivery_failures` | administrators | In the past hour, on one channel, at least 10 tries at citizen notices, and a quarter or more of them failed. |

- **The action:** `App\Actions\Messaging\ListSystemAlerts` lists them newest first, with the year, the days, or the channel with its tries and failures. An alert is unread when its time is after the centre's one "seen until" mark (Q58).
- **Not counted outside:** the staff alert queue still counts only case items, as `staff.alert` counts cases.
- **Later:** the SMS gateway failover, and unseal requests waiting (a case item).

`tests/Database/StaffSystemAlertsTest.php` covers it.

## Unseal requests waiting in the staff notification centre (issue #210)
Migration `2026_12_10_006000_list_unseal_requests_waiting.php` adds pending unseal requests to `messaging.staff_notice_items` (notifications.md §6; Q73). Its `down()` puts back the earlier function, byte for byte.

- **The item:** `approval_waiting`, with the case, its reference and the time of the request. It holds no reason, legal basis or name.
- **Who sees it:** each person who could decide the request now. All of these must hold:
  - They can see the case and are not excluded from it.
  - They hold, in force and with an active account, the supervisor or DPO role whose decision is still missing.
  - They did not make the request.
  - They have not decided it in either role.
- **How long:** as long as the request is pending, as for other approvals waiting.
- **Staff alerts:** the queue counts it with the other approvals waiting, and leaves out a case the person is excluded from or cannot see.

`tests/Database/StaffNoticeUnsealTest.php` covers it.

## Translator queue items in the staff notification centre (issue #212)
Migration `2026_12_10_006100_list_translator_items.php` adds `translation_waiting` items to `messaging.staff_notice_items` (notifications.md §6; Q66, Q74). Its `down()` puts back both functions it changes, byte for byte.

- **Which requests:** those in `cases.translation_queue()`, as the translator sees them: open, for a language the person translates, on a case they are not excluded from, with the text still there.
- **The item:** no case and no reference, as Q66 hides the case from translators; only the time of the request. It is listed for as long as the request is open.
- **Staff alerts:** `messaging.queue_staff_alerts_at` counts each such item as one, beside the distinct cases of the other items. A daily digest counts it while it waits, as it does an assignment.
- **The action:** `ListStaffNotices` returns it with `case_id` and `reference` null.

`tests/Database/StaffNoticeTranslationTest.php` covers it.

## Evidence added by staff (issue #214)
Migration `2026_12_10_006200_create_staff_evidence_upload.php` adds `evidence.staff_add_evidence(...)`, for `gms_staff` only (staff-console-map.md §3.2; ADR-0011; Q75), and `evidence.staff_file_cap()`, which returns 50.

- **Who:** the officer with the open assignment on the case and an active account, acting as `case_officer`; otherwise a supervisor in force (`sla.staff_acts_as`). Both must see the case and not be excluded from it. Anyone who cannot see the case is told it does not exist.
- **What:** a `file` or a `paper_scan`, never a voice note. A closed case takes none.
- **How many:** up to 50 files uploaded by staff per case, counted apart from the citizen's 3.
- **Records:** the item, an `uploaded` custody event naming the person, and an `evidence.uploaded` audit event with their role, the kind, type and size, and the source address. The file name is never in the audit.
- **The action:** `App\Actions\Evidence\UploadEvidence` checks the type and size, encrypts the file and its name, puts it in quarantine, records it, and queues the scan after commit. If the database refuses, the stored object is deleted.
- **Later:** the Evidence tab list, and narrowing `OpenEvidence` to the assigned officer and supervisors.

`tests/Database/StaffEvidenceUploadTest.php` covers it.

## Who opens evidence (issue #216)
Migration `2026_12_10_006300_limit_evidence_opening.php` narrows `evidence.record_access` (staff-console-map.md §3.2; ADR-0011; Q76). Its `down()` puts back the earlier function, byte for byte.

- **Who opens a file:** the officer whose assignment on the case is open and whose account is active, a supervisor in force, or the appellate officer who holds the case's appeal while that role is in force.
- **Everyone else** who can see the case is refused (42501) before any custody event, audit event or step-up grant is spent. Anyone who cannot see the case is still told there is no such evidence.
- **The actions:** `OpenEvidence` turns the refusal into `EvidenceAccessRefused`. `App\Actions\Evidence\ListCaseEvidence` lists the Evidence tab to everyone who can see the case, in upload order: kind, type, size, hash, scan status, safe copy, shredded, and who added it. It reads through the staff row security and never returns the file name or a storage key.

`tests/Database/CaseEvidenceTabTest.php` covers it.

## Conflict-of-interest declarations (issue #218)
Migration `2026_12_10_006400_create_conflict_declarations.php` adds `cases.conflict_declarations` and two functions for `gms_staff` (domain-model.md §5 rule 5; staff-console-map.md C11; Q77).

- **`cases.declare_conflict(case, reason, ip)`:** anyone who can see the case declares, with a reason of 1 to 1000 characters. The declaration and a `case_exclusions` row (source `declaration`) are written together, so the case is hidden from the declarer at once. One open declaration per person and case.
- **`cases.clear_conflict(declaration, reason, ip)`:** a supervisor in force who can see the case, with a reason and a step-up for `conflict.clear` on the case. It removes only that `declaration` exclusion row. The declarer cannot clear their own: they no longer see the case, and the table refuses it.
- **The table:** never deleted, and cleared once; nothing else changes.
- **Reading:** through RLS, a person reads their own declarations, and a supervisor reads the declarations on the cases they can see.
- **Audit:** `conflict.declared` and `conflict.cleared` on the case, without the reasons.
- **The actions:** `App\Actions\Cases\DeclareConflict`, `ClearConflict` and `ListConflictDeclarations`.
- **Rollback:** `down()` also removes the `declaration` exclusion rows, which only this migration's functions write.
- **Later:** declarations about an official (with a case's reported parties), and telling supervisors of a new declaration.

`tests/Database/ConflictDeclarationTest.php` covers it.

## Linked cases (issue #220)
Migration `2026_12_10_006500_create_case_links.php` adds `cases.case_links` and two functions for `gms_staff` (staff-console-map.md C08; data-model.md §3.1; Q78).

- **The table:** links of kind `link` only, with no direction; one open link per pair of cases. Never deleted; removed once, with a reason. A merge is already `cases.primary_case_id` (T21).
- **`cases.link_cases(case, other, reason, ip)`:** a supervisor in force who can see both cases, neither tombstoned, with a reason of 1 to 1000 characters. A case is never linked to itself.
- **`cases.unlink_cases(link, reason, ip)`:** the same kind of supervisor, who can see both cases, with a reason. The pair may be linked again afterwards.
- **Audit:** `case.linked` and `case.unlinked`, on both cases, without the reason.
- **Reading:** through RLS, a link only when the person can see both of its cases, so a link never shows that a hidden case exists.
- **The actions:** `App\Actions\Cases\LinkCases`, `UnlinkCases` and `ListLinkedCases`, which lists a case's open links, oldest first, with the other case's reference and state.

`tests/Database/CaseLinkTest.php` covers it.

## A case's sensitivity (issue #222)
Migration `2026_12_10_006600_create_sensitivity_changes.php` adds `cases.sensitivity_changes` and `cases.set_sensitivity` for `gms_staff` (staff-console-map.md C06; domain-model.md §3 rule 5; Q79).

- **The levels:** `normal`, then `sensitive`, then `sea_sh` and `senior_official` side by side (`cases.sensitivity_rank`, for the owner's functions only).
- **`cases.set_sensitivity(case, sensitivity, reason, ip)`:** for a case the person can see, in any state, never tombstoned. Raising needs a triage officer, an officer or someone above them. Lowering, or moving between `sea_sh` and `senior_official`, needs a supervisor or someone above them and a step-up for `case.sensitivity_lower` on that case. The level the case already has is refused. Every change has a reason of 10 to 2000 characters.
- **The table:** one row per change, with both levels, who, in which role and why. Never changed or deleted; the reason is cleared when the case is tombstoned.
- **Audit:** `case.sensitivity_changed`, with the two levels and no text.
- **The independent queue:** a `senior_official` case is seen only by independent-queue staff (`cases.staff_can_see`), so whoever raises it may lose sight of it at once, and only an independent-queue supervisor lowers it again.
- **The actions:** `App\Actions\Cases\SetSensitivity` and `ListSensitivityChanges`, which lists a case's changes oldest first.

`tests/Database/SensitivityTest.php` covers it.

## Suspected duplicates (issue #224)
Migration `2026_12_10_006700_create_duplicate_suspicions.php` adds `cases.duplicate_suspicions` and two functions for `gms_staff` (staff-console-map.md C06; domain-model.md §1, §3; Q80).

- **The table:** a suspected case and its original, who marked it, in which role and why. At most one open suspicion per pair, whichever way round. Never deleted; cleared once, with a reason.
- **`cases.mark_duplicate_suspected(case, original, reason, ip)`:** triage, the officer or their seniors, who can see both cases. The suspected case is open; the original may be in any state; neither is tombstoned. The reason has 1 to 1000 characters. The case gets the flag `duplicate_suspected` in `cases.cases.flags`.
- **`cases.clear_duplicate_suspicion(suspicion, reason, ip)`:** a supervisor or above, who can see both cases, in any state of the case. The flag goes once the case has no open suspicion left; other flags are kept.
- **Audit:** `case.duplicate_suspected` and `case.duplicate_cleared`, on the suspected case only, without the reason.
- **Reading:** through RLS, a suspicion only when the person can see both of its cases.
- **The actions:** `App\Actions\Cases\MarkDuplicateSuspected`, `ClearDuplicateSuspicion` and `ListDuplicateSuspicions`, which lists a case's open suspicions, either way round, oldest first, with the other case's reference and state.

`tests/Database/DuplicateSuspicionTest.php` covers it.

## Reported parties and exclusions (issue #226)
Migration `2026_12_10_006800_create_case_parties.php` adds `cases.case_parties`, `cases.refresh_exclusions` and two functions for `gms_staff` (domain-model.md §5; data-model.md §3.1 and §5.2; Q35; Q81).

- **The table:** an office a case is about, with its official, or "unknown official" (`official_id` NULL, `is_unknown_official` true). One open party per case and official, and one open unknown official per case and office. Never deleted; removed once, with a reason.
- **`cases.refresh_exclusions(case)`:** for the owner's functions only. Derives the case's `reported_official` exclusions (the named officials' staff accounts) and `line_manager` exclusions (the staff accounts of officials in the position directly above). It drops the rows no longer derived, keeps the rest with their `created_at`, and never touches `declaration` or `manual` rows.
- **`cases.add_party(case, office, official, ip)`:** triage, the officer or their seniors, who can see the case, never a tombstoned one. The official is in that office. The exclusions are refreshed at once, so the person adding may lose sight of the case.
- **`cases.remove_party(party, reason, ip)`:** a supervisor or above, who can see the case, with a reason of 1 to 1000 characters and a step-up for `case.party_remove`.
- **The directory:** adding an official, linking one to a staff account, moving one, or changing a position's line manager refreshes every case that names an official.
- **Audit:** `case.party_added` and `case.party_removed`, on the case, without names or the reason.
- **The actions:** `App\Actions\Cases\AddReportedParty`, `RemoveReportedParty` and `ListReportedParties`, which lists a case's open parties, oldest first, with the office's and the official's names.

`tests/Database/ReportedPartyTest.php` covers it.

## Conflict declarations about an official (issue #228)
Migration `2026_12_10_006900_create_official_conflict_declarations.php` lets a declaration name an official instead of a case, and makes the `declaration` exclusions derived (domain-model.md §5 rules 1, 3 and 5; data-model.md §3.1; Q77; Q82).

- **The table:** `cases.conflict_declarations` names a case or an official (`official_id`), never both (CHECK). One open declaration per person and official. The guard keeps the official, as it keeps the case.
- **`cases.refresh_exclusions(case)`:** now also derives the case's `declaration` exclusions: everyone with an open declaration on the case, and everyone with an open declaration about an official the case names as an open party. It still never touches `manual` rows.
- **`cases.declare_conflict_about_official(official, reason, ip)`:** any member of staff, about any official in the directory, with a reason of 1 to 1000 characters. It refreshes every case naming the official, so the declarer loses sight of them at once; naming the official on a case later excludes them too.
- **`cases.clear_conflict(declaration, reason, ip)`:** now clears both kinds and refreshes the cases concerned. For a declaration about an official: a supervisor in force whose scope covers the official's office (`cases.staff_covers_official`), with a step-up for `conflict.clear` that names no case.
- **Reading:** supervisors also read, through RLS, the declarations about the officials their scope covers.
- **Locks:** both functions lock the official's row. Naming a party takes a key share on it, so a declaration and a new party never miss each other.
- **Audit:** `conflict.declared` and `conflict.cleared`, without a case and without the reason.
- **The actions:** `App\Actions\Cases\DeclareConflictAboutOfficial`; `ClearConflict`, and `ListConflictDeclarations`, which adds `official_id` and `official_name` and can filter by official.

`tests/Database/OfficialConflictTest.php` covers it.

## Filing at a desk (issue #230)
Migration `2026_12_10_007000_create_assisted_intakes.php` adds the `intake` schema, for `gms_staff`, and assisted and paper filing (staff-console-map.md C14; domain-model.md §6 M1; FM-003; threat-model.md TM-5.7; Q83).

- **`intake.create_case(...)`:** the body of T1, moved out of `citizen.register_case` unchanged, with the channels allowed and the actor of the audit event as arguments. For the owner's functions only.
- **`citizen.register_case(...)`:** calls it with the citizen channels and a citizen actor, so the citizen site files exactly as before, and still never on `assisted` or `paper`.
- **`intake.register_assisted_case(submission, lookup, pin, vault, office, free notice, ip)`:** an intake clerk in force (`intake_clerk`) whose scope covers the office, after confirming the free-of-charge notice, on the `assisted` or `paper` channel. Anonymous or confidential, as on the citizen site. The T1 audit event names the clerk and their role. It returns the case, reference and notice tag, and no proof.
- **`intake.assisted_intakes`:** the clerk, their role, the office and the notice (CHECK true); one per case; never changed or deleted. Staff read it, through RLS, when they see the case. A new case has no lead office, so an office-scoped clerk no longer sees the case they filed.
- **The receipt:** `App\Actions\Intake\RegisterAssistedCase` makes it, as `RegisterCase` does, and returns it in `AssistedRegistration` for the citizen alone (handset or slip printed face down). The database keeps only its HMAC. `SealIdentity` seals a confidential filer for both actions.
- **The form:** `Submission` takes `atDesk: true` for the desk channels; without it, only the citizen channels.

`tests/Database/AssistedIntakeTest.php` covers it.

## Handing a case to another officer (issue #232)
Migration `2026_12_10_007100_create_officer_handovers.php` lets a supervisor move an accepted case to another officer of the same office (staff-console-map.md C05; data-model.md §3.1 `assignments`; Q57; Q77; Q84).

- **`cases.hand_over_case(case, officer, reason, ip)`:** for `gms_staff`. A supervisor in force, or the independent queue handler, who sees the case and is not excluded from it. The case needs an accepted officer to replace, in any state from T5 on, closed included (Q57). The new officer is active, holds `case_officer` or `independent_queue_handler` in force, is not the same officer, and sees the case under `cases.staff_can_see` (scope, the independent queue, exclusions). The reason is 1 to 1000 characters. The open assignment ends and a new one opens in the same office, accepted at the same moment; the state, the lead office and the SLA clocks do not change. Audited on the case as `case.officer_handed_over`, with no data.
- **`cases.officer_handovers`:** from which assignment to which, who handed it, their role, why and when. Each assignment is handed from, and to, at most once. Never changed or deleted; the reason is cleared when the case is tombstoned. Staff read it, through RLS, when they see the case.
- **The actions:** `App\Actions\Cases\HandOverCase` maps refusals as the transitions do (`CaseNotFound`, `TransitionNotAllowed` when nobody has accepted the case, `InvalidArgumentException` for the officer or the reason, `TransitionRefused` for the role). `ListCaseAssignments` lists the case's assignments with the officer's name and, for a handed-over one, who handed it and why.

`tests/Database/OfficerHandoverTest.php` covers it.

## Who a case can be handed to (issue #512)

Migration `2026_12_10_014400_create_handover_candidates.php` (staff-console-map.md C05; Q84):
- **`cases.handover_candidates(case)`**, for `gms_staff`: the officers `cases.hand_over_case` accepts, by name:
  - active staff with `case_officer` or `independent_queue_handler` in force;
  - who see the case under the same rules as everyone (never an excluded person; a senior-official case only for the independent queue);
  - other than the officer who has it.
- The caller must see the case (P0002 otherwise) and act as a supervisor or the independent queue handler (42501). The case must have an accepted officer (55000). It returns the id and the name only.
- It runs as SECURITY DEFINER, because staff read only part of `access.staff_users` and `access.role_assignments`. It is VOLATILE, because it sets `app.staff_id` to each candidate in turn to ask `cases.staff_can_see`, as `cases.hand_over_case` does, and sets it back.
- **App:** `ListHandoverCandidates`; the C05 page's "Hand the case to another officer" offers these officers.

`tests/Database/HandoverCandidatesTest.php` and `tests/Staff/CaseHandoverPageTest.php` cover it.

## A case handed to me in the staff notification centre (issue #234)
Migration `2026_12_10_007200_list_handover_items.php` adds `case_handed_over` items to `messaging.staff_notice_items` (notifications.md §6; Q84, Q85). Its `down()` puts the function back, byte for byte.

- **Who:** the officer a case was handed to (`cases.officer_handovers`, #232), while they still hold that assignment and see the case. Handed on again, the item moves to the next officer.
- **The item:** the case and its reference, at the moment of the handover. It shows for 30 days, like the other dated items.
- **Staff alerts:** `messaging.queue_staff_alerts_at` reads the same feed, so an immediate or daily alert counts the case, unchanged.
- **The action:** `ListStaffNotices` returns it as `StaffNoticeKind::CaseHandedOver`.

`tests/Database/StaffNoticeHandoverTest.php` covers it.

## What a resolution proposal says to the citizen (issue #236)
Migration `2026_12_10_007300_add_resolution_texts.php` completes `cases.resolution_proposals` (domain-model.md T11 and §8 rule 4; data-model.md §3.1; staff-console-map.md C09; FM-046; Q86).

- **The columns:** `citizen_explanation` (1 to 4000 characters), `explanation_locale` (the case's `locale`), `corrective_action` (1 to 2000) and `root_cause_code` (optional; lower-case letters, digits and underscores, at most 64; the list comes with C16). The three texts are present together or not at all.
- **`cases.propose_resolution(case, role, outcome, explanation, corrective action, root cause, ip)`:** for `gms_staff`. T11 through `cases.staff_transition`, so visibility, the role, the state and the outcome code are checked as for every transition, then the texts, trimmed, on the new proposal. A case with no `locale` is refused (55000). Bad texts are refused (22023) and nothing is kept.
- **At commit:** a deferred constraint trigger, `resolution_proposals_have_texts`, refuses a proposal without its texts (23514). T11 through `cases.staff_transition` alone, or any other path, no longer commits.
- **Never changed:** the texts and the code are set once, together, while the proposal is open; the decision (T12, T13) leaves them as written. The tombstone clears the three texts and keeps the code.
- **The actions:** `App\Actions\Cases\ProposeResolution` maps refusals as the transitions do. `ListResolutionProposals` lists a case's proposals, oldest first, with the names of who proposed and who decided.

`tests/Database/ResolutionTextsTest.php` covers it.

## The approved resolution on the citizen's case page (issue #238)
Migration `2026_12_10_007400_show_resolutions.php` adds the approved resolution to `citizen.case_view` (domain-model.md T12, §1.5 P4; screen A17; Q86, Q87). Its `down()` puts back the function of `2026_12_10_004600`, byte for byte. `ViewCase` and `GET /api/v1/cases/{caseId}` return it as `resolution`:

- **`outcome`:** the outcome code. The client gives it a label.
- **`explanation` and `language`:** what the officer wrote for the filer, in the case language, as approved (Q86).
- **`corrective_action`:** what the office will correct.
- **`resolved_on`:** the local date (Africa/Addis_Ababa, Gregorian) of the approval.
- **When:** the filer's own latest approved proposal, while the case is resolved, under appeal, closed after rating or closed after a dismissed appeal. Null before approval, once an upheld appeal or a reopening sends the case back to work, on a withdrawn case and on a merged case.
- **Never shown:** who proposed or approved it, and the root-cause code.

`tests/Database/CitizenResolutionTest.php` covers it, with the key lists in `tests/Database/CaseApiTest.php`, `tests/Database/ReceiptCredentialTest.php` and `tests/Database/SlaExpectedDateTest.php`.

## The audit log page (issue #240)
Migration `2026_12_10_007500_create_audit_log_query.php` adds the auditor's queries for C20 (staff-console-map.md C20; domain-model.md §7 Auditor; ADR-0023; Q88).

- **`audit.search_events(actor, case, action, from, to, before, limit)`:** for `gms_staff`, refused (42501) unless `audit.staff_reviews_audit()`. Every filter is optional. `action` matches exactly or as a prefix before a dot (`case` finds `case.note_added`, not `casefile.opened`). `from` is included, `to` is left out. Newest first, `limit` 1 to 200 (22023 otherwise), and `before` takes the last id of the page before.
- **`audit.export_events(from, to, actor, case, action)`:** the same filters, oldest first, for a range of at most 31 days (22023 otherwise). It spends a step-up grant for `audit.export` with no case (42501 without one) and refuses more than 10 000 events (54000). A refused export keeps the grant, since nothing commits.
- **As the caller:** both are `SECURITY INVOKER`, so the `staff_read` policy on `audit.events` decides. A case's events show only while the reviewer sees the case: never on a case they are excluded from, nor, for a DPO scoped to offices, on another office's case. Neither returns the hashes; the chain's status is the verify job's (D17).
- **The actions:** `App\Actions\Audit\SearchAuditLog` returns the rows with `data` decoded. `ExportAuditLog` returns CSV with a header line, and writes `audit.exported` with the range, the filters and the number of rows in the same transaction. Refusals become `AuditLogRefused`, `StepUpRequired`, `InvalidArgumentException` or `AuditExportTooLarge`.

`tests/Database/AuditLogQueryTest.php` covers it.

## Searching cases (issue #242)
Migration `2026_12_10_007600_create_case_search.php` adds the staff case search for C04 (staff-console-map.md C04; data-model.md §7; ADR-0005; Q89). It installs `pg_trgm` in `public` if it is not there, as data-model.md §1 allows; the owner holds `CREATE` on the database for it (`database/sql/roles.sql`).

- **`cases.search_fold(text, language)`:** NFC and lower case; for `am`, the homophone letters in all seven orders fold to one (ሐ, ኀ, ኸ → ሀ; ሠ → ሰ; ዐ → አ; ፀ → ጸ). Harari, Afaan Oromoo, English and `und` are not folded (Q19). `IMMUTABLE`: a change means rebuilding the column.
- **`cases.cases.description_search`:** a stored generated column, `search_fold(description, description_language)`, so it follows the description, the tombstone included. Indexes: `cases_description_search_words` (`to_tsvector('simple', …)`) and `cases_description_search_parts` (`gin_trgm_ops`). References and receipts are not in it.
- **`cases.search_cases(query, state, office, limit)`:** for `gms_staff`, as the caller. The query is trimmed, 2 to 200 characters; the limit 1 to 100 (22023 otherwise). A case whose reference is the query, upper-cased, ranks 3; otherwise the description's words (`plainto_tsquery('simple', …)`), a part of a word (`LIKE`, with `%`, `_` and `\` taken as themselves) or a near spelling (`<%`) match, the query lower-cased and, against Amharic text, also folded. Hits rank by `ts_rank` plus `word_similarity`, each against the query as the case's language folds it. Then the newest first. Optional filters: the state and the lead office.
- **No hidden hits:** `cases.cases`'s policy decides, so a case the person does not see, or is excluded from, gives no hit. No case text is returned.
- **The action:** `App\Actions\Cases\SearchCases` returns the id, reference, state, lead office, filing time, what matched (`reference` or `description`) and the rank, and turns 22023 into `InvalidArgumentException`.

`tests/Database/CaseSearchTest.php` covers it.

## The audit integrity page (issue #244)
Migration `2026_12_10_007700_create_chain_checks.php` keeps every check of the audit chain for D17 (staff-console-map.md D17; data-model.md §8; Q90).

- **`audit.chain_checks`:** when, who (`checked_by`; NULL for the nightly job), the chain's last event, the events checked, the first bad event and its problem, the anchors and the anchors that fail, and `sound`, generated from those. Append-only: updates, deletes and truncation are refused (42501), the owner's too. Auditors and the DPO in force read it; nobody inserts but the functions below.
- **`audit.record_chain_check(statement problems)`:** for `gms_worker`, the nightly job. **`audit.check_chain_now(statement problems)`:** for `gms_staff`, refused (42501) unless the person is an auditor or the DPO in force. Both run `audit.verify()` and `audit.verify_anchors()` themselves and store the result with the caller's own list of anchors whose signed statement fails (22023 if it is not a list of texts), then write `audit.chain_checked` with the check, the last event and `sound`.
- **`audit.integrity_status()`:** for an auditor or the DPO in force (42501 otherwise): the chain's last event, the last check, the last anchor, the events since it, and `audit.partitioned_through()`.
- **The worker reads the anchors:** `worker_read` on `audit.chain_anchors` lets `gms_worker` read them, so the nightly signature check sees them; before, only reviewers had a policy, so as `gms_worker` it saw none.
- **The actions:** `VerifyAuditChain` (the `gms:audit-verify` command) now stores its check and returns it with `checkId`. `CheckAuditChainNow` runs it for a reviewer, and `ShowAuditIntegrity` returns the status. Refusals become `AuditLogRefused`.

`tests/Database/AuditIntegrityTest.php` covers it, with `tests/Database/AuditAnchorTest.php`.

## The executive dashboard (issue #246)
Migration `2026_12_10_007800_create_executive_dashboard.php` builds the facts behind C17 and the one function that reads them (staff-console-map.md C17; data-model.md §3.8; Q91).

- **`analytics.case_facts`:** one row per case: a keyed hash of its id (`case_key`), the month it was filed (Addis Ababa time), woreda, lead office, category, channel, state, whether it is closed and in how many days, whether its latest resolution clock met its original deadline, whether it was appealed, its rating, and whether it is open at L3. No text, no identity, no exact date. Merged duplicates are left out. The hash key is in `analytics.fact_key`, which no runtime role reads; no runtime role reads the facts either, nor `analytics.facts_built` (when they were last rebuilt).
- **`analytics.refresh_case_facts()`:** for `gms_worker`. Rebuilds every fact from the case tables and returns how many; `gms:analytics-refresh` runs it nightly at 03:40.
- **`analytics.dashboard(from, to, by)`:** for `gms_staff`, refused (42501) unless the person is the President's Office viewer (`president_office_viewer`, region scope) or an office head (`office_head`, office scope) in force and active. One row per month, from the month of `from` to the month of `to` (1 to 24 months, else 22023), and per group: `region`, each office, each woreda or each channel (else 22023). An office head counts only the cases led by their offices, and sees only their offices' rows. Each row has the cases filed, still open and open at L3; the on-time rate, median days to close, appeal rate and mean rating; and when the facts were built.
- **k = 5:** a count under 5 is null, zero included, and every office (active or not), woreda and channel has a row, so a row never says whether a case exists. When only one count in a month's column is hidden, the smallest shown count of that column is hidden too, so the hidden one cannot be worked out from the region's total. A rate is null over fewer than 5 cases. Closed counts are not given, so filed minus open gives nothing.
- **Access:** `gms_staff` has USAGE on `analytics` for the function only, and no right on its tables. `gms_report` keeps the schema for the open data of A28 (v1.1).
- **The actions:** `ShowExecutiveDashboard` returns the cells and when the facts were built; refusals become `DashboardRefused`, a bad range or grouping `InvalidArgumentException`. `RefreshCaseFacts` runs the rebuild.

`tests/Database/ExecutiveDashboardTest.php` covers it.

## Declaring and ending a shutdown (issue #248)
No migration: the staff site's actions for D05 over the functions of "SLA policies, holidays and shutdowns" (sla-escalation.md §7; Q25).

- **`DeclareShutdown`:** the kind (`internet`, `sms` or `both`), when it began (now if not given; at most 72 hours back, never ahead), the reason (10 to 2000 characters) and the public note key (`sla.shutdown.<kind>` if not given), through `sla.declare_shutdown` with the source IP. It needs a fresh step-up for `sla.shutdown_declare`.
- **`EndShutdown`:** the open shutdown's id, when it ended (now if not given; after it began, at most 72 hours back) and the reason, through `sla.end_shutdown`. It needs a fresh step-up for `sla.shutdown_end`.
- **Errors:** someone who is not the Grievance Office head or a named deputy gets `ShutdownRefused`; a missing step-up `StepUpRequired` with its action; a shutdown that is not open `ShutdownNotFound`; a second open shutdown `ShutdownAlreadyDeclared`; a bad kind, time, reason or note key `InvalidArgumentException`.
- **`ListShutdowns`:** for any staff member (the declarations hold no case data): the open one first, then by start, newest first, 1 to 200, with who declared and ended each.

`tests/Database/ShutdownActionsTest.php` covers the actions; `tests/Database/SlaCalendarTest.php` covers the rules.

## Granting and ending staff roles (issue #250)
Migration `2026_12_10_007900_create_role_requests.php` (staff-console-map.md D11; data-model.md §3.7, §5.2; Q92).

- **`access.role_catalogue`:** every role of domain-model.md §7, the scope kinds it takes and whether it gives a case scope. Staff read it.
- **`access.role_requests`:** a grant asked for by one administrator and approved or rejected by another, never the person it is for (`role_requests_not_for_self`, `role_requests_four_eyes`). One pending request per person, role and scope. A rejection has a reason; an approval has its assignment.
- **`access.role_ends`:** who ended an assignment, when and why.
- **`access.request_role`, `access.decide_role_request`, `access.end_role`:** SECURITY DEFINER, for `gms_staff`, for an active administrator in force (`access.staff_administers()`). Each needs a fresh step-up (`access.role_request`, `access.role_approve`, `access.role_end`) and appends `access.role_requested`, `access.role_granted` or `access.role_request_rejected`, or `access.role_ended` to the audit chain. An approval makes the assignment in force from then, with `granted_by` the requester and `approved_by` the approver; ending sets `valid_to` to now.
- **`access.refresh_staff_scopes`:** not granted; rebuilds the person's `access.staff_scopes` from their assignments in force in the same transaction: a region role that gives a case scope gives a regional scope (NULL office), an office role its office, a unit role its unit's office. The role-change trigger of issue #47 ends the person's sessions.
- **Reads:** requests and ends are read by administrators only, through RLS.
- **App:** `RequestRole`, `DecideRoleRequest`, `EndRole` and `ListRoleRequests` (pending first, oldest first; then decided, newest first). Errors: `RoleChangeRefused` (not an administrator, or the requester or the person deciding), `StepUpRequired`, `RoleChangeNotFound` (no such pending request, role in force or active person), `RoleChangeNotAllowed` (already held or waiting, or the person left) and `InvalidArgumentException` (a role, scope or reason it cannot take).

`tests/Database/RoleGrantsTest.php` covers it.

## Feature flags and AI kill switches (issue #252)
Migration `2026_12_10_008000_create_feature_switches.php` (staff-console-map.md D13; ADR-0012; ADR-0016; Q93).

- **`config.feature_flags`:** `locale.so`, `intake.voice_notes`, `citizen.fayda_sign_in` and `public.statistics`, plus the locked channel flags `channel.telegram`, `channel.push`, `channel.foreign_email` and `channel.foreign_sms`. All are off at launch. A locked flag cannot be on (`feature_flags_locked_stays_off`); only a migration, after an ADR, a DPIA entry and counsel (LEG-12), unlocks one.
- **`ai.capability_switches`:** one row per capability (`category`, `office`, `duplicate`, `spam`, `redaction`, `language_hint`, `translation`, `transcription`) and language (`har`, `om`, `am`, `en`), all off. Harari translation and transcription can never be on (`capability_switches_harari_human_only`; ADR-0012 rule 5).
- **`config.set_feature_flag`, `ai.set_capability_switch`:** SECURITY DEFINER, for `gms_staff`, for an active administrator in force. A reason of 10 to 2000 characters. Turning on needs a fresh step-up (`config.feature_enable`, `ai.capability_enable`) and, for a switch, one language; turning off needs none and, for a switch, may cover every language (no locale). A change that changes nothing is not kept. Each change is kept in `config.feature_flag_changes` or `ai.capability_switch_changes` (read by administrators only) and appended to the audit chain as `config.feature_flag_changed` or `ai.capability_switch_changed`.
- **Reading:** `config.feature_enabled(key)` and `ai.capability_enabled(capability, locale)` for the staff site and the worker; `citizen.feature_enabled(key)` for the citizen site, for `locale.*`, `intake.*`, `citizen.*` and `public.*` flags only. Anything unknown is off. Any staff member reads both tables.
- **App:** `SetFeatureFlag`, `SetCapabilitySwitch` and `ListFeatureSwitches`. Errors: `FeatureChangeRefused` (not an administrator), `StepUpRequired`, `FeatureNotFound`, `FeatureLocked` (a locked flag, or Harari translation or transcription) and `InvalidArgumentException`.

`tests/Database/FeatureSwitchesTest.php` covers it.

## Categories (issue #254)
Migration `2026_12_10_008100_create_categories.php` (staff-console-map.md D03; screen-index.md A07; Q94).

- **`config.categories`:** a stable `key` (`^[a-z][a-z0-9_]{1,62}$`, unique, never changed), `parent_id`, an English `name` (trimmed, 2 to 160 characters), `routing_office_id`, `default_sensitivity` (`normal`, `sensitive`, `sea_sh`, `senior_official`), `sort_order` (0 to 9999) and `active`. The trigger `config.check_category` refuses a changed key, a routing office that is not active when set or changed, a loop, and a tree deeper than three levels. Nothing deletes a category; it is made inactive.
- **Who edits:** an active content owner in force inserts and updates through RLS (`directory.staff_acts_as('content_owner')`), with column grants that leave out `id` and, on update, `key`. Staff and the worker read every category.
- **Audit:** `config.audit_category_change` appends `config.category_created` or `config.category_updated` (only when something changed), with the changes as data and the subject `config.categories:<id>`.
- **Translations:** `name` is on the reference-translation allow-list (`config.reference_fields`), so translators and language reviewers use `config.edit_reference_translation` and `config.approve_reference_translation`. `config.category_translation_state(id, english, locale)` gives `approved`, `draft`, `stale` or `missing` for the staff list.
- **Citizen site:** `citizen.categories(locales)` gives the tree of categories active along their whole chain, in order, with each name in the first language of `locales` that has an approved translation of the current English, otherwise English.
- **Notices:** category names and their approved translations are denied words for outside notices (`LintNoticeTemplates`).
- **App:** `CreateCategory`, `UpdateCategory`, `ListCategories` and `CitizenDirectory::categories`. Errors: `CategoryChangeRefused` (not a content owner), `CategoryKeyTaken`, `CategoryNotFound` and `InvalidArgumentException`.
- **Later:** foreign keys from `cases.category_id` and `sla.sla_policies.category_id`, filing only under an active leaf, and the questionnaire link (D04).

`tests/Database/CategoriesTest.php` covers it.

## Questionnaires (issue #256)
Migration `2026_12_10_008200_create_questionnaires.php` (staff-console-map.md D04; screen-index.md A08; Q95).

- **`config.questionnaires`:** a stable `key` and an English `name`. **`config.questionnaire_versions`:** a numbered `schema`, with `status` `draft`, `published` or `retired`. At most one draft and one published version per questionnaire (partial unique indexes).
- **The schema:** `{"fields": [...]}`, 1 to 50 fields. Each field has a `key`, a `type` (`text`, `choice`, `date`, `yes_no`, `office`), a trimmed `label` of 1 to 200 characters, optional `help` (1 to 500) and `required`, 2 to 30 `options` (`key`, `label`) for a choice only, and an optional `show_if` (`field`, `equals`) on an earlier choice (one of its options) or yes/no field (true or false). `config.questionnaire_schema_problem(schema)` names the first problem; the `questionnaire_versions_schema_sound` check uses it.
- **Never changed:** the trigger `config.keep_published_questionnaire` refuses any change to a published version except retiring it, any change to a retired one, a draft retired without being published, a version moved to another questionnaire or renumbered, and deleting anything but a draft.
- **Writes:** `config.create_questionnaire(key, name, schema, ip)`, `config.save_questionnaire_draft(questionnaire, schema, ip)` (changes the draft, or starts the next version) and `config.publish_questionnaire(questionnaire, ip)` (retires the published version). SECURITY DEFINER, for `gms_staff`, for an active content owner in force; each is on the audit chain as `config.questionnaire_created`, `config.questionnaire_draft_saved` or `config.questionnaire_published`. Staff and the worker read both tables and write neither.
- **Categories:** `config.categories.questionnaire_id`; `UpdateCategory` sets it. `citizen.category_questionnaire(category)` gives the citizen site the published version (id and schema) for a category active along its whole chain.
- **App:** `CreateQuestionnaire`, `SaveQuestionnaireDraft`, `PublishQuestionnaire`, `ListQuestionnaires` and `CitizenDirectory::categoryQuestionnaire`. Errors: `QuestionnaireChangeRefused`, `QuestionnaireNotFound`, `QuestionnaireKeyTaken`, `NoQuestionnaireDraft` and `InvalidArgumentException` (with the schema problem in the database's words).
- **Later:** translated labels (part b), and checking a case's answers against its version at filing (part c).

`tests/Database/QuestionnairesTest.php` covers it.

## Questionnaire texts (issue #258)
Migration `2026_12_10_008300_create_questionnaire_texts.php` (staff-console-map.md D04; screen-index.md A08; Q96).

- **Keys:** each text of a version is `<field>.label`, `<field>.help` or `<field>.option.<option>`. `config.questionnaire_text_keys(version)` lists them with their English, in form order (owner only).
- **`config.questionnaire_texts`:** one translation per version, key and language (`har`, `om`, `am`), trimmed, 1 to 500 characters, with the English it was made from (`source_text`), `draft` or `approved`, and a second person to approve (`questionnaire_texts_second_person`, `questionnaire_texts_approval_complete`). Staff and the worker read it; nobody writes it directly.
- **Writes:** `config.edit_questionnaire_text(version, key, locale, text, ip)` for a translator or language reviewer for the language, and `config.approve_questionnaire_text(version, key, locale, ip)` for a different language reviewer, only while the English is the one translated. On the audit chain as `translation.questionnaire_edited` and `translation.questionnaire_approved`.
- **Reading:** `config.questionnaire_text_states(version, locale)` gives each key with its English, its translation and `approved`, `draft`, `stale` or `missing`, for staff. `citizen.questionnaire_texts(version, locales)` gives the citizen site the approved, current texts of a published or retired version, each in the first language of the chain.
- **App:** `ManageQuestionnaireTexts` (`edit`, `approve`, `states`) and `CitizenDirectory::questionnaireTexts`.

`tests/Database/QuestionnaireTextsTest.php` covers it.

## Questionnaire answers (issue #260)
Migration `2026_12_10_008400_check_questionnaire_answers.php` (screen-index.md A07, A08; data-model.md §3.3; Q97).

- **The version:** trigger `check_case_questionnaire` on `cases.cases`. A case filed with `questionnaire_version_id` names an active category whose questionnaire has that version published; a case whose known category asks a published questionnaire carries that version; the version never changes afterwards.
- **Each answer:** trigger `check_case_answer` on `cases.case_answers`, through `cases.answer_problem(schema, key, value)`. The key is a question of the version and the value fits its type: a trimmed text of 1 to 2000 characters, an option key, a date not in the future, true or false, or the id of an active office. No answer is added or changed once the case has its receipt.
- **Complete:** trigger `check_filed_answers` on `identity.receipt_cases`, the last step of every filing, through `cases.answers_complete_problem(case)`: each shown required question is answered, and no question hidden by its show-if is.
- **Errors:** SQLSTATE 23514, the reason starting `questionnaire:` or `answers:`. `AnswerErrors::reason` reads it; `FileCaseController` answers 422 on `answers` (`api.filing.answers`), and `RegisterAssistedCase` throws `InvalidArgumentException` with the reason.
- Filings without a version are not checked (Q97).

`tests/Database/QuestionnaireAnswersTest.php` covers it.

## Category links (issue #262)
Migration `2026_12_10_008500_link_case_categories.php` (staff-console-map.md D03; screen-index.md A07; Q98).

- **Foreign keys:** `cases.cases.category_id` (indexed) and `sla.sla_policies.category_id` reference `config.categories`. Categories are never deleted.
- **Filing on a category:** trigger `check_case_category` on `cases.cases` (insert, or a change of `category_id`) calls `config.category_filing_problem(category)`: the category and every one above it are active, and it has no active child. A case keeps its category when the category closes later.
- **Errors:** an unknown category is 23503 from the foreign key; the others 23514 with a reason starting `category:`. `FilingErrors::category` reads it (and `FilingErrors::answers` replaces `AnswerErrors::reason` from issue #260). `FileCaseController` answers 422 on `category_id` with `api.filing.place`; `RegisterAssistedCase` throws `InvalidArgumentException` with the reason.

`tests/Database/CategoryLinksTest.php` covers it.

## Message templates (issue #264)
Migration `2026_12_10_008600_create_message_templates.php` (staff-console-map.md D08; notifications.md §5.1, §5.2; Q99).

- **`config.message_templates`:** one text per template (`citizen.notice.generic`, `citizen.notice.discreet`, `staff.alert`), locale (`en`, `am`, `om`, `har`) and version, `draft`, `approved` or `retired`. At most one draft and one approved version per template and locale (`message_templates_one_draft`, `message_templates_one_approved`); a second person approves (`message_templates_second_person`). Trigger `keep_message_template` keeps an approved or retired text as it is; an approved one only turns retired. Staff and the worker read it; nobody writes it directly.
- **Variables:** `config.message_template_variables(template)` lists a template's variables (in step with `TemplateLinter::VARIABLES`); `config.message_template_text_fits` keeps every `:name` in a text to them (`message_templates_variables`).
- **Writes:** `config.save_message_template(template, locale, text, ip)` for a translator or language reviewer for the locale, or a content owner for English; `config.approve_message_template(template, locale, ip)` for a language reviewer for the locale who did not save the draft, retiring the approved version before it. On the audit chain as `config.message_template_saved` and `config.message_template_approved`.
- **Reading:** `config.approved_message_template(template, locale)` for staff and the worker.
- **App:** `ManageMessageTemplates` (`save`, `approve`, `versions`) runs the linter of §5.2 (`LintNoticeTemplates::linter`) before saving and approving, and throws `TemplateRefused` with the problems.
- **Refusals (issue #438):** `ManageMessageTemplates` maps what the functions raise through `TemplateErrors`: 42501 to `TemplateChangeRefused` and 22023 to `InvalidArgumentException`, both in the database's own words, and P0002 to `NoTemplateDraft`; the query exception stays as the previous one. `TemplateDesk` gives the D08 page its rows and the locales the signed-in person may save and approve in.

`tests/Database/MessageTemplatesTest.php` covers it.

### Templates in force (issue #266)
- `App\Support\Messaging\TemplateTexts` gives the text in force for a template and locale. Down the fallback chain (har → am → en; om → en), a locale's approved template is used, else its language file text. A draft or retired version is never used. `NoticeRenderer` and `StaffAlertRenderer` put the values in; the worker reads the approved rows under `everyone_reads`.
- `gms:notices-lint` lints the language files, then every approved template against the English in force, with the deny-list as it is that day. A problem in an approved template is reported with its version, such as `[am v3]`.
- `ManageMessageTemplates` takes the English in force from the same source.

`tests/Database/TemplatesInForceTest.php` covers it.

## Channel settings (issue #268)
Migration `2026_12_10_008700_create_channel_settings.php` (staff-console-map.md D16; notifications.md §2, §7; ADR-0016; Q100).

- **`config.channel_settings`:** one row for SMS and one for email, the outside channels that exist. Telegram stays off (ADR-0016) and there is no USSD, so neither has a row. Each row holds `paused`, and the SMS row holds the sender ID (3–11 letters, digits or spaces, at least one letter) and short code (3–6 digits). Staff and the worker read it; nobody writes it directly. Gateway credentials stay in the deployment's configuration.
- **`config.set_channel_paused(channel, paused, reason, ip)`:** for an administrator in force. Pausing needs no step-up; resuming uses one for `config.channel_resume`. Repeating the current state returns false.
- **`config.set_sms_sender(sender_id, short_code, reason, ip)`:** for an administrator in force, with a step-up for `config.channel_sms_sender`. An empty value clears one.
- **`config.channel_setting_changes`:** each change with its reason and step-up. The CHECK `channel_setting_changes_step_up` requires a step-up on every change but a pause. Only administrators read it. The audit chain has `config.channel_paused`, `config.channel_resumed` and `config.channel_sms_sender_changed`.
- **The senders:** `SendNotices` and `SendStaffAlerts` ask `config.channel_paused` before claiming, and throw `ChannelPaused`. `gms:notices-send` and `gms:staff-alerts-send` print a warning for that channel and go on with the others.
- **App:** `ChannelSettings` (`list`, `pause`, `resume`, `setSmsSender`) maps refusals to `ChannelChangeRefused`, `StepUpRequired` or `InvalidArgumentException`.

`tests/Database/ChannelSettingsTest.php` covers it.

## Early closures (issue #270)
Migration `2026_12_10_008800_create_early_closures.php` (domain-model.md T4; staff-console-map.md C06; Q101).

- **`cases.early_closures`:** one row per T4, written only by `cases.close_early`. It holds the closure reason (`redirected` or `not_accepted`), the reason code, the referral (`directory.referral_destinations`; required exactly for `redirected`, CHECK `early_closures_referral`), the explanation to the citizen and its language (the case's; together, CHECK `early_closures_explanation_together`), who closed the case and the case's `closed_at`. It is unique on `(case_id, closed_at)`. Staff read the rows of cases they can see. No row is ever changed (trigger `guard_early_closures`, 55000), except that the explanation is cleared when the case is tombstoned; the code and referral stay.
- **`cases.close_early(case, role, closure reason, reason code, referral code, explanation, source ip)`:** for `gms_staff`. It runs T4 through `cases.staff_transition`, which checks visibility, role, state, reason code and closure reason. Then it checks the referral (an active directory code for `redirected`, none for `not_accepted`; 22023) and the explanation (required for `not_accepted`, at most 4000 characters, 22023; a case with no language cannot be explained, 55000). Finally it writes the row and a `case.closed_early` audit event with the closure reason, the reason code, the referral code and whether an explanation was given, never the text.
- **At commit:** the deferred constraint trigger `cases_closed_early_say_why` refuses (23514) a case closed as `redirected` or `not_accepted` with no row for that closure. So T4 through `cases.staff_transition` alone no longer commits, as with T11 (#236).
- **`citizen.case_view(case, proof, locales)`:** gains the answer's locales (default none: English) and, while the case stays closed early, the reason code, the explanation and its language, and the referral's code, kind, contact, and its name and opening hours, translated as in `citizen.referral_destinations`. A referral deactivated since is still shown. `down()` restores the function of `2026_12_10_007400` byte for byte.
- **App:** `CloseEarly` maps refusals as `TransitionErrors` does. `ViewCase` and `GET /api/v1/cases/{case}` return `early_closure` (openapi.yaml `CaseView`).

`tests/Database/EarlyClosureTest.php` covers it.

## Letters (issue #272)
Migration `2026_12_10_008900_create_letters.php` (notifications.md §8; staff-console-map.md C15; E04; Q102). Part a: the database. The composer, the PDF and the endpoints come with part b.

- **`cases.letters`:** one row per letter, of kind `t4`, `t12`, `t17`, `t18` or `t20`, for the decision made at `occasion_at`. Its status goes `due` → `composing` → `issued`, or `cancelled`. An issued letter holds its locale, its content (a JSON object naming the case reference and the kind), the SHA-256 of that content, a verification code (20 upper-case hexadecimal characters, unique) and when it was issued (CHECKs `letters_claimed`, `letters_issued`, `letters_content`, `letters_cleared_when_issued`). One letter per decision (unique index `letters_one_per_occasion`), plus at most one copy asked for again per letter (`reissue_of` unique, with its reason and who asked, CHECK `letters_reissue`). Staff read the letters of cases they can see. No role writes the table directly.
- **Kept whole** (trigger `guard_letters`, 55000): a letter is never deleted, what it is for (case, kind, decision, copy of what) never changes, a cancelled letter stays cancelled, and an issued letter changes only when its content is cleared because its case was tombstoned.
- **Queued at the decision** (trigger `cases_queue_letter` on `cases.cases`): T12 (`resolved`), T17 (`appeal` → `assigned`), and T4, T18 and T20 (`closed` as `redirected` or `not_accepted`, `appeal_dismissed`, `no_response`). Nothing else queues a letter.
- **`cases.claim_letters(limit)`:** for `gms_worker`, 1 to 100 (22023). Takes the due letters, and those left composing for 15 minutes, oldest first, with `FOR UPDATE SKIP LOCKED`.
- **`cases.letter_facts(letter, locales)`:** for `gms_worker`, while composing (55000). The case reference, the kind, the language (the case's, or English when it has none), the local date of the decision, and per kind: for T4 the closure reason, the reason code, the explanation, the last day to appeal and the referral (name and hours translated as for the citizen); for T12 the approved outcome, the explanation, the corrective action and the last day to rate; for T17 and T18 the appeal decision and its reasons. Never who decided.
- **`cases.issue_letter(letter, locale, content)`:** for `gms_worker`, while composing (55000). The content must be a JSON object naming the case reference and the kind, and the locale the case's (or English when it has none) or English (22023). It stores the content, its SHA-256 and a new verification code, returns the code, and writes a `case.letter_issued` audit event by the system with the kind, the locale, the hash and the letter it replaces.
- **`cases.reissue_letter(letter, reason, source ip)`:** for `gms_staff` acting as supervisor (42501) on a case they can see (P0002), with a step-up for `case.reissue_letter` and a reason of 10 to 2000 characters (22023). Only an issued letter not yet asked for again, of a case not tombstoned (55000): a letter is asked for again once, and a copy from the newest copy. It queues a copy for the same decision and writes `case.letter_reissue_requested` with the step-up grant.
- **`citizen.case_letters(case, proof)`:** for `gms_citizen`, with the filer's proof (P0002). The issued letters, with their content while kept, their code, their hash and whether each is still current (not replaced by an issued copy).
- **`citizen.verify_letter(code)`:** for `gms_citizen`, case and spaces ignored. The day the letter was issued, its hash and whether it is current; never its content, case or person.
- **At the tombstone** (trigger `letters_tombstone`): the content of issued letters is cleared (`content_cleared_at`), their hash and code kept, and letters not yet issued are cancelled.

`tests/Database/LettersTest.php` covers it.

### Composing and issuing letters (issue #274)
Migration `2026_12_10_009000_create_letter_templates.php` (notifications.md §5, §8; staff-console-map.md C15, D08; Q103).

- **Letter templates:** `config.message_template_variables` gains the letter templates (`letter.opening`, `letter.t4.redirected`, `letter.t4.referral_hours`, `letter.t4.not_accepted`, `letter.t12`, `letter.t12.corrective_action`, `letter.t17`, `letter.t18`, `letter.t20`, `letter.reasons`, `letter.appeal_by`, `letter.rate_by`, `letter.closing`) and their variables, so they are saved, approved and versioned in `config.message_templates` like the notice texts. `down()` restores the function of `2026_12_10_008600`.
- **Linting:** `TemplateLinter` checks a letter text for its variables and the English placeholders only; the SMS rules (GSM-7, length, deny-list) are for outside texts. `gms:notices-lint` checks the letter texts of the language files too.
- **`App\Support\Letters\LetterComposer`:** builds the content from `cases.letter_facts`: the case reference, the kind, the letter's language, the day of the decision and that day as written (the Ethiopian date, the Gregorian beside it), and the paragraphs. Each paragraph is `{text, lang}`: the fixed texts from `TemplateTexts::entry` (the approved template, else the language file, down the fallback chain, with the locale it came from), and what the office wrote as written, in its language. Per kind: T4 says where the citizen was referred (with the opening hours, when known) or that the grievance was not accepted, then the explanation, then the last day to appeal; T12 says what the office found, what will be done and the last day to rate; T17 and T18 give the outcome and its reasons; T20 says the case was closed for want of an answer.
- **`App\Actions\Letters\IssueLetters`** and **`gms:letters-issue`** (every five minutes, on the worker, as `gms_worker`): claim the due letters, read their facts with the referral in the letter's language, compose, and issue. A letter that fails stays claimed and is taken back after 15 minutes; the run then fails. Nothing logs a letter's content.

`tests/Database/LetterIssueTest.php` covers it.

### Letters on /api/v1 (issue #276)
- **`GET /api/v1/cases/{case}/letters`** (`listCaseLetters`; `CitizenLetters::list` over `citizen.case_letters`): the case's issued letters, oldest first, each with its kind, language, day of issue, verification code, hash, whether it is still current and its content (null once the case is tombstoned). With the case proof; 404 alike for no proof, a wrong one or an unknown case. `no-store`.
- **`GET /api/v1/letters/{code}`** (`checkLetter`; `CitizenLetters::verify` over `citizen.verify_letter`): for anyone holding the letter, the day of issue, the hash and whether it is current; never the content, the case or the person. Case and spaces in the code are ignored; an unknown code, or one over 64 characters, is a 404. Rate-limited on its own (`citizen-letter-check`, `GMS_RATE_LETTER_CHECK_PER_MINUTE`, 600 a minute by default), so a flood of checks does not hold up receipts. `no-store`.

`tests/Database/LetterApiTest.php` covers it.

### Letter PDFs and the check page (issue #278)
No table or function changes; the PDF is drawn from what `citizen.case_letters` and `citizen.verify_letter` already return (ADR-0026, Q104).
- **`GET /api/v1/cases/{case}/letters/{letter}/pdf`** (`downloadLetter`; `CitizenLetters::one`, then `LetterPdf::render`): the letter's PDF, drawn by dompdf from its issued content, with Noto Sans and Noto Sans Ethiopic embedded. It shows the paragraphs in their own languages, the date, the code, the hash and a QR code. No PDF is stored. With the case proof. A letter that is not the case's, or whose content was cleared, is a 404. Shares the `citizen-case` rate limit. `no-store`, sent as an attachment.
- **`/letters/{code}`**, the address in the QR code (`https://{GMS_CITIZEN_HOST}/letters/{code}`), sends the reader to **`/{locale}/letters/{code}`** in their language. That page shows the day of issue in the Ethiopian calendar with the Gregorian beside it, the hash and whether the copy is the newest; never the content, the case or the person. An unknown code is a 404. It uses the check's own rate limit (`citizen-letter-check`). `noindex`, `no-store`.

`tests/Database/LetterPdfTest.php` covers it.

### Configurable escalation ladders (issue #280)
- **Five numbers on `sla.sla_policy_versions`** (migration `2026_12_10_009100`; Q105): `half_time_pct` (the L0 reminder, 1–98, CHECK below `at_risk_pct`), `late_days` (L3 once breached by more, 1–90), `hold_overdue_working_days` (L1 once a hold's review date is passed by these working days, 0–30) and `no_action_working_days` (L2 once L1 stood these working days with no staff action, 1–30), beside the existing `at_risk_pct` (L1). Every version until now keeps the old constants (50, 7, 3, 3; `at_risk_pct` 75).
- **`sla.wanted_escalation`** reads them from the policy version of the case's resolution clock, so a new version never changes a running clock. The triggers' order, who is alerted and the exclusions do not change; nor do the reason keys (`breach_over_7_days` names the rule, not the number).
- **`sla.publish_policy_version`** takes the four new numbers like the others; numbers not given are copied from the version in force, and the audit event lists them.
- Rolling back puts the constants back and drops the four columns, with any values published since.

`tests/Database/SlaEscalationTest.php` ("a ladder configured in the SLA policy") covers it.

### Publishing SLA policy versions (issue #285)
- **`sla.publish_policy_version(category, priority, numbers, reason, source_ip)`** (migration `2026_12_10_009200`; Q107): an administrator in force, a reason of 10 to 2000 characters (trimmed) and a fresh step-up `sla.policy_publish`, spent by the call. The four-argument form is gone.
- **`sla.sla_policy_versions`** keeps `reason` and `step_up_id`: both or neither (CHECK), so versions published before this keep neither. The audit event `sla.policy_published` carries the reason beside the numbers.
- **`App\Actions\Sla\SlaPolicies`**: `list` (each policy with the version in force, the region default first), `versions` (a policy's history, newest first) and `publish`, which maps refusals to `SlaPolicyRefused`, `StepUpRequired` or `InvalidArgumentException`.
- Rolling back drops the two columns and puts the four-argument form back, as migration `009100` left it.

`tests/Database/SlaPoliciesTest.php` covers it, with the publishing tests in `SlaCalendarTest.php`.

### Holiday calendar actions (issue #287)
- **`App\Actions\Sla\HolidayCalendar`** is the D07 screen over `sla.holidays` and the existing functions `sla.enter_holiday`, `sla.confirm_holiday`, `sla.move_holiday` and `sla.remove_holiday`; it adds no migration.
- `year` lists one Ethiopian year (2000 to 2100) by Gregorian date: each fixed holiday on its date that year, and that year's movable ones, with who entered and confirmed each and whether it can still change (`editable`: its date is today or later).
- Refusals map to `HolidayChangeRefused` (not a content owner, or confirming one's own entry), `HolidayNotFound` (unknown, removed or not a uuid) and `InvalidArgumentException` (a past date, a duplicate, a bad key, month, day or date).

`tests/Database/HolidayCalendarTest.php` covers it.

### Referral directory actions (issue #289)
- **`App\Actions\Directory\ReferralDestinations`** is screen D09 over `directory.referral_destinations` (issue #86), with no migration: the content owner's column grants and RLS policies already allow the writes, and `directory.audit_change` records each one.
- `list` gives every destination, active ones first, with per locale (`har`, `om`, `am`) whether the name and the hours have an approved translation made from the current English (`config.reference_translations`, issue #100).
- `add` and `change` trim the text; the code is never changed. Refusals map to `DirectoryChangeRefused`, `DirectoryCodeTaken`, `DirectoryEntryNotFound` and `InvalidArgumentException`.

`tests/Database/ReferralDestinationsTest.php` covers it.

### Geography actions (issue #291)
- **`App\Actions\Directory\Geography`** is screen D02 over `directory.woredas` and `directory.kebeles` (issue #86). There is no migration, as with D09.
- `woredas` lists every woreda, active first, with its kebele counts. `kebeles` lists one woreda's kebeles. Both show, per locale, whether the name has an approved translation of the current English.
- `addWoreda`, `changeWoreda` (name, kind, active), `addKebele` and `changeKebele` (name, active) work as follows:
  - Codes never change, and a kebele stays in its woreda.
  - A retired place is made inactive: the citizen site stops offering it, and `cases.refuse_inactive_place` keeps it off new or moved cases.
- **`App\Actions\Directory\DirectoryTable`** holds what D01, D02 and D09 share:
  - the content-owner check and the refusals
  - the update of named fields, with trimmed text and a boolean `active`
  - the per-locale translation flags

  `ReferralDestinations` (#289) now uses it.

`tests/Database/GeographyTest.php` covers it.

### Organisation directory actions (issue #293)
- **`App\Actions\Directory\OrgDirectory`** is screen D01 over `directory.offices`, `units`, `positions` and `officials` (issue #86). It adds no migration.
- `tree` returns the whole directory, each level active first. Names and titles carry the translation flags of `DirectoryTable`. Each official shows the staff account linked to it.
- A content owner adds and changes the entries. Codes never change; a unit stays in its office and a position in its unit. The cycle trigger refuses a line-manager loop.
- `linkOfficial` calls `directory.link_official`: an administrator only, and never on their own account. One staff account is linked to at most one official.
- Existing statement triggers (`officials_refresh_exclusions`, `positions_refresh_exclusions`, issue #226) recompute the reported-official and line-manager exclusions of open cases after every move, link or line-manager change.
- `DirectoryTable::changes` now passes whole numbers (a position's rank) as they are.

`tests/Database/OrgDirectoryTest.php` covers it.

### Changing retention periods (issue #295)
- **`config.change_retention_period(class, keep_for, reason, source_ip)`** (migration `2026_12_10_009300`; Q108):
  - Only the DPO in force may call it, with a reason of 10 to 2000 characters and a fresh step-up `retention.policy_change`, spent by the call. The period must be 1 to 30 years.
  - The audit event `retention.policy_changed` carries the old period, the new period, the period in force, when the change takes full effect, and the reason.
- **`config.retention_policies`** keeps the last change: `previous_keep_for` (the period in force just before), `changed_at`, `changed_by`, `change_reason` and `step_up_id`, all set or none.
- **`config.effective_keep_for(policy)`** gives the period in force:
  - for 30 days after a change, the longer of the new period and `previous_keep_for`;
  - after that, the new period.

  So a shorter period purges nothing for 30 days, and changing it back within that time loses nothing. `audit.retention_due_check`, and through it the retention job and `audit.purge_case`, uses it.
- **`App\Actions\Audit\RetentionPolicies`**: `list` (each class, with the period in force and when a shorter one takes full effect) and `change` (years and months), with refusals mapped to `RetentionChangeRefused`, `RetentionClassNotFound`, `StepUpRequired` and `InvalidArgumentException`.
- Rolling back drops the function and the columns and restores the check as migration `001900` left it.

`tests/Database/RetentionPoliciesTest.php` covers it. ⚠ The periods themselves need legal confirmation (Q11, LQ-16).

### Leavers and the cases they leave (issue #297)
- **`access.disable_staff(staff, reason, source_ip)`** (migration `2026_12_10_009400`; Q109):
  - Only an administrator in force may call it, never on their own account, with a reason of 10 to 2000 characters and a fresh step-up `access.staff_disable`, spent by the call. An account already disabled is refused.
  - In one transaction it ends every role in force now (an `access.role_ends` row each, with the trimmed reason and the step-up), rebuilds the case scopes (none are left), and sets the account `disabled`; the existing triggers end the sessions. A role that has not started yet is left as it is.
  - It returns the number of open cases the person had accepted. The audit event `access.staff_disabled` carries the roles ended, that number and the step-up grant.
- **`cases.cases_without_officer()`**: for a supervisor or an independent queue handler in force, the open cases they see whose accepted officer can no longer act on them, oldest acceptance first, with `why`:
  - `account_disabled`: the account is disabled;
  - `no_officer_role`: no `case_officer` or `independent_queue_handler` role in force;
  - `out_of_scope`: the officer no longer sees the case (a move on D11, or an exclusion since).
- **`cases.officer_cannot_act(case, officer)`** gives that reason, or NULL. It checks visibility with `cases.staff_can_see` for the officer and is not granted to anyone.
- **`App\Actions\Access\DisableStaff`** and **`App\Actions\Cases\ListCasesWithoutOfficer`** wrap them; the supervisor hands each case on with `HandOverCase` (#232).
- Rolling back drops the three functions.

`tests/Database/StaffLeaversTest.php` covers it.

### The translation editor's lists (issue #299)
- **`App\Actions\Translation\TranslationEditor`** reads `config.ui_source_strings` and `config.ui_translations` under row-level security; it adds no table or function (Q110).
- **`strings(user, locale, state, search, limit, offset)`**:
  - is for a translator or language reviewer of that language (`config.staff_acts_for_locale`);
  - gives each key in use with its English, the translation and its state. The state is `missing` (no translation), `draft`, `approved`, or `stale` (made from older English than the key has now, whatever its status).
- **`coverage(user)`**:
  - is for any active staff member;
  - gives, for `har`, `om` and `am`, the number of keys in each state, and how many keys of the citizen set (`CITIZEN_PREFIXES`) are approved;
  - marks a language `citizen_ready` when every key of that set is approved and not stale.
- Retired keys are left out of both.

`tests/Database/TranslationEditorTest.php` covers it.

### AI suggestions (issue #301)
- **`ai.suggestions`** (migration `2026_12_10_009500`; ADR-0012; Q111) holds one suggestion of one capability on one case. Each row has:
  - the model, its version, the SHA-256 of its input and its output (an object);
  - `locale`: the case's own language;
  - the decision (`accepted`, `rejected` or `ignored`), who made it (staff only, never for `ignored`) and when.

  A check refuses machine translation or transcription of Harari. A trigger keeps the row as recorded and lets it be decided once; nothing is deleted. Staff read the suggestions of the cases they see.
- **`ai.record_suggestion(case, capability, model, model_version, input_hash, output)`** (worker): only on an open case with a language of its own, and only while `ai.capability_enabled(capability, language)`. On the audit chain as `suggestion.created`, without the output.
- **`ai.decide_suggestion(suggestion, decision, source_ip)`** (staff with a case role who see the case): `accepted` or `rejected`, once. On the audit chain as `suggestion.decided`.
- **`ai.ignore_unanswered_suggestions(older_than)`** (worker, at least a day): marks undecided suggestions on closed or tombstoned cases, or older than that, as `ignored`. `gms:ai-ignore-unanswered` runs it daily with 14 days.
- **`ai.acceptance_rates(from, to)`** (administrator or DPO, at most a year): for every capability and language (Harari translation and transcription left out), the suggestions made in the period and how many were accepted, rejected, ignored or still open.
- **PHP:** `RecordSuggestion`, `DecideSuggestion`, `ListCaseSuggestions`, `IgnoreUnansweredSuggestions` and `AiGovernance` (`App\Actions\Ai`).
- Rolling back drops the functions, the trigger function and the table.

`tests/Database/AiSuggestionsTest.php` covers it.

### My work (issue #303)
- **`cases.my_work_clocks()`** (migration `2026_12_10_009600`; Q112) lists, for the signed-in person, every running staff clock on the open, non-tombstoned cases they accepted and still see. The staff clocks are first response, resolution and appeal. Each row has:
  - the case, its reference and state;
  - the clock, its due time now (pauses and extensions counted) and the share of its time used, to one decimal;
  - its health: `breached` past the due time, `at_risk` at the policy's at-risk share, else `on_track`;
  - `interim_reply_due`: a resolution clock at risk or breached with no interim reply on it yet (sla-escalation.md §3, §5.1).

  Soonest due first. It is for a case officer, independent queue handler, triage officer, supervisor or office head in force (else 42501). It adds no table.
- **PHP:** `App\Actions\Cases\ShowMyWork` returns those clocks, the interim replies due, a count for each queue tab the person may open (`ListQueue`), and the "Escalated to me" cases.
- Rolling back drops the function.

`tests/Database/MyWorkTest.php` covers it.

### The breach register (issue #305)
- **`audit.breaches`** (migration `2026_12_10_009700`; DPIA §9; LEG-08 to LEG-10; Q113) holds one personal-data breach. Each entry has:
  - when the controller became aware of it; the ECA notice is due 72 hours later;
  - a summary of 10 to 2000 characters;
  - the kinds of data touched: `case_data`, `identity_contact`, `vault`, `vault_contact`, `evidence`, `backups`;
  - an estimated count, and whether the data was unintelligible to whoever got it. Case data is never unintelligible (DPIA §9).

  Then, each filled once: the ECA notice time and reference; the data-subject notice time or the exemption relied on (⚠ LQ-07); and who closed it, and when.
- **Checks:** no notice before awareness; a breach closes only after the ECA and the data subjects are dealt with.
- **A trigger** keeps the recorded facts, fills each later part once, and refuses any change to a closed entry. Nothing is deleted or truncated.
- **Reading:** auditors and the DPO read the register (`audit.staff_reviews_audit()`); other staff see no rows.
- **`audit.record_breach`, `audit.record_breach_notice`, `audit.close_breach`:** for the DPO in force only, and never with an awareness or notice time in the future. On the audit chain as `breach.recorded`, `breach.notice_recorded` (with whether it was late) and `breach.closed`, never with the summary.
- **PHP:** `App\Actions\Audit\BreachRegister`.
- Rolling back drops the functions, the table and the trigger function.

`tests/Database/BreachRegisterTest.php` covers it.

### Root causes (issue #307)
- **`config.root_causes`** (migration `2026_12_10_009800`; staff-console-map.md C16; FM-082; F40; Q114) is the list of root causes. Each entry has:
  - a code: lowercase letters, digits and underscores, starting with a letter, at most 64 characters, the same pattern as a resolution proposal's code. It never changes;
  - a kind: `law`, `regulation`, `service`, `conduct` or `other`;
  - an English label for staff, 3 to 200 characters;
  - whether it is active.
- **Changes:** a content owner in force adds entries and changes their kind, label and active flag (RLS and column grants). Each insert or real change is on the audit chain as `config.root_cause_created` or `config.root_cause_updated`. Nothing is deleted or truncated. All staff read the list.
- **`cases.root_cause_tags`** holds the confirmed root cause of a case. It is append-only: the newest tag is the case's root cause and the older ones are its history. A tag is a code with no free text, so it stays when the case is tombstoned. Staff read the tags of the cases they see.
- **`cases.tag_root_cause`:** for a case officer, independent queue handler, supervisor or office head in force who sees the case, once it has left triage, with an active code. The same code as the current tag is refused. On the audit chain as `case.root_cause_tagged`, with the code and the one it replaces.
- **Not checked:** the code in a resolution proposal (T11) stays the officer's suggestion (Q114).
- **PHP:** `App\Actions\Config\RootCauseList`, `App\Actions\Cases\TagRootCause`.
- Rolling back drops the function, both tables and the audit trigger function.

`tests/Database/RootCausesTest.php` covers it.

### Corrective actions (issue #309)
- **`cases.corrective_actions`** (migration `2026_12_10_009900`; staff-console-map.md C16; FM-082; Q115) holds a fix one office must make for one root cause. Each action has:
  - a title of 5 to 200 characters, and what is to be done, 10 to 2000;
  - an owner: active staff, with a role in force, whose scope covers the office;
  - a due date, never in the past when set;
  - a status: `open`, then `done` or `dropped` with an outcome of 10 to 2000 characters, and who closed it, and when.
- **A trigger** keeps the office, root cause, texts and opener, and refuses any change to a closed action or any delete. Nothing is truncated.
- **`cases.corrective_action_cases`** links the cases an action answers. It is append-only.
- **Reading:** staff whose scope covers the office read its actions (`cases.staff_covers_office`); a link shows only when both the action and the case are visible.
- **Functions:** a supervisor or office head in force whose scope covers the office runs `cases.open_corrective_action` (an active office and an active root cause), `cases.change_corrective_action` (owner or due date, while open) and `cases.close_corrective_action`. `cases.link_corrective_action_case` is for them or the owner, for an open action and a visible case whose current root cause is the action's.
- **Audit chain:** `corrective_action.opened`, `.changed`, `.case_linked` (with the case) and `.closed` (with whether it was late), never with the texts.
- **PHP:** `App\Actions\Cases\CorrectiveActions`.
- Rolling back drops the functions, both tables and the trigger function.

`tests/Database/CorrectiveActionsTest.php` covers it.

### Office scorecards (issue #311)
- **`analytics.case_facts.appeal_upheld`** (migration `2026_12_10_010000`; staff-console-map.md C18; Q116): whether an appeal on the case was upheld, so the office's resolution was overturned. It is only true for an appealed case. `analytics.refresh_case_facts` fills it nightly.
- **`analytics.office_scorecards(from, to)`:** for the President's Office viewer (every office) and an office head (their offices), over 1 to 12 months. It gives one row per office, inactive ones included, with:
  - cases filed and still open, the on-time rate, mean rating and appeal rate;
  - the overturn rate: upheld appeals over appealed cases;
  - the office's corrective actions: open and overdue now, and done (with how many late) or dropped in the period, by the Addis Ababa date.
- **Small numbers:** the C17 rules (Q91). A count under 5 is hidden, zero included. When only one office's count would be hidden, the smallest shown one is hidden too. A rate is shown only over 5 cases, and the overturn rate only over 5 appeals. Corrective-action counts are about offices, not people, and are shown as they are.
- **PHP:** `App\Actions\Analytics\ShowOfficeScorecards`.
- Rolling back drops the function, puts back the earlier `refresh_case_facts` and drops the column.

`tests/Database/OfficeScorecardsTest.php` covers it.

### Scheduled reports (issue #313)
- **`analytics.scorecard_rows(first, last, offices, today)`** (migration `2026_12_10_010100`; staff-console-map.md C19; Q117): the C18 query without its access check, owner only. `analytics.office_scorecards` now calls it, so the scorecards and the reports count the same way.
- **`analytics.report_schedules`:** a monthly report for the region (no office) or one office, in one language and PDF, DOCX or both, owned by the person who scheduled it. There is at most one live schedule per owner and scope. The owner and scope never change, and a stopped schedule never changes again.
- **`analytics.report_recipients`:** the distribution list, staff accounts only.
- **`analytics.report_runs`:** one run per schedule and month, `built` with a snapshot (`body`: the month, when the facts were built, and one row per office with the C18 figures) or `skipped` when the owner no longer holds a role for the scope. Append-only.
- The three tables have row-level security and no policy or table right: staff and the worker reach them only through these functions:
  - `analytics.schedule_report(office, locale, formats, ip)`: the President's Office viewer for the region, or the viewer or an office head of that office for an active office;
  - `analytics.change_report_schedule` and `analytics.add_report_recipient` / `remove_report_recipient`: the owner, while they hold that role, on a live schedule; a recipient must be able to read the scope themselves;
  - `analytics.stop_report_schedule`: the owner, even after their role has ended;
  - `analytics.my_report_schedules()`, `analytics.my_reports()` and `analytics.report_run(run)`: the owner's schedules, and the runs the person reads now (owners see skipped runs too; recipients see built runs only).
- **`analytics.build_reports()`** (`gms_worker`, `gms:reports-build`, daily at 04:40): builds last month's run of each live schedule that has none, by the Addis Ababa month. `analytics.build_reports_at(at)` is the same as at a chosen time, for tests.
- **Audit:** `report.scheduled`, `report.schedule_changed` (with the previous values), `report.stopped`, `report.recipient_added`, `report.recipient_removed`, and `report.built` or `report.skipped` from the system. Reading a report is not audited.
- **PHP:** `App\Actions\Analytics\ScheduledReports` and `BuildScheduledReports`.
- Rolling back drops the functions and tables and puts back the C18 `office_scorecards`.

`tests/Database/ScheduledReportsTest.php` covers it.

### Report files (issue #315)
No migration. The files of a scheduled report are drawn in PHP from the run that `analytics.report_run` returns (Q118):
- **`App\Support\Reports\ReportLayout`:** the text both files print, in the schedule's language through the fallback translator: title, scope, period, when the case figures were built, one row per office and two notes. A hidden figure prints as `–`.
- **`ReportPdf`:** dompdf with the letters' options (bundled Noto fonts only, no remote files, PHP or JavaScript; ADR-0026), landscape A4.
- **`ReportDocx`:** `[Content_Types].xml`, `_rels/.rels` and `word/document.xml` in a zip, landscape A4, with `w:lang` set to the schedule's language.
- **`App\Actions\Analytics\DownloadReport`:** the file and its name (`gms-report-<month>-<run>.pdf` or `.docx`), only in a format the schedule asked for, for whoever `ScheduledReports::open` lets read the run. Files are not stored, and fetching one is not audited.

`tests/Database/ReportFilesTest.php` covers it.

### Report ready in the staff notification centre (issue #317)
Migration `2026_12_10_010200_list_report_ready_items.php` adds `report_ready` items to `messaging.staff_notice_items` (notifications.md §6; staff-console-map.md C19; Q119). Its `down()` puts the function back, byte for byte.

- **Who:** the owner and each recipient of a schedule, for each built run in `analytics.my_reports()`, so only while they can read the report's scope. A skipped run is not an item.
- **The item:** no case and no reference, like a translation waiting, at the time the run was built. It shows for 30 days, like the other dated items.
- **Staff alerts:** `messaging.queue_staff_alerts_at` reads the same feed and counts an item with no case as one, so it needs no change.
- **The action:** `ListStaffNotices` returns it as `StaffNoticeKind::ReportReady`.

`tests/Database/ReportReadyNoticeTest.php` covers it.

## Data-subject requests (issue #319)
Migration `2026_12_10_010300_create_subject_requests.php` adds the register of data-subject requests, the DPO queue on screen C21 (DPIA §7; FM-068; LEG-13; Q120):
- **`audit.data_subject_requests`:** each request has:
  - when it was received, and the channel;
  - who asked (`case_filer`, `staff_member`, `reported_official`, `other`), and the case or staff account concerned;
  - the rights asked for, and a summary;
  - `due_on`, 30 days after the Addis Ababa date of receipt (⚠ LQ-01);
  - one extension, of at most 30 more days, with a reason;
  - the outcome when closed (`fulfilled`, `partly_fulfilled`, `refused`, `withdrawn`), with a note.

  A trigger keeps the recorded facts, and the extension once made, unchanged, and nothing changes once a request is closed. Nothing is deleted.
- **`audit.record_subject_request`, `audit.extend_subject_request`, `audit.close_subject_request`:** the DPO in force only. A request for erasure of a case under a legal hold (`audit.case_on_hold`) is never closed as `fulfilled`.
- **Audit:** `subject_request.recorded`, `subject_request.extended` (with both dates), `subject_request.closed` (with the outcome). The audit events carry no summary, reason or note, and no case id.
- **Who reads:** the DPO and auditors (`audit.staff_reviews_audit`). `audit.subject_request_case_reference` gives them the reference of a case a request names.
- **PHP:** `App\Actions\Audit\SubjectRequests` (`list` with the effective due date and a late flag, `record`, `extend`, `close`).

`tests/Database/SubjectRequestsTest.php` covers it.

## Merging cases (issue #321)
Migration `2026_12_10_010400_guard_case_merges.php` tightens T21, the merge on screen C08 (domain-model.md §3.3; Q121):
- **Step-up:** `cases.transition_rules.needs_step_up` is true for T21, so a merge spends a `case.merge_case` grant on the case being merged (ADR-0023). `CaseAction::needsStepUp()` says the same.
- **A visible primary:** `cases.staff_transition` refuses a merge into a case the person cannot see with the same 22023 as a missing or closed primary.
- **No chains:** it refuses to merge a case that other cases are merged into (55000). The citizen views follow `primary_case_id` one step only. Merge the other case into this one instead, or reopen the merged cases first.
- Both checks come before `cases.apply_transition`, so a refused merge does not spend the grant.
- **PHP:** `App\Actions\Cases\ListMergedCases` gives the case a case was merged into (null if hidden from the person) and the cases merged into it that the person can see, oldest merge first.

`tests/Database/CaseMergesTest.php` covers it.

## Splitting cases (issue #323)
Migration `2026_12_10_010500_create_case_splits.php` adds `SplitCase`, screen C08 (domain-model.md §3.3; Q122):
- **`cases.split_case(case, categories, reason, ip)`:** a supervisor, or the independent queue for senior-official cases, who sees the case. Only while it is `registered` or in `triage`; never a confidential filing (55000). A reason of 1 to 1000 characters and 1 to 9 categories the citizen site offers (22023; the category triggers give 23503 and 23514).
- **The new cases:** one per category. Each copies the filing (text and language, place, map point, incident date, channel, `filed_by`, identity mode and filer, urgency, sensitivity) and starts as `registered`, with its own reference, notice tag, SLA policy version and clocks. It gets the original's `case_exclusions`, `identity.receipt_cases` and `messaging.notice_preferences`. Messages, evidence, answers, parties and translations stay on the original, which does not change.
- **`cases.case_links` kind `split_from`:** new case → original, with the reason. Trigger `keep_split_link` refuses any change to it (55000), so it is never removed.
- **Audit:** `case.split` on the original (`into`: the new case ids) and `case.split_from` on each new case (`from`, `category_id`).
- **PHP:** `App\Actions\Cases\SplitCase`; `ListLinkedCases` now gives each link's `kind`: `link`, `split_from` (this case was split off the other) or `split_into`.

`tests/Database/CaseSplitsTest.php` covers it.

## Data-rights requests from the citizen site (issue #325)
Migration `2026_12_10_010600_take_site_subject_requests.php` lets a filer make their own data-rights request, screen A27b (DPIA §7; Q123):
- **`audit.data_subject_requests.recorded_by`:** may be NULL, but only for a request a filer made on the site (channel `site`, requester `case_filer`; check `subject_requests_recorded`). Every other request names the DPO who recorded it.
- **`citizen.request_data_rights(case, proof, rights, summary)`:** for `gms_citizen`, with the case's proof (P0002 alike for a wrong proof or an unknown case). One or more known rights, no NULLs, and a summary of 10 to 2000 characters (22023). One open site request per case (55000). It is due 30 days after its Addis Ababa date (⚠ LQ-01) and returns that date. The DPO extends and closes it with the functions from issue #319.
- **`citizen.data_rights_requests(case, proof)`:** the filer's requests about the case (requester `case_filer`, any channel), newest first: when received, the rights, the due date after any extension, and when closed with the outcome. Never the summary, reason or note.
- **Audit:** `subject_request.recorded` with actor `citizen` and no reference, the channel, requester kind, rights and due date; no case id, summary or address.
- **PHP:** `App\Actions\Citizen\DataRightsRequests` (`list`, `request`); `GET` and `POST /api/v1/cases/{caseId}/data-rights` on `CaseController` (`dataRights`, `requestDataRights`). `SubjectRequests::list` gives `recorded_by_name` null for a site request.

`tests/Database/DataRightsRequestsTest.php` covers it.

## Retaliation check-ins (issue #327)
Migration `2026_12_10_010700_create_retaliation_checkins.php` adds the check-ins after closure, screen A24 (domain-model.md §1.2; LEG-45; Q124):
- **`cases.retaliation_checkins`:** one row per check-in a filer chose (30, 90, 180 days on), due on that day after the Addis Ababa date the case closed. Trigger `guard_retaliation_checkin` keeps the case, day, due date and choice fixed, lets `asked_at` be set once and the answer be given once, and refuses deletes (55000). A "yes" names its follow-up case. RLS on, no policy and no grant: only the functions below read it.
- **`citizen.choose_retaliation_checkins(case, proof)`:** for a closed case, any closure but `merged`, within 30 days of `closed_at`, once (55000). Returns the three due dates.
- **`citizen.retaliation_checkins(case, proof)`:** the check-ins, with `is_open` (due and not answered), the answer, and the follow-up case's id and reference.
- **`citizen.answer_retaliation_checkin(case, proof, days, answer, text, language)`:** a due, unanswered check-in (55000 otherwise). "no" takes no text; "yes" takes 10 to 20000 characters and a known language (22023). A "yes" inserts a follow-up case: `registered`, `channel` `web`, urgent, `senior_official`, the original's category, filer, identity mode and locale, no place or date. It gets the original's `case_exclusions`, `identity.receipt_cases` and `messaging.notice_preferences`. Returns its id.
- **`cases.retaliation_origin(case)`:** for `gms_staff` who see the follow-up (P0002 otherwise): the original case's id, reference, lead office, closure reason and closing date, the check-in and when it was answered. No row for any other case.
- **`cases.ask_retaliation_checkins()`:** for `gms_worker`, daily: queues a notice (event `retaliation_checkin`) for each due, unasked, unanswered check-in of a case that is not tombstoned, and marks it asked.
- **Audit:** `retaliation_checkin.chosen`, `.answered` (citizen) and `.asked` (system), with no case id, address or text; `case.retaliation_reported` on the follow-up case, with the original's id.
- **PHP:** `App\Actions\Citizen\RetaliationCheckins` (`list`, `choose`, `answer`); `GET` and `POST /api/v1/cases/{caseId}/retaliation-checkins` and `POST .../retaliation-checkins/{afterDays}`; `App\Actions\Cases\ShowRetaliationOrigin`; `App\Actions\Cases\AskRetaliationCheckins` and `gms:retaliation-checkins`.

`tests/Database/RetaliationCheckinsTest.php` covers it.

## Public statistics (issue #329)
Migration `2026_12_10_010800_create_public_statistics.php` adds the numbers of the public transparency page, screen A28 (FM-084; DPIA "The public"; Q125):
- **`citizen.public_statistics(from, to, by, locales)`:** for `gms_citizen`, over `analytics.case_facts` (no identity, no text, month only; Q91). The citizen role still has no right on the `analytics` schema or its tables.
  - **Months:** complete months only. A month is complete once the facts were built after it ended, in Addis Ababa. The range is 1 to 24 months; by default the last 12 complete ones (22023 otherwise). Before the first build, no rows.
  - **Groups (`by`):** `region`; each woreda (inactive ones too); each top-level category, counting a case under the top of its category's tree; or each channel. Woredas and categories also have a `none` group, for cases without one. Every group has a row, with or without cases. Woreda and category names come in the first locale of the chain with an approved, current translation, else in English, with their language.
  - **Measures:** `filed`; `closed_rate`, `on_time_rate` (over cases with a resolution clock) and `appeal_rate`; `median_days` to close; `mean_rating`; and `built_at`.
  - **Small numbers:** `filed` under 5 is null, zero included. When only one count in a month is null, the smallest shown one is null too. A share is null unless at least 5 cases have the attribute and at least 5 do not. `median_days` needs 5 closed cases and `mean_rating` needs 5 ratings.
- **PHP:** `App\Actions\Analytics\PublicStatistics`; `GET /api/v1/statistics?from=YYYY-MM&to=YYYY-MM&by=…`. The answer is public and cacheable for five minutes, one copy per language. A range the statistics do not cover is a 422 with `api.statistics.invalid`.

`tests/Database/PublicStatisticsTest.php` covers it.

## You said, we did (issue #331)
Migration `2026_12_10_010900_create_public_stories.php` adds the "You said, we did" stories of screen A28 (FM-084; DPIA "The public"; Q126):
- **`cases.public_stories`:** one story per corrective action closed as done (`cases.corrective_actions`, Q115).
  - **Texts:** `you_said` and `we_did`, in English, 10 to 500 characters each. Check `public_stories_names_no_one` refuses a run of 7 or more digits (spaces ignored) and an email address.
  - **Statuses:** `draft`, then `published` (by someone other than the drafter), then `withdrawn` with a reason.
  - **Trigger `guard_public_story`:** keeps the action, drafter and draft time fixed, and the texts fixed once published; allows only those steps; refuses deletes (55000).
  - **Access:** RLS on, no policy and no grant; only the functions below read it.
- **`cases.draft_public_story(action, you_said, we_did, ip)`:** a supervisor or office head of the action's office (42501; P0002 for an office they do not cover) drafts the story of an action done (55000 otherwise). A second call edits the draft; once it is published, 55000.
- **`cases.publish_public_story(story, ip)`:** a DPO in force who did not draft it (42501), once (55000).
- **`cases.withdraw_public_story(story, reason, ip)`:** a DPO, or a supervisor or office head of the office; a published story only (55000); a reason of 10 to 500 characters (22023).
- **`cases.public_stories_list()`:** for `gms_staff`. A DPO sees every story; anyone else sees the stories of offices their scope covers. Each comes with its action's title and outcome and its linked-case count. Drafts come first, then published, then withdrawn.
- **`citizen.public_stories(locales)`:** for `gms_citizen`. Published stories, newest first, each with:
  - the office's name and both texts, in the first locale of the chain with an approved, current translation, else in English, with their language;
  - the Addis Ababa day the action was done and the day it was published;
  - the number of linked cases, null under 5.
- **Translations:** `cases.public_stories` `you_said` and `we_did` join the allow-list of `config.reference_translations`, so `ManageReferenceTranslations` drafts and approves them (D14).
- **Audit:** `public_story.drafted`, `.published` and `.withdrawn`, with the action's id and no text.
- **PHP:** `App\Actions\Analytics\PublicStories` (`list`, `draft`, `publish`, `withdraw`, `published`); `GET /api/v1/stories`, public and cacheable for five minutes, one copy per language.

`tests/Database/PublicStoriesTest.php` covers it.

## Open-data releases (issue #333)
Migration `2026_12_10_011000_create_open_data_releases.php` freezes each complete month of the public statistics as an open-data release (screen A28; FM-084; domain-model.md §5 `OpenDataRelease`; Q127):
- **`analytics.open_data_releases`:** one row per released month (the first of the month), with the time of release and of the facts it was made from.
- **`analytics.open_data_rows`:** the release's rows for each breakdown (`region`, `woreda`, `category`, `channel`), in the order the statistics gave them, with English names. Checks refuse a count under 5 and a share outside 0 to 1.
- **Access:** both tables are append-only (`audit.refuse_change`, also on TRUNCATE), with RLS forced, no policy and no grant.
- **`analytics.release_open_data()`:** for `gms_worker`, daily after the facts (`gms:open-data-release`, 05:40). It releases each complete month (as for `citizen.public_statistics`: the facts were built after it ended, in Addis Ababa) that has no release yet, from the month of the first fact, at most the last 24. Each release copies `citizen.public_statistics` for that month, once per breakdown, and is written to the audit chain as `open_data.released` (system, no case). Returns the releases made.
- **`citizen.open_data_releases()`:** for `gms_citizen`, every release, newest month first.
- **`citizen.open_data_release(month)`:** for `gms_citizen`, the rows of one release by breakdown; P0002 when the month has none.
- **PHP:** `App\Actions\Analytics\OpenData` (`releases`, `release`, `releaseDue`, `csv`); `GET /api/v1/open-data` and `GET /api/v1/open-data/{month}` (JSON, or CSV with `format=csv`), public and cacheable for five minutes.

`tests/Database/OpenDataReleasesTest.php` covers it.

## Case tasks, hearings and field visits (issue #335)
Migration `2026_12_10_011100_create_case_tasks.php` adds screen C05e, part a (data-model.md §3.1; Q128):
- **`cases.tasks`:** a task, a hearing or a field visit on a case, for one person, due on an Addis Ababa day.
  - A hearing has a start time (check `tasks_hearing_day`: on its due day in Addis Ababa) and a place; a field visit has a place.
  - Status `open`, then `done` (with an outcome, required for a hearing or a field visit) or `cancelled` (with the reason as outcome), with who closed it, in which role and when.
  - **Trigger `guard_task`:** never deleted (55000; TRUNCATE 42501); the case, kind, assignee, dates and creator never change; a task closes once; the title, place and outcome go only at the tombstone (`tasks_tombstone`).
  - **Access:** RLS forced; `gms_staff` reads the tasks of the cases it can see (policy `case_visible`).
- **`cases.add_case_task(case, kind, title, assignee, due_on, starts_at, place, ip)`:** staff who handle cases (case officer, supervisor, office head, independent queue, appellate officer) and see the case (P0002 otherwise; 42501 for other roles), while it is `assigned`, `investigation`, `awaiting_citizen`, `on_hold`, `pending_approval` or `appeal` (55000 otherwise). The assignee is active, holds one of those roles and sees the case; the due day is today or later (22023 otherwise).
- **`cases.complete_case_task(task, outcome, ip)`:** the assignee, or a supervisor, office head or independent queue handler who sees the case (42501); an open task only (55000).
- **`cases.cancel_case_task(task, reason, ip)`:** whoever added it, or a supervisor, office head or independent queue handler who sees the case; a reason of 3 to 2000 characters.
- **Audit:** `task.added` (kind, assignee, due day), `task.done` and `task.cancelled` (kind), with no text.
- **PHP:** `App\Actions\Cases\CaseTasks` (`forCase`, `mine`, `add`, `complete`, `cancel`).

`tests/Database/CaseTasksTest.php` covers it.

### Case tasks in the staff notification centre (issue #337)
Migration `2026_12_10_011200_list_task_items.php` adds two items to `messaging.staff_notice_items` for the assignee of an open task, hearing or field visit on a case they can see (notifications.md §6; screen-index.md C05e; Q129). Its `down()` puts both functions back, byte for byte.

- **`task_assigned`:** someone else gave them the task, at the time it was added. It shows for 30 days, like the other dated items.
- **`task_due`:** the task's Addis Ababa day has come, at the start of that day. It stays while the task is open, like a due hold review.
- **Not an item:** a task someone added for themselves, until it is due; a task done or cancelled. No item names the task's kind, title or place.
- **Staff alerts:** `messaging.queue_staff_alerts_at` counts a case with a task due in a daily digest, as it does a due hold review; an immediate alert counts a newly given task's case once.
- **The action:** `ListStaffNotices` returns them as `StaffNoticeKind::TaskAssigned` and `StaffNoticeKind::TaskDue`.

`tests/Database/TaskNoticesTest.php` covers it.

## The paper intake form (issue #340)
Screen E05 (FM-004; staff-console-map.md C14; Q83, Q130) needs no migration: it reads what the citizen site already offers.

- **`App\Actions\Intake\PaperIntakeForm`:** `layout(locale)` gives the fixed texts (`paper_form.*`, through `__()`, so an untranslated Harari text falls back as the site does), the `POST /api/v1/cases` key of each field, the active category tree from `citizen.categories`, each active woreda once from `citizen.geography`, and the description languages; `html` and `pdf` draw it on portrait A4 with dompdf and the bundled Noto fonts only (ADR-0026).
- **The form:** how to be identified (anonymous, or confidential with name, the person filed for and a contact), the category, the date on the Ethiopian calendar, the woreda and the kebele, whether it is urgent, the description on ruled lines and its language, the number of pages handed in, a short privacy note, and an office-use box with no key. There is no PIN on paper: the citizen chooses it at the desk.
- **`GET /api/v1/paper-form`:** the PDF in the request's language (`?lang=` or `Accept-Language`), public and cacheable for five minutes.

`tests/Database/PaperIntakeFormTest.php` covers it.

## The citizen site's own pages (issue #342)
Migration `2026_12_10_011300_create_citizen_pages.php` (screen-index.md A27, A29; i18n.md §3; Q131).

- **`config.citizen_pages`:** one title and body per page (`config.citizen_page_keys()`: `rights`, `what_counts`, `whistleblower`, `privacy`, `help`, `accessibility`), locale (`en`, `am`, `om`, `har`) and version, `draft`, `approved` or `retired`. The title is one line of up to 120 characters; the body is plain text of up to 20,000 characters with `\n` line ends, a blank line between paragraphs, and is never shown as HTML. At most one draft and one approved version per page and locale (`citizen_pages_one_draft`, `citizen_pages_one_approved`); a second person approves (`citizen_pages_second_person`). A translation keeps `english_version`, the approved English it was made from (`citizen_pages_made_from_english`). Trigger `keep_citizen_page` keeps an approved or retired text as it is; an approved one only turns retired. Staff read it; nobody writes it directly. RLS is forced.
- **Writes:** `config.save_citizen_page(page, locale, title, body, ip)` for a translator or language reviewer for the locale, or a content owner for English; a translation needs an approved English (`55000`). `config.approve_citizen_page(page, locale, ip)` for a language reviewer for the locale who did not save the draft; a translation made from an older English is refused (`55000`) until it is saved again. On the audit chain as `config.citizen_page_saved` and `config.citizen_page_approved`, without the texts.
- **Reading, for `gms_citizen`:** `citizen.page(page, locales)` gives the approved text in the first locale of the chain whose translation was made from the current English, else the English, with the day it was approved (Addis Ababa time); no row before the English is approved. `citizen.pages(locales)` lists the pages that have one, in the site's order.
- **App:** `App\Actions\Config\CitizenPages` (`save`, `approve`, `versions` for the staff site, with `current` false for a translation behind the English; `list` and `show` for the citizen site). `GET /api/v1/pages` and `GET /api/v1/pages/{page}` serve them, public and cacheable for five minutes; a page with no approved English is a 404.

`tests/Database/CitizenPagesTest.php` covers it.

## Help from another office (issue #344)
Migration `2026_12_10_011400_create_help_requests.php` (feature-matrix FM-042; domain-model.md §5 rule 2; Q132):
- **`cases.help_requests`:** the lead office asks another office one question about a case, due on an Addis Ababa day. The row keeps the office that asked (`from_office_id`, the lead office then) and the office asked (`to_office_id`, never the same: `help_requests_other_office`).
  - Status `open`, then `answered` (the answer), `declined` or `withdrawn` (the reason), as `reply`, with who closed it, in which role and when. At most one open request per case and office (`help_requests_one_open`).
  - **Trigger `guard_help_request`:** never deleted (55000; TRUNCATE 42501); the case, offices, due day and asker never change; a request closes once; the question and reply go only at the tombstone (`help_requests_tombstone`).
  - **Access:** RLS forced; `gms_staff` reads the requests of the cases it can see (policy `case_visible`). The office asked does not see the case, so it reads nothing here.
- **`cases.ask_office_help(case, office, question, due_on, ip)`:** the staff who add tasks (Q128), on a case they see (P0002 otherwise; 42501 for other roles), while it is being worked on and not a senior-official case (55000), of another active office (22023), with a question of 10 to 2000 characters, due today or later (22023), and no open request to that office on the case (55000).
- **`cases.answer_help_request(request, answer, ip)`:** a case officer, supervisor or office head scoped to the office asked and not excluded from the case (`cases.helps_with`; P0002 for anyone else); an answer of 3 to 2000 characters. **`cases.decline_help_request(request, reason, ip)`:** the same, as a supervisor or office head (42501 for a case officer). **`cases.withdraw_help_request(request, reason, ip)`:** whoever asked, or a supervisor, office head or independent queue handler who sees the case. Only an open request (55000).
- **`cases.help_inbox()`:** for the office asked: the question, the office that asked, the due day, the status and the reply, open first by due day, then the latest closed; never the case id or reference.
- **Audit:** `help.asked` (office, due day), `help.answered`, `help.declined` and `help.withdrawn` (office), with no text.
- **PHP:** `App\Actions\Cases\OfficeHelp` (`forCase`, `inbox`, `ask`, `answer`, `decline`, `withdraw`).

`tests/Database/OfficeHelpTest.php` covers it.

### Help requests in the staff notification centre (issue #346)
Migration `2026_12_10_011500_list_help_items.php` adds two items to `messaging.staff_notice_items` (notifications.md §6; FM-042; Q133). Its `down()` puts both functions back as `2026_12_10_011200` left them.

- **`help_waiting`:** an open request to an office the person handles cases in, from `cases.help_inbox()` (a case officer, supervisor or office head scoped to it, not excluded from the case), at the time it was asked. Like the inbox it has no case and no reference. It stays while the request is open, like a waiting approval.
- **`help_replied`:** a request answered or declined on a case the person can see, for whoever asked it and whoever holds the case now, at the time it was closed. It shows for 30 days.
- **Not an item:** a withdrawn request. No item says what was asked or answered.
- **Staff alerts:** `messaging.queue_staff_alerts_at` counts each request waiting in a daily digest, even once seen; an immediate alert counts a new request or a reply once.
- **The action:** `ListStaffNotices` returns them as `StaffNoticeKind::HelpWaiting` and `StaffNoticeKind::HelpReplied`.

`tests/Database/HelpNoticesTest.php` covers it.

## Hearings for the citizen (issue #348)
Migration `2026_12_10_011600_tell_citizen_of_hearings.php` (notifications.md §4; screen-index.md C05e, A17; Q134):
- **Trigger `tasks_hearing_notice`** on `cases.tasks`: a hearing added queues the generic notice (event `hearing_set`) through `messaging.queue_notice`; an open hearing cancelled queues `hearing_cancelled`. A hearing marked done, a task and a field visit queue nothing.
- **`citizen.case_hearings(case, proof)`**, for `gms_citizen`: the case's hearings, soonest first, with the start in Addis Ababa time (`+03:00`), the place and the status `planned`, `held` or `cancelled`; never the title, the outcome or the staff. A proof that does not open the case is `P0002`.
- **App:** `App\Actions\Citizen\CitizenHearings`; `GET /api/v1/cases/{caseId}/hearings` (operation `listCaseHearings`), with the case proof, not cached.

`tests/Database/CitizenHearingsTest.php` covers it.

## Walk-in locations (issue #350)
Migration `2026_12_10_011700_create_walk_in_points.php` (screen-index.md A29, C14; staff-console-map.md D01; Q135):
- **`directory.walk_in_points`:** an office, optionally the kebele of its desk, `days` (1 Monday to 7 Sunday; `walk_in_points_days`) and `opens` before `closes` (`walk_in_points_hours`), Addis Ababa wall-clock times. No free text. At most one per office and kebele (`walk_in_points_one_place`, nulls not distinct); trigger `walk_in_points_place` keeps the kebele in the office's woreda when the office has one (23514).
  - **Access:** like the other directory tables: staff and the worker read; the content owner inserts and changes `days`, `opens`, `closes` and `active` (never the office or kebele); no delete; TRUNCATE refused; RLS forced. Inserts and changes go on the audit chain through `directory.audit_change`.
- **`citizen.walk_in_points(locales)`**, for `gms_citizen`: the active points of active offices (and active kebeles), by woreda, office and kebele, each name in the first language of the chain with an approved translation, the days in order and the times as `HH:MM`. A regional office's desk takes its kebele's woreda.
- **App:** `App\Actions\Directory\WalkInPoints` (`list`, `add`, `change`) for D01; `CitizenDirectory::walkInPoints`; `GET /api/v1/walk-in-points` (operation `listWalkInPoints`), public and cacheable for five minutes.

`tests/Database/WalkInPointsTest.php` covers it.

## Hearing reminders (issue #352)
Migration `2026_12_10_011800_remind_citizen_of_hearings.php` (notifications.md §4; Q134, Q136):
- **`cases.tasks.citizen_reminded_at`**: when the reminder of a hearing was queued; only a hearing may carry it (`tasks_reminded_hearing`), and only the reminder run sets it.
- **`messaging.send_hearing_reminders()`**, for `gms_worker`: each open hearing on a case that is not closed, starting within the next 24 hours, set more than a day before it starts and not yet reminded, queues the generic notice (event `hearing_reminder`) through `messaging.queue_notice`, is marked reminded and is audited as `hearing.reminded` (subject `cases.tasks:<id>`). A case with no channel is marked and sends nothing. Returns the number of hearings reminded.
- **App:** `App\Actions\Messaging\SendHearingReminders`; the `gms:hearing-reminders` command, hourly on the worker (`routes/console.php`).

`tests/Database/HearingRemindersTest.php` covers it.

## Walk-in closed days (issue #354)
Migration `2026_12_10_011900_list_walk_in_closed_days.php` (screen-index.md A29; Q135, Q137):
- **`citizen.walk_in_closed_days()`**, for `gms_citizen`: the confirmed public holidays from today to 30 days ahead (Addis Ababa days), from `sla.holiday_dates`, soonest first.
- **App:** `App\Actions\Directory\CitizenDirectory::walkInClosedDays`; `GET /api/v1/walk-in-points` (operation `listWalkInPoints`) adds `closed_on`, a list of dates, under the same five-minute cache.

`tests/Database/WalkInPointsTest.php` covers it.

## Rating reminders (issue #356)
Migration `2026_12_10_012000_remind_citizen_to_rate.php` (notifications.md §4; sla-escalation.md §1; Q138):
- **`messaging.rating_reminders`**: one row per case and decision (`resolved_at`, the moment the case became `resolved`). Row-level security on and forced, no grants: only the reminder run writes it.
- **`messaging.send_rating_reminders()`**, for `gms_worker`: each case still `resolved` whose rating window (`cases.rating_window(case)`, from its own policy version) is longer than 3 days and ends within the next 3, oldest decision first, is recorded once and queues the generic notice (event `rating_window_ending`) through `messaging.queue_notice`, audited as `case.rating_reminded` with `rate_by`, the last Addis Ababa day to rate. A case decided again is reminded again; a case with no channel is recorded and sends nothing. Returns the number reminded.
- **App:** `App\Actions\Messaging\SendRatingReminders`; the `gms:rating-reminders` command, hourly on the worker (`routes/console.php`).

`tests/Database/RatingRemindersTest.php` covers it.

## Shutdowns on the citizen's case (issue #358)
Migration `2026_12_10_012100_list_case_shutdowns.php` (sla-escalation.md §7.5, §8; Q25, Q139):
- **`citizen.case_shutdowns(case, proof)`**, for `gms_citizen`: each declared shutdown (`sla.shutdown_declarations`) that overlaps the case's life, from `created_at` to `closed_at` (or now), oldest first, with its start and end in Addis Ababa time (`+03:00`; no end while it goes on), its kind and its `public_note_key`. Never the reason, the backdating or the staff. A proof that does not open the case is `P0002`.
- **App:** `App\Actions\Citizen\CitizenShutdowns`; `GET /api/v1/cases/{caseId}/shutdowns` (operation `listCaseShutdowns`), with the case proof, not cached.

`tests/Database/CitizenShutdownsTest.php` covers it.

## Suspected spam queue (issue #360)
A queue tab of the staff console (C03; staff-console-map.md §4; feature-screen-map.md, "Spam into a reviewable queue"; Q140). No migration.

- `CaseQueue::SuspectedSpam`, for triage officers: cases still `registered` or in `triage` with an `ai.suggestions` row of capability `spam` that nobody rejected (undecided, or accepted while the case waits to be closed). Longest-waiting first, inside RLS and the exclusion set, like the other tabs.
- The AI only suggests (ADR-0012). The Triage tab still lists every new case. A triage officer rejects the suggestion (`ai.decide_suggestion`), or accepts it and closes the case as `not_accepted` (T4, `CloseEarly`). A suggestion the worker marks as ignored leaves the tab.
- The tab stays empty until the spam capability is switched on for a language (D13).
- "My work" (C02) counts it for triage officers, like their other tab.

`tests/Database/StaffQueuesTest.php` covers it.

## The opt-in receipt copy (issue #362)
Migration `2026_12_10_012200_create_receipt_copies.php` (notifications.md §4 T1, §5.3, §5.4; ADR-0017 control 6; Q141):
- **`messaging.receipt_copies`**: one row per case, ever. The address and the receipt are sealed with contact-kek (`VaultCipher`, AAD `messaging.receipt_copies`). The citizen site can wrap with that key but not unwrap. Once the copy is sent or given up, the sealed fields are wiped and only the dates, the channel and the case's language stay. A guard keeps what was asked, keeps an ended copy ended, and refuses deletes. RLS is on and forced; no role reads the table.
- **`citizen.request_receipt_copy(case, proof, lookup hash, channel, sealed fields)`**, for `gms_citizen`:
  - the proof must open the case (`P0002` otherwise);
  - the lookup hash must be the case's own receipt (`55000` otherwise);
  - the case must be filed within the hour, and not in discreet mode (`messaging.discreet_now`), or it is `55000`;
  - a second request is `23505`.
  - Audited as `receipt_copy.requested` with the channel only.
- **`messaging.claim_receipt_copies(limit, channel)`**, for `gms_worker`:
  - gives up the copies still unsent an hour after the request, or whose case is now discreet (`receipt_copy.given_up`);
  - then claims the due ones, oldest first, taking back a claim left for 15 minutes (`receipt_copy.claimed`).
- **`messaging.record_receipt_copy(case, sent)`**, for `gms_worker`:
  - sent wipes the sealed fields (`receipt_copy.sent`);
  - a failure retries 10, then 20 minutes later; the third failure gives up and wipes them.
- **D08:** `citizen.receipt_copy` is an outside template with `:receipt` only (`config.message_template_variables`, `TemplateLinter::VARIABLES`). The language file key is `notice.receipt_copy`, linted like the notices.
- **App:**
  - `App\Actions\Citizen\ReceiptCopies` and `POST /api/v1/cases/{caseId}/receipt-copy` (operation `requestReceiptCopy`, 202);
  - `App\Actions\Messaging\SendReceiptCopies` and `gms:receipt-copies-send`, every minute on the sender, on the channels `GMS_NOTICE_CHANNELS` enables;
  - `App\Domain\Intake\ContactAddress` checks a phone or email address for both this and the confidential contact.
- The gateway gets a fresh reference for each try, never the case. Nothing logs the address, the receipt or the text.

`tests/Database/ReceiptCopiesTest.php` covers it.

## Hold requests (issue #364)
An officer asks for a hold; a supervisor approves or declines it (staff-console-map.md T9 "PutOnHold → supervisor ApproveHold"; Q142). Until now only a supervisor or the queue handler put a case on hold directly (#154, #158), and that stays.

- **`cases.hold_requests`:** what the officer asks for, with the details of a hold (reason code, public reason and its language, review date), and how it was decided:
  - at most one waiting per case;
  - decided once: `approved` (with the hold it placed), `declined` (with an internal reason of 10 to 2000 characters), or `lapsed`;
  - never deleted; the details never change, and the texts may only be wiped;
  - staff who see the case read it (RLS).
- **`cases.request_hold(case, reason_code, public_reason, language, review_on, ip)`:** a case officer who sees a case in investigation asks, with the checks of `cases.put_on_hold`. Audited `hold.requested`.
- **`cases.decide_hold_request(request, approve, review_on, decline_reason, ip)`:** a supervisor, or the queue handler on a senior-official case, never the person who asked (four eyes).
  - Approving places the hold through `cases.put_on_hold`, with the requested review date or a new one within the same limits, so a request decided some days later can still be approved. The public reason becomes the hold's message in the case thread. Audited `hold.request_approved`, with the hold and the review date.
  - Declining keeps the reason for staff only; the case stays in investigation and the officer may ask again. Audited `hold.request_declined`.
  - It returns the hold, or null when declined.
- **Lapse:** a request still waiting when the case leaves investigation (a hold placed directly, a transfer, a closure) is `lapsed`.
- **Tombstone:** the public reason and the decline reason are wiped.
- **Approvals:** a waiting request by someone else shows in the C03 Approvals tab for supervisors, and as an approval waiting in the notification centre for supervisors and, on a senior-official case, the queue handler (`messaging.staff_notice_items`). Office heads do not see it, as they cannot decide it. The staff alerts count it as every approval waiting.
- **App:** `App\Actions\Cases\RequestHold`, `DecideHoldRequest` (`approve`, `decline`) and `ListHoldRequests`, in the staff RLS context, mapping refusals through `TransitionErrors`.

`tests/Database/HoldRequestsTest.php` covers it.

## No-response requests (issue #366)
An officer asks to close a case for no response; a supervisor approves or declines it (staff-console-map.md T20 "CloseNoResponse → supervisor approval"; domain-model.md T20; Q143). A supervisor or the queue handler can still take T20 directly (#150).

- **`cases.no_response_requests`:** who asked and how it was decided:
  - at most one waiting per case;
  - decided once: `approved` (T20 was taken), `declined` (with an internal reason of 10 to 2000 characters), or `lapsed`;
  - never deleted; the decline reason may only be wiped, at the tombstone;
  - staff who see the case read it (RLS).
- **`cases.request_no_response_closure(case, ip)`:** a case officer who sees a case awaiting the citizen asks, only once `messaging.no_reply_due` holds (the no-reply period and, with a channel, both reminders). Audited `no_response.requested`.
- **`cases.decide_no_response_request(request, approve, decline_reason, ip)`:** a supervisor, or the queue handler on a senior-official case, never the person who asked (four eyes).
  - Approving takes T20 through `cases.staff_transition`, which checks the period again: a shutdown declared since the request moves it on, and the approval is refused until then. Audited `no_response.request_approved`.
  - Declining keeps the reason for staff only; the case still awaits the citizen and the officer may ask again later. Audited `no_response.request_declined`.
  - It returns whether T20 was taken.
- **Lapse:** a request still waiting when the case leaves awaiting_citizen (the citizen answers, or T20 is taken directly) is `lapsed`.
- **Approvals:** as hold requests (#364): the C03 Approvals tab for supervisors, and an approval waiting in the notification centre for supervisors and, on a senior-official case, the queue handler. Office heads do not see them, as they cannot decide them.
- **App:** `App\Actions\Cases\RequestNoResponseClosure`, `DecideNoResponseRequest` (`approve`, `decline`) and `ListNoResponseRequests`, in the staff RLS context, mapping refusals through `TransitionErrors`.

`tests/Database/NoResponseRequestsTest.php` covers it.

## Decided requests in the staff notification centre (issue #368)
The officer who asked for a hold (#364) or a closure for no response (#366) is told when a supervisor decides it (notifications.md §6; Q144).

- `messaging.staff_notice_items` (migration `2026_12_10_012500_list_request_decided_items.php`) lists **`request_decided`** (`StaffNoticeKind::RequestDecided`): a request I asked was approved or declined, on a case I can see, dated when it was decided, for 30 days.
- A lapsed request is not listed. The item does not say why a request was declined; `ListHoldRequests` and `ListNoResponseRequests` do.
- The staff alerts count it as any new item; nothing else changes.

`tests/Database/RequestDecidedItemsTest.php` covers it, including that `StaffNoticeKind` lists every kind the function returns.

## Citizen accounts and phone OTP sign-in, part a (issue #370)
Migration `2026_12_10_012600_create_phone_otp_sign_in.php` (domain model §4.1; data-model.md §3, §7; threat model §5.3 pathway 2, TM-3.5; notifications.md §9; Q145):
- **`identity.citizen_accounts`**: an identified filer's account. A phone account is keyed by the number's HMAC under `blind-index` (`phone:+2519…`); the number is P2 (`identity.citizen_accounts.phone_enc`). The Fayda columns wait for the Fayda sign-in. Kind, keys and creation never change; accounts are not deleted here. RLS is on and forced; no role reads it.
- **`identity.otp_challenges`**: one code asked for. Only the code's HMAC under `blind-index` is kept, bound to the challenge (`otp:<challenge>:<code>`). The number and the code are sealed with contact-kek for the sender; the P2 number waits for the account. All are wiped once the code is used, tried wrongly 5 times, or past its 5 minutes. A guard keeps what was asked, lets the secrets only be wiped and the tries only go up, keeps a used code used, and refuses deletes for 2 days. RLS is on and forced; no role reads it.
- **`citizen.start_phone_otp(challenge, phone lookup, locale, code hash, P2 number, sealed number and code)`**, for `gms_citizen`: 3 codes per number per hour, 10 per 24 hours, and 2000 a day across all numbers (Addis Ababa day); past any, `54000`. One number at a time (advisory lock). Audited `otp.requested`, without the number.
- **`citizen.verify_phone_otp(challenge, code hash)`**, for `gms_citizen`: unknown is `P0002`; used, past 5 minutes, given up or tried 5 times is `55000`. A wrong code counts and returns null (`otp.wrong_code`); the 5th ends the code. The right code finds or makes the account (`citizen_account.created`), marks the code used and returns the account (`otp.verified`).
- **`identity.tidy_otp_challenges()`**, for `gms_worker`: wipes what spent codes no longer need and deletes challenges older than 2 days; returns how many went.
- **App:** `App\Actions\Citizen\PhoneSignIn` (`start`, `verify`, `phoneLookup`); `OtpLimitReached` and `OtpCodeEnded` in `App\Domain\Identity`. Numbers are checked by `ContactAddress` (`+2519…`, `+2517…`).
- Not yet: the sender and the tidy schedule (part b), the account session and `/api/v1` sign-in (part c), identified filing and "My grievances" (part d).

`tests/Database/PhoneOtpSignInTest.php` covers it.

## Sending the phone OTP codes, part b (issue #372)
Migration `2026_12_10_012700_create_otp_sender.php` (notifications.md §5.3, §9; TM-3.5; Q145, Q146):
- **`messaging.claim_otp_codes(limit)`**, for `gms_worker`: the live codes not yet sent (under 5 minutes, not used, under 5 wrong tries, still sealed), oldest first; a claim left for a minute is taken back.
- **`messaging.record_otp_code(challenge, sent)`**, for `gms_worker`: only a code still claimed and sealed (`55000` otherwise, such as one used meanwhile). Sent wipes the sealed number and code (`otp.sent`). A failure gives the code up and wipes them and the P2 number (`otp.given_up`): a retry would come too late, and the citizen asks again.
- **D08:** `citizen.otp` is an outside template with `:code` only (`config.message_template_variables`, `TemplateLinter::VARIABLES`); the language key is `notice.otp`, linted like the notices, with the §5.3 text.
- **`messaging.staff_system_alerts_at`** adds **`otp_budget_spent`** for administrators: 2000 codes asked for in the Addis Ababa day, dated at the 2000th, with the day's count as `tries` and `sms` as the channel (`SystemAlertKind::OtpBudgetSpent`).
- **App:**
  - `App\Actions\Messaging\SendOtpCodes` and `gms:otp-send`, every minute on the sender, when `GMS_NOTICE_CHANNELS` enables SMS. Paused SMS (D16) is skipped with a warning. Quiet hours and discreet mode do not apply.
  - `App\Support\Messaging\OtpCodeRenderer`.
  - `gms:otp-tidy`, hourly on the worker: `identity.tidy_otp_challenges`.
- The gateway gets a fresh reference for each code, never the challenge. Nothing logs the number, the code or the text.

`tests/Database/OtpSenderTest.php` covers it.

## Citizen account sessions, part c (issue #374)
Migration `2026_12_10_012800_create_citizen_sessions.php` (threat model §5.3 pathway 4, TM-3.3; ASVS V7; Q147):
- **`identity.citizen_sign_ins`**: only the SHA-256 of each 256-bit token, which the citizen site makes and shows once. 7 days unused or 30 days in all; at most 5 live per account. RLS is enabled and forced. A guard keeps the account, token and times, keeps an ended session as it ended, never moves the last use back, and allows a delete only 30 days after the end.
- **`citizen.sign_in_phone_otp(challenge, code hash, session hash)`**, for `gms_citizen`: `citizen.verify_phone_otp`, then a session for a right code, with the count of wrong codes on the number since the last sign-in (TM-3.3). A wrong code returns no row. A hash that is not one is refused (`22023`) before the code counts. `gms_citizen` loses EXECUTE on `citizen.verify_phone_otp`.
- **A sixth session** ends the least recently used one (`limit`).
- **`citizen.account_session(session hash)`**: the account and session, or no row; the last use is noted at most once a minute.
- **`citizen.end_account_session(session hash, session or NULL)`**: signs out (`signed_out`), or ends another session of the same account (`ended`); false otherwise.
- **`citizen.list_sign_ins(session hash)`**: the live sessions, most recently used first, marking the current one (ASVS V7.5).
- **`identity.tidy_citizen_sign_ins()`**, for `gms_worker`: deletes sessions 30 days after they end, by sign-out, expiry or 7 days unused.
- **Audit:** `citizen_session.started` (with the account) and `citizen_session.ended` (with why). Never the token.
- **App:**
  - `PhoneSignIn::verify` now returns an `App\Domain\Identity\AccountSession`.
  - `App\Actions\Citizen\AccountSessions`: check, sign out, end and list.
  - `gms:account-sessions-tidy`, daily on the worker.

`tests/Database/AccountSessionsTest.php` covers it.

## Identified filing and My grievances, part d (issue #378)
Migration `2026_12_10_012900_create_identified_filing.php` (A25; Q148):
- **`citizen.register_identified_case(session hash, submission, receipt lookup, PIN hash)`**, for `gms_citizen`: T1 for the account of a live sign-in, on the web or app channel. The case is `identified` and `filer_ref` is the account. It still gets a receipt and PIN. No live sign-in is refused (`28000`); any other mode is refused (`22023`).
- **`intake.create_case`** takes an identified filing only with an existing account (`22023` otherwise); an identified map point is refused (`0A000`) until it is taken. `citizen.register_case` and `intake.register_assisted_case` still refuse identified filing (`0A000`).
- **Account proofs:** `identity.make_account_proof(account, case, expiry)` makes `a.` proofs, an HMAC of `a|account|case|expiry` under `identity.proof_secrets`. `identity.check_proof` now takes `r.` and `a.` proofs; an account proof opens a case only while the case is identified and points at that account, so every `citizen.*` case function takes either. `citizen.request_receipt_copy` still needs the case's own receipt.
- **`citizen.account_cases(session hash)`**, for `gms_citizen`: the account's identified cases, newest first, each with a 15-minute account proof; no rows without a live sign-in.
- **Index:** `cases_identified_filer_idx` on `cases.cases (filer_ref)` for identified cases.
- **App:**
  - `App\Actions\Intake\RegisterCase::handleIdentified(submission, PIN, session token)`; `App\Domain\Identity\NotSignedIn` for no live sign-in.
  - `App\Actions\Citizen\MyCases::list(token)` returns `App\Domain\Identity\MyCase` values.

`tests/Database/IdentifiedFilingTest.php` covers it.

## Identified filer for the assigned officer, part f (issue #382)
Migration `2026_12_10_013000_create_identified_filer_view.php` (domain model §4.1; Q150):
- **`cases.identified_filer(case, source IP)`**, for `gms_staff`: the account's sealed phone number and name, only for the officer on the case's open assignment, acting as case officer or independent-queue handler, who sees the case. Anyone else gets `42501`, and a case the caller cannot see (an excluded official included) gets `P0002`. A case that is not identified gives no row.
- **Audit:** `identified_filer.viewed` for each view, with the case and the officer's role, never the number or name.
- **App:** `App\Actions\Cases\ShowIdentifiedFiler` opens the fields (`IdentifiedFiler`, the name null until the citizen gives one); `FilerContactNotAllowed` for anyone but the assigned officer.

`tests/Database/IdentifiedFilerViewTest.php` covers it.

## The name on a citizen account, part g (issue #384)
Migration `2026_12_10_013100_create_account_name.php` (data model §3; DPIA §4.2; Q151):
- **`citizen.account_name(session)`**, for `gms_citizen`: the signed-in account's own sealed name, or no row without a live sign-in.
- **`citizen.set_account_name(session, sealed name or NULL)`**, for `gms_citizen`: sets or clears the name; `false` without a live sign-in, and nothing changes.
- **Audit:** `citizen_account.name_set` or `citizen_account.name_cleared`, with the account as the subject, never the name.
- **App:** `App\Actions\Citizen\AccountName` seals and opens the name (`identity.citizen_accounts.display_name_enc`); `NotSignedIn` without a live sign-in. `GET` and `PUT /api/v1/account/name` (`AccountController::name`, `setName`) answer no-store.

`tests/Database/AccountNameTest.php` covers it.

## Sign-in with Fayda, part h (issue #386)
Migration `2026_12_10_013200_create_fayda_sign_in.php` (port list §7; domain model §4.1; DPIA §4.2; Q152):
- **`citizen.sign_in_fayda(sub lookup, sealed sub, sealed name or NULL, language, session)`**, for `gms_citizen`: finds the account by the pairwise `sub`'s blind index (`fayda_sub_lookup`), or makes a `fayda` account, and starts a session through `identity.start_citizen_sign_in` (Q147). A session that is not a SHA-256, or no `sub`, gets `22023`.
- **The name:** kept only when the site passes one, that is when the citizen asked to use their verified name; otherwise the account's name is left as it is.
- **Audit:** `fayda.verified` for every sign-in, `citizen_account.created` (`{"kind": "fayda"}`) for a new account, `citizen_account.name_set` (`{"source": "fayda"}`) when the name is kept. Never the `sub` or the name.
- **App:** `App\Actions\Citizen\FaydaSignIn`. `start()` gives the eSignet address and a flow sealed with the app key for 10 minutes; `finish()` opens it, checks the state, exchanges the code through `App\Ports\FaydaClient`, and signs in. `FaydaSignInFailed` for a bad, changed or ended flow, a wrong state or a refused code; `FaydaUnavailable` until Fayda and `GMS_FAYDA_REDIRECT_URI` are set.

`tests/Database/FaydaSignInTest.php` covers it.

## The represented person's consent (issue #392)
Migration `2026_12_10_013300_create_representations.php` (domain model §4.1; data model §3; screen A06; Q155):
- **`identity.representations`:** one row per case filed by a representative (`filed_by = 'representative'`). A trigger on `cases.cases` makes it when the case is filed, from any channel; cases filed before are backfilled. The representative is the case's filer, so the row does not copy them; the represented person's name stays in the vault.
- **Consent:** not recorded at first. Once recorded, the row holds when, how (`in_person`, `phone` or `letter`), by whom and in which role, all or nothing, and never changes. A row is never deleted. Row-level security is forced, and no role reads the table directly.
- **`cases.record_representation_consent(case, how, ip)`**, for `gms_staff`: the staff who write internal notes (Q63), on a case they can see. A case not filed by a representative, or one whose consent is already recorded, gets `55000`. Audited as `representation.consent_recorded`, with only `{"how": …}`.
- **`cases.case_representation(case)`**, for `gms_staff`: the consent of a case they can see, or no row when the case was not filed by a representative.
- **App:** `App\Actions\Cases\RecordRepresentationConsent` and `ShowRepresentation`.

`tests/Database/RepresentationConsentTest.php` covers it.

## The case audit trail and case views (issue #394)
Migration `2026_12_10_013400_create_case_audit_trail.php` (screen C05g; FM-094; Q156):
- **`audit.record_case_view(case, ip)`**, for `gms_staff`: appends `case.viewed` each time a person opens the workspace of a case they can see. The role is the first of the case roles they hold (case officer, supervisor, office head, triage officer, independent queue handler, appellate officer, grievance office head, intake clerk, translator, auditor, DPO, President's Office viewer), or none. The event has the case as its subject, no data, and the source address the staff console passes. A tombstoned case, or one the person cannot see, gets `P0002` and no event.
- **`audit.case_trail(case, before, limit)`**, for `gms_staff`, on a case they can see: its events newest first, 1 to 200 to a page (`22023` otherwise), the next page asking for ids below the last one. Each row has the id, the time, the actor's kind, reference and role, the staff member's name for a staff actor, and the action. Not the event's data, subject or source address: those stay on the auditor's page (C20, Q88).
- **App:** `App\Actions\Audit\RecordCaseView` and `ListCaseAuditTrail`.

`tests/Database/CaseAuditTrailTest.php` covers it.

## The case overview and its SLA clocks (issue #396)
Migration `2026_12_10_013500_create_case_overview.php` (screen C05; Q157):
- **`cases.case_overview(case)`**, for `gms_staff`, on a case they can see: the internal state beside the public stage the citizen sees (`cases.public_stage`), when the state changed, the closure reason and the case it was merged into, sensitivity, channel, who filed and in which identity mode, the language, the urgent flag, escalation level, transfer and appeal counts, category, the lead office and its name, the office and officer on the open assignment, the SLA health (`sla.case_health`), and two flags: a represented person's consent not yet recorded (#392), and an open duplicate suspicion. Not the filer, the description or the map point. A tombstoned case, or one the person cannot see, gets `P0002`.
- **`sla.case_clock_view(case)`**, for `gms_staff`, on a case they can see: every clock, oldest first, with its kind, generation, start, first due time, the due time it has now (for a running clock, after pauses, holidays and extensions, as `sla.clock_due_at` reckons it), its extension days, the share of its time used (running clocks only, to one decimal), whether it is paused now, and when it stopped and whether it met its first due time.
- **App:** `App\Actions\Cases\ShowCaseOverview` and `ListCaseClocks`.

`tests/Database/CaseOverviewTest.php` covers it.

## Adding your identity to an anonymous case, part a (issue #398)
Migration `2026_12_10_013600_create_identity_upgrade.php` (screen A23; domain-model.md §4.1; Q158):
- **`cases.guard_identity`**, a trigger on `cases.cases`: the identity mode only moves forward (unset to any mode; anonymous to confidential or identified; confidential to identified) and never back. A filer, once set, never changes and never clears, except in the update that tombstones the case (the retention job). Anything else gets `55000`.
- **`citizen.add_identity(session hash, case, proof)`**, for `gms_citizen`: with a live sign-in (#376) and the case's proof, an anonymous case that is not closed becomes identified, and its filer is the signed-in account. No live sign-in gets `28000`; a wrong proof or a tombstoned case gets `P0002`; a case that is not anonymous, or is closed, gets `55000`. Audited as `case.identity_added` with no data and no actor reference. It returns an account proof for 15 minutes, as identified filing does (#378). The receipt and PIN keep working. Nothing is sent to the case team.
- **App:** `App\Actions\Citizen\AddIdentity`; on /api/v1, `POST /account/cases/{caseId}/identity` (operation `addIdentity`), with the session as the bearer token and the case proof in the body.

`tests/Database/AddIdentityTest.php` covers it.

## Adding your identity to an anonymous case, part b: confidential (issue #400)
Migration `2026_12_10_013700_create_identity_seal.php` (screen A23; domain-model.md §4.1, §4.2; Q159):
- **`citizen.seal_identity(case, proof, sealed values)`**, for `gms_citizen`: the holder of the proof for an anonymous case that is not closed seals a name (and the represented person, when a representative filed the case) under vault-kek and, optionally, a contact under contact-kek, with the same checks as a confidential filing (#74). The case becomes confidential; its filer is a new random (v4) vault pointer, which `cases.guard_identity` (#398) lets an anonymous case take once. No sign-in is needed. A wrong proof or a tombstoned case gets `P0002`; a case that is not anonymous, or is closed, gets `55000`; missing or malformed sealed values, or a representative's case without the represented person, get `22023`. Audited as `case.identity_sealed`, recording only whether a contact was given.
- **App:** `App\Actions\Citizen\SealCaseIdentity`, which seals the values with `SealIdentity` before they leave the process; on /api/v1, `POST /cases/{caseId}/confidential` (operation `sealIdentity`), with the case proof as the bearer token.

`tests/Database/SealIdentityTest.php` covers it.

## Hotline and emergency numbers (issue #402)
Migration `2026_12_10_013800_create_hotlines.php` (screens A01, A02b, B04; Q09, Q160):
- **`config.hotlines`**: one row for each of four fixed kinds: `police`, `ambulance`, `fire` and `gms` (the grievance hotline). `emergency` is generated (every kind but `gms`). Each row has a number of 3 to 10 digits, `confirmed` (false until the client confirms it) and `shown`. Police 991, ambulance 907 and fire 939 are seeded from Q09, unconfirmed; the GMS hotline has no row until an administrator adds it. Staff read it; RLS is forced.
- **`config.hotline_changes`**: every change, with its number, confirmed, shown, reason (10 to 2000 characters), who changed it, when, and the step-up it spent. Only administrators read it.
- **`config.set_hotline(kind, number, confirmed, shown, reason, source IP)`**, for `gms_staff`: administrators only (`42501`). Spaces and dashes are dropped from the number. A call that changes nothing returns false and spends no step-up. Otherwise it spends a fresh `config.hotline` step-up, saves the row and the change, and audits `config.hotline_changed` (kind, number, confirmed, shown). A NULL confirmed or shown gets `22023`; a bad kind, number or reason fails its check.
- **`citizen.hotlines()`**, for `gms_citizen`: the shown numbers, emergency lines first and the GMS hotline last, each with whether it is confirmed.
- **App:** `App\Actions\Config\Hotlines` (`list`, `set`) for the admin panel; `CitizenDirectory::hotlines` and, on /api/v1, `GET /hotlines` (operation `listHotlines`), with labels from the `api.hotline.*` lang keys, cached publicly for 5 minutes.

`tests/Database/HotlinesTest.php` covers it.

## Admin panel roles (issue #412)
Migration `2026_12_10_013900_create_staff_admin_roles.php` (ADR-0022; staff-console-map.md §5, §7):
- **`access.role_catalogue.admin_panel`**: true for the roles the admin panel serves: `administrator`, `auditor`, `dpo`, `translator`, `language_reviewer`, `content_owner`, `grievance_office_head` and `shutdown_deputy`.
- **`access.staff_admin_roles()`**, for `gms_staff`: the signed-in staff member's admin-panel roles in force, sorted. It is empty (never NULL) when there are none or the account is not active. It runs as SECURITY DEFINER.
- **App:** `App\Actions\Access\AdminPanelAccess` (`roles`, `allows`, `hasAny`). `StaffUser::canAccessPanel('admin')` admits anyone with an admin-panel role. Each page then checks its own roles: `AdministratorsOnly` (hotlines, channels, feature flags, AI switches, system health) or `AuditReviewersOnly` (audit integrity).

`tests/Database/StaffAdminRolesTest.php` and `tests/Staff/AdminRolesPagesTest.php` cover it.

## Holiday dates for the staff site (issue #414)

Migration `2026_12_10_014000_grant_holiday_calendar_reads.php`.

- **`sla.gregorian_of(integer, integer, integer)`** and **`sla.local_today()`** are now granted to `gms_staff`. `HolidayCalendar::year` (#287) uses them to put each fixed holiday on its date in the year asked and to mark past dates read-only; without them the year view failed for staff. Both are plain date arithmetic over no table, and stay out of reach of `gms_citizen` and `gms_worker`.
- **App:** the D07 page, `App\Filament\Admin\Pages\HolidayCalendarPage`, at `/admin/holidays` for content owners.

`tests/Database/HolidayCalendarTest.php` and `tests/Staff/HolidayPageTest.php` cover it.

## Staff last sign-in (issue #448)

Migration `2026_12_10_014100_create_staff_last_sign_ins.php` (staff-console-map.md §5, D11; Q163):
- **`audit.events_sign_in_idx`**: a partial index on `audit.events (actor_ref, occurred_at DESC)` for the `auth.signed_in` events, so each account's newest sign-in is one index step.
- **`access.staff_last_sign_ins()`**, for `gms_staff`: every staff account with the time of its newest `auth.signed_in` staff event, or NULL when it never signed in. Only an active administrator may call it; anyone else gets `insufficient_privilege`. It returns no source address, no factor and no other event, and runs as SECURITY DEFINER because `audit.events` lets an administrator read only their own events.
- **App:** `StaffAccounts::lastSignIns`; the D11 page, `StaffAccountsPage`, shows it in Addis Ababa time, or "Never".

`tests/Database/StaffLastSignInsTest.php` and `tests/Staff/StaffAccountsPageTest.php` cover it.

## Who may be given a task on a case (issue #494)

Migration `2026_12_10_014200_create_task_assignees.php` (screen-index.md C05e; staff-console-map.md C05; Q128):
- **`cases.task_assignees(case)`**, for `gms_staff`: the colleagues `cases.add_case_task` accepts as the assignee of a task on the case, by name: active staff who handle cases (case officer, supervisor, office head, independent queue, appellate officer), with that role in force, who see the case under the same rules as everyone (never an excluded person; a senior-official case only for the independent queue). The caller must see the case (P0002 otherwise) and handle cases (42501). It returns the id and the name only.
- It runs as SECURITY DEFINER, because staff read only part of `access.staff_users` and `access.role_assignments`, and is VOLATILE, because it sets `app.staff_id` to each candidate in turn to ask `cases.staff_can_see`, as `cases.add_case_task` does, and sets it back.
- **App:** `CaseTasks::assignees`; the C05 page's "Add a task" offers these colleagues.

`tests/Database/CaseTaskAssigneesTest.php` and `tests/Staff/CaseAddTaskPageTest.php` cover it.

## Who may own a corrective action (issue #516)

`cases.corrective_action_owners(p_office uuid)` lists, by name, the staff an action of the office may be given to. These are the staff for whom `cases.corrective_owner_ok` holds, the same check `cases.open_corrective_action` and `cases.change_corrective_action` make. It is for the C16 page's owner picker (Q115).

- It is SECURITY DEFINER, STABLE, and runs for `gms_staff` only (`REVOKE … FROM PUBLIC`).
- An office that does not exist or is not active raises P0002.
- A caller who is not a supervisor or office head of that office raises 42501, through `cases.corrective_action_manager`.

`CorrectiveActions::owners` wraps it. `CorrectiveActions::offices` lists the active offices the person manages: they act as a supervisor or office head, and their scope covers the office. `CorrectiveActionOwnersTest` covers the function.

## Whether a clock change is waiting (issue #538)
Migration `2026_12_10_014600_create_clock_change_waiting.php` lets the C05 case page tell whether a clock change is waiting (sla-escalation.md §2.3; Q67).

- `sla.clock_change_waiting(case)` is SECURITY DEFINER and callable by `gms_staff`. It answers only for a case the person sees, and NULL for any other.
- A change is waiting while the case's resolution clock runs and `sla.policy_version_at(category, urgent, registered at)` is a version other than the case's own: the same test `sla.confirm_clock_change` makes.
- `sla.policy_version_at` stays private to the owner.

`App\Actions\Sla\ListClockChanges` reads it, with the confirmed changes of `sla.policy_changes`, newest first. `CaseClockChangePageTest` covers it.

## The unseal page reads the unseal window (issue #544)
Migration `2026_12_10_014700_grant_unseal_window.php` lets `gms_staff` call `identity.unseal_window()`, the 24 hours an approved unseal stays open (threat-model.md §6.4). The C12 page shows until when the person who asked may read the identity, with the same figure `identity.unseal_read` checks. The function returns a constant and reads no table.

`App\Actions\Identity\ListUnsealRequests` reads `identity.unseal_requests` and `identity.unseal_approvals` under RLS: the requests on the cases the person sees, newest first, each with its decisions. It never reads the vault. `UnsealPageTest` covers it.

## Asking for an unseal again after an approval ran out (issue #546)
Migration `2026_12_10_014800_expire_unseal_on_request.php` replaces `identity.request_unseal` (threat-model.md §6.4).

- Nothing set an unseal request to `expired`. An approval left unused stayed `approved`, so `unseal_requests_one_open_per_case` refused every later request on the case.
- The function now first marks the case's `approved` request `expired` once `identity.unseal_window()` has passed since the second approval. It then inserts the new request.
- An approval still open keeps refusing a new request (23505).
- `identity.unseal_read` already refused a request past its window, and still does.

`ListUnsealRequests::handle` takes an optional case, for the C05 case page. `VaultUnsealTest` and `CaseUnsealRequestPageTest` cover it.

## Finding the case of a data-subject request (issue #560)
Migration `2026_12_10_014900_find_subject_request_case.php` adds `audit.subject_request_case_id(reference)` for the C21 data-subject requests page (Q171).

- It is SECURITY DEFINER and callable by `gms_staff`. Only the DPO in force (`sla.staff_acts_as(ARRAY['dpo'])`) may call it; anyone else gets 42501.
- It returns the id of the case with that reference, trimmed and upper-cased, or NULL if there is none.
- It is not audited: it reveals only that a reference exists, and recording the request is audited.

`SubjectRequests::caseByReference` wraps it. `SubjectRequestsTest` and `SubjectRequestsPageTest` cover it.

## The desk receipt by SMS (issue #566)
Migration `2026_12_10_015000_send_desk_receipt.php` sends the receipt of a desk filing to the citizen by SMS only, to their own phone (staff-console-map.md C14; ADR-0027, proposed; Q83; Q141; Q174).

- **`intake.send_desk_receipt(case, wrapped key, sealed phone, sealed receipt, ip)`**, for `gms_staff`:
  - Only the clerk who filed the case (`intake.assisted_intakes`), within 10 minutes of filing; anyone else gets 42501.
  - Never in discreet mode (55000), as for A15.
  - It inserts the case's one row in `messaging.receipt_copies` (channel `sms`, the case's language); a second call breaks the table's key (23505).
  - It is audited as `receipt_copy.requested`, naming the clerk, their role and the desk's address, with `{"channel": "sms", "at": "desk"}`.
  - The receipt sender sends, retries, gives up and wipes it exactly as for A15.
- **`intake.desk_receipt_state(case)`**, for `gms_staff`: `sending`, `sent` or `not_sent` (given up), only for the clerk who filed the case and only for a day; NULL for anyone else, or when no text was queued. Never the phone, the receipt or the text.
- **The actions:**
  - `RegisterAssistedCase` takes the citizen's phone as an optional last argument. It checks the phone (`ContactAddress`), seals it and the receipt with contact-kek (`VaultCipher`), and calls `intake.send_desk_receipt` in the same transaction as `intake.register_assisted_case`.
  - If the text may not be queued (discreet mode), nothing is filed, and the clerk is told why.
  - Without a phone, nothing carries the receipt.
  - `DeskReceipts::state` reads the state for the C14 page.

`tests/Database/DeskReceiptTest.php` covers it.

## The paper scan at the desk (issue #574)
Migration `2026_12_10_015100_add_desk_evidence.php` lets the clerk who filed a case at a desk add the paper form's scan to it (staff-console-map.md C14 part d; Q176). A new desk case has no officer, so `evidence.staff_add_evidence` refuses the clerk.

- **`intake.add_desk_evidence(case, kind, object key, sealed name, mime type, size, sha256, wrapped key, ip)`**, SECURITY DEFINER, for `gms_staff`:
  - Only the clerk who filed the case (`intake.assisted_intakes`), with an active account, within 30 minutes of filing; anyone else, or any other case, gets 42501.
  - A closed case gets 55000. The kind is `file` or `paper_scan` (22023).
  - At most `intake.desk_file_cap()` (10) files by the clerk on the case, and never past `evidence.staff_file_cap()` (50) staff files in all (54000).
  - It inserts the item, pending its scan, and the custody event `uploaded` naming the clerk. It is audited as `evidence.uploaded` with the clerk's role and `{"kind", "mime_type", "size_bytes", "at": "desk"}`.
- **`intake.desk_file_cap()`** returns 10. Both functions are revoked from PUBLIC and granted to `gms_staff`.
- **The action:** `UploadEvidence::atDesk` seals the bytes exactly as `UploadEvidence::handle` does, calls the function, and deletes the object again if it refuses.

`tests/Database/DeskEvidenceTest.php` and `tests/Staff/DeskScanPageTest.php` cover it.

## Texts cleared at the tombstone (issue #621)
Migration `2026_12_10_015200_clear_texts_at_tombstone.php` clears the staff-written texts that were still kept after the deletion job reduced a case (data-model.md §11 test 11).

- **Six tables gain `texts_cleared_at`:** `cases.case_links`, `cases.case_parties`, `cases.conflict_declarations`, `cases.duplicate_suspicions`, `cases.letters` and `ai.suggestions`.
- **`cases.texts_tombstoned()`**, SECURITY DEFINER, revoked from PUBLIC, run by the trigger `texts_tombstone` after `tombstoned_at` is set on `cases.cases`. For the case, it sets `texts_cleared_at` and:
  - clears `reason` and `remove_reason` of every link to or from it;
  - clears a removed party's `remove_reason`;
  - clears `reason` and `clear_reason` of its conflict declarations;
  - clears `reason` and `clear_reason` of every duplicate suspicion on either side;
  - clears a letter's `reissue_reason`;
  - sets an AI suggestion's `output` to `{}`. Its `model`, `model_version` and decision stay for D15's rates.
- **The reasons may now be NULL, only once cleared.** A `*_texts_cleared` check on each table holds the text until `texts_cleared_at` is set, and none after. The `*_removed`, `*_cleared` and `letters_reissue` checks accept a cleared text.
- **The guards let only that change through.** Each guard trigger accepts an update that sets `texts_cleared_at` once, changes nothing but the texts, and whose case (or either case) is a tombstone. Everything else they refused before is still refused. A cleared suggestion can still be counted as ignored by `ai.ignore_unanswered_suggestions`. The comparison leaves out `case_parties.is_unknown_official`: a generated column is still NULL in a BEFORE trigger.
- **On the staff site,** a cleared reason shows as "Cleared at retention" on the case page.

`tests/Database/RetentionLeavesNoTextTest.php` covers it. It also fails if a new free-text column on a table about a case (jsonb, or text with a length check) is not in its list.

## The citizen display paired with a desk, part a (issue #623)
Migration `2026_12_10_015300_create_desk_displays.php` lets a desk filing's receipt be shown on a citizen display enrolled to the desk, for a citizen with no phone or a case in discreet mode (staff-console-map.md C14; ADR-0030, proposed; Q174; Q184). Nothing in the database can open the receipt.

- **`intake.desk_displays`:** a display of a walk-in point, with its name, the SHA-256 of a one-time enrolment code (10 minutes), then the display's P-256 public key (65 bytes) and the SHA-256 of its token. Never deleted; a guard lets a row only be enrolled once, seen or retired.
- **`intake.display_receipts`:** one per case, keyed by an id the staff site picks. It holds the ciphertext, the one-time public key and the nonce until the display takes it or 10 minutes pass; then they are wiped, and the row is deleted a day later.
- **For administrators** (role `administrator`), on `gms_staff`:
  - `intake.register_desk_display(walk-in point, name, code sha256, ip)`, with step-up `intake.display_register`, audited as `desk_display.registered`.
  - `intake.retire_desk_display(display, ip)`, with step-up `intake.display_retire`, audited as `desk_display.retired`. Its token stops working and a waiting receipt is wiped.
  - `intake.list_desk_displays()`: name, walk-in point and state, never a code, key or token.
- **For the display,** on `gms_citizen`:
  - `citizen.enrol_desk_display(code sha256, public key, token sha256)` spends the code, audited as `desk_display.enrolled` by `system`.
  - `citizen.desk_display(token sha256)` returns the display while it is enrolled, and marks it seen today.
  - `citizen.take_display_receipt(token sha256)` hands out the oldest waiting receipt once, with the case's locale, and wipes it; never the case.
- **For the filing clerk,** within 10 minutes, on `gms_staff`:
  - `intake.desk_displays_for_case(case)`: the enrolled displays of the filing office's active walk-in points.
  - `intake.desk_display_key(case, display)`: the public key of one of them.
  - `intake.seal_display_receipt(id, case, display, one-time key, nonce, ciphertext, ip)`: once per case, audited as `receipt_display.sealed` naming the display. Discreet mode does not stop it: nothing leaves the desk.
  - `intake.display_receipt_state(case)`: `waiting`, `shown` or `expired`, for a day.
- **`intake.tidy_desk_displays()`**, on `gms_worker`: wipes receipts not taken in 10 minutes, deletes them a day later, and retires displays unseen for 30 days or whose code expired a day ago. `gms:desk-displays-tidy` runs it every ten minutes.
- **The seal** (`App\Support\Crypto\DisplaySeal`): ECDH P-256 with a one-time key pair, HKDF-SHA256 (salt: the one-time public key; info: `gms-desk-receipt-v1|<display>|<receipt id>`), AES-256-GCM with the receipt id as associated data and the tag appended. `App\Actions\Intake\DeskDisplays` lists the displays, seals and reads the state.

`tests/Database/DeskDisplaysTest.php` covers it. The display's key pair is made with OpenSSL there, and the receipt opened with it, as the display's browser will do (part c).

## The citizen display paired with a desk, part d (issue #623)
Migration `2026_12_10_015400_add_desk_displays_for_office.php` lets the clerk choose a display before filing.

- **`intake.desk_displays_for_office(office)`**, SECURITY DEFINER, revoked from PUBLIC, granted to `gms_staff`: the enrolled, unretired displays of the office's active walk-in points (and only while the office is active), by name. Only the id and the name come back. Anyone who is not an intake clerk in force, or whose scope does not cover the office, gets no rows.
- After filing, `intake.desk_displays_for_case` and `intake.seal_display_receipt` still decide whether the receipt may be sealed to that display.

`tests/Staff/DeskFilingDisplayTest.php` covers it.

## Conflict-of-interest transfers and the cap (issue #661)
Migration `2026_12_10_015500_exempt_conflict_transfers.php` replaces `cases.apply_transition` (SLA design §4 rule 4 and §9 rule 9; Q187).

- A T6 whose reason code is `conflict_of_interest` is allowed whatever the case's `transfer_count`, for any role that may transfer, and does not add to `transfer_count`.
- Every other T6 keeps the cap of the case's policy version: past it only a supervisor transfers, once.
- The reason code stays in the `case.state_changed` event, as for every transition.
- The escalation to L3 at the cap reads `transfer_count`, so a conflict transfer never brings it.
- down() puts back the function of `2026_12_10_003000_use_case_policy_numbers.php`.

`tests/Database/CaseStateMachineTest.php`, "lets a conflict-of-interest transfer past the cap, and does not count it", covers it.
## Exclusions follow descendants, and the nightly re-check (issue #665)
Migration `2026_12_10_015600_inherit_and_recheck_exclusions.php` (threat model §6.8 and §11 item 6; domain-model.md §5; Q188).

- **`cases.case_descent`** (view, no grants): a split part comes from the case it was split off (`case_links` kind `split_from`); a retaliation follow-up comes from the case whose check-in was answered yes. Neither edge is ever removed.
- **`cases.expected_exclusions(case)`**: the `reported_official`, `line_manager` and `declaration` rows a case should hold, from its own parties and declarations and those of every case it was made from. Revoked from PUBLIC.
- **`cases.sync_exclusions(case)`**: brings one case's derived rows into line, keeping rows that stay (and their `created_at`), and returns how many were missing and extra. Manual rows are left alone. Revoked from PUBLIC.
- **`cases.refresh_exclusions(case)`** now syncs the case and every case made from it, so parties, declarations and directory changes reach split parts and follow-ups. A declaration on a case also reaches its descendants at once, by the trigger `conflict_declarations_reach_descendants`.
- **`cases.check_exclusions()`**, SECURITY DEFINER, granted to `gms_worker` only: syncs every case, writes `case.exclusions_repaired` by `system` for each case that drifted (`{"missing": n, "extra": n}`, subject `cases.cases:<id>`, no case id, so the case's own trail does not show it), and adds a row to **`cases.exclusion_checks`** (cases checked and repaired, rows missing and extra; RLS on and forced, no grants). `App\Actions\Cases\CheckExclusions` runs it; `gms:exclusions-check` runs that nightly at 02:25.

`tests/Database/ReportedPartyTest.php` covers it.

## The DPO alert on exclusion drift (issue #667)
Migration `2026_12_10_015700_alert_dpo_on_exclusion_drift.php` (threat model §6.8; notifications.md §6; Q188). Part b of #665.

- **`messaging.staff_system_alerts_at`** gains `exclusion_drift`, for the role `dpo` only: one per row of `cases.exclusion_checks` in the 7 days up to the time asked that repaired a case, dated at the run. `tries` is the cases checked and `failed` the cases repaired. It names no case and no person; the audit log (C20) lists the cases as `case.exclusions_repaired`.
- `App\Domain\Messaging\SystemAlertKind::ExclusionDrift`; the notification centre page labels it.

`tests/Database/StaffSystemAlertsTest.php` covers it. `down()` restores the 012700 text byte for byte.

## The alert on the contact-read cap (issue #671)
Migration `2026_12_10_015800_alert_on_contact_read_cap.php` (threat model §6.7 and §11 item 5; notifications.md §6; Q189).

- **`messaging.staff_system_alerts_at`** gains `contact_reads_capped`, for the roles `administrator` and `dpo`. There is at most one, dated at the last row of `messaging.contact_reads` in the 24 hours up to the time asked at which the hour up to it, `(read - 1 hour, read]`, held 600 reads: the same window and number as the cap in `identity.notification_contact`. `tries` is the reads in those 24 hours. It names no case and no contact; the audit log (C20) lists each read as `contact.resolved`.
- Reaching the cap again moves the alert's time on, so it is unread again.
- `App\Domain\Messaging\SystemAlertKind::ContactReadsCapped`; the notification centre page labels it.

`tests/Database/StaffSystemAlertsTest.php` covers it. `down()` restores the 015700 text byte for byte.

## The OTP budget per block of numbers (issue #691)
Migration `2026_12_10_015900_budget_otp_codes_per_prefix.php` (threat model TM-3.5; ADR-0014; Q191).

- **`identity.otp_challenges.phone_prefix`**: the block of the number, `+251` and three digits (`+2517xx` or `+2519xx`, checked), indexed with `requested_at`. Rows from before the migration have none.
- **`citizen.start_phone_otp`** takes it as its third argument (nine in all) and refuses a call without it, then refuses a 101st code for one block in a rolling hour (`program_limit_exceeded`), before the daily budget. The old eight-argument function is dropped.
- `App\Actions\Citizen\PhoneSignIn::prefix` works the block out from the normalised number.

`tests/Database/PhoneOtpSignInTest.php` covers it. `down()` drops the column and restores the 012600 function text byte for byte.

## The per-day quota on citizen files (issue #695)
Migration `2026_12_10_016000_cap_citizen_evidence_per_day.php` (threat model TM-6.4; ADR-0011 step 1; Q193).

- **`evidence.citizen_daily_bytes()`**: 2 GiB, the bytes all citizens may upload in an Addis Ababa day.
- **`citizen.add_evidence`**, after the per-case limit, takes an advisory lock and refuses (`53000`, insufficient_resources) an upload that would take the day's citizen uploads past the quota. Uploads count by their `uploaded` custody event by a citizen since midnight in Addis Ababa; staff, desk and paper-scan uploads do not.
- A partial index, `custody_events_citizen_uploads`, keeps the sum to the day's citizen uploads.
- `App\Actions\Citizen\AddEvidence` maps the refusal to `EvidenceQuotaReached`, and `/api/v1` answers 503 with `Retry-After` until midnight.

`tests/Database/EvidenceDailyQuotaTest.php` covers it. `down()` restores the 001200 function text byte for byte.

## Safe copies of Office files (issue #697)
Migration `2026_12_10_016100_keep_office_safe_copies.php` (threat model TM-6.2; ADR-0011 step 4; Q194).

- **`evidence.evidence_items.safe_mime_type`** takes the DOCX and XLSX types as well as the three image types. `App\Adapters\MetadataStripper\OfficeMetadataStripper` writes the safe copy in the same type as the original, without its document properties and authors; `evidence.record_scan` and the view are unchanged.
- The column comment on `safe_object_key` says so.

`tests/Database/EvidenceTest.php` covers it. `down()` restores the images-only check and the 001300 comment byte for byte.

## Wrong PINs since the receipt was last opened (issue #699)
Migration `2026_12_10_016200_count_receipt_failures.php` (threat model TM-3.3; ADR-0017; Q195).

- **`identity.receipts.failed_since_open`**: wrong PINs checked since the last opening, 0 to 1000000. Unlike `failed_attempts`, a lock does not reset it; only an opening does.
- **`citizen.receipt_attempt`** returns it as a fifth column, `failed_since_open`, with each proof (null on a refusal or a lock), and resets it. The return type changed, so the function was dropped and created again with the same grant.
- `App\Actions\Intake\OpenReceipt` passes it on as `ReceiptResult::$failedSinceOpen`; `/api/v1/receipts/open` answers it as `failed_since_last_open`.

`tests/Database/ReceiptCredentialTest.php` covers it. `down()` restores the 000900 function text byte for byte and drops the column.

## The alert before the quota on citizen files (issue #701)
Migration `2026_12_10_016300_alert_on_evidence_quota.php` (threat model TM-6.4; Q193, Q196).

- **`messaging.staff_system_alerts_at`** gains `evidence_quota_near`, for administrators: once the citizen uploads since midnight in Addis Ababa, summed in upload order, reach 90% of `evidence.citizen_daily_bytes()`, one alert for the day, dated at the upload that reached it. `tries` is the day's citizen uploads up to the time asked. Staff, desk and paper-scan uploads do not count.
- A refused upload leaves no row, so the alert comes before the quota is reached, not when it is.
- `App\Domain\Messaging\SystemAlertKind::EvidenceQuotaNear` and the label on the Notifications page.

`tests/Database/StaffSystemAlertsTest.php` covers it. `down()` restores the 015800 function text byte for byte.

## Safe copies of PDFs (issue #705)
Migration `2026_12_10_016400_keep_pdf_safe_copies.php` (threat model TM-6.2 and §10 item 2; ADR-0011 step 4; Q194, Q197).

- **`evidence.evidence_items.safe_mime_type`** takes `application/pdf` as well as the image and Office types. `App\Adapters\MetadataStripper\QpdfMetadataStripper` writes the safe copy through qpdf, without the document information, XMP streams, application data, comment authors and file id; `evidence.record_scan` and the view are unchanged.
- The column comment on `safe_object_key` says so.

`tests/Database/EvidenceTest.php` covers it. `down()` restores the 016100 check and comment byte for byte.

## The alert on unusual case openings (issue #711)
Migration `2026_12_10_016500_alert_on_unusual_case_views.php` (threat model TM-5.4; Q156, Q198).

- **`messaging.staff_system_alerts_at`** gains `case_views_unusual`, for the DPO: a staff member who has opened at least 50 different cases since midnight in Addis Ababa (`case.viewed` events up to the time asked), and at least three times their average day over the 7 days before. One alert, dated at the case that put the latest of them over the line. `tries` is how many staff members are over it, `failed` the most cases one of them opened. It names nobody.
- **`audit.events_case_viewed_idx`** on `audit.events (actor_ref, occurred_at)` for `case.viewed` only, so the count reads only those events.
- `App\Domain\Messaging\SystemAlertKind::CaseViewsUnusual` and the label on the Notifications page.

`tests/Database/StaffSystemAlertsTest.php` covers it. `down()` restores the 016300 function text byte for byte and drops the index.

## Counting receipt guesses (issue #717)
Migration `2026_12_10_016600_alert_on_receipt_guessing.php` (threat model §6.1 control 5, TM-3.1; ADR-0017; Q199).

- **`identity.receipt_guesses`**: per 5-minute bucket (on a 5-minute mark), `wrong_pins` and `unknown_lookups`. Counts only. RLS on and forced; no role has rights on it.
- **`identity.count_receipt_guess(p_unknown)`** adds one to the current bucket. Only the owner's functions call it.
- **`citizen.receipt_attempt`** counts each wrong PIN it checks (not tries refused while locked); otherwise as in 016200. **`citizen.receipt_lookup`** becomes plpgsql and counts a lookup that finds no receipt; its result is unchanged.
- **`messaging.staff_system_alerts_at`** gains `receipt_guessing`, for administrators: the latest bucket of the past hour whose two counts together reach five times the usual bucket of the 7 days before (up to an hour ago, 2004 buckets) and at least 20. `tries` is its wrong PINs, `failed` its unknown receipts.
- `App\Domain\Messaging\SystemAlertKind::ReceiptGuessing` and the label on the Notifications page.

`tests/Database/ReceiptCredentialTest.php` and `tests/Database/StaffSystemAlertsTest.php` cover it. `down()` restores the 016500 alert text, the 016200 `receipt_attempt` text and the 000900 `receipt_lookup` text byte for byte, and drops the table and function.

## Duplicate hints that name no case (issue #721)
Migration `2026_12_10_016700_keep_duplicate_hints_unnamed.php` (threat model TM-7.3; Q177, Q200).

- **`ai.suggestions`** gains `suggestions_duplicate_output_check`: a `duplicate` output is `{}` or `{"score": <number>}`, nothing else. Other capabilities are unchanged. Staff read `ai.suggestions` wherever they see its case, so a hint that named the other case would reveal it to someone excluded from it.
- The officer finds the other case by search and marks it as a suspected duplicate (`cases.duplicate_suspicions`), read only by staff who see both cases.

`tests/Database/AiSuggestionsTest.php` and `tests/Staff/ExclusionLeakTest.php` cover it. `down()` drops the constraint.

## Exclusions across a merge (issue #725)
Migration `2026_12_10_016800_share_exclusions_on_merge.php` (domain-model.md §3.3 and §5; threat model TM-5.3; Q188, Q202).

- **`cases.case_descent`** gains both edges of every current merge: the merged case is a child of its primary, and the primary a child of the merged case. `cases.expected_exclusions` follows the edges up, so each case of a merge holds the other's reported officials, line managers and declarations as well as its own. The recursive walks stop on the cycle (`UNION`).
- **`cases.merge_shares_exclusions`**, a trigger on `cases.cases` when `primary_case_id` changes: syncs the case and the primaries before and after. A reopened case (T22 clears `primary_case_id`) and its former primary go back to their own exclusions.
- The nightly `cases.check_exclusions` derives the same rows, so it repairs nothing after a merge.

`tests/Database/ReportedPartyTest.php` covers it. `down()` drops the trigger and function and restores the 015600 view and its comment.

## Interim replies kept from the worker (issue #735)
Migration `2026_12_10_016900_keep_interim_replies_from_worker.php` (threat model TM-6.1; Q203).

- **`sla.interim_replies`** and **`sla.extensions`**: `gms_worker` loses `SELECT` and its `worker_reads` policies. Staff keep `case_visible`. The worker runs the evidence scan, so a parser bug could otherwise read every officer's explanation to a citizen.
- The worker keeps `sla.case_clocks`, `sla.clock_pauses`, `sla.escalation_events` and `sla.escalation_alerts`. `sla.cases_to_escalate` and `analytics.refresh_case_facts` are SECURITY DEFINER and read the two tables as their owner.

`tests/Database/RoleMatrixTest.php` covers it: the reviewed grants no longer list the two tables, and the worker gets a permission error on both. `down()` restores the grants and policies from 002700.


## Statement timeouts for the two sites (issue #739)
`database/sql/roles.sql` now sets, for each new connection of the role (threat model §8; Q204, working values):

- **`gms_staff`:** `statement_timeout` 30 s, `idle_in_transaction_session_timeout` 60 s.
- **`gms_citizen`:** `statement_timeout` 15 s, `idle_in_transaction_session_timeout` 30 s.
- `gms_worker` and `gms_report` have none, so nightly jobs and exports may read for longer.

On a cluster where the roles script already ran, run it again (it is idempotent); connections opened before that keep the old settings until they reconnect. Tests act as a role with `SET ROLE`, which does not apply role settings, so these values never stop a test. The staff case search sets its own shorter timeout for its transaction (`SearchCases`, `GMS_SEARCH_TIMEOUT_MS`, 5 s). `tests/Database/RolesTest.php` checks the four roles' settings, and `tests/Database/CaseSearchTest.php` checks that a slow search is cancelled.

## Notices held during a shutdown (issue #741)
Migration `2026_12_10_017000_hold_notices_during_shutdowns.php` (notifications.md §7 point 4; Q205).

- **`messaging.channel_held(channel, at)`:** true while a declared shutdown (`sla.shutdown_declarations`) stops that channel at that time. An `sms` shutdown stops SMS; an `internet` or `both` shutdown stops every channel. No runtime role may call it; the owner's functions do.
- **`messaging.claim_notices`:** claims nothing on a held channel, so its notices stay `queued`. It still cancels due notices that are no longer allowed. When the shutdown ends, the waiting notices are due at once and go in the sender's batches.
- **`messaging.queue_notice`:** an event joins any notice of the case and channel that is still `queued`, as well as one made in the last 15 minutes, so a case gets one notice per channel for everything that happened while it was held.

`tests/Database/NoticeSenderTest.php`, "a declared shutdown (#741, Q205)", and `tests/Database/NotificationOutboxTest.php`, "adds events to a notice that is due but still queued …", cover it. `down()` restores both functions as 003300 and 003400 made them and drops `channel_held`.

## The first administrator (issue #791)
Migration `2026_12_10_017100_create_first_admin.php` (asvs-mapping.md V6.3; ADR-0032; Q223).

- **`access.create_first_admin(name, email, password_hash)`:** makes the first administrator, once. It locks `access.staff_users` and refuses (`55000`) if any staff account exists, even a disabled one. It makes a disabled "GMS installation" account (`installation@gms.invalid`, no password) as the granter and the new administrator as the approver of the role `administrator` for the region, then refreshes the scopes and audits `access.first_admin_created`. It takes only an Argon2id hash.
- Revoked from `PUBLIC` and granted to nobody: only a session that may take the owner role (the migrator's) calls it, through `php artisan gms:first-admin` (`App\Actions\Access\CreateFirstAdmin`).

`tests/Database/FirstAdminTest.php` covers it. `down()` drops the function; the accounts it made stay.

## New staff accounts by invitation (issue #793)
Migration `2026_12_10_017200_create_staff_invitations.php` (asvs-mapping.md V6.4; ADR-0033; Q224).

- **`access.account_requests`:** one administrator asks for an account (name, work e-mail address, reason) and a second decides it. Checks keep the decider different from the requester, a rejection with a reason, and an approval with its account. One pending request per address. Row-level security, forced; administrators read it (`gms_staff` has `SELECT`).
- **`access.staff_invitations`:** one per approved account: the token's SHA-256, `expires_at` exactly 24 hours after `created_at`, `used_at`, and the address and token sealed together with the contact key for the sender. The sealed fields are wiped once used. Row-level security, forced; no runtime role has any right on it.
- **`access.request_account(name, email, reason, ip)`** and **`access.decide_account_request(request, approve, reason, token_hash, wrapped_dek, contact_enc, token_enc, ip)`:** administrators only, each after a fresh step-up (`access.account_request`, `access.account_approve`); audited as `access.account_requested`, `access.account_created` or `access.account_request_rejected`. An approval makes the account active, with no password and no role.
- **`access.redeem_invitation(token_hash, password_hash, ip)`:** for `gms_staff` with nobody signed in. An unknown, used or expired token, or an account that is disabled or already has a password, all get `P0002` "this invitation link cannot be used". Sets the Argon2id hash, marks the invitation used, wipes the sealed fields and audits `auth.invitation_used`.

`tests/Database/StaffInvitationsTest.php` covers it. `down()` drops the three functions and both tables.

## Sending staff invitations (issue #795)
Migration `2026_12_10_017300_send_staff_invitations.php` (ADR-0033; Q225).

- **`access.staff_invitations`** gains `attempts` (0 to 3), `available_at`, `claimed_at`, `sent_at` and `given_up_at`. Checks: never both sent and given up, and the sealed copy is wiped once either is set.
- **`access.claim_staff_invitations(limit)`**, for `gms_worker` only:
  - First it gives up every unsent invitation that can no longer be used (expired, used, or its account disabled or already given a password), wiping its sealed copy, and audits `access.invitation_given_up`.
  - Then it claims up to `limit` (1 to 500) due ones, oldest first, and audits `access.invitation_claimed` for each. A claim older than 15 minutes may be taken again.
- **`access.record_staff_invitation(id, sent)`**, for `gms_worker` only:
  - Sent: wipes the sealed copy and audits `access.invitation_sent`.
  - A failure: waits 10, then 20 minutes. The third failure gives up, wipes the copy and audits `access.invitation_given_up`.
  - The token's hash stays either way, so a sent link works until it is used or expires.
- No event holds the address or the token.

`App\Actions\Messaging\SendStaffInvitations` (`gms:staff-invitations-send`, every minute on the sender) opens each copy and e-mails the link `GMS_STAFF_URL/invitation/<token>` in the body only. `tests/Database/StaffInvitationSenderTest.php` covers it. `down()` drops both functions and the new columns.

## Resending staff invitations (issue #799)
Migration `2026_12_10_017400_resend_staff_invitations.php` (ADR-0033; Q227).

- **`access.staff_invitation_states()`**, for an active administrator: each approved request's newest invitation, as `used`, `given_up`, `expired`, `sent` or `waiting`, with when it expires. No token and no address.
- **`access.resend_invitation(request, token_hash, wrapped_dek, contact_enc, token_enc, source_ip)`**, for an active administrator:
  - The request must be approved, and its account active with no password.
  - The newest invitation must be used up, expired or given up; while it can still be used the call is refused (`55000`).
  - It spends the step-up `access.invitation_resend`, adds a new 24-hour invitation sealed like the first, and audits `access.invitation_resent` with the request, the account and the invitation it replaces.
- Both are granted to `gms_staff` only.

`App\Actions\Access\StaffAccountRequests::resend()` seals the approved address again, and the sender e-mails the new link as in issue #795. `tests/Database/StaffInvitationResendTest.php` covers it. `down()` drops both functions.

## The alert on undelivered staff invitations (issue #801)
Migration `2026_12_10_017500_alert_on_undelivered_invitations.php` (ADR-0033; Q228).

- **`messaging.staff_system_alerts_at`** gains `invitations_not_delivered`, for administrators:
  - It counts the approved account requests whose newest invitation the sender gave up on, while the account is still active with no password.
  - One alert, dated at the latest give-up; `tries` is the count.
  - It goes once each is resent, used, or its account disabled. An invitation that was sent and then expired is not counted.
  - No name, address or token.

`App\Domain\Messaging\SystemAlertKind::InvitationsNotDelivered` shows it in the notification centre. `tests/Database/StaffInvitationAlertTest.php` covers it. `down()` puts back the function as of issue #717.

## Resetting a staff member's sign-in (issue #803)
Migration `2026_12_10_017600_create_factor_resets.php` (ADR-0034; Q229).

- **`access.factor_resets`**: one row per reset asked for.
  - It holds the account, the reason, who asked and when, and the decision: who, when, and a reason for a rejection.
  - Checks: never one's own account; the decider is neither the asker nor the person; a rejection has a reason. One pending reset per account.
  - Row-level security, enabled and forced: administrators read it. `gms_staff` has SELECT; it is written only through the functions below.
- **`access.staff_invitations`** gains `factor_reset_id`. `account_request_id` may now be NULL: each invitation belongs to exactly one account request or one reset.
- **`access.request_factor_reset(staff, reason, source_ip)`**: an administrator, with the step-up `access.factor_reset_request`, asks to reset an active account with a password, not their own. Event `access.factor_reset_requested`.
- **`access.decide_factor_reset(reset, approve, reason, token_hash, wrapped_dek, contact_enc, token_enc, source_ip)`**: a second administrator, with the step-up `access.factor_reset_approve`, decides.
  - Approving clears the password, the authenticator secret and its confirmation, the lock and the failed sign-ins, sets `sessions_valid_after`, deletes the recovery codes, and adds an invitation valid 24 hours, sealed for the sender as for a new account.
  - Events `access.factor_reset` or `access.factor_reset_rejected`. None holds the address or the token.
- `access.staff_invitation_states()` now leaves reset invitations out. `access.resend_invitation` looks at the account's newest invitation, whichever it belongs to. The `invitations_not_delivered` alert counts each account once, reset invitations included.

`App\Actions\Access\StaffFactorResets` and `App\Filament\Admin\Pages\FactorResetsPage` use them. `tests/Database/StaffFactorResetTest.php` covers them. `down()` puts back the functions as of issues #799 and #801, deletes the reset invitations and drops the table.

## Saying which invitation is a reset (issue #805)
Migration `2026_12_10_017700_say_which_invitation_is_a_reset.php` (ADR-0034).

- **`access.claim_staff_invitations(limit)`** also returns `kind`: `account` for a new account's invitation, `reset` for a sign-in reset's.
  - A function's result type cannot be replaced, so it is dropped and made again, with the same grants (gms_worker only).
  - Nothing else changes.
- `App\Actions\Messaging\SendStaffInvitations` writes the reset e-mail ("Your Harari GMS sign-in was reset") for `reset`, and the new-account e-mail otherwise.

`tests/Database/StaffFactorResetTest.php` covers it. `down()` puts back the function as of issue #795.

## Resending a sign-in reset's link (issue #807)
Migration `2026_12_10_017800_resend_reset_invitations.php` (ADR-0034).

- **`access.factor_reset_invitation_states()`**: for each approved reset, its newest invitation's state and when it expires.
  - The states are `waiting`, `sent`, `used`, `expired` and `given_up`.
  - Administrators only. No token and no address.
- **`access.resend_reset_invitation(reset, token_hash, wrapped_dek, contact_enc, token_enc, source_ip)`**: an administrator, with the step-up `access.reset_invitation_resend`, makes a new invitation valid 24 hours for an approved reset.
  - Only once the account's newest invitation can no longer be used (expired or given up), and only while the account is active with no password.
  - Event `access.invitation_resent`, naming the reset and the invitation it replaces, never the address or the token.

`StaffFactorResets::resend` and `invitationStates` use them, on the sign-in resets page. `tests/Database/StaffFactorResetTest.php` covers them. `down()` drops both functions.

## Signing another staff member out everywhere (issue #836)
Migration `2026_12_10_017900_sign_out_staff_everywhere.php` (ASVS V7.4.5; Q234).

- **`access.end_staff_sessions(staff, source_ip)`**: an administrator, with the step-up `access.staff_sessions_end`, moves an active account's `sessions_valid_after` to now. Every session of that person then ends at its next request (`StaffSession::endReason`, reason `revoked`).
  - Not one's own account (that is "My sessions"), and not a disabled account (its sessions ended when it was disabled).
  - Roles, password, second factor and cases stay as they are.
  - Event `access.staff_sessions_ended`, naming the account and the step-up grant.
  - `gms_staff` may execute it; PUBLIC may not.
- `App\Actions\Access\EndStaffSessions` calls it, then destroys the person's sessions in the session registry at once and audits each as `auth.session_ended` with reason `ended_by_administrator`.

"Sign out everywhere" on `App\Filament\Admin\Pages\StaffAccountsPage` uses it. `tests/Database/EndStaffSessionsTest.php` and `tests/Staff/StaffAccountsPageTest.php` cover it. `down()` drops the function.

## What the filer may do now (issue #850)
Migration `2026_12_10_018000_say_what_the_filer_may_do.php` (screens A17, A21, A22; Q240).

- **`citizen.case_choices(case, proof)`**: with the case's proof, one row of what the filer may do now. It reads only, and mirrors the rules of `citizen.withdraw`, `citizen.rate` and `citizen.lodge_appeal`, which still decide:
  - `can_withdraw`: T19 is allowed from the case's state (any state but `closed`).
  - `can_rate`: a `resolved` case, not yet rated, within `cases.rating_window(case)`.
  - `score`: the rating already given, if any.
  - `can_appeal`: no appeal yet, and either T14 (`resolved`, a Poor rating, within the rating window) or T16 (`closed` as `redirected` or `not_accepted`, within `cases.appeal_window(case)`).
  - `rate_until` and `appeal_until`: when those windows end, while they are open.
  - A wrong proof is `no_data_found`, as for an unknown case.
  - `gms_citizen` may execute it; PUBLIC, `gms_staff` and `gms_worker` may not.
- `App\Actions\Citizen\CaseChoices` calls it. `App\Http\Controllers\Citizen\TrackedCasePage` uses it to offer only the forms the case takes.

`tests/Database/CaseChoicesTest.php` and `tests/Database/TrackChoicesTest.php` cover it. `down()` drops the function.

## The offices a filer may name (issue #866)
Migration `2026_12_10_018100_list_offices_for_filers.php` (screens A08, A09; Q97, Q248).

- **`citizen.offices(locales)`**: the active offices, for an "office" question on the citizen site, each with its woreda (none for a regional office). Every name is in the first language of the chain with an approved translation, else English. Ordered by woreda code (regional offices first), then office code. Offices are public; their names already show on the walk-in page (Q135). It reads only.
  - `gms_citizen` may execute it; PUBLIC, `gms_staff` and `gms_worker` may not.
- `App\Actions\Directory\CitizenDirectory::offices` calls it. `App\Actions\Citizen\FilingQuestions` groups the result by woreda for the questions step.

`tests/Database/FilingTopicTest.php` covers it. `down()` drops the function.

## The files a filer has added (issue #868)
Migration `2026_12_10_018200_count_the_filers_files.php` (screen A12; Q45, Q249).

- **`citizen.case_files(case, proof)`**: with the case's proof, one row: `added`, the files the filer has added (items whose `uploaded` custody event is a citizen's, as `citizen.add_evidence` counts them); `cap`, `evidence.citizen_file_cap()`; and `open`, whether the case still takes files (its state is not `closed`). Never a file's name, type, size or scan result. It reads only; `citizen.add_evidence` keeps every rule.
  - A wrong proof is `no_data_found`, as for an unknown case.
  - `gms_citizen` may execute it; PUBLIC, `gms_staff` and `gms_worker` may not.
- `App\Actions\Citizen\CaseFiles` calls it. `App\Http\Controllers\Citizen\TrackedCasePage` shows the count and offers the file form only while the case is open and below the cap.

`tests/Database/TrackEvidenceTest.php` covers it. `down()` drops the function.

## Until when check-ins are offered (issue #870)
Migration `2026_12_10_018300_say_until_when_checkins_are_offered.php` (screen A24; Q124, Q250).

- **`citizen.retaliation_checkins_until(case, proof)`**: with the case's proof, the last Addis Ababa day the filer may still choose retaliation check-ins (30 days after the day the case closed). NULL when the case is not closed, was closed by a merge, already has its check-ins, or that day has passed. It reads only, and mirrors the rules of `citizen.choose_retaliation_checkins`, which still decides.
  - A wrong proof is `no_data_found`, as for an unknown case.
  - `gms_citizen` may execute it; PUBLIC, `gms_staff` and `gms_worker` may not.
- `App\Actions\Citizen\RetaliationCheckins::until` calls it. `App\Http\Controllers\Citizen\TrackedCasePage` uses it to offer the choice only while the case takes it.

`tests/Database/TrackCheckinsTest.php` covers it. `down()` drops the function.

## Whether a case takes the filer's name (issue #876)
Migration `2026_12_10_018400_say_whether_a_case_takes_an_identity.php` (screen A23 part b on the citizen site; Q159, Q253).

- **`citizen.case_takes_identity(case, proof)`**: with the case's proof, one row with two flags.
  - `open`: the case is anonymous, not closed and not tombstoned, so `citizen.seal_identity` would take a name.
  - `representative`: a representative filed the case, so the represented person must be named too.
  - It reads only, and mirrors the rules of `citizen.seal_identity`, which still decides.
  - A wrong proof is `no_data_found`, as for an unknown case.
  - `gms_citizen` may execute it; PUBLIC, `gms_staff` and `gms_worker` may not.
- `App\Actions\Citizen\SealCaseIdentity::takes` calls it. `App\Http\Controllers\Citizen\TrackedCasePage` uses it to offer the form only while the case takes a name, with the represented person's field when needed.

`tests/Database/TrackIdentityTest.php` covers it. `down()` drops the function.

## Files sent in parts (issue #926)
Migration `2026_12_10_018500_keep_files_while_they_are_sent.php` (screen A12; ADR-0021; Q269).

- **`evidence.partial_uploads`**: a file on its way to one case: the case, the SHA-256 of the receipt proof that started it (never the proof), the P2-encrypted file name, its length (1 byte to 5 MB) and how much has arrived. **`evidence.partial_upload_parts`**: its parts (1 byte to 1 MB each), each sealed by the app (P2, bound to the upload and the part's place) before it is stored. Both have RLS enabled and forced, with no policy and no grant: only the functions below reach them.
- **`evidence.partial_upload_lifetime()`**: 15 minutes, as long as a receipt proof lives.
- **`citizen.start_upload(case, proof, name, length)`**: with the case's proof, while the case is not closed and holds fewer citizen files than `evidence.citizen_file_cap()`. Deletes every upload past its lifetime and keeps at most three per proof (the newest). Returns the upload's id.
- **`citizen.upload_received(upload, case, proof)`**: its `length` and `received`.
- **`citizen.add_upload_part(upload, case, proof, at, size, sealed)`**: only at `received`, and never past `length`; returns the new `received`.
- **`citizen.take_upload(upload, case, proof)`**: once every byte is in, the name and the sealed parts in order; deletes the upload with its parts. `citizen.add_evidence` still decides whether the file is taken.
  - A wrong proof, another proof's upload, an expired upload and an unknown one are all `no_data_found`. A part at another place, or taking an unfinished file, is `object_not_in_prerequisite_state`; a closed case at the start is too, and a full case is `program_limit_exceeded`, as for `citizen.add_evidence`.
  - `gms_citizen` may execute these four; PUBLIC, `gms_staff` and `gms_worker` may not. The helper `citizen.own_upload` is for the functions only.
- `App\Actions\Citizen\PartialUploads` calls them; `App\Http\Controllers\Citizen\TrackedCaseUploads` answers the tus requests and `App\Http\Controllers\Citizen\TrackedCaseEvidence` adds the finished file.

`tests/Database/TrackResumableUploadTest.php` covers it. `down()` drops the functions and both tables.

## The official named at filing (issue #946)
Migration `2026_12_10_018600_name_the_official_at_filing.php` (screen A09; ADR-0035 part a; Q275).

- **`directory.officials.shown_to_citizens`**: off by default. `gms_staff` has no column grant for it; only **`directory.show_official_to_citizens(official, shown, ip)`** writes it, for an administrator. Listing an official takes a step-up (`directory.official_shown`) and an active official; taking one off the list takes neither. Each change is audited as `directory.official_shown` with `{"shown": …}`. It returns false when nothing changed.
- **`cases.case_parties`** gains `added_by_citizen` and `official_hint`. A party is added either by a staff account (`added_by` set) or by the filer at T1 (`added_by` NULL, `added_by_citizen`, `added_role = 'citizen'`), never both. The hint (1 to 300 characters) is only on the filer's unknown-official party. It is a case text: `cases.texts_tombstoned()` clears it with the removal reason, and the guard lets only that change through.
- **`intake.name_filing_party(case, party, actor…)`** and **`intake.listed_official(office, official)`** are for the filing functions only (no grant). The submission's optional `party` is `{office_id, official_id?, hint?}`:
  - the office is active;
  - the official is active, listed, and holds a position in an active unit of that office;
  - any other official, listed elsewhere or not at all, gets the same `no such official` (22023), so filing cannot find unlisted officials;
  - a hint goes only with no official.
  The party is inserted, `cases.refresh_exclusions` runs and `case.party_added` is audited with `{"at_filing": true}` and no names, all in the filing's transaction, so the named official and their line manager never see the case.
- `citizen.register_case`, `citizen.register_identified_case` (actor: citizen) and `intake.register_assisted_case` (actor: the clerk) call it after `intake.create_case`.
- `App\Domain\Intake\FilingParty` carries the choice in `Submission`. `App\Actions\Directory\OrgDirectory::showToCitizens` and `App\Filament\Admin\Pages\OfficialsForFilersPage` list and unlist officials. `ListReportedParties` and the case page show a filer's party as named by the citizen at filing, with the hint.

`tests/Database/FilingPartyTest.php` and `tests/Staff/OfficialsForFilersPageTest.php` cover it. `down()` puts the functions back, deletes the filers' parties, recomputes the exclusions and drops the columns and functions.

## The officials filers may name, for the app (issue #948)
Migration `2026_12_10_018700_list_officials_for_filers.php` (screen A09; ADR-0035 part b; Q276).

- **`citizen.listed_officials(locales)`**: every official listed for filers (`shown_to_citizens`) who is active, in an active position, unit and office (the same test as `intake.listed_official`), with the office, the display name and the position title in the first language of the chain with an approved translation, else English. By office code, the most senior position first, then name. No staff account, unit or rank. `gms_citizen` may execute it; PUBLIC may not.
- `App\Actions\Directory\CitizenDirectory::listedOfficials` calls it; `App\Http\Controllers\Api\V1\OfficeController` (`GET /api/v1/offices`, operation `listOffices`) nests the officials in `citizen.offices`. `POST /api/v1/cases` takes the choice as `party`, and `App\Actions\Intake\FilingErrors::party` turns the database's refusals into 422s on `party` or `party.hint`.

`tests/Database/ApiFilingPartyTest.php` covers it. `down()` drops the function.

## The office the filer named, on the tracked case (issue #954)
Migration `2026_12_10_018800_show_the_named_office.php` (screen A09; ADR-0035 part c3; Q279).

- **`citizen.case_named_office(case, proof, locales)`**: for the holder of the case's proof, the office named at filing (the case's party with `added_by_citizen`), its name in the first language of the chain with an approved translation, else English, and `official_excluded`: whether an official was named with it and that party is not removed. Never the official, the note about them, or a party staff added. No row when the filer named no office; an unknown case and a proof that does not open it raise `no such case` alike. `SECURITY DEFINER`, granted to `gms_citizen` only.
- `App\Actions\Citizen\NamedOffice` calls it. The tracked case page shows the office and, while it holds, that the official and their line manager cannot see the grievance; `GET /api/v1/cases/{id}` gives it as `named_office`.

`tests/Database/NamedOfficeTest.php` covers it. `down()` drops the function.

## Voice notes only while the flag is on (issue #963)
Migration `2026_12_10_018900_take_voice_notes_only_when_on.php` (screen A11; ADR-0038 point 1; Q284).

- **`citizen.add_evidence`** refuses kind `voice_note` (0A000, `feature_not_supported`) while `config.feature_enabled('intake.voice_notes')` is false, which it is at launch (Q93). The check comes after the proof check, so an unknown case or a wrong proof still gets only "no such case". A file of any accepted type, audio included, is still taken as kind `file`. Everything else is as `2026_12_10_016000` left it.
- `App\Actions\Citizen\AddEvidence` turns the refusal into `EvidenceRefused` with no database cause, so `POST /api/v1/cases/{id}/evidence` answers 422 on `file`, as for a type it does not accept.

`tests/Database/VoiceNoteFlagTest.php` covers it. `down()` puts the function of `2026_12_10_016000` back.

## Voice notes part a: WebM and the cleaned copy (issue #968)
Migration `2026_12_10_019000_keep_voice_note_copies.php` (screens A11, A16; ADR-0038 points 3 and 4; Q283).

- **`evidence.evidence_items.mime_type`** also takes `audio/webm`. `App\Domain\Evidence\EvidenceType` gives it only to a WebM whose track list, read before any media, holds one track of Opus audio; libmagic calls every WebM `video/webm`, and video WebM stays refused.
- **`safe_mime_type`** also takes `audio/ogg`: the cleaned copy that `App\Adapters\MetadataStripper\FfmpegAudioStripper` makes on the worker of every clean MP3, M4A, Ogg or WebM sound. FFmpeg reads only the detected container from a scratch file, keeps the first audio stream and writes Ogg/Opus, mono, 16 kHz, 24 kbit/s, with no tags, chapters, picture or encoder name. When FFmpeg does not run, the scan throws `ScannerUnavailable` and the item stays pending; the health check `audio_tool` (worker host only) fails.
- **`evidence.scan_input`** also returns `kind`. `App\Actions\Evidence\ScanEvidence` quarantines a clean voice note with the finding `GMS.VoiceNote.NotAudio` when it gets no sound copy, or `GMS.VoiceNote.TooLong` when the copy plays for more than 300 seconds (`EvidenceLimits::MAX_VOICE_NOTE_SECONDS`). A sound file of kind `file` has no length limit. Only `gms_worker` may execute the function; PUBLIC may not.

`tests/Database/VoiceNoteCopyTest.php` and `tests/Feature/Health/HealthChecksTest.php` cover it; they make synthetic tones with FFmpeg, which CI now installs. `down()` puts back the function without `kind` and the two checks.

## Voice notes part c2: voice notes in the translator queue (issue #973)
Migration `2026_12_10_019100_translate_voice_notes.php` (screens C03, C05; ADR-0038 part c; Q287).

- **`cases.translation_requests.source_kind`** also takes `voice_note`, the source being the evidence item.
- **`cases.voice_note_to_translate(case, source)`**: the evidence item when it is a clean voice note of that case with a safe copy, not shredded, on a case not tombstoned; else a row of nulls. **`cases.translation_source_present(case, kind, source)`**: whether the source can still be translated (citizen text present, or such a voice note). Neither is granted to anyone; the functions below call them.
- **`cases.request_translation(case, kind, source, target, source_ip, spoken)`** takes a sixth argument, the language spoken: a voice note needs one of har, om, am or en (22023) and becomes the request's source language; a missing note is `no such voice note on this case` (P0002). The audit data adds `{"source": "voice_note"}`. Text works as before and ignores `spoken`.
- **`cases.translation_queue()`** also returns `source_kind`; a voice note's `body` is null. Only requests whose source is still present are listed. **`cases.submit_translation`** refuses a request whose source has gone, a voice note included.
- **`cases.open_voice_for_translation(request, source_ip)`**: for a translator of the request's source language, not excluded from the case, while the request is open, the safe copy's object key, wrapped key, type and hash. Never the original. Each call adds a custody `viewed` row with the reason `translation` and audits `evidence.viewed` as `translator` with `{"copy": "safe", "reason": "translation", "request": ...}`. Anyone else, a text request or a gone note gets `no such translation request` (P0002); a translated request gets 55000. `gms_staff` may execute it; PUBLIC may not.
- `App\Actions\Cases\OpenVoiceForTranslation` decrypts the copy and checks its hash. `App\Filament\Pages\TranslationRequestsPage` plays it with the shared player (`filament.partials.sound-player`); the case page asks which language a voice note is spoken in and shows its translations under the item.

`tests/Database/VoiceNoteTranslationTest.php` and `tests/Staff/VoiceNoteTranslationPageTest.php` cover it. `down()` puts back the functions of `2026_12_10_005300` and the check; it fails while any voice-note request exists, since translations are never deleted.

## SMS replies as message templates (issue #1022)

ADR-0036 part d1; Q294. `2026_12_10_019700_add_sms_reply_templates` gives the replies to texts on the short code their own D08 templates:

- **`config.message_template_variables`** gains the `sms.reply.*` templates: `help` (`:hotline`, `:site`), `help_site`, `status_locked`, `status_many`, `stopped`, `file_ask`, `file_limit` and `call_queued` (`:site`), `status` (`:site`, `:stage`), `status_by` (`:date`, `:site`, `:stage`), `status_refused` (none), `file_menu` (`:languages`), `filed` (`:pin`, `:receipt`) and `filed_cut` (`:pin`, `:receipt`, `:site`). `TemplateLinter::VARIABLES` holds the same list.
- `App\Support\Messaging\SmsReplyRenderer` takes each text from `TemplateTexts`: an approved template, else the language file key of the same name, down the fallback chain.
- `gms:notices-lint` measures each reply with the longest values: the longest public stage label and the longest expected date in each language, a 10-digit hotline, a 6-digit PIN and the language menu. A Latin text that carries Ge'ez only through a variable is held to 67 code units. The status replies are not checked against the deny-list, since they go only after receipt + PIN. `sms.reply.filed_cut` may take 2 messages.

`tests/Database/SmsInboundTest.php` covers it. `down()` deletes any `sms.reply.%` template and puts back the function of `2026_12_10_012700`.

## Keyword aliases for the short code (issue #1024)

ADR-0036 part d2; Q280, Q295. `2026_12_10_019800_add_sms_keyword_aliases`:

- **`config.message_template_variables`** gains `sms.keyword.gms`, `.status`, `.call`, `.help` and `.stop`, with no variables. Each holds one language's aliases for that keyword, saved and approved in D08 like any template. They have no language file text, so a language has only the Latin keywords until one is approved.
- **`citizen.sms_keyword_aliases()`**, for `gms_citizen`: the approved alias texts (template, locale, text). The citizen site reads nothing else of `config.message_templates`.
- `App\Actions\Sms\MatchSmsKeyword` matches the first word of a text (NFC, capitals, punctuation trimmed) against the Latin keywords, then the aliases. An alias of one language only sets the language of the reply. `TemplateLinter` refuses an alias that is not 2 to 20 letters, is another Latin keyword, or is another keyword's approved alias in any language.

`tests/Database/SmsInboundTest.php` and `tests/Database/MessageTemplatesTest.php` cover it. `down()` drops the function, deletes any `sms.keyword.%` template and puts back the function of `2026_12_10_019700`.

## Citizen accounts with a password, part 1 (issue #1118)
Migration `2026_12_10_020100_add_account_passwords.php` (ADR-0046; threat model §14; Q302):
- **`identity.citizen_accounts`** gains `password_hash` (SHA-256 of the verifier), `password_salt` (no date of the password: nothing a rule could expire it by, ASVS V6.2.10), `wrong_tries`, `paused_until`, `phone_verified_at`, and the optional email address: `email_lookup`, `email_enc` (P2), `email_dek` and `email_sealed` (`contact-kek`), `email_verified_at`. Password columns are set together; so are the address columns. One confirmed address belongs to one account (`citizen_accounts_email_confirmed_key`). Accounts made by a code are back-filled as proved.
- **`citizen.register_account(phone lookup, phone, name, language, salt, verifier, email lookup, email P2, email key, email sealed, session hash)`**, for `gms_citizen`: makes the account and its first sign-in, or returns no row when the number has an account. `22023` without a name, a number, a 32-hex salt, a verifier or a session hash. `54000` once 500 accounts with an unproved number were made that day (Addis Ababa).
- **`citizen.password_salt(kind, lookup)`**: the salt of the account with that number (`phone`) or that confirmed address (`email`); null for none.
- **`citizen.sign_in_password(kind, lookup, verifier, session hash)`**: a row with the account, the session and the wrong tries since the last right one; no row for an unknown account, one with no password, a wrong password or a paused account. A wrong password counts; every 5th pauses the account for 15 minutes.
- **`citizen.verify_phone_otp`** is replaced: a new account made by a code is proved at once; the first right code for an account whose number nobody proved takes it back (password, name and address removed, sign-ins ended as `ended`).
- **Audit:** `citizen_account.created` (`{"kind": "phone", "by": "password", "email": true|false}`), `citizen_password.wrong` (`{"tries": n, "paused": true|false}`), `citizen_account.taken_back`. Never the number, the address, the name or the password.
- **App:** `App\Support\Auth\PasswordVerifier` (Argon2id by libsodium, 64 MiB and 3 passes, then `blind-index`); `App\Actions\Citizen\AccountKeys`, `AccountRegistration`, `PasswordSignIn`; `App\Rules\CitizenPassword`. Web: `CitizenRegistration` (`/{locale}/account/create`) and `CitizenSignIn::password` (`/{locale}/sign-in/password`).

`tests/Database/AccountPasswordsTest.php` and `tests/Database/WebAccountPasswordTest.php` cover it. `down()` drops the three functions, puts back `citizen.verify_phone_otp` as `2026_12_10_012600` made it, and drops the columns.

## Citizen accounts with a password, part 2a: codes by e-mail (issue #1127)
Migration `2026_12_10_020200_create_account_mails.php` (ADR-0046; threat model §16; notifications.md §15):
- **`identity.account_mails`**: one mail for an account. `purpose` is `confirm`, `reset` or `password_changed`. A code's keyed hash is kept (`mail:<id>:<code>` under `blind-index`); the code is sealed with contact-kek for the sender and wiped once sent, used, tried 5 times or 15 minutes old. The notice has no code. The address is not copied: only its blind index, as the account had it. A guard keeps what was asked, lets the sealed code only be wiped and the tries only go up, keeps a used code used, and refuses deletes for 2 days. RLS is on and forced; no role reads it.
- **`citizen.email_open()`**, for `gms_citizen`: whether e-mail is not paused (D16).
- **`citizen.account_email(session hash)`**: the signed-in account's own address (P2) and whether it is confirmed; no row without a live sign-in.
- **`citizen.start_email_confirmation(mail, session hash, language, code hash, sealed code)`**: queues a code to the account's unconfirmed address; false with no live sign-in, no address or a confirmed one. 3 codes an hour and 10 in 24 hours for one address, 2000 a day in all (Addis Ababa day); past any, `54000`.
- **`citizen.confirm_account_email(mail, code hash, session hash)`**: `confirmed`, `wrong` (counted; the 5th ends the code), `taken` (another account confirmed the address first) or `ended` (unknown, used, given up, tried out, past 15 minutes, another account's, or for an address the account no longer has).
- **`citizen.start_password_reset(mail, kind, lookup, language, code hash, sealed code)`**: queues a reset code for the account with that number, or that confirmed address, when it has a confirmed address. It returns nothing either way; over the limits it queues nothing and records `account_mail.refused`.
- **`citizen.reset_password(mail, code hash, salt, verifier)`**: true only for the right code. Then the new verifier is set, the wrong tries and the pause are cleared, every sign-in of the account ends (`ended`), and a `password_changed` notice is queued. A wrong code counts.
- **`messaging.claim_account_mails(limit)`**, for `gms_worker`: gives up the mails too old or for an address the account no longer has, then claims the rest, oldest first, with the account's own sealed address. A claim left for a minute is taken back. **`messaging.record_account_mail(mail, sent)`**: `sent` or `failed` (given up; no retry); `55000` for a mail not claimed.
- **`identity.tidy_account_mails()`**, for `gms_worker`: wipes the sealed codes past 15 minutes and deletes the mails older than 2 days.
- **Audit:** `account_mail.requested`, `account_mail.refused`, `account_mail.wrong_code`, `account_mail.sent`, `account_mail.given_up`, `citizen_account.email_confirmed`, `citizen_account.email_taken`, `citizen_account.password_reset`. Never the address, the code or the password.
- **App:** `App\Actions\Citizen\MailCodes`, `AccountEmail` (`show`, `sendCode`, `confirm`), `PasswordReset` (`start`, `finish`); `CitizenChannels::emailOpen`; `MailCodeLimitReached` in `App\Domain\Identity`. Sender: `App\Actions\Messaging\SendAccountMails` and `gms:account-mails-send`, every minute, where `GMS_NOTICE_CHANNELS` enables email; `App\Support\Messaging\AccountMailRenderer` (subject and text from the language files, `mail.account.*`). `gms:otp-tidy` also runs `TidyAccountMails`.
- Not yet: the pages (part 2b); changing the password or the address while signed in (part 2c).

`tests/Database/AccountMailsTest.php` covers it. `down()` drops the functions and the table.

## Citizen accounts with a password, part 2c: changes while signed in (issue #1139)
Migration `2026_12_10_020300_add_account_changes.php` (ADR-0046; threat model §20; Q304):
- **`identity.check_account_password(account, verifier, now)`**, for no role: compares the current password of an account as `citizen.sign_in_password` does. `right`; `wrong` (counted on the account; every 5th pauses it for 15 minutes; a missing verifier is wrong too); `paused` (not compared); `none` (the account has no password). The count and the pause are the same ones sign-in uses.
- **`citizen.own_password(session hash)`**, for `gms_citizen`: whether the signed-in account has a password, and its salt; no row without a live sign-in.
- **`citizen.change_password(session hash, current verifier, salt, verifier, language)`**: `changed`, `wrong`, `paused` or `ended` (no live sign-in). An account with no password (made with an SMS code) sets its first one with nothing asked. A change sets the new verifier, clears the wrong tries and the pause, ends every sign-in of the account (`ended`), this one too, and queues a `password_changed` notice when the account has a confirmed address.
- **`citizen.set_account_email(session hash, current verifier, lookup, P2 copy, key, sealed copy)`**: another address, or none when the four are null. `set` (the address is not confirmed), `removed`, `same` (nothing changed; a confirmed address stays confirmed), `limit`, `wrong`, `paused` or `ended`. The current password is checked first when the account has one. `limit`: the account asked for confirmation codes to 3 other addresses in the last 24 hours. Whether another account has the address is not answered here; `citizen.confirm_account_email` answers `taken` when the code is typed.
- **Index** `account_mails_account_idx` on `identity.account_mails (account_id, requested_at)`, for that limit.
- **Audit:** `citizen_account.password_changed` (`{"first": true|false}`), `citizen_account.email_changed` (`{"first": true|false, "was_confirmed": true|false}`), `citizen_account.email_removed` (`{"was_confirmed": true|false}`), `citizen_account.email_refused`; `citizen_password.wrong` gains `"signed_in": true` when the wrong password was typed on the account page. Never the address or the password.
- **App:** `App\Actions\Citizen\AccountPassword` (`has`, `current`, `change`) and `AccountEmailChange` (`change`). Web: `AccountPasswordPage` (`POST /{locale}/account/password`) and `AccountEmailPage::change` (`POST /{locale}/account/email/change`), both under the sign-in limit and sent with `no-store`.
- Not yet: the same steps in the API; "Verify my phone" (waits for SMS); a notice to the address an account had before (Q304).

`tests/Database/AccountChangesTest.php` and `tests/Database/AccountChangePagesTest.php` cover it. `down()` drops the four functions and the index.

## Whether the filer's number was proved (issue #1141)
Migration `2026_12_10_020400_add_filer_number_proof.php` (ADR-0046; threat model §21; Q150, Q302):
- **`cases.identified_filer(case, source IP)`** is made again with one more column, `phone_proved`: whether an SMS code ever proved the account's number (`identity.citizen_accounts.phone_verified_at` is set). Who may call it, who gets a row and the audit event (`identified_filer.viewed`, with no data) are unchanged.
- **App:** `IdentifiedFiler::$phoneProved`; "Who filed this case" on the case page shows "Number not proved" with one sentence for the officer, or "Number proved by SMS code".

`tests/Database/IdentifiedFilerViewTest.php` and `tests/Staff/CaseFilerPageTest.php` cover it. `down()` puts the function back as `2026_12_10_013000` made it.

## A one-time second administrator (issue #1157)
Migration `2026_12_10_020500_create_second_admin.php` (ADR-0047; Q301):
- **`access.account_requests.decided_by_installation`:** true for the one request decided by the disabled installation account. A partial unique index (`account_requests_installation_once`) allows one such row, ever. The decision check now asks for a step-up on every decision except that one, which must be an approval (`account_requests_installation_approves`).
- **`access.sole_administrator()`:** the one active administrator, or NULL when there are none or several.
- **`access.second_admin_requests()`:** that administrator's pending account requests, for the command to name.
- **`access.approve_second_admin(request, token_hash, wrapped_dek, contact_enc, token_enc)`:** refuses (`55000`) once it has run, without the installation account, unless exactly one administrator is active, for a request that is not that administrator's own, or for an address with an account; `P0002` for no such pending request. It makes the account with no password and its 24-hour invitation, approves the request with the installation account, gives the role `administrator` for the region (granted by the administrator who asked, approved by the installation account), refreshes the scopes and audits `access.second_admin_created` (no address).
- All three functions are revoked from `PUBLIC` and granted to nobody: only a session that may take the owner role (the migrator's) calls them, through `php artisan gms:second-admin` (`App\Actions\Access\ApproveSecondAdmin`).

`tests/Database/SecondAdminTest.php` covers it. `down()` drops the functions, the index, the column and the new check, and puts the old decision check back.

## Demo staff on staging (issue #1163)
Migration `2026_12_10_020600_create_demo_staff.php` (ADR-0048; Q301):
- **`access.staff_users.demo_key`:** marks a demo account (NULL for every real one), unique, `^[a-z][a-z0-9-]{1,40}$`. The address is `<key>@demo.gms.invalid`.
- **`access.guard_demo_staff()`** (trigger `staff_users_demo_guard`, before `staff_users_revoke_sessions`): only the owner sets or changes `demo_key`, and only the owner changes a demo account's `password_hash`, `app_authentication_secret_enc` or `mfa_confirmed_at` (`42501`). A demo account is never locked: `locked_at` stays NULL, while `failed_sign_ins` still counts.
- **`access.no_demo_administrator()`** (trigger `role_assignments_no_demo_administrator`): refuses the role `administrator` for a demo account (`42501`).
- **`access.create_demo_staff(key, name, roles jsonb, secret_enc)`:** makes, keeps (`kept`) or restores (`restored`) one demo account with its roles; `made` for a new one. Roles are checked against `access.role_catalogue`; an office scope names a directory office by code (`55000` when the office is missing, as without the directory seeder). Roles are granted by the disabled account `demo-setup@gms.invalid` (made on first use) and approved by the installation account (`55000` without it). Scopes are refreshed; audited as `access.demo_staff_created` (no address).
- **`access.remove_demo_staff()`:** ends every demo account's roles, disables the accounts (which ends their sessions), refreshes the scopes and audits `access.demo_staff_removed`.
- Both are revoked from `PUBLIC` and granted to nobody: only a session that may take the owner role (the migrator's) calls them, through `php artisan gms:demo-staff` (`App\Actions\Access\CreateDemoStaff`).
- **`access.demo_staff_present()`**, for `gms_staff` and `gms_worker`: whether an active demo account exists, for the `demo_staff` health check.

`tests/Staff/DemoStaffTest.php` covers it. `down()` drops the functions, the triggers, the index and the column.

## Setting a case's category (issue #1165)
Migration `2026_12_10_020700_create_category_changes.php` (staff-console-map.md T3; Q306). **`cases.set_case_category(case, category, reason, ip)`** (`App\Actions\Cases\SetCategory`) sets or changes `cases.cases.category_id` (screens C06 and C05). Each change is a row in **`cases.category_changes`**, with the category before and after, who made it, in which role, and why.

- **Who:** a triage officer, the independent queue's handler, a supervisor, office head or Grievance Office head (Q306). A person with several of these roles acts in the first of that list.
- **Rules:**
  - the person must see the case
  - the case must be open: not resolved or closed
  - the category must change (it cannot be set twice)
  - setting the first category needs no reason; changing one needs a reason of 10–2000 characters, trimmed; a reason given for the first is checked the same way
  - only a category the citizen site offers: `check_case_category` refuses a closed one or one with active children, and the foreign key an unknown one (Q98)
- **Audit:** `case.category_set`, with `from` and `to` category ids and no text.
- **Effect:** no deadline moves. The case keeps its policy version and clocks until a supervisor confirms a clock change (§2.3; #198); the case page says when one is waiting.
- **Reading:** `App\Actions\Cases\ListCategoryChanges`, through RLS, on the cases the person can see, with each category named by its path. Only `gms_staff` has a grant on the table.
- **Never changed:** a change is never edited or deleted. At the tombstone, the reason is cleared; who, when and the categories stay.

| Error | When |
|---|---|
| `CaseNotFound` | The person cannot see the case, or it is tombstoned |
| `TransitionRefused` | The person's role may not set the category |
| `TransitionNotAllowed` | The case is resolved or closed, or it has this category already |
| `InvalidArgumentException` | No category, one the citizen site does not offer, or a reason outside 10–2000 characters |

`tests/Database/CaseCategoryTest.php` and `tests/Staff/CaseCategoryPageTest.php` cover it. `down()` drops the function, the triggers and the table.

## Demo data on staging (issue #1165)
`php artisan gms:demo-data` (`App\Console\Commands\DemoData`, over `App\Actions\Demo\FillDemoData` and `App\Actions\Demo\DemoCaseWork`; ADR-0048) fills a staging installation with demo case work, so that a visitor who uses the demo sign-in finds queues, cases in many states, notes, messages, tasks and numbers. No migration: it adds no table or function and writes no row itself. Everything is done as the demo accounts, through the actions the staff pages use, so every database rule applies and every change is audited under the demo account that made it.

- **Where:** staging, local or testing only; it refuses on production. Run it with the staff site's settings (`staff.env`), as the staff pages run, after `gms:demo-staff`; it refuses while a demo account it needs is missing or disabled. It asks before it changes anything; `--yes` goes ahead without asking.
- **Categories:** the demo content owner adds the eight top-level `demo_*` categories that are missing: water supply, land and building permits, health services, roads and transport, electricity, education, civil registration, and other public services. Each is offered to citizens. Four are routed to their synthetic office (`O-WATER`, `O-LAND`, `O-HEALTH`, `O-PRES`) where the directory has it; the others have no routing office. A category that exists is kept as it is.
- **Case work:** the test cases are those the demo triage officer and the demo case officers find in their queues. A case's plan comes from its number, the last six digits of its reference; a case with a higher number is left alone. A step is taken only when the case is where the step starts, and a state change only when the case page offers it to that account, in the role it offers.

| Case | Plan | Ends in |
|---|---|---|
| 1, 2 | none | `registered`, for triage |
| 3 | triage officer: start triage, set the category (health services), internal note | `triage` |
| 4 | triage officer: start triage, set the category (land), route to `O-LAND` | `assigned` |
| 5 | as 4; the land case officer accepts it, adds an internal note and a message to the citizen | `investigation` |
| 6 | as 4 but water, to `O-WATER`; the water case officer accepts it, adds an internal note and a task, and proposes a resolution; the water supervisor returns the proposal (`needs_detail`) | `investigation` |
| 7 | as 6 to the acceptance; the officer asks the citizen a question (T7) | `awaiting_citizen` |
| 8 | as 6 to the acceptance; the officer asks for a hold (statutory process, review in 14 days) and the supervisor approves it | `on_hold` |
| 9 | as 6 to the acceptance; an internal note, and a proposed resolution | `pending_approval` |
| 10 | as 6 to the acceptance; a message and a proposed resolution, which the supervisor approves with a step-up | `resolved` |

- **Step-up:** the approval's step-up is filled in as a demo session's dialog shows it (ADR-0048): the account's current authenticator code, checked as usual (`GrantStepUp`). When a visitor has just used that code for the same account, the command waits for the next one and tries once more.
- **`--more[=N]`:** afterwards, the demo intake clerk files N new test grievances at their desk (5 when no number is given; 1 to 50): assisted channel, English, no category, no phone. They stay `registered`. Their PIN is random and never shown, so nobody opens them on the citizen site. They take the next numbers (11 and up on staging), so they have no plan and a later run leaves them new.
- **Texts:** every text the command files (descriptions, notes, messages, the question, the hold reason, the task, the proposals) is synthetic and starts with `(TEST)`. The category names are plain.
- **Dashboards:** at the end it rebuilds `analytics.case_facts` where its database role may. Only the worker's may, so with the staff site's settings it says to run `gms:analytics-refresh` with the worker's settings; otherwise the facts catch up at the nightly refresh.
- **Notices:** messages, the question, the hold and the state changes queue the usual notices to a filer who chose a channel. The desk filings choose none; a test case filed on the citizen site with an address gets them.
- **Safe to run again:** a case past a step is left as it is, and a note, message, task, question, hold request or proposal is never added twice. A refusal stops only that case's plan; the output says why, without the SQL or its values.
- **Output:** the categories (made or kept), a line per case (reference, state before and after, what was done), the references filed, and the dashboards line. No address, phone number, secret or code.

```bash
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as staff /srv/gms/current gms:demo-data"'
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as staff /srv/gms/current gms:demo-data --more=10"'
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as worker /srv/gms/current gms:analytics-refresh"'
```

On the cPanel staging (`scripts/deploy/cpanel/README.md`), set `PHP_BIN` and `GMS_DEPLOY_BASE` as there and use `~/gms/current` for `/srv/gms/current`.

`tests/Staff/DemoDataTest.php` covers it.

## Senior-official triage, the transfer cap and the unseal request (issue #1169)

`2026_12_10_020800_close_workflow_gaps.php` closes three gaps the workflow checklist found (`docs/02-design/workflow-checklist.md`, differences 4, 10 and 14; Q307, Q308).

- **T2, T3 and T4 for the independent queue.** `cases.transition_rules` gives `start_triage`, `route_case` and `close_early` to `independent_queue_handler` as well as `triage_officer`. `cases.apply_transition` already keeps the handler to senior-official cases (42501 on any other), and a triage officer still cannot see one (P0002). So the handler triages a case marked senior official before routing, and the follow-up case a retaliation check-in opens, which start in `registered`.
- **The transfer cap.** Past the cap (`cases.transfer_cap`), a T6 that is not for a conflict of interest is allowed only to a supervisor holding a region-wide `supervisor` assignment (the Grievance Office supervisor, Q308) or to the independent-queue handler. A supervisor scoped to an office gets 42501 "after 2 transfers only the Grievance Office supervisor transfers".
- **The unseal request.** `identity.request_unseal` refuses (42501) anyone not acting as `case_officer`, `supervisor` or `independent_queue_handler`, after the visibility and confidential checks, then spends the person's `identity.unseal` step-up for the case (`access.use_step_up`; 42501 "step-up required" without one). The `identity.unseal_requested` event names the role.

`tests/Database/CaseStateMachineTest.php` and `tests/Database/VaultUnsealTest.php` cover it.

## Closing unrated cases, and the conflict transfer notice (issue #1171)

`2026_12_10_020900_close_unrated_and_notice_conflict_transfers.php` closes two more gaps the workflow checklist found (`docs/02-design/workflow-checklist.md`, differences 1 and 3).

- **T15 when the rating window ends.** `cases.close_unrated_cases()` (SECURITY DEFINER, granted to `gms_worker` only) takes the resolved, not tombstoned cases whose rating window is over by both counts: `state_changed_at + cases.rating_window(c)` (the case's own policy, as `citizen.rate` counts it) and no running `rating_window` clock still due (`sla.case_clocks`, whose due time adds shutdown pauses). It locks them oldest first, at most 500 a run, skipping rows another run holds, and makes T15 for each through `cases.apply_transition(…, 'close_after_rating', 'system', …)`, so the audit event and the clocks follow as for any T15. It returns the number closed, and 0 while a shutdown is open (`sla.shutdown_declarations` with no `ended_at`). `App\Actions\Cases\CloseUnratedCases` calls it; `php artisan gms:close-unrated` runs it every 15 minutes on the worker's schedule (`routes/console.php`). No notice goes (Q309).
- **The conflict transfer notice.** A T6 for a conflict of interest adds nothing to `transfer_count` (Q187), so `messaging.case_notice()` queued no `t6` for it. The trigger function now also queues `t6` when a case in `assigned` or `investigation` goes to `assigned` with another lead office, and the trigger `messaging_case_notice` fires on `lead_office_id` as well as `state` and `transfer_count`. Only `cases.apply_transition` writes `lead_office_id`. Events within 15 minutes still join one notice.
- `down()` drops the function and puts back the notice function and trigger of `2026_12_10_003300`.

`tests/Database/CloseUnratedTest.php` covers it.

## The deadline column of the queues (issue #1207)

`2026_12_10_021000_create_queue_deadlines.php` adds what the C03 queues need for their deadline column (`docs/02-design/staff-console-map.md` §28).

- `sla.queue_deadlines(uuid[])` (SECURITY DEFINER, granted to `gms_staff` only) gives, for each of the given cases the person may see (`cases.staff_can_see`, not tombstoned), the soonest due time of its running staff clocks (first response, resolution, appeal) as `sla.clock_due_at` gives it now, whether one of them has an open pause (`sla.clock_pauses` with no `to_at`), and the worst health among them: `breached` past the due time, `at_risk` at the policy's at-risk share, else `on_track`, as `cases.my_work_clocks()` counts it. A case with no running staff clock, or one the person may not see, gives no row. More than 500 cases in one call is refused (22023). It is SECURITY DEFINER because staff cannot run the clock functions or read the policy versions.
- `App\Actions\Cases\ListQueueDeadlines` calls it in the person's RLS context for one page of a queue. `App\Actions\Cases\ListQueue` also reads when each case was received, its category, woreda, channel and language, and its flags (urgent, senior official, assisted at a desk or on paper), from `cases.cases` and `directory.woredas`, which staff may read.
- `down()` drops the function.

`tests/Database/QueueDeadlinesTest.php` and `tests/Database/StaffQueuesTest.php` cover it.

## Search by filing day (issue #1209)

`2026_12_10_021100_search_cases_by_filing_day.php` replaces the four-argument `cases.search_cases` with `cases.search_cases(query, state, office, limit, filed_from, filed_to)`: the same search, as the caller, with two more optional filters, the first and the last day the case was filed, in Addis Ababa days, both included (`created_at` from the first day's midnight, before the midnight after the last day). A first day after the last is refused (22023). Both default to NULL, so a call with four arguments searches as before. It stays for `gms_staff` only, not SECURITY DEFINER. `down()` drops it and puts back the four-argument function of `2026_12_10_007600`.

`tests/Database/CaseSearchTest.php` covers it.

## The executive dashboard's periods and repeat issues (issue #1215)

`2026_12_10_021200_create_dashboard_periods.php` adds two functions for the C17 tiles and bars (`docs/02-design/staff-console-map.md` §31). Both are SECURITY DEFINER, granted to `gms_staff` only, and for the President's Office viewer (the whole region) or an office head (their offices), as `analytics.dashboard` (42501 for anyone else); both take 1 to 12 whole months (22023 otherwise).

- `analytics.dashboard_period(from, to, by)`: per group (the region, each office, each woreda or each channel) over the whole period, the cases filed and still open, and the on-time rate, appeal rate and mean rating, from `analytics.case_facts`. k = 5 as in `analytics.dashboard`, and more: it reads `analytics.dashboard` for the same months and hides a figure whenever the same figure is hidden in one of its months, so the period never gives a hidden month away by subtraction; and when only one count in the period's column would be hidden, the smallest shown one is hidden too (Q315).
- `analytics.repeat_issue_offices(from, to)`: each office with at least 5 cases filed in the period (Addis Ababa months) whose current root cause, the newest tag in `cases.root_cause_tags`, is the same, with the root cause's label and the count, the most first. Fewer than 5 gives no row. Merged duplicates are left out, as in the facts; it reads the case tables, so it is up to date, not as of the nightly rebuild.
- `down()` drops both.

`tests/Database/DashboardPeriodTest.php` covers them.

## The citizen password functions take the number only (issue #1257)

`2026_12_10_021300_sign_in_by_phone_only.php` finishes ADR-0050 in the database. The citizen site and the app already sent only the kind `phone` (issue #1254); the functions now take nothing else. Their arguments stay, so the callers, the grants and the owner are unchanged (`CREATE OR REPLACE`).

- **`citizen.password_salt(kind, lookup)`**: the salt of the account with that number, for kind `phone`; null for none and for any other kind.
- **`citizen.sign_in_password(kind, lookup, verifier, session hash)`**: by number only; any other kind, `email` included, is refused (22023), so no wrong try is counted against an account by its address.
- **`citizen.start_password_reset(mail, kind, lookup, …)`**: finds the account by its number only; any other kind is refused (22023). The code still goes to the account's confirmed address.
- `down()` puts back the bodies of `2026_12_10_020100` and `2026_12_10_020200` and clears the comments.

`tests/Database/AccountPasswordsTest.php` and `tests/Database/AccountMailsTest.php` cover it.
