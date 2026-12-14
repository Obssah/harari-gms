# ADR-0038: A citizen can record a voice note on the website or send one from their phone's recorder; it is kept as evidence, with a cleaned copy for staff, and transcribed by people

- **Status:** Proposed (2026-12-14). Needs obssa's acceptance before any code. It adds to ADR-0011 and ADR-0012 and supersedes nothing.
- **Date:** 2026-12-14
- **Deciders:** Obssa
- **Related:** screen-index.md A11, A16, D13; feature-matrix.md FM-008, FM-009; language-ai.md §ASR and the Harari rule; data-model.md `evidence.evidence_items`; ADR-0006, ADR-0011, ADR-0012, ADR-0021; Q283, Q284

## Context
- **A11 offers a voice note next to the written description.** FM-008 moved recording to v1.1; FM-009 (speech-to-text for staff) is v1.1 too. A voice note lets someone who cannot read or write, or who is not at ease writing, explain in their own words.
- **Much of the plumbing already exists:**
  - evidence items have a kind `voice_note`;
  - the allow-list takes MP3, M4A and Ogg/Opus (ADR-0011);
  - evidence is encrypted in the object store (ADR-0006) and scanned by ClamAV (ADR-0011);
  - staff cannot add a voice note, only a citizen can.
- **Two gaps exist today:**
  - The feature flag `intake.voice_notes` exists and is off, but nothing reads it. `POST /api/v1/cases/{id}/evidence` already takes `kind=voice_note` with an audio file (Q284).
  - Browsers record in different containers: Chrome and Edge give WebM/Opus, Firefox gives Ogg/Opus, Safari gives MP4/AAC. WebM is not on ADR-0011's allow-list.
- **What the files carry:**
  - Audio files carry metadata: recorder app, device and sometimes the place.
  - ADR-0011 strips metadata from images and re-renders documents, but says nothing for audio.
- **A voice can identify a person.** For an anonymous filer, a recording may undo the anonymity they chose.
- **Transcription:**
  - ADR-0012 already plans machine transcription for Amharic and Afaan Oromoo in v1.1, on its own GPU, after a benchmark, behind a kill switch.
  - All Harari speech goes to human translators, and no machine output is ever made for Harari (language-ai.md).

## Options considered
| Criterion (weight) | A. A recorder on the describe page (A11) where the browser can record, and a plain file field that opens the phone's own recorder everywhere else. A cleaned copy re-encoded to Ogg/Opus without metadata; people listen and transcribe; machine transcripts for Amharic and Afaan Oromoo only when ADR-0012's model passes | B. The file field only: the citizen records with the phone's recorder and attaches the file | C. As A, but the citizen sees and corrects a machine transcript at filing, which becomes the description | D. No voice notes; text only |
|---|---|---|---|---|
| C1 Fit (20) | 5 — A11 as drawn, on every phone | 3 — works, but takes several steps outside the page | 4 — a transcript at once, but not for Harari | 1 — A11's voice note not met |
| C2 Security (15) | 4 — metadata removed in the cleaned copy; the anonymity warning; the original kept only for the logged download | 4 — as A | 3 — audio sent to a model before the case exists, and a transcript the citizen may trust too much | 5 |
| C3 LTS (10) | 4 — MediaRecorder is a web standard; FFmpeg in the scan worker | 5 | 2 — a model to serve at filing time | 5 |
| C4 i18n (10) | 5 — any language, Harari too, and people who cannot write | 5 | 1 — no Harari, and the Amharic and Afaan Oromoo models are not yet proven | 2 — leaves out people who cannot write |
| C5 Low bandwidth (10) | 4 — Opus at about 24 kbit/s is about 180 KB a minute | 3 — phone recorders often make 1 MB a minute | 3 — the audio, then the transcript, both ways | 5 |
| C6 In-country (10) | 5 | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 5 | 2 | 5 |
| C8 Team strength (15) | 4 | 5 | 2 | 5 |
| **Score /100** | **88** | **85** | **57** | **78** |

## Decision
We will build option A behind the existing flag `intake.voice_notes`, which stays off until the work is done and an administrator turns it on.

