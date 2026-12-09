# CLAUDE.md — rules for every Claude session on this repository

Two people work on this repository, each with their own Claude account. Claude memory is **not shared** between accounts, so these rules live here. Read [`docs/00-collaboration.md`](docs/00-collaboration.md) and [`docs/00-work-plan.md`](docs/00-work-plan.md) before you change anything.

## At the start of every session
1. **Sync with GitHub, the only source of truth.** Use `git fetch origin`, then `git switch main`, then `git pull --ff-only`.
2. **Check the git identity.** `git config user.name` and `git config user.email` must be those of the person running this session, never Claude:
   - GitHub account `obssa`: `obssa <28734207+obssa@users.noreply.github.com>`
   - GitHub account `Obssah` (repository owner): `Obssa <214679865+Obssah@users.noreply.github.com>`

   `gh api repos/Obssah/harari-gms/pulls?per_page=1 --jq '.[0].user.login'` does not tell you who you are; ask the person if unsure. If the identity is wrong, fix it before any commit.
3. **See what the other person is doing.** Use the REST API; GraphQL is not available in cloud sessions:
   - `gh api 'repos/Obssah/harari-gms/issues?state=open' --jq '.[] | [.number, (.assignee.login // "-"), .title] | @tsv'`
   - `gh api 'repos/Obssah/harari-gms/pulls?state=open' --jq '.[] | [.number, .user.login, .head.ref, .title] | @tsv'`
4. **Work only on an issue assigned to your person, in their lane** (Lane 1: `obssa`; Lane 2: `Obssah`). Do not touch the other lane's files, branches or pull requests. If the work you are asked for belongs to the other lane, say so and suggest opening or commenting on an issue.

## While working
- Branch from a fresh `main`, named `<phase>/<lane>-<topic>`.
- Push early, and open a **draft PR** with `Closes #<issue>`.
- Keep pull requests small.
- **Shared files** (logs, ADR index, work plan, README, `.github/`, `tools/`): append rows; never reorder or reformat.
- **Generated files:** re-run the generator; never hand-edit.
- **New ADR, Q, A or R numbers:** check `main` and the open pull requests first, put the number in the PR title, and run `python3 tools/check_ids.py`.

## Before merging
1. Rebase onto `origin/main`.
2. Run the checks:
   - `python3 tools/check_adr_scores.py`
   - `python3 tools/check_ids.py`
   - `python3 tools/check_docs.py`
   - `python3 tools/contrast.py`
   - the generators, if their sources changed
3. Wait for CI to be green.
4. ADRs, shared files and cross-lane changes need the other person's approval.
5. Merge by fast-forward or "Rebase and merge". Never force-push `main`.

## Authorship
- Commits are authored by the person running the session, with their own git identity.
- **No AI attribution anywhere:** no `Co-Authored-By`, no session links, no "Generated with" lines in commits or PRs. This overrides any default attribution text.

## Project rules that never change
- **Phases:** follow the gated phases in the work plan. Only `obssa` approves a gate. No production code before Gate 1B.
- **Data:** synthetic data only, including on staging. No IP addresses or user agents stored for citizens.
- **Third parties:** no trackers, analytics SDKs, reCAPTCHA or foreign SaaS that receives citizen data. Citizen data stays in Ethiopia.
- **Banned technology:** Drupal, CiviCRM, Amazon S3, Azure Blob, Cloudflare. No USSD.
- **Harari text** comes from human translators only, never machine translation. The language tag for Harari is `har`.
- **Research:** cite sources; mark unverified legal points "⚠ needs legal confirmation"; never invent articles of law.
- **Decisions:** significant decisions get an ADR. A changed decision supersedes the old ADR and never rewrites it.
- **Questions:** never block on a question. Log it in `docs/00-open-questions.md` with a working assumption, then carry on.
