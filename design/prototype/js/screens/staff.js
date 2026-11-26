/* Area C — Staff case-management console. Synthetic data only. Console copy shown in English for review;
   every label is a translation key in the build (see docs/13-ux-design/README.md). */
(function (g) {
  const { icon, screen, date } = g.GMS;
  const { consoleWrap: CW, sla, prio } = g.UI;
  const d = (iso, tm) => date(iso, tm);

  const CASE = { id: "GMS-2019-000418", cat: "Delay of service", office: "Land Administration Bureau · Amir-Nur woreda" };
  function caseHead() {
    return `<div class="case-head"><div class="row between">
      <div><div class="row"><b class="mono">${CASE.id}</b><span class="badge b-gold">investigation</span><span class="badge b-sky">public: Investigation launched</span><span class="badge b-grey">${icon("eyeoff")} Anonymous</span><span class="badge b-teal">web · am</span></div>
      <h2 style="margin:6px 0 0">${CASE.cat} — title-deed application pending 73 days</h2><span class="small muted">${CASE.office}</span></div>
      <div class="row">${sla("Acknowledge", "Met · 0 d", "ok")}${sla("First response", "Met · 1 d", "ok")}${sla("Resolution", "4 bd left", "warn")}</div></div>
      <div class="row" style="margin-top:10px"><button class="btn btn-primary btn-sm" data-go="C09">Propose resolution</button><button class="btn btn-secondary btn-sm" data-go="C07">Transfer / escalate</button><button class="btn btn-secondary btn-sm" data-go="C08">Merge · link</button><button class="btn btn-secondary btn-sm">Request info from citizen</button><button class="btn btn-ghost btn-sm" data-go="C11">Declare conflict</button><span class="spacer"></span><span class="badge b-violet">${icon("flag")} Named official excluded: 1</span></div></div>`;
  }
  const TABS = [["C05", "Overview"], ["C05b", "Public messages"], ["C05c", "Internal notes"], ["C05d", "Evidence"], ["C05e", "Tasks & hearings"], ["C05f", "Related"], ["C05g", "Audit trail"]];
  const tabs = (on) => `<div class="tabs" role="tablist" style="background:var(--surface);padding:0 12px">${TABS.map(([id, l]) => `<a href="#" role="tab" data-go="${id}" aria-selected="${on === id}">${l}</a>`).join("")}</div>`;
  const aiPanel = () => `<div class="ai"><span class="tag">${icon("sparkles")} AI suggestions · human decides</span>
    <div class="stack" style="margin-top:8px">
      <div><b class="small">Category</b><div class="row between small"><span>Delay of service › Land title</span><span><span class="conf"><i style="width:91%"></i></span> 0.91</span></div><div class="row"><button class="btn btn-sm btn-secondary">Accept</button><button class="btn btn-sm btn-ghost">Reject</button></div></div>
      <div><b class="small">Route</b><div class="small">Land Administration Bureau → Amir-Nur desk</div><span class="xs muted">Rule R-12 matched · AI agrees</span></div>
      <div><b class="small">Risk flags</b><div class="row"><span class="badge b-grey">retaliation: low</span><span class="badge b-grey">life threat: none</span></div></div>
      <div><b class="small">Possible duplicates</b><div class="small"><a href="#" data-go="C05f">GMS-2019-000402</a> · similarity 0.78</div></div>
      <div><b class="small">Summary (from Amharic)</b><p class="small" style="margin:0">Citizen applied for title deed on 14 Sep; told repeatedly to return; no written reason given.</p><a class="xs" href="#">Show original ↔ translation</a></div>
      <div><b class="small">Draft reply</b><p class="small" style="margin:0;font-style:italic">"Thank you. We have asked the Land Bureau to give a written status within 5 working days…"</p><div class="row"><button class="btn btn-sm btn-secondary">Use draft</button><button class="btn btn-sm btn-ghost">Discard</button></div><span class="xs muted">Grounded on: Land service charter §4 (synthetic)</span></div>
    </div><p class="xs muted" style="margin:10px 0 0">Every suggestion and your decision is logged. Model: self-hosted, in-country.</p></div>`;
  const ws = (on, main) => CW(`<div class="card" style="padding:0;overflow:hidden">${caseHead()}${tabs(on)}<div style="padding:16px" class="ws"><div>${main}</div>${aiPanel()}</div></div>`, { on: "C05" });

  screen({ id: "C01", area: "C", title: "Staff sign-in + MFA", prio: "MVP", frame: "console",
    notes: ["OIDC/session, MFA mandatory (TOTP or passkey/WebAuthn)", "Device trust + session list", "No SMS-only MFA for staff"],
    render: () => `<div style="min-height:640px;display:grid;place-items:center;background:linear-gradient(160deg,var(--teal-700),var(--teal-900));padding:24px">
      <div class="card" style="max-width:420px;width:100%"><div style="text-align:center"><img src="${g.UI.EMB}" width="88" alt=""><h2 style="letter-spacing:.15em;color:var(--primary);margin-top:8px">HARARI GMS</h2><p class="small muted">Staff console · authorised personnel only</p></div>
      <div class="field"><label>Work email or staff ID</label><input class="input" value="m.yusuf@land.harari.gov.et (synthetic)"></div>
      <button class="btn btn-primary btn-block" style="margin-top:12px">${icon("key")} Continue with passkey</button>
      <hr class="sep"><div class="field"><label>Or authenticator code</label><input class="input mono" value="•••  •••"></div>
      <button class="btn btn-secondary btn-block" style="margin-top:8px" data-go="C02">Verify</button>
      <p class="xs muted" style="margin-top:12px">All access is logged in a tamper-evident audit trail.</p></div></div>` });

  screen({ id: "C01b", area: "C", title: "Step-up authentication dialog", prio: "MVP", frame: "console",
    notes: ["Required for unseal, export, delete, bulk actions", "Re-auth within last 5 min"],
    render: () => CW(`<div class="overlay" style="min-height:520px;border-radius:12px"><div class="dialog"><h2>${icon("shield")} Confirm it's you</h2><p class="small">Exporting case evidence is a sensitive action. Use your passkey to continue.</p><dl class="kv"><dt>Action</dt><dd>Export evidence bundle (2 files)</dd><dt>Case</dt><dd class="mono">${CASE.id}</dd></dl><div class="row between" style="margin-top:16px"><button class="btn btn-ghost">Cancel</button><button class="btn btn-primary">${icon("key")} Use passkey</button></div></div></div>`, { on: "C05" }) });

  screen({ id: "C02", area: "C", title: "My work dashboard", prio: "MVP", frame: "console",
    notes: ["Personal SLA view; what needs action today", "Interim-reply reminders"],
    render: () => CW(`<h1>Good morning, Meron</h1>
      <div class="grid g4"><div class="stat"><div class="l">Assigned to me</div><div class="v">23</div></div><div class="stat"><div class="l">Due ≤ 2 business days</div><div class="v" style="color:var(--gold-800)">5</div></div><div class="stat"><div class="l">SLA breached</div><div class="v" style="color:var(--red-700)">1</div></div><div class="stat"><div class="l">Awaiting citizen</div><div class="v">4</div></div></div>
      <div class="grid g2" style="margin-top:16px"><div class="card"><h3>Needs action today</h3><div class="table-wrap"><table class="t"><thead><tr><th>Case</th><th>Category</th><th>Due</th></tr></thead><tbody>
        <tr><td><a href="#" data-go="C05" class="mono">…000418</a></td><td>Delay of service</td><td><span class="badge b-gold">4 bd</span></td></tr>
        <tr><td class="mono">…000391</td><td>Refusal to act</td><td><span class="badge b-red">breached 1 d</span></td></tr>
        <tr><td class="mono">…000430</td><td>Misconduct</td><td><span class="badge b-gold">interim reply due</span></td></tr></tbody></table></div></div>
      <div class="card"><h3>Recent activity</h3><ul class="timeline"><li><span class="muted">${d("2026-11-26T07:50:00Z", true)}</span><span>Citizen replied on …000418</span></li><li><span class="muted">${d("2026-11-25T13:10:00Z", true)}</span><span>Supervisor approved resolution …000377</span></li><li><span class="muted">${d("2026-11-25T09:00:00Z", true)}</span><span>Escalation: …000391 → office head</span></li></ul></div></div>`, { on: "C02" }) });

  screen({ id: "C03", area: "C", title: "Queues & inbox", prio: "MVP", frame: "console",
    notes: ["Queues: triage, assigned, SLA at risk, escalated, appeals, senior-official (independent)", "ABAC filters what each user can see", "Bulk actions with step-up"],
    render: () => CW(`<div class="row between"><h1>Queues</h1><button class="btn btn-secondary btn-sm">${icon("filter")} Filters</button></div>
      <div class="tabs"><button aria-selected="true">Triage <span class="badge b-gold">14</span></button><button>Assigned to my unit <span class="badge b-grey">61</span></button><button>SLA at risk <span class="badge b-red">7</span></button><button>Escalated <span class="badge b-grey">3</span></button><button>Appeals <span class="badge b-violet">2</span></button><button>Senior-official (independent) <span class="badge b-grey">1</span></button></div>
      <div class="table-wrap" style="margin-top:12px"><table class="t"><thead><tr><th><input type="checkbox" aria-label="select all"></th><th>Case</th><th>Received</th><th>Category (AI)</th><th>Woreda</th><th>Channel</th><th>Lang</th><th>Flags</th><th>SLA</th></tr></thead><tbody>
      ${[["…000441", "2026-11-26T06:12:00Z", "Refusal to act (0.84)", "Jin'Eala", "sms", "om", '<span class="badge b-red">urgent</span>', "b-green|ack 2 h"],
        ["…000440", "2026-11-26T05:40:00Z", "Misconduct (0.72)", "Hakim", "web", "am", '<span class="badge b-violet">senior official?</span>', "b-green|ack 3 h"],
        ["…000439", "2026-11-25T19:02:00Z", "Water supply (0.93)", "Sofi", "telegram", "hr", "", "b-gold|ack 1 h"],
        ["…000438", "2026-11-25T15:20:00Z", "Possible spam (0.88)", "—", "web", "en", '<span class="badge b-grey">spam review</span>', "b-green|ack 5 h"],
        ["…000437", "2026-11-25T11:00:00Z", "Land (0.90)", "Amir-Nur", "walk-in", "am", '<span class="badge b-teal">assisted</span>', "b-red|overdue"]].map((r) => { const [b, s] = r[7].split("|"); return `<tr><td><input type="checkbox" aria-label="select"></td><td><a href="#" data-go="C06" class="mono">${r[0]}</a></td><td>${d(r[1], true)}</td><td>${r[2]}</td><td>${r[3]}</td><td>${r[4]}</td><td>${r[5]}</td><td>${r[6]}</td><td><span class="badge ${b}">${s}</span></td></tr>`; }).join("")}
      </tbody></table></div><p class="xs muted">Spam/abuse is only ever moved to a reviewable queue — never auto-deleted.</p>`, { on: "C03" }) });

  screen({ id: "C04", area: "C", title: "Search", prio: "MVP", frame: "console",
    notes: ["Permission-filtered search index (excludes cases where user is named/conflicted)", "Sealed fields never indexed"],
    render: () => CW(`<h1>Search</h1><div class="row"><input class="input" style="flex:1" value="title deed Amir-Nur"><button class="btn btn-primary">${icon("search")} Search</button></div>
      <div class="row" style="margin-top:8px"><span class="badge b-teal">status: open</span><span class="badge b-teal">office: Land</span><span class="badge b-teal">last 90 days</span></div>
      <div class="stack" style="margin-top:12px">${["000418", "000402", "000355"].map((n, i) => `<a class="card link" href="#" data-go="C05"><div class="row between"><b class="mono">GMS-2019-${n}</b><span class="badge ${i ? "b-green" : "b-gold"}">${i ? "resolved" : "investigation"}</span></div><p class="small muted" style="margin:4px 0 0">…applied for <mark>title deed</mark> in <mark>Amir-Nur</mark>, repeatedly told to return…</p></a>`).join("")}</div>
      <p class="xs muted">3 results · 2 hidden by your access scope</p>`, { on: "C04" }) });

  screen({ id: "C05", area: "C", title: "Case workspace — overview + AI panel", prio: "MVP", frame: "console",
    notes: ["Internal state vs public stage shown side by side", "SLA clocks (business days, holiday-aware)", "AI suggestions with accept/reject (logged)", "Named official auto-excluded"],
    render: () => ws("C05", `<div class="grid g2"><div class="card flat"><h3>Details</h3><dl class="kv"><dt>Received</dt><dd>${d("2026-11-26T08:14:00Z", true)}</dd><dt>Channel</dt><dd>Web (PWA) · Amharic</dd><dt>Identity</dt><dd>Anonymous — receipt-only</dd><dt>Office</dt><dd>Land Administration Bureau</dd><dt>Location</dt><dd>Amir-Nur · Kebele 04</dd><dt>Official named</dt><dd>"Unknown — clerk at title desk"</dd><dt>Sensitivity</dt><dd><span class="badge b-gold">Internal</span></dd></dl></div>
      <div class="card flat"><h3>Complaint</h3><p class="small">ሰላም። ለይዞታ ማረጋገጫ ካርታ ከመስከረም 4 ጀምሮ አመልክቻለሁ... <a href="#">(original, Amharic)</a></p><p class="small muted"><i>Machine translation:</i> Hello. I applied for a land holding certificate on 14 September and have been told to come back again and again…</p></div></div>
      <h3 style="margin-top:16px">State machine</h3><div class="flow">${["submitted", "registered", "triage", "assigned", "under_review", "investigation", "proposed_resolution", "resolved", "closed"].map((s, i) => `<span class="node" style="${i === 5 ? "background:var(--gold-500);border-color:var(--gold-500);color:#2B1D00" : i < 5 ? "" : "border-style:dashed;background:var(--surface);color:var(--ink-2)"}">${s}</span>${i < 8 ? '<span class="arrow">→</span>' : ""}`).join("")}</div>`) });

  screen({ id: "C05b", area: "C", title: "Case — public messages", prio: "MVP", frame: "console",
    notes: ["Visibly 'PUBLIC' — goes to citizen", "Template picker per language; AI draft optional", "Attachment through evidence pipeline"],
    render: () => ws("C05b", `<div class="alert a-info">${icon("eye")}<div class="small"><b>Public thread.</b> Everything here is visible to the citizen.</div></div>
      <div class="chat" style="margin-top:12px"><div class="bubble me">Please tell us the date you first applied and any reference number. <span class="meta">You · ${d("2026-12-01T11:30:00Z", true)}</span></div><div class="bubble them">I applied on 14 September. The reference is on my receipt (attached). <span class="meta">Citizen · ${d("2026-12-01T14:02:00Z", true)}</span></div></div>
      <div class="field" style="margin-top:12px"><label>Reply to citizen (Amharic)</label><textarea class="input" rows="3"></textarea></div><div class="row between" style="margin-top:8px"><div class="row"><button class="btn btn-ghost btn-sm">${icon("list")} Template</button><button class="btn btn-ghost btn-sm">${icon("sparkles")} AI draft</button><button class="btn btn-ghost btn-sm">${icon("clip")} Attach</button></div><button class="btn btn-primary btn-sm">${icon("send")} Send to citizen</button></div>`) });

  screen({ id: "C05c", area: "C", title: "Case — internal notes", prio: "MVP", frame: "console",
    notes: ["Separate entity from public messages (fixes brief's mixed 'investigator notes')", "Distinct yellow 'INTERNAL' styling; never leaves staff API"],
    render: () => ws("C05c", `<div class="note-internal"><b class="xs" style="letter-spacing:.1em">INTERNAL — NEVER SHOWN TO CITIZEN</b>
      <div class="stack" style="margin-top:8px"><div><b class="small">M. Yusuf</b> <span class="xs muted">${d("2026-11-27T10:00:00Z", true)}</span><p class="small" style="margin:0">Called title desk supervisor; file is waiting for survey sign-off since Oct.</p></div>
      <div><b class="small">A. Ibrahim (supervisor)</b> <span class="xs muted">${d("2026-11-28T08:30:00Z", true)}</span><p class="small" style="margin:0">Same pattern as …000402 — consider root-cause tag "survey backlog".</p></div></div></div>
      <div class="field" style="margin-top:12px"><label>Add internal note</label><textarea class="input" rows="3" style="background:var(--internal)"></textarea></div><button class="btn btn-secondary btn-sm" style="margin-top:8px">Save internal note</button>`) });

  screen({ id: "C05d", area: "C", title: "Case — evidence & chain of custody", prio: "MVP", frame: "console",
    notes: ["SHA-256 at upload, scan result, CDR status", "Every view/download logged (chain of custody)", "Download requires reason; export requires step-up"],
    render: () => ws("C05d", `<div class="table-wrap"><table class="t"><thead><tr><th>File</th><th>SHA-256</th><th>Scan</th><th>Metadata</th><th></th></tr></thead><tbody>
      <tr><td>${icon("file")} application-receipt.pdf<br><span class="xs muted">1.2 MB · citizen · ${d("2026-11-26T08:13:00Z", true)}</span></td><td class="mono xs">9f2c…a71e</td><td><span class="badge b-green">clean</span></td><td><span class="badge b-teal">stripped + re-rendered</span></td><td><button class="btn btn-sm btn-secondary">${icon("eye")} View</button></td></tr>
      <tr><td>${icon("file")} office-notice.jpg<br><span class="xs muted">0.8 MB · citizen</span></td><td class="mono xs">41b0…0c9d</td><td><span class="badge b-green">clean</span></td><td><span class="badge b-teal">EXIF removed (GPS)</span></td><td><button class="btn btn-sm btn-secondary">${icon("eye")} View</button></td></tr></tbody></table></div>
      <h3 style="margin-top:16px">Chain of custody</h3><ul class="timeline card flat"><li><span class="muted">${d("2026-11-26T08:13:00Z", true)}</span><span>Uploaded → quarantine → ClamAV clean → stripped → stored (hash recorded)</span></li><li><span class="muted">${d("2026-11-27T09:55:00Z", true)}</span><span>Viewed by M. Yusuf (reason: initial review)</span></li><li><span class="muted">${d("2026-11-28T08:20:00Z", true)}</span><span>Viewed by A. Ibrahim (reason: supervision)</span></li></ul>
      <button class="btn btn-secondary btn-sm" data-go="C01b">${icon("download")} Export bundle (step-up)</button>`) });

  screen({ id: "C05e", area: "C", title: "Case — tasks, hearings & field visits", prio: "v1.1", frame: "console",
    notes: ["Sub-tasks with due dates", "Hearing scheduling (Ethiopian date)", "Field-visit record from staff mobile view"],
    render: () => ws("C05e", `<div class="table-wrap"><table class="t"><thead><tr><th>Task</th><th>Owner</th><th>Due</th><th>Status</th></tr></thead><tbody>
      <tr><td>Request written status from title desk</td><td>M. Yusuf</td><td>${d("2026-12-03T00:00:00Z")}</td><td><span class="badge b-green">done</span></td></tr>
      <tr><td>Field visit: survey office Amir-Nur</td><td>M. Yusuf</td><td>${d("2026-12-05T00:00:00Z")}</td><td><span class="badge b-gold">scheduled</span></td></tr>
      <tr><td>Hearing with office head</td><td>A. Ibrahim</td><td>${d("2026-12-09T00:00:00Z")}</td><td><span class="badge b-grey">open</span></td></tr></tbody></table></div>
      <button class="btn btn-secondary btn-sm" style="margin-top:12px">+ Add task</button> <button class="btn btn-secondary btn-sm" style="margin-top:12px">${icon("cal")} Schedule hearing</button>`) });

  screen({ id: "C05f", area: "C", title: "Case — related, duplicates & links", prio: "v1.1", frame: "console",
    notes: ["AI duplicate/cluster detection (human confirms)", "Link, merge into, or split"],
    render: () => ws("C05f", `<div class="table-wrap"><table class="t"><thead><tr><th>Case</th><th>Why related</th><th>Score</th><th></th></tr></thead><tbody>
      <tr><td class="mono">…000402</td><td>Same office, same service, 6 days apart</td><td>0.78</td><td><button class="btn btn-sm btn-secondary">Link</button> <button class="btn btn-sm btn-ghost" data-go="C08">Merge…</button></td></tr>
      <tr><td class="mono">…000355</td><td>Same cluster "survey backlog"</td><td>0.64</td><td><button class="btn btn-sm btn-secondary">Link</button></td></tr></tbody></table></div>`) });

  screen({ id: "C05g", area: "C", title: "Case — audit trail", prio: "MVP", frame: "console",
    notes: ["Every view, edit, state change, export", "Hash-chained entries (tamper-evident)"],
    render: () => ws("C05g", `<div class="table-wrap"><table class="t"><thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Hash</th></tr></thead><tbody>
      ${[["2026-11-26T08:14:00Z", "system", "case.created (channel=web)", "a91f…"], ["2026-11-26T08:14:01Z", "system", "case.registered · receipt issued", "03bc…"], ["2026-11-26T10:02:00Z", "intake.officer#7", "case.viewed", "77e0…"], ["2026-11-26T10:05:00Z", "intake.officer#7", "state triage→assigned · route R-12 (AI accepted)", "c4d2…"], ["2026-11-27T09:55:00Z", "M. Yusuf", "evidence.viewed file#1 (reason)", "5a19…"], ["2026-11-27T10:00:00Z", "M. Yusuf", "state under_review→investigation", "e810…"]].map((r) => `<tr><td>${d(r[0], true)}</td><td>${r[1]}</td><td>${r[2]}</td><td class="mono xs">${r[3]}</td></tr>`).join("")}</tbody></table></div>`) });

  screen({ id: "C06", area: "C", title: "Triage (route, categorise, redirect, reject)", prio: "MVP", frame: "console",
    notes: ["Rule engine (category × woreda × office) + AI suggestion; human confirms", "Reject requires reason + citizen-facing explanation; redirect uses referral directory", "Priority & sensitivity set here"],
    render: () => CW(`<div class="ws"><div class="card"><h2>Triage · <span class="mono">…000441</span></h2><p class="small">"The kebele office refused to stamp my ID renewal form for three weeks…" <span class="badge b-teal">sms · om</span></p>
      <div class="grid g2"><div class="field"><label>Category</label><select class="input"><option>Refusal to act › Civil registration</option></select></div><div class="field"><label>Route to</label><select class="input"><option>Jin'Eala woreda administration › Kebele 02 desk</option></select></div>
      <div class="field"><label>Priority</label><select class="input"><option>High (retaliation risk)</option></select></div><div class="field"><label>Sensitivity</label><select class="input"><option>Internal</option><option>Sealed</option></select></div></div>
      <div class="row" style="margin-top:16px"><button class="btn btn-primary">${icon("check")} Register & assign</button><button class="btn btn-secondary">${icon("link")} Redirect (referral)</button><button class="btn btn-ghost" style="color:var(--red-700)">Reject with reason</button><button class="btn btn-ghost">Mark spam (review)</button></div></div>${aiPanel()}</div>`, { on: "C03" }) });

  screen({ id: "C07", area: "C", title: "Transfer / escalate dialog", prio: "MVP", frame: "console",
    notes: ["Inter-office transfer with reason; case never dies (e-People pattern)", "Manual escalation up the ladder; auto-escalation on breach"],
    render: () => CW(`<div class="overlay" style="min-height:560px;border-radius:12px"><div class="dialog"><h2>Transfer or escalate</h2>
      <div class="seg" role="group"><button aria-pressed="true">Transfer to office</button><button aria-pressed="false">Escalate</button></div>
      <div class="field" style="margin-top:12px"><label>New office</label><select class="input"><option>Urban Development & Construction Bureau</option></select></div>
      <div class="field" style="margin-top:12px"><label>Reason (internal)</label><textarea class="input" rows="3">Survey sign-off sits with UD&C, not Land Bureau.</textarea></div>
      <div class="alert a-info" style="margin-top:12px">${icon("info")}<div class="small">SLA clock continues. Citizen sees: "Your case was passed to the responsible office."</div></div>
      <h4 style="margin-top:12px">Escalation ladder</h4><div class="flow"><span class="node">Officer</span><span class="arrow">→</span><span class="node">Supervisor</span><span class="arrow">→</span><span class="node">Office head</span><span class="arrow">→</span><span class="node">President's Office</span></div>
      <div class="row between" style="margin-top:16px"><button class="btn btn-ghost" data-go="C05">Cancel</button><button class="btn btn-primary" data-go="C05">Transfer</button></div></div></div>`, { on: "C05" }) });

  screen({ id: "C08", area: "C", title: "Merge / split / link", prio: "v1.1", frame: "console",
    notes: ["Merge keeps both receipts working; citizens notified", "Split for multi-issue complaints"],
    render: () => CW(`<h1>Merge cases</h1><div class="grid g2"><div class="card"><b class="mono">…000418</b> <span class="badge b-gold">primary</span><p class="small">Delay of service · Land · Amir-Nur</p></div><div class="card"><b class="mono">…000402</b><p class="small">Delay of service · Land · Amir-Nur</p></div></div>
      <div class="alert a-warn" style="margin-top:12px">${icon("merge")}<div class="small">Messages, evidence and timelines are combined. Both receipts keep working. Each citizen sees only their own messages.</div></div>
      <div class="row" style="margin-top:12px"><button class="btn btn-primary">${icon("merge")} Merge</button><button class="btn btn-secondary">Split case…</button><button class="btn btn-ghost">Link only</button></div>`, { on: "C05" }) });

  screen({ id: "C09", area: "C", title: "Resolution proposal + four-eyes approval", prio: "MVP", frame: "console",
    notes: ["Reason code + citizen-facing explanation required", "Supervisor approval before resolved", "Letter generated (E04)"],
    render: () => CW(`<div class="grid g2"><div class="card"><h2>Propose resolution</h2>
      <div class="field"><label>Outcome code</label><select class="input"><option>SUBSTANTIATED_ACTION_TAKEN</option></select></div>
      <div class="field" style="margin-top:12px"><label>Corrective action</label><textarea class="input" rows="3">Certificate issued on ${d("2026-12-08T00:00:00Z")}; desk procedure amended.</textarea></div>
      <div class="field" style="margin-top:12px"><label>Explanation to citizen (Amharic) ${icon("sparkles")}</label><textarea class="input" rows="4"></textarea></div>
      <div class="field" style="margin-top:12px"><label>Root-cause tag</label><select class="input"><option>Process backlog › survey sign-off</option></select></div>
      <button class="btn btn-primary" style="margin-top:12px">Send for approval</button></div>
      <div class="card" style="border-top:5px solid var(--gold-500)"><h2>Approval (supervisor view)</h2><p class="small">Proposed by M. Yusuf · ${d("2026-12-08T10:00:00Z", true)}</p><div class="alert a-info">${icon("users")}<div class="small">Four-eyes rule: the proposer cannot approve.</div></div>
      <div class="row" style="margin-top:12px"><button class="btn btn-primary">${icon("check")} Approve & resolve</button><button class="btn btn-secondary">Return with comments</button></div></div></div>`, { on: "C05" }) });

  screen({ id: "C10", area: "C", title: "Appeal review", prio: "MVP", frame: "console",
    notes: ["Appellate officer from outside original office", "Original decision + citizen reasons side by side", "Own SLA"],
    render: () => CW(`<div class="row"><h1>Appeal · <span class="mono">…000377</span></h1><span class="badge b-violet">appeal_review</span>${sla("Appeal SLA", "11 bd left", "ok")}</div>
      <div class="grid g2"><div class="card"><h3>Original decision</h3><p class="small">Water connection to be completed within 30 days.</p><span class="xs muted">Resolved ${d("2026-10-30T00:00:00Z")}</span></div><div class="card"><h3>Citizen's appeal</h3><p class="small"><b>Rating: Poor.</b> "It is now 45 days and nothing has happened."</p></div></div>
      <div class="field" style="margin-top:12px"><label>Appeal decision</label><select class="input"><option>Upheld — reopen and reassign</option><option>Dismissed — with explanation</option></select></div>
      <button class="btn btn-primary" style="margin-top:12px">Record decision</button>`, { on: "C03" }) });

  screen({ id: "C11", area: "C", title: "Conflict-of-interest declaration", prio: "MVP", frame: "console",
    notes: ["Staff self-declare; system auto-excludes named officials", "Senior-official cases → independent queue"],
    render: () => CW(`<div class="overlay" style="min-height:520px;border-radius:12px"><div class="dialog"><h2>Declare a conflict of interest</h2><p class="small">You will be removed from this case and it will be reassigned. Your declaration is recorded.</p>
      <div class="stack">${["I know the complainant or a named person", "I work in the office complained about", "Family or financial relationship", "Other"].map((x, i) => `<label class="choice ${i === 1 ? "selected" : ""}"><input type="radio" name="coi" ${i === 1 ? "checked" : ""}>${x}</label>`).join("")}</div>
      <div class="row between" style="margin-top:16px"><button class="btn btn-ghost" data-go="C05">Cancel</button><button class="btn btn-primary" data-go="C02">Declare & step aside</button></div></div></div>`, { on: "C05" }) });

  screen({ id: "C12", area: "C", title: "Identity unseal — break-glass (dual approval)", prio: "MVP", frame: "console",
    notes: ["Confidential mode only; anonymous has nothing to unseal", "Reason + legal basis + second approver (DPO) + step-up", "Time-boxed view; alert to auditors"],
    render: () => CW(`<div class="overlay" style="min-height:600px;border-radius:12px"><div class="dialog danger"><h2>${icon("alert")} Break-glass: unseal identity</h2>
      <div class="alert a-danger">${icon("eye")}<div class="small">This reveals a <b>confidential complainant's identity</b>. It requires a second approver, is time-limited to 30 minutes, and alerts the auditor.</div></div>
      <div class="field" style="margin-top:12px"><label>Legal basis</label><select class="input"><option>Required to protect complainant from imminent harm</option><option>Court order (attach)</option></select></div>
      <div class="field" style="margin-top:12px"><label>Justification</label><textarea class="input" rows="3"></textarea></div>
      <div class="field" style="margin-top:12px"><label>Second approver</label><select class="input"><option>Data Protection Officer — F. Abdi</option></select></div>
      <div class="row between" style="margin-top:16px"><button class="btn btn-ghost">Cancel</button><button class="btn btn-danger" data-go="C01b">Request unseal</button></div></div></div>`, { on: "C05" }) });

  screen({ id: "C14", area: "C", title: "Assisted / walk-in filing", prio: "MVP", frame: "console",
    notes: ["Kebele office staff file on behalf of citizen; 'filed on behalf of' recorded", "Scan paper form; print receipt slip", "Citizen sets PIN themselves on a keypad/handset"],
    render: () => CW(`<h1>Assisted filing</h1><div class="grid g2"><div class="card"><div class="field"><label>Channel</label><div class="seg"><button aria-pressed="true">Walk-in</button><button aria-pressed="false">Phone call</button><button aria-pressed="false">Paper form</button></div></div>
      <div class="field" style="margin-top:12px"><label>Citizen's language</label><select class="input"><option>ሐረሪ (Harari)</option></select></div>
      <div class="field" style="margin-top:12px"><label>Identity mode chosen by citizen</label><select class="input"><option>Anonymous</option></select></div>
      <div class="field" style="margin-top:12px"><label>Paper form scan</label><div class="dropzone" style="padding:16px">${icon("upload")} Upload scan (PDF/JPG)</div></div>
      <button class="btn btn-primary" style="margin-top:12px" data-go="E05">Continue to questions</button></div>
      <div class="card flat" style="background:var(--surface-2)"><h3>Safeguards</h3><ul class="small"><li>Recorded: filed by Kebele 04 desk, officer #31</li><li>Citizen enters their own PIN on the handset — staff never see it</li><li>Receipt slip printed; no copy kept by staff</li><li>Staff cannot later open this case unless assigned</li></ul></div></div>`, { on: "C14" }) });

  screen({ id: "C15", area: "C", title: "Letter generator (PDF)", prio: "MVP", frame: "console",
    notes: ["Template per language, letterhead, Ethiopian date, QR verification", "Ge'ez fonts embedded in PDF"],
    render: () => CW(`<div class="grid g2"><div class="card"><h2>Generate letter</h2><div class="field"><label>Template</label><select class="input"><option>Resolution notice</option></select></div><div class="field" style="margin-top:12px"><label>Language</label><select class="input"><option>አማርኛ</option><option>ሐረሪ</option><option>Afaan Oromoo</option><option>English</option></select></div><button class="btn btn-primary" style="margin-top:12px" data-go="E04">Preview PDF</button></div>
      <div class="card flat"><h3>Variables</h3><p class="mono xs">{case.public_id} {citizen.salutation} {decision.summary} {date.ec} {officer.title} {verify.qr}</p></div></div>`, { on: "C05" }) });

  screen({ id: "C16", area: "C", title: "Root causes & corrective actions", prio: "v1.1", frame: "console",
    notes: ["Tag systemic causes across cases (e-People improvement loop)", "Corrective action tracked to completion"],
    render: () => CW(`<h1>Root causes</h1><div class="table-wrap"><table class="t"><thead><tr><th>Root cause</th><th>Cases</th><th>Offices</th><th>Corrective action</th><th>Owner</th><th>Status</th></tr></thead><tbody>
      <tr><td>Survey sign-off backlog</td><td>27</td><td>Land, UD&C</td><td>Add 2 surveyors; weekly sign-off day</td><td>Land Bureau head</td><td><span class="badge b-gold">in progress</span></td></tr>
      <tr><td>No written reason for refusal</td><td>19</td><td>5 woredas</td><td>Mandatory refusal slip</td><td>Civil Service Bureau</td><td><span class="badge b-green">done</span></td></tr>
      <tr><td>Water billing errors</td><td>14</td><td>Water Authority</td><td>Meter re-reading</td><td>HHWSA</td><td><span class="badge b-grey">proposed</span></td></tr></tbody></table></div>`, { on: "C16" }) });

  screen({ id: "C17", area: "C", title: "Executive dashboard (President's Office)", prio: "MVP", frame: "console",
    notes: ["Volumes, backlog, ageing, SLA compliance by office/woreda/category", "Repeat-offender offices, satisfaction, appeal rate", "Kebele heat-map; small cells suppressed"],
    render: () => CW(`<div class="row between"><h1>Executive dashboard</h1><div class="seg"><button aria-pressed="false">30 d</button><button aria-pressed="true">Quarter</button><button aria-pressed="false">Year</button></div></div>
      <div class="grid g4"><div class="stat"><div class="l">Received</div><div class="v">412</div><div class="d up">▲ 9%</div></div><div class="stat"><div class="l">Open backlog</div><div class="v">96</div><div class="d down">▲ 12</div></div><div class="stat"><div class="l">SLA compliance</div><div class="v">78%</div><div class="d up">▲ 4 pts</div></div><div class="stat"><div class="l">Satisfaction</div><div class="v">3.6/5</div><div class="d">appeal rate 6%</div></div></div>
      <div class="grid g2" style="margin-top:16px"><div class="card"><h3>Monthly volume</h3><div class="bars">${[["Mes", 52], ["Tik", 61], ["Hid", 74], ["Tah", 58], ["Tir", 66], ["Yek", 81]].map(([m, v], i) => `<div><span>${v}</span><i class="${i === 5 ? "hi" : ""}" style="height:${v}%"></i>${m}</div>`).join("")}</div></div>
      <div class="card"><h3>SLA compliance by office</h3>${[["Land Admin.", 61], ["Water Auth.", 72], ["Municipality", 80], ["Health", 88], ["Education", 91]].map(([k, v]) => `<div class="hbar"><span>${k}</span><span class="track"><i style="width:${v}%;background:${v < 70 ? "var(--red-700)" : v < 85 ? "var(--gold-500)" : "var(--green-700)"}"></i></span><b>${v}%</b></div>`).join("")}</div></div>
      <div class="grid g2" style="margin-top:16px"><div class="card"><h3>Heat-map by woreda (cases / 1,000 residents)</h3><div class="heat">${[["Amir-Nur", 4.1], ["Abadir", 3.2], ["Shenkor", 2.7], ["Jin'Eala", 3.8], ["Aboker", 2.1], ["Hakim", 2.9], ["Sofi", 1.4], ["Erer", 1.1], ["Dire-Teyara", 0.9]].map(([w, v]) => `<div style="background:${v < 1.5 ? "#FBF4D8" : v < 2.5 ? "#F6D68C" : v < 3.5 ? "#EFA35F" : "#A61B28"};color:${v >= 3.5 ? "#fff" : "#1B2629"}"><b>${w}</b><br>${v}</div>`).join("")}</div><p class="xs muted">Woreda list to be confirmed with client. Kebele drill-down hides cells &lt; 5.</p></div>
      <div class="card"><h3>Repeat-issue offices</h3><div class="table-wrap"><table class="t"><thead><tr><th>Office</th><th>Repeat cause</th><th>Cases</th></tr></thead><tbody><tr><td>Land Admin. · Amir-Nur</td><td>Survey backlog</td><td>27</td></tr><tr><td>Kebele 02 · Jin'Eala</td><td>Refusal w/o reason</td><td>11</td></tr></tbody></table></div></div></div>`, { on: "C17", who: "Office of the President · read-only" }) });

  screen({ id: "C18", area: "C", title: "Office scorecards", prio: "v1.1", frame: "console",
    notes: ["Per office: volume, SLA, satisfaction, appeals overturned, corrective actions closed"],
    render: () => CW(`<h1>Office scorecards</h1><div class="grid g3">${[["Land Administration Bureau", "C", 61, 2.9], ["Water & Sewerage Authority", "B", 72, 3.4], ["Health Bureau", "A", 88, 4.1]].map(([o, gr, s, sat]) => `<div class="card"><div class="row between"><h3>${o}</h3><span class="badge ${gr === "A" ? "b-green" : gr === "B" ? "b-gold" : "b-red"}" style="font-size:1rem">${gr}</span></div><dl class="kv"><dt>SLA met</dt><dd>${s}%</dd><dt>Satisfaction</dt><dd>${sat}/5</dd><dt>Appeals overturned</dt><dd>${gr === "C" ? "4" : "1"}</dd><dt>Actions closed</dt><dd>${gr === "A" ? "6/6" : "3/5"}</dd></dl></div>`).join("")}</div>`, { on: "C18" }) });

  screen({ id: "C19", area: "C", title: "Scheduled reports", prio: "v1.1", frame: "console",
    notes: ["Monthly auto-report in PDF & DOCX in each language", "Distribution list; no personal data in reports"],
    render: () => CW(`<h1>Reports</h1><div class="table-wrap"><table class="t"><thead><tr><th>Report</th><th>Schedule</th><th>Languages</th><th>Format</th><th>Last run</th></tr></thead><tbody><tr><td>Monthly performance — President's Office</td><td>1st business day</td><td>am, hr, om, en</td><td>PDF, DOCX</td><td>${d("2026-11-10T06:00:00Z")}</td></tr><tr><td>Office scorecards</td><td>Monthly</td><td>am</td><td>PDF</td><td>${d("2026-11-10T06:00:00Z")}</td></tr></tbody></table></div><button class="btn btn-primary" style="margin-top:12px">+ New schedule</button>`, { on: "C19" }) });

  screen({ id: "C20", area: "C", title: "Audit log (auditor)", prio: "MVP", frame: "console",
    notes: ["Query by actor/case/action/time; export (step-up)", "Chain verification status shown"],
    render: () => CW(`<div class="row between"><h1>Audit log</h1><span class="badge b-green">${icon("check")} Chain verified · 1,284,113 entries · off-box copy in sync</span></div>
      <div class="row"><input class="input" style="flex:1" placeholder="actor, case, action…"><select class="input" style="width:auto"><option>All actions</option><option>identity.unseal</option><option>evidence.download</option></select><button class="btn btn-secondary">${icon("download")} Export</button></div>
      <div class="table-wrap" style="margin-top:12px"><table class="t"><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Object</th><th>Prev hash</th></tr></thead><tbody>
      ${[["identity.unseal.requested", "Officer #12"], ["identity.unseal.approved", "DPO"], ["evidence.download", "M. Yusuf"], ["case.export", "Auditor #2"]].map(([a, u], i) => `<tr><td>${d(`2026-11-2${i + 2}T10:0${i}:00Z`, true)}</td><td>${u}</td><td>${a.includes("unseal") ? `<span class="badge b-red">${a}</span>` : a}</td><td class="mono">…00039${i}</td><td class="mono xs">${["e1a0", "77b3", "c019", "4ff2"][i]}…</td></tr>`).join("")}</tbody></table></div>`, { on: "C20", who: "Independent auditor" }) });

  screen({ id: "C21", area: "C", title: "Data protection (DPO)", prio: "v1.1", frame: "console",
    notes: ["Data-subject requests queue (PDPP)", "Legal holds, retention runs, deletion certificates", "Breach register"],
    render: () => CW(`<h1>Data protection</h1><div class="tabs"><button aria-selected="true">Subject requests <span class="badge b-gold">2</span></button><button>Legal holds</button><button>Retention & deletion</button><button>Breach register</button></div>
      <div class="table-wrap" style="margin-top:12px"><table class="t"><thead><tr><th>Request</th><th>Type</th><th>Received</th><th>Due</th><th></th></tr></thead><tbody><tr><td class="mono">DSR-0012</td><td>Access</td><td>${d("2026-11-20T00:00:00Z")}</td><td><span class="badge b-gold">8 d</span></td><td><button class="btn btn-sm btn-secondary">Open</button></td></tr><tr><td class="mono">DSR-0013</td><td>Erasure</td><td>${d("2026-11-24T00:00:00Z")}</td><td><span class="badge b-grey">legal hold applies</span></td><td><button class="btn btn-sm btn-secondary">Open</button></td></tr></tbody></table></div>
      <div class="card" style="margin-top:16px"><h3>Last deletion run</h3><p class="small">${d("2026-11-01T02:00:00Z")} · 212 cases past retention · 209 deleted · 3 on legal hold · <a href="#">certificate DEL-2019-11.pdf</a></p></div>`, { on: "C21", who: "F. Abdi · Data Protection Officer" }) });
})(window);
