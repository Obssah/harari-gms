/*
 * The citizen site's service worker (screen A30; ADR-0021; issue #904; Q267).
 *
 * It does one thing: when a page cannot be opened because there is no
 * connection, it shows the site's offline page in the page's language,
 * with the emergency and hotline numbers (a phone call needs no internet).
 *
 * It keeps only the offline pages, the stylesheet, the fonts, the emblem
 * and its own scripts, fetched without cookies, so nothing about a citizen is ever in
 * its cache. It never answers a form post or any other request, and never
 * keeps a page the citizen opened: a case page, a draft or a receipt stays
 * on the server, as before. Drafts and an outbox are not built (Q267).
 *
 * The page that registers it names the languages and the default in its
 * address: sw.js?locales=har,om,am,en&default=am.
 */
'use strict';

const VERSION = 'gms-offline-3';
const params = new URL(self.location.href).searchParams;
const LOCALES = (params.get('locales') || '').split(',').filter((locale) => /^[a-z]{2,3}$/.test(locale));
const DEFAULT_LOCALE = LOCALES.includes(params.get('default')) ? params.get('default') : LOCALES[0];
const ASSETS = [
    '/css/citizen.css',
    '/fonts/noto-sans-ethiopic-ethiopic-400-normal.woff2',
    '/fonts/noto-sans-ethiopic-ethiopic-700-normal.woff2',
    '/fonts/noto-sans-latin-400-normal.woff2',
    '/fonts/noto-sans-latin-700-normal.woff2',
    '/img/emblem.svg',
    '/js/citizen.js',
];
const PAGES = LOCALES.map((locale) => '/' + locale + '/offline');

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(VERSION)
            .then((cache) => cache.addAll(ASSETS.concat(PAGES).map((url) => new Request(url, { cache: 'reload', credentials: 'omit' }))))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== VERSION).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') {
        return;
    }
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        // The network first, always; the offline page only when there is none.
        event.respondWith(fetch(request).catch(() => offlinePage(url)));
    } else if (ASSETS.includes(url.pathname)) {
        event.respondWith(fetch(request).catch(() => caches.match(url.pathname)));
    }
});

/** The offline page in the language of the address, else the default. */
function offlinePage(url) {
    const first = url.pathname.split('/')[1];
    const locale = LOCALES.includes(first) ? first : DEFAULT_LOCALE;

    return caches.match('/' + locale + '/offline').then((page) => page || Response.error());
}
