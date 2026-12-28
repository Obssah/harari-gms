#!/usr/bin/env node
/*
 * The user guides' pictures (issues #1248 and #1249), taken from staging.
 *
 * - Staff: signs in with the demo sign-in buttons (ADR-0048), one role at a
 *   time, and photographs the screens the staff guide names
 *   (App\Support\Guide\StaffGuide). Dialogs are opened and closed unsent:
 *   nothing is changed on staging.
 * - Citizen: opens the citizen site in each language with pictures and
 *   photographs the screens the citizen guide names
 *   (App\Support\Guide\CitizenGuide), at a phone's size: see the citizen
 *   part below for what it sends (one TEST grievance, with SEND=1 only).
 *
 * Synthetic data only. The demo and test banners, which the real system
 * never shows, are hidden; receipt codes and PINs are masked; the thing to
 * press is outlined.
 *
 * - Administrator (issue #1258): there is no demo administrator (ADR-0048),
 *   so these come from a local copy of the staff console with two
 *   synthetic administrators, never from staging or a real account
 *   (scripts/guide/README.md). They sign in with a password and an
 *   authenticator code, from ADMIN1_* and ADMIN2_* in the environment.
 *
 * Usage (Playwright installed where Node finds it, e.g. NODE_PATH):
 *   node scripts/guide/shots.cjs staff   <png-dir> [name ...]
 *   ADMIN1_EMAIL=… ADMIN1_PASSWORD=… ADMIN1_SECRET=… ADMIN2_EMAIL=… ADMIN2_PASSWORD=… ADMIN2_SECRET=… \
 *     node scripts/guide/shots.cjs admin <png-dir> [name ...]
 *   CASE_RECEIPT=… CASE_PIN=… DECIDED_RECEIPT=… DECIDED_PIN=… SEND=1 \
 *     node scripts/guide/shots.cjs citizen <png-dir> [walk ...]
 * then
 *   python scripts/guide/webp.py <png-dir> public/img/guide/staff   (staff and admin)
 *   python scripts/guide/webp.py <png-dir>/<language> public/img/guide/citizen/<language>
 */
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const STAFF = process.env.GUIDE_STAFF_URL || 'https://gms-staff.orcamind.dev';
const CITIZEN = process.env.GUIDE_CITIZEN_URL || 'https://gms.orcamind.dev';
const ADMIN = process.env.GUIDE_ADMIN_URL || 'http://localhost:8081';
const [kind, outdir, ...only] = process.argv.slice(2);

const STYLE = `
  .console-demo-banner, .test-banner, [data-guide-hide] { display: none !important; }
  [data-guide-mark] { outline: 3px solid #E4572E !important; outline-offset: 3px !important; border-radius: 8px; }
  *, *::before, *::after { transition: none !important; animation: none !important; caret-color: transparent !important; }
`;

/** Loads a page, waits for it to settle, and hides what the real system never shows. */
async function open(p, url) {
  await p.goto(url, { timeout: 90000 });
  await settle(p);
}

async function settle(p) {
  await p.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {});
  await p.addStyleTag({ content: STYLE }).catch(() => {});
  // A demo session's helper line under a code field shows the current code (ADR-0048): not in the guide.
  await p.evaluate(() => {
    for (const el of document.querySelectorAll('p, div, span')) {
      if (el.children.length === 0 && /^Demo sign-in: the current code/.test((el.textContent || '').trim())) el.setAttribute('data-guide-hide', '');
    }
  }).catch(() => {});
  await p.waitForTimeout(400);
}

/** Outlines the thing to press. */
async function mark(locator) {
  await locator.first().evaluate((el) => el.setAttribute('data-guide-mark', ''));
}

/**
 * Photographs the page, or the box around the given parts with some room
 * (clip), as <outdir>/<name>.png.
 */
