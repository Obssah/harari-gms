# Staging on the shared cPanel account (ADR-0039)

Until a staging VM exists (Q30), staging runs on the shared cPanel account that the Harari portals' staging sites use. The release folders, `pre-release.sh`, `release.sh`, `rollback.sh`, `smoke.sh` and the deploy workflow are the same as on a VM (`../README.md`). This folder holds what differs.

| File | On a VM | Here |
|---|---|---|
| `stack.sh` | PostgreSQL 18 and Valkey as system services | The account's own PostgreSQL 18 and Valkey in `~/gms-stack`, on Unix sockets only, started by cron (`ensure`). It also makes the backup before migrations (`backup`). |
| `after-switch.sh` | `GMS_RELOAD_CMD` reloads PHP-FPM | `GMS_RELOAD_CMD`: writes each site's document root in `~/gms-sites/<site>` and installs `stack.sh` where cron runs it |
| `front.php`, `server-vars.php` | The PHP-FPM pool's settings and nginx's `fastcgi_param` lines | Run before Laravel: the site's own cached config, and **no address, user agent or forwarded address on the citizen site** |
| `run.sh`, `gms.cron` | systemd units | cron, one copy of each command at a time |

## The account's layout
| Path | What |
|---|---|
| `~/gms/` | `GMS_DEPLOY_BASE`: `releases/`, `current`, `shared/` as on a VM (`../README.md`), plus `shared/htpasswd` (basic auth) and `shared/locks/` |
| `~/gms-sites/citizen/`, `~/gms-sites/staff/` | The two subdomains' document roots, written by `after-switch.sh`. Never edited by hand. |
| `~/gms-stack/env/` | PostgreSQL 18, Valkey, ffmpeg and qpdf from conda-forge |
| `~/gms-stack/pgdata/`, `valkey/`, `run/`, `logs/`, `backups/` | The cluster, Valkey's data, the sockets (mode 700), the logs, the backups |
| `~/gms-stack/secrets/` | The database roles' and Valkey's passwords, mode 600 |
| `~/gms-stack/bin/php` | PHP 8.4 for the scripts (`PHP_BIN`) |

## First time
Each step runs once, over SSH, as the account.

1. **The stack** (about 2 GB of disk):

   ```bash
   mkdir -p ~/gms-stack/mamba && cd ~/gms-stack/mamba
   curl -fsSL https://micro.mamba.pm/api/micromamba/linux-64/latest | tar -xj bin/micromamba
   MAMBA_ROOT_PREFIX=~/gms-stack/mamba/root ./bin/micromamba create -y -p ~/gms-stack/env -c conda-forge --override-channels postgresql=18.1 valkey-server ffmpeg qpdf
   ```

2. **PHP 8.4 with `redis`**, for this account only: `selectorctl --enable-user-extensions=redis --version=8.4`. Then `~/gms-stack/bin/php`, mode 700:

   ```bash
   #!/bin/sh
   exec /opt/alt/php84/usr/bin/php "$@"
   ```

3. **The cluster, the roles and their passwords:** copy `database/sql/roles.sql` and `stack.sh` from the release to be deployed, then `bash stack.sh init roles.sql`.
4. **The layout:** `mkdir -p ~/gms/releases ~/gms/shared/storage ~/gms/shared/env` (`shared/env` mode 700), and the env files of `../README.md`, mode 600. Each uses the socket folder as its host:

   ```
   APP_ENV=staging
   DB_HOST=/home/<account>/gms-stack/run
   DB_PORT=5433
   DB_USERNAME=gms_citizen          # the process's own role
   DB_PASSWORD=<~/gms-stack/secrets/gms_citizen.pass>
   REDIS_HOST=/home/<account>/gms-stack/run/valkey.sock
   REDIS_PORT=0
   REDIS_PASSWORD=<~/gms-stack/secrets/valkey.pass>
   GMS_KEY_MANAGER=local
   ```

   Every process shares one `APP_KEY`. The worker's file also has `GMS_QPDF` and `GMS_FFMPEG` in `~/gms-stack/env/bin`, and no `GMS_CLAMD`. `deploy.env`:

   ```
   PHP_BIN=/home/<account>/gms-stack/bin/php
   GMS_BACKUP_CMD=/bin/bash /home/<account>/gms-stack/bin/stack.sh backup
   GMS_RELOAD_CMD=/bin/bash /home/<account>/gms/current/scripts/deploy/cpanel/after-switch.sh
   ```

