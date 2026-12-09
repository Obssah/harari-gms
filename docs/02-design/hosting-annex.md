# Hosting requirements annex (for quotes) and staging server

- **Deliverable:** Phase 1A, work-plan item 11 (issue #20). **Lane 2.**
- **Purpose:** this page goes to hosting bidders as an annex to the request for quotes. It states what the Harari GMS needs from an in-country host, what the GMS team runs itself, and what the contract must say. §11 is the staging server.
- **Who gets it:** **Wingu Africa (WCX)** and **Ethio telecom Telecloud**, as [ADR-0013](../adr/0013-hosting-waf-ddos.md) decides. If the client mandates the MInT national data centre or a Harari facility (Q15a), the same annex applies to them.
- **Builds on:** ADR-0001 (VMs, not a managed Kubernetes platform), [ADR-0003](../adr/0003-database.md), [ADR-0004](../adr/0004-cache-and-queue.md), [ADR-0006](../adr/0006-object-storage.md), [ADR-0011](../adr/0011-file-scanning.md), [ADR-0012](../adr/0012-ai-serving.md), [ADR-0013](../adr/0013-hosting-waf-ddos.md), [ADR-0015](../adr/0015-observability.md), [ADR-0018](../adr/0018-ci-cd.md), [ADR-0020](../adr/0020-two-site-split.md), [ADR-0024](../adr/0024-staging-environment.md), and the [integrations and hosting research](../01-research/integrations-and-hosting.md) §7–§9.
- **Status:** design. Sizes are **estimates** from assumption A17 (volume). They are re-checked after the pilot. Points marked ⚠ need legal confirmation.

## 1. The system in one paragraph (for bidders)
The Harari Regional Grievance Management System lets citizens file and track grievances on the web, by mobile app and by SMS, and lets regional staff handle them. It holds **sensitive personal data**: complaints about officials, identity documents, evidence files and anonymous reports.

The GMS team runs the whole software stack on **virtual machines that the host provides**. It uses no managed database, storage or AI services from the host. The host provides:
- the facility, the VMs and storage
- the network, with **DDoS scrubbing**
- a second facility for disaster recovery, from a different operator (§5)

## 2. Rules that are not negotiable
Each of these must be accepted in writing in the quote.

| # | Requirement | Why |
|---|---|---|
| H1 | **All data stays in Ethiopia.** This covers primary data, replicas, backups, snapshots, logs, monitoring data and support copies. No remote access to the GMS environment from outside Ethiopia, including the host's own support staff. | Data localisation, strictest reading (A20; ⚠ LQ-02). |
| H2 | **No services from Cloudflare, Amazon S3 or Azure Blob** anywhere in the path: no CDN, DNS, scrubbing, storage or backup. | Project rule. |
| H3 | **The host does not inspect, log or keep the content or the client IP addresses of GMS traffic at layer 7.** If the host runs any proxy, load balancer or WAF in front of the GMS, its access logging is off. Network flow data kept for DDoS defence is limited to that use, kept no longer than 7 days, and never shared except under a legal order (⚠ LQ-11). | Anonymous filers must leave no IP trail (ADR-0015). |
| H4 | **The client holds the keys.** Disks are encrypted at rest. The GMS encrypts evidence and backups with keys the host never holds (ADR-0006). | Defence against host-side access. |
| H5 | **No lock-in.** Standard VMs with x86-64 Linux, and exportable disk images. On exit, every disk and object is returned in an open format, then deleted, with a written certificate of deletion. | Portability (research §7.4). |
| H6 | **Volumetric DDoS scrubbing is in the contract** (§6). | Cloudflare is banned; large attacks can only be absorbed upstream (ADR-0013). |

## 3. What runs where

```
                 Internet                       Office network / VPN (Q26)
                    │                                    │
          [host DDoS scrubbing]                          │
                    │                                    │
        ┌───────────┴────────────┐              ┌────────┴────────┐
        │ Edge: nginx/HAProxy +  │              │ Staff edge      │
        │ Coraza WAF, TLS 1.3    │              │ (VPN only)      │
        └───────────┬────────────┘              └────────┬────────┘
             citizen site + API                     staff site
                    └──────────────┬─────────────────────┘
                     app tier: web ×2 per site, workers ×2
                                   │   (private network)
     PostgreSQL 18 (primary + replica) · Valkey · object store · ClamAV
     AI sidecar (no internet) · observability · secrets · runner · MTA
```

- **Two public names:** the citizen site and API at `gms.<domain>`, and the staff site at `staff.gms.<domain>`, reachable from office networks or the VPN only (ADR-0020, Q26).
- **Everything else is on a private network** with no public address.
- **Outbound internet is closed by default** (§7).

## 4. Capacity (production primary)

### 4.1 Workload estimate (A17)
- Up to **30,000 grievances a year** at launch: about 80 a day, with peaks of about 5×. Fewer than 200,000 cases in the first five years.
- **Evidence:** about 40 % of cases have attachments, about 3 files of about 3 MB each, and each file is kept twice (original and safe copy). That is about **220 GB a year**, before voice notes.
- Traffic is small by data-centre standards. The sizing is driven by **isolation** (separate VMs per role) and **redundancy** (two of everything public-facing), not by load.

### 4.2 Virtual machines (estimate)

| Role | Count | vCPU | RAM (GB) | Disk | Notes |
|---|---|---|---|---|---|
| Edge, citizen site (nginx or HAProxy + Coraza WAF) | 2 | 2 | 4 | 40 GB | Public IPv4 address; a floating IP or a host load balancer **with logging off** (H3) |
| Edge, staff site (VPN gateway + proxy) | 1 | 2 | 4 | 40 GB | WireGuard or IPsec to offices (Q26) |
| Citizen web + API | 2 | 4 | 8 | 60 GB | |
| Staff web (Filament) | 2 | 4 | 8 | 60 GB | |
| Queue workers (SLA timers, notifications) | 2 | 4 | 8 | 60 GB | |
| File scanning (ClamAV, libvips; later CDR) | 2 | 4 | 8 | 100 GB | Network-isolated (ADR-0011) |
| PostgreSQL 18 (primary, plus streaming replica) | 2 | 8 | 32 | 500 GB NVMe or SSD each | WAL archive to object storage |
| Valkey 8 | 2 | 2 | 4 | 40 GB | |
| Object store (SeaweedFS), if the host does not offer Ceph RGW | 3 | 4 | 8 | 2 TB usable in total at start, expandable to 4 TB | See §4.3 |
| AI sidecar, MVP (CPU only) | 2 | 16 | 64 | 200 GB | No internet route (ADR-0012) |
| Observability (Prometheus, Loki, Grafana, GlitchTip) | 1 | 4 | 16 | 1 TB | |
| Secrets and keys (OpenBao, or the host's HSM if offered) | 3 | 2 | 4 | 40 GB | Key design is in the threat model (#13) §7.1. If the host has an HSM, OpenBao uses it for auto-unseal (checklist 18) |
| Deploy runner + image registry | 1 | 4 | 8 | 300 GB | The self-hosted runner and in-country registry (ADR-0018) |
| Mail relay (outbound only) + egress forward proxy | 1 | 2 | 2 | 40 GB | SPF, DKIM and DMARC on the GMS domain (research §6). The same VM runs the **egress forward proxy**, with a hostname allow-list: all outbound HTTPS from the app tier goes through it (§7) |
| Push server (ntfy, for UnifiedPush) | 1 | 2 | 4 | 40 GB | Content-free notices (research §5) |
| Bastion (admin access) | 1 | 2 | 2 | 20 GB | |
| **Total, MVP** | **28** | **≈ 122** | **≈ 344** | **≈ 6 TB usable** | |
| AI GPU node, **v1.1** | 1 | 16 | 64 | 500 GB | **One GPU with 24 GB or more**. Quote it as an option, with the price and delivery time. |

Bidders may propose fewer, larger VMs if they keep the isolation between the public edge, the app tier, the data tier and the AI sidecar.

**Option: confidential-computing VMs.** Quote, as a priced option and not a requirement, the PostgreSQL VMs and the app-tier VMs (citizen web, staff web, workers) as confidential VMs with **AMD SEV-SNP or Intel TDX**, so that their memory is encrypted against the host. This closes the ASVS V11.7.1 gap in the threat model (#13). State the CPU generation, attestation support and the price difference.

### 4.3 Storage
- **Block storage** for each VM, as above. SSD or NVMe for the database. Snapshots must be available but are **not** the backup (§5).
- **Object storage.** If the host runs **Ceph RGW** and offers it as a service in Ethiopia, quote it: 2 TB at start, growing to 4 TB, with versioning and object lock if available. Otherwise the GMS runs SeaweedFS on the three VMs above.
- **Backup storage at the DR site:** 6 TB at start, for 30 days of daily backups plus weekly and monthly copies. Retention follows the DPIA (Q11).

## 5. Availability, backups and disaster recovery

| Requirement | Target |
|---|---|
| Facility | Uptime Institute **Tier III** (facility certification preferred; design certification accepted with evidence). Copies of the certificates go with the quote. |
| Infrastructure availability (power, network, VM platform) | **≥ 99.9 % a month**, with service credits. State the measurement method. |
| **RPO / RTO** for the GMS | **≤ 15 minutes / ≤ 4 hours** (A18, Q15a). The host provides what makes this possible; the GMS team runs the failover. |
| **DR site** | A **different operator and facility in Addis Ababa**, linked to the primary by a private connection or a VPN of at least 100 Mbps. On standby: PostgreSQL streaming replica (2 × 8 vCPU / 32 GB), object replication, Valkey, and one VM per app role. The rest is started only on failover: the host must give **capacity on demand** within 1 hour. |
| Tertiary copy | Encrypted offline or immutable backups in **Harar**, in a regional government server room if one exists (Q15b). Not the host's responsibility; listed here for completeness. |
| Tests | A **restore test each quarter** and a **DR failover exercise each year**. The host takes part, and the result is recorded. |
| Maintenance | At least **7 days' notice** for planned work. There is no planned downtime of public-facing services; live migration or a rolling move is used. |

## 6. DDoS and network security (from the host)

| # | Requirement | The quote must state |
|---|---|---|
| D1 | **Volumetric DDoS scrubbing** for the GMS public addresses, always on or detecting automatically | Scrubbing capacity (Gbps), time to mitigate, who operates it (host, Ethio telecom or INSA), and the cost |
| D2 | Scrubbing in Ethiopia, by an Ethiopian operator | Location of the scrubbing centre |
| D3 | Clean traffic is delivered without terminating TLS. The host does not hold the GMS's TLS keys. | How clean traffic is returned |
| D4 | **Attack reports** to the GMS team within 1 hour of mitigation starting | The report format |
| D5 | Access to **INSA's Gasha WAF** or an INSA security assessment, if available to the client (Q15c, ⚠ LQ-18) | Yes or no, and the process |
| D6 | A firewall or security groups that the GMS team configures, with default-deny inbound and outbound rules | The interface (portal, API) |

The GMS team runs its own WAF (OWASP Coraza with Core Rule Set v4), rate limits and proof-of-work challenges (ADR-0013, ADR-0014). The host is **not** asked to run a layer-7 WAF that sees decrypted traffic.

## 7. Network

| Item | Requirement |
|---|---|
| Public addresses | At least **4 public IPv4 addresses** (2 citizen edge, 1 staff VPN, 1 spare). IPv6 preferred if available. |
| Bandwidth | **50 Mbps committed, burstable to 200 Mbps**, with national and international transit. Most users are in Ethiopia, so the quote must state the national peering at the Ethiopian Internet Exchange, if any. |
| Inbound | Only TCP 443 (and 80 for the redirect) to the citizen edge; the VPN port to the staff edge. Everything else is closed. |
| Outbound (allow-list, set by the GMS team) | The SMS aggregators; Fayda eSignet; Firebase Cloud Messaging; an in-country NTP source; OS and package mirrors (an in-country mirror preferred); outbound SMTP from the mail relay only. All outbound HTTPS from the app tier goes through the GMS **egress forward proxy** (§4.2), which allows only those hostnames. **The AI sidecar and the file-scanning VMs have no internet route.** |
| Private network | A private network between all GMS VMs, not shared with other customers, with at least 1 Gbps between VMs. |
| Network zones | The private network must support **eight zones, Z1–Z8** (citizen edge, staff edge, application, data, isolated processing, keys, egress, management; architecture `docs/02-design/architecture.md` §5). Each zone is **its own subnet or VLAN** with **default-deny** rules between zones, set by the GMS team through the host's firewall or security groups (D6). State how many subnets or VLANs are included. |
| Staff connectivity | A link to **WoredaNet** or its successor, if the host can offer one, so staff keep working during public-internet shutdowns (Q26). State whether it is possible and what it costs. |
| DNS | DNS for the GMS domain run **in-country** with **DNSSEC** (Q22). If the host offers this, quote it; otherwise the GMS team runs it. |

## 8. Access, operations and support
- **Full administrative access** to the GMS VMs for the GMS team, over SSH keys through the bastion. There is no host access to the inside of the VMs except on a written request from the client, and every such access is logged and reported.
- **A console** (portal or API) to start, stop, resize, snapshot and re-image VMs, with **two-factor sign-in** and per-user accounts.
- **Images:** Ubuntu 24.04 LTS or Debian 12/13, or uploading our own images.
- **Support:** 24/7 for severity-1 incidents (the platform is down or there is a security incident), with a **response within 30 minutes** and a named escalation path; business hours for everything else. Support in Amharic or English.
- **Security incident notice:** the host tells the client within **24 hours** of detecting any incident that affects the GMS environment, so the client can meet its own legal deadlines (⚠ LQ-07).
- **Patching** of the virtualisation platform without downtime to GMS VMs.

## 9. Contract clauses to include
1. **Residency and access** (H1, H3), including subcontractors. A list of all subcontractors with access to the facility or platform, and notice before any change.
2. **Audit rights:** the client, or an auditor it names (including INSA), may audit the controls that apply to the GMS once a year and after any incident (⚠ LQ-18).
3. **Certificates:** Tier III, and ISO/IEC 27001 or CSA STAR if held. Kept valid for the contract term; the client is told if one lapses.
4. **Data return and deletion** (H5), within 30 days of the end of the contract, and exit assistance for up to 90 days.
5. **Pricing** in **Ethiopian birr**, fixed for 3 years, with the price per unit (vCPU, GB RAM, TB storage, Mbps, public IP, GPU) for growth.
6. **Service credits** for missing the availability target (§5) and the DDoS response (§6).
7. **Legal orders:** the host tells the client of any order to disclose GMS data, unless the law forbids it, and discloses only what the order requires (⚠ LQ-12).
8. **Change of control or of facility:** at least 90 days' notice, with the right to end the contract without penalty.

## 10. Quote response checklist
Bidders answer each line: **Yes**, **No** or **Partly**, with details.

| # | Item | Section |
|---|---|---|
| 1 | Accepts H1–H6 in writing | §2 |
| 2 | Tier III certificate (facility or design), with a copy | §5 |
| 3 | The VM list in §4.2, priced per month; the GPU option priced separately | §4 |
| 4 | Ceph RGW object storage in Ethiopia, offered as a service, or not | §4.3 |
| 5 | DR facility from a different operator, with capacity on demand within 1 hour | §5 |
| 6 | DDoS scrubbing: capacity, time to mitigate, operator, location | §6 |
| 7 | Gasha WAF or an INSA assessment available | §6 |
| 8 | Public IPv4 and IPv6, bandwidth, national peering | §7 |
| 9 | WoredaNet link possible | §7 |
| 10 | In-country DNS with DNSSEC | §7 |
| 11 | Console with two-factor sign-in and an API | §8 |
| 12 | Support hours, response times, languages | §8 |
| 13 | Certificates held (ISO/IEC 27001, CSA STAR) | §9 |
| 14 | Data return, deletion certificate, exit assistance | §9 |
| 15 | Birr pricing fixed for 3 years; unit prices | §9 |
| 16 | Time to deliver the environment after signing | — |
| 17 | Eight private subnets or VLANs (Z1–Z8) with default-deny rules between them | §7 |
| 18 | An HSM, if offered: its interface (PKCS#11 or a KMS API), certification and price | §4.2 |
| 19 | Confidential-computing VMs (AMD SEV-SNP or Intel TDX) for the database and app tier, priced as an option | §4.2 |

## 11. Staging server (ADR-0024, Q30)
One small server for Phase 1B onwards. It holds **synthetic data only**, so it may run abroad if no in-country VM can be had quickly (A23). In-country is preferred: if the production bidder can provide it at once, take it there.

| Item | Requirement |
|---|---|
| Size | **1 VM: 8 vCPU, 32 GB RAM, 250 GB SSD.** Both sites, PostgreSQL 18 with pgvector, Valkey, workers and ClamAV on one machine, scaled down. No AI sidecar at first; when it is needed, add a second VM with 8 vCPU and 32 GB. |
| OS | Ubuntu 24.04 LTS with unattended security updates |
| Network | One public IPv4 address; two host names (citizen and staff); TLS from Let's Encrypt or the domain's CA |
| Access | SSH keys only, from the GitHub-hosted deploy runner and named team members. Basic auth or an IP allow-list on both sites, so the public and search engines never reach them (ADR-0024). |
| Provider | **No banned providers** (H2) and nothing from Cloudflare in front. Any reputable VM provider otherwise. |
| Data | Seeders only. No import feature enabled. A "Staging — test data only" banner. SMS and email go to a local catcher (ADR-0024). |
| Backups | None needed beyond a weekly snapshot: the data is synthetic and can be re-seeded. |
| Cost owner | To be decided by the client (Q30) |

## 12. Open points

| # | Point | Owner | Logged as |
|---|---|---|---|
| 1 | Preferred or mandated provider; procurement rules; INSA review | Client | Q15a, LQ-18 |
| 2 | A Harari server room for the tertiary backup | Client | Q15b |
| 3 | Who scrubs DDoS; Gasha WAF | Client and bidders | Q15c |
| 4 | Domain and DNS control | Client | Q22 |
| 5 | Staff over WoredaNet or the public internet with a VPN | Client | Q26 |
| 6 | Staging location and who pays | Client | Q30 |
| 7 | Volume and DR targets behind the sizing | Client | A17, A18 |
| 8 | Scope of data localisation (backups, logs, DR copies) | Client's counsel | LQ-02 |
| 9 | Key management: the host's HSM (PKCS#11 or KMS API, for OpenBao auto-unseal) or OpenBao alone | Lane 1 (threat model #13 §7.1) | §4.2, checklist 18 |
