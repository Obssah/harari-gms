/* Area E — Channel mock-ups and generated outputs; Area Z — design system sheet. */
(function (g) {
  const { t, icon, screen, date, LANGS } = g.GMS;
  const { prio, EMB } = g.UI;

  screen({ id: "E01", area: "E", title: "SMS: file & check status", prio: "v1.1", frame: "chat",
    notes: ["Keyword flow on short code: GMS → menu; STATUS <receipt> <PIN>", "Replies are content-free; long complaints → call-back or web link", "No USSD (out of scope)"],
    render: () => `<div class="sms"><p class="xs" style="text-align:center;color:#444">Short code (TBD) · SMS</p>
      <div class="b out">GMS</div>
      <div class="b in">${t("sms.menu")}</div>
      <div class="b out">1</div>
      <div class="b in">${t("sms.describe")}</div>
      <div class="b out">${t("sms.sample")}</div>
      <div class="b in">${t("sms.receipt")}</div>
      <div class="b out">STATUS HR7K-Q4MX-92TB-D6WP 482915</div>
      <div class="b in">${t("sms.status")}</div></div>` });

  screen({ id: "E02", area: "E", title: "Telegram bot", prio: "v1.1", frame: "chat",
    notes: ["Inline keyboard; language choice; receipt delivered once", "Bot deletes complaint text from chat after submit (privacy)", "⚠ Telegram servers are outside Ethiopia — ADR + DPIA risk"],
    render: () => `<div class="tg"><p class="xs" style="text-align:center;color:#335">Harari GMS bot (placeholder)</p>
      <div class="b">${t("tg.hello")}<div class="kb">${LANGS.filter((l) => !l.flag).map((l) => `<span>${l.native}</span>`).join("")}</div></div>
      <div class="b out">${t("nav.file")}</div>
      <div class="b">${t("tg.privacy")}</div>
      <div class="b">${t("cat.title")}<div class="kb"><span>${t("cat.delay")}</span><span>${t("cat.refusal")}</span><span>${t("cat.misconduct")}</span><span>${t("cat.other")}</span></div></div>
      <div class="b out">${t("cat.delay")}</div>
      <div class="b">${t("sms.receipt")}</div></div>` });

  screen({ id: "E03", area: "E", title: "Notification samples (content-free)", prio: "MVP", frame: "chat",
    notes: ["SMS, email, push — no category, office or text from the case", "Same rule enforced by template linter (D08)"],
    render: () => `<div class="stack">
      <div class="card"><span class="badge b-teal">${icon("sms")} SMS</span><p class="small" style="margin-top:8px">${t("notif.sms")}</p></div>
      <div class="card"><span class="badge b-teal">${icon("msg")} Email</span><p class="small" style="margin-top:8px"><b>${t("notif.emailSubj")}</b></p><p class="small">${t("notif.generic")}</p></div>
      <div class="card"><span class="badge b-teal">${icon("bell")} Push</span><p class="small" style="margin-top:8px"><b>${t("brand.appName")}</b><br>${t("notif.generic")}</p></div></div>` });

  screen({ id: "E04", area: "E", title: "Official letter (PDF) with QR verification", prio: "MVP", frame: "paper",
    notes: ["Letterhead with emblem; Ethiopian date; Ge'ez rendering", "QR → public verify page (hash of letter)", "Generated server-side with embedded Noto Sans Ethiopic"],
    render: () => `<div class="letterhead"><img src="${EMB}" alt=""><div><b style="letter-spacing:.15em;color:#0B5E63">${t("brand.region")}</b><br><span class="small">${t("brand.office")}</span><br><span class="xs">${t("brand.system")}</span></div><img src="${EMB}" alt="" style="opacity:.0"></div>
      <div class="row between small"><span>${t("let.ref")}: GMS-2019-000418/L1</span><span>${t("let.date")}: ${date("2026-12-08T00:00:00Z")}</span></div>
      <h2 style="margin-top:20px">${t("let.subject")}</h2><p>${t("let.body1")}</p><p>${t("res.text")}</p><p>${t("let.body2")}</p>
      <div class="row between" style="margin-top:36px;align-items:flex-end"><div><p style="margin:0">______________________</p><span class="small">${t("let.sign")}</span></div><div style="text-align:center"><div class="qr" role="img" aria-label="QR code"></div><span class="xs">${t("let.verify")}</span></div></div>` });

  screen({ id: "E05", area: "E", title: "Printable paper intake form (kebele offices)", prio: "MVP", frame: "paper",
    notes: ["For assisted filing; scanned and attached by staff (C14)", "Same field keys as digital form"],
    render: () => `<div class="letterhead"><img src="${EMB}" alt=""><div><b style="letter-spacing:.15em;color:#0B5E63">${t("brand.region")}</b><br><span class="small">${t("paper.title")}</span></div><div class="mono xs">FORM GMS-01</div></div>
      ${[["paper.mode", "☐ " + t("id.anon") + "   ☐ " + t("id.conf") + "   ☐ " + t("id.ident")], ["off.office", ""], ["off.official", ""], ["when.date", ""], ["when.woreda", ""], ["desc.label", "<br><br><br><br>"]].map(([k, v]) => `<div style="border-bottom:1px solid #999;padding:10px 0"><b class="small">${t(k)}</b> <span class="small">${v}</span></div>`).join("")}
      <p class="xs" style="margin-top:16px">${t("paper.note")}</p>` });

  screen({ id: "Z01", area: "Z", title: "Brand & design system sheet", prio: "MVP", frame: "desktop",
    notes: ["Emblem: modernised redraw (placeholder until official vector supplied)", "Palette 'Jugol' from emblem + Living-Museum mark", "All text pairs ≥ 4.5:1 (see accessibility-notes.md)"],
    render: () => {
      const sw = [["Harar Teal", "#0B5E63", "primary"], ["Teal 900", "#073F43", "nav, hero"], ["Museum Teal", "#1FA3A6", "accents"], ["Jugol Sand", "#FBF4D8", "surfaces"], ["Gear Gold", "#F2B93B", "warning, CTA"], ["Coffee Red", "#A61B28", "danger, breach"], ["Emblem Green", "#246B30", "success"], ["Emblem Sky", "#7CC6EE", "info fills"], ["Appeal Violet", "#5B3D8F", "appeals, AI"]];
      return `<div class="page"><div class="grid" style="grid-template-columns:minmax(220px,320px) 1fr;align-items:center"><img src="${EMB}" alt="Emblem" style="width:100%"><div><h1 style="letter-spacing:.2em;color:var(--primary)">HARARI</h1><p class="muted">Public Grievance Management System — brand system</p>
        <div class="row"><img src="assets/brand/emblem-mono.svg" width="110" alt="mono"><img src="assets/brand/mark-compact.svg" width="96" alt="app icon"><img src="assets/brand/mark-compact.svg" width="48" alt=""><img src="assets/brand/mark-compact.svg" width="24" alt=""></div></div></div>
        <div class="pattern-band" style="margin:24px 0"></div>
        <h2>Palette · "Jugol"</h2><div class="grid g4">${sw.map(([n, h, u]) => `<div class="card flat" style="padding:0;overflow:hidden"><div style="height:72px;background:${h}"></div><div style="padding:10px"><b class="small">${n}</b><div class="mono xs">${h}</div><div class="xs muted">${u}</div></div></div>`).join("")}</div>
        <h2 style="margin-top:24px">Type</h2><div class="grid g2"><div class="card"><p style="font-family:var(--font-ethi);font-size:1.6rem;margin:0" lang="am">የሕዝብ ቅሬታ ማቅረቢያ</p><p class="xs muted">Noto Sans Ethiopic — Harari, Amharic</p></div><div class="card"><p style="font-size:1.6rem;margin:0" lang="om">Komii dhiyeessi</p><p class="xs muted">Noto Sans — Afaan Oromoo, English</p></div></div>
        <h2 style="margin-top:24px">Components</h2><div class="row"><button class="btn btn-primary">Primary</button><button class="btn btn-secondary">Secondary</button><button class="btn btn-gold">Call to action</button><button class="btn btn-danger">Danger</button><span class="badge b-teal">teal</span><span class="badge b-gold">at risk</span><span class="badge b-red">breached</span><span class="badge b-green">resolved</span><span class="badge b-violet">appeal</span>${prio("MVP")}${prio("v1.1")}${prio("Later")}</div>
        <div class="grid g2" style="margin-top:12px"><div class="alert a-info">${icon("info")}<span class="small">Info alert</span></div><div class="alert a-warn">${icon("alert")}<span class="small">Warning alert</span></div><div class="note-internal small"><b>INTERNAL</b> note style — never public</div><div class="receipt"><div class="code" style="font-size:1.1rem">HR7K-Q4MX-92TB-D6WP</div></div></div></div>`;
    } });
})(window);