5. **Basic auth:** off since ADR-0040; the sites are open and never indexed. The test-site banner is off (`GMS_TEST_BANNER=false` in `citizen.env` and `staff.env`, ADR-0041). To turn it back on, put `~/gms/shared/htpasswd` (bcrypt, `htpasswd -B`) in place, run `after-switch.sh`, and put the same `user:password` in the GitHub secret `STAGING_BASIC_AUTH`.
6. **The two subdomains**, with their document roots in `~/gms-sites/citizen` and `~/gms-sites/staff`, PHP `alt-php84` for those two only (`uapi LangPHP php_set_vhost_versions`), and AutoSSL. Their DNS records are **DNS-only**: never proxied (ADR-0039).
7. **cron:** copy `gms.cron` to `~/crontab.d/gms.cron` and run `~/bin/crontab-sync`. Never `crontab -`: the account's crontab is shared, and `crontab-sync` changes only the lines tagged `gms`.
8. **The deploy:** a deploy key for the account in the `staging` environment's `STAGING_SSH_KEY`, with `STAGING_KNOWN_HOSTS`; the variables `STAGING_HOST`, `STAGING_SSH_USER` (the account), `STAGING_DEPLOY_BASE` (`/home/<account>/gms`), `STAGING_CITIZEN_URL` and `STAGING_STAFF_URL`. The next green CI on `main` deploys.
9. **The first administrator**, by the person who will be it (ADR-0032; `../README.md`, "The first administrator"), with `PHP_BIN` and `GMS_DEPLOY_BASE` set as above.

## What staging here cannot do
ADR-0039 lists them:
- no ClamAV, so evidence stays in quarantine;
- the host's web server logs every request's address and user agent;
- no rate limit by address in front of the citizen site;
- the shared limits are 2 GB of memory and 100 processes for the whole account.

**The host has no `/dev/fd`,** so a script that runs there never uses process substitution (`<(…)`); `release.sh` removes old releases through a pipe.

**Tested by:** `tests/Unit/DeployCpanelTest.php`:
- the scripts parse, and none that runs on the server uses process substitution;
- the citizen site loses every address header, and the staff site keeps them;
- cron runs only these commands, each tagged `gms`;
- `after-switch.sh`, run twice for real in a temporary folder, writes both document roots, keeps cPanel's handler, links the public files and removes stale links.

## The deploy-only key (ADR-0049)

Added 2026-12-26. Step 8 above, the full deploy key, is not used on this account. The workflow's job `deploy-cpanel` deploys instead, through a key that can ask for two things only.

**On the server** (once):
1. Copy `deploy-only.sh` to `~/gms-stack/bin/gms-deploy-only.sh`, mode 700.
2. Back up `~/.ssh/authorized_keys`, then add one line by hand:
   `restrict,command="bash /home/<account>/gms-stack/bin/gms-deploy-only.sh" ssh-ed25519 AAAA... gms-staging-deploy`
   - `restrict` gives the key no terminal and no forwarding.
   - Edit this line by hand only, never through cPanel's "SSH Access" page, which could write it again without the forced command.
   - Do not put the public key in `~/.ssh` as a file: then the page does not list it.
3. Check it from your own machine with the new key:
   - `ssh -i key <account>@<host> ls` is refused (exit 2);
   - `ssh -i key <account>@<host> deploy <head of main>` releases, or says "already live".

