const { chromium } = require('playwright'); const fs = require('fs');
const axeSrc = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1366, height: 900 } });
  await p.goto('file://' + require('path').resolve(__dirname, '../../design/prototype/index.html') + '#/en/A01'); await p.waitForTimeout(300);
  await p.addScriptTag({ content: axeSrc });
  const ids = await p.evaluate(() => GMS.SCREENS.map(s => s.id)); const agg = {};
  for (const lang of (process.argv[2] || 'en').split(',')) for (const id of ids) {
    await p.evaluate(([l, i]) => { location.hash = `#/${l}/${i}`; }, [lang, id]); await p.waitForTimeout(30);
    const r = await p.evaluate(async () => (await axe.run('#stage', { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] })).violations.map(v => ({ id: v.id, n: v.nodes.length, ex: v.nodes[0].html.slice(0, 120) })));
    for (const v of r) { agg[v.id] = agg[v.id] || { n: 0, screens: new Set(), ex: v.ex }; agg[v.id].n += v.n; agg[v.id].screens.add(lang + '/' + id); }
  }
  for (const [k, v] of Object.entries(agg)) console.log(k, v.n, [...v.screens].slice(0, 8).join(','), '\n   e.g.', v.ex);
  if (!Object.keys(agg).length) console.log('axe: 0 violations'); else process.exitCode = 1; await b.close(); })().catch(e => { console.error(e); process.exit(1); });
