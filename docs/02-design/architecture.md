# Architecture (C4 levels 1–3)

**Phase 1A · Lane 1 (`obssa`) · issue #10.** This page shows how the GMS fits together, at three levels of detail: the system and the people and systems around it (§2), the running processes (§3), and the parts inside the Laravel application (§4). It then places every process in a network zone (§5), decides how staff reach the staff site (§6), and fixes which process holds which database role and which keys (§7).

It builds on:
- [ADR-0001](../adr/0001-architecture-style.md): a modular monolith with one application layer
- [ADR-0020](../adr/0020-two-site-split.md): one codebase run as two sites
- [ADR-0021](../adr/0021-citizen-web.md) to [ADR-0024](../adr/0024-staging-environment.md): the citizen web, the staff consoles, staff identity and staging
- [ADR-0006](../adr/0006-object-storage.md), [ADR-0011](../adr/0011-file-scanning.md), [ADR-0012](../adr/0012-ai-serving.md), [ADR-0013](../adr/0013-hosting-waf-ddos.md), [ADR-0015](../adr/0015-observability.md) and [ADR-0018](../adr/0018-ci-cd.md)
- the [domain model](domain-model.md) (modules M1–M12) and the [data model](data-model.md) (schemas, database roles, RLS, encryption classes)
- the hosting annex (issue #20, PR #28), which sizes the machines. This page decides what runs on them and what may talk to what

Diagrams are Mermaid. Names in `code` are the names Phase 1B uses.

## 1. Drivers

These are the requirements that shape the structure. Each section below names the ones it serves.

| # | Driver | Source |
|---|---|---|
| D1 | **A reported official must never see the case about them**, even with a bug in one layer | Domain model §5; ADR-0003; ADR-0022 rule 3 |
| D2 | **Anonymous filers leave no trace**: no IP address or user agent stored at any layer | ADR-0015; ADR-0019; data model §10 |
| D3 | **Citizen data stays in Ethiopia**; no foreign SaaS receives it | Project rules; ADR-0013 |
| D4 | **The staff side is not on the open internet** | ADR-0020; Q26 |
| D5 | **A compromise of the public site must not expose staff data, the vault or the audit log** | ADR-0020; data model §5 |
| D6 | **It keeps working through internet shutdowns** as far as it can: SMS, office networks, paper | ADR-0013 §5; SLA design §7 (PR #30) |
| D7 | **AI is optional**: the system works fully with it switched off | ADR-0012 |
| D8 | **Small team, ordinary hosting**: VMs, not Kubernetes; one deployable codebase | ADR-0001; hosting annex |

## 2. Level 1: system context

```mermaid
flowchart TB
  citizen([Citizen<br/>web, app, SMS])
  rep([Representative or group<br/>files for others])
  kebele([Kebele and woreda staff<br/>assisted and paper intake])
  officer([Grievance officers,<br/>supervisors, office heads])
  exec([President's Office<br/>viewer])
  dpo([DPO and auditor])
  admin([Administrators<br/>and translators])

  gms[[Harari GMS<br/>citizen site, staff site,<br/>API, workers]]

  fayda[Fayda eSignet<br/>national ID, OIDC]
  sms[SMS aggregators ×2<br/>Ethio telecom, Safaricom ET]
  fcm[Google FCM<br/>content-free push only]
  ntfy[GMS ntfy server<br/>UnifiedPush, our own]
  mail[Citizens' and staff<br/>mail servers]
  ntp[In-country NTP]
  mirror[OS and package mirrors]
  gh[GitHub<br/>code and CI, no citizen data]

  citizen -- files, tracks, messages --> gms
  rep --> gms
  kebele -- files on behalf --> gms
  officer -- handles cases --> gms
  exec -- dashboards, k ≥ 5 --> gms
  dpo -- audit, unseal approval, DSRs --> gms
  admin -- directories, SLA, templates, translations --> gms

  gms -- sign-in, pairwise sub --> fayda
  gms <-- OTP, notices, inbound SMS --> sms
  gms -- "push: t=sync only" --> fcm
  gms --> ntfy
  gms -- content-free notices --> mail
  gms --> ntp
  gms --> mirror
  gh -. deploys staging, production only via the in-country runner .-> gms
```

**What crosses each external line** (D2, D3):

| External system | Receives from the GMS | Never receives |
|---|---|---|
| Fayda eSignet | An OIDC request (PKCE, `private_key_jwt`) | Case content |
| SMS aggregators | Phone number + a content-free template (notifications design §5.3) or an OTP | Category, office, name, any case text |
| FCM | A device token + `{"t":"sync"}` | Anything else |
| Mail servers | Address + a content-free template | Case content |
| GitHub | Code, synthetic test data, CI logs | Any citizen data, production secrets or production logs (ADR-0018) |

There is **no** analytics service, CAPTCHA service, CDN, error-tracking SaaS or font host (ADR-0014, ADR-0015, project rules).

## 3. Level 2: containers

One Laravel 13 codebase is built into **one container image** and run in four ways, chosen by environment variables (ADR-0020). Everything else is a separate process.

```mermaid
flowchart LR
  subgraph Z1[Z1 citizen edge]
    cedge[citizen-edge<br/>nginx + Coraza CRS v4<br/>TLS 1.3, no IP logs]
  end
  subgraph Z2[Z2 staff edge]
    vpn[staff-vpn<br/>WireGuard]
    sedge[staff-edge<br/>nginx, allow-list]
  end
  subgraph Z3[Z3 application]
    cweb[citizen-web<br/>Laravel GMS_SITE=citizen<br/>Blade + /api/v1]
    sweb[staff-web<br/>Laravel GMS_SITE=staff<br/>Filament staff + admin]
    work[workers<br/>Laravel + Horizon<br/>queues: default, sla, analytics, ai]
    send[sender<br/>Laravel + Horizon<br/>queue: notify]
    sched[scheduler<br/>Laravel schedule:work]
  end
  subgraph Z4[Z4 data]
    pg[(PostgreSQL 18<br/>pgvector, pg_trgm)]
    vk[(Valkey 8<br/>queues, sessions, cache)]
    obj[(Object store<br/>S3 API: Ceph RGW or SeaweedFS)]
  end
  subgraph Z5[Z5 isolated processing]
    scan[scanner<br/>ClamAV + libvips<br/>later CDR]
    ai[ai-sidecar<br/>FastAPI, CPU<br/>no internet]
  end
  subgraph Z6[Z6 keys]
    bao[(OpenBao cluster ×3<br/>or host HSM)]
  end
  subgraph Z7[Z7 egress]
    mta[mail relay<br/>outbound only]
    ntfy[ntfy]
  end

  cedge --> cweb
  vpn --> sedge --> sweb
  cweb & sweb & work & send & sched --> pg
  cweb & sweb & work & send & sched --> vk
  cweb -- quarantine PUT --> obj
  sweb -- safe-copy GET --> obj
  scan -- GET quarantine, PUT evidence --> obj
  scan -- jobs --> vk
  work -- HTTP, text in, vectors out --> ai
  cweb & sweb & work & send & scan --> bao
  send --> mta
  send --> ntfy
```

### 3.1 The containers

| Container | What it is | Runs as | Talks to | Never talks to |
|---|---|---|---|---|
| `citizen-edge` | nginx (or HAProxy) + Coraza with OWASP CRS v4, TLS 1.3, per-route rate limits, ALTCHA switch (ADR-0013, ADR-0014) | 2 VMs, public IP | `citizen-web` | Anything in Z4–Z6 |
| `staff-vpn` + `staff-edge` | WireGuard gateway, then nginx with a source allow-list (§6) | 1 VM, public IP for the VPN port only | `staff-web` | `citizen-web` |
| `citizen-web` | Laravel, `GMS_SITE=citizen`: Blade pages, the service worker, `/api/v1` for the app, the SMS webhook, Fayda callback | 2 VMs, php-fpm | PostgreSQL as `gms_citizen`; Valkey (its own ACL user); object store (quarantine bucket, write only); OpenBao (§7) | The AI sidecar, the mail relay, ntfy, the evidence bucket |
| `staff-web` | Laravel, `GMS_SITE=staff`: the Filament `staff` and `admin` panels. A file staff add waits in a private `livewire-tmp` directory on the VM's own disk until `UploadEvidence` seals it; `gms:upload-temp-sweep`, from cron on each VM every minute, deletes what an abandoned dialog left (ADR-0028, proposed) | 2 VMs, php-fpm, with session affinity at `staff-edge` for uploads (ADR-0028) | PostgreSQL as `gms_staff`; Valkey (its own ACL user); object store (evidence bucket, read; quarantine bucket, write only, through `UploadEvidence`, ADR-0028); OpenBao (§7) | Reading the quarantine bucket, the AI sidecar |
| `workers` | Laravel + Horizon, queues `default`, `sla`, `analytics`, `ai`, `scan-dispatch` | 2 VMs | PostgreSQL as `gms_worker`; Valkey; AI sidecar; OpenBao | The internet |
| `sender` | Laravel + Horizon, queue `notify` only: renders and sends notices | Runs on the worker VMs, as a **separate OS user and process** with its own OpenBao token | PostgreSQL as `gms_worker`; SMS aggregators (egress allow-list); mail relay; ntfy; FCM; OpenBao (contact key) | The AI sidecar, the object store |
| `scheduler` | `php artisan schedule:work`: starts timed jobs (SLA ticks, nightly audit verify, daily anchor, retention, analytics refresh) | One active instance, with a lock in Valkey | Valkey (it only enqueues), PostgreSQL as `gms_worker` | — |
| `scanner` | A small queue consumer around ClamAV and libvips (ADR-0011): sniff, scan, strip metadata, hash, re-encrypt | 2 VMs, **no internet**; signatures come from an in-country mirror | Valkey (`scan` queue only), object store, OpenBao (evidence key) | PostgreSQL: it reports results through the queue and a worker writes them |
| `ai-sidecar` | FastAPI, CPU models in MVP (ADR-0012) | 2 VMs, **no internet**, **no database** | Nothing: it only answers HTTP from `workers` | PostgreSQL, the object store, OpenBao |
| PostgreSQL 18 | Primary + streaming replica, WAL archive (ADR-0003) | 2 VMs | — | The internet |
| Valkey 8 | Queues, staff sessions, cache, rate-limit counters (ADR-0004) | 2 VMs | — | — |
| Object store | S3 API over Ceph RGW or SeaweedFS (ADR-0006). Buckets `quarantine`, `evidence`, `letters`, `backups` | 3 VMs or the host's service | — | — |
| OpenBao | Key manager: Transit engine for wrapping, HMAC and signing (§7). Or the host's HSM, if offered (hosting annex) | 3 VMs, Raft | — | Everything except its clients in §7 |
| `mail-relay` | Postfix, outbound only, DKIM signing | 1 VM | Internet SMTP | Inbound mail |
| `ntfy` | UnifiedPush server for app users who opt out of FCM | 1 VM | App clients | — |
| Observability | Prometheus, Loki, Grafana, Alertmanager, GlitchTip (ADR-0015) | 1 VM, Z8 | Scrapes and receives logs from all VMs **after** the log scrubber | The internet |
| Runner + registry | The self-hosted GitHub runner and in-country image registry (ADR-0018) | 1 VM, Z8 | GitHub (outbound), the app VMs over SSH | PostgreSQL data |
| Bastion | SSH entry for the GMS team | 1 VM, Z8 | All VMs on port 22 | — |

- **Result (2026-12-13, #613): the sender and the scheduler split one schedule.** Both run `php artisan schedule:work` over the list in `routes/console.php`. The four commands that send outside notices (`gms:notices-send`, `gms:staff-alerts-send`, `gms:receipt-copies-send`, `gms:otp-send`) run only where `GMS_SITE=sender`; every other timed command runs only where `GMS_SITE=scheduler`; no other process runs any of them. Laravel checks this before it takes a command's one-server lock, so the scheduler can never take a sender's minute. Tested by `tests/Feature/ScheduleProcessesTest.php`.

### 3.2 Why these splits
- **Two sites, one image** (ADR-0020): one place for business rules, two attack surfaces with different database roles, cookies, CSP and networks (D4, D5).
- **`sender` apart from `workers`:** it is the only process that holds the **contact key** and the only one with a route to the SMS aggregators (data model §5.4, notifications design §3). A bug in a report or AI job cannot read a contact, and a bug in the sender cannot read a name.
- **The scanner has no database access.** It handles the most dangerous input in the system: files from the public. If ClamAV or libvips is exploited, the attacker reaches only the quarantine bucket and one queue.
- **The AI sidecar has no database and no internet** (D7). It gets text and returns vectors or labels. A worker writes suggestions under `gms_worker`, so RLS and audit still apply.
- **The scheduler only enqueues.** All work runs in workers, so a timed job obeys the same roles and limits as any other job.

### 3.3 The mobile app and SMS
- **The mobile app** (ADR-0009) is a client of `/api/v1` on the citizen host, like the Blade pages. It has no other endpoint.
- **Inbound SMS** (filing and status checks, E01) arrives as an HTTPS webhook from the aggregator at `/api/v1/sms/inbound`. The edge allows that path only from the aggregators' published addresses, and the app checks the aggregator's signature. The sender's phone number is the citizen's identifier for that channel: it is handled as P2 data, never logged (data model §4).
- **The hotline and walk-in filing** are staff entering cases in `staff-web` (C14, assisted intake). There is no separate system.

## 4. Level 3: components inside the Laravel application

The same components run in `citizen-web`, `staff-web`, `workers`, `sender` and `scheduler`. Which entry points are loaded depends on `GMS_SITE` and the process type (ADR-0020).

```mermaid
flowchart TB
  subgraph entry[Entry points, thin]
    blade[Citizen Blade controllers]
    api[API v1 controllers]
    fil[Filament resources and pages]
    jobs[Queue jobs]
    cmds[Console commands]
  end
  subgraph app[Application layer]
    actions[Actions, one per use case<br/>RegisterCase, TransferCase, ExtendDeadline, ApproveUnseal, ...]
    pol[Policies + exclusion scope]
    stepup[Step-up guard]
    audit[Audit writer]
  end
  subgraph dom[Domain, one namespace per module M1–M12]
    models[Eloquent models, schema-qualified]
    sm[Case state machine T1–T22]
    rules[SLA calculator, Ethiopian calendar, normalisers]
  end
  subgraph ports[Ports, interfaces]
    p1[KeyManager]
    p2[ObjectStore]
    p3[SmsGateway]
    p4[PushSender]
    p5[Mailer]
    p6[Scanner]
    p7[AiClient]
    p8[FaydaClient]
    p9[Clock]
  end
  adapters[Adapters: OpenBao, S3, aggregator A and B, FCM and ntfy, SMTP, scan queue, sidecar HTTP, eSignet, system clock<br/>plus in-memory fakes for tests and staging]

  blade & api & fil & jobs & cmds --> actions
  actions --> pol
  actions --> stepup
  actions --> audit
  actions --> models
  actions --> sm
  actions --> rules
  actions --> ports
  ports --> adapters
```

### 4.1 Rules for the layers
These rules are **Pest architecture tests** in Phase 1B. A breach fails CI (ADR-0001, ADR-0022).
1. **Entry points are thin.** Controllers, Filament resources and pages, jobs and commands call an **action**. They never call `create()`, `update()`, `delete()` or `save()` on a model, and never write SQL.
2. **Every action checks a policy first**, and every Filament resource has a policy. A resource without one fails CI.
3. **Actions write the audit event** through the one audit writer, in the same transaction (data model §8).
4. **State changes only through the state machine**, which calls `cases.transition` (data model §6).
5. **Modules talk through actions or read-only queries**, not by writing each other's tables. Module A may read module B's models only where the domain model's dependency diagram (§3) allows it. M8 Analytics only reads.
6. **Ports, not vendors.** Domain and application code use the ports. Only adapters import a vendor SDK. Each port gets one adapter per vendor, **one pull request per port** (work plan, Phase 1B order).
7. **Site separation.** Citizen routes are not registered when `GMS_SITE=staff`, and the reverse. Filament is not booted on the citizen site. A request for the other site's route returns 404 (ADR-0020). CI tests both ways.
8. **No IP or user agent on the citizen side.** The `Request` object's IP is not passed past the edge middleware on the citizen site. Rate limits use edge counters, never stored with a case (ADR-0014, data model §10).

### 4.2 Database transactions and RLS context
Every web request and job that touches case data runs in a transaction that starts with the RLS settings (data model §5.2):
- **staff-web:** a middleware opens the transaction and sets `app.staff_id` from the authenticated session and `app.purpose` from the route.
- **workers:** each job declares its purpose. Jobs that act on one case set `app.staff_id` to the **system actor** for that purpose, whose scopes are limited to the job's needs. Jobs never run as a real staff member.
- **citizen-web:** it has no RLS context. It reaches data only through `citizen.*` functions (data model §5.3).

### 4.3 Where each module's work runs

| Module | citizen-web | staff-web | workers | sender | scanner | ai-sidecar |
|---|---|---|---|---|---|---|
| M1 Intake | Filing wizard, API, SMS webhook | Assisted intake (C14) | Draft clean-up | — | — | — |
| M2 Identity & Anonymity | Receipt + PIN, OTP, Fayda | Unseal (C12) | — | Contact resolution | — | — |
| M3 Cases & Workflow | Citizen transitions via `citizen.*` | Case workspace, triage, approvals | Auto-transitions (T15, T20) | — | — | — |
| M4 SLA & Escalation | Shows the due date | Policies, extensions, shutdowns | Clock ticks, escalations | — | — | — |
| M5 Messaging & Notifications | Thread, preferences | Thread, templates | Outbox writes | **Sends** | — | — |
| M6 Evidence | Upload to quarantine | Safe copy view, audited download | Scan dispatch, results | — | **Scan, strip, hash** | — |
| M7 Directory & Geography | Pickers (read) | Admin (D01, D02, D09) | — | — | — | — |
| M8 Analytics & Transparency | Public statistics (read) | Dashboards (C17–C19) | Fact refresh, open data | — | — | — |
| M9 AI Assist | — | Suggestions panel, switches | Calls the sidecar, writes suggestions | — | — | **Embeds, classifies, redaction preview** |
| M10 Access | — | Login, MFA, step-up, roles | Leaver disable | — | — | — |
| M11 Configuration & Localisation | Reads categories, forms, strings | Admin (D03, D04, D10, D13, D14) | — | Reads templates | — | — |
| M12 Audit & Records | Writes events via `citizen.*` | Audit viewer, DPO screens | Verify, anchor, retention | Writes `contact.resolved` | — | — |

## 5. Network zones

```mermaid
flowchart LR
  inet((Internet))
  office((Office networks<br/>WoredaNet if available))
  subgraph prod[Production primary, Addis Ababa]
    Z1[Z1 citizen edge]
    Z2[Z2 staff edge]
    Z3[Z3 application]
    Z4[Z4 data]
    Z5[Z5 isolated processing]
    Z6[Z6 keys]
    Z7[Z7 egress]
    Z8[Z8 management]
  end
  inet -- 443 --> Z1
  inet -- VPN port --> Z2
  office -- VPN or direct --> Z2
  Z1 --> Z3
  Z2 --> Z3
  Z3 --> Z4
  Z3 --> Z5
  Z3 --> Z6
  Z5 --> Z4
  Z5 --> Z6
  Z3 --> Z7
  Z7 -- SMTP, HTTPS to aggregators and FCM --> inet
  Z8 -- SSH, scrape --> Z1 & Z2 & Z3 & Z4 & Z5 & Z6 & Z7
```

Each zone is its own subnet or VLAN with **default-deny** firewall rules at the hypervisor and on each host (nftables). Only the flows below are allowed. Everything else is dropped and counted.

| From | To | Port, protocol | Why |
|---|---|---|---|
| Internet | Z1 `citizen-edge` | 443/tcp, 80/tcp (redirect only) | The citizen site and API |
| Internet, office networks | Z2 `staff-vpn` | WireGuard 51820/udp | Staff access (§6) |
| Z1 `citizen-edge` | Z3 `citizen-web` | 8080/tcp (HTTP inside the private network, or mTLS) | Proxy |
| Z2 `staff-edge` | Z3 `staff-web` | 8080/tcp | Proxy |
| Z3 all Laravel processes | Z4 PostgreSQL | 5432/tcp, TLS, per-process role (§7) | Data |
| Z3 all Laravel processes, Z5 `scanner` | Z4 Valkey | 6379/tcp, TLS, per-process ACL user | Queues, sessions |
| Z3 `citizen-web`, `staff-web`, `workers`; Z5 `scanner` | Z4 object store | 443/tcp, per-process access key and bucket policy (§7) | Evidence |
| Z3 `workers` | Z5 `ai-sidecar` | 8443/tcp, mTLS | AI calls |
| Z3 all Laravel processes, Z5 `scanner` | Z6 OpenBao | 8200/tcp, TLS | Keys (§7) |
| Z3 `sender` | Z7 `mail-relay`, `ntfy`; the internet via the egress proxy, for the aggregators and FCM only | 587/tcp; 443/tcp | Notices |
| Z3 `citizen-web` | The internet via the egress proxy, for Fayda eSignet only | 443/tcp | Sign-in |
| Z7 `mail-relay` | Internet | 25/tcp | Outbound mail |
| Z8 bastion | All zones | 22/tcp, keys only | Administration |
| Z8 observability | All zones | Exporter ports | Metrics and scrubbed logs |
| All | In-country NTP; package and signature mirrors | 123/udp; 443/tcp | Time, updates |

- **Egress proxy:** outbound HTTPS from Z3 goes through a forward proxy in Z7 with a **hostname allow-list** (the aggregators, FCM, eSignet, mirrors). The scanner and the AI sidecar have no route out at all (hosting annex §7).
- **No zone reaches Z1 or Z2 inbound** except Z8. The edges cannot reach Z4–Z6.
- **The replica and the DR site** are reached only from Z4 over a private link or an IPsec tunnel (hosting annex §5).

## 6. How staff reach the staff site (Q26)

**Decision for the design:** the staff site is published **only behind the staff VPN gateway**, with a second, application-level check.

1. **Network:** `staff.gms.<domain>` resolves to the `staff-vpn` gateway's address. Without a WireGuard tunnel there is no TCP route to `staff-edge`. If WoredaNet (or its successor) can reach the data centre, offices on it connect over WoredaNet instead of the public internet (Q26), which keeps staff working during a public-internet shutdown (D6).
2. **Who gets a tunnel:** one WireGuard peer per **office router** where an office has a fixed network, and one per **staff device** otherwise. Peers are issued and revoked in the joiner/mover/leaver flow (D12, ADR-0023). A leaver's peer is removed the same day.
3. **Edge allow-list:** `staff-edge` accepts connections only from the VPN subnet and the listed office ranges. This is the main control.
4. **Application guard (`RestrictStaffNetwork` middleware):** `staff-web` also checks the client address forwarded by `staff-edge` (trusted proxy only) against the same ranges and **fails closed**. This is the second guard that #26's review deferred to this issue. It catches a mis-set edge rule or a proxy that is bypassed inside Z3. It replaces the portals' `RestrictAdminByIp` (port list, ADR-0019) and never runs on the citizen site.
5. **Then sign-in:** password + required TOTP, step-up for sensitive actions (ADR-0023). The VPN does not replace MFA.
6. **Staff IP addresses are logged** in the audit log at sign-in and step-up (ADR-0023, data model §8). Staff are not anonymous.
- **Result (2026-12-13, #582): the application guard covers every route.** Step 4 runs as global middleware on the staff site (`GuardStaffSite`), so routes added by packages (Livewire, Filament, served files, `/up`) are behind it too. A monitoring host that checks the staff site's `/up` must be in the allowed ranges (Q179).

**Fallback if Q26 says "public internet only" and a VPN cannot be rolled out to every office:** publish `staff-edge` on 443 with the allow-list limited to known office ranges, plus mutual TLS with a client certificate per staff device, issued and revoked through D12. This needs a new ADR before it is used.

## 7. Which process holds which role and which keys

The rule: **each process gets the least it needs, and no process can both reach a ciphertext and unwrap it unless its job needs that.**

### 7.1 Database roles and service credentials

| Process | PostgreSQL role (data model §5.1) | Valkey ACL user | Object-store access |
|---|---|---|---|
| `citizen-web` | `gms_citizen` | `citizen`: its own session/cache prefix + `PUSH` to its queues | `quarantine`: `PutObject` only |
| `staff-web` | `gms_staff` | `staff`: its own session/cache prefix + `PUSH` | `evidence`: `GetObject` on safe copies; originals only through the audited download action; `letters`: read/write; `quarantine`: `PutObject` only, for files staff add (ADR-0028) |
| `workers` | `gms_worker` | `worker`: queues | `evidence`: metadata only; `letters`: write |
| `sender` | `gms_worker` (the `notify` connection; same role, separate credentials so they can be rotated and revoked alone) | `sender`: the `notify` queue only | None |
| `scheduler` | `gms_worker` | `worker` | None |
| `scanner` | **None** | `scanner`: the `scan` queues only | `quarantine`: get and delete; `evidence`: `PutObject` only |
| `ai-sidecar` | **None** | None | None |
| Analytics and open data (inside `staff-web` dashboards and the `analytics` queue) | `gms_report` for reads of `analytics.*` | — | — |
| Deploy step | `gms_migrator`, only during a release, from the runner | — | — |
| Audit writes | `gms_audit`, through `SET ROLE` inside `audit.append` (data model §8) | — | — |

Credentials come from OpenBao at start-up (short-lived database credentials where possible), never from `.env` files in the image.

### 7.2 Keys

Keys live in **OpenBao's Transit engine** (or the host HSM, if the threat model #13 prefers it). Keys for wrapping and HMAC **never leave the key manager**: processes ask it to wrap, unwrap, hash or sign. Each process has its own OpenBao policy.

| Key (data model §4) | Used for | citizen-web | staff-web | workers | sender | scanner |
|---|---|---|---|---|---|---|
| `receipt-pepper` (HMAC) | Receipt lookup hash (ADR-0017) | **hmac** | — | — | — | — |
| `blind-index` (HMAC) | Exact lookups on P2 fields: phone for OTP sign-in, Fayda `sub` | **hmac** | **hmac** (staff search by phone, audited) | — | — | — |
| `p2-kek` | Citizen accounts, device tokens, staff MFA secrets | wrap, unwrap (own account only, through the action) | wrap, unwrap | — | unwrap (device tokens) | — |
| `vault-kek` | Vault names (P3) | **wrap only** | **unwrap only through the unseal action** (data model §5.4) | — | — | — |
| `contact-kek` | Vault contacts (P3c) | **wrap only** | — | — | **unwrap** | — |
| `evidence-kek` | Evidence objects (ADR-0006) | wrap (quarantine) | unwrap (safe copies; originals audited) | — | — | unwrap quarantine, wrap evidence |
| `audit-anchor` (signing) | Signing the daily anchor (data model §8) | — | — | **sign** | — | — |
| `backup` (age recipient) | Encrypting backups before they leave the database host | The public key is on the database host. **The private key is offline**, in two sealed copies held by different people | | | | |
| `sms-inbound` (HMAC) | The 24-hour replay record of SMS message ids from the aggregator's webhook (ADR-0036 part a) | **hmac** | — | — | — | — |
| `sms-stop` (HMAC) | The stop list: numbers that replied STOP, as a hash only, checked by the sender before each SMS notice (ADR-0036 part b3) | **hmac** | — | — | **hmac** | — |
| `callback-kek` | The number of a citizen who sent `CALL` to the short code (ADR-0036 part c2, Q293) | **wrap only** | **unwrap only through the call-back showing** (`intake.show_call_back`, audited) | — | — | — |
| TLS keys | Edges, internal mTLS | On the edge and service hosts only | | | | |
| `proof` secret | Citizen `proof` tokens (data model §5.3) | **Not held**: it lives in a table readable only by the `citizen.*` function owner. It is rotated from OpenBao by the deploy step | | | | |

Why this matters:
- **A compromised `citizen-web`** can wrap new data but cannot unwrap names, contacts or other people's evidence. It can find a receipt only with the receipt itself (HMAC in OpenBao, PIN check, lockout). With `gms_citizen` it reaches data only through `citizen.*` (D5).
- **A compromised `staff-web`** is limited by RLS (D1). Vault names need both a dual-approved, unused unseal request **and** the `vault-kek` unwrap, and every use is audited.
- **A compromised `sender`** can read contacts only for queued notices, never names or case text (data model §5.4).
- **A compromised `scanner`** holds files in transit but no database access and no contacts.
- **OpenBao itself** is audited: its audit device writes to a local file shipped to Z8. Unseal keys for OpenBao are split (Shamir, 3 of 5) among named people. The threat model (#13) sets the key holders and rotation.

## 8. Key flows

### 8.1 Anonymous filing on the web
```mermaid
sequenceDiagram
  actor C as Citizen (browser)
  participant E as citizen-edge
  participant W as citizen-web
  participant K as OpenBao
  participant O as Object store
  participant P as PostgreSQL (gms_citizen)
  participant Q as Valkey
  participant S as scanner
  C->>E: POST step (no cookie until needed)
  E->>W: forwards, no IP passed on, not logged
  C->>W: upload (tus)
  W->>K: wrap a fresh data key (evidence-kek)
  W->>O: PUT quarantine/<random>
  C->>W: submit, ALTCHA if switched on
  W->>K: hmac(receipt-pepper, new receipt)
  W->>P: citizen.register_case(...) [case, receipt hash, Argon2id PIN, evidence rows, clocks, outbox, audit]
  W->>Q: push scan job
  W-->>C: receipt + PIN screen (A15)
  Q->>S: scan job
  S->>K: unwrap, then wrap the safe copy
  S->>O: PUT evidence/<random>, delete quarantine object
  S->>Q: result
  Note over Q,P: a worker writes the scan result as gms_worker
```

### 8.2 A notice to a confidential filer
```mermaid
sequenceDiagram
  participant A as staff-web action
  participant P as PostgreSQL
  participant Q as Valkey
  participant N as sender
  participant K as OpenBao
  participant G as SMS aggregator
  A->>P: transition + outbox row (same transaction)
  A->>Q: push notify job (after commit)
  Q->>N: job
  N->>P: mark row sending, then identity.notification_contact(outbox_id)
  P-->>N: wrapped contact + audit event contact.resolved
  N->>K: unwrap (contact-kek)
  N->>G: send the generic template with the notice tag
  N->>P: delivery attempt, row sent
  Note over N: plaintext only in memory, nothing logged
```

### 8.3 Unseal (break-glass)
Requester → two approvers (supervisor + DPO), each with a fresh TOTP step-up → `identity.unseal_read` returns the wrapped data → `staff-web` asks OpenBao to unwrap with `vault-kek` → shown once on C12, never stored in a session or log → audit events at every step (domain model §4.2, data model §5.4).

## 9. Deployments

### 9.1 Production
- **Primary**, in an Addis Ababa Tier III facility (ADR-0013), sized in the hosting annex §4.2.
- **DR**, at a different operator in Addis: a PostgreSQL streaming replica, object replication and one VM per app role on standby. The rest starts on failover (hosting annex).
- **Backups:** encrypted with the `backup` age key on the database host, kept at DR and offline in Harar.
  - The tooling (pgBackRest for point-in-time recovery, `age`-encrypted dumps for the offline copy) is proposed in [ADR-0025](../adr/0025-database-backups.md).
- **Releases:** images built in CI, pushed to the in-country registry, signed. The self-hosted runner deploys with two-person approval (ADR-0018). The same image runs every Laravel container; `GMS_SITE` and the process type are set per VM.

### 9.2 Staging (ADR-0024)
One VM runs everything, with the same image and the same environment variables, scaled down:
- both sites on two host names, PostgreSQL, Valkey, workers, `sender`, scanner
- **OpenBao in dev mode** with the same key names and policies, so the policies in §7 are tested
- **fakes** for the SMS, push and mail ports, which write to a local catcher; no AI sidecar at first
- **synthetic data only**, and basic auth or an allow-list on both hosts

The staff host is not behind a VPN on staging. Basic auth stands in for it, and `RestrictStaffNetwork` runs with the staging range.

### 9.3 Developers
Docker Compose with the same services, fakes for every external port, and seeders for synthetic data. No developer machine holds production data or keys.

## 10. During an internet shutdown (D6)

| What is cut | What still works |
|---|---|
| Mobile data and the public internet | SMS filing and status checks (if the SMS network is up); the hotline and walk-in filing by staff; staff work over WoredaNet if Q26 says it reaches the data centre; citizens' drafts and outbox wait on the device |
| SMS too | Walk-in and paper intake at kebele offices; staff over WoredaNet |
| The data centre's own uplink | Nothing for citizens. Staff on WoredaNet only if it is routed inside. The DR site takes over only if the primary is down, not for a shutdown |

The Grievance Office head declares a shutdown, which pauses every clock (SLA design §7). The outbox holds notices and sends them in batches when the network returns (notifications design §7.4).

## 11. Rules that become tests in Phase 1B
1. **Architecture tests (Pest):**
   - entry points call actions only
   - every Filament resource has a policy
   - only adapters import vendor SDKs
   - modules write only their own tables
2. **Site split:** each site returns 404 for the other site's routes. Filament is not booted on the citizen site.
3. **Roles:** for each process in §7.1, its database role and Valkey ACL user cannot do what the table does not give it (extends data model §11 test 1).
4. **Keys:** for each process, its OpenBao policy refuses the operations the §7.2 table does not give it. Run on staging with OpenBao in dev mode.
5. **Network:** a nightly scan from Z1 and Z5 confirms that Z4 (except what is allowed), Z6 and the internet cannot be reached. It is run on staging and in production.
6. **Staff network:** a staff request from an address outside the allowed ranges gets 403 from `RestrictStaffNetwork`, even with a valid session.
7. **No IP for citizens:** a filing run through the edge leaves no client IP in nginx logs, the app log, GlitchTip or the database (extends data model §11 test 8).
8. **AI off:** with every AI switch off and the sidecar stopped, the full filing → resolution → closure path passes.

- **Result (2026-12-13, #617): test 7, the application's part.** `tests/Database/NoClientTraceTest.php` sends a citizen through the site and `/api/v1` (pages, filing, the receipt, the case, a message, a receipt copy, phone sign-in, and refused requests) from a marked address, behind marked `X-Forwarded-For`, `X-Real-IP` and `Forwarded` headers, with a marked user agent. Then no row of any table in any schema, read as the owner past row-level security, no line of the application log and no cache entry holds any of them, as text or as bytes. A first test plants the marks to show the search finds them. Four leaks put into the code on purpose (a log line, a stored message, a cache entry, a sign-in log) were each caught. The edge's part is the citizen site's nginx file (#615); GlitchTip and the run through the real edge wait for staging (Q30).
- **Result (2026-12-13, #619): test 8.** `tests/Database/AiOffPathTest.php` turns every AI capability off for every language and stops every outgoing HTTP request, so any call to an AI sidecar fails the test. A citizen then files on `/api/v1`; staff triage, route and accept the case (T2, T3, T5); the officer proposes a resolution and the supervisor approves it with a step-up (T11, T12); the citizen sees the decision, rates it well and the case closes as resolved (T15). The audit trail holds each state change in order, and no AI suggestion was written. Two faults put into the code on purpose (a sidecar call when a resolution is proposed, a transition that needs an AI switch on) were each caught. The run with the real sidecar stopped waits for staging (Q30).
- **Result (2026-12-13, #629): test 2.** `tests/Feature/SiteSplitTest.php` boots each site, lists every route it registers (the package routes included), and requests each one, with each method, on the other site. All answer 404, apart from the root and `/up`, which every deployment has. It also checks that `FilamentServiceProvider` and `LivewireServiceProvider` are not loaded on the citizen site, and are loaded on the staff site.
  - **It found one shared route.** Laravel's default `'serve' => true` on the `local` disk registered `storage/{path}` on both sites: GET served a file of `storage/app/private` and PUT received an upload, each with a signed URL. Nothing in the application signs such URLs; Livewire previews use their own route. `serve` is now `false`, and the test fails if any site has a `storage.*` route again.
- **Result (2026-12-13, #635): test 1.**
  - *Entry points call actions only:* `LayersTest` keeps the DB facade and the query builder out of `App\Http`, `App\Filament`, `App\Jobs` and `App\Console`. `FilamentWritesTest` (#601) finds every write call in `App\Filament`. The new `tests/Architecture/EntryPointWritesTest.php` does the same for `App\Http`, `App\Jobs` and `App\Console` and keeps the Eloquent builder, the connection, the schema builder and PDO out of them. Its only write-named calls are three reviewed ones: the upload sweep deleting an old temporary file, and the staff session's last-seen time. A model save put into a controller and an Eloquent builder put into a job were each caught.
  - *Every Filament resource has a policy:* no Filament resource exists (`FilamentWritesTest`, item 2), so none can lack one.
  - *Only adapters import vendor SDKs:* `LayersTest` rule 6. `firebase/php-jwt`, which checks the Fayda ID token, is now listed and stays in `App\Adapters\Fayda`. A probe showed that Pest matches nothing on a bare `Firebase`, so each package is named by its own namespace as Composer maps it. The other names in the list are not installed; each needs the same check when it is added. A use of the JWT library put into `App\Support` was caught.
  - *Modules write only their own tables:* this is not a Pest test. Case data has no Eloquent model (`FilamentWritesTest`, item 3), and the database roles and functions decide what each process can write (data model §11 test 1).
- **Result (2026-12-13, #633): test 6.** `tests/Staff/StaffNetworkSessionTest.php` signs in a case officer and an administrator and sends the session cookie on every request, as a browser does. From an address outside the allowed ranges, each gets 403 on every GET page of both panels (more than 40), and on `/livewire/update`. An officer who opened a case from inside gets 403 for the same case from outside, the 403 shows neither the case nor the address, and no `case.viewed` is recorded; back inside, the same session opens the case again, so it was valid throughout. The guard without a session was already tested (`RestrictStaffNetworkTest`, `StaffSiteRoutesGuardTest`, #582). Four faults put into the guard on purpose (let in any request with cookies, with the session cookie, with a signed-in user, or to the case pages) were each caught.
- **Result (2026-12-13, #643): test 3, the database part.** `tests/Database/RoleMatrixTest.php` (data model §11 test 1) holds the reviewed list of every table right of each role in §7.1, column by column, and runs as each role a statement for every right it is not given; each fails with a permission error. The scanner and the AI sidecar have no database role. The Valkey ACL users and the object-store rights wait for staging (Q30).

## 12. Hand-offs and open points
- **#13 threat model:**
  - a STRIDE pass on each zone boundary in §5 and each flow in §8
  - the OpenBao vs host HSM choice, unseal key holders and rotation (§7.2)
  - the `proof` secret rotation
  - the egress proxy allow-list
  - WireGuard peer management
  - the staff CSP's `unsafe-eval` (from the #26 review)
- **#14 DPIA:** the external systems in §2 and what each receives; staff IP logging; FCM as a foreign push route with content-free payloads; backup locations.
- **#20 hosting annex (Lane 2, PR #28):**
  - the `sender` runs on the worker VMs as a separate process, so it needs no extra VM
  - the annex should add the **egress proxy** (it can share the mail-relay VM)
  - the annex should add the **zone list** in §5 as a network requirement
- **#16 staff console map (Lane 2):** `RestrictStaffNetwork` and the system actors in §4.2.
- **Phase 1B order:** this fixes the port list for "ports, one per PR" in the work plan: `KeyManager`, `ObjectStore`, `SmsGateway`, `PushSender`, `Mailer`, `Scanner`, `AiClient`, `FaydaClient`, `Clock`.
- **Open:**
  - **Q26:** WoredaNet or the public internet; it decides between §6 and its fallback
  - **Q21:** a staff directory would change sign-in, not the zones
  - **Q15:** the host; whether it offers an HSM or Ceph RGW
  - **Q22:** the domain
