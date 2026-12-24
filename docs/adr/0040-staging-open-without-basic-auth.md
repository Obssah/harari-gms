# ADR-0040: Staging is open without basic auth, never indexed, and says on every page that it is a test site

- **Status:** Accepted (obssa, 2026-12-24). It supersedes the **access** rule of ADR-0024 ("basic auth or an IP allow-list on both hosts") and the "basic auth on both sites" of ADR-0039. The rest of both stands: synthetic data only, the location, the deploy, the smoke test and the rollback. Banner superseded by [ADR-0041](0041-staging-test-banner-switch.md) (2026-12-24): a setting, off on the cPanel staging.
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0024, ADR-0039; Q30; data-model.md §10; threat model TM-1.1; scripts/deploy/cpanel

## Context
- **Staging went live on the shared cPanel account on 2026-12-23** (ADR-0039), behind one shared basic-auth login on both sites.
- **Obssa asked on 2026-12-24 to turn the login off** so that several people can test as different users, citizens and staff, without first being handed the staging password, and to keep staging out of search engines.
- **What the login did besides keeping people out:**
  - it kept search engines away. The application already sends `X-Robots-Tag: noindex, nofollow` on every page outside production (`NoIndexOutsideProduction`), but static files came from the web server without it;
  - it was the mitigation ADR-0039 gave for the host's access log, which records the address and user agent of every visitor: "the only visitors are testers behind basic auth".
- **Nothing on a staging page said it was a test.** A citizen who found the address could take it for the real service and file a real grievance.

## Options considered
| Criterion (weight) | A. Keep one shared basic-auth login (ADR-0024, ADR-0039) | B. No login; noindex on everything; a test-site banner on every page of both sites | C. One basic-auth login for each tester |
|---|---|---|---|
| C1 Fit (20) | 3 — every tester needs the shared password first, and it cannot be taken back from one person | 5 — anyone with the address can test as any citizen or staff user | 3 — still a login before the site; a list of people to keep |
| C2 Security (15) | 5 | 2 — the public can reach staging; the host logs their address and user agent; the staff site is protected by its own sign-in and authenticator only | 5 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 — the banner is in English and Amharic; Afaan Oromoo and Harari fall back to English until translated | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 4 | 3 — members of the public may now appear in the host's log | 4 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 | 5 | 4 |
| **Score /100** | **82** | **79** | **79** |

B scores just below A and level with C. Obssa chose it because a password before the site, shared (A) or one each (C), is what slows testing by several people, and the two things the login did besides (no indexing, few visitors in the host's log) are covered or accepted below.

## Decision
- **No basic auth on either staging site.** `after-switch.sh` writes the login only when `~/gms/shared/htpasswd` exists; it is moved aside, not deleted, so the login can come back by moving it back and running `after-switch.sh`.
- **Never indexed:** the application sends `X-Robots-Tag: noindex, nofollow` on every page outside production, as before, and the `.htaccess` block now sends it on every static file too. `robots.txt` stays open, so search engines can fetch the pages and read the header.
- **A test-site banner** on every citizen page and every staff panel page, the sign-in page first, only when `APP_ENV=staging`: "Test site. Do not enter real information: what you send here goes to no office." It is in English and Amharic; Afaan Oromoo and Harari fall back to English until the translators give their text.
- **Synthetic data only,** as before. A real grievance that reaches staging anyway is deleted by the person who finds it.

## Consequences
- **Positive:** testers can open both sites with no shared password, and each signs in as their own citizen or staff user.
- **Negative:**
  - **The host's access log** now may hold the address and user agent of members of the public who open staging, not only testers. The application still never sees a citizen address (`server-vars.php`). Accepted for staging by Obssa; production has its own edge (architecture.md §6).
  - **The staff site is reachable by anyone.** It still needs a staff account with an authenticator, and every sign-in is in the audit log; the application's own rate limits stay.
  - **Bots will reach the citizen forms.** The proof of work and the rate limits stay; synthetic data only.
- **Follow-ups:** the om and har texts of `site.test_banner` come from the translators. When staging moves to a VM (Q30), this decision is reviewed with the move.

## Sources
- `scripts/deploy/cpanel/after-switch.sh`, `app/Http/Middleware/NoIndexOutsideProduction.php`, read on 2026-12-24.
- [Google Search Central: Block search indexing with noindex](https://developers.google.com/search/docs/crawling-indexing/block-indexing) — accessed 2026-12-24 (a page blocked in robots.txt is never fetched, so its noindex is never read).
