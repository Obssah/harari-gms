// The citizen display's script (public/desk-display.js; ADR-0030; issue #623) in Chromium:
// it makes a key pair it cannot export, and opens a receipt the staff site's PHP sealed to it,
// and nothing that was changed or meant for another receipt or display.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../..');
const script = fs.readFileSync(path.join(root, 'public/desk-display.js'), 'utf8');
const seal = (publicKey, displayId, receiptId, receipt) => JSON.parse(execFileSync('php', [
  path.join(__dirname, 'seal-display-receipt.php'), publicKey, displayId, receiptId, receipt,
], { encoding: 'utf8' }));

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const problems = [];
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`));
  // A secure origin of its own, so WebCrypto is there; nothing leaves the browser.
  await page.route('https://display.gms.invalid/**', (route) => route.fulfill(route.request().url().endsWith('.js')
    ? { contentType: 'text/javascript', body: script }
    : { contentType: 'text/html', body: '<!DOCTYPE html><html lang="en"><body><script src="/desk-display.js"></script></body></html>' }));
  await page.goto('https://display.gms.invalid/en/desk-display');

  const key = await page.evaluate(async () => {
    const pair = await window.GmsDeskDisplay.makeKeyPair();
    window.displayKey = pair.privateKey;
    return { publicKey: pair.publicKey, extractable: pair.privateKey.extractable };
  });
  if (key.extractable !== false) problems.push('the private key can be exported');
  if (Buffer.from(key.publicKey, 'base64').length !== 65) problems.push('the public key is not a 65-byte point');

  const display = '0193f2a4-5b6c-7d8e-9f01-23456789abcd';
  const receiptId = '0193f2a4-5b6c-7d8e-9f01-23456789abce';
  const receipt = '{"receipt":"7KQ2-M9XD-4TPA-HW3C"}';
  const sealed = seal(key.publicKey, display, receiptId, receipt);
  const taken = { id: receiptId, display_id: display, ...sealed, locale: 'am' };
  const open = (t) => page.evaluate(async (t) => {
    try {
      return { ok: (await window.GmsDeskDisplay.openReceipt(window.displayKey, t)).receipt };
    } catch (e) {
      return { failed: String(e && e.name) };
    }
  }, t);

  const opened = await open(taken);
  if (opened.ok !== '7KQ2-M9XD-4TPA-HW3C') problems.push(`the sealed receipt did not open: ${JSON.stringify(opened)}`);

  const flipped = Buffer.from(sealed.ciphertext, 'base64');
  flipped[0] ^= 1;
  const refusals = {
    'a changed ciphertext': { ...taken, ciphertext: flipped.toString('base64') },
    'another receipt id': { ...taken, id: '0193f2a4-5b6c-7d8e-9f01-23456789abcf' },
    'another display id': { ...taken, display_id: '0193f2a4-5b6c-7d8e-9f01-23456789abc0' },
    'a receipt sealed to another key': { ...taken, ...seal(
      (await page.evaluate(async () => (await window.GmsDeskDisplay.makeKeyPair()).publicKey)), display, receiptId, receipt) },
  };
  for (const [what, t] of Object.entries(refusals)) {
    const r = await open(t);
    if (r.ok !== undefined) problems.push(`${what} opened`);
  }

  await browser.close();
  if (problems.length) {
    console.error(problems.join('\n'));
    process.exit(1);
  }
  console.log('desk-display: the sealed receipt opens in Chromium; 4 tampered or misdirected ones do not.');
})().catch((e) => { console.error(e); process.exit(1); });
