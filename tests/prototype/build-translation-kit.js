// Builds the Harari translator kit (JSON + XLIFF 1.2) from the English source and Amharic reference.
const fs = require('fs'), path = require('path'), vm = require('vm');
const dir = path.resolve(__dirname, '../../design/prototype/js/i18n');
const ctx = { I18N: {} }; vm.createContext(ctx);
for (const f of ['en', 'am', 'om', 'hr']) vm.runInContext(fs.readFileSync(path.join(dir, f + '.js'), 'utf8'), ctx);
const { en, am, hr } = ctx.I18N;
const out = path.resolve(__dirname, '../../docs/13-ux-design/translations'); fs.mkdirSync(out, { recursive: true });
const rows = Object.keys(en).map((k) => ({ key: k, en: en[k], am: am[k] ?? '', hr: hr[k] ?? '', status: hr[k] ? 'prefilled-needs-review' : 'todo' }));
fs.writeFileSync(path.join(out, 'hr-translation-kit.json'), JSON.stringify({ language: 'hr', name: 'Harari (ጌይ ሲናን)', script: 'Ethiopic',
  instructions: 'Fill "hr" for each key. Keep {placeholders} exactly. Use plain language. Ask the GMS team if a term is unclear. Amharic is given as reference only.', keys: rows }, null, 2));
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
fs.writeFileSync(path.join(out, 'hr.xlf'), `<?xml version="1.0" encoding="UTF-8"?>\n<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">\n <file source-language="en" target-language="hr-ET" datatype="plaintext" original="gms-ui">\n  <body>\n` +
  rows.map((r) => `   <trans-unit id="${r.key}"><source>${esc(r.en)}</source><target state="${r.hr ? 'needs-review-translation' : 'new'}">${esc(r.hr)}</target><note from="reference-am">${esc(r.am)}</note></trans-unit>`).join('\n') + '\n  </body>\n </file>\n</xliff>\n');
const cov = (d) => Math.round((Object.keys(en).filter((k) => d[k] != null).length / Object.keys(en).length) * 100);
console.log(`keys=${rows.length} coverage: am ${cov(am)}% om ${cov(ctx.I18N.om)}% hr ${cov(hr)}%`);
