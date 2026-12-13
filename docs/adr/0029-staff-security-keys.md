# ADR-0029: Hardware security keys for the privileged staff roles, through web-auth/webauthn-lib behind our own Filament MFA provider

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance, and the client's answer to Q38 (buying the keys). Once accepted, it supersedes ADR-0023 on the second factor of the privileged roles only. ADR-0023 stays in force for every other member of staff.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0010, ADR-0022, ADR-0023; threat-model.md §6.2 (DEV-2), TM-4.2; Q38, Q182; issue #47

## Context
ADR-0023 ships a **TOTP authenticator app** as the required second factor for all staff, with passkeys in v1.1 once a maintained WebAuthn package is chosen.

threat-model.md §6.2 records this as deviation **DEV-2**:
- **ASVS V6.3.3** at Level 3 asks for one hardware-based factor.
- **LEG-39** asks for a phishing-resistant factor for administrators and the identity-vault roles.
- A TOTP code can be relayed in real time by a fake site (TM-4.2). Here that is harder, because the staff host is reachable only through the VPN, but it is not impossible.

**Q38** proposes FIDO2 hardware security keys before go-live for the roles that can do the most harm: administrators, the DPO, unseal approvers, and the Grievance Office head and their deputy. That is about 10–20 people. It needs two things:
- a maintained WebAuthn package that passes review in Phase 1B (this ADR)
- the client's agreement to buy the keys (Q38, still open)

What the staff site has today:
- **Filament 5.12.5** ships two second factors: the authenticator app and email codes. Neither is WebAuthn. Its `MultiFactorAuthenticationProvider` contract is small:
  - whether a person has the factor
  - an id and a label
  - the components to manage it
  - the components to challenge it
- **Step-up** (`StepUpCode::grant`) asks for a fresh TOTP code. The database records a grant (`access.record_step_up`) and spends it once, within 5 minutes, inside the action's own function (`access.use_step_up`; §8 item 6, #594).

Candidate packages, as Packagist showed them on 2026-12-13:

| Package | Latest | Licence | Downloads a month | Notes |
|---|---|---|---|---|
| `web-auth/webauthn-lib` | 5.3.19 (2026-12-04) | MIT | about 10.9 M | The WebAuthn library the other three are built on; PHP only, no framework |
| `laravel/passkeys` | v0.3.0 (2026-11-10) | MIT | about 8.2 M | Laravel's own; built on webauthn-lib 5.3; **pre-1.0**; passwordless sign-in first, with a "user-bound verification" for re-authentication |
| `spatie/laravel-passkeys` | 1.8.2 (2026-11-04) | MIT | about 390 k | Passwordless sign-in through a Livewire component; built on webauthn-lib 5.3 |
| `asbiin/laravel-webauthn` | 6.0.0 (2026-06-02) | MIT | about 30 k | A second factor with its own routes and middleware; attestation `none` and user verification `preferred` by default |
| `laragear/webauthn` | 5.0.2 | MIT | — | **Marked abandoned** on Packagist, in favour of `laravel/passkeys` |

`web-auth/webauthn-lib` has had security advisories. The fixes are in **5.3.19**, which is the floor:
- 2026-11-17: seven advisories fixed in 5.3.13, among them forged packed/TPM attestations from PEM certificates, metadata BLOBs not chained to a trusted root, and revoked metadata reports ignored.
- 2026-12-04: one advisory fixed in 5.3.18, an attestation chain bypass through x5c sent as a CBOR map.

## Options considered
| Criterion (weight) | A. `web-auth/webauthn-lib` ≥ 5.3.19, with our own Filament MFA provider and step-up | B. `laravel/passkeys` | C. `spatie/laravel-passkeys` | D. `asbiin/laravel-webauthn` | E. Keep TOTP for everyone; DEV-2 stays a recorded deviation |
|---|---|---|---|---|---|
| C1 Fit (20) | 4 — a second factor inside Filament's own challenge, and the same key for step-up; we write the provider | 3 — passwordless first; its routes and controllers sit beside Filament's sign-in, not in it | 2 — passwordless sign-in only, not a second factor | 3 — a second factor, but with its own routes, views and middleware beside Filament's | 2 — does not meet ASVS V6.3.3 at L3 or LEG-39 |
| C2 Security (15) | 5 — attestation required and checked against an allow-list of key models, user verification required, exact origin; we choose every setting | 4 — the same library; its defaults are for passkeys, not attested hardware keys | 4 — the same library, the same limits as B | 3 — defaults to no attestation and user verification only preferred | 2 — TOTP can be relayed in real time (TM-4.2) |
| C3 LTS (10) | 4 — the base library, maintained, advisories fixed and published | 3 — pre-1.0, so its interface may change | 4 | 3 | 5 |
| C4 i18n (10) | 4 — our own labels through `__()`, as on the rest of the staff site | 4 | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 5 — a few kilobytes per ceremony | 5 | 5 | 5 | 5 |
| C6 In-country (10) | 5 — no outside service at run time; the key-model metadata is checked offline at release | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 3 — a WebAuthn ceremony to build and test, with a browser virtual authenticator | 4 | 4 | 3 | 5 |
| C8 Team strength (15) | 3 — new to the team | 4 | 4 | 3 | 5 |
| **Score /100** | **82** | **78** | **76** | **70** | **77** |

