/* Area D — Admin console: all configuration is data, not code. */
(function (g) {
  const { icon, screen, date, missingReport, LANGS } = g.GMS;
  const { consoleWrap, prio } = g.UI;
  const CW = (b, on) => consoleWrap(b, { admin: true, on });
  const tbl = (head, rows) => `<div class="table-wrap"><table class="t"><thead><tr>${head.map((h) => `<th>${h}</th>`).join("")}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((c) => `<td>${c}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;
  const head = (title, btn) => `<div class="row between"><h1>${title}</h1>${btn ? `<button class="btn btn-primary btn-sm">+ ${btn}</button>` : ""}</div>`;

  screen({ id: "D01", area: "D", title: "Org directory (offices, units, officials)", prio: "MVP", frame: "console",
    notes: ["Sector hierarchy (bureaus → units) × geographic hierarchy (woreda → kebele)", "Officials & positions; link to system user (for auto-exclusion)", "Public subset exposed to citizen picker"],
    render: () => CW(`${head("Org directory", "Office")}<div class="grid" style="grid-template-columns:280px 1fr"><div class="card flat small"><b>Region</b><ul style="padding-left:16px;margin:6px 0"><li>President's Office<ul><li>Grievance Hearing Office</li></ul></li><li><b>Land Administration Bureau</b><ul><li>Title desk</li><li>Survey unit</li></ul></li><li>Water & Sewerage Authority</li><li>Health Bureau</li><li>Woreda administrations (9)</li></ul></div>
      <div class="card"><h3>Land Administration Bureau</h3>${tbl(["Position", "Holder (synthetic)", "System user", "Public?"], [["Bureau head", "Official A", '<span class="badge b-teal">linked</span>', "yes"], ["Title desk supervisor", "Official B", '<span class="badge b-teal">linked</span>', "yes"], ["Clerk", "Official C", "—", "no"]])}<p class="xs muted">If a linked official is named in a case, they are automatically excluded from it — in every API, search index, export and notification.</p></div></div>`, "D01") });

  screen({ id: "D02", area: "D", title: "Geography (woredas & kebeles)", prio: "MVP", frame: "console",
    notes: ["Region → woreda (urban/rural) → kebele", "Translated names; ⚠ official list from client"],
    render: () => CW(`${head("Geography", "Kebele")}${tbl(["Woreda", "Type", "Kebeles", "ሐረሪ", "Afaan Oromoo", "አማርኛ"], [["Amir-Nur", "urban", 4, "ኣሚር ኑር", "Amiir Nuur", "አሚር ኑር"], ["Abadir", "urban", 4, "ኣባድር", "Abaadir", "አባድር"], ["Shenkor", "urban", 4, "ሸንኮር", "Shankoor", "ሸንኮር"], ["Sofi", "rural", 6, "ሶፊ", "Sofii", "ሶፊ"], ["Erer", "rural", 6, "ኤረር", "Erer", "ኤረር"]])}<p class="xs muted">Synthetic seed — replace with official administrative list.</p>`, "D02") });

  screen({ id: "D03", area: "D", title: "Categories (translated tree)", prio: "MVP", frame: "console",
    notes: ["Stable keys; labels per language; missing translations flagged", "Each category links questionnaire, SLA policy, default route"],
    render: () => CW(`${head("Categories", "Category")}${tbl(["Key", "English", "አማርኛ", "ሐረሪ", "Oromoo", "SLA policy", "Form"], [["delay_of_service", "Delay of service", "የአገልግሎት መዘግየት", "✓ draft", "✓", "STD-21", "v3"], ["refusal_to_act", "Refusal to act", "አገልግሎት መከልከል", "✓ draft", "✓", "STD-21", "v2"], ["misconduct", "Misconduct", "ሥነ ምግባር ጉድለት", '<span class="badge b-red">missing</span>', "✓", "SENS-15", "v2"], ["bribery_request", "Request for a bribe", "ጉቦ መጠየቅ", "✓ draft", "✓", "REFER", "v1"]])}`, "D03") });

  screen({ id: "D04", area: "D", title: "Questionnaire form builder (versioned)", prio: "MVP", frame: "console",
    notes: ["Drag fields; types: text, choice, date (EC), yes/no, file, office picker", "Conditional logic; versioning (cases keep their version)", "Preview in each language"],
    render: () => CW(`${head("Form builder · Delay of service · v3 (draft)")}<div class="grid" style="grid-template-columns:200px 1fr 260px">
      <div class="card flat small"><b>Field types</b>${["Short text", "Long text", "Choice", "Yes / No", "Date (EC/GC)", "Office picker", "File", "Info text"].map((f) => `<div class="file" style="margin-top:6px;padding:8px">${icon("list")} ${f}</div>`).join("")}</div>
      <div class="card"><div class="stack">${[["Which service?", "Choice · required"], ["When did you apply?", "Date (EC) · required"], ["Do you have a reference number?", "Yes/No"], ["Reference number", "Short text · shown if previous = Yes"], ["What were you told?", "Choice"]].map(([q, m], i) => `<div class="file" style="${i === 3 ? "border-left:4px solid var(--teal-500)" : ""}"><div class="grow"><b class="small">${q}</b><div class="xs muted">${m}</div></div>${icon("menu")}</div>`).join("")}</div></div>
      <div class="card flat small"><b>Field settings</b><div class="field" style="margin-top:8px"><label>Show when</label><input class="input" value="ref_exists == yes"></div><div class="field" style="margin-top:8px"><label>Labels</label><input class="input" value="EN ✓ AM ✓ OM ✓ HR draft"></div><button class="btn btn-primary btn-sm btn-block" style="margin-top:12px">Publish v3</button></div></div>`, "D04") });

  screen({ id: "D05", area: "D", title: "SLA policies", prio: "MVP", frame: "console",
    notes: ["Per category × priority: acknowledge / first response / resolution", "Business days on holiday calendar; pause states", "⚠ local targets to be confirmed (CPGRAMS benchmark: 21 days)"],
    render: () => CW(`${head("SLA policies", "Policy")}${tbl(["Policy", "Acknowledge", "First response", "Interim reply", "Resolution", "Pauses on"], [["STD-21", "immediate", "3 bd", "every 7 bd", "21 bd", "awaiting_citizen"], ["URGENT-5", "immediate", "1 bd", "every 2 bd", "5 bd", "—"], ["SENS-15", "immediate", "2 bd", "every 5 bd", "15 bd", "awaiting_citizen"], ["APPEAL-15", "immediate", "3 bd", "—", "15 bd", "—"]])}<p class="xs muted">bd = business days, Ethiopian holiday calendar (D07).</p>`, "D05") });

  screen({ id: "D06", area: "D", title: "Escalation ladders", prio: "MVP", frame: "console",
    notes: ["Officer → supervisor → office head → President's Office", "Triggers: % of SLA used, breach, no interim reply"],
    render: () => CW(`${head("Escalation ladders", "Ladder")}<div class="card"><h3>Default ladder</h3><div class="flow">${[["Officer", "0%"], ["Supervisor", "at 75% of SLA"], ["Office head", "on breach"], ["President's Office", "breach + 5 bd"]].map(([n, w], i) => `<span class="node">${n}<br><span class="xs muted">${w}</span></span>${i < 3 ? '<span class="arrow">→</span>' : ""}`).join("")}</div>
      <p class="small" style="margin-top:12px">Notifications: in-app + email to staff; citizen gets a content-free "update" notice with an interim reply.</p></div>`, "D06") });

  screen({ id: "D07", area: "D", title: "Holiday calendar (Ethiopian)", prio: "MVP", frame: "console",
    notes: ["Fixed & movable holidays (Fasika, Eid etc. set yearly)", "Drives business-day SLA maths"],
    render: () => CW(`${head("Holiday calendar 2019 EC", "Holiday")}${tbl(["Date (EC)", "Gregorian", "Holiday", "Type"], [["መስከረም 1", "11 Sep 2026", "Enkutatash (New Year)", "fixed"], ["መስከረም 17", "27 Sep 2026", "Meskel", "fixed"], ["ታኅሣሥ 29", "7 Jan 2027", "Genna", "fixed"], ["(set yearly)", "—", "Eid al-Fitr", "movable"], ["(set yearly)", "—", "Fasika", "movable"]])}`, "D07") });

  screen({ id: "D08", area: "D", title: "Template library (SMS, email, letters)", prio: "MVP", frame: "console",
    notes: ["Per language; variables picker; preview", "Linter blocks case details in notification templates"],
    render: () => CW(`${head("Templates", "Template")}<div class="grid g2"><div class="card"><div class="field"><label>Template</label><select class="input"><option>notify.case_updated · SMS</option></select></div><div class="tabs" style="margin-top:8px"><button>EN</button><button aria-selected="true">AM</button><button>OM</button><button>HR</button></div><textarea class="input" style="margin-top:8px" rows="3">የቅሬታዎ ሁኔታ ተቀይሯል። ለማየት ወደ መተግበሪያው ወይም ድረ-ገጹ ይግቡ።</textarea><div class="alert a-success" style="margin-top:8px">${icon("check")}<div class="xs">Privacy lint passed: no {case.*} content variables in a notification.</div></div></div>
      <div class="card flat"><h3>Variables</h3><p class="mono xs">{receipt.suffix} {portal.url} {date.ec}</p><p class="xs muted">Blocked in notifications: {case.body} {case.category} {office.name}</p></div></div>`, "D08") });

  screen({ id: "D09", area: "D", title: "Referral directory", prio: "MVP", frame: "console",
    notes: ["Out-of-scope destinations shown in pre-triage and redirect", "Translated, with contact & hours"],
    render: () => CW(`${head("Referral directory", "Destination")}${tbl(["Destination", "When to refer", "Contact", "Langs"], [["Regional courts", "Matters before a court", "TBC", "4/4"], ["Police (emergency)", "Crime, danger", "991 (confirm)", "4/4"], ["Ethics & anti-corruption commission", "Corruption, bribery", "TBC", "3/4"], ["Ethiopian Institution of the Ombudsman", "Federal bodies", "TBC", "3/4"]])}`, "D09") });

  screen({ id: "D10", area: "D", title: "Retention policies", prio: "v1.1", frame: "console",
    notes: ["Per case type; legal hold overrides", "Secure deletion + certificate", "⚠ periods need legal confirmation"],
    render: () => CW(`${head("Retention", "Policy")}${tbl(["Case type", "Keep after closure", "Then", "Legal hold"], [["Standard grievance", "5 years (TBC)", "Delete + certificate", "allowed"], ["Rejected / spam", "1 year (TBC)", "Delete", "allowed"], ["Audit log", "10 years (TBC)", "Archive", "n/a"]])}`, "D10") });

  screen({ id: "D11", area: "D", title: "Users, roles & ABAC rules", prio: "MVP", frame: "console",
    notes: ["Roles + attributes (office, woreda, category, sensitivity)", "MFA status; sessions; last login", "Officials named in cases auto-excluded regardless of role"],
    render: () => CW(`${head("Users & roles", "User")}${tbl(["User", "Role", "Scope (ABAC)", "MFA", "Status"], [["M. Yusuf", "case_handler", "office=Land · woreda=Amir-Nur", '<span class="badge b-green">passkey</span>', "active"], ["A. Ibrahim", "supervisor", "office=Land", '<span class="badge b-green">TOTP</span>', "active"], ["F. Abdi", "dpo", "all · sealed=approve-only", '<span class="badge b-green">passkey</span>', "active"], ["Auditor #2", "auditor", "read audit · no case bodies", '<span class="badge b-green">passkey</span>', "active"], ["Kebele 04 desk", "intake_officer", "assisted filing only", '<span class="badge b-gold">TOTP pending</span>', "invited"]])}
      <div class="card" style="margin-top:12px"><h3>Rule example</h3><p class="mono xs">allow case.read if user.office in case.routed_offices and case.sensitivity &lt;= user.clearance and user.id not in case.excluded_users</p></div>`, "D11") });

  screen({ id: "D12", area: "D", title: "Joiner / mover / leaver", prio: "v1.1", frame: "console",
    notes: ["Movers lose old scope immediately; open cases reassigned", "Leavers: sessions revoked, keys rotated if needed"],
    render: () => CW(`${head("Joiners, movers & leavers")}${tbl(["Person", "Change", "Effective", "Open cases", "Status"], [["Official D", "Mover: Land → Health", date("2026-12-01T00:00:00Z"), "7 → reassign", '<span class="badge b-gold">pending</span>'], ["Official E", "Leaver", date("2026-11-30T00:00:00Z"), "0", '<span class="badge b-green">sessions revoked</span>']])}`, "D12") });

  screen({ id: "D13", area: "D", title: "Feature flags & kill switches", prio: "MVP", frame: "console",
    notes: ["Somali language, voice notes, Telegram, Fayda, public stats", "Per-capability AI kill switches", "USSD intentionally absent (out of scope)"],
    render: () => CW(`${head("Feature flags")}<div class="card">${[["Somali language (Soomaali)", false, "Later"], ["Voice-note submission + ASR", false, "v1.1"], ["Telegram channel", true, "v1.1"], ["Fayda eSignet verification", false, "v1.1"], ["Public transparency page", true, "v1.1"], ["AI · classification", true, "MVP"], ["AI · draft replies", false, "v1.1"], ["AI · summarisation", true, "v1.1"], ["Tor onion service", false, "Later"]].map(([k, on, p]) => `<div class="row between" style="padding:10px 0;border-bottom:1px solid var(--line)"><span>${k} ${prio(p)}</span><span class="toggle ${on ? "on" : ""}" role="switch" aria-checked="${on}" aria-label="${k}"></span></div>`).join("")}</div>`, "D13") });

  screen({ id: "D14", area: "D", title: "Translation editor & missing-key report", prio: "MVP", frame: "console",
    notes: ["Live missing-key report computed from this prototype's dictionaries", "JSON / XLIFF export-import for manual Harari translation", "Draft → reviewed → approved workflow"],
    render: () => { const rep = missingReport(); return CW(`${head("Translations")}<div class="row"><button class="btn btn-secondary btn-sm">${icon("download")} Export XLIFF</button><button class="btn btn-secondary btn-sm">${icon("upload")} Import XLIFF / JSON</button></div>
      <div class="grid g4" style="margin-top:12px">${rep.map((r) => { const L = LANGS.find((l) => l.code === r.code); const pct = Math.round((r.done / r.total) * 100); return `<div class="stat"><div class="l">${L.native}${L.draft ? " · draft" : ""}</div><div class="v">${pct}%</div><div class="progress" style="margin-top:6px"><i style="width:${pct}%"></i></div><div class="d muted">${r.done}/${r.total} keys</div></div>`; }).join("")}</div>
      <div class="card" style="margin-top:12px"><h3>Missing keys (citizen & app)</h3>${tbl(["Lang", "Missing keys"], rep.filter((r) => r.miss.length).map((r) => [r.code, `<span class="mono xs">${r.miss.slice(0, 12).join(", ")}${r.miss.length > 12 ? ` … +${r.miss.length - 12}` : ""}</span>`]).concat(rep.every((r) => !r.miss.length) ? [["—", "None"]] : []))}
      <p class="xs muted">Harari and Afaan Oromoo strings in this prototype are drafts and must be validated by the client's native translators.</p></div>`, "D14"); } });

  screen({ id: "D15", area: "D", title: "AI governance", prio: "v1.1", frame: "console",
    notes: ["Acceptance rate per capability & language (bias check)", "Evaluation datasets, model versions, kill switches", "All models self-hosted in-country"],
    render: () => CW(`${head("AI governance")}<div class="grid g4"><div class="stat"><div class="l">Classification accepted</div><div class="v">87%</div></div><div class="stat"><div class="l">Route accepted</div><div class="v">81%</div></div><div class="stat"><div class="l">Draft replies used</div><div class="v">42%</div></div><div class="stat"><div class="l">Spam precision</div><div class="v">0.93</div></div></div>
      <div class="card" style="margin-top:12px"><h3>Acceptance by language (bias check)</h3>${[["አማርኛ", 89], ["Afaan Oromoo", 84], ["ሐረሪ", 58], ["English", 92]].map(([k, v]) => `<div class="hbar"><span>${k}</span><span class="track"><i style="width:${v}%;background:${v < 70 ? "var(--red-700)" : "var(--teal-500)"}"></i></span><b>${v}%</b></div>`).join("")}<p class="xs muted">Harari below threshold → fallback: human-only classification + translation via Amharic pivot.</p></div>`, "D15") });

  screen({ id: "D16", area: "D", title: "Channel settings (SMS, Telegram, email)", prio: "MVP", frame: "console",
    notes: ["SMS gateway (Ethio telecom + Safaricom), short code", "Telegram bot webhook; privacy notice", "USSD: out of scope — not offered"],
    render: () => CW(`${head("Channels")}<div class="grid g3">
      <div class="card"><h3>${icon("sms")} SMS</h3><dl class="kv"><dt>Gateway</dt><dd>In-country aggregator (TBD)</dd><dt>Short code</dt><dd>TBD</dd><dt>Networks</dt><dd>Ethio telecom · Safaricom</dd><dt>Status</dt><dd><span class="badge b-gold">sandbox</span></dd></dl></div>
      <div class="card"><h3>${icon("tg")} Telegram</h3><dl class="kv"><dt>Bot</dt><dd>@HarariGMS_bot (placeholder)</dd><dt>Webhook</dt><dd><span class="badge b-green">healthy</span></dd><dt>Privacy</dt><dd>No case content in chat history after submit</dd></dl></div>
      <div class="card"><h3>${icon("msg")} Email</h3><dl class="kv"><dt>Outbound</dt><dd>In-country SMTP relay</dd><dt>Inbound</dt><dd>${prio("Later")}</dd></dl></div></div>
      <p class="xs muted" style="margin-top:8px">USSD is out of scope for this programme.</p>`, "D16") });

  screen({ id: "D17", area: "D", title: "Audit integrity", prio: "MVP", frame: "console",
    notes: ["Hash-chain verification job; off-box anchored copies", "Alerts on gap or mismatch"],
    render: () => CW(`${head("Audit integrity")}<div class="grid g3"><div class="stat"><div class="l">Chain status</div><div class="v" style="color:var(--green-700)">Valid</div></div><div class="stat"><div class="l">Last verification</div><div class="v" style="font-size:1.1rem">${date("2026-11-26T03:00:00Z", true)}</div></div><div class="stat"><div class="l">Off-box anchor</div><div class="v" style="font-size:1.1rem">in sync · 2 sites</div></div></div>`, "D17") });

  screen({ id: "D18", area: "D", title: "System health", prio: "MVP", frame: "console",
    notes: ["Queues, scanner, storage, backups (RPO ≤ 15 min), uptime", "Every outbound network call listed (data-residency check)"],
    render: () => CW(`${head("System health")}<div class="grid g4">${[["API p95", "182 ms", "b-green"], ["Job queue", "3 waiting", "b-green"], ["Malware scanner", "signatures today", "b-green"], ["Last backup", "11 min ago", "b-green"], ["Storage", "41% used", "b-green"], ["SMS gateway", "sandbox", "b-gold"], ["AI inference", "GPU node 1/1", "b-green"], ["Uptime (30 d)", "99.7%", "b-green"]].map(([k, v, b]) => `<div class="stat"><div class="l">${k}</div><div class="v" style="font-size:1.2rem">${v}</div><span class="badge ${b}">ok</span></div>`).join("")}</div>
      <div class="card" style="margin-top:12px"><h3>Outbound connections (all in-country)</h3>${tbl(["Destination", "Purpose", "Data"], [["SMS aggregator (ET)", "notifications", "phone + content-free text"], ["Fayda eSignet (ET)", "identity", "OIDC claims"], ["Telegram API", "bot channel", "⚠ leaves Ethiopia — ADR + client approval required"]])}</div>`, "D18") });
})(window);
