/* Harari GMS clickable prototype — core: state, i18n, router, registry, icons.
   Classic scripts (no modules) so the prototype opens straight from file:// with no server and no network. */
(function (g) {
  const LANGS = [
    { code: "hr", native: "ሐረሪ", sub: "ጌይ ሲናን", draft: true, ethi: true, fallback: "am" },
    { code: "om", native: "Afaan Oromoo", draft: true },
    { code: "am", native: "አማርኛ", ethi: true },
    { code: "en", native: "English" },
    { code: "so", native: "Soomaali", flag: true, draft: true },
  ];
  const state = {
    lang: "en", cal: "ec", device: "phone", theme: "light", qa: false, somali: false,
  };
  try { Object.assign(state, JSON.parse(localStorage.getItem("gms-proto") || "{}")); } catch (e) { /* storage may be blocked */ }
  function save() { try { localStorage.setItem("gms-proto", JSON.stringify(state)); } catch (e) { /* ignore */ } }

  g.I18N = g.I18N || {};
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  function fill(s, vars) { return vars ? s.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? vars[k] : m)) : s; }
  /** Resolution chain: current language → its fallback (Harari → Amharic, same Ge'ez script) → English. */
  function resolve(key) {
    const L = state.lang, meta = LANGS.find((l) => l.code === L) || {};
    const d = g.I18N[L] || {};
    if (d[key] != null) return { v: d[key], how: meta.draft ? "draft" : "ok" };
    if (meta.fallback && (g.I18N[meta.fallback] || {})[key] != null) return { v: g.I18N[meta.fallback][key], how: "fallback" };
    if ((g.I18N.en || {})[key] != null) return { v: g.I18N.en[key], how: L === "en" ? "ok" : "missing" };
    return { v: "⟦" + key + "⟧", how: "missing" };
  }
  /** t(key) → HTML-safe text in current language; marks drafts/fallbacks for Translation-QA mode. */
  function t(key, vars) {
    const r = resolve(key), v = esc(fill(r.v, vars));
    if (r.how === "ok") return v;
    if (r.how === "missing") return `<span class="i18n-missing" title="missing ${state.lang}: ${key}">${v}</span>`;
    if (!state.qa) return v;
    return `<span class="i18n-${r.how}" title="${r.how}: ${key}">${v}</span>`;
  }
  /** ta(key) → plain text (for attributes). */
  function ta(key, vars) { return esc(fill(resolve(key).v, vars)); }
  function date(iso, withTime) { return EthCal.format(iso, state.lang, state.cal, withTime); }
  function missingReport() {
    const en = Object.keys(g.I18N.en || {});
    return LANGS.filter((l) => !l.flag || state.somali).map((l) => {
      const d = g.I18N[l.code] || {};
      const miss = en.filter((k) => d[k] == null);
      return { code: l.code, total: en.length, done: en.length - miss.length, miss };
    });
  }

  /* ---------- registry ---------- */
  const SCREENS = [];
  const AREAS = {
    A: "A · Citizen web portal (PWA)", B: "B · Mobile app (Android-first)", C: "C · Staff case console",
    D: "D · Admin console", E: "E · Channels & outputs", Z: "Z · Design system",
  };
  function screen(def) { SCREENS.push(def); }

  /* ---------- icons (24px stroke) ---------- */
  const P = {
    file: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    shield: '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
    phone: '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
    lock: '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    users: '<circle cx="9" cy="8" r="3.5"/><path d="M2 20a7 7 0 0 1 14 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M22 20a7 7 0 0 0-4-6.3"/>',
    upload: '<path d="M12 16V4m-5 5 5-5 5 5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/>',
    check: '<path d="m5 12 5 5 9-10"/>',
    alert: '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17.5v.5"/>',
    info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
    msg: '<path d="M4 5h16v11H9l-5 4z"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    chart: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    gear: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
    home: '<path d="m3 11 9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
    inbox: '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
    bell: '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
    mic: '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/>',
    map: '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
    eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    eyeoff: '<path d="M3 3l18 18M10.6 6.1A10 10 0 0 1 12 6c6.5 0 10 6 10 6a17 17 0 0 1-3.2 3.9M6.6 6.6C3.8 8.4 2 12 2 12s3.5 7 10 7a9.6 9.6 0 0 0 5.4-1.6"/>',
    download: '<path d="M12 4v12m-5-5 5 5 5-5M4 20h16"/>',
    globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
    scale: '<path d="M12 4v16M7 20h10M5 7h14"/><path d="m5 7-3 6a3 3 0 0 0 6 0zM19 7l-3 6a3 3 0 0 0 6 0z"/>',
    arrow: '<path d="M5 12h14m-6-6 6 6-6 6"/>',
    back: '<path d="M19 12H5m6-6-6 6 6 6"/>',
    star: '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z"/>',
    refresh: '<path d="M20 11a8 8 0 0 0-14.9-3M4 4v4h4M4 13a8 8 0 0 0 14.9 3M20 20v-4h-4"/>',
    key: '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3M14 9l2 2"/>',
    building: '<path d="M4 21V5l8-3 8 3v16M9 21v-5h6v5M8 8h2M14 8h2M8 12h2M14 12h2"/>',
    flag: '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
    sparkles: '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
    clip: '<path d="m20 11-8.5 8.5a5 5 0 0 1-7-7L13 4a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L14 7"/>',
    cal: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    filter: '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>',
    menu: '<path d="M3 6h18M3 12h18M3 18h18"/>',
    list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
    wifioff: '<path d="M3 3l18 18M8.5 16.5a5 5 0 0 1 7 0M5 13a10 10 0 0 1 5-2.7M2 9.5a15 15 0 0 1 4.6-2.8M19 13a10 10 0 0 0-2-1.4M22 9.5A15 15 0 0 0 12 5.5"/><circle cx="12" cy="20" r="1"/>',
    finger: '<path d="M12 11v3a8 8 0 0 1-2 5M8 21a12 12 0 0 0 2-7v-3a2 2 0 0 1 4 0v1M16 21a20 20 0 0 0 .9-6M5 17a14 14 0 0 0 1-5 6 6 0 0 1 9.7-4.7M19 15.5a20 20 0 0 0 .5-3.5 7.5 7.5 0 0 0-.6-3"/>',
    camera: '<path d="M4 7h4l2-3h4l2 3h4v13H4z"/><circle cx="12" cy="13" r="4"/>',
    send: '<path d="M4 12 21 3l-6 18-3-8z"/>',
    tg: '<path d="m3 11 18-7-3 16-6-4-3 3v-5l9-7-11 6z"/>',
    sms: '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 10h.01M12 10h.01M16 10h.01"/>',
    hand: '<path d="M8 13V5a1.5 1.5 0 0 1 3 0v6M11 10V4a1.5 1.5 0 0 1 3 0v6M14 10V5a1.5 1.5 0 0 1 3 0v8a7 7 0 0 1-7 7 6 6 0 0 1-5-3l-2.5-4.5a1.5 1.5 0 0 1 2.5-1.6L8 13"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
    merge: '<path d="M6 3v6a6 6 0 0 0 6 6h6M6 21v-6M15 12l3 3-3 3"/>',
    up: '<path d="M12 19V5m-6 6 6-6 6 6"/>',
    print: '<path d="M7 9V3h10v6M7 17H4v-7h16v7h-3M7 14h10v7H7z"/>',
    copy: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
    smile: '<circle cx="12" cy="12" r="9"/><path d="M8 14a5 5 0 0 0 8 0M9 9.5h.01M15 9.5h.01"/>',
    hash: '<path d="M5 9h15M4 15h15M10 3 8 21M16 3l-2 18"/>',
    db: '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M5 7l1 13h12l1-13M9 7V4h6v3"/>',
    ai: '<rect x="4" y="6" width="16" height="13" rx="3"/><path d="M12 2v4M9 12h.01M15 12h.01M9 16h6"/>',
  };
  function icon(name, cls) { return `<svg class="icon ${cls || ""}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${P[name] || ""}</svg>`; }

  /* ---------- router ---------- */
  function parseHash() {
    const m = location.hash.match(/^#\/(\w{2})\/([\w-]+)/);
    if (m) { state.lang = m[1]; return m[2]; }
    return "A01";
  }
  let current = "A01";
  function go(id, lang) {
    if (lang) state.lang = lang;
    location.hash = `#/${state.lang}/${id}`;
  }

  g.GMS = { state, save, t, ta, esc, date, icon, screen, SCREENS, AREAS, LANGS, go, parseHash, missingReport,
    get current() { return current; }, set current(v) { current = v; } };
})(window);
