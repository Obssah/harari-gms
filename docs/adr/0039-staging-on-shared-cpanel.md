# ADR-0039: Staging runs on the portals' shared cPanel account, with the account's own PostgreSQL 18 and Valkey, until a staging VM is paid for

- **Status:** Accepted (obssa, 2026-12-23). It supersedes the **location** in ADR-0024's decision ("one small dedicated staging server"); the rest of ADR-0024 stands: synthetic data only, basic auth, the deploy after a green CI with release folders, the smoke test and the rollback, staging secrets never reused. Basic auth superseded by [ADR-0040](0040-staging-open-without-basic-auth.md) (2026-12-24).
- **Date:** 2026-12-23
- **Deciders:** Obssa
- **Related:** ADR-0003, ADR-0004, ADR-0011, ADR-0013, ADR-0018, ADR-0020, ADR-0024; Q30; data-model.md §5.1, §10; threat model TM-1.1, TM-10.2; scripts/deploy/cpanel

## Context
- **Q30 is still open:** no staging VM has been bought, in Ethiopia or abroad, so nothing has run outside CI. `deploy-staging.yml` waits for `STAGING_HOST`.
- **Obssa asked on 2026-12-23 to host staging on the shared cPanel account** that already runs the Harari portals' staging sites. It costs nothing more and is there today.
- **What the account gives** (checked over SSH on 2026-12-23):
  - CloudLinux with LiteSpeed; PHP 8.4 (`alt-php84`) with `pgsql`, `sodium`, `intl` and, once switched on for the account, `redis`; 2 GB of memory and 100 processes for the whole account; cron;
  - the host's PostgreSQL is **13**, and cPanel prefixes every database user with the account name. The merged migrations need PostgreSQL 15 or later (`NULLS NOT DISTINCT`), `roles.sql` needs 16 or later (`GRANT … WITH INHERIT FALSE, SET TRUE`), and about 580 grants name the roles `gms_staff`, `gms_citizen` and the others. So the host's PostgreSQL cannot be used without rewriting merged migrations, which the project never does;
  - no Valkey, no ClamAV, no systemd;
  - a background process kept alive by a cron watchdog works there (the KoloBid bot did, until it was stopped on 2026-12-04 at the owner's request).
- **What ADR-0024 ruled out in option B** ("no PostgreSQL 18, Valkey, workers or ClamAV") is mostly solvable inside the account, except ClamAV and the web server, which is the host's.

## Options considered
| Criterion (weight) | A. A small dedicated VM, as ADR-0024 decided (Q30 still to answer) | B. The shared cPanel account, with its own PostgreSQL 18 and Valkey on Unix sockets, cron for the workers, and PHP stripping citizen addresses | C. No staging until a VM exists; local Docker only |
|---|---|---|---|
| C1 Fit (20) | 5 — the production layout, scaled down | 3 — the same database, roles, RLS and queues; no ClamAV, so evidence stays in quarantine; cron instead of services; the host's web server | 2 — nothing for the client to try at gates |
| C2 Security (15) | 4 — own server, firewall, no real data | 2 — a shared host whose web server logs addresses, user agents and paths for every site; synthetic data only | 5 |
| C3 LTS (10) | 4 | 3 — the host chooses its OS and web server upgrades | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 3 — may be outside Ethiopia | 3 — the host is not known to be in Ethiopia; allowed only because it holds synthetic data | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 | 5 — the portals' staging runs on this account today | 4 |
| **Score /100** | **85** | **69** | **77** |

B scores below A and C. Obssa chose it because A needs money and a decision that the client has not given (Q30), and C leaves nothing to try. B is a stopgap: A is still the target.

## Decision
Staging runs on the shared cPanel account until a staging VM exists. The layout follows `scripts/deploy/README.md` under `~/gms`, and `scripts/deploy/cpanel/README.md` describes what differs:

- **Database and Valkey:** the account's own PostgreSQL 18 and Valkey, installed from conda-forge into `~/gms-stack`. They listen on Unix sockets only, in a folder that only the account can open, and a cron watchdog (`stack.sh ensure`) starts them. `roles.sql` and the migrations run unchanged.
- **Sites:** two subdomains, citizen and staff. Each document root holds a two-line `index.php` that requires `scripts/deploy/cpanel/front.php` from the live release. `front.php` gives the site its own cached config, and **removes the address, user agent and forwarded addresses before Laravel starts on the citizen site**, as nginx does on a VM. The `.htaccess` block does the rest of what the nginx files do (`after-switch.sh`, run as `GMS_RELOAD_CMD`).
- **Processes:** cron runs the worker, the sender, the scheduler and the upload sweep through `run.sh`, each with its own cached config, one copy at a time (`gms.cron`). It is installed only through the account's `crontab-sync`, which changes no other site's line.
- **Adapters:** `APP_ENV=staging`, so the local key manager and the filesystem evidence store run there, as in development; OpenBao and the object store come with production (ADR-0006, ADR-0013). No `GMS_CLAMD`, so every evidence item stays in quarantine (ADR-0011 fails closed).
- **DNS:** the two names are DNS-only records. No traffic passes through Cloudflare's proxy (ADR-0024: "nothing in front of it from Cloudflare"). The zone's DNS is still served by Cloudflare. ⚠ That is the zone's existing provider; production uses its own names (Q22).
- **Data:** synthetic only, and basic auth on both sites, as ADR-0024 says.

## Consequences
- **Positive:**
  - The deploy, the rollback, the migrations under the real roles and the smoke test run on a real server for the first time.
  - The client can try the system now, at no extra cost.
- **Negative:**
  - **The host's web server logs every request**, with the address, user agent and path, as for every site on the account, and the account cannot turn that off. That breaks "no address or user agent for citizens" for staging visitors. Mitigation: synthetic data only; the only visitors are testers behind basic auth; the application itself never sees a citizen address; production has its own edge (architecture.md §6).
  - **No ClamAV:** uploaded evidence is never released from quarantine on staging, so staff cannot open it there.
  - **No rate limit by address in front of the citizen site**, which nginx does on a VM. The application's own limits stay.
  - **Shared limits:** 2 GB and 100 processes for every site on the account. PostgreSQL is set to 128 MB of shared buffers and 40 connections, and Valkey to 96 MB.
  - **Valkey 9.2, not 8:** conda-forge has no Valkey 8 build. The commands the GMS uses are the same.
  - Staging rehearses production less well than a VM: no PHP-FPM pools, no systemd units, no nginx.
- **Follow-ups:**
  - Q30 stays open for the VM: where, and who pays. When it is answered, staging moves there and this ADR is superseded.
  - The two DNS-only records, the GitHub `staging` environment's variables and secrets, and the first administrator (ADR-0032) are set up by people; `scripts/deploy/cpanel/README.md` lists them.

## Sources
- The account, read over SSH on 2026-12-23: `/opt/alt/php84`, `psql --version` (13.23), `uapi ResourceUsage get_usages`, `~/bin/crontab-sync`.
- [conda-forge: postgresql, valkey-server, ffmpeg, qpdf](https://conda-forge.org/) — accessed 2026-12-23
- [PostgreSQL 18: CREATE INDEX, NULLS NOT DISTINCT](https://www.postgresql.org/docs/18/sql-createindex.html) — accessed 2026-12-23
