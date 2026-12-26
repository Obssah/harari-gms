# ADR-0049: Staging on the cPanel account deploys from GitHub through a deploy-only key

- **Status:** Accepted (obssa, 2026-12-26, in chat: "yes create the deploy-only key and set it up")
- **Date:** 2026-12-26
- **Deciders:** Obssa
- **Related:** issue #1202; ADR-0018, ADR-0024, ADR-0039; threat model TM-10.2, §28; scripts/deploy/README.md "The staging workflow"; scripts/deploy/cpanel/README.md
- **Supersedes in part:** ADR-0039's step "a deploy key for the account in `STAGING_SSH_KEY`" (scripts/deploy/cpanel/README.md, first time, step 8), **for the cPanel account only**. The job `deploy` and its settings stay as they are for a staging VM (ADR-0024).

## Context
- **Staging was deployed by hand.** Since 2026-12-23 every release reached the cPanel account through `~/gms-stack/manual-deploy.sh`, started over SSH with the hosting account's own key. The workflow `Deploy staging` was skipped on every run, because none of its settings were set.
- **The job `deploy` needs a key that can run anything.** It builds on the runner, then copies the release with rsync and runs `pre-release.sh` and `release.sh` through `ssh ... bash -s`. A key that can do this can run any command on the account.
- **The account is shared.** It also holds other projects' sites, databases and keys (ADR-0039). A full-shell key in a GitHub secret would reach all of them. If the secret leaked, or one of the workflow's actions were compromised, all of them would be exposed.
- **obssa asked on 2026-12-26** for deploys from GitHub with a new deploy-only key, and not with the account's key.

## Options considered
| Criterion (weight) | A. A new key whose forced command accepts only "deploy <commit>" (the head of main) or "rollback"; the server builds the commit itself; a new job sends one of the two | B. The job `deploy` as written, with a full-shell key for the account in `STAGING_SSH_KEY` | C. Keep deploying by hand after each merge, with the account's key | D. No inbound key: a cron line on the server polls main and deploys it |
|---|---|---|---|---|
| C1 Fit (20) | 5 — every green CI on main deploys, with the smoke test and rollback in the run | 5 — the job is built and tested | 2 — someone has to remember each merge; staging falls behind | 3 — up to the polling interval late; results stay in a server log, not in GitHub |
| C2 Security (15) | 4 — a leaked key can only redeploy the head of main or roll back once | 1 — a leaked key or a compromised action reaches the whole shared account | 2 — the account's key sits on people's machines and agents | 5 — no key leaves the server |
| C3 LTS (10) | 4 — one short script and one job | 5 — nothing new | 3 | 3 — a poller with its own state |
| C4 i18n (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 | 4 — asks GitHub every few minutes, all day |
| C6 In-country (10) | n/a → 4 | n/a → 4 | n/a → 4 | n/a → 4 |
| C7 Local devs (10) | 4 | 5 | 4 | 4 |
| C8 Team strength (15) | 5 | 4 | 2 | 3 |
| **Score /100** | **89** | **81** | **60** | **74** |

## Decision
**Option A.**
- **The job.** A second job, `deploy-cpanel`, in `.github/workflows/deploy-staging.yml`:
  - It has the same guard as the job `deploy`: only main of this repository, after a green CI on a push, or a manual run on main.
  - It runs only once the repository variable `STAGING_CPANEL` is set.
  - It sends the server one of two requests: `deploy <commit>` or `rollback`.
  - It runs the smoke test from the runner, and it rolls back if the smoke test fails after a release.
- **Settings:**
  - secrets `STAGING_CPANEL_HOST`, `STAGING_CPANEL_USER`, `STAGING_CPANEL_SSH_KEY`, `STAGING_CPANEL_KNOWN_HOSTS`;
  - variables `STAGING_CITIZEN_URL`, `STAGING_STAFF_URL`;
  - the host and the account are secrets, so GitHub masks them in the public logs.
  - **Where:** they belong in the GitHub environment `staging`, with deployments from `main` only. Making that environment needs a repository admin, and the login that set this up has write access only. So they are repository settings for now, and the job still names the environment (Q312).
- **The key.** A new ed25519 key, used for nothing else, made for this purpose and never reused.
  - Its line in the account's `~/.ssh/authorized_keys` carries `restrict` and the forced command `bash /home/<account>/gms-stack/bin/gms-deploy-only.sh`.
  - So it gets no shell, no terminal and no forwarding.
- **The server script** (`scripts/deploy/cpanel/deploy-only.sh`, installed as `~/gms-stack/bin/gms-deploy-only.sh`). It reads the request and never runs it.
  - `deploy` takes one full 40-character commit id. The script compares it with the head of main on GitHub, read at that moment. If main has moved on, it stops with exit code 3, and the run for the newer commit deploys that one.
  - It builds the commit the same way as the hand-run deploy: it fetches that commit from GitHub, runs `composer install --no-dev` and Filament's assets, and runs `pre-release.sh` and `release.sh` of that commit.
  - `rollback` runs `rollback.sh` of the live release.
  - Anything else is refused with exit code 2, before the script locks, reads or writes anything.
  - One deploy runs at a time: the script holds `flock` on `~/gms-stack/run/gms-deploy.lock`. The hand-run deploy takes the same lock.
- **The account's own key stays off GitHub and the cloud.** Hand-run deploys stay possible for the people who already have that key. When the job runs, they are not needed.

## Consequences
- **Positive:**
  - Every merge to main reaches staging without anyone acting, and the smoke test and any rollback show in the GitHub run.
  - The secret in GitHub cannot run a shell on the shared account. The worst a holder of the secret can do is redeploy the head of main, or roll back once (`rollback.sh` refuses a second rollback).
- **Negative / risks (and mitigation):**
  - **Whoever can push to main can run code on the account**, through the commit's composer scripts and `artisan`. This is the same as with the job `deploy` and with the hand-run deploys. Main changes only by fast-forward after a green CI, and the secret scan runs on every pull request.
  - **Repository secrets can be read by a workflow run on any branch of this repository**, until they move into the environment `staging` (Q312). Only people who can push here can start such a run, and they can already push to main and so deploy (fork pull requests get no secrets).
  - **cPanel's "SSH Access" page could rewrite the key's line and drop the forced command.** The public key is not put in `~/.ssh` as a file, so the page does not list it to manage. The README says to edit this line by hand only.
  - **A build on the shared account takes its CPU for a few minutes.** The lock keeps it to one at a time, and a commit that is already live is not built again.
  - **The runner must reach the account's SSH port and the staff site.** If the staff site is unreachable from the runner, `STAGING_STAFF_URL` is left empty and the smoke test checks only the citizen site.
- **Follow-ups:**
  - Remove the key's line from `authorized_keys`, and delete the `staging` secrets, when staging moves to its own VM. The VM uses the job `deploy` (ADR-0024).
  - Production never deploys from this workflow (ADR-0018).

## Sources
- OpenBSD manual, sshd(8), "AUTHORIZED_KEYS FILE FORMAT": `command=`, `restrict` and `SSH_ORIGINAL_COMMAND` (https://man.openbsd.org/sshd#AUTHORIZED_KEYS_FILE_FORMAT).
- GitHub Docs, "Managing environments for deployment": deployment branch policies and environment secrets (https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments).
- GitHub Docs, "Using secrets in GitHub Actions": secrets are masked in logs (https://docs.github.com/en/actions/how-tos/write-workflows/choose-what-workflows-do/use-secrets).
- util-linux manual, flock(1) (https://man7.org/linux/man-pages/man1/flock.1.html).