async function shoot(p, name, clip = null, pad = 16) {
  const file = path.join(outdir, name + '.png');
  if (clip === null) {
    await p.screenshot({ path: file });
  } else {
    const boxes = [];
    for (const loc of Array.isArray(clip) ? clip : [clip]) {
      await loc.first().scrollIntoViewIfNeeded().catch(() => {});
      const box = await loc.first().boundingBox();
      if (box) boxes.push(box);
    }
    if (!boxes.length) throw new Error(name + ': nothing to photograph');
    const x = Math.max(0, Math.min(...boxes.map((b) => b.x)) - pad);
    const y = Math.max(0, Math.min(...boxes.map((b) => b.y)) - pad);
    const right = Math.max(...boxes.map((b) => b.x + b.width)) + pad;
    const bottom = Math.max(...boxes.map((b) => b.y + b.height)) + pad;
    await p.screenshot({ path: file, clip: { x, y, width: right - x, height: bottom - y } });
  }
  console.log('shot ' + name);
}

/* ---------------------------------------------------------------- staff */

const contexts = new Map();

/** A page signed in as the demo role (one browser context per role). */
async function as(browser, role) {
  if (!contexts.has(role)) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const p = await ctx.newPage();
    await p.goto(STAFF + '/login'); await p.waitForLoadState('networkidle');
    await p.locator('.console-demo-sign-in button', { hasText: role }).first().click();
    await p.waitForURL((u) => !u.pathname.endsWith('/login'), { timeout: 30000 });
    contexts.set(role, p);
  }
  return contexts.get(role);
}

/** A visible button of the page (not of the menu), by its words. */
function button(p, text) {
  return p.locator('main button, main a.fi-btn', { hasText: text }).filter({ visible: true });
}

/** Opens "More actions" and gives the entry named $text. */
async function more(p, text) {
  await button(p, 'More actions').first().click();
  await p.waitForTimeout(600);
  return p.locator('.fi-dropdown-panel').filter({ visible: true }).last().locator('button, a', { hasText: text }).first();
}

/** The dialog now open. */
async function dialog(p) {
  const m = p.locator('.fi-modal-window').filter({ visible: true }).last();
  await m.waitFor({ timeout: 20000 });
  await settle(p);
  return m;
}

async function closeDialog(p) {
  await p.keyboard.press('Escape');
  await p.waitForTimeout(500);
}

/** Opens the first case listed on $listPath (after choosing the tab named $tab, if given). */
async function firstCase(p, listPath, tab = null) {
  await open(p, STAFF + listPath);
  if (tab !== null) {
    await p.locator('main [role=tab], main button, main a', { hasText: tab }).filter({ visible: true }).first().click();
    await settle(p);
  }
  const href = await p.locator('main a[href*="/cases/"]').first().getAttribute('href', { timeout: 15000 });
  await open(p, new URL(href, STAFF).href);
  return href;
}

