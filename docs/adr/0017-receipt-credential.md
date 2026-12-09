# ADR-0017: Anonymous receipt credential: length vs ASVS 5.0 entropy rule

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09): **Option A, 16 characters + PIN**, with a documented ASVS 11.5.1 deviation.
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** A10; screens A15, A16, A16b, E03; ADR-0014; [`../01-research/legal-and-standards.md`](../01-research/legal-and-standards.md) §C3

## Context
An anonymous filer's only way back to their case is the **receipt code + PIN** shown once on screen A15. Gate D assumed a **16-character Crockford base32 receipt (about 80 bits)**, shown as 4 groups of 4.

The legal and standards research pointed to OWASP ASVS 5.0.0, which we checked against the source:
- **11.5.1 (Level 2):** "all random numbers and strings which are intended to be non-guessable must be generated using a cryptographically secure pseudo-random number generator (CSPRNG) and have at least 128 bits of entropy" ([ASVS V11](https://raw.githubusercontent.com/OWASP/ASVS/v5.0.0/5.0/en/0x20-V11-Cryptography.md)).
- **6.5.2 (Level 2):** lookup secrets with less than 112 bits of entropy must be stored with an approved password-hashing algorithm and a 32-bit random salt ([ASVS V6](https://raw.githubusercontent.com/OWASP/ASVS/v5.0.0/5.0/en/0x15-V6-Authentication.md)).

The design must also account for the people using it:
- Many filers will copy the receipt by hand, or photograph it.
- Many will be low-literacy, or more used to Ge'ez script than Latin.
- A lost receipt means permanent loss of access. Recovery is impossible by design, because there is no identity to recover with.

**Precedent:** GlobaLeaks, the most widely used open-source whistleblowing platform, gives each reporter a **16-digit** numeric receipt (≈53 bits) as the only key. The organisation cannot reissue it ([GlobaLeaks features](https://docs.globaleaks.org/en/stable/technical/features.html); [reporting guide](https://docs.globaleaks.org/en/stable/reporting/reporting.html); see [benchmark §2.3](../01-research/benchmark-report.md)). Our 16-character base32 code with a separate PIN is considerably stronger than that precedent.

## Options considered
| Criterion (weight) | A. 16 chars (≈80 bits) + PIN, keyed-hash lookup + Argon2id, lockout; documented ASVS 11.5.1 deviation | B. 26 chars (≈130 bits) + PIN, fully ASVS-compliant | C. 20 chars (≈100 bits) + PIN, still a deviation |
|---|---|---|---|
| C1 Fit — citizen can keep and re-enter it (20) | 5 — 4×4 groups | 3 — 26 chars is error-prone by hand; relies on photo, QR or download | 4 — 5×4 groups |
| C2 Security (15) | 3 — online guessing infeasible with lockout; offline attack needs the DB plus the pepper key | 5 | 4 |
| C3 LTS (10) | 5 | 5 | 5 |
| C4 i18n / literacy (10) | 4 | 3 | 4 |
| C5 Low bandwidth (10) | 5 | 5 | 5 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 5 | 5 | 5 |
| C8 Team strength (15) | 5 | 5 | 5 |
| **Score /100** | **92** | **88** | **91** |

**Why A's guessing risk is small in practice:**
- **Online.** At 80 bits, an attacker making 1,000 guesses per second against the whole service would need, on average:
  - about 1.9 × 10¹³ years to find one specific receipt
  - about 190 million years to hit *any* one of 100,000 live receipts

  Per-receipt lockout and the global rate limits (ADR-0014) hold the real guess rate far below 1,000 per second.
- **Offline.** An attacker who stole the database would also need the pepper key, which is held in the key manager and never in the database.

## Decision (confirmed by Obssa at Gate 0, 2026-12-09)
**Option A**, recorded as a **formal ASVS deviation** with these compensating controls:
1. The receipt comes from a CSPRNG: 16 Crockford base32 characters, with a check character added so typos are caught locally.
2. **Lookup:** by `HMAC-SHA256(pepper, normalised receipt)`. The pepper lives in the key manager (KMS/HSM), never in the database.
3. **PIN:** verified with **Argon2id** and a per-record salt. This meets the hashing control in 6.5.2.
4. **Lockout:**
   - 5 failed PINs lock the receipt for 15 minutes, with exponential back-off after that.
   - The citizen sees an unambiguous message.
   - Staff cannot unlock a receipt, because doing so would need identity.
5. **Logging:** a deviation-monitoring alert fires on distributed guessing patterns, measured as the global failure rate.
6. **Helping citizens keep the receipt:** save as an image or PDF, an optional SMS or email copy if the filer gives contact details, and storage inside the mobile app.

Options C (20 characters) and B (26 characters) were considered and not chosen. B is the only fully compliant option, but it raises the risk that citizens lose access, and C still needs the same deviation record as A.

## Consequences
- The Phase 1A threat model carries a **documented deviation** entry for ASVS 11.5.1. It covers the six compensating controls above, with a test case for each.
- Gate D screens A15, A16 and E03 stay as designed: 4 × 4 groups.
- Assumption **A10** now points to this decision; Q27 is answered.

## Sources
- [OWASP ASVS 5.0.0 — V11 Cryptography (11.5.1)](https://raw.githubusercontent.com/OWASP/ASVS/v5.0.0/5.0/en/0x20-V11-Cryptography.md) — accessed 2026-12-09
- [GlobaLeaks technical features](https://docs.globaleaks.org/en/stable/technical/features.html), [reporting guide](https://docs.globaleaks.org/en/stable/reporting/reporting.html) — accessed 2026-12-09
- [OWASP ASVS 5.0.0 — V6 Authentication (6.5.2)](https://raw.githubusercontent.com/OWASP/ASVS/v5.0.0/5.0/en/0x15-V6-Authentication.md) — accessed 2026-12-09
