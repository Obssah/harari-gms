# ADR-0011: Upload scanning and disarm: ClamAV 1.4 LTS + re-rendering CDR

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0006; screens A12, C05d; brief §2 (whitelist, AV scan, random rename, outside web root)

## Context
Uploads come from anonymous, untrusted users and will be opened by staff.

Antivirus alone does not catch weaponised PDFs or Office documents. Re-rendering them into a safe copy (content disarm and reconstruction, CDR) does. Photos also carry EXIF GPS data that can unmask a whistleblower, so metadata must be stripped.

## Options considered
| Criterion (weight) | A. ClamAV 1.4 LTS + in-house CDR pipeline | B. Commercial multi-engine scanner/CDR appliance | C. No CDR, AV only |
|---|---|---|---|
| C1 Fit (20) | 4 | 5 | 2 |
| C2 Security (15) | 4 — layered (type sniffing + AV + re-render + sandboxed workers) | 5 | 2 |
| C3 LTS (10) | 4 — 1.4 LTS patches to 15 Aug 2027, DB downloads to 15 Aug 2028 ([ClamAV EOL policy](https://docs.clamav.net/faq/faq-eol.html)) | 3 — vendor-dependent | 4 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 |
| C6 In-country (10) | 4 — signature updates from Talos mirrors; a local mirror is possible | 2 — usually cloud-assisted, licensing and import hurdles | 4 |
| C7 Local devs (10) | 4 | 2 | 5 |
| C8 Team strength (15) | 4 | 3 | 5 |
| **Score /100** | **80** | **74** | **71** |

## Decision
Every upload goes through a pipeline in sandboxed, network-isolated workers:
1. **Size and quota check.**
2. **Magic-byte type sniffing** against an allow-list: JPEG, PNG, WebP, HEIC, PDF, MP3, M4A, OGG/Opus, MP4, DOCX, XLSX. Executables and scripts are rejected.
3. **ClamAV scan.** Infected files go to quarantine with a staff alert.
4. **Strip metadata.** Images are re-encoded via libvips, removing EXIF/GPS.
5. **Re-render CDR.** PDF and Office files are rasterised to a safe PDF (e.g. a Dangerzone-style container approach).
6. **Hash and store.** SHA-256 of both the original and the safe copy, both encrypted (ADR-0006).

Staff open the **safe copy** by default. Opening the original is a logged, permission-gated action.

The full CDR (step 5) is **v1.1**. MVP ships steps 1–4 and 6, with originals viewable only by download, behind a warning.

## Consequences
- Positive: defence in depth with free, self-hosted tools.
- Negative: CPU cost of re-rendering; plan ClamAV 1.4 → next LTS before August 2027.
- Follow-ups: plan a local signature mirror (freshclam private mirror) for shutdown resilience.

## Sources
- [ClamAV End-of-Life policy](https://docs.clamav.net/faq/faq-eol.html) — accessed 2026-12-09
- [ClamAV blog — 1.4 as next LTS](https://blog.clamav.net/2025/01/clamav-14-as-next-long-term-stable-lts.html) — accessed 2026-12-09