const STAFF_SHOTS = {
  'sign-in': async (b) => {
    const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
    const p = await ctx.newPage();
    await open(p, STAFF + '/login');
    await p.evaluate(() => document.querySelectorAll('.console-demo-sign-in').forEach((el) => el.setAttribute('data-guide-hide', '')));
    await mark(p.locator('button[type=submit]'));
    await shoot(p, 'sign-in', p.locator('.fi-simple-main'), 24);
    await ctx.close();
  },
  'top-bar': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/');
    await shoot(p, 'top-bar', p.locator('.fi-topbar'), 0);
  },
  menu: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/');
    await shoot(p, 'menu', p.locator('.fi-sidebar-nav'), 0);
  },
  home: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/');
    await shoot(p, 'home', p.locator('main'), 0);
  },
  notifications: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/notifications');
    await shoot(p, 'notifications', p.locator('main'), 0);
  },
  search: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/');
    const box = p.locator('.fi-topbar input[type=search], .fi-topbar input').first();
    await box.fill('GMS-2019-000006'); await box.press('Enter');
    await settle(p);
    await shoot(p, 'search', p.locator('main'), 0);
  },
  'user-menu': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/');
    await p.locator('.fi-user-menu-trigger').first().click();
    await p.waitForTimeout(600);
    const panel = p.locator('.fi-user-menu .fi-dropdown-panel').filter({ visible: true }).last();
    await shoot(p, 'user-menu', [panel, p.locator('.fi-user-menu-trigger')], 12);
  },
  'step-up': async (b) => {
    const p = await as(b, 'Shutdown deputy');
    await open(p, STAFF + '/admin/shutdowns');
    await button(p, 'Declare shutdown').first().click();
    const m = await dialog(p);
    await mark(m.locator('.fi-fo-field', { hasText: 'Authenticator code' }));
    await shoot(p, 'step-up', m, 8);
    await closeDialog(p);
  },
  'desk-filing': async (b) => {
    const p = await as(b, 'Intake clerk');
    await open(p, STAFF + '/desk');
    await mark(button(p, 'File for a citizen'));
    await shoot(p, 'desk-filing');
  },
  'call-backs': async (b) => {
    const p = await as(b, 'Intake clerk');
    await open(p, STAFF + '/call-backs');
    await shoot(p, 'call-backs', p.locator('main'), 0);
  },
  queues: async (b) => {
    const p = await as(b, 'Triage officer');
    await open(p, STAFF + '/queues');
    await shoot(p, 'queues');
  },
  'case-overview': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await shoot(p, 'case-overview', p.locator('.console-case-head').first(), 12);
  },
  'start-triage': async (b) => {
    const p = await as(b, 'Triage officer');
    await firstCase(p, '/queues');
    await mark(button(p, 'Start triage'));
    await shoot(p, 'start-triage', p.locator('main .fi-header').first(), 16);
  },
  'more-triage': async (b) => {
    const p = await as(b, 'Triage officer');
    await firstCase(p, '/queues');
    const item = await more(p, 'Set the category');
    await mark(item);
    await shoot(p, 'more-triage', p.locator('.fi-dropdown-panel').filter({ visible: true }).last(), 12);
    await p.keyboard.press('Escape');
  },
  'set-category': async (b) => {
    const p = await as(b, 'Triage officer');
    await firstCase(p, '/queues');
    await (await more(p, 'Set the category')).click();
    const m = await dialog(p);
    await shoot(p, 'set-category', m, 8);
    await closeDialog(p);
  },
  'my-work': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await open(p, STAFF + '/my-work');
    await shoot(p, 'my-work');
  },
  'case-actions': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await mark(button(p, 'More actions'));
    await shoot(p, 'case-actions', p.locator('main .fi-header').first(), 16);
  },
  'more-actions': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await more(p, 'Write to the citizen');
    await shoot(p, 'more-actions', [button(p, 'More actions'), p.locator('.fi-dropdown-panel').filter({ visible: true }).last()], 12);
    await p.keyboard.press('Escape');
  },
  'public-messages': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await p.locator('main button, main a', { hasText: 'Public messages' }).first().click();
    await settle(p);
    await shoot(p, 'public-messages');
  },
  'internal-notes': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await p.locator('main button, main a', { hasText: 'Internal notes' }).first().click();
    await settle(p);
    await shoot(p, 'internal-notes');
  },
  'ask-citizen': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await button(p, 'Ask the citizen').first().click();
    await shoot(p, 'ask-citizen', await dialog(p), 8);
    await closeDialog(p);
  },
  'add-task': async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await (await more(p, 'Add a task')).click();
    await shoot(p, 'add-task', await dialog(p), 8);
    await closeDialog(p);
  },
  transfer: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await button(p, 'Transfer to another office').first().click();
    await shoot(p, 'transfer', await dialog(p), 8);
    await closeDialog(p);
  },
  conflict: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await button(p, 'Declare a conflict of interest').first().click();
    await shoot(p, 'conflict', await dialog(p), 8);
    await closeDialog(p);
  },
  propose: async (b) => {
    const p = await as(b, 'Case officer (Water)');
    await firstCase(p, '/my-work');
    await button(p, 'Propose a resolution').first().click();
    await shoot(p, 'propose', await dialog(p), 8);
    await closeDialog(p);
  },
  approval: async (b) => {
    const p = await as(b, 'Supervisor (Water)');
    await firstCase(p, '/queues', 'Approvals');
    const box = p.getByText('Waiting for your approval').first().locator('xpath=ancestor::section[1]');
    await mark(p.locator('main button', { hasText: 'Approve and resolve' }));
    await shoot(p, 'approval', box, 8);
  },
  unseal: async (b) => {
    const p = await as(b, 'Supervisor (Water)');
    await open(p, STAFF + '/unseal');
    await shoot(p, 'unseal', p.locator('main'), 0);
  },
  'executive-dashboard': async (b) => {
    const p = await as(b, 'Office head (Water)');
    await open(p, STAFF + '/executive-dashboard');
    await shoot(p, 'executive-dashboard');
  },
  scorecards: async (b) => {
    const p = await as(b, 'Office head (Water)');
    await open(p, STAFF + '/office-scorecards');
    await shoot(p, 'scorecards');
  },
  reports: async (b) => {
    const p = await as(b, 'Office head (Water)');
    await open(p, STAFF + '/reports');
    await shoot(p, 'reports');
  },
  appeals: async (b) => {
    const p = await as(b, 'Appellate officer');
    await open(p, STAFF + '/queues');
    await shoot(p, 'appeals');
  },
  'audit-log': async (b) => {
    const p = await as(b, 'Auditor');
    await open(p, STAFF + '/admin/audit-log');
    await shoot(p, 'audit-log');
  },
  'audit-integrity': async (b) => {
    const p = await as(b, 'Auditor');
    await open(p, STAFF + '/admin/audit-integrity');
    await shoot(p, 'audit-integrity');
  },
  'data-protection': async (b) => {
    const p = await as(b, 'Data protection officer');
    await open(p, STAFF + '/admin/data-protection');
    await shoot(p, 'data-protection');
  },
  categories: async (b) => {
    const p = await as(b, 'Content owner');
    await open(p, STAFF + '/admin/categories');
    await shoot(p, 'categories');
  },
  'translation-requests': async (b) => {
    const p = await as(b, 'Translator (Amharic)');
    await open(p, STAFF + '/translation-requests');
    await shoot(p, 'translation-requests');
  },
  translations: async (b) => {
    const p = await as(b, 'Language reviewer (Amharic)');
    await open(p, STAFF + '/admin/translations');
    await shoot(p, 'translations');
  },
  shutdowns: async (b) => {
    const p = await as(b, 'Shutdown deputy');
    await open(p, STAFF + '/admin/shutdowns');
    await shoot(p, 'shutdowns');
  },
};

