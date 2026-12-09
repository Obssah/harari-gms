## What and why

<!-- One or two sentences. Link the requirement, ADR, open question (Qnn) or risk (Rnn). -->

Closes #
Lane: lane-1 / lane-2 / shared

## Checklist
- [ ] Rebased on the latest `main`; CI is green (docs/ADRs/policy, IDs, prototype screens + axe, secret scan)
- [ ] Only files in my lane, or shared files with append-only changes (see `docs/00-collaboration.md`); the other person approved if this touches ADRs, shared files or the other lane
- [ ] Synthetic data only — no real names, phone numbers, Fayda numbers or cases
- [ ] No third-party trackers, analytics, CAPTCHA SaaS, CDNs or banned tech (Drupal, CiviCRM, S3, Azure Blob, Cloudflare); no USSD
- [ ] Significant decision? → new ADR in `docs/adr/`; a changed decision supersedes the old ADR, never rewrites it
- [ ] `docs/00-open-questions.md` / `docs/00-assumptions.md` updated if this answers or raises a question
- [ ] Generated files rebuilt if their sources changed (`tools/build_feature_matrix.py`, `tools/bundle_prototype.py`)
- [ ] User-facing text uses translation keys; Harari strings come from translators, never machine-generated
- [ ] Ported code? → own `port:` commit, source header (repo, path, commit), listed in `docs/02-design/port-list.md`, nothing from the "never ported" list in ADR-0019
- [ ] No IP addresses or user agents stored or logged for citizens
- [ ] Every commit authored by Obssa, with no co-author or tool trailers
