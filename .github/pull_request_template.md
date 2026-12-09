## What and why

<!-- One or two sentences. Link the requirement, ADR, open question (Qnn) or risk (Rnn). -->

## Checklist
- [ ] CI is green (docs/ADRs/policy, prototype screens + axe, secret scan)
- [ ] Synthetic data only — no real names, phone numbers, Fayda numbers or cases
- [ ] No third-party trackers, analytics, CAPTCHA SaaS, CDNs or banned tech (Drupal, CiviCRM, S3, Azure Blob, Cloudflare); no USSD
- [ ] Significant decision? → new or updated ADR in `docs/adr/`
- [ ] `docs/00-open-questions.md` / `docs/00-assumptions.md` updated if this answers or raises a question
- [ ] Generated files rebuilt if their sources changed (`tools/build_feature_matrix.py`, `tools/bundle_prototype.py`)
- [ ] User-facing text uses translation keys; Harari strings come from translators, never machine-generated
