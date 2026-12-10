# Deploy scripts

Port list part 8; ADR-0018 (CI/CD), ADR-0024 (staging).

| Script | What it does | Status |
|---|---|---|
| `smoke.sh` | Checks a deployed site after a release. It only reads: it never files a case or signs in. | Ported from the ITA portal |
| `release.sh`, `pre-release.sh`, `rollback.sh` | Release folders, an atomic symlink switch, migrations after a database snapshot, the smoke test, and a rollback of the code if it fails | To be rewritten with the staging server (work plan step 4) |

## `smoke.sh`

```bash
scripts/deploy/smoke.sh https://gms.staging.example https://staff.gms.staging.example
```

- **Arguments:**
  1. the citizen site's URL
  2. the staff site's URL, or `-` where the runner is outside the staff network (architecture.md §6)
  3. `yes` (default) to require `X-Robots-Tag: noindex`, as on staging; `no` for production
- **`SESSION_COOKIE`:** set it when the session cookie's name does not end in `-session`.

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
