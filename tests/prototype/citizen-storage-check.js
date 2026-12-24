// TM-9.2 in Chromium (threat model §9; ADR-0021; issue #1038): the citizen site's own scripts,
// public/js/citizen.js and public/sw.js, keep no receipt, PIN or draft on the device.
//
// A small server on 127.0.0.1 (a secure context, so the service worker runs) serves the real
// scripts, stylesheet, fonts and emblem from public/, an offline page per language, and two synthetic
// pages shaped as the Laravel ones are: a receipt page and the track form, both sent with the
// headers App\Http\Middleware\NoStore sends, as Symfony writes them (CitizenNoStoreRoutesTest
// holds the two to each other). The browser then:
//   1. opens the receipt page and lets the service worker install;
//   2. fills the track form, loses the connection and sends it: citizen.js holds it on the page;
//   3. gets the connection back: the form goes, and the case page opens;
//   4. opens a page with no connection: the service worker shows the offline page.
// Then nothing may hold the receipt or the PIN: not localStorage, sessionStorage, IndexedDB,
// cookies or the Cache Storage (which may hold only the offline pages and the site's own files),
// and not one file of the browser profile on disk once the browser is closed.
const { chromium } = require('playwright');
const http = require('http');
const fs = require('fs');
const os = require('os');
const path = require('path');

const root = path.resolve(__dirname, '../..');
const RECEIPT = '7KQ2-M9XD-4TPA-HW3C-QF8N';
const PIN = '492107';
const STORY = 'Synthetic test words 5c1e9a, never a real case';
const LOCALES = ['har', 'om', 'am', 'en'];
const NO_STORE = { 'Cache-Control': 'max-age=0, no-store, private', Pragma: 'no-cache' };
const FILES = {
  '/js/citizen.js': 'text/javascript',
  '/sw.js': 'text/javascript',
  '/css/citizen.css': 'text/css',
  '/fonts/noto-sans-ethiopic-ethiopic-400-normal.woff2': 'font/woff2',
  '/fonts/noto-sans-ethiopic-ethiopic-700-normal.woff2': 'font/woff2',
  '/fonts/noto-sans-latin-400-normal.woff2': 'font/woff2',
  '/fonts/noto-sans-latin-700-normal.woff2': 'font/woff2',
  '/img/emblem.svg': 'image/svg+xml',
};
// As resources/views/components/citizen/layout.blade.php loads the script.
const SCRIPT = '<script src="/js/citizen.js" defer data-sw="/sw.js?locales=' + LOCALES.join(',')
  + '&amp;default=am" data-waiting="Waiting for a connection" data-sending="Sending" data-busy="Sending…" data-left=":count left"></script>';
const page = (body) => '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>GMS</title>'
  + '<link rel="stylesheet" href="/css/citizen.css">' + SCRIPT + '</head><body><main>' + body + '</main></body></html>';

const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  if (req.method === 'GET' && FILES[url.pathname]) {
    res.writeHead(200, { 'Content-Type': FILES[url.pathname] });
    res.end(fs.readFileSync(path.join(root, 'public', url.pathname)));
  } else if (req.method === 'GET' && LOCALES.some((l) => url.pathname === `/${l}/offline`)) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(page('<h1>No connection</h1><p>Emergency 991</p>'));
  } else if (req.method === 'GET' && url.pathname === '/en/receipt') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', ...NO_STORE });
    res.end(page(`<h1>Your receipt</h1><p data-filing="receipt">${RECEIPT}</p><p>PIN ${PIN}</p><a href="/en/track">Track</a>`));
  } else if (req.method === 'GET' && url.pathname === '/en/track') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', ...NO_STORE });
    res.end(page('<form class="form" method="post" action="/en/track">'
      + '<input id="receipt" name="receipt" type="text" autocomplete="off">'
      + '<input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="off">'
      + '<textarea id="story" name="story" maxlength="2000"></textarea>'
      + '<button type="submit">Open</button></form>'));
  } else if (req.method === 'POST' && url.pathname === '/en/track') {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const form = new URLSearchParams(body);
      res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', ...NO_STORE });
      res.end(page(form.get('receipt') === RECEIPT && form.get('pin') === PIN
        ? `<h1 data-case="opened">Your case</h1><p>${RECEIPT}</p><p>${form.get('story')}</p>`
        : '<h1>Not found</h1>'));
    });
  } else {
    res.writeHead(404, { 'Content-Type': 'text/plain' });
    res.end('not found');
  }
});

