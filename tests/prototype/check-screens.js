// Visit every screen × language × viewport; report console errors, overflow, missing keys, external requests.
const { chromium } = require('playwright');
const path = require('path');
(async () => {
  const base = 'file://' + path.resolve(process.argv[2]) + '/index.html';
  const langs = (process.argv[3] || 'en,am,om,hr').split(',');
  const widths = (process.argv[4] || '1366,360').split(',').map(Number);
  const b = await chromium.launch();
  const problems = []; const external = new Set(); let visits = 0;
  for (const w of widths) {
    const ctx = await b.newContext({ viewport: { width: w, height: 900 } });
    const p = await ctx.newPage();
    p.on('console', m => { if (m.type() === 'error') problems.push(`[${w}] console: ${m.text()}`); });
    p.on('pageerror', e => problems.push(`[${w}] pageerror: ${e.message}`));
    p.on('request', r => { if (!r.url().startsWith('file:') && !r.url().startsWith('data:')) external.add(r.url()); });
    await p.goto(base + '#/en/A01'); await p.waitForTimeout(300);
    const ids = await p.evaluate(() => GMS.SCREENS.map(s => s.id));
    for (const lang of langs) for (const id of ids) {
      await p.evaluate(([l, i]) => { location.hash = `#/${l}/${i}`; }, [lang, id]);
      await p.waitForTimeout(25); visits++;
      const r = await p.evaluate(() => ({
        overflow: document.documentElement.scrollWidth - window.innerWidth,
        missing: [...document.querySelectorAll('#stage .i18n-missing')].map(e => e.title || e.textContent).slice(0, 5),
        raw: /⟦|\{\w+\}/.test([...document.querySelectorAll('#stage > div[lang]')].map(e=>e.innerText).join(' ')),
        err: document.querySelector('#stage .alert.a-danger')?.innerText.includes('is not') ? 'render error' : '',
      }));
      if (r.overflow > 1) problems.push(`[${w}] ${lang}/${id} horizontal overflow ${r.overflow}px`);
      if (r.missing.length && !['C','D'].includes(id[0])) problems.push(`[${w}] ${lang}/${id} missing: ${r.missing.join(' | ')}`);
      if (r.raw) problems.push(`[${w}] ${lang}/${id} raw key/placeholder visible`);
      if (r.err) problems.push(`[${w}] ${lang}/${id} ${r.err}`);
    }
    await ctx.close();
  }
  await b.close();
  console.log(`visits=${visits} screens*langs*widths; problems=${problems.length}; external requests=${external.size}`);
  console.log([...new Set(problems)].slice(0, 60).join('\n'));
  if (external.size) console.log('EXTERNAL:', [...external].join('\n'));
  if (problems.length || external.size) process.exitCode = 1;
})().catch(e => { console.error(e); process.exit(1); });
