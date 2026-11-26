/* Area A — Citizen web portal (PWA). All visible copy goes through t() so all four languages render. */
(function (g) {
  const { t, ta, icon, screen, date } = g.GMS;
  const { site, wizard } = g.UI;
  const W = 9; // wizard steps
  const RECEIPT = "HR7K-Q4MX-92TB-D6WP";
  const nav = (back, next, nextLabel) => `<div class="row between" style="margin-top:24px">
      ${back ? `<button class="btn btn-ghost" data-go="${back}">${icon("back")} ${t("act.back")}</button>` : "<span></span>"}
      <button class="btn btn-primary" data-go="${next}">${nextLabel || t("act.continue")} ${icon("arrow")}</button></div>`;

  screen({ id: "A01", area: "A", title: "Home", prio: "MVP", frame: "web",
    notes: ["Three-task navigation: File · Track · Rights (brief §2)", "Native-script language switcher, no flags; URL prefix /{lang}/", "Hotline/emergency strip always visible", "Trust promises above the fold — anonymity, no IP logging"],
    render: () => site(`
      <section class="hero"><h1>${t("home.title")}</h1><p>${t("home.lead")}</p>
        <div class="row" style="margin-top:20px"><a class="btn btn-gold" href="#" data-go="A02">${icon("file")} ${t("nav.file")}</a>
        <a class="btn btn-secondary" style="background:transparent;color:#fff;border-color:#fff" href="#" data-go="A16">${icon("search")} ${t("nav.track")}</a></div></section>
      <div class="page"><div class="grid g3">
        <a class="card link" href="#" data-go="A02"><div class="tile-icon">${icon("file")}</div><h3>${t("nav.file")}</h3><p class="muted small">${t("home.fileDesc")}</p></a>
        <a class="card link" href="#" data-go="A16"><div class="tile-icon">${icon("search")}</div><h3>${t("nav.track")}</h3><p class="muted small">${t("home.trackDesc")}</p></a>
        <a class="card link" href="#" data-go="A27"><div class="tile-icon">${icon("shield")}</div><h3>${t("nav.rights")}</h3><p class="muted small">${t("home.rightsDesc")}</p></a>
      </div>
      <h2 style="margin-top:32px">${t("home.promises")}</h2>
      <div class="grid g2">
        <div class="alert a-success">${icon("eyeoff")}<div><b>${t("home.p1")}</b><br><span class="small">${t("home.p1d")}</span></div></div>
        <div class="alert a-info">${icon("lock")}<div><b>${t("home.p2")}</b><br><span class="small">${t("home.p2d")}</span></div></div>
        <div class="alert a-warn">${icon("clock")}<div><b>${t("home.p3")}</b><br><span class="small">${t("home.p3d")}</span></div></div>
        <div class="alert a-info">${icon("scale")}<div><b>${t("home.p4")}</b><br><span class="small">${t("home.p4d")}</span></div></div>
      </div>
      <h2 style="margin-top:32px">${t("home.other")}</h2>
      <div class="row">
        <span class="badge b-teal">${icon("sms")} ${t("ch.sms")}</span><span class="badge b-teal">${icon("tg")} ${t("ch.tg")}</span>
        <span class="badge b-teal">${icon("building")} ${t("ch.walkin")}</span><span class="badge b-teal">${icon("phone")} ${t("ch.app")}</span>
      </div>
      <div class="card flat" style="margin-top:24px;background:var(--surface-2)"><div class="row between"><div><b>${t("stats.teaser")}</b><p class="small muted" style="margin:0">${t("stats.teaserD")}</p></div><a class="btn btn-secondary btn-sm" href="#" data-go="A28">${t("act.view")}</a></div></div>
      </div>`) });

  screen({ id: "A02", area: "A", title: "Pre-triage: is this the right place?", prio: "MVP", frame: "web",
    notes: ["Redirect, never silently reject (§3.1)", "Emergency → police/ambulance numbers; out-of-scope → referral directory", "Numbers shown are placeholders until confirmed by client"],
    render: () => site(`<div class="page narrow">${wizard(1, W, t("tri.title"))}
      <p class="muted">${t("tri.lead")}</p>
      <div class="stack">
        <label class="choice selected"><input type="radio" name="tri" checked><div><b>${t("tri.o1")}</b><span class="small muted">${t("tri.o1d")}</span></div></label>
        <label class="choice"><input type="radio" name="tri"><div><b>${t("tri.o2")}</b><span class="small muted">${t("tri.o2d")}</span></div></label>
        <label class="choice"><input type="radio" name="tri"><div><b>${t("tri.o3")}</b><span class="small muted">${t("tri.o3d")}</span></div></label>
        <label class="choice"><input type="radio" name="tri"><div><b>${t("tri.o4")}</b><span class="small muted">${t("tri.o4d")}</span></div></label>
        <label class="choice"><input type="radio" name="tri"><div><b>${t("tri.o5")}</b><span class="small muted">${t("tri.o5d")}</span></div></label>
      </div>
      <div class="alert a-danger" style="margin-top:16px">${icon("alert")}<div><b>${t("tri.emerg")}</b> <a href="#" data-go="A02b">${t("hotline.link")}</a></div></div>
      ${nav("A01", "A04")}</div>`) });

  screen({ id: "A02b", area: "A", title: "Emergency & hotline panel", prio: "MVP", frame: "web",
    notes: ["One-tap tel: links", "Shown when pre-triage = emergency, or from hotline strip", "⚠ numbers to be confirmed by client"],
    render: () => site(`<div class="page narrow"><h1>${t("emg.title")}</h1><p>${t("emg.lead")}</p>
      <div class="grid g2">
        <a class="sos" href="#">${icon("phone")}<div><b>${t("emg.police")} · 991</b><br><span class="small">${t("emg.call")}</span></div></a>
        <a class="sos" href="#">${icon("phone")}<div><b>${t("emg.amb")} · 907</b><br><span class="small">${t("emg.call")}</span></div></a>
        <a class="sos" href="#">${icon("phone")}<div><b>${t("emg.fire")} · 939</b><br><span class="small">${t("emg.call")}</span></div></a>
        <a class="sos" style="background:var(--teal-700)" href="#">${icon("phone")}<div><b>${t("emg.gms")}</b><br><span class="small">${t("emg.gmsd")}</span></div></a>
      </div>
      <p class="xs muted" style="margin-top:16px">${t("emg.note")}</p>
      <a class="btn btn-secondary" href="#" data-go="A02">${icon("back")} ${t("act.back")}</a></div>`, { hotline: false }) });

  screen({ id: "A03", area: "A", title: "Referral directory", prio: "MVP", frame: "web",
    notes: ["Configurable in admin (D09)", "Courts, police, ethics & anti-corruption, Ombudsman, federal bodies", "Contacts are synthetic placeholders"],
    render: () => site(`<div class="page narrow"><h1>${t("ref.title")}</h1><p class="muted">${t("ref.lead")}</p>
      <input class="input" placeholder="${ta("ref.search")}" aria-label="${ta("ref.search")}">
      <div class="stack" style="margin-top:16px">
      ${[["ref.court", "ref.courtD", "scale"], ["ref.police", "ref.policeD", "shield"], ["ref.ethics", "ref.ethicsD", "flag"], ["ref.ombud", "ref.ombudD", "building"], ["ref.hr", "ref.hrD", "users"]].map(([a, b, ic]) => `
        <div class="card flat"><div class="row" style="align-items:flex-start"><div class="tile-icon" style="margin:0">${icon(ic)}</div><div style="flex:1"><h3>${t(a)}</h3><p class="small muted">${t(b)}</p>
        <div class="row small"><span>${icon("phone")} +251 25 ••• ••••</span><span>${icon("map")} ${t("ref.addr")}</span></div></div></div></div>`).join("")}
      </div></div>`) });

  screen({ id: "A04", area: "A", title: "Choose how to be identified", prio: "MVP", frame: "web",
    notes: ["Three modes: Anonymous / Confidential / Identified (§4.2)", "Plain-language comparison table", "Upgrade later allowed, never downgrade"],
    render: () => site(`<div class="page narrow">${wizard(2, W, t("id.title"))}
      <p class="muted">${t("id.lead")}</p>
      <div class="stack">
        <label class="choice selected"><input type="radio" name="id" checked><div><b>${icon("eyeoff")} ${t("id.anon")}</b><span class="small">${t("id.anonD")}</span></div></label>
        <label class="choice"><input type="radio" name="id"><div><b>${icon("lock")} ${t("id.conf")}</b><span class="small">${t("id.confD")}</span></div></label>
        <label class="choice"><input type="radio" name="id"><div><b>${icon("user")} ${t("id.ident")}</b><span class="small">${t("id.identD")}</span></div></label>
      </div>
      <details class="card flat" style="margin-top:16px"><summary><b>${t("id.compare")}</b></summary>
        <div class="table-wrap" style="margin-top:12px"><table class="t"><thead><tr><th></th><th>${t("id.anon")}</th><th>${t("id.conf")}</th><th>${t("id.ident")}</th></tr></thead><tbody>
        <tr><td>${t("id.c1")}</td><td>${t("id.no")}</td><td>${t("id.sealed")}</td><td>${t("id.yes")}</td></tr>
        <tr><td>${t("id.c2")}</td><td>${t("id.receipt")}</td><td>${t("id.receiptOr")}</td><td>${t("id.account")}</td></tr>
        <tr><td>${t("id.c3")}</td><td>${t("id.no")}</td><td>${t("id.yes")}</td><td>${t("id.yes")}</td></tr>
        <tr><td>${t("id.c4")}</td><td>${t("id.harder")}</td><td>${t("id.yes")}</td><td>${t("id.yes")}</td></tr></tbody></table></div></details>
      <div class="alert a-warn" style="margin-top:16px">${icon("info")}<div class="small">${t("id.warn")}</div></div>
      ${nav("A02", "A06")}
      <p class="small" style="margin-top:12px">${t("id.signinHint")} <a href="#" data-go="A05">${t("id.signin")}</a></p></div>`) });

  screen({ id: "A05", area: "A", title: "Sign in: phone OTP or Fayda", prio: "MVP", frame: "web",
    notes: ["Phone OTP (E.164; Ethio telecom + Safaricom ranges)", "Fayda eSignet OIDC (PKCE + private_key_jwt), minimum claims — v1.1 pending onboarding", "Rate-limited, lockout and back-off"],
    render: () => site(`<div class="page narrow"><h1>${t("si.title")}</h1>
      <div class="grid g2">
        <div class="card"><h3>${icon("phone")} ${t("si.phone")}</h3>
          <div class="field"><label for="ph">${t("si.phoneL")}</label><div class="row" style="flex-wrap:nowrap"><span class="badge b-grey" style="padding:12px">+251</span><input id="ph" class="input" inputmode="tel" placeholder="9•• ••• •••"></div><span class="hint">${t("si.phoneH")}</span></div>
          <div class="field" style="margin-top:12px"><label for="otp">${t("si.otp")}</label><input id="otp" class="input mono" inputmode="numeric" value="4 8 1 _ _ _" aria-describedby="otph"><span id="otph" class="hint">${t("si.otpH")}</span></div>
          <button class="btn btn-primary btn-block" style="margin-top:12px" data-go="A25">${t("si.verify")}</button></div>
        <div class="card"><h3>${icon("finger")} ${t("si.fayda")}</h3><p class="small muted">${t("si.faydaD")}</p>
          <ul class="small"><li>${t("si.claims1")}</li><li>${t("si.claims2")}</li></ul>
          <button class="btn btn-secondary btn-block" data-go="B11">${t("si.faydaBtn")}</button>
          <p class="xs muted" style="margin-top:8px">${t("si.faydaNote")}</p></div>
      </div></div>`) });

  screen({ id: "A06", area: "A", title: "Who is filing (self / representative / group)", prio: "MVP", frame: "web",
    notes: ["Representative filing for family member or person with disability", "Collective grievance with co-complainants (v1.1)"],
    render: () => site(`<div class="page narrow">${wizard(3, W, t("who.title"))}
      <div class="stack">
        <label class="choice selected"><input type="radio" name="who" checked><div><b>${t("who.self")}</b></div></label>
        <label class="choice"><input type="radio" name="who"><div><b>${t("who.rep")}</b><span class="small muted">${t("who.repD")}</span></div></label>
        <label class="choice"><input type="radio" name="who"><div><b>${t("who.group")} ${g.UI.prio("v1.1")}</b><span class="small muted">${t("who.groupD")}</span></div></label>
      </div>
      <div class="alert a-info" style="margin-top:16px">${icon("info")}<div class="small">${t("who.note")}</div></div>
      ${nav("A04", "A07")}</div>`) });

  const CATS = [["cat.delay", "clock"], ["cat.refusal", "x"], ["cat.misconduct", "alert"], ["cat.bribe", "flag"], ["cat.land", "map"], ["cat.water", "globe"], ["cat.health", "hand"], ["cat.edu", "building"], ["cat.other", "list"]];
  screen({ id: "A07", area: "A", title: "Choose category", prio: "MVP", frame: "web",
    notes: ["Translated category tree; stored as language-neutral keys", "Drives dynamic questionnaire + routing + SLA policy"],
    render: () => site(`<div class="page narrow">${wizard(4, W, t("cat.title"))}
      <p class="muted">${t("cat.lead")}</p>
      <div class="grid g3">${CATS.map(([k, ic], i) => `<label class="choice ${i === 0 ? "selected" : ""}" style="flex-direction:column"><input type="radio" name="cat" ${i === 0 ? "checked" : ""} class="sr-only"><span class="tile-icon" style="margin:0">${icon(ic)}</span><b>${t(k)}</b></label>`).join("")}</div>
      <p class="xs muted" style="margin-top:8px">${t("cat.note")}</p>
      ${nav("A06", "A08")}</div>`) });

  screen({ id: "A08", area: "A", title: "Category questions (dynamic form)", prio: "MVP", frame: "web",
    notes: ["Rendered from versioned questionnaire (admin form builder D04)", "Conditional fields shown/hidden", "Example: 'Delay of service'"],
    render: () => site(`<div class="page narrow">${wizard(5, W, t("q.title"))}
      <span class="badge b-teal">${t("cat.delay")}</span>
      <div class="stack" style="margin-top:12px">
        <div class="field"><label>${t("q.service")}</label><select class="input"><option>${t("q.serviceO1")}</option><option>${t("q.serviceO2")}</option></select></div>
        <div class="field"><label>${t("q.applied")}</label><input class="input" value="${date("2026-09-14T08:00:00Z")}"><span class="hint">${t("q.appliedH")}</span></div>
        <div class="field"><span class="label">${t("q.ref")}</span><div class="seg" role="group"><button aria-pressed="true">${t("id.yes")}</button><button aria-pressed="false">${t("id.no")}</button></div></div>
        <div class="field" style="border-left:3px solid var(--teal-500);padding-left:12px"><label>${t("q.refNo")}</label><input class="input" placeholder="LB-••••"><span class="hint">${t("q.cond")}</span></div>
        <div class="field"><label>${t("q.asked")}</label><select class="input"><option>${t("q.askedO1")}</option><option>${t("q.askedO2")}</option><option>${t("q.askedO3")}</option></select></div>
      </div>${nav("A07", "A09")}</div>`) });

  screen({ id: "A09", area: "A", title: "Office & official", prio: "MVP", frame: "web",
    notes: ["Directory-driven office picker (sector × woreda)", "Official selector + 'I don't know the name' free text", "Named official, if a system user, is auto-excluded from the case (COI rule)"],
    render: () => site(`<div class="page narrow">${wizard(6, W, t("off.title"))}
      <div class="field"><label>${t("off.office")}</label><input class="input" value="${ta("org.land")} — ${ta("geo.amirnur")}"><span class="hint">${t("off.officeH")}</span></div>
      <div class="field" style="margin-top:12px"><label>${t("off.official")}</label><input class="input" placeholder="${ta("off.officialP")}"></div>
      <label class="choice" style="margin-top:8px"><input type="checkbox" checked><div><b>${t("off.unknown")}</b></div></label>
      <div class="field" style="margin-top:12px"><label>${t("off.desc")}</label><input class="input" placeholder="${ta("off.descP")}"></div>
      <div class="alert a-success" style="margin-top:16px">${icon("shield")}<div class="small">${t("off.protect")}</div></div>
      ${nav("A08", "A10")}</div>`) });

  screen({ id: "A10", area: "A", title: "When & where", prio: "MVP", frame: "web",
    notes: ["Ethiopian calendar picker (Gregorian toggle)", "Woreda → kebele", "Map pin optional; OFF by default for anonymous filers"],
    render: () => site(`<div class="page narrow">${wizard(7, W, t("when.title"))}
      <div class="field"><label>${t("when.date")}</label><div class="row"><input class="input" style="flex:1" value="${date("2026-11-03T08:00:00Z")}"><div class="seg"><button aria-pressed="${g.GMS.state.cal === "ec"}">${t("cal.ec")}</button><button aria-pressed="${g.GMS.state.cal === "gc"}">${t("cal.gc")}</button></div></div></div>
      <div class="grid g2" style="margin-top:12px">
        <div class="field"><label>${t("when.woreda")}</label><select class="input"><option>${ta("geo.amirnur")}</option><option>${ta("geo.abadir")}</option><option>${ta("geo.sofi")}</option></select></div>
        <div class="field"><label>${t("when.kebele")}</label><select class="input"><option>${ta("geo.keb", { n: "04" })}</option></select></div>
      </div>
      <div class="card flat" style="margin-top:12px"><div class="row between"><div><b>${icon("map")} ${t("when.pin")}</b><p class="xs muted" style="margin:0">${t("when.pinD")}</p></div><span class="toggle" role="switch" aria-checked="false" aria-label="${ta("when.pin")}"></span></div></div>
      ${nav("A09", "A11")}</div>`) });

  screen({ id: "A11", area: "A", title: "Describe what happened (+ voice note)", prio: "MVP", frame: "web",
    notes: ["Plain-language prompts; character counter; autosave (local-only for anonymous)", "Voice note with self-hosted speech-to-text (Amharic/Afaan Oromoo) — v1.1", "Language auto-detected for staff translation"],
    render: () => site(`<div class="page narrow">${wizard(8, W, t("desc.title"))}
      <div class="field"><label for="d">${t("desc.label")}</label><textarea id="d" class="input" rows="7" placeholder="${ta("desc.ph")}"></textarea><span class="hint">${t("desc.hint")} · 0 / 5000</span></div>
      <div class="card flat" style="margin-top:12px"><div class="row between"><div><b>${icon("mic")} ${t("desc.voice")} ${g.UI.prio("v1.1")}</b><p class="xs muted" style="margin:0">${t("desc.voiceD")}</p></div><button class="btn btn-secondary btn-sm">${icon("mic")} ${t("desc.record")}</button></div></div>
      <div class="field" style="margin-top:12px"><label>${t("desc.outcome")}</label><input class="input" placeholder="${ta("desc.outcomeP")}"></div>
      ${nav("A10", "A12")}</div>`) });

  screen({ id: "A12", area: "A", title: "Evidence upload", prio: "MVP", frame: "web",
    notes: ["PDF/DOCX/TXT/JPG/PNG; executables blocked; limits configurable (default 5 MB × 3)", "Resumable (tus) — survives 3G drop", "Quarantine → malware scan → metadata strip → SHA-256", "Warns that photos can identify you"],
    render: () => site(`<div class="page narrow">${wizard(9, W, t("ev.title"))}
      <div class="alert a-warn">${icon("camera")}<div class="small">${t("ev.meta")}</div></div>
      <div class="dropzone" style="margin-top:12px">${icon("upload")}<p><b>${t("ev.drop")}</b></p><p class="xs muted">${t("ev.limits", { size: "5 MB", n: 3 })}</p><button class="btn btn-secondary btn-sm">${t("ev.choose")}</button></div>
      <div class="stack" style="margin-top:12px">
        <div class="file"><div class="ic">PDF</div><div class="grow"><b class="small">application-receipt.pdf</b><div class="xs muted">1.2 MB · ${t("ev.clean")} · ${t("ev.stripped")}</div></div><span class="badge b-green">${icon("check")} ${t("ev.ok")}</span></div>
        <div class="file"><div class="ic">JPG</div><div class="grow"><b class="small">office-notice.jpg</b><div class="progress" style="margin-top:6px"><i style="width:62%"></i></div><div class="xs muted">62% · ${t("ev.resume")}</div></div><button class="btn btn-ghost btn-sm" aria-label="${ta("act.cancel")}">${icon("x")}</button></div>
        <div class="file" style="border-color:var(--red-700)"><div class="ic" style="background:var(--red-100);color:var(--red-700)">EXE</div><div class="grow"><b class="small">setup.exe</b><div class="xs" style="color:var(--red-700)">${t("ev.blocked")}</div></div></div>
      </div>${nav("A11", "A13")}</div>`) });

  screen({ id: "A13", area: "A", title: "Review & consent", prio: "MVP", frame: "web",
    notes: ["Summary with edit links", "PDPP 1321/2024 privacy notice (purpose, retention, rights) — ⚠ legal review", "Optional contact for receipt (identified/confidential)"],
    render: () => site(`<div class="page narrow"><h1>${t("rev.title")}</h1>
      <div class="card"><dl class="kv">
        <dt>${t("rev.mode")}</dt><dd>${t("id.anon")} <a href="#" data-go="A04" class="small">${t("act.edit")}</a></dd>
        <dt>${t("rev.cat")}</dt><dd>${t("cat.delay")}</dd>
        <dt>${t("rev.office")}</dt><dd>${t("org.land")} — ${t("geo.amirnur")}</dd>
        <dt>${t("rev.date")}</dt><dd>${date("2026-11-03T08:00:00Z")}</dd>
        <dt>${t("rev.files")}</dt><dd>2</dd></dl></div>
      <div class="card flat" style="margin-top:12px;background:var(--surface-2)"><h3>${icon("lock")} ${t("rev.privacy")}</h3><p class="small">${t("rev.privacyD")}</p><a href="#" data-go="A27" class="small">${t("rev.readMore")}</a></div>
      <label class="choice" style="margin-top:12px"><input type="checkbox" checked><div class="small">${t("rev.consent")}</div></label>
      <label class="choice" style="margin-top:8px"><input type="checkbox"><div class="small">${t("rev.truth")}</div></label>
      ${nav("A12", "A14", t("act.submit"))}</div>`) });

  screen({ id: "A14", area: "A", title: "Submitting (proof-of-work, offline-safe)", prio: "MVP", frame: "web",
    notes: ["Self-hosted proof-of-work bot check — no reCAPTCHA", "Idempotency-Key so retries never duplicate", "If offline: saved to outbox and sent when back online (A30)"],
    render: () => site(`<div class="page narrow" style="text-align:center;padding-top:48px">
      <div class="tile-icon" style="margin:0 auto 16px;width:72px;height:72px">${icon("shield")}</div>
      <h1>${t("sub.title")}</h1><p class="muted">${t("sub.lead")}</p>
      <div class="progress" style="max-width:360px;margin:16px auto"><i style="width:70%"></i></div>
      <p class="xs muted">${t("sub.pow")}</p>
      <button class="btn btn-primary" data-go="A15" style="margin-top:16px">${t("act.continue")} ${icon("arrow")}</button></div>`) });

  screen({ id: "A15", area: "A", title: "Receipt + set your PIN", prio: "MVP", frame: "web",
    notes: ["High-entropy receipt: 16 chars Crockford base32 ≈ 80 bits (fixes guessable #GRV-2026-8941)", "Citizen-chosen PIN/passphrase; receipt+PIN → case-scoped token", "Save / print / download PDF; SMS/email copy only if contact given", "Anonymous: strong 'only way back' warning"],
    render: () => site(`<div class="page narrow">
      <div class="alert a-success">${icon("check")}<div><b>${t("rc.ok")}</b><br><span class="small">${t("rc.okD", { date: date("2026-11-26T08:14:00Z", true) })}</span></div></div>
      <div class="receipt" style="margin-top:16px"><p class="small" style="margin:0">${t("rc.your")}</p><div class="code" aria-label="${ta("rc.your")}">${RECEIPT}</div>
        <div class="row" style="justify-content:center;margin-top:12px"><button class="btn btn-secondary btn-sm">${icon("copy")} ${t("rc.copy")}</button><button class="btn btn-secondary btn-sm">${icon("download")} ${t("rc.pdf")}</button><button class="btn btn-secondary btn-sm">${icon("print")} ${t("rc.print")}</button></div></div>
      <div class="alert a-danger" style="margin-top:16px">${icon("alert")}<div><b>${t("rc.warn")}</b><br><span class="small">${t("rc.warnD")}</span></div></div>
      <div class="card" style="margin-top:16px"><h3>${icon("key")} ${t("rc.pin")}</h3><p class="small muted">${t("rc.pinD")}</p>
        <div class="grid g2"><div class="field"><label>${t("rc.pin1")}</label><input class="input" type="password" value="••••••"></div><div class="field"><label>${t("rc.pin2")}</label><input class="input" type="password" value="••••••"></div></div>
        <button class="btn btn-primary btn-block" style="margin-top:12px" data-go="A17">${t("rc.done")}</button></div>
      <p class="small muted" style="margin-top:12px">${t("rc.next")}</p></div>`) });

  screen({ id: "A16", area: "A", title: "Track a grievance (receipt + PIN)", prio: "MVP", frame: "web",
    notes: ["No login needed", "Brute-force lockout with exponential back-off; generic errors", "Identified users can sign in instead"],
    render: () => site(`<div class="page narrow"><h1>${t("tr.title")}</h1><p class="muted">${t("tr.lead")}</p>
      <div class="card"><div class="field"><label>${t("rc.your")}</label><input class="input mono" value="HR7K-Q4MX-92TB-D6WP" autocomplete="off"></div>
      <div class="field" style="margin-top:12px"><label>${t("rc.pin")}</label><input class="input" type="password" value="••••••"></div>
      <button class="btn btn-primary btn-block" style="margin-top:16px" data-go="A17">${t("tr.open")}</button>
      <p class="small" style="margin-top:12px"><a href="#" data-go="A16b">${t("tr.forgot")}</a> · <a href="#" data-go="A05">${t("id.signin")}</a></p></div></div>`) });

  screen({ id: "A16b", area: "A", title: "Track: too many attempts (lockout)", prio: "MVP", frame: "web",
    notes: ["Generic message; no hint whether receipt exists", "Back-off timer", "Lost PIN → cannot be recovered for anonymous (by design); identified → re-verify"],
    render: () => site(`<div class="page narrow"><h1>${t("tr.title")}</h1>
      <div class="alert a-danger">${icon("lock")}<div><b>${t("tr.locked")}</b><br><span class="small">${t("tr.lockedD", { min: 15 })}</span></div></div>
      <div class="card flat" style="margin-top:16px"><h3>${t("tr.lost")}</h3><p class="small">${t("tr.lostD")}</p></div></div>`) });

  const stage = (cur) => {
    const S = ["st.submitted", "st.review", "st.invest", "st.action", "st.closed"];
    return `<ol class="stepper">${S.map((k, i) => `<li class="${i < cur ? "done" : i === cur ? "cur" : ""}"><span class="dot">${i < cur ? "✓" : i + 1}</span><b>${t(k)}</b><br><span class="xs muted">${t(k + "D")}</span></li>`).join("")}</ol>`;
  };
  screen({ id: "A17", area: "A", title: "My case: status & timeline", prio: "MVP", frame: "web",
    notes: ["Public stage mapped from internal state machine (never shows internal notes, staff names optional)", "Expected decision date from SLA (business days, holiday calendar)", "Actions: message, add info, withdraw, upgrade identity"],
    render: () => site(`<div class="page narrow">
      <div class="row between"><div><p class="xs muted" style="margin:0">${t("rc.your")}</p><b class="mono">HR7K-••••-••••-D6WP</b></div><span class="badge b-gold">${t("st.invest")}</span></div>
      <div class="alert a-info" style="margin:16px 0">${icon("clock")}<div class="small">${t("cv.sla", { date: date("2026-12-17T00:00:00Z") })}</div></div>
      <div class="alert a-warn" style="margin-bottom:16px">${icon("msg")}<div class="small"><b>${t("cv.req")}</b> <a href="#" data-go="A19">${t("cv.reqLink")}</a></div></div>
      <div class="grid g2"><div class="card">${stage(2)}</div>
      <div class="stack"><a class="card link" href="#" data-go="A18"><b>${icon("msg")} ${t("cv.msgs")}</b> <span class="badge b-red">1</span><p class="small muted" style="margin:0">${t("cv.msgsD")}</p></a>
        <a class="card link" href="#" data-go="A19"><b>${icon("clip")} ${t("cv.add")}</b></a>
        <a class="card link" href="#" data-go="A23"><b>${icon("user")} ${t("cv.upgrade")}</b></a>
        <a class="card link" href="#" data-go="A20"><b>${icon("x")} ${t("cv.withdraw")}</b></a></div></div>
      <h3 style="margin-top:24px">${t("cv.history")}</h3>
      <ul class="timeline card flat">
        <li><span class="muted">${date("2026-11-26T08:14:00Z")}</span><span>${t("tl.1")}</span></li>
        <li><span class="muted">${date("2026-11-26T08:14:00Z")}</span><span>${t("tl.2")}</span></li>
        <li><span class="muted">${date("2026-11-27T10:00:00Z")}</span><span>${t("tl.3")}</span></li>
        <li><span class="muted">${date("2026-12-01T11:30:00Z")}</span><span>${t("tl.4")}</span></li></ul></div>`) });

  screen({ id: "A18", area: "A", title: "Secure messages", prio: "MVP", frame: "web",
    notes: ["Two-way thread works for anonymous users (receipt+PIN)", "Attachments go through the same evidence pipeline", "Staff shown by role, not name (configurable)"],
    render: () => site(`<div class="page narrow"><a href="#" data-go="A17" class="small">${icon("back")} ${t("act.back")}</a><h1>${t("cv.msgs")}</h1>
      <div class="chat card flat" style="background:var(--surface-2)">
        <div class="bubble them">${t("msg.1")}<span class="meta">${t("msg.officer")} · ${date("2026-12-01T11:30:00Z", true)}</span></div>
        <div class="bubble me">${t("msg.2")}<span class="meta">${t("msg.you")} · ${date("2026-12-01T14:02:00Z", true)}</span></div>
        <div class="bubble them">${t("msg.3")}<span class="meta">${t("msg.officer")} · ${date("2026-12-02T09:10:00Z", true)}</span></div></div>
      <div class="field" style="margin-top:12px"><label for="m">${t("msg.write")}</label><textarea id="m" class="input" rows="3"></textarea></div>
      <div class="row between" style="margin-top:8px"><button class="btn btn-ghost">${icon("clip")} ${t("msg.attach")}</button><button class="btn btn-primary">${icon("send")} ${t("act.send")}</button></div></div>`) });

  screen({ id: "A19", area: "A", title: "Respond to a request for information", prio: "MVP", frame: "web",
    notes: ["Case in 'awaiting citizen' — SLA clock paused", "Reminder sent if no reply (content-free notification)"],
    render: () => site(`<div class="page narrow"><h1>${t("ri.title")}</h1>
      <div class="note-internal" style="background:var(--sky-100);border-color:var(--sky-700)"><p class="small" style="margin:0"><b>${t("msg.officer")}:</b> ${t("msg.3")}</p></div>
      <div class="field" style="margin-top:12px"><label>${t("ri.answer")}</label><textarea class="input"></textarea></div>
      <div class="dropzone" style="margin-top:12px;padding:16px">${icon("upload")} ${t("ev.choose")}</div>
      <p class="xs muted">${t("ri.clock")}</p>
      ${nav("A17", "A17", t("act.send"))}</div>`) });

  screen({ id: "A20", area: "A", title: "Withdraw grievance", prio: "MVP", frame: "web",
    notes: ["Reason required (pick-list)", "Retaliation-pressure check: offers confidential help line", "Staff may continue ex officio if systemic"],
    render: () => site(`<div class="page narrow overlay" style="min-height:520px"><div class="dialog danger"><h2>${t("wd.title")}</h2><p class="small">${t("wd.lead")}</p>
      <div class="field"><label>${t("wd.reason")}</label><select class="input"><option>${t("wd.r1")}</option><option>${t("wd.r2")}</option><option>${t("wd.r3")}</option></select></div>
      <div class="alert a-warn" style="margin-top:12px">${icon("shield")}<div class="small">${t("wd.pressure")}</div></div>
      <div class="row between" style="margin-top:16px"><button class="btn btn-ghost" data-go="A17">${t("act.cancel")}</button><button class="btn btn-danger" data-go="A17">${t("wd.confirm")}</button></div></div></div>`) });

  screen({ id: "A21", area: "A", title: "Resolution & satisfaction rating", prio: "MVP", frame: "web",
    notes: ["Citizen-facing explanation + reason code (four-eyes approved)", "Official letter PDF with QR verification", "Rating 1–5; 'Poor' unlocks one appeal (CPGRAMS pattern)"],
    render: () => site(`<div class="page narrow"><span class="badge b-green">${t("st.action")}</span><h1 style="margin-top:8px">${t("res.title")}</h1>
      <div class="card"><p>${t("res.text")}</p><a class="btn btn-secondary btn-sm" href="#" data-go="E04">${icon("download")} ${t("res.letter")}</a></div>
      <h2 style="margin-top:24px">${t("res.rate")}</h2>
      <div class="faces" role="group" aria-label="${ta("res.rate")}">
        ${["😞", "🙁", "😐", "🙂", "😀"].map((e, i) => `<button aria-pressed="${i === 1}"><span>${e}</span>${t("res.r" + (i + 1))}</button>`).join("")}</div>
      <div class="field" style="margin-top:12px"><label>${t("res.comment")}</label><textarea class="input" rows="3"></textarea></div>
      <div class="alert a-info" style="margin-top:12px">${icon("scale")}<div class="small">${t("res.appealHint")} <a href="#" data-go="A22">${t("res.appeal")}</a></div></div>
      <button class="btn btn-primary" style="margin-top:12px">${t("act.send")}</button></div>`) });

  screen({ id: "A22", area: "A", title: "Lodge an appeal", prio: "MVP", frame: "web",
    notes: ["One appeal per case, within configurable window", "Goes to an appellate officer outside the original office", "Own SLA clock"],
    render: () => site(`<div class="page narrow"><h1>${t("ap.title")}</h1><p class="muted">${t("ap.lead")}</p>
      <div class="field"><label>${t("ap.why")}</label><select class="input"><option>${t("ap.w1")}</option><option>${t("ap.w2")}</option><option>${t("ap.w3")}</option></select></div>
      <div class="field" style="margin-top:12px"><label>${t("ap.explain")}</label><textarea class="input"></textarea></div>
      <div class="alert a-info" style="margin-top:12px">${icon("clock")}<div class="small">${t("ap.sla", { days: 15 })}</div></div>
      ${nav("A21", "A17", t("ap.submit"))}</div>`) });

  screen({ id: "A23", area: "A", title: "Upgrade from anonymous to identified", prio: "v1.1", frame: "web",
    notes: ["One-way: identity can be added, never removed once revealed", "Choose confidential (sealed) or identified", "Requires OTP or Fayda"],
    render: () => site(`<div class="page narrow"><h1>${t("up.title")}</h1><p>${t("up.lead")}</p>
      <div class="stack"><label class="choice selected"><input type="radio" name="u" checked><div><b>${t("id.conf")}</b><span class="small">${t("id.confD")}</span></div></label>
      <label class="choice"><input type="radio" name="u"><div><b>${t("id.ident")}</b><span class="small">${t("id.identD")}</span></div></label></div>
      <div class="alert a-danger" style="margin-top:12px">${icon("alert")}<div class="small"><b>${t("up.oneway")}</b></div></div>
      ${nav("A17", "A05")}</div>`) });

  screen({ id: "A24", area: "A", title: "Retaliation check-in (30/90/180 days)", prio: "v1.1", frame: "web",
    notes: ["Optional, opt-in at closure", "Any 'yes' opens a protected follow-up case to an independent queue"],
    render: () => site(`<div class="page narrow"><h1>${t("rt.title")}</h1><p class="muted">${t("rt.lead", { days: 90 })}</p>
      <div class="stack"><label class="choice selected"><input type="radio" name="r" checked><div><b>${t("rt.no")}</b></div></label>
      <label class="choice"><input type="radio" name="r"><div><b>${t("rt.yes")}</b><span class="small muted">${t("rt.yesD")}</span></div></label>
      <label class="choice"><input type="radio" name="r"><div><b>${t("rt.unsure")}</b></div></label></div>
      <button class="btn btn-primary" style="margin-top:16px">${t("act.send")}</button></div>`) });

  screen({ id: "A25", area: "A", title: "My grievances (identified)", prio: "MVP", frame: "web",
    notes: ["Only for identified/confidential account holders", "Status chips use public stages"],
    render: () => site(`<div class="page"><div class="row between"><h1>${t("my.title")}</h1><a class="btn btn-primary btn-sm" href="#" data-go="A02">${icon("file")} ${t("nav.file")}</a></div>
      <div class="stack">
        ${[["GMS-2019-000418", "cat.delay", "st.invest", "b-gold", "2026-11-26"], ["GMS-2019-000377", "cat.water", "st.action", "b-green", "2026-10-30"], ["GMS-2018-002913", "cat.refusal", "st.closed", "b-grey", "2026-06-02"]].map(([id, c, s, b, d]) => `
        <a class="card link" href="#" data-go="A17"><div class="row between"><div><b class="mono small">${id}</b><div>${t(c)}</div><span class="xs muted">${date(d + "T08:00:00Z")}</span></div><span class="badge ${b}">${t(s)}</span></div></a>`).join("")}
      </div><p class="small" style="margin-top:16px"><a href="#" data-go="A26">${t("my.settings")}</a></p></div>`) });

  screen({ id: "A26", area: "A", title: "Notification preferences & devices", prio: "MVP", frame: "web",
    notes: ["Channels: SMS, email, push, Telegram, in-app", "Notifications never contain grievance details", "Device/session list with sign-out"],
    render: () => site(`<div class="page narrow"><h1>${t("np.title")}</h1>
      <div class="alert a-info">${icon("lock")}<div class="small">${t("np.safe")}</div></div>
      <div class="card" style="margin-top:12px">${[["np.sms", true], ["np.email", false], ["np.push", true], ["np.tg", false]].map(([k, on]) => `<div class="row between" style="padding:10px 0;border-bottom:1px solid var(--line)"><span>${t(k)}</span><span class="toggle ${on ? "on" : ""}" role="switch" aria-checked="${on}" aria-label="${ta(k)}"></span></div>`).join("")}</div>
      <h2 style="margin-top:24px">${t("np.devices")}</h2>
      <div class="card flat"><div class="row between"><span>${icon("phone")} Android · Harar</span><button class="btn btn-ghost btn-sm">${t("np.signout")}</button></div></div>
      <h2 style="margin-top:24px">${t("np.lang")}</h2><select class="input"><option>አማርኛ</option><option>ሐረሪ</option><option>Afaan Oromoo</option><option>English</option></select></div>`) });

  screen({ id: "A27", area: "A", title: "Your rights & policies", prio: "MVP", frame: "web",
    notes: ["Plain-language whistleblower protection, what counts, privacy notice", "Links to data-rights request (A27b)", "Content managed in admin; ⚠ legal text pending client"],
    render: () => site(`<div class="page narrow"><h1>${t("rg.title")}</h1>
      ${[["rg.q1", "rg.a1"], ["rg.q2", "rg.a2"], ["rg.q3", "rg.a3"], ["rg.q4", "rg.a4"], ["rg.q5", "rg.a5"]].map(([q, a], i) => `<details class="card flat" ${i === 0 ? "open" : ""} style="margin-bottom:8px"><summary><b>${t(q)}</b></summary><p class="small" style="margin-top:8px">${t(a)}</p></details>`).join("")}
      <a class="btn btn-secondary" href="#" data-go="A27b">${icon("db")} ${t("rg.dsr")}</a></div>`) });

  screen({ id: "A27b", area: "A", title: "Personal-data rights request", prio: "v1.1", frame: "web",
    notes: ["PDPP data-subject rights: access, correction, erasure (subject to legal hold), objection", "Routed to DPO queue (C21) with its own SLA"],
    render: () => site(`<div class="page narrow"><h1>${t("dsr.title")}</h1><p class="muted">${t("dsr.lead")}</p>
      <div class="stack">${["dsr.access", "dsr.correct", "dsr.erase", "dsr.object"].map((k, i) => `<label class="choice ${i === 0 ? "selected" : ""}"><input type="radio" name="dsr" ${i === 0 ? "checked" : ""}><div><b>${t(k)}</b></div></label>`).join("")}</div>
      <p class="xs muted" style="margin-top:8px">${t("dsr.note")}</p>${nav("A27", "A27", t("act.submit"))}</div>`) });

  screen({ id: "A28", area: "A", title: "Public transparency & open data", prio: "v1.1", frame: "web",
    notes: ["Aggregate, anonymised; k-anonymity threshold (no cells < 5)", "'You said, we did' stories approved before publication", "Open-data CSV/JSON (Open311-inspired)"],
    render: () => site(`<div class="page"><h1>${t("ps.title")}</h1><p class="muted">${t("ps.lead")}</p>
      <div class="grid g4">
        <div class="stat"><div class="l">${t("ps.received")}</div><div class="v">1,284</div><div class="d up">▲ 8%</div></div>
        <div class="stat"><div class="l">${t("ps.resolved")}</div><div class="v">1,061</div><div class="d">83%</div></div>
        <div class="stat"><div class="l">${t("ps.ontime")}</div><div class="v">76%</div><div class="d up">▲ 5 pts</div></div>
        <div class="stat"><div class="l">${t("ps.days")}</div><div class="v">14.2</div><div class="d up">▼ 2.1</div></div></div>
      <div class="grid g2" style="margin-top:16px"><div class="card"><h3>${t("ps.byCat")}</h3>
        ${[["cat.delay", 38], ["cat.land", 22], ["cat.refusal", 15], ["cat.water", 12], ["cat.other", 13]].map(([k, v]) => `<div class="hbar"><span>${t(k)}</span><span class="track"><i style="width:${v * 2.4}%"></i></span><b>${v}%</b></div>`).join("")}</div>
        <div class="card"><h3>${t("ps.ysww")}</h3><p class="small"><b>${t("ps.s1")}</b></p><p class="small muted">${t("ps.s1d")}</p><span class="badge b-green">${t("ps.done")}</span></div></div>
      <div class="row" style="margin-top:16px"><button class="btn btn-secondary btn-sm">${icon("download")} CSV</button><button class="btn btn-secondary btn-sm">${icon("download")} JSON</button><span class="xs muted">${t("ps.k")}</span></div></div>`) });

  screen({ id: "A29", area: "A", title: "Help, FAQ & accessibility", prio: "MVP", frame: "web",
    notes: ["Plain-language FAQ, walk-in locations, accessibility statement (WCAG 2.2 AA)", "Text-size and contrast controls"],
    render: () => site(`<div class="page narrow"><h1>${t("help.title")}</h1>
      <div class="card"><h3>${t("help.a11y")}</h3><div class="row"><span>${t("help.text")}</span><div class="seg"><button aria-pressed="false">A</button><button aria-pressed="true">A+</button><button aria-pressed="false">A++</button></div></div>
      <div class="row" style="margin-top:12px"><span>${t("help.contrast")}</span><span class="toggle" role="switch" aria-checked="false" aria-label="${ta("help.contrast")}"></span></div></div>
      <h2 style="margin-top:24px">${t("help.faq")}</h2>
      ${["help.f1", "help.f2", "help.f3"].map((k) => `<details class="card flat" style="margin-bottom:8px"><summary><b>${t(k)}</b></summary><p class="small" style="margin-top:8px">${t(k + "a")}</p></details>`).join("")}
      <h2 style="margin-top:24px">${t("help.walk")}</h2><p class="small">${t("help.walkD")}</p></div>`) });

  screen({ id: "A30", area: "A", title: "Offline: draft saved & outbox", prio: "MVP", frame: "web",
    notes: ["PWA service worker; drafts in IndexedDB (encrypted, local only for anonymous)", "Outbox auto-sends when connection returns; Idempotency-Key prevents duplicates"],
    render: () => site(`<div class="page narrow"><div class="alert a-warn">${icon("wifioff")}<div><b>${t("off.offline")}</b><br><span class="small">${t("off.offlineD")}</span></div></div>
      <h2 style="margin-top:16px">${t("off.outbox")}</h2>
      <div class="file"><div class="ic">${icon("file")}</div><div class="grow"><b class="small">${t("cat.delay")}</b><div class="xs muted">${t("off.waiting")}</div></div><span class="badge b-gold">${icon("clock")} ${t("off.queued")}</span></div>
      <button class="btn btn-secondary" style="margin-top:12px">${icon("refresh")} ${t("off.retry")}</button>
      <p class="xs muted" style="margin-top:12px">${t("off.privacy")}</p></div>`) });

  screen({ id: "A31", area: "A", title: "Error, empty & loading states", prio: "MVP", frame: "web",
    notes: ["RFC 9457 problem+json mapped to friendly localised messages", "Skeleton loaders (no spinners-only)", "Never lose typed data on error"],
    render: () => site(`<div class="page narrow stack-lg">
      <div class="card"><h3>${t("err.server")}</h3><p class="small muted">${t("err.serverD")}</p><span class="xs mono muted">problem: gms.errors/upstream-timeout · ref 7F3A</span><div><button class="btn btn-secondary btn-sm" style="margin-top:8px">${icon("refresh")} ${t("off.retry")}</button></div></div>
      <div class="card" style="text-align:center"><div class="tile-icon" style="margin:0 auto 8px">${icon("inbox")}</div><h3>${t("err.empty")}</h3><p class="small muted">${t("err.emptyD")}</p></div>
      <div class="card"><div style="height:14px;width:40%;background:var(--surface-sunk);border-radius:6px"></div><div style="height:12px;width:90%;background:var(--surface-sunk);border-radius:6px;margin-top:10px"></div><div style="height:12px;width:70%;background:var(--surface-sunk);border-radius:6px;margin-top:8px"></div><p class="xs muted" style="margin-top:8px">${t("err.loading")}</p></div>
      <div class="alert a-danger">${icon("alert")}<div class="small"><b>${t("err.file")}</b> ${t("err.fileD")}</div></div></div>`) });
})(window);
