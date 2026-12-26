# Deploy scripts

Port list part 8; ADR-0018 (CI/CD), ADR-0024 (staging).

| Script | What it does | Status |
|---|---|---|
| `smoke.sh` | Checks a deployed site after a release. It only reads: it never files a case or signs in. | Ported from the ITA portal |
| `release.sh`, `pre-release.sh`, `rollback.sh` | Release folders, an atomic symlink switch, migrations after a database snapshot, the smoke test, and a rollback of the code if it fails | To be rewritten with the staging server (work plan step 4) |
| `pre-release.sh`, `release.sh`, `rollback.sh`, `lib.sh` | Rewritten (#607): see "Releases" below. The deploy workflow that calls them comes with the staging server | Written and tested; not yet run on a server |
| `.github/workflows/deploy-staging.yml` | Runs the scripts after CI is green on `main` (#609) | Waits for the server: does nothing until `STAGING_HOST` is set |
| `server/` | The staging server's own files: PHP-FPM pools, nginx sites, systemd units and the deploy account's sudo rule (#615): see "The server's own files" below | Written, checked with nginx 1.24, PHP-FPM 8.3 and systemd-analyze; not yet on a server |
| `cpanel/` | Staging on the portals' shared cPanel account until a staging VM exists (ADR-0039): the account's own PostgreSQL 18 and Valkey, each site's document root, and cron in place of the systemd units. See [`cpanel/README.md`](cpanel/README.md) | Written and tested; set up on the account 2026-12-23 |

## `smoke.sh`

```bash
scripts/deploy/smoke.sh https://gms.staging.example https://staff.gms.staging.example
```

- **Arguments:**
  1. the citizen site's URL
  2. the staff site's URL, or `-` where the runner is outside the staff network (architecture.md §6)
  3. `yes` (default) to require `X-Robots-Tag: noindex`, as on staging; `no` for production
- **`SESSION_COOKIE`:** set it when the session cookie's name does not end in `-session`.
- **`SESSION_SECURE_COOKIE`:** leave it unset. Cookies are Secure wherever `APP_ENV` is not `local` or `testing` (issue #1053), and the smoke test fails a cookie without Secure. Set it to `false` only on a server that has no HTTPS, which the GMS never runs on.

### What it checks

**Citizen site:**
- `/up`, retried for a minute while the release settles
- `/` sends a visitor to their browser's language, and that answer is never cached
- `/har`, `/om`, `/am` and `/en`:
  - each is marked with its language and has `hreflang` links
  - no raw translation keys appear
  - only the language, session and CSRF cookies are set: no cookie carries an address or a user agent (data-model.md §10)
- a strict CSP with a nonce and no `unsafe-*`, plus `X-Frame-Options` and `nosniff`
- `noindex` on staging
- 404 for an unknown page
- the staff panel is not on this host

**Citizen API:**
- `/api/v1/geography` answers JSON in the language asked for, with no cookie
- `/api/v1/i18n/am` gives an ETag and answers 304 to it
- a case without a proof answers 404 and is never cached

**Staff site, when it is given:**
- `/up`
- `/login` renders Livewire, is never cached, and has a nonce CSP
- citizen pages and the citizen API are not on this host

**Tested by:** run by hand against both sites served locally. Each wrong host fails it. `tests/Unit/DeployScriptsTest.php` checks the syntax, and that the script only reads.

## Releases

Rewritten for the GMS from the idea of the ITA portal's scripts, not their code (port-list.md part 8). The portal synced into one cPanel folder; the GMS keeps one folder per release, as ADR-0024 decides.

### The server layout
Under `GMS_DEPLOY_BASE` (default `/srv/gms`), owned by the deploy account. PHP-FPM, the workers, the sender and the scheduler run as that account.

| Path | What |
|---|---|
| `releases/<UTC time>-<commit>/` | One built release, e.g. `20261213T120000Z-584ccfe`. Never changed once live. |
| `shared/storage/` | The `storage/` of every release links here, including the Livewire temporary files (ADR-0028). |
| `shared/env/<process>.env` | One file per process: `citizen`, `staff`, `worker`, `sender`, `scheduler`. Each holds that process's own settings, such as its database role (data-model.md §5.1). Mode 600 or 400, never a link. |
| `shared/env/migrator.env` | The `gms_migrator` role's settings, used only by `release.sh` (data-model.md §5.1). |
| `shared/env/deploy.env` | The scripts' own settings (below). |
| `current` | A link to the live release. |
| `previous-release` | The name of the release that ran before `current`. |
| `failed-release` | Written by `rollback.sh`: the release it left. |

A release holds no `.env` file; `release.sh` refuses one. Each process runs with `APP_CONFIG_CACHE=bootstrap/cache/config-<process>.php`; the sites also with `APP_ROUTES_CACHE=bootstrap/cache/routes-<process>.php`. Its PHP-FPM pool or service unit sets these, and Laravel then reads that cache, not any env file.

`deploy.env` holds:
- **`GMS_BACKUP_CMD`** (required): backs up the database before migrations, for example a `pg_dump` or a pgBackRest backup (ADR-0025). If it fails, nothing is migrated.
- **`GMS_RELOAD_CMD`**: reloads PHP-FPM after the switch, for example `sudo systemctl reload php8.4-fpm`.
- **`GMS_PROCESSES`**: the processes this server runs. Default: all five, as on staging.
- **`GMS_KEEP_RELEASES`**: how many releases to keep, at least 2. Default 5.

The scripts read env files as `KEY=value` lines. They never run them as shell code.

### One release
The runner builds the release (`composer install --no-dev`, writes the commit to `REVISION`) and then runs:

```bash
ssh deploy@staging GMS_DEPLOY_BASE=/srv/gms bash -s -- 20261213T120000Z-584ccfe < scripts/deploy/pre-release.sh
```

```bash
rsync -a --exclude=.env --exclude=storage ./ deploy@staging:/srv/gms/releases/20261213T120000Z-584ccfe/
```

```bash
ssh deploy@staging GMS_DEPLOY_BASE=/srv/gms /srv/gms/releases/20261213T120000Z-584ccfe/scripts/deploy/release.sh 20261213T120000Z-584ccfe
```

```bash
scripts/deploy/smoke.sh https://gms.staging.example https://staff.gms.staging.example
```

If the smoke test fails:

```bash
ssh deploy@staging GMS_DEPLOY_BASE=/srv/gms /srv/gms/current/scripts/deploy/rollback.sh
```

- **`pre-release.sh`** checks that the server is set up and has room (`GMS_MIN_FREE_MB`, default 2048), and makes the empty release folder. It refuses a folder that already exists.
- **`release.sh`**, stopping at the first failure:
  1. checks the release and every env file
  2. links `storage/` to `shared/storage`
  3. caches each process's config, and the two sites' routes, each with its own env file
  4. backs up the database (`GMS_BACKUP_CMD`)
  5. migrates as `gms_migrator`, with no cached config
  6. switches `current` in one rename and records the release before
  7. reloads PHP-FPM and restarts the queue workers and the sender
  8. removes old releases, never the live one or the one before it

  Until step 6 the live release is untouched.
- **`rollback.sh`** points `current` back at the release before, reloads, and records the failed release. It works once: a second run does not flip back. **Migrations are never reversed.** They expand first and contract in a later release, so the release before still runs on the new schema.

**Tested by:** `tests/Unit/DeployReleaseTest.php` runs the three scripts for real against a server layout in a temporary folder, with a stub `php` that records each command and the settings it ran under. Sixteen changes to the scripts were each caught by the test. One change cannot be seen by it: replacing the one-rename switch with a delete and a new link gives the same end state, so the switch is checked by reading `switch_current` in `lib.sh`.

### The first administrator
A new installation has no staff account and no default password (ASVS V6.3; ADR-0032). After the first release, the person who will be the first administrator runs, once, with the migrator's settings:

```bash
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as migrator /srv/gms/current gms:first-admin first.admin@example.org --name=\"Full Name\""'
```

- It asks for the password twice, hidden; the password is never typed on the command line.
- It refuses once any staff account exists, so it cannot be run a second time.
- They then sign in on the staff site, which makes them set up an authenticator app first. Every later role needs a second administrator (D11).

**Tested by:** `tests/Database/FirstAdminTest.php` (issue #791; Q223).

### The second administrator
With one administrator nothing under the two-person rule can be decided (Q301; ADR-0047). Once, ever:

1. The administrator asks for the new account on the staff site: Admin → Account requests, with the person's name and work email address.
2. The operator runs, with the migrator's settings:

```bash
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as migrator /srv/gms/current gms:second-admin"'
```

- It shows the request, with the address only in part, and asks for a yes.
- It refuses unless exactly one administrator is active, and it never runs a second time.
- The sender e-mails the new administrator a link valid 24 hours; they set their own password and an authenticator app.

**Tested by:** `tests/Database/SecondAdminTest.php` (issue #1157).

### Demo staff (staging only)
One marked demo account per staff role, and a "Demo sign-in" button per account on the staff sign-in page that signs in without a password or a code (ADR-0048). Never on production: the command refuses there, and the `demo_staff` health check fails if a demo account is found.

1. Make the accounts, with the migrator's settings (safe to run again):

```bash
ssh -t deploy@staging 'bash -c ". /srv/gms/current/scripts/deploy/lib.sh && artisan_as migrator /srv/gms/current gms:demo-staff"'
```

2. Show the buttons: set `GMS_DEMO_SIGN_IN=true` in the staff site's settings (`shared/env/staff.env`), then deploy or re-cache that process's config.
3. To stop: set it back to `false` (demo sessions end at their next request), and run `gms:demo-staff --remove` to disable every demo account.

- Anyone with the staging address can use the buttons while they are on, so staging must hold no real person's details then.
- A demo account is never an administrator, keeps no address and cannot change its password, authenticator, sessions or alerts.

**Tested by:** `tests/Staff/DemoStaffTest.php` (issue #1163).

## The staging workflow
`.github/workflows/deploy-staging.yml` runs the steps above after CI is green on `main`, or by hand. Until the staging server exists (Q30) it does nothing: the job runs only once the repository variable `STAGING_HOST` is set.

It runs in the GitHub environment `staging`:
- **Variables:** `STAGING_HOST`, `STAGING_SSH_USER` (default `deploy`), `STAGING_DEPLOY_BASE` (default `/srv/gms`), `STAGING_CITIZEN_URL`, and `STAGING_STAFF_URL` only if the runner can reach the staff site (otherwise the smoke test skips it)
- **Secrets:** `STAGING_SSH_KEY`, `STAGING_KNOWN_HOSTS`, and `STAGING_BASIC_AUTH` (`user:password`) if the sites ask for one (ADR-0024). Staging secrets are never reused in production.

What it does:
1. builds the release from the commit CI passed: `composer install --no-dev`, Filament's assets, `REVISION`
2. runs `pre-release.sh` over SSH, then copies the release with rsync, leaving out `.env*`, `storage`, `.git`, `.github`, `tests`, `docs` and `design`
3. runs `release.sh`, then `smoke.sh` against the sites
4. runs `rollback.sh` if the smoke test fails, and the job fails

One deploy runs at a time, and a running one is never cancelled. Production never deploys from this workflow; only the in-country runner does, with two-person approval (ADR-0018).

**Tested by:** `actionlint` with shellcheck, and `tests/Unit/DeployScriptsTest.php`, which checks the triggers, the `STAGING_HOST` gate, the order of the steps, the rollback condition and what the copy leaves out. Seven changes to the workflow were each caught.

## The server's own files

`server/` holds what the staging server needs besides the releases, for the layout above (ADR-0024). Each file says where it is copied. The account is `deploy`, the host names `gms.staging.example` and `staff.gms.staging.example`: change them to the real ones (Q22, Q30).

| File | Process | What it sets |
|---|---|---|
| `php-fpm/gms-citizen.conf`, `php-fpm/gms-staff.conf` | `citizen`, `staff` | One pool per site. `clear_env = yes`; the pool passes only `APP_CONFIG_CACHE` and `APP_ROUTES_CACHE`, so the site runs on the config `release.sh` cached from its own env file. Upload limits fit the 5 MB evidence limit. |
| `nginx/gms-citizen.conf`, `nginx/gms-staff.conf` | `citizen`, `staff` | TLS 1.3, basic auth (staging only), `root` in `current/public`, and `$realpath_root`, so a request runs one release from start to end. Only `/index.php` runs PHP. |
| `systemd/gms-worker.service` | `worker` | `queue:work` on the `evidence-scan` and `default` queues. |
| `systemd/gms-sender.service`, `systemd/gms-scheduler.service` | `sender`, `scheduler` | `schedule:work`; `routes/console.php` gives each its own commands (#613). |
| `systemd/gms-upload-sweep.service`, `.timer` | `staff` | `gms:upload-temp-sweep` every minute, with the staff config (ADR-0028). |
| `sudoers/gms-deploy` | — | What `GMS_RELOAD_CMD` may run as root, and nothing else. |

Every unit runs as `deploy` from `/srv/gms/current`, can write only `shared/storage`, and has `ProtectSystem=strict`, `PrivateTmp`, `NoNewPrivileges` and the other protections in the files.

The worker host also needs the Debian package `qpdf`, which makes the safe copy of a PDF (TM-6.2; Q197). Without it the worker still runs, and every PDF keeps the original only. `GMS_QPDF` in `worker.env` names the program when it is not on the PATH.

The worker host also needs the Debian package `ffmpeg`, built with libopus as Debian's is, which makes the cleaned Ogg/Opus copy of every sound and checks a voice note's length (ADR-0038; Q283). Unlike `qpdf`, it is not optional once sounds arrive: without it the scan of a sound stops with `ScannerUnavailable`, the item stays pending, and the health check `audio_tool` fails. Install it before an administrator turns on `intake.voice_notes`. `GMS_FFMPEG` in `worker.env` names the program when it is not on the PATH.

**No address or user agent for citizens** (CLAUDE.md; TM-1.1). On staging this nginx is the edge, so the citizen site's file does what citizen-edge does in production:
- its access log has no address, user agent or query string, and every request PHP answers shows as `/index.php`, so no case id or letter code is logged;
- its error log takes only `emerg` lines, because nginx writes the client's address into every error about a request (Q183);
- PHP gets no `REMOTE_ADDR`, and `User-Agent`, `X-Forwarded-For`, `X-Real-IP`, `Forwarded` and `True-Client-IP` reach it empty;
- the rate limit counts by address in nginx's memory only.

The staff site passes addresses on: `GuardStaffSite` checks them against `GMS_STAFF_NETWORKS`, and the audit log keeps them (architecture.md §6).

**After a release.** `queue:restart` stops the worker after its job and systemd starts it on the new release. `schedule:work` keeps the release it started on, so `GMS_RELOAD_CMD` restarts the sender and the scheduler. With `sudoers/gms-deploy` installed, `deploy.env` holds:

```
GMS_RELOAD_CMD='sudo -n /usr/bin/systemctl reload php8.4-fpm.service && sudo -n /usr/bin/systemctl restart gms-scheduler.service gms-sender.service'
```

**Each env file names its process.** `release.sh` refuses a `shared/env/<process>.env` whose `GMS_SITE` is not `<process>`: a copied file would run the citizen site with the staff panel, or let the scheduler take the sender's commands.

**On staging only.** Production splits these across VMs and gives the sender its own OS user and key (architecture.md §3.1); its files come with the production servers (ADR-0018).

**Tested by:**
- `tests/Unit/DeployServerFilesTest.php` reads the files: every process in `lib.sh` has its pool or unit, with its own cached config; the citizen site passes no address or user agent and logs none; the sudo rule restarts exactly the units that run `schedule:work`. Nineteen changes to the server files, `lib.sh` and `release.sh` were each caught by this test or the next.
- `tests/Unit/DeployReleaseTest.php`: `release.sh` refuses an env file for another process, or one with no `GMS_SITE`, even when the deploy account's own shell sets one.
- By hand, with nginx 1.24 and PHP-FPM 8.3 from Ubuntu 24.04 and a page that prints what PHP receives: the citizen site got no address, user agent or forwarded address, the staff site got all of them, `SCRIPT_FILENAME` named the release folder rather than `current`, and the pool's environment held only the two cache settings. `nginx -t`, `php-fpm -t` and `systemd-analyze verify` pass.

### The cPanel staging job (ADR-0049)

Added 2026-12-26. Staging runs on the shared cPanel account (ADR-0039), where a key that can copy files and run scripts could reach the other projects there. So the workflow has a second job, `deploy-cpanel`, which runs once the repository variable `STAGING_CPANEL` is set.
- It sends only `deploy <commit>` or `rollback` over SSH. The key's forced command (`cpanel/deploy-only.sh`) builds and releases the head of main on the server itself.
- It runs the smoke test and rolls back if the test fails after a release. If main has moved on, it skips, and the newer run deploys.
- Its settings are listed in the workflow's header and in `cpanel/README.md`.

**Tested by:** `tests/Unit/DeployScriptsTest.php` (the guard, the steps, the only two requests, the rollback condition) and `tests/Unit/DeployCpanelTest.php` (the script parses, and refuses twelve kinds of other requests without writing anything).

