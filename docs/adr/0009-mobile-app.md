# ADR-0009: Mobile app: React Native (Expo, locally built)

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0021 (was ADR-0007); screens B01–B14; benchmark: EFPApp

## Context
The app is Android-first, with iOS as an option, and must support:
- offline drafts, an outbox and resumable uploads
- an app lock (PIN or biometric) and screenshot protection (`FLAG_SECURE`)
- content-free push notifications
- Ge'ez text in the self-hosted Noto Sans Ethiopic font
- **no third-party analytics or crash SDKs**
- distribution through Google Play, and possibly direct APK download for users without Play Services (⚠ Q20)

## Options considered
| Criterion (weight) | A. React Native + Expo (SDK 55+, New Architecture), local builds | B. Flutter 3.x | C. Native Kotlin (Android only) |
|---|---|---|---|
| C1 Fit (20) | 4 — modules for secure storage, biometrics, background upload | 5 — strong offline/UI control | 5 — full platform control |
| C2 Security (15) | 4 — must strip Expo telemetry/updates; build locally, not on EAS cloud | 4 | 5 |
| C3 LTS (10) | 4 — SDK 55 runs only on the New Architecture ([Expo](https://expo.dev/changelog/sdk-55)) | 4 | 5 |
| C4 i18n (10) | 4 — system text engine; bundle Noto Sans Ethiopic | 4 — font fallback per codepoint ([ethiopic_typography](https://pub.dev/documentation/ethiopic_typography/0.1.0/)) | 4 |
| C5 Low bandwidth (10) | 4 | 4 — larger APK | 5 — smallest APK |
| C6 In-country (10) | 4 — avoid Expo push service and EAS Update (foreign); use FCM directly with content-free payloads | 4 | 4 |
| C7 Local devs (10) | 4 | 4 | 3 |
| C8 Team strength (15) | 5 — TypeScript + React, shares API client and i18n | 2 — Dart is new to the team | 2 |
| **Score /100** | **83** | **78** | **83** |

React Native and native Kotlin tie at 83. The tie-breakers are:
- Kotlin is Android-only. An iOS app (optional, but likely requested by diaspora and officials) would need a second codebase.
- Kotlin shares no code with the web apps.
- React Native shares the TypeScript API client, validation schemas and translation catalogue with ADR-0007/0008.

> **Note, 2026-12-09:** ADR-0007 and ADR-0008 are superseded; the web is now Laravel Blade and Filament (ADR-0021, ADR-0022). The third tie-breaker is therefore weaker: the app now shares only the OpenAPI-generated TypeScript client and the translation strings exported from Laravel. The first tie-breaker (iOS from one codebase) still decides it, and the team's React skills (C8) still apply. Revisit at the Phase 1B spike.

A native Kotlin app remains the fallback if the Phase 1B spike shows React Native cannot meet the security requirements (FLAG_SECURE, secure storage, background upload) on low-end devices.

No source directly compares Ethiopic rendering in React Native and Flutter. Font choice (Noto Sans Ethiopic) matters more than the framework ([Fedora bug 2009807](https://bugzilla.redhat.com/show_bug.cgi?id=2009807)). We will prove it with a rendering spike in Phase 1B on a low-end Android device.

## Decision
We will build the app in **React Native with Expo (bare workflow / development builds)**:
- builds run locally or on our own CI, **not on EAS cloud**
- **no EAS Update and no Expo Push Service**
- push goes through FCM directly with **content-free payloads** ("Your case has an update"); a UnifiedPush/self-hosted option will be checked in the integrations research
- an OpenAPI-generated TypeScript API client; translation strings exported from the Laravel language files (ADR-0021)

## Consequences
- Positive: one language (TS) across web, staff and mobile; faster delivery.
- Negative: Expo defaults that call home must be audited and disabled. Mitigation: a network-egress test in CI (the app under test must only contact our API domain and FCM).
- Follow-ups: Phase 1B spike covering Ge'ez rendering, FLAG_SECURE, background resumable upload (tus) and app size.

## Sources
- [Expo SDK 54 changelog](https://expo.dev/changelog/sdk-54), [SDK 55 changelog](https://expo.dev/changelog/sdk-55) — accessed 2026-12-09
- [ethiopic_typography (Flutter) README](https://pub.dev/documentation/ethiopic_typography/0.1.0/) — accessed 2026-12-09
- [Red Hat Bugzilla 2009807 — default Amharic font to Noto Sans Ethiopic](https://bugzilla.redhat.com/show_bug.cgi?id=2009807) — accessed 2026-12-09
- [W3C Ethiopic Layout Gap Analysis](https://www.w3.org/TR/2024/DNOTE-elreq-gap-20240704/) — accessed 2026-12-09
