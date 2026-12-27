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
 *   (App\Support\Guide\CitizenGuide), at a phone's size. It walks the
 *   filing steps up to the last one without sending, and opens a TEST case
 *   with the receipt code and PIN given in RECEIPT and PIN.
 *
 * Synthetic data only. The demo and test banners, which the real system
 * never shows, are hidden; receipt codes and PINs are masked; the thing to
 * press is outlined.
 *
 * Usage (Playwright installed where Node finds it, e.g. NODE_PATH):
 *   node scripts/guide/shots.cjs staff   <png-dir> [name ...]
 *   RECEIPT=… PIN=… node scripts/guide/shots.cjs citizen <png-dir> [name ...]
 * then
 *   python scripts/guide/webp.py <png-dir> public/img/guide/staff
 */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const STAFF = process.env.GUIDE_STAFF_URL || 'https://gms-staff.orcamind.dev';
const CITIZEN = process.env.GUIDE_CITIZEN_URL || 'https://gms.orcamind.dev';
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

/* -------------------------------------------------------------- citizen */

/** The citizen pictures are filled in by the citizen guide (issue #1249). */
const CITIZEN_SHOTS = {};

(async () => {
  if (!['staff', 'citizen'].includes(kind) || !outdir) {
    console.error('Usage: node scripts/guide/shots.cjs staff|citizen <png-dir> [name ...]');
    process.exit(2);
  }
  fs.mkdirSync(outdir, { recursive: true });
  const shots = kind === 'staff' ? STAFF_SHOTS : CITIZEN_SHOTS;
  const names = only.length ? only : Object.keys(shots);
  const browser = await chromium.launch();
  const failed = [];
  for (const name of names) {
    if (!shots[name]) { failed.push(name + ' (no such picture)'); continue; }
    try {
      await shots[name](browser);
    } catch (e) {
      failed.push(name + ': ' + e.message.split('\n')[0]);
    }
  }
  await browser.close();
  if (failed.length) {
    console.error('Not taken:\n  ' + failed.join('\n  '));
    process.exit(1);
  }
})();