/* -------------------------------------------------------- administrator */

/*
 * The administrator chapter (issue #1258), from a local copy of the staff
 * console (GUIDE_ADMIN_URL) with two synthetic administrators: the first
 * asked for one account and one sign-in reset, which wait for the second.
 * Dialogs are opened and closed unsent, as for the other chapters.
 */

/** An authenticator code (RFC 6238: SHA-1, 6 digits, 30 seconds) for a base32 secret. */
function totp(secret) {
  const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of secret.replace(/[\s=]/g, '').toUpperCase()) bits += A.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.from((bits.match(/.{8}/g) || []).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = crypto.createHmac('sha1', key).update(counter).digest();
  const o = h[h.length - 1] & 0xf;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1000000).padStart(6, '0');
}

const admins = new Map();

/** A page signed in as synthetic administrator $n (1 or 2), at $width pixels. */
async function admin(browser, n, width = 1440) {
  const key = n + '@' + width;
  if (!admins.has(key)) {
    const e = (name) => {
      const v = process.env['ADMIN' + n + '_' + name];
      if (!v) throw new Error('ADMIN' + n + '_' + name + ' is not set');
      return v;
    };
    const ctx = await browser.newContext({ viewport: { width, height: 900 } });
    const p = await ctx.newPage();
    await p.goto(ADMIN + '/login', { timeout: 120000 }); await p.waitForLoadState('networkidle');
    await p.locator('input[type=email]').fill(e('EMAIL'));
    await p.locator('input[type=password]').fill(e('PASSWORD'));
    await p.locator('.fi-simple-main button[type=submit]').first().click();
    const boxes = p.locator('.fi-simple-main .fi-one-time-code-input-digit').filter({ visible: true });
    await boxes.first().waitFor({ timeout: 120000 });
    await boxes.first().click();
    await p.keyboard.type(totp(e('SECRET')), { delay: 60 });
    // The six digits may send the form by themselves; if not, press the button.
    const signedIn = (u) => !u.pathname.endsWith('/login');
    await p.waitForURL(signedIn, { timeout: 8000 }).catch(async () => {
      await p.locator('.fi-simple-main button[type=submit]').filter({ visible: true }).first().click({ timeout: 10000 }).catch(() => {});
      await p.waitForURL(signedIn, { timeout: 120000 });
    });
    admins.set(key, p);
  }
  return admins.get(key);
}

