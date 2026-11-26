/* Ethiopian (Ge'ez) calendar display helpers. Storage is always UTC ISO-8601; this is display only.
   Algorithm: Julian Day Number conversion (Amete Mihret epoch, JDN 1723856). */
(function (g) {
  function gregToJdn(y, m, d) {
    const a = Math.floor((14 - m) / 12), yy = y + 4800 - a, mm = m + 12 * a - 3;
    return d + Math.floor((153 * mm + 2) / 5) + 365 * yy + Math.floor(yy / 4) - Math.floor(yy / 100) + Math.floor(yy / 400) - 32045;
  }
  function jdnToEth(jdn) {
    const r = (jdn - 1723856) % 1461;
    const n = (r % 365) + 365 * Math.floor(r / 1460);
    const year = 4 * Math.floor((jdn - 1723856) / 1461) + Math.floor(r / 365) - Math.floor(r / 1460);
    return { y: year, m: Math.floor(n / 30) + 1, d: (n % 30) + 1 };
  }
  function toEthiopian(date) {
    return jdnToEth(gregToJdn(date.getUTCFullYear(), date.getUTCMonth() + 1, date.getUTCDate()));
  }
  const MONTHS = {
    geez: ["መስከረም", "ጥቅምት", "ኅዳር", "ታኅሣሥ", "ጥር", "የካቲት", "መጋቢት", "ሚያዝያ", "ግንቦት", "ሰኔ", "ሐምሌ", "ነሐሴ", "ጳጉሜን"],
    om: ["Fulbaana", "Onkoloolessa", "Sadaasa", "Muddee", "Amajjii", "Guraandhala", "Bitootessa", "Ebla", "Caamsaa", "Waxabajjii", "Adoolessa", "Hagayya", "Qaammee"],
    en: ["Meskerem", "Tikimt", "Hidar", "Tahsas", "Tir", "Yekatit", "Megabit", "Miyazya", "Ginbot", "Sene", "Hamle", "Nehase", "Pagume"],
  };
  const GREG = {
    en: ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"],
    om: ["Ama", "Gur", "Bit", "Elb", "Cam", "Wax", "Ado", "Hag", "Ful", "Onk", "Sad", "Mud"],
    geez: ["ጃንዩ", "ፌብሩ", "ማርች", "ኤፕሪ", "ሜይ", "ጁን", "ጁላይ", "ኦገስ", "ሴፕቴ", "ኦክቶ", "ኖቬም", "ዲሴም"],
  };
  function monthsFor(lang) { return lang === "am" || lang === "hr" ? "geez" : lang === "om" ? "om" : "en"; }
  /** format(isoString, lang, cal) — cal: "ec" | "gc" */
  function format(iso, lang, cal, withTime) {
    const d = new Date(iso);
    const set = monthsFor(lang);
    let s;
    if (cal === "gc") s = `${d.getUTCDate()} ${GREG[set][d.getUTCMonth()]} ${d.getUTCFullYear()}`;
    else { const e = toEthiopian(d); s = `${MONTHS[set][e.m - 1]} ${e.d}, ${e.y}`; if (cal === "ec") s += set === "en" ? " EC" : set === "om" ? " ALI" : " ዓ.ም."; }
    if (withTime) {
      // East Africa Time display (UTC+3). Ethiopian local 12-hour clock offered as a later enhancement.
      const t = new Date(d.getTime() + 3 * 3600e3);
      s += ` · ${String(t.getUTCHours()).padStart(2, "0")}:${String(t.getUTCMinutes()).padStart(2, "0")}`;
    }
    return s;
  }
  g.EthCal = { toEthiopian, format, MONTHS };
})(window);
