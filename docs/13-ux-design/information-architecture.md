# Information architecture

Screen IDs match the prototype (`design/prototype/index.html#/<lang>/<ID>`) and `screen-index.md`.

## Citizen web portal (PWA) — `/{lang}/…`

Navigation is deliberately minimal (brief §2): **File a grievance · Track my grievance · Your rights & policies**. A language switcher in native script and a hotline strip appear on every page.

```mermaid
flowchart TD
  H[A01 Home] --> T[A02 Pre-triage]
  T -- emergency --> E[A02b Emergency numbers]
  T -- out of scope --> R[A03 Referral directory]
  T -- in scope --> I[A04 Identity mode]
  I -- has account --> S[A05 Sign in: OTP / Fayda]
  I --> W[A06 Who is filing]
  W --> C[A07 Category] --> Q[A08 Dynamic questions] --> O[A09 Office & official]
  O --> WH[A10 When & where] --> D[A11 Description / voice] --> EV[A12 Evidence]
  EV --> RV[A13 Review & consent] --> SB[A14 Submitting] --> RC[A15 Receipt + PIN]
  SB -. offline .-> OB[A30 Outbox]
  H --> TR[A16 Track: receipt + PIN] --> CV[A17 Case status]
  TR -. lockout .-> LK[A16b Locked]
  CV --> M[A18 Messages]
  CV --> RI[A19 Reply to info request]
  CV --> WD[A20 Withdraw]
  CV --> UP[A23 Upgrade identity]
  CV --> RS[A21 Resolution & rating] -- poor rating --> AP[A22 Appeal]
  RS -. 30/90/180 d .-> RT[A24 Retaliation check-in]
  S --> MY[A25 My grievances] --> NP[A26 Notifications & devices]
  H --> RG[A27 Rights & policies] --> DSR[A27b Data-rights request]
  H --> PS[A28 Public statistics & open data]
  H --> HP[A29 Help & accessibility]
```

## Mobile app (Android-first)

```mermaid
flowchart LR
  B01[Splash & language] --> B02[Privacy onboarding] --> B03[App lock] --> B04[Home + one-tap hotline]
  B04 --> B05[File: steps] --> B06[Location & evidence] --> B07[Outbox]
  B04 --> B08[My cases] --> B09[Messages]
  B04 --> B10[Notifications]
  B04 --> B12[Settings & privacy] --> B11[Fayda verification]
```
Bottom tabs: **Home · File · My cases · More**. There is a floating "File" button on Home.

## Staff console

```mermaid
flowchart TD
  L[C01 Sign-in + MFA] --> MW[C02 My work]
  MW --> QU[C03 Queues] --> TG[C06 Triage]
  MW --> SR[C04 Search]
  QU --> WS[C05 Case workspace]
  WS --> T1[Overview + AI panel] & T2[C05b Public messages] & T3[C05c Internal notes] & T4[C05d Evidence & custody] & T5[C05e Tasks & hearings] & T6[C05f Related] & T7[C05g Audit trail]
  WS --> X1[C07 Transfer / escalate] & X2[C08 Merge/split/link] & X3[C09 Resolution + four-eyes] & X4[C11 Conflict declaration] & X5[C12 Break-glass unseal] & X6[C15 Letter generator]
  X5 & T4 --> SU[C01b Step-up auth]
  QU --> AP[C10 Appeal review]
  MW --> AF[C14 Assisted filing] --> PF[E05 Paper form]
  subgraph Oversight
    EX[C17 Executive dashboard] --- SC[C18 Scorecards] --- RC[C16 Root causes] --- RP[C19 Reports]
  end
  subgraph Assurance
    AU[C20 Audit log] --- DPO[C21 Data protection]
  end
```

Who sees which group is controlled by role + ABAC (Phase 1A permission matrix). Examples:
- The President's Office viewer sees **Oversight** only (read-only).
- An auditor sees **Assurance** without case bodies.

## Admin console

| Group | Screens |
|---|---|
| Organisation | D01 Org directory · D02 Geography · D11 Users & roles · D12 Joiners/movers/leavers |
| Case configuration | D03 Categories · D04 Form builder · D05 SLA policies · D06 Escalation ladders · D07 Holiday calendar · D09 Referral directory · D10 Retention |
| Content & channels | D08 Templates · D14 Translations · D16 Channels (SMS, Telegram, email; **no USSD**) |
| Platform | D13 Feature flags & AI kill switches · D15 AI governance · D17 Audit integrity · D18 System health |

## Channels & outputs

E01 SMS · E02 Telegram · E03 Content-free notifications · E04 Official PDF letter with QR · E05 Paper intake form.