/**
 * Photographs the head and the first rows of the table holding $rows. The
 * console caps its width, so on a wide window the cap is lifted (in this
 * browser only) to show the whole row; what still does not fit is scrolled
 * to the right end, where a row's buttons are.
 */
async function rowShot(p, name, rows, max = 3) {
  await rows.first().scrollIntoViewIfNeeded();
  const clip = await rows.evaluateAll((all, max) => {
    const trs = all.slice(0, max);
    const table = trs[0].closest('table');
    for (let el = table.parentElement; el && el !== document.body; el = el.parentElement) {
      if (getComputedStyle(el).maxWidth !== 'none') el.style.maxWidth = 'none';
    }
    let box = table.parentElement;
    while (box && box.scrollWidth <= box.clientWidth + 1) box = box.parentElement;
    box = box || table.parentElement;
    box.scrollLeft = box.scrollWidth;
    const frame = box.getBoundingClientRect();
    // Start at the first whole column, so no cut words show on the left.
    let left = frame.left;
    if (box.scrollLeft > 0) {
      const cells = [...(trs[0].cells || [])].map((c) => c.getBoundingClientRect().left);
      left = Math.max(frame.left, cells.find((x) => x >= frame.left - 1) ?? frame.left);
    }
    const head = (table.tHead || trs[0]).getBoundingClientRect();
    const last = trs[trs.length - 1].getBoundingClientRect();
    return { x: left, y: head.top + window.scrollY - 8, width: frame.right - left, height: last.bottom - head.top + 16 };
  }, max);
  await p.waitForTimeout(400);
  await p.screenshot({ path: path.join(outdir, name + '.png'), clip });
  console.log('shot ' + name);
}

