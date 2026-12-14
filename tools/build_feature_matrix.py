#!/usr/bin/env python3
"""Build docs/01-research/feature-matrix.{csv,md} from one source table.

Change: Confirm = Gate D priority stands; Extend = new feature from Phase 0
research; Challenge = Gate D priority or scope changed (reason given).
Evidence codes: Fnn = benchmark-report.md §4; ADR-nnnn; LEG-nn / LQ-nn =
legal-and-standards.md; LAI = language-ai.md; INT = integrations-and-hosting.md.
"""
import csv, pathlib, collections

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT = ROOT / "docs" / "01-research"

# (area, feature, priority, change, gate_d_priority, screens, evidence, note)
R = [
# 1 Intake channels
("Intake","Citizen web portal (PWA), 4 languages, /{lang}/ URLs","MVP","Confirm","MVP","Area A","F01; ADR-0021",""),
("Intake","Android-first mobile app (iOS optional)","v1.1","Challenge","MVP","Area B","EFPApp profile; ADR-0009; ADR-0031","Moved to v1.1 by ADR-0031: the installable web site, SMS and desk filing carry the launch"),
("Intake","Assisted / walk-in / call-centre filing, 'filed on behalf of', free of charge notice","MVP","Extend","MVP","C14","F52","Add a visible 'this service is free' notice: CPGRAMS had to forbid intermediary fees"),
("Intake","Printable paper intake form for kebele offices, later data entry","MVP","Confirm","MVP","E05","F52; INT §9","Shutdown fallback"),
("Intake","SMS outbound notifications and OTP (content-free)","MVP","Confirm","MVP","E03","INT §2; ADR-0013",""),
("Intake","SMS inbound filing and status check (short code)","v1.1","Confirm","v1.1","E01, D16","INT §2.4; Q13a","Needs a short code on both networks"),
("Intake","Telegram bot","Later","Challenge","v1.1","E02, D13, D16","F26; ADR-0016; ADR-0037; LQ-03; INT §3","No bot in v1.1 (ADR-0037). Limited mode only (content-free notices + coarse status, no filing), and only after legal clearance and written client approval, starting as an information-only bot"),
("Intake","Voice note recording (stored as evidence)","MVP","Challenge","v1.1","A11","LAI","Recording and storing audio is cheap and helps low-literacy users; only the transcription waits for v1.1"),
("Intake","Speech-to-text of voice notes for staff (Amharic, Oromo)","v1.1","Confirm","v1.1","A11, C05 AI panel","F25; LAI §1; ADR-0012","Harari voice goes to human translators"),
("Intake","QR codes at offices linking to the portal with office pre-selected","v1.1","Extend","—","A09","F27","Never pre-fills anything identifying"),
("Intake","One case model with a channel field","MVP","Confirm","MVP","C03, C05","F01",""),
("Intake","USSD channel","Excluded","Confirm","Excluded","—","Brief §4.1; A11","Out of scope by instruction"),
# 2 Identity & anonymity
("Identity","Anonymous / Confidential / Identified modes with plain-language comparison","MVP","Confirm","MVP","A04","F29",""),
("Identity","Receipt code + PIN; no staff recovery","MVP","Confirm","MVP","A15, A16, A16b","F28; ADR-0017","Receipt length decision Q27"),
("Identity","Receipt lockout, keyed-hash lookup, Argon2id PIN","MVP","Extend","—","A16b","ADR-0017; ASVS 6.5.2",""),
("Identity","Phone OTP sign-in (Ethiopian numbers only, budget caps)","MVP","Confirm","MVP","A05","ADR-0014; INT §2",""),
("Identity","Fayda eSignet sign-in / verification (store pairwise sub only)","v1.1","Confirm","v1.1","A05, B11","F51; INT §4; LQ-17",""),
("Identity","Break-glass identity unseal, dual approval, reason, audit","MVP","Confirm","MVP","C12, C01b, C20","F31; LQ-12",""),
("Identity","Upgrade anonymous to identified (one-way)","v1.1","Confirm","v1.1","A23","F30",""),
("Identity","Representative filing","MVP","Confirm","MVP","A06","",""),
("Identity","Group filing","v1.1","Confirm","v1.1","A06","",""),
("Identity","No IP logging on anonymous routes, enforced by test","MVP","Confirm","MVP","⚙","F33; ADR-0015",""),
# 3 Guided submission
("Submission","'Is this the right place?' pre-triage, emergency panel, out-of-scope referral notice","MVP","Confirm","MVP","A02, A02b, A03","F19",""),
("Submission","Accept complaints in the citizen's own words (no legal terms needed)","MVP","Extend","—","A11, content guide","F54","Content-style rule"),
("Submission","Category catalogue with dynamic, versioned questionnaires","MVP","Confirm","MVP","A07, A08, D04","F47",""),
("Submission","Office + official directory with 'unknown official'","MVP","Confirm","MVP","A09","",""),
("Submission","Ethiopian-calendar date, woreda/kebele; map pin off for anonymous","MVP","Confirm","MVP","A10, B06","F48, F50",""),
("Submission","Evidence upload: allow-list, resumable, metadata warning and stripping","MVP","Confirm","MVP","A12, B06","F34; ADR-0011",""),
("Submission","Draft autosave (device-only for anonymous), offline outbox","MVP","Confirm","MVP","A30, B07","INT §9",""),
("Submission","Self-hosted adaptive proof-of-work, no CAPTCHA","MVP","Extend","MVP (implied)","A14","ADR-0014",""),
("Submission","Privacy notice and consent text per PDPP","MVP","Confirm","MVP","A13","LEG; LQ-06",""),
("Submission","Sexual exploitation/harassment (SEA/SH) category with protected routing and referral to support services","MVP","Extend","—","A07, C06, D03","F38","Restricted queue, survivor-centred wording"),
# 4 Workflow
("Workflow","Configurable state machine with public-stage mapping","MVP","Confirm","MVP","C05, A17","F09",""),
("Workflow","SLA policies: acknowledgement, first response, resolution; business calendar; holidays; versioned","MVP","Confirm","MVP","C05, D05, D07","F06, F07, F09; A09","A09 to be re-decided: CPGRAMS uses 21 calendar days"),
("Workflow","Mandatory interim reply (reason + new date) before an SLA is extended","MVP","Extend","—","C05b, D05","F05",""),
("Workflow","'Request more information' pauses the clock instead of closing","MVP","Extend","—","A19, C05","F16",""),
("Workflow","SLA pause during declared shutdowns (audited toggle)","MVP","Extend","—","D05","INT §9; Q25",""),
("Workflow","Urgent/priority flag with accelerated SLA","MVP","Extend","v1.1 (AI flag)","C05, C06","F08","Manual flag in MVP; AI urgency hint stays v1.1"),
("Workflow","Pre-breach warnings and escalation ladder to named senior officer","MVP","Confirm","MVP","D06, C02, C07","F10",""),
("Workflow","Rule-based routing + AI suggestion, human confirms","MVP","Confirm","MVP","C06","F01, F21; ADR-0012",""),
("Workflow","Transfer between offices with audit, transfer cap and lead-office rule","MVP","Extend","MVP","C07","F02","Korea 'ping-pong': cases bounced 10+ times"),
("Workflow","Joint handling by several offices","v1.1","Extend","—","C05","F03",""),
("Workflow","Merge / split / link; duplicates","v1.1","Confirm","v1.1","C08, C05f","F04",""),
("Workflow","Conflict-of-interest auto-exclusion, declarations, senior-official queue","MVP","Confirm","MVP","C05, C11, C03, D01","F37; ADR-0003",""),
("Workflow","Early-resolution path for front-line staff","MVP","Extend","—","C05","F17",""),
("Workflow","Closure requires reason code, action report, evidence; four-eyes approval","MVP","Confirm","MVP","C09","F15",""),
("Workflow","Share draft outcome with parties before final response","Later","Extend","—","C09","F18",""),
("Workflow","Satisfaction rating; 'Poor' unlocks one appeal","MVP","Confirm","MVP","A21, A22","F11",""),
("Workflow","Independent appellate officer with a fixed appeal SLA","MVP","Confirm","MVP","C10","F12; LQ-10","CPGRAMS: 30 days"),
("Workflow","Appeal through any channel (web, app, SMS, assisted)","v1.1","Extend","—","A22, C14","F13","Web/app in MVP"),
("Workflow","Retaliation check-ins at 30/90/180 days","v1.1","Confirm","v1.1","A24","F55",""),
("Workflow","Tasks, hearings, field visits","v1.1","Confirm","v1.1","C05e","",""),
("Workflow","Random spot-check sampling of closed cases","v1.1","Extend","—","C17","F46",""),
# 5 Communication
("Communication","Two-way public message thread (anonymous via receipt + PIN), survives closure","MVP","Extend","MVP","A18, B09, C05b","F36","Extended: thread stays open after closure for the appeal window"),
("Communication","Internal notes as a separate entity","MVP","Confirm","MVP","C05c","",""),
("Communication","Content-free notification fan-out (SMS, email, push, in-app)","MVP","Confirm","MVP","E03, A26, B10, D08","INT §5",""),
("Communication","Expected resolution date shown to the citizen","MVP","Confirm","MVP","A17","F49",""),
("Communication","Template library per language with variables","MVP","Confirm","MVP","D08","",""),
("Communication","PDF letters: letterhead, Ethiopian date, QR verification","MVP","Confirm","MVP","C15, E04","LQ-19",""),
("Communication","Outbound SMS/call satisfaction survey after closure","v1.1","Extend","—","E03","F14",""),
("Communication","Harari human translator queue (text and voice)","MVP","Extend","—","C05 AI panel","LAI §2.1; A19; Q28","No model supports Harari"),
# 6 Evidence & records
("Evidence","SHA-256 per file, chain of custody, logged downloads","MVP","Confirm","MVP","C05d","",""),
("Evidence","Malware scan, quarantine, EXIF strip","MVP","Confirm","MVP","A12, C05d","ADR-0011",""),
("Evidence","Content disarm and reconstruction (safe copies)","v1.1","Confirm","v1.1","C05d","ADR-0011",""),
("Evidence","Per-object / per-case encryption keys","MVP","Extend","MVP (⚙)","⚙","F32; ADR-0006",""),
("Evidence","Retention policies and legal hold","MVP","Challenge","v1.1","D10, C21","LEG; LQ-16; F35","PDPP needs a defined retention policy at go-live; automated deletion jobs and certificates can follow in v1.1"),
("Evidence","Automated deletion, deletion certificates, archive export","v1.1","Confirm","v1.1","C21","LQ-16",""),
("Evidence","Data-subject request handling (access, correction) for identified users","MVP","Challenge","v1.1","C21","LEG; LQ-06","PDPP rights apply from day one; a manual DPO workflow is enough for MVP"),
# 7 AI
("AI","Language hint (GlotLID); Harari never auto-detected","MVP","Challenge","MVP","C05","LAI; ADR-0012","Hint only; the citizen's chosen language is authoritative"),
("AI","Machine translation for staff (original always shown)","v1.1","Challenge","MVP","C05 AI panel","F23; LAI §2; ADR-0012; Q23","Needs a GPU and licence clearance; Amharic/Oromo only"),
("AI","Category / office suggestion (embeddings + kNN)","MVP","Confirm","MVP","C05, C03, C06","F21; LAI §3",""),
("AI","Urgency / risk hints","v1.1","Confirm","v1.1","C05, C03","F08",""),
("AI","Duplicate / cluster hints","MVP","Challenge","v1.1","C05, C05f","F24; LAI §3; ADR-0012","Cheap on CPU with the same embeddings as routing"),
("AI","PII redaction preview (regex for phones and Fayda numbers, plus a name list)","MVP","Challenge","v1.1","A28, ⚙","LAI §5","Regex-based, cheap; NER in v1.1"),
("AI","Summarisation","Later","Challenge","v1.1","C05 AI panel","LAI §4; ADR-0012","Shadow pilot first; small LLM quality in Amharic is unproven"),
("AI","Draft replies grounded in policy","Later","Challenge","v1.1","C05 AI panel","F22; LAI §4","ACRC built theirs in-house over years"),
("AI","Spam hint into a reviewable queue (never auto-reject)","MVP","Confirm","MVP","C03","F20",""),
("AI","Kill switch per capability; system works with AI off","MVP","Confirm","MVP","D13","ADR-0012",""),
("AI","Logging, per-language evaluation sets, bias report","v1.1","Confirm","v1.1","D15","LAI §7",""),
# 8 Analytics & transparency
("Analytics","Executive dashboard (volume, backlog, ageing, SLA, satisfaction, appeals, heat-map, repeat offices)","MVP","Confirm","MVP","C17","F42",""),
("Analytics","Office scorecards / league table; monthly reports","v1.1","Confirm","v1.1","C18, C19","F42",""),
("Analytics","Root-cause tagging and corrective actions","v1.1","Confirm","v1.1","C16, C09","F40",""),
("Analytics","Early-warning trend alerts to offices","v1.1","Extend","—","C17","F41",""),
("Analytics","Public transparency page, 'You said, we did', with k-anonymity","v1.1","Confirm","v1.1","A28","F43",""),
("Analytics","Open data download / read-only open API","Later","Extend","v1.1 (download)","A28","F43; Open311","CSV download stays v1.1; Open311-style read API Later"),
("Analytics","Annual published learning report","v1.1","Extend","—","C19","F44",""),
("Analytics","Disaggregated reporting (gender, age, disability, location, language), optional questions","v1.1","Extend","—","A08, C17","F45","Optional fields only; never for anonymous inference"),
("Analytics","Public case map","Later","Challenge","—","—","F57","Only for non-sensitive infrastructure categories; re-identification risk in a small region"),
# 9 Admin
("Admin","Org directory, geography, categories, questionnaires, SLA, ladders, holidays, templates, referrals, retention, flags, translations","MVP","Confirm","MVP","D01–D10, D13, D14","",""),
("Admin","Users, roles + ABAC; mandatory MFA (TOTP; passkeys v1.1); step-up","MVP","Confirm","MVP","D11, C01, C01b","ADR-0023",""),
("Admin","Joiner / mover / leaver","v1.1","Confirm","v1.1","D12","ADR-0023",""),
("Admin","Referral directory incl. FEACC (corruption) and the Ombudsman (maladministration)","MVP","Extend","MVP","A03, D09","F56; LQ-15",""),
("Admin","Reasonable-adjustment record per case","v1.1","Extend","—","C05","F53",""),
("Admin","Audit-chain integrity status; audit log of every view/edit/close; confidentiality-breach sanctions","MVP","Confirm","MVP","D17, C05g, C20","F39; LEG",""),
# 10 Mobile
("Mobile","File, track, message, appeal, rate","v1.1","Challenge","MVP","B05–B09","ADR-0031","Moved to v1.1 by ADR-0031: the installable web site, SMS and desk filing carry the launch"),
("Mobile","Content-free push (FCM 'sync' only); in-app polling fallback; optional UnifiedPush","v1.1","Challenge","MVP","B10","INT §5; ADR-0031","Moved to v1.1 by ADR-0031: the installable web site, SMS and desk filing carry the launch"),
("Mobile","One-tap hotline and emergency","v1.1","Challenge","MVP","B04","ADR-0031","Moved to v1.1 by ADR-0031: the installable web site, SMS and desk filing carry the launch"),
("Mobile","Biometric / PIN app lock; screenshot protection","v1.1","Challenge","MVP","B03, B12","ADR-0031","Moved to v1.1 by ADR-0031: the installable web site, SMS and desk filing carry the launch. Until then the web site has a short idle timeout and a leave-quickly control on case pages"),
("Mobile","No third-party analytics or crash SDKs; egress test in CI","v1.1","Challenge","MVP","⚙","ADR-0009, ADR-0015, ADR-0031","Applies when the app is built (v1.1)"),
("Mobile","Direct signed APK download for phones without Play Services","v1.1","Extend","—","—","Q20",""),
]

