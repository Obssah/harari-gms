/* Area B — Native mobile app (Android-first), EFPApp-inspired but privacy-hardened. */
(function (g) {
  const { t, ta, icon, screen, date, LANGS, state } = g.GMS;
  const { app } = g.UI;

  screen({ id: "B01", area: "B", title: "Splash & language choice", prio: "MVP", frame: "app",
    notes: ["First run: pick language (native names)", "No account needed to start"],
    render: () => app(`<div style="text-align:center;padding-top:24px"><img src="${g.UI.EMB}" alt="${ta("brand.emblemAlt")}" width="150">
      <h2 style="margin-top:12px;letter-spacing:.2em;color:var(--primary)">${t("brand.region")}</h2><p class="muted small">${t("brand.system")}</p></div>
      <p style="margin-top:20px"><b>${t("lang.choose")}</b></p>
      <div class="stack">${LANGS.filter((l) => !l.flag || state.somali).map((l) => `<button class="choice ${l.code === state.lang ? "selected" : ""}" data-lang="${l.code}" style="width:100%;font:inherit;text-align:left"><b>${l.native}</b>${l.sub ? `<span class="small muted"> · ${l.sub}</span>` : ""}</button>`).join("")}</div>
      <button class="btn btn-primary btn-block" style="margin-top:16px" data-go="B02">${t("act.continue")}</button>`, { bar: false, nav: false }) });

  screen({ id: "B02", area: "B", title: "Onboarding: privacy promises", prio: "MVP", frame: "app",
    notes: ["Explains anonymity, content-free notifications, no trackers", "No third-party analytics/crash SDKs"],
    render: () => app(`<div class="tile-icon" style="width:64px;height:64px">${icon("shield")}</div><h2>${t("ob.title")}</h2>
      <div class="stack">${["ob.1", "ob.2", "ob.3", "ob.4"].map((k) => `<div class="row" style="flex-wrap:nowrap;align-items:flex-start">${icon("check")}<span class="small">${t(k)}</span></div>`).join("")}</div>
      <button class="btn btn-primary btn-block" style="margin-top:24px" data-go="B03">${t("act.continue")}</button>`, { nav: false, bar: false }) });

  screen({ id: "B03", area: "B", title: "App lock (PIN / biometric)", prio: "MVP", frame: "app",
    notes: ["Biometric or 6-digit app PIN", "Auto-lock after inactivity (configurable)", "FLAG_SECURE: no screenshots / task-switcher previews"],
    render: () => app(`<div style="text-align:center;padding-top:30px">${icon("lock")}<h2 style="margin-top:8px">${t("lock.title")}</h2><p class="small muted">${t("lock.lead")}</p>
      <div class="pin-dots"><i class="f"></i><i class="f"></i><i class="f"></i><i></i><i></i><i></i></div>
      <div class="pin-pad">${[1, 2, 3, 4, 5, 6, 7, 8, 9].map((n) => `<button aria-label="${n}">${n}</button>`).join("")}<button aria-label="${ta("lock.bio")}">${icon("finger")}</button><button>0</button><button aria-label="${ta("act.back")}" data-go="B04">⌫</button></div></div>`, { bar: false, nav: false }) });

  screen({ id: "B04", area: "B", title: "Home (one-tap hotline)", prio: "MVP", frame: "app",
    notes: ["Big actions: file, track; one-tap emergency + GMS hotline (EFPApp pattern)", "Case update cards are content-free until unlocked"],
    render: () => app(`<p class="small muted" style="margin:0">${t("app.hello")}</p><h2>${t("app.what")}</h2>
      <div class="grid" style="grid-template-columns:1fr 1fr">
        <a class="card link" href="#" data-go="B05" style="background:var(--teal-700);color:#fff;border:0">${icon("file")}<h3 style="color:#fff;margin-top:8px">${t("nav.file")}</h3></a>
        <a class="card link" href="#" data-go="B08">${icon("search")}<h3 style="margin-top:8px">${t("nav.track")}</h3></a></div>
      <a class="sos" href="#" style="margin-top:12px">${icon("phone")}<div><b>${t("app.sos")}</b><br><span class="xs">${t("app.sosD")}</span></div></a>
      <h3 style="margin-top:16px">${t("app.updates")}</h3>
      <a class="card link" href="#" data-go="B08"><div class="row between"><span class="small"><b>••••-D6WP</b><br>${t("notif.generic")}</span><span class="badge b-red">1</span></div></a>
      <a class="card link" href="#" data-go="A27" style="margin-top:8px"><b class="small">${icon("shield")} ${t("nav.rights")}</b></a>`, { tab: "home", fab: true }) });

  screen({ id: "B05", area: "B", title: "File: mobile flow (category step)", prio: "MVP", frame: "app",
    notes: ["Same API + steps as web (A02–A13), mobile layout", "Large touch targets, one question per screen", "Draft autosave + outbox"],
    render: () => app(`<div class="steps"><i class="done"></i><i class="done"></i><i class="cur"></i><i></i><i></i><i></i><i></i></div>
      <h2>${t("cat.title")}</h2><div class="stack">${["cat.delay", "cat.refusal", "cat.misconduct", "cat.land", "cat.other"].map((k, i) => `<label class="choice ${i === 0 ? "selected" : ""}"><input type="radio" name="c" ${i === 0 ? "checked" : ""}><b>${t(k)}</b></label>`).join("")}</div>
      <button class="btn btn-primary btn-block" style="margin-top:16px" data-go="B06">${t("act.continue")}</button>`, { tab: "file", title: t("nav.file"), back: "B04" }) });

  screen({ id: "B06", area: "B", title: "File: location & evidence (privacy defaults)", prio: "MVP", frame: "app",
    notes: ["Location OFF by default for anonymous; explicit opt-in", "Camera capture strips EXIF before upload", "Resumable chunked upload"],
    render: () => app(`<h2>${t("ev.title")}</h2>
      <div class="card flat"><div class="row between"><span class="small"><b>${icon("map")} ${t("when.pin")}</b><br><span class="xs muted">${t("when.pinD")}</span></span><span class="toggle" role="switch" aria-checked="false" aria-label="${ta("when.pin")}"></span></div></div>
      <div class="grid" style="grid-template-columns:1fr 1fr;margin-top:12px"><button class="btn btn-secondary">${icon("camera")} ${t("app.photo")}</button><button class="btn btn-secondary">${icon("clip")} ${t("ev.choose")}</button></div>
      <div class="file" style="margin-top:12px"><div class="ic">JPG</div><div class="grow"><b class="small">IMG_0412.jpg</b><div class="progress" style="margin-top:6px"><i style="width:40%"></i></div><div class="xs muted">${t("ev.resume")}</div></div></div>
      <div class="alert a-success" style="margin-top:12px">${icon("eyeoff")}<div class="xs">${t("app.exif")}</div></div>
      <button class="btn btn-primary btn-block" style="margin-top:16px" data-go="B07">${t("act.continue")}</button>`, { tab: "file", title: t("nav.file"), back: "B05" }) });

  screen({ id: "B07", area: "B", title: "Outbox / offline queue", prio: "MVP", frame: "app",
    notes: ["Queued submissions & messages; auto-retry with back-off", "Encrypted at rest on device"],
    render: () => app(`<div class="alert a-warn">${icon("wifioff")}<div class="small">${t("off.offlineD")}</div></div>
      <h3 style="margin-top:12px">${t("off.outbox")}</h3>
      <div class="file"><div class="ic">${icon("file")}</div><div class="grow"><b class="small">${t("cat.delay")}</b><div class="xs muted">${t("off.waiting")}</div></div><span class="badge b-gold">${t("off.queued")}</span></div>
      <div class="file" style="margin-top:8px"><div class="ic">${icon("msg")}</div><div class="grow"><b class="small">${t("cv.msgs")}</b><div class="xs muted">${t("off.waiting")}</div></div><span class="badge b-gold">${t("off.queued")}</span></div>
      <button class="btn btn-primary btn-block" style="margin-top:16px" data-go="B08">${icon("refresh")} ${t("off.retry")}</button>`, { tab: "file", title: t("off.outbox"), back: "B04" }) });

  screen({ id: "B08", area: "B", title: "My cases & tracker", prio: "MVP", frame: "app",
    notes: ["Saved receipts stored encrypted on device (optional)", "Add a receipt manually (receipt + PIN)"],
    render: () => app(`<button class="btn btn-secondary btn-block">${icon("key")} ${t("app.addReceipt")}</button>
      <div class="stack" style="margin-top:12px">
      <a class="card link" href="#" data-go="B09"><div class="row between"><div><b class="mono small">••••-D6WP</b><div class="small">${t("cat.delay")}</div></div><span class="badge b-gold">${t("st.invest")}</span></div>
        <div class="progress" style="margin-top:10px"><i style="width:55%"></i></div><p class="xs muted" style="margin:6px 0 0">${t("cv.sla", { date: date("2026-12-17T00:00:00Z") })}</p></a>
      <a class="card link" href="#" data-go="B09"><div class="row between"><div><b class="mono small">••••-71KQ</b><div class="small">${t("cat.water")}</div></div><span class="badge b-green">${t("st.action")}</span></div></a></div>`, { tab: "cases", title: t("app.tab.cases") }) });

  screen({ id: "B09", area: "B", title: "Case messages (mobile)", prio: "MVP", frame: "app",
    notes: ["Same thread as web; push notifies 'update' only", "Screen protected from screenshots"],
    render: () => app(`<div class="chat"><div class="bubble them">${t("msg.1")}<span class="meta">${t("msg.officer")}</span></div><div class="bubble me">${t("msg.2")}<span class="meta">${t("msg.you")}</span></div><div class="bubble them">${t("msg.3")}<span class="meta">${t("msg.officer")}</span></div></div>
      <div class="row" style="margin-top:16px;flex-wrap:nowrap"><input class="input" placeholder="${ta("msg.write")}"><button class="btn btn-primary" aria-label="${ta("act.send")}">${icon("send")}</button></div>
      <p class="xs muted" style="margin-top:8px">${icon("eyeoff")} ${t("app.secure")}</p>`, { tab: "cases", title: t("cv.msgs"), back: "B08" }) });

  screen({ id: "B10", area: "B", title: "Notifications (content-free)", prio: "MVP", frame: "app",
    notes: ["Push payload contains no case content — only 'update available'", "Tapping requires app unlock"],
    render: () => app(`<div class="stack">${[1, 2, 3].map((i) => `<div class="card flat"><div class="row" style="flex-wrap:nowrap;align-items:flex-start">${icon("bell")}<div><b class="small">${t("brand.appName")}</b><p class="small" style="margin:0">${t("notif.generic")}</p><span class="xs muted">${date(`2026-11-2${i}T09:00:00Z`, true)}</span></div></div></div>`).join("")}</div>`, { tab: "home", title: t("app.notifs"), back: "B04" }) });

  screen({ id: "B11", area: "B", title: "Fayda verification", prio: "v1.1", frame: "app",
    notes: ["eSignet OIDC (PKCE, private_key_jwt) via in-app browser tab", "Minimum claims; FAN/FIN not stored in clear", "Depends on relying-party onboarding lead time"],
    render: () => app(`<div style="text-align:center">${icon("finger")}<h2 style="margin-top:8px">${t("fa.title")}</h2><p class="small muted">${t("fa.lead")}</p></div>
      <div class="card"><b class="small">${t("fa.share")}</b><ul class="small"><li>${t("si.claims1")}</li><li>${t("si.claims2")}</li></ul><p class="xs muted">${t("fa.not")}</p></div>
      <button class="btn btn-primary btn-block" style="margin-top:16px">${t("si.faydaBtn")}</button>
      <button class="btn btn-ghost btn-block" data-go="B04">${t("fa.skip")}</button>`, { nav: false, title: "Fayda", back: "B12" }) });

  screen({ id: "B12", area: "B", title: "Settings & privacy", prio: "MVP", frame: "app",
    notes: ["App lock, timeout, screenshot protection, location default", "Language, calendar (EC/GC)", "Clear local data"],
    render: () => app(`<div class="card">${[["set.lock", true], ["set.shot", true], ["set.loc", false], ["np.push", true]].map(([k, on]) => `<div class="row between" style="padding:10px 0;border-bottom:1px solid var(--line);flex-wrap:nowrap"><span class="small">${t(k)}</span><span class="toggle ${on ? "on" : ""}" role="switch" aria-checked="${on}" aria-label="${ta(k)}"></span></div>`).join("")}</div>
      <div class="card" style="margin-top:12px"><div class="row between"><span class="small">${t("np.lang")}</span><b class="small">${LANGS.find((l) => l.code === state.lang).native}</b></div><div class="row between" style="margin-top:8px"><span class="small">${t("set.cal")}</span><b class="small">${state.cal === "ec" ? t("cal.ec") : t("cal.gc")}</b></div></div>
      <div class="stack" style="margin-top:12px"><a class="btn btn-secondary btn-block" href="#" data-go="B11">${icon("finger")} ${t("si.fayda")}</a><a class="btn btn-secondary btn-block" href="#" data-go="A27">${icon("shield")} ${t("nav.rights")}</a><button class="btn btn-ghost btn-block" style="color:var(--red-700)">${icon("trash")} ${t("set.clear")}</button></div>`, { tab: "more", title: t("app.tab.more") }) });
})(window);
