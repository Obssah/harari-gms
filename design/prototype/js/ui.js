/* Shared layout wrappers: citizen site chrome, native-app chrome, staff/admin console chrome. */
(function (g) {
  const { t, icon, state, LANGS } = g.GMS;
  const EMB = "assets/brand/emblem-full.svg";

  function langSwitch() {
    return `<div class="lang-switch" role="group" aria-label="${g.GMS.ta("lang.choose")}">
      ${LANGS.filter((l) => !l.flag || state.somali).map((l) => `<button data-lang="${l.code}" lang="${l.code === "hr" ? "hr" : l.code}" aria-pressed="${l.code === state.lang}">${l.native}${l.sub ? ` · ${l.sub}` : ""}</button>`).join("")}
    </div>`;
  }

  /** Citizen website chrome (header, language switcher, hotline, footer). */
  function site(body, o = {}) {
    return `${langSwitch()}
    <header class="site-header"><div class="inner">
      <a href="#" data-go="A01" aria-label="${g.GMS.ta("nav.home")}"><img src="${EMB}" alt="${g.GMS.ta("brand.emblemAlt")}"></a>
      <div class="wm"><b>${t("brand.region")}</b><span>${t("brand.system")}</span></div>
      <nav aria-label="primary">
        <a href="#" data-go="A02">${t("nav.file")}</a>
        <a href="#" data-go="A16">${t("nav.track")}</a>
        <a href="#" data-go="A27">${t("nav.rights")}</a>
      </nav>
      <button class="mnav" aria-label="${g.GMS.ta("nav.home")}">${icon("menu")}</button>
    </div></header>
    ${o.hotline === false ? "" : `<div class="hotline">${icon("phone")}<span>${t("hotline.text")}</span> <a href="#" data-go="A02b"><b>${t("hotline.link")}</b></a></div>`}
    <main id="main">${body}</main>
    <div class="pattern-band" aria-hidden="true"></div>
    <footer class="site-footer"><div class="row between">
      <div class="row"><img src="${EMB}" alt="" width="40" style="background:#fff;border-radius:50%"><div><b>${t("brand.office")}</b><br><span class="xs">${t("footer.tag")}</span></div></div>
      <div class="row small"><a href="#" data-go="A27">${t("nav.rights")}</a> · <a href="#" data-go="A28">${t("nav.stats")}</a> · <a href="#" data-go="A29">${t("nav.help")}</a> · <a href="#" data-go="A29">${t("nav.a11y")}</a></div>
    </div><p class="xs" style="margin-top:12px;opacity:.8">${t("footer.privacy")}</p></footer>`;
  }

  /** Progress header for the filing wizard. */
  function wizard(step, total, title) {
    const bars = Array.from({ length: total }, (_, i) => `<i class="${i < step - 1 ? "done" : i === step - 1 ? "cur" : ""}"></i>`).join("");
    return `<div class="steps" aria-hidden="true">${bars}</div><p class="xs muted" style="margin:0 0 4px">${t("wiz.step", { n: step, total })} · ${icon("check")} ${t("wiz.saved")}</p><h1>${title}</h1>`;
  }

  /** Native app chrome. */
  function app(body, o = {}) {
    const nav = o.nav === false ? "" : `<nav class="bottomnav" aria-label="app">
      <a href="#" data-go="B04" class="${o.tab === "home" ? "on" : ""}">${icon("home")}${t("app.tab.home")}</a>
      <a href="#" data-go="B05" class="${o.tab === "file" ? "on" : ""}">${icon("file")}${t("app.tab.file")}</a>
      <a href="#" data-go="B08" class="${o.tab === "cases" ? "on" : ""}">${icon("list")}${t("app.tab.cases")}</a>
      <a href="#" data-go="B12" class="${o.tab === "more" ? "on" : ""}">${icon("gear")}${t("app.tab.more")}</a></nav>`;
    const bar = o.bar === false ? "" : `<div class="appbar">${o.back ? `<button class="ab-btn" data-go="${o.back}" aria-label="${g.GMS.ta("act.back")}">${icon("back")}</button>` : `<img src="assets/brand/mark-compact.svg" alt="" width="32" height="32" style="border-radius:8px">`}<h2>${o.title || t("brand.appName")}</h2><span class="spacer"></span>${o.action || ""}</div>`;
    return `${bar}<div class="app-body">${body}</div>${o.fab ? `<a class="fab" href="#" data-go="B05" aria-label="${g.GMS.ta("nav.file")}">${icon("file")}</a>` : ""}${nav}`;
  }

  /* ---------- staff/admin console ---------- */
  const STAFF_NAV = [
    ["grp", "Work"], ["C02", "home", "My work"], ["C03", "inbox", "Queues", 14], ["C04", "search", "Search"],
    ["C05", "file", "Case workspace"], ["C14", "users", "Assisted filing"],
    ["grp", "Oversight"], ["C17", "chart", "Executive dashboard"], ["C18", "building", "Office scorecards"],
    ["C16", "flag", "Root causes"], ["C19", "file", "Reports"],
    ["grp", "Assurance"], ["C20", "hash", "Audit log"], ["C21", "shield", "Data protection (DPO)"],
  ];
  const ADMIN_NAV = [
    ["grp", "Organisation"], ["D01", "building", "Org directory"], ["D02", "map", "Geography"], ["D11", "users", "Users & roles"], ["D12", "refresh", "Joiners / leavers"],
    ["grp", "Case configuration"], ["D03", "list", "Categories"], ["D04", "file", "Form builder"], ["D05", "clock", "SLA policies"], ["D06", "up", "Escalation ladders"], ["D07", "cal", "Holiday calendar"], ["D09", "link", "Referral directory"], ["D10", "trash", "Retention"],
    ["grp", "Content & channels"], ["D08", "msg", "Templates"], ["D14", "globe", "Translations"], ["D16", "sms", "Channels"],
    ["grp", "Platform"], ["D13", "flag", "Feature flags"], ["D15", "ai", "AI governance"], ["D17", "hash", "Audit integrity"], ["D18", "db", "System health"],
  ];
  function consoleWrap(body, o = {}) {
    const navDef = o.admin ? ADMIN_NAV : STAFF_NAV;
    const side = navDef.map((n) => n[0] === "grp" ? `<div class="grp">${n[1]}</div>` :
      `<a href="#" data-go="${n[0]}" class="${o.on === n[0] ? "on" : ""}"><span>${icon(n[1])} ${n[2]}</span>${n[3] ? `<span class="n">${n[3]}</span>` : ""}</a>`).join("");
    const who = o.who || (o.admin ? "S. Abdullahi · System administrator" : "M. Yusuf · Case handler, Land Bureau desk");
    return `<div class="console">
      <aside class="side" aria-label="console navigation">
        <div class="who"><img src="${EMB}" alt=""><div><b>HARARI GMS</b><span>${o.admin ? "Admin console" : "Staff console"}</span></div></div>
        ${side}
        ${o.admin ? `<div class="grp">Switch</div><a href="#" data-go="C02"><span>${icon("inbox")} Staff console</span></a>` : `<div class="grp">Switch</div><a href="#" data-go="D01"><span>${icon("gear")} Admin console</span></a>`}
      </aside>
      <div class="content">
        <div class="topbar">
          <div class="search"><input class="input" style="min-height:38px;padding:7px 12px" placeholder="Search case ID, receipt suffix, office, keyword…" aria-label="Search"></div>
          <span class="spacer"></span>
          <span class="badge b-green">${icon("shield")} MFA · passkey</span>
          <span class="badge b-grey">${icon("cal")} ${g.GMS.date("2026-11-26T09:00:00Z")}</span>
          <span class="badge b-teal">${icon("bell")} 3</span>
          <span class="small"><b>${who}</b></span>
        </div>
        <div class="body">${body}</div>
      </div>
    </div>`;
  }

  function sla(k, v, cls) { return `<div class="sla ${cls || ""}"><span class="k">${k}</span><span class="v">${v}</span></div>`; }
  function prio(p) { return `<span class="prio ${p === "MVP" ? "p-mvp" : p === "v1.1" ? "p-v11" : "p-later"}">${p}</span>`; }

  g.UI = { site, wizard, app, consoleWrap, sla, prio, EMB, langSwitch };
})(window);