const ADMIN_SHOTS = {
  'account-requests': async (b) => {
    const p = await admin(b, 1);
    await open(p, ADMIN + '/admin/account-requests');
    await mark(button(p, 'Ask for an account'));
    await shoot(p, 'account-requests');
  },
  'approve-account': async (b) => {
    // The second administrator, with room for the whole row.
    const p = await admin(b, 2, 1920);
    await open(p, ADMIN + '/admin/account-requests');
    const row = p.locator('main tbody tr', { hasText: 'Pending' }).first();
    await mark(row.locator('button, a', { hasText: 'Approve' }));
    await rowShot(p, 'approve-account', row);
  },
  'request-role': async (b) => {
    const p = await admin(b, 1);
    await open(p, ADMIN + '/admin/role-requests');
    await button(p, 'Request a role').first().click();
    await shoot(p, 'request-role', await dialog(p), 8);
    await closeDialog(p);
  },
  'users-roles': async (b) => {
    const p = await admin(b, 1, 1920);
    await open(p, ADMIN + '/admin/staff-accounts');
    const rows = p.locator('main tbody tr', { hasText: 'Demo' });
    await mark(rows.nth(1).locator('button, a', { hasText: 'Disable' }));
    await rowShot(p, 'users-roles', rows, 4);
  },
  'sign-in-resets': async (b) => {
    const p = await admin(b, 1);
    await open(p, ADMIN + '/admin/sign-in-resets');
    await mark(button(p, 'Ask for a reset'));
    await shoot(p, 'sign-in-resets', p.locator('main'), 0);
  },
  'sla-policies': async (b) => {
    const p = await admin(b, 1, 1920);
    await open(p, ADMIN + '/admin/sla-policies');
    const rows = p.locator('main tbody tr', { hasText: 'Region default' });
    await mark(rows.first().locator('button, a', { hasText: 'Publish new version' }));
    await rowShot(p, 'sla-policies', rows);
  },
  channels: async (b) => {
    const p = await admin(b, 1);
    await open(p, ADMIN + '/admin/channels');
    await mark(p.locator('main tr', { hasText: 'SMS' }).locator('button, a', { hasText: 'Pause' }));
    await shoot(p, 'channels', p.locator('main'), 0);
  },
  'system-health': async (b) => {
    const p = await admin(b, 1);
    await open(p, ADMIN + '/admin/system-health');
    await shoot(p, 'system-health');
  },
};

/* -------------------------------------------------------------- citizen */

/*
 * The citizen pictures (issue #1249), at a phone's size, in each language
 * the guide has pictures for (CitizenGuide::PICTURE_LOCALES). One walk per
 * language through the filing steps, stopping before the grievance is sent;
 * then one TEST grievance is sent (only with SEND=1), so the receipt page
 * can be photographed in every language within its 30 minutes; then two
 * TEST cases are opened: one being looked into (CASE_RECEIPT, CASE_PIN) and
 * one with a decision (DECIDED_RECEIPT, DECIDED_PIN). Nothing else is sent.
 * Every receipt code, notice tag, letter check code and PIN is blanked in
 * the page before a picture is taken, and the PIN typed for the TEST grievance is never kept.
 */
// bypassCSP: the citizen site's strict policy refuses the style that hides the test banner and outlines the thing to press.
const PHONE = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true, bypassCSP: true };
const CITIZEN_LOCALES = ['en', 'am', 'har'];
const SECRETS = [process.env.CASE_RECEIPT, process.env.CASE_PIN, process.env.DECIDED_RECEIPT, process.env.DECIDED_PIN].filter(Boolean);
const TEST_TEXT = {
  en: 'TEST: a picture for the guide. The water office has not answered my request for a new water connection for three months.',
  am: 'ሙከራ፦ ለመመሪያው የሚሆን ሥዕል። የውሃ ቢሮ ለአዲስ የውሃ መስመር ጥያቄዬ ለሦስት ወር መልስ አልሰጠም።',
};

/** Blanks every receipt code, notice tag and PIN the page shows or holds. */
async function blank(p, extra = []) {
  await p.evaluate((secrets) => {
    const dots = (t) => t.replace(/[^\s-]/g, '•');
    for (const el of document.querySelectorAll('.receipt-code, [data-filing="receipt"] code')) el.textContent = dots(el.textContent);
    // A letter's check code opens the letter check page: not in a picture either.
    for (const el of document.querySelectorAll('[data-case="letters"] *')) {
      if (el.children.length === 0) el.textContent = el.textContent.replace(/\b[0-9A-Z]{12,}\b/g, dots);
    }
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      for (const secret of secrets) if (secret && n.nodeValue.includes(secret)) n.nodeValue = n.nodeValue.split(secret).join(dots(secret));
    }
    for (const input of document.querySelectorAll('input')) {
      if (input.type !== 'password' && secrets.some((secret) => secret && input.value.includes(secret))) input.value = '';
    }
  }, [...SECRETS, ...extra]).catch(() => {});
}

