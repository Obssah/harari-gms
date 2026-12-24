# ADR-0041: The staging test-site banner is a setting, off on the cPanel staging

- **Status:** Accepted (obssa, 2026-12-24). It supersedes the **banner** in ADR-0040's decision; the rest of ADR-0040 stands: no basic auth, never indexed, synthetic data only.
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0024, ADR-0039, ADR-0040; scripts/deploy/cpanel

## Context
- **ADR-0040 opened staging without basic auth** on 2026-12-24 and put a "Test site" banner on every citizen and staff page, so nobody takes staging for the real service.
- **Obssa saw the banner on staging the same day and does not want it shown,** even on a test site: staging is where the client and testers see the product as it will look.

## Options considered
| Criterion (weight) | A. Keep the banner on every staging page (ADR-0040) | B. A setting, `GMS_TEST_BANNER`, on unless set to false; off on the cPanel staging | C. Remove the banner from the code |
|---|---|---|---|
| C1 Fit (20) | 3 — staging no longer looks like the product at a demonstration | 5 — staging looks like production; the banner comes back with one line | 4 |
| C2 Security (15) | 4 | 3 — a visitor who finds the address may take staging for the real service | 2 — the same, and no quick way back |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 4 | 4 | 4 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 | 5 | 5 |
| **Score /100** | **79** | **84** | **77** |

## Decision
- **`GMS_TEST_BANNER`** (`config('gms.test_banner')`) decides whether staging shows the banner. It is on unless set to `false`, so a new staging shows it.
- **The cPanel staging sets it to `false`** in `citizen.env` and `staff.env`.
- **Production never shows the banner,** whatever the setting says: it is shown only when `APP_ENV=staging`.

## Consequences
- **Positive:** staging looks the way production will, for the client and testers.
- **Negative:** a member of the public who finds the staging address sees nothing that says it is a test, and could enter real information. Mitigation: never indexed (ADR-0040), the address is not published, synthetic data only; a real grievance found there is deleted by whoever finds it.
- **Follow-ups:** none. To show the banner again, set `GMS_TEST_BANNER=true` and deploy.

## Sources
- `config/gms.php`, `resources/views/components/citizen/layout.blade.php`, `app/Filament/Support/ConsoleTheme.php`, read on 2026-12-24.
