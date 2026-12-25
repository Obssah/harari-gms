# Data model

**Phase 1A · Lane 1 (`obssa`) · issue #12.** It turns the [domain model](domain-model.md) into a PostgreSQL 18 design:
- schemas and tables
- database roles and grants
- row-level security
- encryption
- search
- the audit chain
- retention

It builds on [ADR-0003](../adr/0003-database.md) (including its amendment on database roles), [ADR-0005](../adr/0005-search.md), [ADR-0006](../adr/0006-object-storage.md), [ADR-0017](../adr/0017-receipt-credential.md) and [ADR-0020](../adr/0020-two-site-split.md). It adopts §7 of the i18n design (PR #27, issue #19).

This is a design, not DDL. Phase 1B writes the migrations from it, with tests for every rule in §11. SQL here is a **sketch** to make a rule exact.

**Follow-up (after #31):** §3.1, §3.3, §3.4, §4, §5.4, §11 and §12 were amended to fit the SLA design (PR #30, issue #17) and the notification design (PR #32, issue #18). The changes are:
- SLA policies are set per category × priority
- deadline extensions get their own table
- shutdown and holiday control columns are added
- the notice tag is added
- the vault is split, so the notification sender can read a confidential filer's contact but never their name

## 1. Conventions

| Topic | Rule |
|---|---|
| Engine | PostgreSQL 18 with `pgvector`, `pg_trgm` and `pgcrypto`. No other extensions without an ADR |
| **Schemas** | **One PostgreSQL schema per module** (§2). Grants are given per schema, so a role that may not see the vault cannot even name its tables. Laravel models use schema-qualified table names |
| Primary keys | `uuid` from PostgreSQL 18's `uuidv7()`. They are time-ordered, so indexes stay compact, and never shown to citizens. The audit chain uses `bigint` identity for strict order (§8) |
| Time | `timestamptz`, stored in UTC. Date-only values (due dates, holidays) are `date` in the **local** day, Africa/Addis_Ababa (i18n §6.1) |
| Locale | Domain `gms_locale` = `text` with `CHECK (value IN ('har','om','am','en'))`. Citizen-written text also allows `'und'` (unknown) through `gms_text_language` |
| Enumerations | `text` with a `CHECK` list, not PostgreSQL `ENUM` types, so adding a value is a plain migration. The lists come from the domain model (§1.2, §1.4) |
| Money, ratings | No money. A rating is `smallint` 1–5 with labels from i18n |
| Deletes | **No soft deletes** on case data. Rows go only through retention (§9). Reference data uses `active boolean` + `valid_from` / `valid_to` |
| Versioned config | SLA policies, questionnaires and templates are **immutable versions**. A case stores the version id it used |
| Timestamps | `created_at`, `updated_at` on every mutable table. **No `ip_address`, `user_agent` or similar column on any table reachable from the citizen site** (§10) |
| Naming | Tables in plural snake_case; foreign keys `<entity>_id`; boolean flags `is_` / `has_` |

## 2. Schemas

| Schema | Module (domain model §2) | Holds |
|---|---|---|
| `intake` | M1 Intake | `assisted_intakes` (the `Submission` lives only in memory and the queue) |
| `identity` | M2 Identity & Anonymity | `receipts`, `receipt_cases`, `citizen_accounts`, `vault_entries`, `representations`, `unseal_requests`, `unseal_approvals` |
| `cases` | M3 Cases & Workflow | `cases`, `case_parties`, `assignments`, `transfers`, `internal_notes`, `resolution_proposals`, `ratings`, `appeals`, `case_links`, `conflict_declarations`, `case_exclusions`, `case_answers`, `case_text_translations`, `tasks` (v1.1) |
| `sla` | M4 SLA & Escalation | `sla_policies`, `sla_policy_versions`, `case_clocks`, `clock_pauses`, `interim_replies`, `escalation_ladders`, `escalation_events`, `shutdown_declarations`, `holidays` |
| `messaging` | M5 Messaging & Notifications | `threads`, `messages`, `information_requests`, `notification_outbox`, `delivery_attempts`, `templates`, `template_versions`, `contact_preferences`, `devices` |
| `evidence` | M6 Evidence | `evidence_items`, `custody_events` |
| `directory` | M7 Directory & Geography | `offices`, `units`, `positions`, `officials`, `woredas`, `kebeles`, `referral_destinations` |
| `analytics` | M8 Analytics & Transparency | `case_facts` (de-identified), `disaggregation`, `open_data_releases` |
| `ai` | M9 AI Assist | `suggestions`, `case_embeddings`, `capability_switches` |
| `access` | M10 Access | `staff_users`, `role_assignments`, `staff_scopes` (derived), `step_up_grants`, `mfa_recovery_codes` |
| `config` | M11 Configuration & Localisation | `categories`, `questionnaires`, `questionnaire_versions`, `feature_flags`, `retention_policies`, `reference_translations`, `ui_translations`, `ui_translation_revisions`, `glossary_terms`, `translation_imports` |
| `audit` | M12 Audit & Records | `events` (hash chain), `chain_anchors`, `legal_holds`, `data_subject_requests`, `deletion_certificates` |
| `citizen` | — (interface) | **Views and functions only** for the citizen role (§5.3). No tables |
| `app` | — (framework) | Laravel's `migrations`, `jobs`, `failed_jobs`, `cache_locks`. **No `sessions` table:** sessions live in Valkey (ADR-0004), so the framework's session table, with its `ip_address` and `user_agent` columns, never exists |

## 3. Tables

Columns are listed where they carry a rule. `id`, `created_at` and `updated_at` are implied.

### 3.1 `cases` (M3)

| Table | Key columns | Rules |
|---|---|---|
| `cases.cases` | `reference` (unique, e.g. `GMS-2019-000418`, the Ethiopian year + a sequence per year); `notice_tag char(4)` (random Crockford base32, made at T1 and shown with the receipt; the only case marker in external notices, never derived from the receipt or the reference, notifications design §1.3); `state`; `closure_reason`; `channel`; `filed_by` (`self`/`representative`/`group`); `identity_mode` (`anonymous`/`confidential`/`identified`); `filer_ref uuid` (opaque, points into `identity`, **no foreign key across schemas**); `locale gms_locale`; `category_id`; `questionnaire_version_id`; `description text`; `description_language gms_text_language`; `incident_date date`; `woreda_id`; `kebele_id`; `map_point` (only if `identity_mode = 'identified'`, CHECK); `lead_office_id`; `sensitivity` (`normal`/`sensitive`/`sea_sh`/`senior_official`); `is_urgent`; `escalation_level smallint`; `transfer_count smallint`; `flags text[]`; `sla_policy_version_id`; `appeal_count smallint CHECK (appeal_count <= 1)`; `primary_case_id` (when merged); `retention_class`; `closed_at` | `CHECK` that `closure_reason` is set only when `state = 'closed'`. `state` is changed only by the transition function (§6) |
| `cases.case_parties` | `case_id`; `office_id`; `official_id` (nullable); `is_unknown_official` | Drives the exclusion set (§5.2) |
| `cases.assignments` | `case_id`; `office_id`; `unit_id`; `officer_id` (nullable until T5); `assigned_at`; `accepted_at`; `ended_at` | One open assignment per case (partial unique index `WHERE ended_at IS NULL`) |
| `cases.transfers` | `case_id`; `from_office_id`; `to_office_id`; `reason_code`; `reason_text`; `by_staff_id` | Append-only |
| `cases.internal_notes` | `case_id`; `author_staff_id`; `body`; `language` | **Never granted to `gms_citizen`**. Append-only; a correction is a new note |
| `cases.resolution_proposals` | `case_id`; `outcome_code`; `citizen_explanation`; `explanation_locale`; `corrective_action`; `root_cause_code`; `proposed_by`; `decided_by`; `decision` (`approved`/`returned`); `decided_at`; `step_up_grant_id` | `CHECK (decided_by <> proposed_by)` |
| `cases.ratings` | `case_id` (unique); `score`; `comment` | One per case |
| `cases.appeals` | `case_id` (unique); `lodged_at`; `grounds`; `appellate_officer_id`; `decision` (`upheld`/`dismissed`); `decision_reasons`; `decided_at` | Unique `case_id` = one appeal. The appellate officer's office ≠ the case's lead office at lodging time; checked in the action and by trigger |
| `cases.case_links` | `case_id`; `linked_case_id`; `kind` (`link`/`merged_into`/`split_from`) | — |
| `cases.conflict_declarations` | `staff_id`; `case_id` or `official_id`; `reason`; `cleared_by`; `cleared_at` | Clearing needs a supervisor ≠ declarer |
| `cases.case_exclusions` | `case_id`; `staff_id`; `source` (`reported_official`/`line_manager`/`declaration`/`manual`) | **Derived** from parties, declarations and the directory (§5.2). Primary key `(case_id, staff_id, source)` |
| `cases.case_answers` | `case_id`; `question_key`; `value jsonb` | Answers to the questionnaire version on the case. Free text is citizen text, so it has a `language` |
| `cases.case_text_translations` | `source_table`; `source_id`; `target_locale`; `text`; `translated_by`; `method` (`human` only in MVP; `machine` allowed in v1.1 except for `har` source text, CHECK) | Never overwrites the original (i18n §7.4; ADR-0012 rule 5) |
| `cases.tasks` (v1.1) | `case_id`; `kind` (`task`/`hearing`/`field_visit`); `assignee_staff_id`; `due_date`; `done_at` | — |

- **Result (2026-12-10, #66): registration.** Built in Phase 1B: `database/README.md`, "Registering a case: T1". Three refinements:
  - The locale lists are column CHECKs, not the `gms_locale` and `gms_text_language` domains, because a domain would have to live in one module's schema.
  - `map_point` is the built-in `point` type: no PostGIS (§1 allows no other extensions).
  - The Ethiopian year for references is computed in the database (`cases.ethiopian_year`). The PHP calendar (port list part 1, Lane 2) must give the same year; a shared test vector is in `tests/Database/RegisterCaseTest.php`.

- **Result (2026-12-10, #68): ratings and appeals.** `cases.ratings` adds `comment_language`. `cases.appeals` adds `grounds_code`: the three reasons on screen A22, plus `wrongly_closed` for T16. The rating and appeal windows are checked inside the `citizen.*` functions (`database/README.md`, "The citizen's own actions").
- **Result (2026-12-11, #196): `case_text_translations`.** Built in Phase 1B: `database/README.md`, "Translations of citizen text". Differences from the row above: the source is named by `cases.translation_requests` (`source_kind` `case_description` or `message`, `source_id`, `source_language`, `target_locale`), and each translation points to its request. `method` is `human` only, as A19 requires for the MVP.

### 3.2 `identity` (M2): the most protected schema

| Table | Key columns | Rules |
|---|---|---|
| `identity.receipts` | `lookup_hash bytea` (unique; `HMAC-SHA256(pepper, normalised receipt)`); `pin_hash text` (Argon2id with its salt); `failed_attempts`; `locked_until`; `lock_level` | **No receipt text is stored.** The pepper is in the key manager, never in the database (ADR-0017) |
| `identity.receipt_cases` | `receipt_id`; `case_id` | One receipt may open several cases after a split |
| `identity.citizen_accounts` | `kind` (`phone`/`fayda`); `phone_lookup bytea` (HMAC blind index); `phone_enc` (encrypted); `fayda_sub_enc` (pairwise `sub`, encrypted); `fayda_sub_lookup bytea`; `display_name_enc` (the identified filer's name, P2; from Fayda only if the citizen chooses "use my verified name", DPIA §4.2); `preferred_locale`; `verified_at` | Phone and Fayda `sub` are **encrypted fields** with blind indexes for lookup (§4) |
| `identity.vault_entries` | `case_id`; `name_enc`; `represented_person_enc` (when filed by a representative); `key_id`; `wrapped_dek` | Encrypted under the **vault KEK**, which is separate from all other keys (§4). Read only through the unseal function (§5.4) |
| `identity.vault_contacts` | `case_id`; `channel` (`sms`/`email`); `contact_enc`; `key_id`; `wrapped_dek` | The confidential filer's contact, split from the name so a notice can be sent without an unseal. Encrypted under the **contact KEK** (§4). Read only through `identity.notification_contact` (§5.4) |
| `identity.representations` | `case_id`; `representative_account_id` or `representative_vault_id`; `consent_recorded_at` | — |
| `identity.unseal_requests` | `case_id`; `requested_by`; `reason`; `legal_basis`; `status` (`pending`/`approved`/`rejected`/`used`/`expired`); `used_at` | Single use. Expires after 24 hours if not used |
| `identity.unseal_approvals` | `request_id`; `approver_staff_id`; `role` (`supervisor`/`dpo`); `decision`; `step_up_grant_id` | Unique `(request_id, role)`; approver ≠ requester (CHECK through the function) |

- **Result (2026-12-10, #64): receipts.** Built in Phase 1B: `database/README.md`, "The receipt credential". Two refinements:
  - `lookup_hash` is `text`, not `bytea`, because the key manager's HMAC carries its key version (threat-model §7.4).
  - The `proof` secret is in `identity.proof_secrets`, owned by `gms_owner` like the other definer functions. A separate role for the `citizen.*` functions would add nothing while `gms_owner` owns every table they read.
- **Result (2026-12-10, #74): the vault and unseal.** Built in Phase 1B: `database/README.md`, "Confidential filing and unseal". Four refinements:
  - **One data key per row:** a vault row has one data key for all its fields, wrapped once into `wrapped_dek`. Each field is AES-256-GCM, with the table and column as associated data (`VaultCipher`).
  - **Random `filer_ref`:** it is a random UUID (v4), not a time-ordered one, so it reveals nothing.
  - **`unseal_requests`:** they add `reason_code` and `approved_at`. The 24 hours run from the second approval (threat-model §6.4).
  - **Unseal shows the name only:** it shows the name and the represented person, not the contact (Q46).

### 3.3 `sla` (M4)

| Table | Key columns | Rules |
|---|---|---|
| `sla.sla_policies` | `category_id` (null = the region's default); `priority` (`standard`/`urgent`) | Unique on `(category_id, priority)`. A category with no policy of its own uses the default (SLA design §2.4) |
| `sla.sla_policy_versions` | `policy_id`; `version`; `ack_paper_working_days`; `first_response_working_days`; `resolution_days`; `appeal_days`; `rating_window_days`; `transfer_cap`; `no_reply_days_with_channel`; `no_reply_days_without_channel`; `reopen_days`; `at_risk_pct`; `extension_max_days`; `extension_max_count` | The numbers come from the SLA design §1 (A09, A28). A version is never edited. A case stores the version it started with (`cases.sla_policy_version_id`) |
| `sla.case_clocks` | `case_id`; `kind` (`acknowledgement`/`first_response`/`resolution`/`appeal`/`rating_window`/`no_reply`/`reopen`); `started_at`; `due_at`; `original_due_at`; `stopped_at`; `paused_total interval`; `generation smallint`; `met_original boolean` | One running clock per `(case_id, kind)` (partial unique). `generation` counts restarts: a first-response clock at each assignment, a resolution clock after T17. `met_original` is set once when the clock stops and is never changed by an extension (SLA design §3.4) |
| `sla.clock_pauses` | `clock_id`; `cause` (`awaiting_citizen`/`on_hold`/`shutdown`); `shutdown_id`; `from_at`; `to_at` | Shutdown pauses are created for every running clock when a shutdown is declared. Overlaps are merged when `due_at` is computed, so they count once (SLA design §2.2) |
| `sla.interim_replies` | `case_id`; `reason_code`; `message_id` (the public explanation); `new_due_date`; `sent_at` | Sent to the citizen before any extension |
| `sla.extensions` | `clock_id`; `interim_reply_id` **NOT NULL**; `seq smallint`; `days smallint`; `approved_by`; `approver_level` (`supervisor`/`office_head`/`l3`); `step_up_grant_id` | `CHECK ((seq = 1 AND approver_level = 'supervisor') OR (seq > 1 AND approver_level IN ('office_head','l3')))`. A trigger refuses `seq > extension_max_count` unless `approver_level = 'l3'`. A step-up grant is required for `seq > 1` (SLA design §3) |
| `sla.escalation_ladders`, `sla.escalation_events` | Ladder steps with thresholds; events with `level`, `trigger` (`threshold`/`breach`/`no_action`/`transfer_cap`/`manual`), `alerted_staff_id`, `skipped_staff_id` | `skipped_staff_id` records an excluded person who was passed over (SLA design §5.2). It is readable under `app.purpose = 'audit_review'` only, never in case work |
| `sla.shutdown_declarations` | `kind` (`internet`/`sms`/`both`); `declared_by`; `declared_at`; `started_at`; `backdated boolean`; `reason`; `public_note_key`; `ended_at`; `ended_by`; `step_up_grant_id` | `CHECK (started_at >= declared_at - interval '72 hours')`, the same CHECK for `ended_at`, and `ended_at <= now()` when set. Grievance Office head or a named deputy only (SLA design §7) |
| `sla.holidays` | `eth_month`, `eth_day` (fixed holidays) **or** `gregorian_date` + `eth_year` (movable); `name_key`; `entered_by`; `confirmed_by` | `CHECK (confirmed_by <> entered_by)`. Only confirmed rows count as holidays. A change recomputes working-day deadlines, which never move earlier than the date already shown (SLA design §6) |

### 3.4 `messaging` (M5)

| Table | Key columns | Rules |
|---|---|---|
| `messaging.threads` | `case_id`; `filer_ref` | One public thread per case per filer, so merged cases keep each filer's messages apart (domain model §3.3) |
| `messaging.messages` | `thread_id`; `author_kind` (`citizen`/`staff`/`system`); `author_staff_id`; `body`; `language`; `read_at` | Staff shown by role unless configured. Append-only |
| `messaging.information_requests` | `case_id`; `message_id`; `reminders_sent`; `answered_at`; `cancelled_at` | Opens T7, closes with T8 |
| `messaging.notification_outbox` | `case_id` (or `staff_user_id`); `channel` (`sms`/`email`/`push`/`in_app`/`telegram`); `recipient_ref` (opaque: an account, device or `vault_contacts` id, **never a phone number in clear**); `template_version_id`; `locale`; `payload jsonb` (**ids and codes only**, e.g. the notice tag); `coalesce_key`; `discreet boolean`; `status` (`queued`/`sending`/`sent`/`failed`/`merged`/`cancelled`); `available_at` (quiet hours) | Written in the same transaction as its cause. Rows with the same `coalesce_key` within 15 minutes are merged (notifications design §4). The sender resolves the recipient at send time and keeps nothing. A row is `cancelled`, never deleted, when the citizen switches discreet mode on or turns the channel off (§5.3) |
| `messaging.delivery_attempts` | `outbox_id`; `provider`; `provider_message_id`; `status`; `error_code` | No message content stored |
| `messaging.templates`, `messaging.template_versions` | `key`; per version: `locale`, `channel`, `body`, `status` (`draft`/`approved`) | SMS and push bodies are content-free by rule (#18). Approved by a language reviewer |
| `messaging.contact_preferences` | `account_id` or `case_id` (exactly one); `channel`; `enabled`; `discreet boolean` | One row per channel. A case row overrides the account row. Anonymous filers have case rows only (app push to their device). Changed only through `citizen.set_notice_preferences` (§5.3) |
| `messaging.devices` | `device_ref`; `push_token_enc`; `receipt_id` or `account_id`; `last_seen_date date` | Day only, no time and no IP. Tokens encrypted |

### 3.5 `evidence` (M6)

| Table | Key columns | Rules |
|---|---|---|
| `evidence.evidence_items` | `case_id`; `message_id` (if attached to a message); `kind` (`file`/`voice_note`/`paper_scan`); `object_key` (random); `filename_enc`; `mime_type`; `size_bytes`; `sha256 bytea`; `scan_status` (`pending`/`clean`/`quarantined`); `metadata_stripped boolean`; `key_id`; `wrapped_dek`; `cdr_object_key` (v1.1) | The object store holds only ciphertext (ADR-0006). Deleting = destroying `wrapped_dek` (crypto-shredding, §9) |
| `evidence.custody_events` | `evidence_id`; `event` (`uploaded`/`scanned`/`viewed`/`downloaded`/`exported`/`shredded`); `actor_kind`; `actor_staff_id`; `reason`; `step_up_grant_id` | Append-only. Downloads need a step-up grant (CHECK when `event = 'downloaded'`) |

- **Result (2026-12-10, #70): evidence.** Built in Phase 1B: `database/README.md`, "Evidence". Four refinements:
  - **Writing:** nobody writes the tables directly. `citizen.add_evidence`, `evidence.record_scan` and `evidence.record_access` write the item, its custody event and the audit event together.
  - **Types:** `mime_type` has a CHECK on the ADR-0011 allow-list. The application decides the type from the bytes (`App\Domain\Evidence\EvidenceType`).
  - **Limits:** a citizen adds at most three files to a case (`evidence.citizen_file_cap()`, Q45). The 5 MB limit is checked in the application.
  - **Deferred:** `cdr_object_key` (v1.1) is not added yet.
- **Result (2026-12-10, #72): scan and safe copies.** `scan_finding` and the `safe_*` columns hold the scanner's finding and the image safe copy (ADR-0011 step 4). Staff view only the safe copy; originals open only by download, with step-up (`database/README.md`, "The evidence scan"). `cdr_object_key` stays for v1.1.

### 3.6 `directory` and `config` (M7, M11)

| Table | Key columns | Rules |
|---|---|---|
| `directory.offices`, `units`, `positions` | Hierarchy: office → unit → position; `rank` on positions (for Q35's senior threshold); `parent_position_id` (line management) | English canonical name on the row; other locales in `reference_translations` |
| `directory.officials` | `position_id`; `display_name`; `staff_user_id` (nullable) | An official may have no staff account |
| `directory.woredas`, `kebeles` | Code, name, parent | Synthetic until Q06 is answered (A08) |
| `directory.referral_destinations` | Name, kind (FEACC, Ombudsman, police, …), contact, hours | — |
| `config.categories` | Tree (`parent_id`); `routing_office_id` default; `default_sensitivity` | — |
| `config.questionnaires`, `questionnaire_versions` | Version: `schema jsonb` (fields, conditions), `status`, `published_at` | Immutable once published |
| `config.reference_translations` | `entity_table`; `entity_id`; `field`; `locale`; `text`; `status` (`draft`/`approved`); `translated_by`; `approved_by`; `approved_at` | **One translation table for all reference data**: categories, offices, referrals, holidays, reason codes. It feeds the same translator queue as UI strings (i18n §4). `CHECK (approved_by IS NULL OR approved_by <> translated_by)` |
| `config.ui_translations` + `ui_translation_revisions`, `glossary_terms`, `translation_imports` | As ported (port list part 3), plus `status`, `approved_by`, `approved_at`; **no `machine_translated_at`** | i18n §7.2 |
| `config.feature_flags` | `key`, `enabled`, `changed_by` | Audited |
| `config.retention_policies` | `retention_class`, `keep_for interval`, `then` (`delete`/`anonymise`) | Numbers from the DPIA (#14) and LQ-16 |

- **Result (2026-12-10, #86): the directory.** Built in Phase 1B: `database/README.md`, "The directory". Codes and parents are fixed once written, and rows are deactivated, never deleted. Only an administrator links an official to a staff account, never for their own account. A composite foreign key keeps a case's kebele inside its woreda. Referral destinations stay placeholders until Q48 is answered.
- **Result (2026-12-10, #92): UI translations.** Built in Phase 1B: `database/README.md`, "UI translations". `config.ui_source_strings` (synced from `lang/en.json`), `ui_translations` and `ui_translation_revisions`. A translator or language reviewer for the locale edits; a different language reviewer for the locale approves. The glossary, `translation_imports` and `reference_translations` follow.
- **Result (2026-12-10, #94): the translator kit.** `config.translation_imports` records each kit import: who, the locale and format, and the keys saved, unchanged, rejected, warned about and unknown (key names and reason codes only). The glossary and `reference_translations` follow.
- **Result (2026-12-10, #98): the glossary.** `config.glossary_entries` (an English term, fixed once written, with notes) and `config.glossary_terms` (one term per locale, approved by a second person, as UI strings are). Only approved terms of active entries count. `reference_translations` follows.
- **Result (2026-12-10, #100): reference translations.** `config.reference_translations` with an allow-list of table and field pairs (the directory's names, position titles, and referral names and hours so far), the same draft and second-person approval as UI strings, and the English each translation was made from. The citizen site's `citizen.geography()` and `citizen.referral_destinations()` take the locale's fallback chain and show approved translations of the current English only, with the language of each name.
- **Result (2026-12-10, #121): SLA policies, holidays and shutdowns.** Built in Phase 1B: `database/README.md`, "SLA policies, holidays and shutdowns". Differences from §3.3: a holiday records `entered_at`, `confirmed_at`, `removed_by` and `removed_at` (nothing is deleted); a shutdown records `end_recorded_at`, `end_reason` and the step-up of each step, and the "not in the future" rules compare with the time recorded, not `now()`. The roles are `grievance_office_head` and `shutdown_deputy` (Q25's working assumption). Clocks, pauses, interim replies, extensions and escalation follow.
- **Result (2026-12-10, #123): case clocks.** Built in Phase 1B: `database/README.md`, "Case clocks". `sla.case_clocks` stores `paused_seconds` instead of `paused_total interval`, and adds `policy_version_id` and `extension_days`; clocks are driven by a trigger on `cases.cases`. The kinds so far are `first_response`, `resolution`, `rating_window` and `appeal`; `acknowledgement`, `no_reply` and `reopen` come with paper intake and the periods. A reopen starts a new resolution clock (Q49). Interim replies, extensions and escalation follow.
- **Result (2026-12-10, #125): interim replies and extensions.** Built in Phase 1B: `database/README.md`, "Interim replies and extensions". Differences from §3.3: until messaging (M5) lands, `sla.interim_replies` holds the public `explanation` and its language instead of a `message_id`, adds `clock_id` and `sent_by`, and the explanation is cleared at the tombstone. `sla.extensions` adds `approved_at` and refuses more days than `extension_max_days` and approval by the reply's sender. Escalation follows.
- **Result (2026-12-10, #127): the escalation ladder.** Built in Phase 1B: `database/README.md`, "The escalation ladder". Differences from §3.3: `sla.escalation_events` records `from_level`, `reason` and `clock_id`; the alerted people are in `sla.escalation_alerts` (one step can alert several) and the skipped ones in `sla.escalation_skips`, readable only under `app.purpose = 'audit_review'`, instead of `alerted_staff_id` and `skipped_staff_id`. The ladder is fixed as in SLA design §5.1; `sla.escalation_ladders`, the `no_action` and `manual` triggers come later. Recipients: Q50.
- **Result (2026-12-10, #133): case threads and public messages.** Built in Phase 1B: `database/README.md`, "Case threads and messages". Differences from §3.4: a thread is one per case, without `filer_ref` (each case has one filer; a merged case keeps its own thread). `messaging.messages` adds `case_id` (for RLS and the tombstone) and `author_role` (staff are shown by role), and its body is cleared at the tombstone instead of deleted by the retention job. The outbox, information requests, templates, preferences and devices follow.
- **Result (2026-12-10, #137): information requests.** Built in Phase 1B: `database/README.md`, "Information requests". Differences from §3.4: `messaging.information_requests` adds `requested_by`, `opened_at`, `last_reminder_at`, `outcome` (`answered`, `cancelled`, `case_closed`) and `answer_message_id`, and has one `ended_at` in place of `answered_at` and `cancelled_at`. T7 goes only through `messaging.request_information`, which posts the question; only an explicit answer ends the request (Q52).
- **Result (2026-12-11, #141): the notification outbox.** Built in Phase 1B: `database/README.md`, "The notification outbox". Differences from §3.4:
  - `messaging.notice_preferences` is one row per case (its channels and discreet mode) until citizen accounts exist. `discreet` NULL is the default, on while the case is `sensitive` or `sea_sh`.
  - The outbox row has no `recipient_ref`: the sender resolves the case's contact when it sends.
  - It has `template_key` in place of `template_version_id` until templates are built, and `events` in place of `payload` and `coalesce_key`.
  - `merged` is not a status: a later event joins the notice instead.
- **Result (2026-12-11, #146): the notice sender in the database.** Built in Phase 1B: `database/README.md`, "The notice sender". Differences from §3.4 and §5.4:
  - `messaging.delivery_attempts` has `attempt_no`, and `outcome` (`accepted`, `failed`) in place of `status`; delivery reports come later.
  - `identity.notification_contact` finds the contact by the notice's case and channel, as the outbox has no `recipient_ref`, and checks the notice is still allowed in place of a `discreet` flag on the row.
  - Reads are capped per hour through `messaging.contact_reads` (threat model §6.7, Q53).
- **Result (2026-12-11, #154): holds.** Built in Phase 1B: `database/README.md`, "On hold, with its review date". `cases.holds` is new, one per T9: the reason code (`court_case`, `statutory_process`), the public reason as a `message_id` in the case thread, `review_on` (at most 30 days ahead), `placed_by`, `placed_at`, and one `ended_at` with `outcome` (`resumed`, `case_closed`). T9 goes only through `cases.put_on_hold`.
- **Result (2026-12-11, #164): assignments.** Built in Phase 1B: `database/README.md`, "Case assignments". `cases.assignments` has `case_id`, `office_id`, `officer_id`, `assigned_at`, `accepted_at` and `ended_at`, with one open assignment per case. Triggers on `cases.cases` keep it: entering `assigned` (T3, T17) or a transfer (T6) opens one for the lead office, and T5 records the officer. Differences from the row above: no `unit_id` yet (unit routing comes with the staff console), and closing a case leaves its last assignment open (Q57).

### 3.7 `access` (M10)

| Table | Key columns | Rules |
|---|---|---|
| `access.staff_users` | `name`, `email`, `password_hash`, `app_authentication_secret_enc`, `mfa_confirmed_at`, `status` (`active`/`disabled`), `disabled_at` | **No `last_login_ip` column**: staff sign-in IPs go into the audit event (ADR-0023, port list part 6) |
| `access.mfa_recovery_codes` | `staff_user_id`, `code_hash`, `used_at` | Hashed |
| `access.role_assignments` | `staff_user_id`; `role` (domain model §7); `scope_kind` (`region`/`office`/`unit`/`locale`/`independent_queue`); `scope_id` or `scope_locale`; `granted_by`; `approved_by`; `valid_from`; `valid_to` | Joiner needs an approver ≠ granter |
| `access.staff_scopes` | `staff_user_id`; `office_id` | **Derived** from role assignments, for fast RLS checks (§5.2) |
| `access.step_up_grants` | `staff_user_id`; `action`; `case_id`; `granted_at`; `expires_at` (+5 min); `used_at` | Single use (ADR-0023) |

Staff sessions live in Valkey. "See and end my sessions" reads Valkey, not the database.

- **Result (2026-12-10, #47).** Built in Phase 1B: `database/README.md`, "Staff lockout and session limits". Three columns were added to `access.staff_users`:
  - `failed_sign_ins`
  - `locked_at`: set at the Q41 limit; cleared only by `access.unlock_staff`, which requires another administrator
  - `sessions_valid_after`: moved by triggers when roles change or the account is locked or disabled, so a session that started earlier ends at its next request

  Staff have no grant on these columns. Three `SECURITY DEFINER` functions change them.
- **Result (2026-12-10, #47): `access.step_up_grants`.**
  - **Writing:** written only through `access.record_step_up`, for the signed-in person, with `expires_at = granted_at + 5 minutes` checked.
  - **Spending:** spent through `access.use_step_up(action, case_id)`, which returns the grant's id for rows that must point at it.
  - **Reading:** staff read only their own grants.
- **Result (2026-12-10, #47): own sessions.** Kept in Valkey as planned, not in a table: `database/README.md`, "Own sessions". Sessions are shown by the SHA-256 of their id, and ending one writes `auth.session_ended` to the audit chain.

### 3.8 `ai`, `analytics`, `audit` (M9, M8, M12)

| Table | Key columns | Rules |
|---|---|---|
| `ai.suggestions` | `case_id`; `capability` (`category`/`office`/`duplicate`/`spam`/`redaction`/`language_hint`/`translation`/`transcription`); `model`; `model_version`; `input_hash`; `output jsonb`; `decision` (`accepted`/`rejected`/`ignored`); `decided_by`; `decided_at` | Output never holds more citizen text than the case already holds. Harari text is never sent for translation or transcription (CHECK in the action) |
| `ai.case_embeddings` | `case_id`; `model`; `embedding vector(n)` | `n` follows the chosen model (ADR-0012: e5 or LaBSE, 768). HNSW index. Deleted with the case |
| `ai.capability_switches` | `capability`, `enabled`, `changed_by` | Kill switches (D13) |
| `analytics.case_facts` | `case_id_hash`; `month`; `woreda_id`; `category_id`; `office_id`; `channel`; `state`; `days_to_decision`; `on_time`; `appealed`; `rating` | **No text, no identity, no exact dates** (month only). Built from events. Public outputs apply k ≥ 5 |
| `analytics.disaggregation` | `case_id_hash`; `gender`; `age_band`; `disability` (each nullable, with `prefer_not_to_say`) | v1.1, FM-087. Written **only** by `citizen.*` functions, straight into `analytics`, never into `cases`, so case handlers cannot see the answers (DPIA §4.3). Never for anonymous filers. Ethnicity and religion are not collected. Disability aggregates are published at region level only |
| `audit.events` | §8 | Append-only, hash-chained |
| `audit.chain_anchors` | `up_to_event_id`, `hash`, `anchored_at`, `anchor_ref` | Daily anchor (§8) |
| `audit.legal_holds` | `case_id` or `scope`, `reason`, `placed_by`, `released_by` | Blocks retention (§9) |
| `audit.data_subject_requests` | `account_id`, `kind` (`access`/`correction`), `status`, `due_date`, `handled_by` | FM-068 |
| `audit.deletion_certificates` | `case_reference`, `retention_class`, `deleted_at`, `items` (counts only), `hash` | Proof of deletion without the content |

## 4. Encryption

There are three protection classes, applied by column.

| Class | What | How | Searchable |
|---|---|---|---|
| **P1: Database at rest** | All case data: descriptions, messages, notes, answers | Disk encryption (LUKS) on every database and backup volume. Backups encrypted again before they leave the server (port list part 5). TLS between the app and the database | Yes: full-text and trigram (§7) |
| **P2: Field encryption** | Citizen identity and contact: `citizen_accounts.phone_enc`, `fayda_sub_enc`, `devices.push_token_enc`, `evidence_items.filename_enc`, staff MFA secrets | AES-256-GCM in the application, with a per-row data key wrapped by a **key-encryption key** (KEK) held in the key manager. Lookups use a separate HMAC **blind index** (`*_lookup`) with its own key | Exact match only, through the blind index |
| **P3: Vault** | `identity.vault_entries` | As P2, but under the **vault KEK**. Only the unseal function's service path can unwrap it (§5.4). The vault KEK is never loaded by the citizen site | No |
| **P3c: Vault contact** | `identity.vault_contacts` | As P2, but under the **contact KEK**, held only by the notification sender. It unwraps contacts for queued notices, never names (§5.4) | No |

- **Evidence files** use object-level envelope encryption (ADR-0006), the same scheme as P2, with one data key per object.
- **Why case text is not field-encrypted:**
  - Staff must search it (ADR-0005) and AI must embed it (ADR-0012), and both need the plaintext in the database.
  - Its protection is P1 + database roles + RLS (§5) + audit.
  - The **identity** of the filer, which is what endangers a whistleblower, is never stored with it (domain model §3.2 rule 6).
- **Keys:** KEKs, the receipt pepper and the blind-index keys live in the key manager (HSM, or OpenBao on its own host). The choice, rotation and backup of keys are in the threat model (#13). Each wrapped value stores its `key_id`, so keys can rotate without rewriting everything at once.

## 5. Roles, grants and row-level security

### 5.1 Database roles
These are the roles of the ADR-0003 amendment. Each Laravel connection uses exactly one role (ADR-0020).

| Role | Connection | Schemas: rights |
|---|---|---|
| `gms_owner` | None at runtime (NOLOGIN) | Owns every schema and table |
| `gms_migrator` | Deploy step only | DDL through `SET ROLE gms_owner` |
| `gms_citizen` | Citizen site and `/api/v1` | `citizen`: `SELECT` on views and `EXECUTE` on functions. **No direct rights** on `cases`, `identity`, `messaging`, `evidence` and the rest; all reads and writes go through `citizen.*` functions (§5.3) |
| `gms_staff` | Staff site (Filament) | `cases`, `sla`, `messaging`, `evidence`, `directory`, `config`, `access` (read), `ai`: `SELECT`/`INSERT`/`UPDATE` as each table allows, **under RLS**. `identity`: **none**, except `EXECUTE` on the unseal functions. `audit.events`: `SELECT` only, under RLS |
| `gms_worker` | Queue workers | What jobs need: outbox, clocks, scan results, suggestions, facts. `identity`: `EXECUTE` on `identity.notification_contact` only (§5.4) |
| `gms_audit` | The audit writer (used through `SET ROLE` inside the transaction) | `INSERT` on `audit.events` only |
| `gms_report` | Dashboards, open data | `SELECT` on `analytics.*` only |

Rules for every role:
- No role except `gms_owner` owns a table, so **no runtime role can bypass RLS** (owners bypass it by default, and every RLS table also has `FORCE ROW LEVEL SECURITY`).
- `UPDATE` and `DELETE` are **revoked** on the append-only tables (`transfers`, `internal_notes`, `messages`, `custody_events`, `audit.events`) for every runtime role.

### 5.2 RLS for staff
Each request or job runs inside a transaction that starts with:

```sql
SET LOCAL app.staff_id = '<uuid>';     -- from the authenticated staff session
SET LOCAL app.purpose  = 'case_work';  -- or 'report', 'audit_review'
```

With no `app.staff_id`, `gms_staff` sees **no** case rows. A sketch of the policy on `cases.cases`:

```sql
CREATE FUNCTION cases.staff_can_see(p_case cases.cases) RETURNS boolean
LANGUAGE sql STABLE AS $$
  SELECT
    -- 1. never an excluded person (domain model §5)
    NOT EXISTS (SELECT 1 FROM cases.case_exclusions e
                WHERE e.case_id = p_case.id
                  AND e.staff_id = current_setting('app.staff_id', true)::uuid)
    AND (
      -- 2. senior-official cases: independent queue only
      CASE WHEN p_case.sensitivity = 'senior_official'
        THEN EXISTS (SELECT 1 FROM access.role_assignments r
                     WHERE r.staff_user_id = current_setting('app.staff_id', true)::uuid
                       AND r.scope_kind = 'independent_queue'
                       AND now() <@ tstzrange(r.valid_from, r.valid_to))
      -- 3. otherwise: a regional role, or a scope covering the lead office
        ELSE EXISTS (SELECT 1 FROM access.staff_scopes s
                     WHERE s.staff_user_id = current_setting('app.staff_id', true)::uuid
                       AND (s.office_id = p_case.lead_office_id OR s.office_id IS NULL))
      END)
$$;

ALTER TABLE cases.cases ENABLE ROW LEVEL SECURITY;
ALTER TABLE cases.cases FORCE ROW LEVEL SECURITY;
CREATE POLICY staff_read ON cases.cases FOR SELECT TO gms_staff USING (cases.staff_can_see(cases));
```

- **Child tables** carry `case_id` and use the same function through a join to their case, so one rule covers them all. These are `case_parties`, `assignments`, `transfers`, `internal_notes`, `resolution_proposals`, `appeals`, `messaging.threads/messages`, `evidence.*`, `ai.suggestions`, `sla.case_clocks`, `case_text_translations`, and the `audit.events` rows that carry a `case_id`.
- **RLS is the backstop, not the only check.** Laravel policies and the global query scope apply the same three rules first (ADR-0022). RLS catches a missed scope, a raw query or an injection.
- `staff_scopes.office_id IS NULL` means a regional scope: the President's Office, auditors and the DPO. Even these roles go through rule 1, so **nobody is above the exclusion set**.
- **Exclusions are recomputed** by one function, `cases.refresh_exclusions(case_id)`. It runs in the same transaction as any change to parties or declarations. A directory change (mover or leaver) triggers it for each affected case through an event. A nightly job re-derives every open case's exclusions and alerts on any difference.
- **Q35** sets how many levels of line management `line_manager` rows cover. The default is one level (the direct supervisor).

### 5.3 The citizen path
`gms_citizen` reads and writes only through `citizen.*`. These are `SECURITY DEFINER` functions owned by a dedicated role with exactly the rights each one needs, and `search_path` fixed:

| Function | Does |
|---|---|
| `citizen.register_case(...)` | T1 in one call: case, answers, receipt or account link, evidence records, thread, clocks, outbox, audit event |
| `citizen.receipt_lookup(lookup_hash)` | Returns the PIN hash and lock state for **one** receipt. The PIN is verified in PHP (Argon2id); the result is reported back with `citizen.receipt_attempt(receipt_id, ok)` |
| `citizen.case_view(case_id, proof)` | The citizen view of one case: public stage, due date, closure label and the filer's own thread. **No** internal notes, staff names (unless configured), exclusions or other filers' messages |
| `citizen.post_message`, `answer_request`, `withdraw`, `rate`, `lodge_appeal` | The citizen's transitions and messages, each checking state and rules |
| `citizen.set_notice_preferences(proof, case_id or all, channel, enabled, discreet)` | Screen A26. In the same transaction, sets the preference and marks `cancelled` every `queued` outbox row for the affected cases that the new setting no longer allows: a non-discreet row when discreet mode goes on, any row on a channel turned off (notifications design §3) |

- **`proof`** is a short-lived token the citizen site gets from `receipt_attempt` (or from a signed-in account check). It is an HMAC of `(receipt_id or account_id, case_id, expiry)` under a key held by the database function's role, not by the site.
- A compromised citizen site can therefore act only on cases whose receipt and PIN it has, and only through these functions.
- It can never select internal notes, the vault, staff data or the audit log, because the role has no grant on them.
- **Result (2026-12-12, #374): account sessions.** Built in Phase 1B: `database/README.md`, "Citizen account sessions, part c". A right phone OTP code starts a session; the database keeps only the SHA-256 of its token. 7 days unused or 30 days in all, 5 live per account; the citizen sees and ends their sessions. Account proofs for cases come with identified filing (Q147).
- **Result (2026-12-12, #378): identified filing and My grievances.** Built in Phase 1B: `database/README.md`, "Identified filing and My grievances, part d". A signed-in citizen files an identified case that points at their account and still gets a receipt and PIN; account proofs open the account's identified cases, and My grievances lists them, newest first (Q148).
- **Result (2026-12-12, #382): the identified filer for the assigned officer.** Built in Phase 1B: `database/README.md`, "Identified filer for the assigned officer, part f". Only the officer on the open assignment sees an identified filer's number and name, never an excluded official; each view is audited without them (Q150).
- **Result (2026-12-12, #384): the name on a citizen account.** Built in Phase 1B: `database/README.md`, "The name on a citizen account, part g". The citizen sets or clears `display_name_enc` themselves, sealed in the app; each change is audited without the name (Q151).
- **Result (2026-12-12, #386): sign-in with Fayda.** Built in Phase 1B: `database/README.md`, "Sign-in with Fayda, part h". A Fayda sign-in finds or makes a `fayda` account by the pairwise `sub`'s blind index, keeps the verified name only on request, and starts a session (Q152).
- **Result (2026-12-12, #392): representations.** Built in Phase 1B: `database/README.md`, "The represented person's consent". `identity.representations` keeps `case_id` and the consent (when, how, by whom); the representative is the case's filer (`filer_ref`), so neither `representative_account_id` nor `representative_vault_id` is stored. The database makes the row when a representative files; staff record the consent once (Q155).

### 5.4 The vault path
- `identity.unseal_read(request_id)` is the **only** function that returns vault plaintext material, as wrapped data keys and ciphertext. It checks that:
  - the request is `approved` by both a supervisor and the DPO
  - neither approver is the requester
  - each approval carries a valid step-up grant
  - the caller is the requester
  - the request has not been used
- It marks the request `used` and writes the audit event in the same transaction.
- The application unwraps the data key with the vault KEK. Only the staff site's unseal service has that KEK, and only in memory.

**The contact path** (notifications design §3) is the one routine read of vault data:
- `identity.notification_contact(outbox_id)` is the only function that returns a `vault_contacts` row. `gms_worker` may `EXECUTE` it.
- It returns the wrapped contact only if the outbox row is `sending`, its channel matches, its `recipient_ref` is that contact, and its `discreet` flag still matches the case's current preference.
- The sender claims a row (`queued` to `sending`) in one statement that re-checks the current preference, so a row cannot be claimed in the old form after the citizen's switch. A notice the gateway has already accepted cannot be recalled; that is the only one that can still arrive in the old form.
- It writes an audit event, `contact.resolved` (outbox id, channel, no value), in the same transaction.
- The sender unwraps it with the **contact KEK**, sends, and keeps nothing. It never holds the vault KEK.
- So a compromised sender can read only contacts that have a queued notice, never names, and the audit chain records every read. The threat model (#13) covers the rest.

## 6. State changes in the database
- `cases.state` and `closure_reason` can be changed only by `cases.transition(case_id, action, actor, reason_code, ...)`. It is a function holding the table of allowed transitions T1–T22 from domain model §1.3.
- A trigger on `cases.cases` rejects any `UPDATE` of `state` that does not come from that function. The function sets `SET LOCAL app.in_transition = 'on'`, and the trigger checks it.
- The function also:
  - inserts the `case.state_changed` audit event
  - opens, pauses and stops the clocks (§1.6 of the domain model)
  - writes the outbox rows

  It does all of this in the same transaction.
- The rules that need people are checked by the application layer **and** repeated here where a column can express them: four-eyes (`decided_by <> proposed_by`), one appeal, and step-up present.
- **Result (2026-12-10, #62).** Built in Phase 1B: `database/README.md`, "The case state machine". Five refinements:
  - The function is `cases.apply_transition`, granted to nobody. Staff reach it through `cases.staff_transition`; the worker through `cases.system_transition`.
  - The table of transitions is a table, `cases.transition_rules`, which the staff console reads.
  - The trigger also guards `lead_office_id`, the counters and the closure columns.
  - Clocks and outbox rows are not written yet: they arrive with the SLA module and messaging (Lane 2), called from the same function.
  - `cases.resolution_proposals` has the decision columns only. The citizen explanation and corrective action come with the resolution screen.
- **Result (2026-12-11, #236): the proposal's texts.** `cases.resolution_proposals` now has `citizen_explanation`, `explanation_locale`, `corrective_action` and `root_cause_code`, set through `cases.propose_resolution` with T11, and a deferred check refuses a proposal without them at commit (`database/README.md`, "What a resolution proposal says to the citizen"; Q86).

## 7. Search
- **Per-language normalisation**, as a generated column built from `(text, language)`:
  - `am` folds the homophone letters (ሀ/ሐ/ኀ/ኸ → ሀ, ሰ/ሠ → ሰ, አ/ዐ → አ, ጸ/ፀ → ጸ, and their orders)
  - `har`: **no folding** until the translators answer Q19
  - `om`, `en`, `und`: lower-case only

  The folding function is `IMMUTABLE` and versioned; changing it means re-indexing.
- **Indexes:**
  - `tsvector` with the `simple` configuration (ADR-0005) on the normalised text
  - a `pg_trgm` GIN index for partial and misspelt matches
- **What is indexed:**
  - case `description`, free-text answers, messages and internal notes, each in its own index
  - **reference and receipt data are never indexed with case text**
  - identity data is not in these schemas at all
- **Exclusions apply to search:** every search query runs as `gms_staff` under RLS (§5.2), so an excluded person cannot even get a hit count.
- **Embeddings** (`ai.case_embeddings`) support duplicate and routing suggestions. They are read only by the worker role and the staff role under the same RLS.

## 8. The audit chain

```text
audit.events
  id            bigint generated always as identity   -- strict order
  occurred_at   timestamptz
  actor_kind    text   -- citizen | staff | system
  actor_ref     uuid   -- staff_user_id; NULL for citizens (never an identity)
  actor_role    text
  action        text   -- e.g. case.state_changed, evidence.downloaded, auth.login
  case_id       uuid   -- when the event concerns a case (RLS uses it)
  subject       text   -- table:id
  data          jsonb  -- codes, ids, from/to; never citizen text or contact data
  source_ip     inet   -- ONLY for actor_kind = 'staff' (CHECK); never for citizens
  prev_hash     bytea
  hash          bytea  -- SHA-256(prev_hash || canonical_json(row without hash))
```

- **One writer:** the `gms_audit` role, through `audit.append(...)`. That function takes a transaction-level advisory lock, reads the last hash and inserts the new row, so the chain has exactly one order. At about 30,000 cases a year (A17), a single chain is far within capacity.
- **Same transaction** as the change it records (ADR-0001). If the change rolls back, so does its audit event.
- **Anchoring:** a daily job writes the latest hash to `audit.chain_anchors`, and also exports it **outside the database**: a signed file kept with the backups, and a printed or e-mailed digest to the DPO. D17 shows the chain status.
- **Verification:** `audit.verify(from_id, to_id)` recomputes the hashes; it runs nightly and on demand.
- **Partitioning:** by year (range on `occurred_at`). The chain runs across partitions.
- **Login events** are the only place staff IP addresses are kept (ADR-0023). A `CHECK (actor_kind = 'staff' OR source_ip IS NULL)` enforces it.
- **Result (2026-12-10, #56).** As built in Phase 1B (`database/README.md`, "The audit chain"). Three choices refine this section:
  - **A row lock, not an advisory lock.** `audit.append` inserts; a trigger then locks the single row of `audit.chain_head` (`FOR UPDATE`) and sets the id, `prev_hash` and `hash` from it.
    - Ids have no gaps and follow commit order, so a removed row shows as a gap.
    - Under `REPEATABLE READ`, a concurrent append fails with a serialization error instead of reading a stale head.
    - The writer cannot supply the id, the time or either hash.
  - **The canonical form** is the `jsonb` text of the ten fields, with `occurred_at` in UTC to the microsecond. `audit.digest` defines it, and the first row's `prev_hash` is 32 zero bytes. An external verifier of the anchor export can rebuild it.
  - **Staff read rules for rows with no `case_id`:** auditors and the DPO see them all (domain model §7), and every staff member sees their own (their sign-ins).
- **Result (2026-12-10, #76): anchoring and the nightly check.** Built in Phase 1B: `database/README.md`, "The audit anchor". Three refinements:
  - `audit.chain_anchors` keeps the signed `statement` and its `signature` instead of an `anchor_ref`, so the database row and the exported file can be compared byte for byte.
  - The export is a signed JSON file (Ed25519, key `audit-anchor` in the key manager) written where the backups take it. The DPO digest waits for notifications.
  - The daily run verifies only the events since the last anchor and refuses to anchor over a break; the nightly run verifies the whole chain and every anchor.
- **Result (2026-12-10, #80): yearly partitions.** `audit.ensure_partitions` makes each year's partition ahead of time, monthly, keeping two years ahead. `audit.partitioned_through()` reports the cover for the health check (`database/README.md`, "Yearly audit partitions").

## 9. Retention and deletion
- **Retention class.** Every case has a `retention_class`, set when it closes, from `config.retention_policies`. The periods come from the [DPIA](dpia.md) §5 (#14) and LQ-16; Q11's working assumption is 5 years after closure.
- **What a deletion job does,** for each closed case past its period and without a legal hold:
  1. Delete the vault entry and destroy its data key.
     - **Vault contacts** (`identity.vault_contacts`) go earlier: a separate job deletes them **90 days after the last closure** (an appeal or reopening restarts the count), once the reopen period has passed (DPIA §5.1).
  2. **Crypto-shred** the evidence: destroy each `wrapped_dek`, then delete the objects.
  3. Delete messages, notes, answers, translations, embeddings and suggestions.
  4. Replace the case row with a **tombstone**: reference, category, office, month of closure, closure reason and nothing else, or delete it, per the policy's `then`.
  5. Write a `deletion_certificate` and an audit event.
- **Audit events are kept longer** than case content. They hold no citizen text or identity, so they stay useful without being personal data. ⚠ Confirm the period with counsel (LQ-16).
- **Backups:** deleted data stays in encrypted backups until they expire. Backup retention is set no longer than needed, and the DPIA records it.
- **Legal hold** stops every step above for the cases it covers.
- **Result (2026-12-10, #82): legal holds.** Built in Phase 1B: `database/README.md`, "Legal holds". A hold covers one case, one lead office's cases, or all cases. A DPO places it; a DPO or auditor who did not place it lifts it. Both need step-up. Holds are never deleted, and `audit.case_on_hold(case)` is the deletion job's check. The rules are Q47's working assumption.
- **Result (2026-12-10, #84): the deletion job.** Built in Phase 1B for the data that exists so far: `database/README.md`, "Retention and deletion". Three refinements:
  - `then` is `then_do`, and only `anonymise` (the tombstone) is allowed until the tables that point at a case can be deleted with it.
  - Evidence rows stay, without keys or file names, with a `shredded` custody event. The objects are deleted after the keys.
  - The tombstone keeps `closed_at` as it is; the certificate records only the month.

## 10. The no-IP rule, made checkable
1. No table in any schema has a column named like `ip`, `ip_address`, `user_agent`, `remote_addr` or `x_forwarded_for`. The **one exception** is `audit.events.source_ip`, which has its staff-only `CHECK`.
2. There is no framework `sessions` table (§2).
3. `messaging.devices` stores the day it was last seen, not a time, address or agent string.
4. A **schema test** in CI reads `information_schema.columns` and fails on any column that breaks rule 1 (Phase 1B).

## 11. Rules that become tests in Phase 1B
1. **Role "cannot" tests:** for every role in §5.1, each forbidden `SELECT`, `INSERT`, `UPDATE` or `DELETE` fails with a permission error.
   - **Result (2026-12-13, #643).** `tests/Database/RoleMatrixTest.php`:
     - `RMX_GRANTS` lists every table and sequence right of the six runtime roles: 121 for `gms_staff`, 34 for `gms_worker`, one for `gms_audit` (its columns of `audit.events`) and none for `gms_citizen`, `gms_report` or `gms_migrator`. A right given column by column names its columns.
     - A grant added or dropped by a migration fails the first test until the list is changed with it, so each new right is reviewed.
     - The second test runs, as each role, one statement for every column it may not read, insert or update and every table it may not delete from or truncate: more than 500 per role. Each fails with a permission error.
     - A column read and a delete granted in a migration on purpose were caught, and so were reads the test was told to expect refused that the role may make.
     - Function rights are each role's way in, and are checked where each function is tested.
2. **The leak tests run through the app and as raw SQL** under `gms_staff` with `app.staff_id` set to:
   - the reported official
   - their supervisor
   - a declarer
   - a regional role on the exclusion list

   They must return no case rows, child rows, search hits, counts or audit rows for that case.
   - **Result (2026-12-13, #653): raw SQL for all four personas.** Through the app, `tests/Staff/ExclusionLeakTest.php` (#580) covers the reported official and their supervisor on every staff page, and the dashboard counts below k are covered by #592. New in `tests/Database/CaseStateMachineTest.php`: a case is walked to a resolution proposal, through an information request and its answer. Four persons hold roles that see it: the reported official, their supervisor, a declarer and a regional supervisor on the exclusion list. Each first sees the case, its audit rows, messages, request and proposal, and finds it in `cases.search_cases`. Once each is on the exclusion list (with the matching source), none of them sees a row in any table with a case column that `gms_staff` may read, nor a search hit; the officer still does. How each exclusion is derived from parties, the directory and declarations is tested in their own files. Three faults put in on purpose were caught: a manual exclusion ignored, a declaration ignored, and case audit rows shown to any signed-in staff member.
3. **Without `app.staff_id`,** `gms_staff` sees zero case rows.
   - **Result (2026-12-13, #645).** `RowLevelSecurityTest.php` checked `cases.cases` only. New in `tests/Database/CaseStateMachineTest.php`: a case is walked to a resolution proposal, through an information request and its answer. Then every table with a case column that `gms_staff` may read (40) is counted for that case, as `gms_staff`. Signed in as the officer, the case, its audit events, request, messages, clocks and proposal are seen; without `app.staff_id`, no table shows a row. A row policy letting staff read every message, added on purpose, was caught.
4. **State changes:**
   - an `UPDATE cases.cases SET state = …` outside `cases.transition` fails
   - every transition writes exactly one audit event
   - illegal transitions fail
   - **Result (2026-12-13, #645).** "Exactly one audit event" is now tested for every transition T2–T22 with its full data (domain-model.md §1.8, Result for rule 7). An `UPDATE` outside the function and illegal transitions were already tested in `tests/Database/CaseStateMachineTest.php`.
5. **Four-eyes, one appeal and step-up** fail at the database when the application check is bypassed.
   - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/CaseStateMachineTest.php` calls the database functions directly, without the application's checks: "enforces four-eyes and step-up on approval (T12)", "allows one appeal per case" and "keeps the appellate officer outside the lead office, and apart from the approver".
6. **Unseal:** `identity.unseal_read` fails without two valid approvals, on reuse, after expiry and for anyone but the requester.
   - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/VaultUnsealTest.php`: "unseals once, to the requester, after a supervisor and the DPO approve with step-up" (no read before both approvals, none for the supervisor, none a second time), "keeps the requester and any one person from deciding alone", "expires an approval after 24 hours", "checks the approvals again at read time, whatever the status says" and "refuses the read to a requester excluded from the case since the request".
7. **Audit:**
   - `UPDATE` and `DELETE` on `audit.events` fail
   - `audit.verify` detects a changed row
   - a citizen event with a `source_ip` fails
   - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/AuditChainTest.php`: "refuses updates, deletes and truncation even to the owner"; "finds a changed row", and the tests after it for a recomputed hash, removed rows and a moved chain head; and "refuses an IP address on a citizen or system event, at the database too".
8. **No-IP schema test** (§10).
   - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/NoIpColumnsTest.php` reads `information_schema.columns` for every GMS schema and fails on any column named like an address or agent, but `audit.events.source_ip`.
9. **Citizen functions:**
   - `case_view` never returns internal notes or other filers' messages
   - a `proof` for case A does not open case B
   - an expired `proof` fails
   - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/InternalNotesTest.php`, "keeps notes from every role but the case staff, and from the citizen functions": no function in the `citizen` schema reads `internal_notes`. `tests/Database/MessagingThreadsTest.php`: "needs the proof of this very case" and "keeps each case its own thread, also after a merge". `tests/Database/ReceiptCredentialTest.php`: "opens only the case a proof was made for (data-model §11 rule 9)" and "refuses an expired proof".
10. **Translation tables:**
    - `approved_by = translated_by` fails
    - a `machine` translation of `har` source text fails
    - **Result (2026-12-13, #659): the tests already on `main`.** The "same person" rule: `tests/Database/ReferenceTranslationTest.php` ("never lets a reviewer approve their own string …"), `tests/Database/UiTranslationTest.php` ("never lets a reviewer approve their own string") and `tests/Database/GlossaryTest.php`. The `har` rule: `cases.case_text_translations.method` takes only `human` in the MVP (A19), and `tests/Database/CaseTranslationsTest.php`, "keeps requests and translations whole in the tables themselves", has a `machine` row refused; `ai.suggestions` refuses a `har` translation or transcription (`tests/Database/AiSuggestionsTest.php`).
11. **Retention:** after the deletion job, no row in any schema refers to the case except the tombstone, the certificate and audit events, and the evidence objects are gone.
    - **Result (2026-12-13, #621): staff-written texts.** `tests/Database/RetentionLeavesNoTextTest.php` lists every free-text column of a table about a case from the catalog, writes a marked text into each, runs the deletion job and finds none of them in any table. It found nine that survived: a link's reasons, a removed party's reason, a conflict declaration's reasons, a duplicate suspicion's reasons, a letter's reissue reason, and an AI suggestion's output. They are now cleared at the tombstone (`database/README.md`, "Texts cleared at the tombstone"). Rows that only name the case (links, parties, declarations) are kept, without their texts.
12. **SLA (from the SLA design §9):**
    - an extension with no interim reply fails at the database
    - an extension beyond `extension_max_count` fails unless it is `l3`
    - a holiday confirmed by the person who entered it fails
    - a shutdown start more than 72 hours before its declaration fails
    - `met_original` does not change after an extension
    - **Result (2026-12-13, #659): the tests already on `main`.** `tests/Database/SlaExtensionsTest.php`: "cannot extend without an interim reply", "refuses an extension beyond the maximum without L3 at the database" and "keeps “met the original deadline” false after an extension". `tests/Database/SlaCalendarTest.php`: holidays "are never confirmed by the person who entered them, by the function or by a direct write", and shutdowns "refuse a start more than 72 hours back or in the future, and a missing step-up".
13. **Contact path:**
    - `identity.notification_contact` fails for an outbox row that is not `sending`, or that points to another contact
    - every successful call writes `contact.resolved`
    - `gms_worker` cannot select `vault_entries` or `vault_contacts`
    - **Result (2026-12-13, #649).** `tests/Database/NoticeSenderTest.php` already tested a row that is not `sending`, the `contact.resolved` event without the value, and a channel the case has no contact for; `VaultUnsealTest.php` tests that `gms_worker` cannot read `vault_contacts`. New: three cases with an sms and an email contact each, all different; each of the six claimed notices gets exactly its own case's contact on its own channel, and each read is audited on its own case. Reading by channel alone, or by case alone, was put in on purpose and caught.
14. **Discreet switch (threat model §6.9):**
    - after `citizen.set_notice_preferences` turns discreet mode on, no `queued` non-discreet row remains for the affected cases, and each such row is `cancelled`, not deleted
    - a row claimed as non-discreet before the switch fails at `identity.notification_contact` after it
    - **Result (2026-12-13, #647).** Both parts were tested with the choices written straight into `messaging.notice_preferences` (`tests/Database/NoticeSenderTest.php`), or through `citizen.set_notice_preferences` with one queued notice (`NotificationOutboxTest.php`, `NoticeChoicesApiTest.php`). New in `NoticeSenderTest.php`: the citizen goes discreet through `citizen.set_notice_preferences` with the case's proof. Every queued generic notice on the case is then `cancelled`, on both channels and including one not yet due; a queued discreet notice and another case's notice stay `queued`; no row is deleted; and a generic notice claimed before the switch is refused at `identity.notification_contact`, with no `contact.resolved` event. Four faults put in on purpose were caught: cancelling only by channel, sparing notices not yet due, cancelling other cases' notices, and dropping the check in `identity.notification_contact`.

## 12. Hand-offs and open points
- **#13 threat model:**
  - the key manager choice and key rotation (§4)
  - the `proof` key (§5.3)
  - the anchoring channel (§8)
  - RLS performance and the nightly exclusion re-check (§5.2)
  - LEG-39 for the unseal approvers
- **#14 DPIA:**
  - retention periods per class (§9)
  - the Fayda claims kept in `citizen_accounts` (only the pairwise `sub`, encrypted)
  - disaggregation fields in `analytics.case_facts`
  - backup retention
- **#10 architecture:** which process holds which database role and which keys (§4, §5.1).
- **#16 staff console map (Lane 2):** each Filament resource maps to one schema's tables and runs as `gms_staff`. `identity` is never a Filament resource; only the unseal page calls its functions.
- **#17 SLA (Lane 2):** fills the columns of `sla.sla_policy_versions` (§3.3). Its rules for extensions, shutdowns and holidays are in §3.3 and §11 test 12.
- **#18 Notifications (Lane 2):** the notice tag (§3.1), the outbox (§3.4) and the contact path (§4, §5.4).
- **#19 i18n (Lane 2):** §1 (locale domain), §3.6 (`reference_translations`, `ui_translations`), §3.1 (`case_text_translations`), §7 (per-language normalisation). This is the proposal in my review of #27.
- **Open:** Q19 (Harari letter folding), Q35 (exclusion depth), LQ-16 (retention periods).

## 13. Citizen accounts with a password (issue #1118; ADR-0046)

Added 2026-12-24. `identity.citizen_accounts` (§3) gains, by migration `2026_12_10_020100_add_account_passwords.php`:

| Column | Holds | Protection |
|---|---|---|
| `password_hash`, `password_salt` | The SHA-256 of the password's verifier and its 16-byte salt. Both or neither. No date of the password is kept, so no rule can expire it (ASVS V6.2.10) | The verifier is Argon2id keyed with `blind-index`; it is never stored (threat model §14, TM-14.2) |
| `wrong_tries`, `paused_until` | Wrong passwords since the last right one; the end of a 15-minute pause | — |
| `phone_verified_at` | When an SMS code proved the number; empty for an account made with a password until then. Back-filled from `verified_at` for accounts made by a code | — |
| `email_lookup` | The address's blind index (`email:` and the address in lower case) | HMAC under `blind-index` |
| `email_enc` | The address, for the account page | P2 (§5) |
| `email_dek`, `email_sealed` | The address, for the sender | Sealed with `contact-kek` |
| `email_verified_at` | When a code sent to the address confirmed it (part 2 of #1118) | — |

- **One confirmed address, one account:** a unique index on `email_lookup` where `email_verified_at` is set. An unconfirmed address reserves nothing.
- **`verified_at`** keeps its old meaning for Fayda accounts. For a phone account the proof of the number is now `phone_verified_at`.
- **Retention** is the account's (§9): nothing new is kept longer. A take-back (ADR-0046) removes the password, the name and the address at once.
- **No role reads these columns.** The citizen site reaches them only through `citizen.register_account`, `citizen.password_salt` and `citizen.sign_in_password`.

## 14. Mails of a citizen account (issue #1127; ADR-0046)

Added 2026-12-25. New table `identity.account_mails`, by migration `2026_12_10_020200_create_account_mails.php`:

| Column | Holds | Protection |
|---|---|---|
| `account_id`, `purpose`, `locale` | The account, and whether the mail confirms its address, resets its password or says the password changed | — |
| `email_lookup` | The blind index of the address the mail was asked for. The address itself is not copied here | HMAC under `blind-index` |
| `code_hash` | The keyed hash of the 6-digit code, bound to the mail; empty for the notice | HMAC under `blind-index` (`mail:`) |
| `wrapped_dek`, `code_enc` | The code, for the sender; wiped once sent, used, tried 5 times or 15 minutes old | Sealed with `contact-kek` |
| `requested_at`, `claimed_at`, `sent_at`, `given_up_at`, `wrong_tries`, `used_at` | The mail's life | — |

- **Retention:** 2 days, for the limits; then `gms:otp-tidy` deletes the row.
- **No role reads the table.** The citizen site and the sender reach it only through the functions in `database/README.md`.

## 15. Changes to a citizen account while signed in (issue #1139; ADR-0046)

Added 2026-12-25. No new table and no new column. Migration `2026_12_10_020300_add_account_changes.php` adds the functions by which the signed-in holder changes what §13 holds:

- **The password:** `citizen.change_password` replaces `password_hash` and `password_salt` after the current password was right, and clears `wrong_tries` and `paused_until`. The old verifier is not kept; there is no password history.
- **The address:** `citizen.set_account_email` replaces `email_lookup`, `email_enc`, `email_dek` and `email_sealed` together and empties `email_verified_at`, or empties all five. The address the account had before is not kept anywhere.
- **Index** `account_mails_account_idx` on `identity.account_mails (account_id, requested_at)`: the codes one account asked for in a day, for the limit on new addresses.
- **Retention** is unchanged (§9, §14).