/** One phone screen, with $anchor near its top, as <outdir>/<locale>/<name>.png. */
async function screen(p, locale, name, anchor = null) {
  await settle(p);
  await blank(p);
  if (anchor !== null) {
    await p.locator(anchor).first().evaluate((el) => { el.scrollIntoView({ block: 'start' }); window.scrollBy(0, -12); });
    await p.waitForTimeout(300);
  } else {
    await p.evaluate(() => window.scrollTo(0, 0));
  }
  fs.mkdirSync(path.join(outdir, locale), { recursive: true });
  await p.screenshot({ path: path.join(outdir, locale, name + '.png') });
  console.log('shot ' + locale + '/' + name);
}

async function submit(p, selector = 'main form.form button[type=submit]') {
  await Promise.all([p.waitForNavigation({ timeout: 60000 }), p.locator(selector).first().click()]);
  await settle(p);
}

/** Opens a TEST case with its receipt code and PIN, in a new phone. */
async function tracked(browser, locale, receipt, pin) {
  const ctx = await browser.newContext(PHONE);
  const p = await ctx.newPage();
  await open(p, `${CITIZEN}/${locale}/track`);
  await p.fill('#receipt', receipt);
  await p.fill('#pin', pin);
  await submit(p);
  if (!(await p.locator('section.case').count())) throw new Error('the case did not open');
  return p;
}

async function leave(p) {
  await p.locator('form.leave button').first().click().catch(() => {});
  await p.context().close();
}

