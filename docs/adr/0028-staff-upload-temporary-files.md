# ADR-0028: A file staff upload waits briefly in a Livewire temporary file on the staff-web VM, deleted once sealed

- **Status:** Proposed (2026-12-13). Needs obssa's acceptance.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0006, ADR-0011, ADR-0020, ADR-0022; staff-console-map.md C05d, C14, §3.2 `UploadEvidence`; architecture.md §3.1; Q75, Q175; issues #214, #572

## Context
`UploadEvidence` (#214; Q75) lets the assigned officer or a supervisor add a file, or a scanned paper form, to a case. It takes the citizen's path:
- the type comes from the bytes
- the SHA-256 is of the plaintext
- the object is encrypted before it leaves the process and waits in the quarantine bucket for the scan
- the file name is P2-encrypted

No screen calls it yet. The staff console is Filament on Livewire (ADR-0022). A Filament `FileUpload` does not send the file with the form. Livewire uploads it first, to a signed endpoint, and keeps it as a **temporary file** until the form is submitted. That file is:
- the plaintext, as the browser sent it
- with a meta file beside it holding the name the file was sent with

By default, Livewire:
- keeps temporary files on the default disk for up to a day
- serves images back through signed preview URLs
- deletes old files only when a later upload comes in

Two facts of the deployment matter (architecture.md §3.1):
- `staff-web` runs on two VMs behind `staff-edge`. An upload and the submit that follows may reach different VMs.
- `staff-web` reads the evidence bucket and holds no long-lived plaintext of citizen files anywhere else.

## Options considered
| Criterion (weight) | A. Livewire temporary file on the staff-web VM's own private disk: read once, deleted with its meta file as soon as it is sealed, never previewed, swept after 15 minutes; staff-edge keeps a session on one VM | B. A plain multipart form posted to a staff route outside Livewire, so the file lives only for the request, as on the citizen API | C. Encrypt the file in the browser (WebCrypto) before it is uploaded | D. Livewire temporary files in the object store, shared by both VMs |
|---|---|---|---|---|
| C1 Fit (20) | 4 — a Filament dialog like every other C05 action; the upload and the submit must reach one VM | 3 — works, but outside the dialogs: its own route, CSRF, MFA and network checks, and its own error display | 3 — the server must still decrypt to check the type, hash and scan the file, so it gains little | 4 — works on any VM |
| C2 Security (15) | 4 — plaintext on one VM's disk for seconds when used, at most 15 minutes when abandoned; never served back; not in backups | 5 — plaintext only in PHP's own request temp file | 3 — keys in the browser; the type and hash checks move to the client or need the key on the server anyway | 2 — plaintext in a shared store, reachable from more hosts, and in its backups unless excluded |
| C3 LTS (10) | 4 — Livewire's own upload path, kept up by its maintainers | 4 | 2 — our own crypto client to maintain | 4 |
| C4 i18n (10) | 4 — Filament's messages, in the console's language | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 4 — the file crosses the VPN once | 4 | 3 — the browser does more work, on older office PCs | 4 |
| C6 In-country (10) | 5 — nothing leaves the VM | 5 | 5 | 5 |
| C7 Local devs (10) | 5 — a config file, a sweep command and a few lines per action | 3 — a second request path to build and test | 2 | 4 |
| C8 Team strength (15) | 5 | 3 | 2 | 4 |
| **Score /100** | **87** | **76** | **59** | **76** |

## Decision
We will let staff upload through Filament's `FileUpload`, with the Livewire temporary file kept short-lived and on the staff-web VM's own disk.
- **Where it waits:** `config/livewire.php` sets `temporary_file_upload`:
  - **disk:** `local`, which is `storage/app/private` on the VM. Never the object store.
  - **rules:** `max:5120`. The evidence limit is 5 MB (`EvidenceLimits::MAX_BYTES`), so a larger file is refused before it is written.
  - **preview_mimes:** none, so no signed URL ever serves a waiting file back.
  - **max_upload_time:** 5 minutes.
  - **throttle:** 30 uploads a minute.

  The VM's `storage/app/private/livewire-tmp` should be a tmpfs or another volume outside the backups.
- **How it is used:** the field stores nothing (`storeFiles(false)`, `previewable(false)`).
  - The action takes only a `TemporaryUploadedFile` from the field's state. A path or any other value the browser sends is refused ("The file is no longer here. Choose it again."). Livewire field state is client-controlled.
  - It reads the bytes once and passes them to `UploadEvidence`.
  - **Whatever happens**, it deletes the file and its `.json` meta file, which holds the name it was sent with. So a refused upload must be chosen again.
- **What is left behind:** `gms:upload-temp-sweep` deletes temporary uploads older than 15 minutes.
  - It runs every minute **from cron on each staff-web VM**, not from the scheduler, because each VM holds its own files.
  - Livewire's own clean-up, on each upload, of files older than a day stays on.
- **The two VMs:** staff-edge keeps a staff session on one staff-web VM (cookie affinity), so the upload and the submit reach the same disk. If they do not (a VM restarted between the two), the dialog says the file is no longer there.
- **The database still decides** who may add a file (`evidence.staff_add_evidence`). The page only offers the action to the case's officer and to supervisors, on an open case.

## Consequences
- **Positive:**
  - Adding evidence is a dialog on the case page like every other action, with Filament's checks and messages.
  - No plaintext leaves the VM, and none is served back.
  - A used file is gone within the request that seals it. An abandoned one is gone within 16 minutes.
  - The same pattern serves the desk's paper scan (C14) and any later staff upload.
- **Negative / risks (and mitigation):**
  - **Plaintext on a VM's disk for up to 15 minutes** when a dialog is abandoned. Mitigation:
    - a private directory, readable only by the php-fpm user
    - tmpfs or no backup
    - the sweep
    - the VM itself is in the staff zone behind the VPN
  - **Session affinity at staff-edge is new.** Mitigation: without it, uploads fail safely ("Choose it again"); nothing is filed half-way.
  - **The sweep is a host cron entry, not the scheduler.** Mitigation: the deployment's staff-web role installs it; D18 system health can later check that `livewire-tmp` holds nothing older than 16 minutes.
  - **`staff-web` writes to the quarantine bucket** through `UploadEvidence` (#214). architecture.md §3.1 lists the quarantine bucket under what `staff-web` never talks to. The bucket access is write only, as for `citizen-web`; the table needs that change (Q175).
- **Follow-ups:**
  - the desk's paper scan at C14
  - session affinity and the cron entry in the staff-web deployment
  - the architecture.md §3.1 row (Q175)

## Sources
- Livewire 3 file uploads: `Livewire\Features\SupportFileUploads` as vendored (`FileUploadConfiguration`, `TemporaryUploadedFile`), and the `temporary_file_upload` keys of Livewire's published `config/livewire.php`.
- Filament 5 `BaseFileUpload` as vendored: `storeFiles()`, `previewable()`, and its note that a string in a file field's state is client-controllable.
- `App\Actions\Evidence\UploadEvidence` and `evidence.staff_add_evidence` (#214; Q75); ADR-0011 (scanning), ADR-0006 (object storage); architecture.md §3.1.
- No outside legal source is relied on. ⚠ Whether the Ethiopian data protection proclamation (No. 1321/2024) sets a limit on how long such a working copy may exist needs confirmation by the client's legal adviser.