rows = []
for i, (area, feat, prio, chg, gd, scr, ev, note) in enumerate(R, 1):
    rows.append({"id": f"FM-{i:03d}", "area": area, "feature": feat, "priority": prio,
                 "change_vs_gate_d": chg, "gate_d_priority": gd, "screens": scr,
                 "evidence": ev, "note": note})

with open(OUT / "feature-matrix.csv", "w", newline="") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0].keys())); w.writeheader(); w.writerows(rows)

cnt = collections.Counter(r["priority"] for r in rows)
chg = collections.Counter(r["change_vs_gate_d"] for r in rows)
md = ["# Feature matrix (Phase 0)", "",
      "Generated by `tools/build_feature_matrix.py`. Do not edit by hand; edit the script and re-run. The CSV twin is [`feature-matrix.csv`](feature-matrix.csv).", "",
      "It confirms, extends or challenges the Gate D feature map (`docs/13-ux-design/feature-screen-map.md`), using the Phase 0 research:", "",
      "- **Fnn**: features surfaced by benchmarks, [`benchmark-report.md` §4](benchmark-report.md)",
      "- **LEG / LQ**: [`legal-and-standards.md`](legal-and-standards.md)",
      "- **LAI**: [`language-ai.md`](language-ai.md)",
      "- **INT**: [`integrations-and-hosting.md`](integrations-and-hosting.md)",
      "- **ADR-nnnn**: [`../adr/`](../adr/README.md)", "",
      "**Change** means:",
      "- **Confirm**: the Gate D priority stands.",
      "- **Extend**: a new feature or a widened scope.",
      "- **Challenge**: a priority or scope changed; the reason is in the Note column.", "",
      f"**Totals:** {len(rows)} features. " + " · ".join(f"{k} {cnt[k]}" for k in ["MVP","v1.1","Later","Excluded"]) +
      f". Change vs Gate D: " + " · ".join(f"{k} {chg[k]}" for k in ["Confirm","Extend","Challenge"]) + ".", "",
      "**USSD is excluded** (FM-012).", "", "**Gate 0 (2026-12-09):** Obssa approved these priorities, including the 11 challenges below.", ""]
for area in dict.fromkeys(r["area"] for r in rows):
    md += [f"## {area}", "", "| ID | Feature | Priority | Change | Gate D | Screens | Evidence | Note |", "|---|---|---|---|---|---|---|---|"]
    for r in rows:
        if r["area"] == area:
            p = f"**{r['priority']}**" if r["change_vs_gate_d"] == "Challenge" else r["priority"]
            md.append(f"| {r['id']} | {r['feature']} | {p} | {r['change_vs_gate_d']} | {r['gate_d_priority']} | {r['screens']} | {r['evidence']} | {r['note']} |")
    md.append("")
md += ["## Challenges at a glance", "", "| ID | Feature | Gate D → Phase 0 | Why |", "|---|---|---|---|"]
for r in rows:
    if r["change_vs_gate_d"] == "Challenge":
        md.append(f"| {r['id']} | {r['feature']} | {r['gate_d_priority']} → **{r['priority']}** | {r['note']} |")
(OUT / "feature-matrix.md").write_text("\n".join(md) + "\n")
print(len(rows), dict(cnt), dict(chg))
