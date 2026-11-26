/* Prototype shell: screen navigator, toolbar (language, calendar, device, theme, QA), frames. */
(function (g) {
  const G = g.GMS, { state, SCREENS, AREAS, LANGS, icon } = G;

  function navHtml(filter) {
    const f = (filter || "").toLowerCase();
    return Object.entries(AREAS).map(([k, label]) => {
      const items = SCREENS.filter((s) => s.area === k && (!f || (s.id + " " + s.title).toLowerCase().includes(f)));
      if (!items.length) return "";
      return `<details open><summary>${label} <span class="count">${items.length}</span></summary><ol>${items.map((s) => `<li><a href="#/${state.lang}/${s.id}" data-go="${s.id}" ${s.id === G.current ? 'aria-current="page"' : ""}><span class="sid">${s.id}</span><span style="flex:1">${s.title}</span>${g.UI.prio(s.prio)}</a></li>`).join("")}</ol></details>`;
    }).join("");
  }

  function frame(s, inner) {
    const urlPath = `gms.harari.gov.et/${state.lang}/${s.id.toLowerCase()}`;
    const fr = s.frame === "web" ? (state.device === "phone" ? "phone" : "desktop") : s.frame;
    if (fr === "phone" || fr === "app") return `<div class="frame-phone"><div class="screen"><div class="statusbar"><span>9:41</span><span>3G ▂▄▆ · 61%</span></div>${inner}</div></div>`;
    if (fr === "console") return `<div class="frame-desktop" style="max-width:1280px"><div class="chrome"><i></i><i></i><i></i><span class="url">staff.gms.harari.gov.et/${s.id.toLowerCase()}</span></div>${inner}</div>`;
    if (fr === "paper") return `<div class="frame-paper">${inner}</div>`;
    if (fr === "chat") return `<div class="frame-chat">${inner}</div>`;
    return `<div class="frame-desktop"><div class="chrome"><i></i><i></i><i></i><span class="url">${urlPath}</span></div>${inner}</div>`;
  }

  function render() {
    const id = G.parseHash();
    const s = SCREENS.find((x) => x.id === id) || SCREENS[0];
    G.current = s.id;
    const L = LANGS.find((l) => l.code === state.lang) || LANGS[3];
    document.documentElement.lang = state.lang === "hr" ? "hr-ET" : state.lang;
    document.documentElement.dataset.theme = state.theme;
    document.body.classList.toggle("qa", state.qa);
    const idx = SCREENS.indexOf(s);
    const prev = SCREENS[idx - 1], next = SCREENS[idx + 1];
    let inner;
    try { inner = s.render(); } catch (e) { inner = `<div class="alert a-danger">${e.message}</div>`; console.error(e); }
    document.getElementById("nav-list").innerHTML = navHtml(document.getElementById("nav-filter").value);
    document.getElementById("tb-title").innerHTML = `${s.id} · ${s.title} ${g.UI.prio(s.prio)}<small>${AREAS[s.area]}</small>`;
    document.getElementById("stage").innerHTML = `
      ${L.draft && ["A", "B", "E"].includes(s.area) ? `<div class="draft-ribbon">${icon("alert")} ${L.fallback ? `${L.native} (${L.sub}): Harari text is supplied by the client's native translators (translation kit in docs). Until then, untranslated text falls back to Amharic, which uses the same Ge'ez script. Turn on Translation QA to highlight fallbacks.` : `${L.native}: draft translation, to be validated by native-speaker translators before publication.`}</div>` : ""}
      <aside class="annot" aria-label="design notes"><b>Design notes</b><ul>${(s.notes || []).map((n) => `<li>${n}</li>`).join("")}</ul></aside>
      <div lang="${state.lang === "hr" ? "hr-ET" : state.lang}" ${L.ethi ? 'style="font-family:var(--font-ethi);line-height:var(--lh-ethi)"' : ""}>${frame(s, inner)}</div>
      <div class="row between" style="max-width:1180px;margin:16px auto 0">
        ${prev ? `<a class="btn btn-ghost btn-sm" href="#/${state.lang}/${prev.id}">${icon("back")} ${prev.id} ${prev.title}</a>` : "<span></span>"}
        ${next ? `<a class="btn btn-ghost btn-sm" href="#/${state.lang}/${next.id}">${next.id} ${next.title} ${icon("arrow")}</a>` : ""}</div>`;
    a11yWire(document.getElementById("stage"));
    for (const [k, v] of Object.entries({ "tb-lang": state.lang, "tb-cal": state.cal, "tb-device": state.device, "tb-theme": state.theme })) document.getElementById(k).value = v;
    document.getElementById("tb-qa").checked = state.qa;
    document.getElementById("tb-so").checked = state.somali;
    document.title = `${s.id} ${s.title} — Harari GMS prototype`;
    window.scrollTo(0, 0);
  }

  /** Component contract (mirrors the production component library): every field label is bound to its
      control, and tab strips expose tab semantics. Done here so screen templates stay short. */
  let uid = 0;
  function a11yWire(root) {
    root.querySelectorAll(".field").forEach((f) => {
      const lab = f.querySelector(":scope > label, :scope > .label");
      const ctl = f.querySelector("input, select, textarea");
      if (!lab || !ctl) return;
      if (lab.tagName === "LABEL" && !lab.htmlFor && !lab.contains(ctl)) { ctl.id = ctl.id || `f${++uid}`; lab.htmlFor = ctl.id; }
      else if (!ctl.getAttribute("aria-label") && !ctl.id) { ctl.setAttribute("aria-label", lab.textContent.trim()); }
    });
    root.querySelectorAll("select:not([aria-label]):not([id])").forEach((s) => { const h = s.closest(".field, label, .row"); s.setAttribute("aria-label", (h && h.querySelector("label, .label, b, span")?.textContent.trim()) || "Choose"); });
    root.querySelectorAll("input:not([type=checkbox]):not([type=radio]):not([aria-label]), textarea:not([aria-label])").forEach((i) => { if (!i.labels || !i.labels.length) i.setAria = i.setAttribute("aria-label", i.placeholder || i.closest(".card")?.querySelector("h3, label, b")?.textContent.trim() || "Text"); });
    root.querySelectorAll(".tabs").forEach((t) => { t.setAttribute("role", "tablist"); t.querySelectorAll("button, a").forEach((b) => { b.setAttribute("role", "tab"); if (!b.hasAttribute("aria-selected")) b.setAttribute("aria-selected", "false"); }); });
  }

  function init() {
    const sel = document.getElementById("tb-lang");
    sel.innerHTML = LANGS.map((l) => `<option value="${l.code}">${l.native}${l.draft ? " (draft)" : ""}${l.flag ? " (flag)" : ""}</option>`).join("");
    document.getElementById("nav-filter").addEventListener("input", () => { document.getElementById("nav-list").innerHTML = navHtml(document.getElementById("nav-filter").value); });
    const bind = (id, key, isCheck) => document.getElementById(id).addEventListener("change", (e) => { state[key] = isCheck ? e.target.checked : e.target.value; G.save(); if (key === "lang") G.go(G.current); else render(); });
    bind("tb-lang", "lang"); bind("tb-cal", "cal"); bind("tb-device", "device"); bind("tb-theme", "theme"); bind("tb-qa", "qa", true); bind("tb-so", "somali", true);
    document.querySelector(".menu-btn").addEventListener("click", () => document.querySelector(".shell").classList.toggle("nav-open"));
    document.addEventListener("click", (e) => {
      const langBtn = e.target.closest("[data-lang]");
      if (langBtn) { e.preventDefault(); state.lang = langBtn.dataset.lang; G.save(); G.go(G.current); return; }
      const a = e.target.closest("[data-go]");
      if (a) { e.preventDefault(); document.querySelector(".shell").classList.remove("nav-open"); G.go(a.dataset.go); return; }
      if (e.target.closest(".frame-desktop a[href='#'], .frame-phone a[href='#'], .frame-paper a[href='#']")) e.preventDefault();
    });
    window.addEventListener("hashchange", render);
    if (!location.hash) location.hash = `#/${state.lang}/A01`; else render();
  }
  document.addEventListener("DOMContentLoaded", init);
})(window);
