# ADR-0031: The mobile app ships after the first release; the citizen web site and SMS carry the launch

- **Status:** Proposed (2026-12-13). Needs `obssa`'s acceptance. The client agreed to the change of launch scope on 2026-12-13 (Q222, answered). It supersedes only the **timing** in ADR-0009: the technology choice (React Native with Expo, built locally) stands.
- **Date:** 2026-12-13
- **Deciders:** Obssa
- **Related:** ADR-0009, ADR-0021, ADR-0027; feature matrix FM-002, FM-095–FM-099; screens B01–B14; threat-model.md TM-9.1, TM-9.2; notifications.md §2; Q20, Q222

## Context
The feature matrix puts the Android app in the MVP (FM-002, FM-095–FM-099), as confirmed at Gate D and Gate 0. No app code exists yet: Phase 1B built the backend, both web panels and the citizen API, and the app is Phase 2 work.

The owner, `Obssah`, asked on 2026-12-13 to move the app after the first release, so the launch is not held back by a third client.

What already covers the app's jobs at launch:
- **The citizen web site** (ADR-0021) is installable, with a service worker, offline drafts and an outbox. Filing, tracking, messages, appeals and ratings all work there and on `/api/v1`.
- **SMS** (content-free notices and OTP) and **desk filing** (C14, ADR-0027) reach citizens without a smartphone.
- **`/api/v1`** with its OpenAPI 3.1 contract, the AsyncAPI contract, the app-strings endpoint and the push sender are built, so the app can be added later with no server change.

What the app gives that the web site does not:
- an app lock (PIN or biometric) and screenshot protection, which TM-9.1 relies on for a shared phone;
- push that works when the browser is closed (Web Push is v1.1 in notifications.md §2);
- background, resumable uploads on poor connections.

## Options considered
| Criterion (weight) | A. Keep the app in the MVP (ADR-0009 as written) | B. Launch with the web site, SMS and desk filing; ship the app as v1.1, with web-side shared-phone protections at launch | C. Drop the app; web site only |
|---|---|---|---|
| C1 Fit (20) | 4 — every channel at launch, as Gate D planned | 4 — every MVP journey works on the web, SMS and the desk; the app follows | 2 — no app lock or background upload, ever |
| C2 Security (15) | 5 — app lock and screenshot protection from day one (TM-9.1) | 3 — shared-phone risk carried by web measures until v1.1 | 2 — the shared-phone risk stays |
| C3 LTS (10) | 4 — a third client to maintain from launch | 5 — one fewer client to maintain until v1.1 | 5 |
| C4 i18n (10) | 4 | 4 | 4 |
| C5 Low bandwidth (10) | 3 — an APK to download before filing | 4 — the installable site loads on demand | 4 |
| C6 In-country (10) | 4 — FCM is a cross-border transfer needing consent (DPIA) | 4 — SMS and in-app notices only at launch | 5 |
| C7 Local devs (10) | 2 — needs a React Native build and test pipeline before launch | 5 — no new pipeline before launch | 5 |
| C8 Team strength (15) | 2 — two people are already building both sites | 5 — the team finishes what it has | 5 |
| **Score /100** | **71** | **84** | **75** |

## Decision
We will **launch without the mobile app** and ship it as **v1.1**, after the first release:
- **FM-002 and FM-095–FM-099 move from MVP to v1.1.** FM-100 (direct APK) stays v1.1.
- **ADR-0009 stands for the technology.** When the app starts, it is built in React Native with Expo, locally, against the existing `/api/v1`.
- **The Phase 1B app spike** (Ge'ez rendering, `FLAG_SECURE`, resumable upload, app size on a low-end Android phone) moves to the start of the app's work. It should run early, so the native Kotlin fallback in ADR-0009 is decided before the app is built.
- **Until the app ships, the citizen web site carries the shared-phone protections** for TM-9.1, to be built before launch:
  - a short idle timeout on pages that show a case, and the case's content cleared from the page and the service worker when it ends;
  - a visible "leave quickly" control on case pages that replaces the page with a neutral one and removes it from the tab's history;
  - discreet mode on by default for the `sensitive` and `sea_sh` categories (already in notifications.md §3).
- **Notices at launch** go by SMS, email and in-app, as notifications.md §2 already allows. Push waits for the app (FCM) or Web Push (v1.1).

## Consequences
- **Positive:**
  - The launch needs no app store account, no mobile build pipeline and no FCM consent flow.
  - The team finishes the citizen web site, the SMS channel and the pilot first.
  - The app can start at any time: the server side is done and tested.
- **Negative / risks (and mitigation):**
  - **Shared phones** get weaker protection until v1.1. Mitigation: the web-side measures above; TM-9.1's result is recorded against them, and re-run when the app ships.
  - **No push** at launch, so more notices go by SMS, which costs money. Mitigation: coalescing and the daily cap (notifications.md §4).
  - **Large uploads on poor connections** are less reliable on the web. Mitigation: the existing file-size limits and the desk and paper channels.
  - **Scope change:** the client approved the app as MVP at Gate D, and agreed to move it to v1.1 on 2026-12-13 (Q222).
- **Follow-ups:**
  - On acceptance, add a note to ADR-0009 pointing here (an amendment note; the ADR itself is not rewritten).
  - Open the issues for the three web-side measures, and record TM-9.1's result against them.
  - Plan the app as its own v1.1 milestone, starting with the spike.