// Every file under the profile that holds one of the secrets, as text or as UTF-16.
function findIn(dir, needles) {
  const found = [];
  const walk = (d) => {
    for (const entry of fs.readdirSync(d, { withFileTypes: true })) {
      const p = path.join(d, entry.name);
      if (entry.isDirectory()) {
        walk(p);
      } else if (entry.isFile()) {
        const bytes = fs.readFileSync(p);
        for (const n of needles) {
          if (bytes.includes(Buffer.from(n, 'utf8')) || bytes.includes(Buffer.from(n, 'utf16le'))) {
            found.push(`${path.relative(dir, p)} holds ${n === PIN ? 'the PIN' : n === RECEIPT ? 'the receipt' : 'the words'}`);
          }
        }
      }
    }
  };
  walk(dir);
  return found;
}

(async () => {
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'gms-storage-'));
  const problems = [];
  const context = await chromium.launchPersistentContext(profile, { serviceWorkers: 'allow' });
  const tab = context.pages()[0] || await context.newPage();
  tab.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`));

  // 1. The receipt page, and the service worker it installs.
  await tab.goto(`${origin}/en/receipt`);
  await tab.evaluate(() => navigator.serviceWorker.ready.then(() => true));
  await tab.reload();
  if (!await tab.evaluate(() => Boolean(navigator.serviceWorker.controller))) problems.push('the service worker did not take the page');

  // 2. The track form, sent with no connection: held on the page.
  await tab.goto(`${origin}/en/track`);
  await tab.fill('#receipt', RECEIPT);
  await tab.fill('#pin', PIN);
  await tab.fill('#story', STORY);
  await context.setOffline(true);
  await tab.evaluate(() => window.dispatchEvent(new Event('offline')));
  await tab.click('button[type="submit"]');
  await tab.waitForSelector('[data-outbox="waiting"]', { timeout: 10000 });
  const whileHeld = await tab.evaluate(async () => ({
    local: localStorage.length, session: sessionStorage.length,
    idb: (await indexedDB.databases()).map((d) => d.name),
  }));
  if (whileHeld.local || whileHeld.session || whileHeld.idb.length) problems.push(`stored while held: ${JSON.stringify(whileHeld)}`);

  // 3. The connection is back: the form goes, and the case page opens.
  // Chromium says 'online' itself; saying it again may meet the page already leaving.
  await context.setOffline(false);
  await tab.evaluate(() => window.dispatchEvent(new Event('online'))).catch(() => null);
  await tab.waitForSelector('[data-case="opened"]', { timeout: 15000 });

  // 4. No connection: the offline page, from the service worker.
  await context.setOffline(true);
  await tab.goto(`${origin}/en/some-case-page`).catch(() => null);
  if (!(await tab.content()).includes('No connection')) problems.push('no offline page without a connection');
  await context.setOffline(false);
  await tab.goto(`${origin}/en/track`);

  const kept = await tab.evaluate(async () => {
    const cached = [];
    for (const name of await caches.keys()) {
      const cache = await caches.open(name);
      for (const request of await cache.keys()) {
        const response = await cache.match(request);
        cached.push({ url: new URL(request.url).pathname, text: (await response.clone().text()).slice(0, 2000000) });
      }
    }
    return {
      local: Object.keys(localStorage), session: Object.keys(sessionStorage),
      idb: (await indexedDB.databases()).map((d) => d.name), cookie: document.cookie, cached,
    };
  });
  if (kept.local.length || kept.session.length) problems.push(`web storage holds ${JSON.stringify([kept.local, kept.session])}`);
  if (kept.idb.length) problems.push(`IndexedDB holds ${kept.idb.join(', ')}`);
  if (kept.cookie) problems.push(`a cookie: ${kept.cookie}`);
  const allowed = new Set([...Object.keys(FILES).filter((f) => f !== '/sw.js'), ...LOCALES.map((l) => `/${l}/offline`)]);
  for (const c of kept.cached) {
    if (!allowed.has(c.url)) problems.push(`the Cache Storage keeps ${c.url}`);
    if ([RECEIPT, PIN, STORY].some((s) => c.text.includes(s))) problems.push(`the cached ${c.url} holds a secret`);
  }
  if (!LOCALES.every((l) => kept.cached.some((c) => c.url === `/${l}/offline`))) problems.push('an offline page is missing from the cache');

  // Nothing on disk once the browser is closed.
  await context.close();
  problems.push(...findIn(profile, [RECEIPT, PIN, STORY]));
  fs.rmSync(profile, { recursive: true, force: true });
  server.close();

  if (problems.length) {
    console.error(problems.join('\n'));
    process.exit(1);
  }
  console.log(`citizen-storage: no receipt, PIN or words in web storage, IndexedDB, cookies, the Cache Storage (${kept.cached.length} files: the offline pages and the site's own) or the profile on disk.`);
})().catch((e) => { console.error(e); server.close(); process.exit(1); });