1. **The flag means what it says, now.** While `intake.voice_notes` is off, the website and `/api/v1` refuse `kind=voice_note`. This is fixed first, as a follow-up that does not wait for the rest (Q284).
2. **Recording.**
   - **Where the browser can record**, the describe page (A11) shows a record button, a timer and play-back before sending.
   - **Everywhere else**, including without JavaScript (ADR-0021), the page shows a plain file field with `accept="audio/*"`, which on most phones opens the phone's own recorder.
   - **When it is sent:**
     - A voice note is sent once the case is filed, through the same evidence path as other files, with `kind=voice_note`.
     - It can also be added later from the case page (A16), within the case's limit on files.
   - **Limits:** each voice note is at most 5 minutes (Q283) and 5 MB, the evidence limit.
3. **Types.**
   - WebM is added to ADR-0011's allow-list, for audio-only WebM with Opus.
   - The type is still checked from the file's bytes, never from its name.
4. **The cleaned copy.**
   - The sandboxed scan worker re-encodes every voice note with FFmpeg to Ogg/Opus, mono, 16 kHz, about 24 kbit/s, dropping all metadata.
   - The worker refuses a file longer than the limit, or one that is not audio.
   - The copy is hashed and encrypted like the image copies (ADR-0011, step 6).
   - Staff listen to the cleaned copy. The original stays, as for every other file, behind the logged and permission-gated download.
5. **Anonymity.**
   - For a filing that is anonymous, the recorder and the file field first say, in the citizen's language, that a voice can identify them, and offer to type instead.
   - The citizen must tick that they understand before recording or attaching.
   - The website does not disguise the voice: changing the pitch is easily undone, and would make it harder to understand.
6. **Transcription.**
   - The assigned officer listens to the note.
   - If they do not speak the language, they ask for a translation (the translator queue), as for text.
   - Harari voice notes always go to a human translator.
   - Machine transcripts:
     - Machine transcripts for Amharic and Afaan Oromoo come only under ADR-0012, once the model has passed its benchmark, behind its own kill switch.
     - They are shown as a machine draft next to the audio, never as the citizen's words.
     - They are never made for Harari.
7. **Retention.** A voice note is evidence of the case, kept and deleted with it under the retention periods (D10) and legal holds.

## Consequences
- **Positive:**
  - People who cannot write, or are not at ease writing, can tell their grievance in their own words, in any of the four languages.
  - No new storage, scanning or access rules: a voice note is evidence, with the same encryption, custody log and exclusions.
  - Metadata is removed before any member of staff hears the note.
- **Negative / risks (and mitigation):**
  - **Voice notes take staff time.** An officer must listen, and some notes need a translator. The translator queue already exists, a note is at most 5 minutes, and machine drafts for Amharic and Afaan Oromoo may come later under ADR-0012.
  - **A voice can identify an anonymous filer.** Point 5 warns them first and offers typing instead.
  - **FFmpeg parses untrusted input.** It runs only in the sandboxed, network-isolated scan worker (ADR-0011), on a pinned version that is kept patched.
  - **Recording quality varies on cheap phones.** The page lets the citizen play the note back before sending it.
- **Follow-ups (after acceptance, except the first):**
  - Now: make `intake.voice_notes` gate `kind=voice_note` on `/api/v1` and the website, with a test that it is refused while off (Q284).
  - Part a: WebM on the allow-list; the cleaned copy in the scan worker, with its length check and tests.
  - Part b: the recorder and the file field on A11 and A16, the anonymity warning, and lang keys in four languages (Harari from the translators).
  - Part c: staff play the cleaned copy on the case page's evidence list; the "voice note" label in the translator queue.
  - Update screen-index.md A11 and feature-matrix.md FM-008 to say what is built.

## Sources
- screen-index.md A11 and A16; feature-matrix.md FM-008 and FM-009; [language-ai.md](../01-research/language-ai.md) (ASR plans, the Harari rule, CPU estimate for one minute of audio).
- [MDN: MediaRecorder](https://developer.mozilla.org/en-US/docs/Web/API/MediaRecorder) (formats differ by browser; checked with `MediaRecorder.isTypeSupported`).
- [FFmpeg documentation, `-map_metadata`](https://ffmpeg.org/ffmpeg.html) (dropping metadata on re-encode).
- ADR-0006 (object store), ADR-0011 (upload pipeline), ADR-0012 (AI serving), ADR-0021 (pages work without JavaScript).
- `app/Domain/Evidence/EvidenceType.php`, `app/Domain/Evidence/EvidenceKind.php`, `app/Http/Controllers/Api/V1/CaseController.php` (what exists today).
