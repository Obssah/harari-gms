# ADR-0006: Evidence/object storage: self-hosted S3-compatible (SeaweedFS), app-level encryption

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin; client IT
- **Related:** ADR-0011, ADR-0013; brief bans Amazon S3 and Azure Blob

## Context
Evidence needs:
- **Storage:** photos, PDFs, audio, scanned paper forms, stored outside the web root
- **Encryption:** at rest
- **Integrity:** an immutable original plus a SHA-256 chain of custody
- **Lifecycle:** retention and legal hold
- **Replication:** to a second Ethiopian site
- **Uploads:** resumable

The brief bans Amazon S3 and Azure Blob, but the S3 *API* is a protocol, and self-hosted implementations keep us portable.

MinIO, the usual default, entered maintenance mode in December 2025. Its Community Edition is now source-only, with the web console removed ([Linuxiac](https://linuxiac.com/minio-ends-active-development/), [Blocks & Files](https://blocksandfiles.com/2025/06/19/minio-removes-management-features-from-basic-community-edition-object-storage-code/)). One report says the repository was later archived; this is unverified ([vonng blog](https://blog.vonng.com/en/db/minio-is-dead/)).

## Options considered
| Criterion (weight) | A. SeaweedFS (Apache-2.0) | B. Garage (AGPLv3) | C. Ceph RGW (LGPL) | D. Encrypted filesystem + DB metadata (no S3) | E. MinIO CE |
|---|---|---|---|---|---|
| C1 Fit (20) | 4 — S3 API, filer, replication; good single-box→grow path | 3 — simple geo-replication; narrower S3 API (no bucket versioning per [comparison](https://www.glukhov.org/data-infrastructure/object-storage/self-hosted-s3-alternatives/)) | 5 — fullest S3 feature set | 3 — simple, but replication/lifecycle hand-made | 4 |
| C2 Security (15) | 4 | 4 | 5 | 4 | 3 — maintenance mode |
| C3 LTS (10) | 4 | 3 | 5 | 5 | 1 |
| C4 i18n (10) | n/a → 4 | 4 | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 | 4 | 4 | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 3 | 3 | 2 — needs a Ceph owner | 5 | 4 |
| C8 Team strength (15) | 4 | 4 | 2 | 5 | 4 |
| **Score /100** | **80** | **74** | **81** | **85** | **73** |

**Reading the scores honestly:**
- **Option D (plain encrypted filesystem) scores highest**, because it is simple. But it means hand-building resumable uploads (tus), lifecycle and cross-site replication, and it ties the code to a filesystem layout.
- **Ceph RGW (81) edges SeaweedFS (80)** on features and maturity. Its low C7/C8 scores reflect a real operating risk: it needs at least three servers and someone who owns Ceph upgrades.

So the choice depends on the host (Q15):
- If the data centre **runs Ceph RGW as a managed service**, use it.
- If we must operate storage ourselves, **SeaweedFS** gives the S3 API with far less operating burden.

In both cases the application speaks plain S3 and encrypts every object itself, so the choice is reversible.

## Decision
We will put an **S3-compatible API in front of evidence storage**:
- **Ceph RGW** if the in-country host operates it for us.
- Otherwise **SeaweedFS**, which we operate ourselves.

The code stays on plain S3 calls, so the backend can be swapped (Q15). MinIO is rejected because the project is in maintenance mode.

Independently of the store:
- **Application-level envelope encryption** for every object (AES-256-GCM with a per-object data key, wrapped by a key-encryption key held outside the object store). The store never sees plaintext.
- **Quarantine bucket** → scan/CDR (ADR-0011) → **evidence bucket**. Originals are write-once by application policy; derived "safe copies" are kept separately.
- **Random object keys**; the original filename is kept only as encrypted metadata.
- **Retention and legal hold** are enforced in the application (Phase 1A).

## Consequences
- Positive: portable, encrypted-by-us, and not dependent on any single storage vendor's honesty or maturity.
- Negative: SeaweedFS is less widely known in Ethiopia (⚠ A16). Mitigation: a runbook, and the S3 abstraction keeps exit cheap.
- Follow-ups: key-management design (HSM or Vault/OpenBao) in the Phase 1A security pack; backup of the key-encryption keys separate from data backups.

## Sources
- [Linuxiac — MinIO ends active development](https://linuxiac.com/minio-ends-active-development/) — accessed 2026-12-09
- [Blocks & Files — MinIO removes management features from CE](https://blocksandfiles.com/2025/06/19/minio-removes-management-features-from-basic-community-edition-object-storage-code/) — accessed 2026-12-09
- [vonng — "MinIO is dead"](https://blog.vonng.com/en/db/minio-is-dead/) (archive claim unverified) — accessed 2026-12-09
- [Self-hosted S3 alternatives in 2026 (RustFS, Garage, SeaweedFS, Ceph)](https://www.glukhov.org/data-infrastructure/object-storage/self-hosted-s3-alternatives/) — accessed 2026-12-09
- [Garage vs SeaweedFS vs Ceph RGW guide](https://www.pistack.xyz/posts/2026-05-14-self-hosted-s3-object-storage-garage-vs-seaweedfs-vs-ceph-rgw-guide/) — accessed 2026-12-09
