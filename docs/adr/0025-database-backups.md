# ADR-0025: Database backups on the database host: pgBackRest for recovery, age-encrypted dumps for the offline copy

- **Status:** Proposed (2026-12-10). Needs obssa's acceptance; Lane 1 reviews it against the threat model (port list part 5 is 🔒).
- **Date:** 2026-12-10
- **Deciders:** Obssa
- **Related:** ADR-0003, ADR-0013, ADR-0015, ADR-0019; architecture.md §7 (the `backup` key) and §9.1; DPIA §5.2; hosting annex §5 (RPO ≤ 15 minutes, RTO ≤ 4 hours, a restore test each quarter); port list part 5; Q15b, Q40

## Context
Port list part 5 planned to port the portals' backups:
- `spatie/laravel-backup`: a nightly zip of a database dump and the uploads, encrypted with a password
- `RestoreDatabase` (MySQL only, to be rewritten for PostgreSQL)
- a restore drill that runs inside the application

Porting it showed that it does not fit what the design already requires:
- **The key.** Architecture §7 and DPIA §5.2 say backups are encrypted with the `backup` key before they leave the database host, and the private key is **offline**, in two sealed copies held by different people (Q40). The portals' zip password is symmetric and sits in the application's environment. A compromised application server could read every backup.
- **The recovery point.** The hosting annex sets RPO ≤ 15 minutes. A nightly dump loses up to a day. The DR streaming replica covers losing the primary site, but not a mistake or corruption that replicates to the DR site in seconds. Only point-in-time recovery from archived WAL covers that.
- **Who holds what.** A dump of the whole database, with roles and row-level security, needs the owner role. The GMS application roles (`gms_citizen`, `gms_staff`, `gms_worker`) cannot and must not read everything (ADR-0003, D1–D5). A backup run from the application would need credentials no application host should hold.
- **The files.** Evidence lives in the object store (ADR-0006), encrypted by the application, and is replicated to DR by the store. It is not on the application servers to be zipped.

## Options considered
| Criterion (weight) | A. On the database host: pgBackRest (full, differential, continuous WAL archive) to a repository at DR, plus a nightly `pg_dump` encrypted with `age` to the custodians' public keys for the offline copy | B. Port the portals' `spatie/laravel-backup` and restore drill (nightly zip, password-encrypted, run by the application) | C. On the database host: only the nightly `age`-encrypted `pg_dump`, kept at DR and offline |
|---|---|---|---|
| C1 Fit (20) | 5 — point-in-time recovery meets the 15-minute RPO; dumps give a portable offline copy | 2 — nightly only; MySQL-shaped restore to rewrite | 3 — nightly only; RPO a day for logical damage |
| C2 Security (15) | 4 — the offline copy needs a custodian's key; the DR repository's own cipher key is held in OpenBao at DR, never on an application host | 2 — the password and an all-reading database login on application hosts | 5 — nothing on any server can read the backups |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 — UTF-8 data copied byte for byte | 4 | 4 |
| C5 Low bandwidth (10) | 4 — differential backups and compressed WAL to DR | 2 — a full zip every night | 3 — a full dump every night |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 3 | 4 | 4 |
| C8 Team strength (15) | 3 — new tooling to learn and rehearse | 5 — already run on the portals | 4 |
| **Score /100** | **81** | **67** | **79** |

## Decision
We will take database backups **on the database host**, not from the application:
- **Recovery:** pgBackRest on the primary.
  - A full backup weekly and a differential daily, with WAL archived continuously, to a repository at the DR site.
  - The repository uses pgBackRest's own encryption. Its key is held in OpenBao at DR and is never on an application host.
- **Offline copy:**
  - Every night, `pg_dump --format=custom` piped through `age` with **two recipients**: the public keys of the two backup-key custodians (Q40). Either custodian's private key restores it; neither key is on any server.
  - The file is kept at DR and copied to the offline store in Harar (Q15b).
- **Retention** follows DPIA §5.2:
  - daily copies for 35 days
  - monthly copies for 6 months
  - WAL for as long as the oldest full backup it serves
- **Restore tests:**
  - Each month, pgBackRest restores into a scratch cluster at DR, and a script checks the result: the migrations table, the audit chain verified with `gms:audit-verify`, and row counts.
  - Each quarter, a custodian restores an offline copy on an isolated drill host (hosting annex §5). The result is recorded.
- **What stays in the application:**
  - a health check that reads `pg_stat_archiver`, so a stopped WAL archive shows on the health page within minutes
  - nothing else; there is no backup or restore command in the application
- **Port list part 5:** the backup rows (`BackupArchive`, `config/backup.php`, `BackupBeforeMigrateCommand`, `RestoreDatabase`, `RestoreDrill`, `BackupsTest`) are **not ported**.
  - Deploys take a pgBackRest backup before migrating, in the deploy scripts (port list part 8).
  - Staging keeps its weekly snapshot (hosting annex §11).

This refines architecture §9.1 ("encrypted with the `backup` age key on the database host"). The offline copy is `age`-encrypted as written. The recovery repository at DR uses pgBackRest's cipher, because point-in-time recovery must be restorable without waiting for a custodian.

## Consequences
- **Positive:**
  - The 15-minute RPO holds for logical damage too, not only for losing the primary.
  - A compromised application host can read no backup.
  - A compromised database host can read only the DR repository, through the OpenBao key at DR, not the offline copies.
  - The application has no all-reading database login.
- **Negative / risks (and mitigation):**
  - **New tooling.** Mitigation: rehearse on staging, write a runbook, and run the monthly automated restore.
  - **The offline copy cannot be checked by a machine without a custodian.** Mitigation: the quarterly drill is a calendar item with a recorded result, and the monthly pgBackRest restore checks the same data.
  - **Losing both custodian keys loses the offline copies.** Mitigation: two custodians in different chains of command, sealed copies (Q40), and the DR repository.
- **Follow-ups:**
  - The application's archiving health check (port list part 5, issue #104).
  - The database host set-up: pgBackRest configuration, the `age` dump job, the retention timers and the restore scripts. These come with the deploy scripts and staging (port list part 8; work plan step 4).
  - Q40: the two custodians and their public keys.
  - Q15b: the Harar offline store.

## Sources
- age README: multiple recipients (`-r` may be repeated), recipient public keys and SSH keys. https://github.com/FiloSottile/age (README, read 2026-12-10).
- spatie/laravel-backup installation and setup: archive encryption with `BACKUP_ARCHIVE_PASSWORD`. https://github.com/spatie/laravel-backup/blob/main/docs/installation-and-setup.md (read 2026-12-10).
- pgBackRest user guide: full, differential and incremental backups, WAL archiving and repository encryption. https://pgbackrest.org/user-guide.html. Not re-read for this ADR: the host was not reachable from the session that wrote it. Check the encryption options before the set-up.
- PostgreSQL 18 manual, "Continuous Archiving and Point-in-Time Recovery (PITR)" and the `pg_stat_archiver` view. https://www.postgresql.org/docs/18/continuous-archiving.html. Not re-read for this ADR, for the same reason.
- harari-pp-portal `app/Domain/Health/Backups/*`, `config/backup.php` @ `6af9413b` (port list part 5).