## Decision
We will add **FIDO2 hardware security keys** as the second factor for the privileged staff roles, using **`web-auth/webauthn-lib` 5.3.19 or later** behind **our own Filament `MultiFactorAuthenticationProvider`**. It is built once Q38 is answered yes and this ADR is accepted. Until then nothing is installed.

- **Who:** each staff member who holds, in force, any of these roles:
  - `administrator`
  - `dpo`
  - the unseal approvers (the roles that may approve an unseal)
  - `grievance_office_head`
  - `shutdown_deputy`

  The list is a constant, tested like the page table (§8 item 1). Q182 asks the client to confirm it.
- **The key:**
  - **Model:** a FIDO2 security key of a model the client buys. Only its AAGUIDs are accepted: an allow-list in configuration, checked at registration against an attested certificate chain.
  - **Metadata:** the FIDO metadata for those models is downloaded and checked by the team at release time and shipped with the code. The staff site never fetches it at run time.
  - **User verification:** required, through the key's PIN. A key without a PIN is refused.
  - **Origin:** the relying party is the staff host alone, and the origin must match it exactly.
  - **Sign counter:** checked; a counter that goes backwards blocks the key and alerts the administrators.
- **Two keys per person,** a main key and a spare, registered **in person** by an administrator with the person present. Each registration is audited (`mfa.key_registered`) with the key's model, never its credential id.
- **TOTP is turned off** for a person once both of their keys are registered, so a relayed code cannot sign them in. Recovery codes are replaced by the spare key. Losing both keys means in-person re-registration, with a second administrator approving.
- **Step-up:** for these roles, `StepUpCode::grant` asks the key for a fresh assertion instead of a TOTP code. The grant is recorded and spent in the database exactly as now: `access.record_step_up`, then `access.use_step_up`, once, within 5 minutes.
- **Storage:** `access.webauthn_credentials`, with RLS enabled and forced:
  - fields: staff member, credential id, public key, AAGUID, sign counter, transports, label, timestamps, revoked at
  - `gms_staff` reads only the signed-in person's rows
  - writes happen only through `SECURITY DEFINER` functions, with `EXECUTE` revoked from `PUBLIC`
- **Everyone else** keeps TOTP (ADR-0023) until passkeys in v1.1.
- **Tests:**
  - ceremonies with a browser virtual authenticator (Chromium's, through Playwright)
  - refusal of a wrong origin, a key model not on the list, a key without user verification, a replayed assertion and a counter that goes backwards
  - a privileged role with only TOTP cannot sign in once their keys are registered
  - `composer audit` in CI keeps the advisory floor

## Consequences
- **Positive:**
  - Closes DEV-2 for the people who can do the most harm. A phishing site cannot use a key for the real staff host.
  - Step-up for unseal, export, role changes and purge becomes phishing-resistant for those roles.
  - No outside service at run time, and no citizen data involved.
- **Negative / risks (and mitigation):**
  - **Cost and logistics:** about 20–40 keys (two per person), bought, registered in person, and replaced when lost. Mitigation: the spare key, and a short written procedure for the administrators.
  - **A new ceremony to get right.** Mitigation: the library does the cryptography; our code covers only the Filament provider, the step-up path and the storage, all tested against a virtual authenticator, and the external security review of ADR-0023 covers it.
  - **The library has had serious advisories.** Mitigation: the 5.3.19 floor, `composer audit` in CI and in the weekly security audit, and attestation limited to an allow-list, which narrows what a forged attestation could achieve.
  - **The FIDO metadata comes from outside Ethiopia.** It is public data about key models, not about people, and it is fetched by the team, not by the system. ⚠ Whether this needs any approval under the client's procurement or data rules needs confirmation by the client.
- **Follow-ups (each a pull request, after acceptance):**
  - the credentials table, its functions and "cannot" tests
  - the Filament provider and the enrolment page on D11, with four-eyes approval
  - the step-up path
  - threat-model.md §6.2 marked resolved for those roles, with the ADR-0023 status line pointing here

## Sources
- Packagist package pages and `p2` metadata for the five packages, read on 2026-12-13 (versions, licences, dependencies, downloads, the "abandoned" flag).
- Packagist security advisories API for `web-auth/webauthn-lib`, read on 2026-12-13.
- Package sources, read on 2026-12-13: `laravel/passkeys-server` (README: routes, "User-Bound Verification"), `asbiin/laravel-webauthn` (`config`: `attestation_conveyance` `none`, `user_verification` `preferred`), `spatie/laravel-passkeys` (Livewire component, passwordless sign-in).
- Filament 5.12.5 as vendored: `Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider`, and the `App` and `Email` providers.
- W3C, *Web Authentication: An API for accessing Public Key Credentials, Level 2* (Recommendation, 2021): relying party ID, origin check, user verification, attestation, sign counter.
- OWASP ASVS V6.3.3 and LEG-39, as quoted in threat-model.md §6.2.
- No outside legal source is relied on.