const CITIZEN_WALKS = {
  /** The home page and the filing steps, up to the last one, unsent. */
  async filing(browser, locale, state) {
    state.filer ??= await (await browser.newContext(PHONE)).newPage();
    const p = state.filer;
    await open(p, `${CITIZEN}/${locale}`);
    await mark(p.locator('.hero-actions [data-task="file"]'));
    await screen(p, locale, 'home');

    await open(p, `${CITIZEN}/${locale}/file`);
    await mark(p.locator('[data-choice="office"]'));
    await screen(p, locale, 'file_place', '.routes-gate');

    await open(p, `${CITIZEN}/${locale}/file/online`);
    await p.check('input[name="mode"][value="anonymous"]');
    await mark(p.locator('label.mode[data-mode="anonymous"]'));
    await screen(p, locale, 'filing_how', 'main h1');
    await submit(p);

    // Each step by its own address: a draft already complete would be sent straight to the last one.
    await open(p, `${CITIZEN}/${locale}/file/online/what`);
    await p.fill('#description', TEST_TEXT[locale] ?? TEST_TEXT.am);
    await p.check(`input[name="description_language"][value="${locale === 'en' ? 'en' : 'am'}"]`).catch(() => {});
    await screen(p, locale, 'filing_what', 'main h1');
    await submit(p);

    await open(p, `${CITIZEN}/${locale}/file/online/kind`);
    await p.check('input[name="category"][value=""]');
    await mark(p.locator('input[name="category"][value=""]').locator('xpath=ancestor::label[1]'));
    await screen(p, locale, 'filing_kind', 'main h1');
    await submit(p);

    await open(p, `${CITIZEN}/${locale}/file/online/where`);
    await screen(p, locale, 'filing_where', 'main h1');
    await submit(p);
    if (p.url().includes('/official')) throw new Error('no office was chosen, so the official page should not open');
    await open(p, `${CITIZEN}/${locale}/file/online/review`);

    // The PIN boxes as the filer sees them while typing: dots only.
    state.pin ??= 'gd' + Math.random().toString(36).slice(2, 10) + 'Q7';
    await p.fill('#pin', state.pin);
    await p.fill('#pin_confirmation', state.pin);
    await p.check('input[name="consent"]');
    await mark(p.locator('main form.form button[type=submit]'));
    await screen(p, locale, 'filing_review', 'main form.form h2');
  },

  /** Sends the one TEST grievance (SEND=1), then the receipt in every language. */
  async receipt(browser, locale, state) {
    const p = state.filer;
    if (!p) throw new Error('walk "filing" first');
    if (!state.sent) {
      if (process.env.SEND !== '1') throw new Error('set SEND=1 to send the TEST grievance');
      await submit(p);
      if (!p.url().includes('/receipt')) throw new Error('the TEST grievance was not filed');
      state.sent = true;
      state.pin = null;
    }
    await open(p, `${CITIZEN}/${locale}/file/online/receipt`);
    await screen(p, locale, 'receipt', 'main h1');
  },

  /** The tracking page, and a case being looked into: its head and its messages. */
  async track(browser, locale) {
    const ctx = await browser.newContext(PHONE);
    const p = await ctx.newPage();
    await open(p, `${CITIZEN}/${locale}/track`);
    await mark(p.locator('main form.form button[type=submit]'));
    await screen(p, locale, 'track', 'main h1');
    await ctx.close();

    const c = await tracked(browser, locale, process.env.CASE_RECEIPT, process.env.CASE_PIN);
    await screen(c, locale, 'tracked_case', 'section.case');
    await mark(c.locator('[data-thread="write"] button[type=submit]'));
    await screen(c, locale, 'messages', '[data-case="thread"]');
    await leave(c);
  },

  /** A case with a decision: the decision, its letter and the rating. Nothing is rated. */
  async decision(browser, locale) {
    const c = await tracked(browser, locale, process.env.DECIDED_RECEIPT, process.env.DECIDED_PIN);
    await mark(c.locator('[data-case="letters"] a, [data-case="letters"] button').first());
    await screen(c, locale, 'decision', '[data-case="resolution"]');
    await leave(c);
  },

  /** Creating an account and signing in, with the forms empty. */
  async account(browser, locale) {
    const ctx = await browser.newContext(PHONE);
    const p = await ctx.newPage();
    await open(p, `${CITIZEN}/${locale}/account/create`);
    await screen(p, locale, 'account_create', 'main h1');
    await open(p, `${CITIZEN}/${locale}/sign-in`);
    await screen(p, locale, 'sign_in', 'main h1');
    await ctx.close();
  },
};

/** Runs the citizen walks named in $only (all by default), in every language. */
async function citizen(browser, names) {
  const state = {};
  const failed = [];
  for (const walk of names) {
    if (!CITIZEN_WALKS[walk]) { failed.push(walk + ' (no such walk)'); continue; }
    for (const locale of CITIZEN_LOCALES) {
      try {
        await CITIZEN_WALKS[walk](browser, locale, state);
      } catch (e) {
        failed.push(`${walk} (${locale}): ` + e.message.split('\n')[0]);
      }
    }
  }
  return failed;
}

(async () => {
  if (!['staff', 'admin', 'citizen'].includes(kind) || !outdir) {
    console.error('Usage: node scripts/guide/shots.cjs staff|admin|citizen <png-dir> [name ...]');
    process.exit(2);
  }
  fs.mkdirSync(outdir, { recursive: true });
  const browser = await chromium.launch();
  let failed = [];
  if (kind === 'citizen') {
    failed = await citizen(browser, only.length ? only : Object.keys(CITIZEN_WALKS));
  } else {
    const shots = kind === 'admin' ? ADMIN_SHOTS : STAFF_SHOTS;
    for (const name of only.length ? only : Object.keys(shots)) {
      if (!shots[name]) { failed.push(name + ' (no such picture)'); continue; }
      try {
        await shots[name](browser);
      } catch (e) {
        failed.push(name + ': ' + e.message.split('\n')[0]);
      }
    }
  }
  await browser.close();
  if (failed.length) {
    console.error('Not taken:\n  ' + failed.join('\n  '));
    process.exit(1);
  }
})();
