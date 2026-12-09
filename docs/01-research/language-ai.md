# Language AI for the Harari GMS: research note

Status: Phase 0 research draft · Date: 2026-12-09 · Owner: NLP research

All links were accessed on 2026-12-09.

**How sources were checked.** We downloaded and read the arxiv.org papers and the github.com files cited here. From this session we could not reach huggingface.co, wikipedia.org or dl.fbaipublicfiles.com. Claims that depend on those sites come from search-result snippets and are marked **(snippet)**. Anything we could not confirm is marked **unverified**. Numbers are copied from the source as printed. Nothing is rounded or extrapolated, except where a line is labelled as our own estimate.

---

## 0. Summary

- **No model in this review supports Harari (Gey Sinan, ISO 639-3 `har`)** for speech recognition, translation or language identification. Harari is missing from FLORES-200 (and so from NLLB), from the SeamlessM4T language table, from the 1,668 Omnilingual ASR languages, from the WAXAL corpus and from the GlotLID v4 labels. The only Harari trace we found is a small set of health documents in the pre-training data of SERENGETI. That model is licensed for research use only (§2.6, §3.1).
- **Amharic and Afaan Oromoo are usable, with caveats.** Open ASR now reaches roughly 23–26% WER on read or prompted speech ([Ethio-ASR](https://arxiv.org/abs/2603.23654)). Open MT reaches chrF++ of about 37–39 from English ([2309.07423](https://arxiv.org/abs/2309.07423)). That is good enough to *assist* staff. It is not good enough to be authoritative.
- **Licences are the hidden blocker.** Several of the strongest options (NLLB-200, SeamlessM4T, MMS, MasakhaNER, Tiny Aya) are **CC-BY-NC 4.0**. Before using any of them, the client's lawyers must say whether a regional government grievance service counts as "non-commercial". Permissive alternatives exist for most capabilities: Omnilingual ASR, MADLAD-400, multilingual-e5, LaBSE, AfroXLMR, Gemma 4 and Qwen3 (§6.3).
- **Recommendation.** For the MVP: embeddings-based routing and duplicate suggestions, rule-based spam flags, regex PII redaction and language identification. Translation and voice-note ASR come in v1.1, for Amharic, Oromo and English only. LLM summarisation comes later. **Harari text and Harari voice notes always go to a human translator queue.** Machine output is never shown as authoritative.

---

## 1. Speech-to-text (ASR)

### 1.1 Ethio-ASR (arXiv 2603.23654)

- **What it is.** Ethio-ASR is "a suite of multilingual CTC-based automatic speech recognition (ASR) models jointly trained on five Ethiopian languages: Amharic, Tigrinya, Oromo, Sidaama, and Wolaytta". It also does joint language identification. Submitted 24 March 2026 ([abstract](https://arxiv.org/abs/2603.23654)).
- **Training data.** The models are trained on the Ethiopian subset of the WAXAL corpus, about 190 hours per language ([paper, §5](https://arxiv.org/html/2603.23654v1)). WAXAL speech is image-prompted: speakers describe pictures, so it is not read text ([WAXAL paper](https://arxiv.org/abs/2602.02734)). Grievance voice notes will be a different domain.
- **Harari.** Not covered. The five languages are listed above.
- **Model sizes and WER on the WAXAL test set** ([paper, Table 3](https://arxiv.org/html/2603.23654v1)):

| Ethio-ASR variant | Params | Amharic | Oromo | Tigrinya | Avg (5 langs) |
|---|---|---|---|---|---|
| afrihubert | 94M | 30.95 | 27.57 | 42.42 | 35.08 |
| mms-300m | 300M | 30.19 | 26.41 | 41.62 | 33.99 |
| mms-1b | 1B | 26.14 | 23.69 | 37.63 | 31.20 |
| **w2v-bert-2.0** (best) | 600M | **22.92** | 24.44 | 35.22 | **30.48** |

- **Baselines on the same test set** ([Table 3](https://arxiv.org/html/2603.23654v1)): whisper-large-v3 148.60 average (above 100% means many insertions); seamless-m4t-v2-large 100.75; mms-1b-all 62.28; the best Omnilingual model, omniASR-llm-7b-v2, 32.21. The authors warn that Omnilingual was trained on a pre-release subset of WAXAL, so they "cannot rule out overlap" with the test split ([paper, §5](https://arxiv.org/html/2603.23654v1)).
- **Out-of-domain test (FLEURS)** ([Table 4](https://arxiv.org/html/2603.23654v1)): the w2v-bert-2.0 model gets **19.17% WER on Amharic** and **70.47% on Oromo**. In a native-speaker check, 36.1% of the FLEURS Oromo recordings were rated unintelligible, so the authors attribute much of the Oromo error to noisy test audio ([paper](https://arxiv.org/html/2603.23654v1)).
- **Language ID accuracy:** 99.83–99.92% across variants ([Table 5](https://arxiv.org/html/2603.23654v1)).
- **Bias.** The authors report "a consistent gender gap across models", largest in Tigrinya, where male WER exceeds female WER by about 18 points absolute ([paper](https://arxiv.org/html/2603.23654v1)).
- **Code and weights.** Code is at [github.com/badrex/Ethio-ASR](https://github.com/badrex/Ethio-ASR). Weights are in the Hugging Face collection `badrex/ethio-asr` ([cited in the paper](https://arxiv.org/html/2603.23654v1)).
- **Licence: unverified.** The GitHub repo has no LICENSE file; we checked and got a 404 for `LICENSE` on main ([repo](https://github.com/badrex/Ethio-ASR)). The paper text is CC BY-NC-ND 4.0, but that covers the paper, not the weights ([arXiv](https://arxiv.org/html/2603.23654v1)). The licences of the inputs differ:
  - AfriHuBERT encoder: CC-BY-NC-SA 4.0 ([paper](https://arxiv.org/html/2603.23654v1)).
  - MMS encoder: CC-BY-NC 4.0 ([paper](https://arxiv.org/html/2603.23654v1)).
  - w2v-BERT 2.0 encoder: MIT ([paper](https://arxiv.org/html/2603.23654v1); [Seamless repo licence section](https://github.com/facebookresearch/seamless_communication)).
  - WAXAL data: CC-BY-SA-4.0 according to the Ethio-ASR paper, but CC-BY-4.0 according to the WAXAL paper itself ([Ethio-ASR](https://arxiv.org/html/2603.23654v1); [WAXAL](https://arxiv.org/abs/2602.02734)).

  An independent reproduction lists CC-BY-NC-4.0 **(snippet)** ([boazsew/Ethio-ASR-w2v-bert-2.0-uf](https://huggingface.co/boazsew/Ethio-ASR-w2v-bert-2.0-uf)). A derivative Amharic model lists CC-BY-4.0 **(snippet)** ([SaarAI/Amharic-ASR-v1](https://huggingface.co/SaarAI/Amharic-ASR-v1)). **Action:** ask the authors to state the licence of the w2v-bert-2.0 checkpoint in writing before any production use.

### 1.2 Whisper and its Amharic and Oromo fine-tunes

- **Language support.** Whisper's tokenizer lists Amharic (`am`) and Somali (`so`). It has **no Oromo and no Harari** ([tokenizer.py](https://github.com/openai/whisper/blob/main/whisper/tokenizer.py)). Code and weights are under the MIT licence ([LICENSE](https://github.com/openai/whisper/blob/main/LICENSE)).
- **Zero-shot quality is unusable.** whisper-large-v3 scores 153.03% WER on Amharic and 128.65% on Oromo on WAXAL ([Ethio-ASR Table 3](https://arxiv.org/html/2603.23654v1)). The WAXAL authors found that zero-shot Amharic failures are mostly "wrong-script outputs (50.8% of utterances) and hallucinations (49.2%)" ([WAXAL](https://arxiv.org/abs/2602.02734)).
- **Amharic fine-tune.** "Whispering in Amharic" fine-tuned Whisper-small and reached 31.71% WER on the FLEURS test set, or 29.19% after homophone normalisation. On the BDU and Common Voice test sets it was much worse: 75.75% and 59.4% ([arXiv 2503.18485](https://arxiv.org/abs/2503.18485), Tables 2–4). Lesson: normalise Amharic homophones such as ሀ/ሐ/ኀ and ሰ/ሠ before scoring and before matching.
- **Oromo fine-tune.** The Sagalee dataset has 100 hours of crowd-sourced Oromo read speech. Fine-tuning Whisper on it gave **10.82% WER** ([arXiv 2502.00421](https://arxiv.org/abs/2502.00421)). This is the best Oromo number we found, but it is in-domain read speech.
- **WAXAL fine-tunes.** Fine-tuning whisper-large-v3 on WAXAL cut Oromo WER on Common Voice from 1.2567 to 0.3354 ([WAXAL](https://arxiv.org/abs/2602.02734)).
- **Community fine-tunes vary widely.** One public whisper-small Amharic FLEURS model reports about 103% WER **(snippet)** ([drmeeseeks/whisper-small-amet](https://huggingface.co/drmeeseeks/whisper-small-amet)). Do not adopt a community checkpoint without our own evaluation.

### 1.3 Meta MMS

- **Scope and licence.** MMS covers ASR in 1,107 languages with MMS-1B-L1107, or 1,162 with MMS-1B-all, and language identification in 4,017 languages. Code and weights are **CC-BY-NC 4.0** ([fairseq MMS README](https://github.com/facebookresearch/fairseq/tree/main/examples/mms)).
- **Quality.** On WAXAL, mms-1b-all gets 57.53% WER on Amharic and 41.53% on Oromo ([Ethio-ASR Table 3](https://arxiv.org/html/2603.23654v1)). It was trained on FLEURS, which covers Amharic and Oromo ([same paper](https://arxiv.org/html/2603.23654v1)).
- **Harari: unverified.** The per-language coverage page ([language_coverage_mms.html](https://dl.fbaipublicfiles.com/mms/misc/language_coverage_mms.html)) could not be reached from this session, and no search result confirmed `har`. Check offline: load the `mms-1b-all` processor and look for `har` in `processor.tokenizer.vocab.keys()`, as the [Transformers MMS docs](https://huggingface.co/docs/transformers/model_doc/mms) suggest **(snippet)**.

### 1.4 Meta Omnilingual ASR (successor to MMS)

- **Scope and licence.** It covers 1,600+ languages under **Apache 2.0** ([README](https://github.com/facebookresearch/omnilingual-asr); [paper](https://arxiv.org/abs/2511.09690)). The language list has `amh_Ethi`, `orm_Latn`, `som_Latn`, `tir_Ethi`, `sid_Latn` and `wal_Latn`. It has **no `har`** ([lang_ids.py](https://github.com/facebookresearch/omnilingual-asr/blob/main/src/omnilingual_asr/models/wav2vec2_llama/lang_ids.py), 1,668 entries checked).
- **Meta's own character error rates (CER).** For the 7B LLM-ASR model: Amharic 5.7% (188 training hours), Oromo 7.8% (98.5 h), Somali 6.1% (501.2 h) ([per-language CSV](https://github.com/facebookresearch/omnilingual-asr/blob/main/per_language_results_table_7B_llm_asr.csv)). These are CER, not WER.
- **Sizes and GPU memory** ([README](https://github.com/facebookresearch/omnilingual-asr)): CTC 300M needs about 2 GiB of GPU memory, CTC 1B about 3 GiB, and LLM 7B about 17 GiB. Figures are for BF16 on an A100 with 30-second clips.
- **Harari path.** The README says new languages can be added "with just a few paired examples". A zero-shot model, `omniASR_LLM_7B_ZS` (about 20 GiB of GPU memory), is provided for this ([README](https://github.com/facebookresearch/omnilingual-asr)). It is the most promising route to **experimental** Harari ASR. This is untested.

### 1.5 Seamless (SeamlessM4T v2)

- **Languages.** Amharic (`amh`), West Central Oromo (`gaz`) and Somali (`som`) are supported for speech and text input, but text output only. **Harari is not listed** ([M4T language table](https://github.com/facebookresearch/seamless_communication/blob/main/docs/m4t/README.md)).
- **Licence.** SeamlessM4T v1 and v2 are **CC-BY-NC 4.0**. The w2v-BERT 2.0 speech encoder is MIT ([repo licence section](https://github.com/facebookresearch/seamless_communication)).
- **Quality.** About 100% WER on all five Ethiopian languages in WAXAL ([Ethio-ASR Table 3](https://arxiv.org/html/2603.23654v1)). Not recommended for ASR.

### 1.6 Harari ASR

**We found none.** Harari is not among the WAXAL languages, which are Amharic, Tigrinya, Oromo, Sidama and Wolaytta for Ethiopia ([WAXAL](https://arxiv.org/abs/2602.02734)). It is also absent from Omnilingual ASR (§1.4), SeamlessM4T (§1.5) and Whisper (§1.2). A web search for Harari speech datasets returned only other languages, such as the Oromo [Sagalee](https://arxiv.org/abs/2502.00421) corpus. Harari has about 25,810 speakers, per the 2007 census as reported in [Wikipedia](https://en.wikipedia.org/wiki/Harari_language) **(snippet)**. It is written in Ethiopic script today, previously in Arabic script ([Omniglot](https://omniglot.com/writing/harari.htm) **(snippet)**). A community project page describes Harari as having "virtually zero digital infrastructure" ([harar.pages.dev](https://harar.pages.dev/), **(snippet, unverified project)**).

**Oromo dialect note.** The Oromo spoken around Harar is **Eastern Oromo (`hae`)** ([Glottolog](https://glottolog.org/resource/languoid/iso/hae) **(snippet)**). NLLB and Seamless model **West Central Oromo (`gaz`)** (§2). Expect some dialect mismatch, and make sure the evaluation sets contain Harar-area Oromo.

---

## 2. Machine translation

### 2.1 Does any model support Harari?

**No. We found no MT model or MT benchmark that supports Harari.**
- FLORES-200, the evaluation set and language list for NLLB, includes `amh_Ethi`, `gaz_Latn`, `som_Latn` and `tir_Ethi`, but **no Harari** ([FLORES-200 README](https://github.com/facebookresearch/flores/blob/main/flores200/README.md)).
- MADLAD-400 lists Amharic (`am`), Oromo (`om`), Somali (`so`) and Tigrinya (`ti`), but **no Harari** ([paper](https://arxiv.org/abs/2309.04662)).
- SeamlessM4T: no Harari (§1.5).
- HornMT, Lesan's benchmark, covers Afar, Amharic, English, Oromo, Somali and Tigrinya. **No Harari** ([HornMT](https://github.com/asmelashteka/HornMT)).

Because Harari and Amharic share the Ethiopic script, a model given Harari text will probably treat it as Amharic and produce fluent but wrong output. This is our inference and is untested. **Harari must never be sent to MT.**

### 2.2 NLLB-200 (Meta)

- **Sizes.** 54.5B MoE; 3.3B, 1.3B, and distilled 1.3B and 600M dense models. **Licence: CC-BY-NC 4.0**. The code is MIT ([NLLB README](https://github.com/facebookresearch/fairseq/tree/nllb); [paper](https://arxiv.org/abs/2207.04672)).
- **Quality, English to X, FLORES-200 devtest**, as reported by [Robinson et al. 2023](https://arxiv.org/abs/2309.07423), Table 11, for the 54.5B MoE model:

| Target | NLLB-MoE chrF++ | Google Translate chrF++ | GPT-3.5 zero-shot chrF++ |
|---|---|---|---|
| Amharic (`amh_Ethi`) | 39.4 | 42.0 | 10.0 |
| West Central Oromo (`gaz_Latn`) | 37.5 | 40.3 | 8.0 |
| Somali (`som_Latn`) | 43.0 | 43.7 | 29.4 |

  The small distilled models we would self-host will score lower than MoE. Their per-model metrics are linked from the [NLLB README](https://github.com/facebookresearch/fairseq/tree/nllb). We did not retrieve them. The GMS direction we need is X to English for staff, and those scores were not in the table we read (**unverified**).

### 2.3 MADLAD-400 (Google)

- **Size.** The release includes a 10.7B MT model "covering over 450 languages" ([abstract](https://arxiv.org/abs/2309.04662)). Checkpoints come in 3B, 7.2B and 10.7B MT sizes, plus an 8B LM ([GitHub](https://github.com/google-research/google-research/tree/master/madlad_400)).
- **Licence.** The Hugging Face port `google/madlad400-3b-mt` is **Apache 2.0** **(snippet)** ([model card](https://huggingface.co/google/madlad400-3b-mt)).
- **Data audit.** The authors' audit rated the Amharic data "good (r1: ok)", Oromo "ok" and Somali "good" ([paper appendix](https://arxiv.org/abs/2309.04662)).
- **Serving.** It can be served on CPU with CTranslate2, which lists MADLAD-400 as a supported model ([CTranslate2 README](https://github.com/OpenNMT/CTranslate2)).
- **Quality.** We found no MADLAD chrF++ numbers for `amh` or `gaz` (**unverified**). We must benchmark it ourselves on HornMT (§7.2).

### 2.4 SeamlessM4T v2 for text translation

It handles Amharic, Oromo (`gaz`) and Somali text in both directions, but is CC-BY-NC 4.0 (§1.5). It offers no licence advantage over NLLB.

### 2.5 Lesan AI (Ethiopian company)

- **What it is.** An MT system for "Tigrinya, Amharic and English", built with a custom Ethiopic OCR and back-translation. Its human evaluation reported that it outperforms Google Translate and Microsoft Translator ([Hadgu et al., NeurIPS 2021 demo](https://arxiv.org/abs/2112.08191)). That is the company's own evaluation.
- **Oromo.** A 2020 article said Afaan Oromoo would launch later **(snippet)** ([Shega](https://shega.co/news/machine-translation-startup-lesan-is-making-web-content-available-in-ethiopian-languages)). Whether it is live now is **unverified**.
- **Self-hosting.** Lesan is a hosted service. Whether it can be installed on-premise, and where its servers are located, is **unverified**. Treat it as an external API that needs an ADR, a DPIA entry and client approval. It could also be a partner for an on-premise Harari and Oromo project.
- **HornMT.** Lesan's multi-way news benchmark in 6 languages is licensed **CC-BY 4.0** ([HornMT](https://github.com/asmelashteka/HornMT)). It is a ready-made evaluation set for Amharic and Oromo to English.

### 2.6 Notes on quality

- About 37–42 chrF++ (§2.2) means the gist usually comes through, but names, negation, numbers and place names are often wrong. Staff must always see the original, which the brief already requires.
- LLMs are not a shortcut. Zero-shot GPT-3.5 scored chrF++ 10.0 into Amharic and 8.0 into Oromo ([2309.07423](https://arxiv.org/abs/2309.07423)). Small open LLMs are unlikely to do better (§4).

---

## 3. Classification and embeddings (routing, duplicates, spam)

### 3.1 Candidate models

| Model | Ethiopian languages covered | Licence | Notes |
|---|---|---|---|
| XLM-R ([paper](https://arxiv.org/abs/1911.02116)) | 100 languages, including Amharic, Oromo and Somali according to the [AfroXLMR paper table](https://arxiv.org/abs/2204.06487) | MIT ([fairseq LICENSE](https://github.com/facebookresearch/fairseq/blob/main/LICENSE)) | Base for most of the models below |
| AfroXLMR ([paper](https://arxiv.org/abs/2204.06487)) | Adapted to 17 African languages, including Amharic, Oromo and Somali | MIT **(snippet)** ([HF](https://huggingface.co/Davlan/afro-xlmr-large)) | Strong on news-topic and sentiment classification |
| AfriBERTa ([repo](https://github.com/castorini/afriberta)) | 11 languages, including Afaan Oromoo, Amharic, Somali and Tigrinya | MIT **(snippet)** ([HF](https://huggingface.co/castorini/afriberta_large)) | Small, about 126M params **(snippet)** |
| SERENGETI ([paper](https://arxiv.org/abs/2212.10785)) | 517 African languages. Its list includes `har` "Harari" (labelled Latin script) and `amh`, `gaz`, `orm`, `som` ([supported-languages.txt](https://github.com/UBC-NLP/serengeti/blob/main/supported-languages.txt)) | Code Apache 2.0, but weights are "exclusively for research"; commercial use needs the authors' permission ([README](https://github.com/UBC-NLP/serengeti)) | **The only model we found with any Harari text in pre-training**: health documents in Harari ([README](https://github.com/UBC-NLP/serengeti)). Likely tiny. Not usable without the authors' permission. |
| LaBSE ([paper](https://arxiv.org/abs/2007.01852)) | 109 languages, "including three Ethiopian languages" ([EthioLLM](https://arxiv.org/abs/2403.13737)); which three is **unverified** | Apache 2.0 **(snippet)** ([HF](https://huggingface.co/sentence-transformers/LaBSE)) | Built for cross-lingual sentence similarity, so good for cross-language duplicate detection |
| multilingual-e5 ([report](https://arxiv.org/abs/2402.05672)) | 100 languages from XLM-R; "low-resource languages may see performance degradation" **(snippet)** ([HF](https://huggingface.co/intfloat/multilingual-e5-large)) | MIT **(snippet)** | Sizes small, base and large; large is about 560M **(snippet)** |
| RoBERTa-Base-Amharic-Embed ([arXiv 2505.19356](https://arxiv.org/abs/2505.19356)) | Amharic only | **unverified** | 110M params. +17.6% relative MRR@10 over Arctic Embed 2.0 on Amharic retrieval **(snippet)** |
| EthioLLM ([paper](https://arxiv.org/abs/2403.13737)) | Amharic, Ge'ez, Afan Oromo, Somali, Tigrinya, English | **unverified** ([repo](https://github.com/EthioNLP/EthioLLM)) | Includes the Ethiobenchmark task sets |

### 3.2 Datasets for Amharic and Oromo

- **MasakhaNEWS:** news-topic classification in 16 languages, including Amharic (1,311 train), Oromo (1,015), Somali (1,021) and Tigrinya (947) ([repo](https://github.com/masakhane-io/masakhane-news); [paper](https://arxiv.org/abs/2304.09972)). The paper reports that "with as little as 10 examples per label" few-shot PET reached 86.0 F1, against 92.6 for full supervision ([abstract](https://arxiv.org/abs/2304.09972)). That is good news for routing with few labels.
- **AfriSenti:** Twitter sentiment in 14 languages, including Amharic, Oromo and Tigrinya. **CC-BY 4.0** ([repo](https://github.com/afrisenti-semeval/afrisent-semeval-2023); [paper](https://arxiv.org/abs/2302.08956)). It can help pre-train an abusive or angry-tone flag, though tone is not abuse.
- **HornMT** (§2.5): CC-BY 4.0, with 12 news categories in its metadata ([HornMT](https://github.com/asmelashteka/HornMT)).
- **Harari:** we found no labelled datasets.
- None of these are grievances. **Our own labelled grievances are the real training set.**

### 3.3 Approach for routing with little labelled data

1. **Day one (no labels):** staff route manually. The system logs every routing decision (category, office) with the text. Each logged decision is a free label.
2. **Embeddings + kNN (MVP):** embed each new grievance with multilingual-e5 or LaBSE. Retrieve the *k* most similar past cases and suggest the top 3 categories and offices with their vote share. Show the similar cases so staff can see why. This needs no training, keeps improving as labels accumulate, and works across languages because the embeddings are multilingual ([LaBSE](https://arxiv.org/abs/2007.01852); [mE5](https://arxiv.org/abs/2402.05672)). A simple rule-based keyword map (for example "water", "ውሃ", "bishaan") can seed suggestions before there is any history.
3. **Few-shot fine-tune (v1.1):** once each category has about 10–50 labels per language (our judgement, based on the MasakhaNEWS few-shot result above), train a SetFit-style classifier ([SetFit](https://arxiv.org/abs/2209.11055)) or fine-tune AfroXLMR ([paper](https://arxiv.org/abs/2204.06487)). Compare it with kNN on a held-out set per language and ship only if it wins.
4. **Active learning:** each week, sample for staff review (a) the cases where the model was least confident and (b) the cases where staff overrode the suggestion. Label those first.
5. **Duplicates:** cosine similarity on embeddings, restricted to the same woreda and kebele and a time window, plus a near-exact text hash. Only *suggest* a link; a person decides. Cross-language duplicates (the same issue reported in Amharic and Oromo) are one reason to choose LaBSE.
6. **Spam and abuse (MVP):** rules first: rate limits per phone or device, repeated identical text, link and URL density, empty or too-short text. An ML abuse flag comes later, trained on our own reviewed cases. **Never auto-reject.** Flagged items go to a review queue, because angry language from a citizen with a real grievance is not abuse.

---

## 4. Small self-hostable LLMs (summarisation, redaction help)

| Model | Amharic | Oromo | Licence | Evidence |
|---|---|---|---|---|
| Gemma 4 (E2B, E4B, 26B MoE, 31B) | Trained on "over 140 languages"; whether Amharic and Oromo are included is **unverified** | **Apache 2.0** ([Google OSS blog](https://opensource.googleblog.com/2026/03/gemma-4-expanding-the-gemmaverse-with-apache-20.html); [Google blog](https://blog.google/innovation-and-ai/technology/developers-tools/gemma-4/)) | No Amharic summarisation result found |
| Qwen3 | 119 languages are claimed, but Amharic, Oromo and Somali are **not** in its evaluated Belebele set (Afro-Asiatic there is Hebrew, Arabic varieties and Maltese) ([tech report, Table 36](https://arxiv.org/abs/2505.09388)) | not listed | Apache 2.0 ([Qwen3 repo](https://github.com/QwenLM/Qwen3)) | Weak evidence for Ethiopian languages |
| Llama 3.1 / 3.x | Not officially supported. The 8 supported languages are English, German, French, Italian, Portuguese, Hindi, Spanish and Thai **(snippet)** ([NVIDIA model page](https://docs.api.nvidia.com/nim/reference/meta-llama-3_1-8b)) | No | Llama Community Licence | Not recommended |
| Tiny Aya (3.35B) | **Yes**: Amharic is in its 70 training languages ([paper](https://arxiv.org/abs/2603.11510)) | **No** (not in its African list) | **CC-BY-NC 4.0** **(snippet)** ([Cohere docs](https://docs.cohere.com/docs/tiny-aya); [HF](https://huggingface.co/CohereLabs/tiny-aya-base)) | Best small Amharic option on paper; licence blocks it until legal review |
| Aya 101 (13B, mT5-based) | Yes: Amharic is listed as a "Low" resource language ([paper](https://arxiv.org/abs/2402.07827)) | **unverified** | Apache 2.0 ([paper](https://arxiv.org/abs/2402.07827)) | Older (2024) and large for its quality |
| Walia-LLM | Amharic: Llama-2-Amharic instruction-tuned on Amharic task data ([arXiv 2402.08015](https://arxiv.org/abs/2402.08015); EMNLP Findings 2024) | No | Inherits Llama 2 terms (**unverified** in detail) | **It is real.** Research model; "promising results" on some tasks ([abstract](https://arxiv.org/abs/2402.08015)) |

**Quality caveats**
- AfroBench, which covers 64 African languages, finds "large gaps in performance between high-resource languages, such as English, and African languages across most tasks" ([abstract](https://arxiv.org/abs/2311.07978)).
- A 2025 study of summarisation in less-resourced languages with Gemma-3 27B and Llama-3.3 70B warns that LLM-as-judge "may be less reliable on less-resourced languages" **(snippet)** ([arXiv 2512.24410](https://arxiv.org/abs/2512.24410)). We cannot use an LLM to grade an LLM's Amharic summaries. Native-speaker review is needed.
- Summaries can drop or invent facts such as names, dates, amounts and places. For grievances this is a due-process risk.

**Recommendation.** Use **no LLM summarisation in the MVP.** In v1.1 or later, pilot "summarise to English for staff" on Amharic and Oromo with Gemma 4 E4B (Apache 2.0), or Tiny Aya if the licence is cleared. Run it in shadow mode first, evaluated by native-speaker staff. Never summarise Harari. LLMs are **not** the primary PII redactor (§5).

---

## 5. PII redaction preview for Ethiopic script

**Approach.** Use deterministic rules first, then optional NER. The citizen and staff see a *preview* of what will be masked before anything is shared outside the case team. A pattern-plus-recogniser framework such as Microsoft Presidio (MIT, [repo](https://github.com/microsoft/presidio)) can host the custom recognisers below. That it handles Ethiopic text well is **unverified**; test it.

### 5.1 NER datasets

- **MasakhaNER 1.0** includes **Amharic**. **MasakhaNER 2.0 drops Amharic**, and **neither includes Oromo**. The dataset licence is **CC-BY-NC 4.0** ([repo README](https://github.com/masakhane-io/masakhane-ner); [paper](https://arxiv.org/abs/2103.11811)). A multilingual AfroXLMR NER model is published ([same README](https://github.com/masakhane-io/masakhane-ner)), but the 20 languages it covers are those of MasakhaNER 2.0, without Amharic.
- **EthioLLM** includes an Amharic NER benchmark built from existing public NER data ([paper](https://arxiv.org/abs/2403.13737)). Its licence is **unverified**.
- **Oromo NER:** Addis Ababa University theses report annotated corpora (about 93% F-score, Bi-LSTM-CRF) **(snippet)** ([AAU thesis](https://etd.aau.edu.et/items/2b8a9432-d510-4e04-ad7a-faa964fdf4bb)). We found no public download. The LDC LORELEI Oromo pack has about 50,000 words annotated for entities and is licensed through LDC **(snippet)** ([LDC2020T11](https://catalog.ldc.upenn.edu/docs/LDC2020T11/README.txt)).
- **Harari NER:** none found.

### 5.2 Regexes (Python `re`, after Unicode NFC normalisation)

**Ethiopian phone numbers.** Ethiopia is +251, with 9-digit national numbers and trunk prefix 0. Mobile numbers start with 9 (Ethio telecom) or 7 (Safaricom), and libphonenumber also accepts `80` and `81` ([libphonenumber metadata](https://github.com/google/libphonenumber/blob/master/resources/PhoneNumberMetadata.xml); [ITU](https://www.itu.int/oth/T0202000044)). Safaricom Ethiopia was given the `07` block **(snippet)** ([Addis Fortune](https://addisfortune.news/?p=21096)). Harar landlines are under trunk code 025, for example 025 666 XXXX ([libphonenumber](https://github.com/google/libphonenumber/blob/master/resources/PhoneNumberMetadata.xml); [Wikipedia](https://en.wikipedia.org/wiki/Telephone_numbers_in_Ethiopia) **(snippet)**).

```python
import re
# Mobile: +251 9x/7x..., 00251..., 09x..., 07x..., or bare 9x/7x (9 digits).
# Allows spaces, dots or hyphens between digit groups.
ET_MOBILE = re.compile(
    r"(?<!\d)(?:(?:\+|00)251[\s.-]?|0)?(?:9|7|8[01])\d(?:[\s.-]?\d){7}(?!\d)"
)
# Broad: any Ethiopian national number (mobile or landline such as 025 666 1234).
# Over-redacts on purpose. Use it for the preview, then let staff un-mask.
ET_ANY_PHONE = re.compile(
    r"(?<!\d)(?:(?:\+|00)251[\s.-]?|0)[1-9]\d(?:[\s.-]?\d){7}(?!\d)"
)
```

**Fayda (national ID) number.** The FIN is a **12-digit** number ([id.gov.et](https://id.gov.et/) **(snippet)**; [Wikipedia](https://en.wikipedia.org/wiki/Fayda_ID) **(snippet)**). Some relying parties call the number a "FAN" **(snippet)** ([bank verification page](https://verifayda.ahadubank.com/)). Whether a separate 16-digit alias or a check digit exists is **unverified**. Ask NIDP during eSignet onboarding (open question Q14 in [00-open-questions.md](../00-open-questions.md)).

```python
# 12 digits, optionally in groups of 4 separated by space or hyphen.
# The lookbehind also rejects "+", so +251256661234 is left to the phone pattern.
# Run the phone patterns first, then this one on the remaining text.
FAYDA_FIN = re.compile(r"(?<![\d+])\d{4}[\s-]?\d{4}[\s-]?\d{4}(?!\d)")
# Raise confidence when a keyword is nearby (within about 30 characters):
FAYDA_CONTEXT = re.compile(
    r"(fayda|ፋይዳ|FIN|FAN|መታወቂያ|eenyummaa)", re.IGNORECASE
)
```

The Amharic and Oromo keywords above are our own drafts. A native speaker must review them, as for open question Q04. Also redact: emails (standard pattern), the GMS receipt codes (16-character Crockford base32, see assumption A10 in [00-assumptions.md](../00-assumptions.md)), bank account numbers (a run of 10 or more digits) and exact house numbers next to a kebele name.

**Names** are the hard part in Ethiopic script, because there is no capitalisation cue. For the MVP, use a gazetteer: staff and official names from the org directory (Q07), plus a list of common Ethiopian given names supplied by the client. NER comes in v1.1 for Amharic. Oromo and Harari names rely on the gazetteer and human review.

---

## 6. Serving and hardware

### 6.1 Inference servers (all self-hostable, all permissive)

| Tool | Use | Licence |
|---|---|---|
| [CTranslate2](https://github.com/OpenNMT/CTranslate2) | MT on CPU or GPU with int8. Supports NLLB, M2M-100, MADLAD-400, Whisper and XLM-RoBERTa encoders ([README](https://github.com/OpenNMT/CTranslate2)) | MIT ([LICENSE](https://github.com/OpenNMT/CTranslate2/blob/master/LICENSE)) |
| [faster-whisper](https://github.com/SYSTRAN/faster-whisper) | Whisper-family ASR. "Up to 4 times faster than openai/whisper" ([README](https://github.com/SYSTRAN/faster-whisper)) | MIT ([LICENSE](https://github.com/SYSTRAN/faster-whisper/blob/master/LICENSE)) |
| [whisper.cpp](https://github.com/ggml-org/whisper.cpp) | Whisper on CPU | MIT ([LICENSE](https://github.com/ggml-org/whisper.cpp/blob/master/LICENSE)) |
| [llama.cpp](https://github.com/ggml-org/llama.cpp) | Quantised LLMs (GGUF) on CPU or small GPU | MIT ([LICENSE](https://github.com/ggml-org/llama.cpp/blob/master/LICENSE)) |
| [vLLM](https://github.com/vllm-project/vllm) | High-throughput LLM serving. Supports NVIDIA, AMD and Intel GPUs and x86/ARM CPUs ([README](https://github.com/vllm-project/vllm)) | Apache 2.0 ([LICENSE](https://github.com/vllm-project/vllm/blob/main/LICENSE)) |
| [Hugging Face Transformers](https://github.com/huggingface/transformers) | CTC ASR (Ethio-ASR, MMS, Omnilingual), NER, classifiers | Apache 2.0 |
| [sentence-transformers](https://github.com/UKPLab/sentence-transformers) / [text-embeddings-inference](https://github.com/huggingface/text-embeddings-inference) | Embeddings | Apache 2.0 |
| [GlotLID](https://github.com/cisnlp/GlotLID) | Text language ID. 2,060 labels, including `amh_Ethi`, `gaz_Latn`, `hae_Latn` and `som_Latn`, but **no `har`** ([languages-v4.md](https://github.com/cisnlp/GlotLID/blob/main/languages-v4.md)) | Apache 2.0 plus notices ([README](https://github.com/cisnlp/GlotLID)) |

Note: Ethio-ASR and Omnilingual CTC models are wav2vec2-style CTC models, not Whisper. They run under Transformers or fairseq2, not faster-whisper ([Ethio-ASR repo](https://github.com/badrex/Ethio-ASR); [Omnilingual README](https://github.com/facebookresearch/omnilingual-asr)).

**Data residency.** Download model weights once and copy them to an in-country artefact store. Run with Hugging Face Hub offline mode, and make no outbound calls at inference time. No citizen text leaves the in-country cluster.

### 6.2 Hardware sizing (our estimates; load-test before buying)

Reference points: faster-whisper int8 transcribed 13 minutes of audio with Whisper *small* in 1m42s on 8 CPU threads, using 1,477 MB of RAM ([README](https://github.com/SYSTRAN/faster-whisper)). Whisper large-v2 int8 on an 8 GB RTX 3070 Ti took 59s using 2,926 MB of GPU memory ([same](https://github.com/SYSTRAN/faster-whisper)). Omnilingual CTC 1B needs about 3 GiB of GPU memory and LLM 7B about 17 GiB ([README](https://github.com/facebookresearch/omnilingual-asr)).

| Profile | Fits | Suggested spec (estimate) |
|---|---|---|
| **A. CPU-only (MVP)** | Embeddings (e5 base or large, LaBSE), kNN, GlotLID, regex PII, rules. Optional low-volume MT with a 600M–3B model under CTranslate2 int8, as an asynchronous job | 2 VMs × 16 vCPU, 64 GB RAM, no GPU. Embedding a grievance on CPU takes well under a second (estimate) |
| **B. One GPU (v1.1)** | All of A, plus CTC ASR (300M–1B) for voice notes, MADLAD-3B or NLLB-1.3B MT, and one 4B-class LLM (quantised) for a summarisation pilot | 1 × 24 GB data-centre GPU (L4 class), 16–32 vCPU, 128 GB RAM. A 48 GB GPU is needed only for 7B ASR or 7B+ LLMs |
| **C. Later** | Harari experiments (zero-shot ASR at about 20 GiB, fine-tuning) | Training can run on rented in-country GPU time if available, or on the client's GPU host. No citizen data is used without consent |

CPU-only ASR for a 1-minute voice note is feasible but slow (estimate: tens of seconds). Asynchronous processing is acceptable because staff read the transcript later.

### 6.3 Licence summary

- **Permissive (OK to deploy):** Whisper (MIT), Omnilingual ASR (Apache 2.0), MADLAD-400 3B (Apache 2.0, snippet), XLM-R (MIT), AfroXLMR (MIT, snippet), AfriBERTa (MIT, snippet), LaBSE (Apache 2.0, snippet), multilingual-e5 (MIT, snippet), Gemma 4 (Apache 2.0), Qwen3 (Apache 2.0), Aya 101 (Apache 2.0), GlotLID (Apache 2.0), plus all the serving tools in §6.1.
- **Non-commercial (needs a legal opinion):** NLLB-200, SeamlessM4T, MMS (all CC-BY-NC 4.0); MasakhaNER data (CC-BY-NC 4.0); Tiny Aya (CC-BY-NC, snippet).
- **Research-only:** SERENGETI weights.
- **Unclear:** Ethio-ASR weights, EthioLLM, the Amharic retrieval embeddings, Walia-LLM.

---

## 7. Governance

### 7.1 Principles

1. **Assist, never decide.** Every AI output is a *suggestion*, clearly labelled "Machine suggestion" in the staff console. A named officer accepts, edits or rejects it, and that action is logged. No AI output changes case status, SLA clocks or routing on its own.
2. **The original is always shown** next to any translation, transcript or summary, and the original is the record.
3. **Citizens never see machine output as official.** No machine-translated reply is sent to a citizen without human review.
4. **No foreign APIs** for citizen text without an ADR, a DPIA entry and client approval. This is the same rule as the Telegram question Q12 under PDPP 1321/2024 ([00-open-questions.md](../00-open-questions.md)).

### 7.2 Evaluation sets per language (before any capability is switched on)

| Capability | Minimum evaluation set per language (our proposal) | Metric | Public starting point |
|---|---|---|---|
| Routing | 300 real, staff-labelled grievances (synthetic until go-live) | top-3 accuracy, macro-F1 | MasakhaNEWS for a sanity check ([repo](https://github.com/masakhane-io/masakhane-news)) |
| Duplicates | 200 labelled pairs | precision at the suggestion threshold | none |
| MT (X to English) | 500 sentences from grievances, translated by professionals | chrF++, plus a 1–5 adequacy score by staff | HornMT ([repo](https://github.com/asmelashteka/HornMT)), FLORES-200 ([README](https://github.com/facebookresearch/flores/blob/main/flores200/README.md)) |
| ASR | 1 hour of consented voice notes, balanced by gender and including Harar-area Oromo (`hae`) | WER and CER after homophone normalisation | WAXAL ([paper](https://arxiv.org/abs/2602.02734)), Sagalee ([paper](https://arxiv.org/abs/2502.00421)) |
| PII | 300 annotated grievances | recall first (a missed phone number is worse than an extra mask) | MasakhaNER Amharic (NC licence) |

Results are always reported **per language and per gender**, never only as a single average, because averages hide the gaps documented in [Ethio-ASR](https://arxiv.org/html/2603.23654v1) and [AfroBench](https://arxiv.org/abs/2311.07978).

### 7.3 Bias by language and the Harari risk

- **Expected quality gap:** English > Amharic > Oromo, and no Harari support at all (§1, §2). Do not let model quality decide which grievances get fast attention. SLA clocks run on submission time, not on whether AI could process the case.
- **Harari misidentification.** No text language-ID model has a Harari label (GlotLID v4 has none, §6.1). Ethiopic-script Harari will probably be detected as Amharic and then mistranslated (our inference). So **language is taken from the citizen's choice on the form** (UI language or an explicit "language of this grievance" field), not from automatic detection.
- **The poor-experience risk.** If Harari grievances get machine output that is fluent but wrong, Harari speakers will be served worse in their own region. Harari is an official language of the region, and that would undermine trust.
- **Recommendation (firm):** all Harari text and Harari voice notes go to a **human translator queue** with its own SLA. The queue shows the original and the translator's rendering, and nothing machine-generated. Machine output for Harari is **never** presented as authoritative, and in the MVP and v1.1 it is not generated at all. The Amharic fallback for Harari *UI strings* (assumption A05) stays a UI fallback only; it does not apply to translating citizen text.
- **Long-term fix:** with consent, build a Harari parallel and speech corpus from the translator queue and from public-domain regional documents. With it, evaluate Omnilingual zero-shot ASR (§1.4) and fine-tune an MT model. Partner with Haramaya University, Lesan or Masakhane-style community efforts. The partner suggestions are ours; no source was consulted for them.

### 7.4 Kill switches and logging

- **Feature flags per capability *and* per language.** Examples: `ai.translate.om=false`, `ai.asr.am=true`. An admin can turn one off instantly with no deploy. There is also an automatic switch-off if the weekly staff override rate for a capability and language goes above a set threshold (for example, staff reject more than 50% of routing suggestions).
- **Log for every suggestion:** model name and version hash, capability, language, timestamp, a reference to the case, the suggestion and its score, and the staff action (accepted, edited or rejected) with the final value. **Do not** copy citizen text into model logs. Reference the case record, which has its own retention rules (Q11).
- **Model registry:** pin every model by checksum, keep its licence record, and store the evaluation report that justified switching it on.
- **Quarterly review** of per-language metrics, override rates and complaints that mention AI, shared with the client.

---

## 8. Recommendations per capability

| Capability | Phase | Model candidate(s) | Languages | Confidence | Key condition |
|---|---|---|---|---|---|
| Language tagging | **MVP** | The citizen's declared language. GlotLID ([repo](https://github.com/cisnlp/GlotLID)) only as a mismatch warning | am, om, en (+so) | High | Harari is never auto-detected |
| Category and office routing suggestions | **MVP** | multilingual-e5 or LaBSE embeddings + kNN; keyword seed map | am, om, en | Medium (low until about 300 labels per language) | Top-3 shown with the similar cases |
| Routing classifier upgrade | v1.1 | SetFit on e5/LaBSE, or fine-tuned AfroXLMR | am, om, en | Medium | Must beat kNN on held-out data |
| Duplicate detection | **MVP** | Same embeddings + same woreda and time window + text hash | all (Harari by exact or near-exact text only) | Medium | Suggest links only |
| Spam and abuse flag | **MVP** (rules); Later (ML) | Rate limits and heuristics; later a classifier on reviewed cases (AfriSenti for pre-training) | all (rules) | Medium (rules), Low (ML) | Never auto-reject |
| PII redaction preview | **MVP** (regex + gazetteer); v1.1 (Amharic NER) | Regexes in §5.2; AfroXLMR NER on MasakhaNER Amharic if the NC licence is cleared | all (regex); am (NER) | High for phone and ID; Low for names | Preview only; a person confirms |
| Translation for staff | **v1.1** | MADLAD-400 3B (Apache 2.0) via CTranslate2; NLLB-200 1.3B/600M if the NC licence is cleared. Benchmark both on HornMT and our own set | om→en, am→en (en→am/om only for staff drafts) | Medium (am), Low–Medium (om) | Original always shown; **Harari to the human translator queue** |
| Voice-note transcription | **v1.1** | Ethio-ASR w2v-bert-2.0 (if licence confirmed) or Omnilingual CTC 1B v2 (Apache 2.0); Sagalee-style Whisper fine-tune for Oromo as a challenger | am, om (+so via Omnilingual later) | Medium | Own 1-hour evaluation set per language; **Harari voice notes to a human listener** |
| Summarisation | Later (shadow pilot in v1.1) | Gemma 4 E4B (Apache 2.0); Tiny Aya if licence cleared | en, am (om unverified) | Low | Native-speaker review; never Harari |
| Any Harari AI | Later | Consented corpus first; Omnilingual zero-shot ASR experiment; SERENGETI only with the authors' permission | har | Low | Human translator queue remains the default |

---

## 9. Open items arising from this research

1. Ethio-ASR weight licence: ask the authors.
2. Legal opinion: do CC-BY-NC 4.0 models (NLLB, Seamless, MMS, Tiny Aya) count as "non-commercial" use for a regional government service?
3. Fayda number format: is it 12 digits only, or is there also a 16-digit alias and a check digit? Ask NIDP (links to Q14).
4. MMS coverage for `har`: check the tokenizer vocabulary offline.
5. Harari translator queue: staffing and SLA (links to Q03).
6. Is Lesan willing to deploy on-premise in Ethiopia, and does it plan Oromo or Harari support?
