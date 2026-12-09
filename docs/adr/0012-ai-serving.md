# ADR-0012: AI serving: self-hosted Python inference sidecar, phased, system works without it

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin; client (licence questions, Q23)
- **Related:** ADR-0001, ADR-0005; research [`../01-research/language-ai.md`](../01-research/language-ai.md); brief §4.7 ("AI suggests, humans decide")

## Context
The brief asks for AI assistance to staff: routing and category suggestions, duplicates, spam flags, translation for staff, voice transcription, PII redaction preview, and summaries. These are suggestions only; staff make every decision.

Constraints found by the language-AI research:
- **Language coverage:** no model found supports **Harari** for speech recognition, translation or language identification ([language-ai.md §2.1, §1.6](../01-research/language-ai.md)).
- **Licences:** several of the strongest models for Amharic/Oromo carry non-commercial licences (NLLB-200, SeamlessM4T, MMS: CC-BY-NC 4.0) ([§6.3](../01-research/language-ai.md)).
- **Oromo dialect:** the Oromo spoken around Harar is Eastern Oromo (`hae`), while the translation models cover West Central Oromo (`gaz`).
- **Data residency:** citizen text may not leave Ethiopia (brief rule 5).

## Options considered
| Criterion (weight) | A. Self-hosted Python sidecar, phased (CPU-only MVP → 1 GPU in v1.1) | B. Foreign hosted LLM/MT API | C. Ethiopian hosted MT service (e.g. Lesan AI) | D. No AI at all |
|---|---|---|---|---|
| C1 Fit (20) | 4 — covers routing, duplicates, PII preview now; MT/ASR later | 5 — strongest models | 3 — MT only | 2 — manual triage only; misses §4.7 |
| C2 Security (15) | 4 — no citizen text leaves the cluster | 1 — whistleblower text sent abroad | 3 — third party holds text (residency unverified) | 5 |
| C3 LTS (10) | 4 — permissive open models, weights pinned in-country | 4 | 2 | 5 |
| C4 i18n (10) | 3 — Amharic medium, Oromo low–medium, Harari none | 4 — still no Harari | 4 | 3 |
| C5 Low bandwidth (10) | 5 — server-side | 3 — depends on international links | 3 | 5 |
| C6 In-country (10) | 5 | 1 | 3 | 5 |
| C7 Local devs (10) | 3 | 4 | 4 | 5 |
| C8 Team strength (15) | 4 — Python sidecar is new but small | 5 | 4 | 5 |
| **Score /100** | **80** | **70** | **65** | **84** |

**Reading the scores honestly:** "no AI" scores highest, because the criteria reward simplicity and do not weigh staff workload. The brief requires AI assistance (§4.7), so D is not acceptable as the end state. But the result is a useful warning. We take option A, shaped to stay close to D: small, optional, and switch-off-able.

## Decision
We will run AI as a **separate, self-hosted Python sidecar** (FastAPI). The Laravel queue calls it asynchronously. The design has seven rules.

1. **The system works fully with AI switched off.**
   - Every capability has its own kill switch (screen D13).
   - Every capability has a manual path.
   - AI never blocks intake or routing.

2. **MVP, CPU-only.** Two VMs with 16 vCPU and 64 GB each; this sizing is an estimate ([§6.2](../01-research/language-ai.md)).
   - **Routing and category suggestions:** multilingual-e5 or LaBSE embeddings, with a k-nearest-neighbour lookup over past cases (pgvector). Staff see the top three suggestions.
   - **Duplicate hints:** the same embeddings, limited to the same woreda and time window, plus a text hash.
   - **Spam:** rules plus a review queue. Nothing is ever auto-rejected.
   - **PII redaction preview:** regexes for Ethiopian phone numbers and Fayda numbers, plus a name list.
   - **Language ID:** GlotLID, used only as a hint.

3. **v1.1, one 24 GB GPU.**
   - **Translation for staff:** MADLAD-400 3B (Apache 2.0) via CTranslate2. NLLB only if the client's legal opinion clears CC-BY-NC.
   - **Voice-note transcription:** Ethio-ASR if its weight licence is confirmed; otherwise Omnilingual ASR (Apache 2.0).
   - **Benchmark first:** both are evaluated on in-region test sets before staff see any output.

4. **Later, shadow pilot only.** Summaries and draft replies with a small open LLM, e.g. Gemma 4 E4B (Apache 2.0). Native speakers review the output before any staff use.

5. **Harari.**
   - The language is taken from the citizen's own choice on the form, never guessed: Harari is likely to be misdetected as Amharic.
   - All Harari text and voice notes go to a **human translator queue**.
   - Machine output for Harari is never generated in MVP or v1.1, and never shown as authoritative.

6. **Weights and egress.**
   - Model weights are downloaded once, checksummed, and stored in an in-country artefact store.
   - Inference runs offline (`HF_HUB_OFFLINE=1`).
   - The sidecar has no outbound internet route.

7. **Governance.**
   - **Display:** the original text is always shown next to any machine output.
   - **Logging:** acceptance and rejection rates are logged per language.
   - **Evaluation and bias:** each language has an evaluation set, and bias is reported by language on screen D15.
   - **Retraining:** no retraining on citizen data without a DPIA entry.

## Consequences
- **Positive:**
  - The privacy rule is met.
  - Cost is low at MVP, with no GPU.
  - The core system does not depend on immature Ethiopian-language AI.
- **Negative:**
  - Quality is uneven: medium for Amharic, low to medium for Oromo, none for Harari. Staff must be trained not to over-trust suggestions.
  - A second runtime, Python, has to be operated.
- **Follow-ups:**
  - Licence questions go to the client's counsel (Q23), covering NC licences for a regional government service and the Ethio-ASR weights.
  - Build per-language evaluation sets, including Eastern Oromo, before go-live.
  - Fix the GPU procurement lead time for v1.1.

## Sources
- [`docs/01-research/language-ai.md`](../01-research/language-ai.md) (all model, licence and benchmark citations are there) — compiled 2026-12-09
- [Ethio-ASR, arXiv 2603.23654](https://arxiv.org/abs/2603.23654) — accessed 2026-12-09
- [CTranslate2](https://github.com/OpenNMT/CTranslate2), [GlotLID language list](https://github.com/cisnlp/GlotLID/blob/main/languages-v4.md), [Omnilingual ASR](https://github.com/facebookresearch/omnilingual-asr) — accessed 2026-12-09
