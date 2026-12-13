# Phase 1B: Backend, API and both sites' foundations (Gate 1B)

**Status:** in progress, **not ready for Gate 1B**. Steps 1–3, 5 and 6 of the [work plan](../00-work-plan.md) ("Phase 1B order of work") are done. Step 4, staging live, waits for a server (Q30). This page is the gate summary as it stands on 2026-12-13. It is updated by appending, and it becomes the summary `obssa` reads to approve the gate.

Phase 1B was planned in two lanes ([`00-collaboration.md`](../00-collaboration.md)). `Obssah` has been away since 2026-12-09, so `obssa` holds both lanes and the approvals.

## 1. The work plan's steps

| Step | What | State | Where it is |
|---|---|---|---|
| 1 | Clean Laravel 13 skeleton, the `GMS_SITE` switch, backend CI | ✅ Done | #44; ADR-0020; `.github/workflows/ci.yml` (Pint, Larastan level 8, Pest, `composer audit`, architecture tests) |
| 2 | Database roles and RLS, with the "cannot" tests | ✅ Done | #45; ADR-0003; [`data-model.md`](../02-design/data-model.md) §5 |
| 3.1 | Port: security headers | ✅ Done | #46 |
| 3.2 | Port: locale handling and the fallback translator | ✅ Done | #88 |
| 3.3 | Port: Ethiopian calendar | ✅ Done | #90 |
| 3.4 | Port: translation tooling, human translators only | ✅ Done | #92, #94, #96, #98, #100 |
| 3.5 | Port: health checks and backups | ✅ Done; backups are ADR-0025, still Proposed | #102, #104 |
| 3.6 | Port: Filament panels with required MFA | ⏳ Open in #47: TOTP, step-up, lockout and session limits are done. Hardware keys for the most privileged staff wait for Q38 and ADR-0029 (Proposed). | #47; ADR-0023; ADR-0029 |
| 3.7 | Port: Fayda eSignet client | ✅ Done | #48, #386, #388 |
| 3.8 | Port: deploy scripts | ✅ Done: smoke test, release, pre-release and rollback, and the staging workflow, which waits for the server. The server's own files (PHP-FPM, nginx, systemd) are in `scripts/deploy/server/` | #114, #607, #609, #615; [`scripts/deploy/README.md`](../../scripts/deploy/README.md) |
| 4 | **Staging live** (ADR-0024) | ⛔ **Blocked:** no server yet. Location and who pays are Q30. | [`hosting-annex.md`](../02-design/hosting-annex.md) §11 |
| 5 | API contracts: OpenAPI 3.1 and AsyncAPI | ✅ Done | #106, #404; [`api/`](../02-design/api/README.md) |
| 6 | GMS features, module by module, each with its leak tests | ✅ Done for the MVP modules: intake and receipt, cases and workflow, SLA, messaging, evidence, directory, audit, identity, analytics, letters, data protection, configuration. The staff and admin panels cover every screen of the staff console map. | [`staff-console-map.md`](../02-design/staff-console-map.md) §8 |

## 2. What Phase 1B built, in brief
Figures from `main` at `584ccfe` (CI run 49091466725):
- **Tests:** 3,668 tests with 41,048 assertions, on PostgreSQL in CI. Line coverage: `app/Actions` 99.0%, `app/Domain` 98.7%, `app/Audit` 95.3% (the gate is 90%).
- **Database:** 151 migrations. Every sensitive table has row-level security, forced. Each site and process connects with its own role, and only `gms_migrator` changes the schema, during a release.
- **Code:** 223 action classes, 28 console commands for timed work, and 44 Filament pages across the `staff` and `admin` panels.
- **Staff console rules (§8 of the staff console map):** all eleven rules are tests. Among them: every page has an access rule, a person excluded from a case sees nothing of it on any screen, every step-up is spent by the database, transitions run only from their allowed states, and the staff site changes nothing except through actions.
- **Mutation checks:** the tests for these rules, and for the deploy scripts, were checked by putting small faults into the code on purpose and seeing the tests fail. Each pull request records how many were caught.

## 3. What stands between here and Gate 1B
1. **A staging server** (Q30): with it, work plan step 4 is a set-up and a first deploy. The scripts, the workflow and the smoke test are ready.
2. **The client's walk-through on staging**, with synthetic data only (ADR-0024).
3. **#47:** Q38 answered, and ADR-0029 accepted or rejected. If rejected, DEV-2 stays a recorded deviation (threat-model.md §6.2) and #47 closes without hardware keys.
4. **The tags** `gate-0`, `gate-1a` and later `gate-1b`, pushed from a computer: cloud sessions cannot push tags.

## 4. Decisions waiting for `obssa`
Work does not wait for these. Each runs on its working assumption.

| Decision | Topic | State |
|---|---|---|
| [ADR-0025](../adr/0025-database-backups.md) | Database backups: pgBackRest for recovery, age-encrypted dumps offline | Proposed |
| [ADR-0026](../adr/0026-letter-pdf.md) | Letter PDFs: dompdf with embedded Noto fonts; QR codes | Proposed |
| [ADR-0027](../adr/0027-desk-receipt-sms.md) | A desk filing's receipt reaches the citizen by SMS only | Proposed |
| [ADR-0028](../adr/0028-staff-upload-temporary-files.md) | Files staff upload wait briefly in a Livewire temporary file | Proposed |
| [ADR-0029](../adr/0029-staff-security-keys.md) | Hardware security keys for the privileged staff roles | Proposed |

## 5. Decisions waiting for the client
Each has a working assumption in [`00-open-questions.md`](../00-open-questions.md); 129 questions are open on `main`. Those that most affect go-live:

| Question | Topic |
|---|---|
| Q30 | Where staging runs, and who pays |
| Q38, Q182 | Hardware keys: whether to buy them, for which roles, which model |
| Q40 | The key custodians and the backup-key holders |
| Q174 | How a desk filing's receipt reaches the citizen, and what a citizen without a phone gets |
| Q181 | Whether an office head may see a dashboard count above k that includes a case they are excluded from |
| DPIA §9 | Prior consultation with the regulator before launch. ⚠ needs legal confirmation |

## 6. Since the first version of this page (2026-12-13, later)
- **Tests from the design's own lists, now merged:**
  - architecture.md §11 test 7, the application's part: no client address or user agent is left in any table, log or cache after a citizen's visit (#617).
  - architecture.md §11 test 8: with every AI switch off, the full path from filing to closure passes, with no outgoing request (#619).
- **Data-model §11 test 11 (retention) found a gap,** fixed in #622, open: nine staff-written texts survived the deletion job (link, party, conflict and duplicate reasons, a letter's reissue reason, an AI suggestion's output). They are now cleared at the tombstone, and a catalog-driven test keeps any new free-text column from being missed.
- **Q174's follow-up:** [ADR-0030](../adr/0030-desk-paired-display.md) (Proposed, #624) shows a desk filing's receipt on a citizen display paired with the desk, sealed to a key only that display holds. It is for citizens with no phone and for discreet cases. Part a, the database and the seal, is #625. Q184 asks the client about the devices.
- **Decisions waiting for `obssa`:** add ADR-0030 to the table in §4.
- **Questions open on `main`:** 130, with Q184.