**On GitHub** (repository settings for now; they move into the environment `staging`, deployments from `main` only, once an admin makes it: Q312):
- Settings:
  - secrets `STAGING_CPANEL_HOST`, `STAGING_CPANEL_USER`, `STAGING_CPANEL_SSH_KEY` (the private key), `STAGING_CPANEL_KNOWN_HOSTS` (the host's lines from `ssh-keygen -F <host>`, checked against the host's fingerprints);
  - variables `STAGING_CITIZEN_URL`, `STAGING_STAFF_URL`.
- Done on 2026-12-26 (#1202): the key's line is in `authorized_keys` (backup in `~/gms-stack/backups/authorized_keys.before-gms-deploy-20261226`), and the secrets and variables are set.
- Then the repository variable `STAGING_CPANEL=on`. The next green CI on `main` deploys. A manual run of "Deploy staging" on `main` deploys the head of main.
- Delete the private key from the machine it was made on once it is in the secret.

**What the server does with a request:**
- `deploy <40-character commit>`: if it is the head of main on GitHub at that moment, the server builds it (fetch, `composer install --no-dev`, Filament's assets, `REVISION`) and releases it with that commit's `pre-release.sh` and `release.sh`. The build log goes to `~/gms-stack/logs/gms-deploy-*.log` (the last 20 are kept), and its end goes back to the run.
- `rollback`: `rollback.sh` of the live release, once.
- If main has moved on, it stops with exit 3, and the run for the newer commit deploys that one. A commit that is already live is not built again.
- Anything else is refused with exit 2, before anything is read or written.
- One deploy at a time: `flock` on `~/gms-stack/run/gms-deploy.lock`. The hand-run `~/gms-stack/manual-deploy.sh` takes the same lock.

**To stop it:** unset `STAGING_CPANEL`, or remove the key's line from `authorized_keys`.


**First run, 2026-12-26 (#1211):** the job released `40dc02e`, and the smoke test then found `/css/citizen.css` answering 404, so the job rolled back as designed. The script had set `umask 027`, which closed the release's folders and files to the web server, which reads static files as another user. The script now sets no umask, as in the hand-run deploy, and a test checks that.

**Settings moved, 2026-12-26 (#1202; Q312):**
- GitHub made the environment `staging` at the job's first run, and a login with write access can set its secrets.
- The four `STAGING_CPANEL_*` secrets and the two URL variables are now in the environment, and the repository copies are deleted. The repository keeps only the switch `STAGING_CPANEL`, because a job's `if:` cannot read an environment's variables.
- The first deploy all the way from GitHub: run 51956459742 released `18caeb5` after CI on main, and its smoke test passed. A manual run then answered "already live", with only the environment's settings.
- The private key was deleted from the machine it was made on.
- Left for a repository admin (Q312): limit the environment to deployments from `main`.

**Valkey is stopped from outside every 160 to 165 minutes (2026-12-26, #1246; Q316):**
- Valkey's log (`~/gms-stack/logs/valkey.log`) shows a SIGTERM ("User requested shutdown") at the end of every run: 26 runs from 2026-12-23 20:07 UTC to 2026-12-26 18:50, each lasting 160.5 to 164.8 minutes, at night and during busy hours alike.
- Nothing in the account sends it: no cron line of any site on the account stops a process, and `stack.sh stop` is only run by hand. PostgreSQL, started the same way by `stack.sh ensure`, had then run for 3 days without a stop.
- `stack.sh ensure` (cron every 5 minutes, `# gms`) starts it again: 0.9 minutes later on average, 4.6 at most. Valkey writes its final snapshot on SIGTERM and keeps its AOF, so sessions and queued jobs survive.
- In the gap, whatever needs Valkey fails. The worker's and scheduler's runs log `RedisException: No such file or directory` (the socket is gone), 19 to 31 times a day, and the System health check "errors" counts them. A page opened in that minute can fail.
- Nothing is changed for it on the server: a faster restart, or Valkey under another name, would work around the host's rule. The working assumption is in Q316.
- The staging VM of ADR-0024 and production run their own Valkey on a server of their own, where this account's limits do not apply.
